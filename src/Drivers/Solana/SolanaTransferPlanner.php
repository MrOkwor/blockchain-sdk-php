<?php

namespace BlockchainSdk\Drivers\Solana;

use BlockchainSdk\Crypto\Decimal;
use BlockchainSdk\DTOs\TokenBalance;
use BlockchainSdk\Http\RpcClient;
use RuntimeException;

final class SolanaTransferPlanner
{
    private const OPTIONS = ['commitment' => 'confirmed', 'encoding' => 'jsonParsed'];

    public function __construct(private RpcClient $rpc) {}

    public function balance(string $owner, ?string $mint): TokenBalance
    {
        if ($mint === null) {
            $raw = self::unsigned($this->rpc->call('getBalance', [$owner, ['commitment' => 'confirmed']])['result']['value'] ?? null);

            return new TokenBalance('SOL', $raw, Decimal::fromBaseUnit($raw, 9), 9);
        }
        [$decimals, $accounts] = $this->accounts($owner, $mint);
        $raw = '0';
        foreach ($accounts as $account) {
            $raw = bcadd($raw, $account['amount'], 0);
        }

        return new TokenBalance('SPL', $raw, Decimal::fromBaseUnit($raw, $decimals), $decimals);
    }

    public function account(string $address): ?array
    {
        $response = $this->rpc->call('getAccountInfo', [$address, self::OPTIONS])['result'] ?? [];
        if (! is_array($response) || ! array_key_exists('value', $response)) {
            throw new RuntimeException('Solana account information unavailable.');
        }

        return $response['value'];
    }

    public static function unsigned(mixed $value): string
    {
        if ((! is_int($value) && ! is_string($value)) || ! ctype_digit((string) $value)) {
            throw new RuntimeException('Missing or invalid Solana RPC amount.');
        }

        return (string) $value;
    }

    private function tokenAccount(array $account, string $owner, string $mint, int $decimals): array
    {
        $parsed = $account['data']['parsed'] ?? [];
        $info = $parsed['info'] ?? [];
        if (($account['owner'] ?? null) !== SolanaTransactionSigner::TOKEN || ($parsed['type'] ?? null) !== 'account' ||
            ($info['owner'] ?? null) !== $owner || ($info['mint'] ?? null) !== $mint ||
            ($info['tokenAmount']['decimals'] ?? null) !== $decimals || ! in_array($info['state'] ?? null, ['initialized', 'frozen'], true)) {
            throw new RuntimeException('Invalid SPL token account.');
        }

        return ['amount' => self::unsigned($info['tokenAmount']['amount'] ?? null), 'state' => $info['state']];
    }

    /** @return array{int,array<string,array{amount:string,state:string}>} */
    private function accounts(string $owner, string $mint): array
    {
        $account = $this->account($mint);
        $parsed = $account['data']['parsed'] ?? [];
        $decimals = $parsed['info']['decimals'] ?? null;
        if (($account['owner'] ?? null) !== SolanaTransactionSigner::TOKEN || ($parsed['type'] ?? null) !== 'mint' ||
            ($parsed['info']['isInitialized'] ?? null) !== true || ! is_int($decimals) || $decimals < 0 || $decimals > 255) {
            throw new RuntimeException('Invalid or unavailable SPL mint.');
        }
        $rows = $this->rpc->call('getTokenAccountsByOwner', [$owner, ['mint' => $mint], self::OPTIONS])['result']['value'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('SPL balance unavailable.');
        }
        $accounts = [];
        foreach ($rows as $row) {
            $key = $row['pubkey'] ?? null;
            if (! is_string($key) || isset($accounts[$key])) {
                throw new RuntimeException('Missing or duplicate SPL source.');
            }
            $accounts[$key] = $this->tokenAccount($row['account'], $owner, $mint, $decimals);
        }

        return [$decimals, $accounts];
    }

    public function token(string $from, string $to, string $mint, ?string $raw, ?string $formatted = null): array
    {
        [$decimals, $accounts] = $this->accounts($from, $mint);
        if ($raw === null && $formatted !== null) {
            $raw = Decimal::toBaseUnit($formatted, $decimals);
        }
        $remaining = $raw === null ? null : self::unsigned($raw);
        $sources = [];
        $total = '0';
        uasort($accounts, fn (array $a, array $b): int => bccomp($b['amount'], $a['amount'], 0));
        foreach ($accounts as $address => $account) {
            if ($account['state'] !== 'initialized' || bccomp($account['amount'], '0', 0) === 0) {
                continue;
            }
            $take = $account['amount'];
            if ($remaining !== null) {
                if (bccomp($remaining, '0', 0) === 0) {
                    break;
                }
                if (bccomp($take, $remaining, 0) > 0) {
                    $take = $remaining;
                }
                $remaining = bcsub($remaining, $take, 0);
            }
            $sources[$address] = $take;
            $total = bcadd($total, $take, 0);
        }
        if (! $sources || ($remaining !== null && bccomp($remaining, '0', 0) > 0)) {
            throw new RuntimeException('Insufficient transferable SPL balance.');
        }
        $destination = $this->account(SolanaTransactionSigner::deriveAssociatedTokenAccount($to, $mint));
        if ($destination !== null && $this->tokenAccount($destination, $to, $mint, $decimals)['state'] !== 'initialized') {
            throw new RuntimeException('Destination token account is frozen.');
        }

        return ['from_address' => $from, 'to_address' => $to, 'token_contract' => $mint, 'decimals' => $decimals,
            'sources' => $sources, 'amount_raw' => $total, 'create_destination' => $destination === null];
    }
}

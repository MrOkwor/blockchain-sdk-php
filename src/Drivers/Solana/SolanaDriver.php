<?php

namespace BlockchainSdk\Drivers\Solana;

use BlockchainSdk\Contracts\NetworkDriverInterface;
use BlockchainSdk\Contracts\SweepStateStoreInterface;
use BlockchainSdk\Crypto\Base58;
use BlockchainSdk\Crypto\Decimal;
use BlockchainSdk\DTOs\Keypair;
use BlockchainSdk\DTOs\TokenBalance;
use BlockchainSdk\DTOs\TransactionReceipt;
use BlockchainSdk\DTOs\TransactionResult;
use BlockchainSdk\Http\RpcClient;
use BlockchainSdk\Services\MemorySweepStateStore;
use RuntimeException;

class SolanaDriver implements NetworkDriverInterface
{
    private SolanaWalletGenerator $generator;

    private SolanaTransactionSigner $signer;

    private RpcClient $rpc;

    private SweepStateStoreInterface $state;

    private int $timeout;

    public function __construct(array $config)
    {
        $this->generator = new SolanaWalletGenerator;
        $this->signer = new SolanaTransactionSigner;
        $this->state = $config['sweep_state_store'] ?? new MemorySweepStateStore;
        $this->timeout = min(30, max(0, (int) ($config['confirmation_timeout'] ?? 10)));
        $this->rpc = $config['rpc_client'] ?? new RpcClient(
            $config['rpc_nodes'] ?? ['https://api.mainnet-beta.solana.com', 'https://solana-mainnet.rpc.extrnode.com'],
            10,
            [],
            $config['verify'] ?? true
        );
    }

    public function generateWallet(): Keypair
    {
        return $this->generator->generateWallet();
    }

    public function validateAddress(string $address): bool
    {
        if (! preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $address)) {
            return false;
        }

        try {
            $bytes = Base58::decode($address);

            return strlen($bytes) === 32;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function getBalance(string $address, ?string $tokenContract = null): TokenBalance
    {
        return (new SolanaTransferPlanner($this->rpc))->balance($address, $tokenContract);
    }

    private function recent(): array
    {
        $value = $this->rpc->call('getLatestBlockhash', [['commitment' => 'confirmed']])['result']['value'] ?? [];
        if (! $this->validateAddress($value['blockhash'] ?? '') || ! is_int($value['lastValidBlockHeight'] ?? null) || $value['lastValidBlockHeight'] <= 0) {
            throw new RuntimeException('Invalid Solana blockhash or validity window.');
        }

        return ['recent_blockhash' => $value['blockhash'], 'expires' => $value['lastValidBlockHeight']];
    }

    private function fee(array $params): string
    {
        $message = base64_encode($this->signer->message($params));

        return SolanaTransferPlanner::unsigned($this->rpc->call('getFeeForMessage', [$message, ['commitment' => 'confirmed']])['result']['value'] ?? null);
    }

    private function rent(int $space): string
    {
        return SolanaTransferPlanner::unsigned($this->rpc->call('getMinimumBalanceForRentExemption', [$space, ['commitment' => 'confirmed']])['result'] ?? null);
    }

    private function required(array $params): string
    {
        $required = bcadd($this->fee($params), $this->rent(0), 0);

        return ($params['create_destination'] ?? false) ? bcadd($required, $this->rent(165), 0) : $required;
    }

    public function sendTransaction(array $params): TransactionResult
    {
        try {
            $key = $params['from_private_key'] ?? $params['private_key'] ?? '';
            $from = $this->generator->privateKeyToAddress($key);
            $to = $params['to'] ?? $params['to_address'];
            $transfer = ! empty($params['token_contract'])
                ? (new SolanaTransferPlanner($this->rpc))->token($from, $to, $params['token_contract'], $params['amount_raw'] ?? null, $params['amount'] ?? '0')
                : ['from_address' => $from, 'to_address' => $to, 'lamports' => $params['lamports'] ?? Decimal::toBaseUnit($params['amount'] ?? '0', 9)];

            return $this->broadcastRawTransaction($this->signer->signTransaction($transfer + $this->recent() + ['private_key' => $key]));
        } catch (\Throwable $e) {
            return new TransactionResult(false, errorMessage: $e->getMessage());
        }
    }

    /** Without a wallet pair only a representative single-signature estimate is possible. */
    public function estimateTokenTransferGasCost(?string $tokenContract = null, ?string $from = null, ?string $to = null): string
    {
        if ($from !== null && $to !== null && $tokenContract !== null) {
            $plan = (new SolanaTransferPlanner($this->rpc))->token($from, $to, $tokenContract, null);
        } else {
            $plan = ['from_address' => Base58::encode(hash('sha256', 'fee-payer', true)), 'to_address' => Base58::encode(hash('sha256', 'destination', true)), 'lamports' => '1'];
            if ($tokenContract !== null) {
                $plan += ['token_contract' => $tokenContract, 'amount_raw' => '1', 'decimals' => 0, 'create_destination' => true];
            }
        }

        return $this->required($plan + $this->recent());
    }

    public function fuelSubWallet(string $masterGasPrivateKey, string $subWalletAddress, ?string $tokenContract = null, ?string $toVaultAddress = null): TransactionResult
    {
        try {
            return $this->state->synchronized('solana:'.$subWalletAddress, function () use ($masterGasPrivateKey, $subWalletAddress, $tokenContract, $toVaultAddress): TransactionResult {
                if ($this->state->get('solana:'.$subWalletAddress)) {
                    return new TransactionResult(false, errorMessage: 'A Solana sweep is pending.');
                }
                if ($attempt = $this->state->get('solana:fund:'.$subWalletAddress)) {
                    return $this->resolve('solana:fund:'.$subWalletAddress, $attempt);
                }

                return $this->fund($masterGasPrivateKey, $subWalletAddress, $this->estimateTokenTransferGasCost($tokenContract, $subWalletAddress, $toVaultAddress), $tokenContract);
            });
        } catch (\Throwable $e) {
            return new TransactionResult(false, errorMessage: $e->getMessage());
        }
    }

    private function fund(string $key, string $wallet, string $required, ?string $mint = null): TransactionResult
    {
        $shortfall = bcsub($required, $this->getBalance($wallet)->balanceRaw, 0);
        if (bccomp($shortfall, '0', 0) <= 0) {
            return new TransactionResult(true);
        }
        $sponsor = $this->generator->privateKeyToAddress($key);
        $account = (new SolanaTransferPlanner($this->rpc))->account($sponsor);
        if ($sponsor === $wallet || ($account['owner'] ?? null) !== SolanaTransactionSigner::SYSTEM || ($account['executable'] ?? null) !== false || ($account['space'] ?? null) !== 0) {
            throw new RuntimeException('Sponsor must be a separate funded system account.');
        }
        $params = ['from_address' => $sponsor, 'to_address' => $wallet, 'lamports' => $shortfall] + $this->recent();
        $minimum = bcadd($shortfall, $this->required($params), 0);
        if (bccomp(SolanaTransferPlanner::unsigned($account['lamports'] ?? null), $minimum, 0) < 0) {
            throw new RuntimeException('Sponsor cannot cover funding, fee and rent reserve.');
        }

        return $this->submit('solana:fund:'.$wallet, $params, $key, ['funding' => true, 'mint' => $mint]);
    }

    public function sweep(string $fromPrivateKey, string $toAddress, ?string $tokenContract = null, ?string $amount = null): TransactionResult
    {
        return $this->trackedSweep($fromPrivateKey, $toAddress, $tokenContract, $amount);
    }

    public function sweepTokenWithGasSponsorship(string $subWalletPrivateKey, string $masterGasPrivateKey, string $toVaultAddress, string $tokenContract, ?string $amount = null): TransactionResult
    {
        return $this->trackedSweep($subWalletPrivateKey, $toVaultAddress, $tokenContract, $amount, $masterGasPrivateKey);
    }

    public function hasPendingSweep(string $address, ?string $mint = null): bool
    {
        $attempt = $this->state->get('solana:'.$address);

        $funding = $this->state->get('solana:fund:'.$address);

        return ($attempt && $attempt['mint'] === $mint) || ($funding && $funding['mint'] === $mint);
    }

    public function hasPendingTransfer(string $address): bool
    {
        return $this->state->get('solana:'.$address) !== null;
    }

    public function completeSweep(string $address, string $hash): void
    {
        $key = 'solana:'.$address;
        $this->state->synchronized($key, function () use ($key, $hash): void {
            if (($this->state->get($key)['hash'] ?? null) === $hash) {
                $this->state->forget($key);
            }
        });
    }

    /** A caller recording attempts must acknowledge terminal results after committing them. */
    public function trackedSweep(string $key, string $to, ?string $mint = null, ?string $amount = null, ?string $sponsor = null, ?callable $record = null): TransactionResult
    {
        try {
            $from = $this->generator->privateKeyToAddress($key);
            $id = 'solana:'.$from;

            return $this->state->synchronized($id, function () use ($key, $to, $mint, $amount, $sponsor, $record, $from, $id): TransactionResult {
                if ($attempt = $this->state->get($id)) {
                    if (($attempt['tracked'] ?? false) && ! $record) {
                        throw new RuntimeException('Pending sweep requires reconciliation by the recording caller.');
                    }
                    if ($attempt['mint'] !== $mint || $attempt['to'] !== $to || $attempt['requested'] !== $amount) {
                        throw new RuntimeException('Another Solana sweep is unresolved.');
                    }
                    if ($record) {
                        $record($attempt);
                    }

                    return $this->resolve($id, $attempt, $record !== null);
                }
                if ($from === $to) {
                    throw new RuntimeException('Cannot sweep a wallet to itself.');
                }
                $fundId = 'solana:fund:'.$from;
                $funding = null;
                if ($previous = $this->state->get($fundId)) {
                    if ($previous['mint'] !== null && $previous['mint'] !== $mint) {
                        throw new RuntimeException('SOL funding for another mint is unresolved.');
                    }
                    $funding = $this->resolve($fundId, $previous);
                    if (! $funding->success) {
                        return $funding;
                    }
                }
                $meta = ['mint' => $mint, 'to' => $to, 'requested' => $amount];
                if ($mint !== null) {
                    $plan = (new SolanaTransferPlanner($this->rpc))->token($from, $to, $mint, $amount) + $this->recent();
                    $required = $this->required($plan);
                    $meta['amount'] = Decimal::fromBaseUnit($plan['amount_raw'], $plan['decimals']);
                    if ($sponsor !== null && ! $funding) {
                        $funding = $this->fund($sponsor, $from, $required, $mint);
                        if (! $funding->success) {
                            return $funding;
                        }
                    }
                    if ($funding?->txHash) {
                        $meta += ['funding_slot' => $funding->receipt->blockNumber, 'sponsorship_tx_hash' => $funding->txHash, 'sponsorship_fee' => $funding->feeSpent()];
                    } elseif (! $funding && bccomp($this->getBalance($from)->balanceRaw, $required, 0) < 0) {
                        throw new RuntimeException('Insufficient SOL for SPL fees and rent.');
                    }
                } else {
                    $plan = ['from_address' => $from, 'to_address' => $to, 'lamports' => '1'] + $this->recent();
                    $available = bcsub($this->getBalance($from)->balanceRaw, $this->fee($plan), 0);
                    $plan['lamports'] = $amount ?? $available;
                    $remaining = bcsub($available, $plan['lamports'], 0);
                    if (bccomp($available, '0', 0) <= 0 || ($remaining !== '0' && bccomp($remaining, $this->rent(0), 0) < 0)) {
                        throw new RuntimeException('Insufficient SOL for sweep and fees.');
                    }
                    $meta['amount'] = Decimal::fromBaseUnit($plan['lamports'], 9);
                }

                return $this->submit($id, $plan, $key, $meta, $record);
            });
        } catch (\Throwable $e) {
            return new TransactionResult(false, errorMessage: $e->getMessage());
        }
    }

    private function submit(string $id, array $plan, string $key, array $meta, ?callable $record = null): TransactionResult
    {
        $signed = $this->signer->signTransaction($plan + ['private_key' => $key]);
        $hash = Base58::encode(substr(base64_decode($signed), 1, 64));
        $attempt = $meta + ['tracked' => $record !== null, 'hash' => $hash, 'expires' => $plan['expires']];
        $this->state->put($id, $attempt);
        if ($this->state->get($id) !== $attempt) {
            throw new RuntimeException('Could not persist Solana signature.');
        }
        if ($record) {
            try {
                $record($attempt);
            } catch (\Throwable $error) {
                $this->state->forget($id);
                throw $error;
            }
        }
        $this->broadcastRawTransaction($signed, $meta['funding_slot'] ?? null);

        return $this->resolve($id, $attempt, $record !== null, true);
    }

    private function resolve(string $id, array $attempt, bool $retain = false, bool $wait = false): TransactionResult
    {
        $hash = $attempt['hash'];
        $receipt = $this->getTransactionReceipt($hash);
        if (! $receipt && $wait && $this->timeout > 0) {
            $receipt = $this->waitForTransactionReceipt($hash, $this->timeout, 500);
        }
        if (! $receipt && ! $this->expired($attempt)) {
            return new TransactionResult(false, $hash, errorMessage: 'Awaiting Solana confirmation.', meta: $attempt + ['pending' => true]);
        }
        if (! $retain) {
            $this->state->forget($id);
        }

        return new TransactionResult($receipt?->isSuccessful ?? false, $hash,
            errorMessage: $receipt ? ($receipt->isSuccessful ? null : 'Solana transaction failed.') : 'Solana transaction expired.',
            meta: $attempt + ['pending' => false], receipt: $receipt);
    }

    private function expired(array $attempt): bool
    {
        try {
            $height = $this->rpc->call('getBlockHeight', [['commitment' => 'finalized']])['result'] ?? null;
            if (! is_int($height) || $height <= $attempt['expires']) {
                return false;
            }
            $statuses = $this->rpc->call('getSignatureStatuses', [[$attempt['hash']], ['searchTransactionHistory' => true]])['result']['value'] ?? null;

            return $statuses === [null];
        } catch (\Throwable) {
            return false;
        }
    }

    public function broadcastRawTransaction(string $signedRawTx, ?int $minimumSlot = null): TransactionResult
    {
        try {
            $res = $this->rpc->call('sendTransaction', [
                $signedRawTx,
                array_filter(['encoding' => 'base64', 'preflightCommitment' => 'confirmed', 'minContextSlot' => $minimumSlot]),
            ]);
            $txHash = $res['result'] ?? null;

            return new TransactionResult(
                success: ! empty($txHash),
                txHash: $txHash,
                rawSignedHex: $signedRawTx
            );
        } catch (\Throwable $e) {
            return new TransactionResult(false, null, $signedRawTx, $e->getMessage());
        }
    }

    public function getIncomingTransactions(string $address, ?string $tokenContract = null, int $decimals = 18, int $limit = 10): array
    {
        $accounts = [];
        if ($tokenContract) {
            $response = $this->rpc->call('getTokenAccountsByOwner', [$address, ['mint' => $tokenContract], ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']]);
            if (! is_array($response['result']['value'] ?? null)) {
                throw new RuntimeException('Solana token accounts are unavailable.');
            }
            foreach ($response['result']['value'] ?? [] as $account) {
                $accounts[$account['pubkey']] = $account['account']['data']['parsed']['info'];
            }
        }
        $signatures = [];
        foreach (array_unique(array_merge([$address], array_keys($accounts))) as $accountAddress) {
            $response = $this->rpc->call('getSignaturesForAddress', [$accountAddress, ['limit' => min(1000, max(1, $limit)), 'commitment' => 'confirmed']]);
            if (! is_array($response['result'] ?? null)) {
                throw new RuntimeException('Solana transaction history is unavailable.');
            }
            foreach ($response['result'] as $signature) {
                if (! empty($signature['signature']) && ($signature['err'] ?? null) === null) {
                    $signatures[$signature['signature']] = true;
                }
            }
        }
        $height = $this->rpc->call('getSlot', [['commitment' => 'confirmed']])['result'] ?? null;
        if (! is_int($height)) {
            throw new RuntimeException('Solana chain slot is unavailable.');
        }
        $transfers = [];
        foreach (array_keys($signatures) as $hash) {
            $transaction = $this->rpc->call('getTransaction', [$hash, ['encoding' => 'jsonParsed', 'maxSupportedTransactionVersion' => 0, 'commitment' => 'confirmed']])['result'] ?? null;
            if (! is_array($transaction) || ! is_array($transaction['meta'] ?? null)
                || ($transaction['meta']['err'] ?? null) !== null || ! isset($transaction['slot'])) {
                continue;
            }
            $message = $transaction['transaction']['message'] ?? [];
            $tokenAccounts = $accounts;
            foreach (array_merge($transaction['meta']['preTokenBalances'] ?? [], $transaction['meta']['postTokenBalances'] ?? []) as $balance) {
                $key = $message['accountKeys'][$balance['accountIndex']] ?? null;
                $key = is_array($key) ? ($key['pubkey'] ?? null) : $key;
                if ($key) {
                    $tokenAccounts[$key] = $balance;
                }
            }
            $instructions = $message['instructions'] ?? [];
            foreach ($transaction['meta']['innerInstructions'] ?? [] as $group) {
                foreach ($group['instructions'] ?? [] as $instruction) {
                    $instructions[] = $instruction;
                }
            }
            foreach ($instructions as $index => $instruction) {
                $parsed = $instruction['parsed'] ?? [];
                $info = $parsed['info'] ?? [];
                if (! in_array($parsed['type'] ?? '', ['transfer', 'transferChecked'], true)) {
                    continue;
                }
                $destination = $info['destination'] ?? '';
                $source = $info['source'] ?? '';
                if ($tokenContract) {
                    $destinationInfo = $tokenAccounts[$destination] ?? [];
                    if (! in_array($instruction['program'] ?? '', ['spl-token', 'spl-token-2022'], true)
                        || ($destinationInfo['mint'] ?? null) !== $tokenContract
                        || ($destinationInfo['owner'] ?? null) !== $address
                        || ($tokenAccounts[$source]['owner'] ?? null) === $address) {
                        continue;
                    }
                    $raw = (string) ($info['tokenAmount']['amount'] ?? $info['amount'] ?? '0');
                    $precision = $decimals;
                    $from = $tokenAccounts[$source]['owner'] ?? $info['authority'] ?? null;
                } else {
                    if (($instruction['program'] ?? '') !== 'system' || $destination !== $address || $source === $address) {
                        continue;
                    }
                    $raw = (string) ($info['lamports'] ?? '0');
                    $precision = 9;
                    $from = $source;
                }
                if (! preg_match('/^[0-9]+$/D', $raw) || bccomp($raw, '0') <= 0) {
                    continue;
                }
                $transfers[] = [
                    'tx_hash' => $hash, 'log_index' => $index, 'block_number' => (int) $transaction['slot'],
                    'from_address' => $from, 'to_address' => $address, 'amount_raw' => $raw,
                    'amount' => Decimal::fromBaseUnit($raw, $precision), 'decimals' => $precision,
                    'confirmations' => max(0, $height - (int) $transaction['slot'] + 1),
                ];
            }
        }

        return $transfers;
    }

    public function getLatestIncomingTxHash(string $address, ?string $tokenContract = null): ?string
    {
        try {
            $res = $this->rpc->call('getSignaturesForAddress', [$address, ['limit' => 5]]);
            $signatures = $res['result'] ?? [];
            if (! empty($signatures[0]['signature'])) {
                return $signatures[0]['signature'];
            }
        } catch (\Throwable $e) {
            // Silently fallback
        }

        return null;
    }

    public function getTransactionReceipt(string $txHash): ?TransactionReceipt
    {
        try {
            $res = $this->rpc->call('getTransaction', [
                $txHash,
                ['encoding' => 'jsonParsed', 'commitment' => 'confirmed', 'maxSupportedTransactionVersion' => 0],
            ]);
            if (! empty($res['result'])) {
                $result = $res['result'];
                $meta = $result['meta'] ?? [];
                $slot = $result['slot'] ?? null;
                if (! is_int($slot) || $slot <= 0 || ! is_array($meta) || ! array_key_exists('err', $meta)
                    || ($result['transaction']['signatures'][0] ?? null) !== $txHash || strlen(Base58::decode($txHash)) !== 64) {
                    return null;
                }
                $feeLamports = SolanaTransferPlanner::unsigned($meta['fee'] ?? null);
                $isSuccessful = $meta['err'] === null;

                return new TransactionReceipt(
                    txHash: $txHash,
                    blockNumber: $slot,
                    gasUsed: $feeLamports,
                    effectiveGasPrice: '1',
                    isSuccessful: $isSuccessful,
                    logs: $meta['logMessages'] ?? [],
                    raw: $result,
                    nativeDecimals: 9
                );
            }
        } catch (\Throwable $e) {
            // Not yet confirmed or RPC error
        }

        return null;
    }

    public function waitForTransactionReceipt(string $txHash, int $timeoutSeconds = 60, int $pollIntervalMs = 2000): TransactionReceipt|array|null
    {
        $startTime = time();
        while ((time() - $startTime) < $timeoutSeconds) {
            $receipt = $this->getTransactionReceipt($txHash);
            if ($receipt !== null) {
                return $receipt;
            }
            usleep($pollIntervalMs * 1000);
        }

        return null;
    }

    public function getRpc(): RpcClient
    {
        return $this->rpc;
    }
}

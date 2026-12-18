<?php

namespace BlockchainSdk\Tests;

use BlockchainSdk\Crypto\Base58;
use BlockchainSdk\Drivers\Solana\SolanaTransactionSigner;
use BlockchainSdk\Drivers\Solana\SolanaWalletGenerator;
use BlockchainSdk\Http\RpcClient;
use BlockchainSdk\Services\MemorySweepStateStore;
use RuntimeException;

final class SolanaRpcFake extends RpcClient
{
    public const USDC = 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v';

    public string $key;

    public string $sponsorKey;

    public string $owner;

    public string $vault;

    public string $sponsor;

    public array $amounts = ['9007199254740993', '7'];

    public ?int $balance = 900000;

    public int $height = 100;

    public array $statuses = [null];

    public array $sent = [];

    public array $savedAtBroadcast = [];

    public bool $missingAccounts = false;

    public array $quotes = [];

    public array $receipts = [];

    public bool $confirm = true;

    public bool $lostResponse = false;

    public array $sponsorAccount = ['owner' => SolanaTransactionSigner::SYSTEM, 'lamports' => 8000000, 'space' => 0, 'executable' => false];

    public ?array $destination = null;

    public MemorySweepStateStore $store;

    public function __construct(public string $mint = self::USDC, public int $decimals = 6)
    {
        $this->store = new MemorySweepStateStore;
        $generator = new SolanaWalletGenerator;
        $this->key = Base58::encode(str_repeat('k', 32));
        $this->owner = $generator->privateKeyToAddress($this->key);
        $this->sponsorKey = Base58::encode(str_repeat('s', 32));
        $this->sponsor = $generator->privateKeyToAddress($this->sponsorKey);
        $this->vault = $generator->privateKeyToAddress(Base58::encode(str_repeat('v', 32)));
    }

    public function config(): array
    {
        return ['rpc_client' => $this, 'sweep_state_store' => $this->store, 'confirmation_timeout' => 0, 'type' => 'solana'];
    }

    public function tokenAccount(string $owner, string $amount): array
    {
        return ['owner' => SolanaTransactionSigner::TOKEN, 'data' => ['parsed' => ['type' => 'account', 'info' => [
            'mint' => $this->mint, 'owner' => $owner, 'state' => 'initialized', 'tokenAmount' => ['amount' => $amount, 'decimals' => $this->decimals],
        ]]]];
    }

    public function call(string $method, array $params = [], int $id = 1): array
    {
        $result = match ($method) {
            'getAccountInfo' => ['value' => match ($params[0]) {
                $this->mint => ['owner' => SolanaTransactionSigner::TOKEN, 'data' => ['parsed' => ['type' => 'mint', 'info' => ['isInitialized' => true, 'decimals' => $this->decimals]]]],
                $this->sponsor => $this->sponsorAccount,
                default => $this->destination,
            }],
            'getTokenAccountsByOwner' => ['value' => $this->missingAccounts ? null : array_map(fn (int $i): array => [
                'pubkey' => Base58::encode(hash('sha256', 'source'.$i, true)), 'account' => $this->tokenAccount($this->owner, $this->amounts[$i]),
            ], array_keys($this->amounts))],
            'getBalance' => ['value' => $this->balance],
            'getLatestBlockhash' => ['value' => ['blockhash' => Base58::encode(str_repeat('b', 32)), 'lastValidBlockHeight' => 150]],
            'getMinimumBalanceForRentExemption' => match ($params[0]) {
                0 => 890880,
                165 => 2039280,
            },
            'getFeeForMessage' => $this->quote($params[0]),
            'sendTransaction' => $this->send($params[0]),
            'getTransaction' => $this->receipts[$params[0]] ?? null,
            'getBlockHeight' => $this->height,
            'getSignatureStatuses' => ['value' => $this->statuses],
            default => throw new RuntimeException($method),
        };

        return ['result' => $result];
    }

    private function quote(string $message): array
    {
        $this->quotes[] = base64_decode($message);

        return ['value' => 7001];
    }

    private function send(string $encoded): string
    {
        $wire = base64_decode($encoded);
        $hash = Base58::encode(substr($wire, 1, 64));
        $attempt = $this->store->get('solana:fund:'.$this->owner) ?? $this->store->get('solana:'.$this->owner);
        $this->savedAtBroadcast[] = $attempt['hash'] ?? null;
        $this->sent[] = $wire;
        if ($this->confirm) {
            $this->confirmHash($hash);
        }
        if ($this->lostResponse) {
            throw new RuntimeException('Disconnected');
        }

        return $hash;
    }

    public function confirmHash(string $hash): void
    {
        $this->receipts[$hash] = ['slot' => 112, 'transaction' => ['signatures' => [$hash]], 'meta' => ['err' => null, 'fee' => 7001]];
    }
}

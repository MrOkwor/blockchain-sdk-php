<?php

namespace BlockchainSdk\Tests;

use BlockchainSdk\Crypto\Base58;
use BlockchainSdk\Drivers\Solana\SolanaDriver;
use BlockchainSdk\Drivers\Solana\SolanaTransactionSigner;
use BlockchainSdk\Services\SweepExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SolanaSweepTest extends TestCase
{
    public static function mints(): array
    {
        return [
            'USDC' => [SolanaRpcFake::USDC, 6],
            'USDT' => ['Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB', 6],
            'PYTH' => ['HZ1JovNiDcBaKhQPPBpdu5jWALVyNYxgYrmETAb335L', 6],
            'JUP' => ['JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN', 6],
            'BONK' => ['DezXAZ8z7PnrnRJjz3wXBoRgixCa6xjnB7YaB1pPB263', 5],
        ];
    }

    #[DataProvider('mints')]
    public function test_sponsors_and_sweeps_real_sources_to_a_new_account(string $mint, int $precision): void
    {
        $rpc = new SolanaRpcFake($mint, $precision);
        $driver = new SolanaDriver($rpc->config());
        $this->assertSame('9007199254741000', $driver->getBalance($rpc->owner, $mint)->balanceRaw);
        $sweep = (new SweepExecutor)->execute($driver, 'solana', $rpc->owner, $rpc->key, $rpc->vault, $mint, null, $rpc->sponsorKey);
        $this->assertTrue($sweep->succeeded(), $sweep->transaction->errorMessage ?? '');
        $this->assertSame('0.000014002', $sweep->totalFeeSpent);
        $this->assertCount(2, $rpc->sent);
        $this->assertSame(890880 + 2039280 + 7001 - 900000, unpack('P', substr($rpc->sent[0], -8))[1]);
        $wire = $rpc->sent[1];
        $message = substr($wire, 65);
        $this->assertSame($rpc->quotes[0], $message);
        $this->assertTrue(sodium_crypto_sign_verify_detached(substr($wire, 1, 64), $message, Base58::decode($rpc->owner)));
        $this->assertSame("\x01\x00\x05\x09", substr($message, 0, 4));
        $keys = array_map([Base58::class, 'encode'], str_split(substr($message, 4, 9 * 32), 32));
        $this->assertSame($rpc->owner, $keys[0]);
        $this->assertSame(Base58::encode(hash('sha256', 'source0', true)), $keys[1]);
        $this->assertSame(Base58::encode(hash('sha256', 'source1', true)), $keys[2]);
        $this->assertSame(SolanaTransactionSigner::deriveAssociatedTokenAccount($rpc->vault, $mint), $keys[3]);
        $this->assertSame($mint, $keys[5]);
        $this->assertSame("\x03\x08\x06\x00\x03\x04\x05\x06\x07\x01\x01".
            "\x07\x04\x01\x05\x03\x00\x0a\x0c".pack('P', 9007199254740993).chr($precision).
            "\x07\x04\x02\x05\x03\x00\x0a\x0c".pack('P', 7).chr($precision), substr($message, 324));
    }

    public function test_derivation_skips_four_on_curve_candidates(): void
    {
        $this->assertSame('JATxese91K7gQQ7Q4EEBGxs2qeqjTtdxziuZaRwTYEwc', SolanaTransactionSigner::deriveAssociatedTokenAccount('3zFqfiRPEoshgaZY7qCcSk6mihDhgnGodBDgqP92stci', SolanaRpcFake::USDC));
    }

    public function test_existing_destination_needs_no_creation_or_top_up_and_partial_amount_is_exact(): void
    {
        $rpc = new SolanaRpcFake;
        $rpc->destination = $rpc->tokenAccount($rpc->vault, '0');
        $result = (new SolanaDriver($rpc->config()))->sweepTokenWithGasSponsorship($rpc->key, $rpc->sponsorKey, $rpc->vault, $rpc->mint, '13');
        $this->assertTrue($result->success, $result->errorMessage ?? '');
        $this->assertCount(1, $rpc->sent);
        $this->assertSame("\x01\x00\x02\x05", substr($rpc->sent[0], 65, 4));
        $this->assertSame(pack('P', 13).chr(6), substr($rpc->sent[0], -9));
    }

    public function test_lost_funding_response_and_pending_transfer_survive_driver_recreation(): void
    {
        $rpc = new SolanaRpcFake;
        $rpc->confirm = false;
        $rpc->lostResponse = true;
        $run = fn () => (new SolanaDriver($rpc->config()))->sweepTokenWithGasSponsorship($rpc->key, $rpc->sponsorKey, $rpc->vault, $rpc->mint);
        $fund = $run();
        $this->assertFalse($fund->success);
        $this->assertTrue($fund->meta['funding']);
        $this->assertSame([$fund->txHash], $rpc->savedAtBroadcast);
        $this->assertSame($fund->txHash, $run()->txHash);
        $this->assertCount(1, $rpc->sent);
        $rpc->confirmHash($fund->txHash);
        $transfer = $run();
        $this->assertTrue($transfer->meta['pending']);
        $this->assertSame([$fund->txHash, $transfer->txHash], $rpc->savedAtBroadcast);
        $rpc->amounts = [];
        $this->assertSame($transfer->txHash, $run()->txHash);
        $rpc->confirmHash($transfer->txHash);
        $this->assertTrue($run()->success);
        $this->assertCount(2, $rpc->sent);
    }

    public function test_expiry_requires_an_absent_signature_and_valid_rpc_status(): void
    {
        $rpc = new SolanaRpcFake;
        $rpc->confirm = false;
        $driver = new SolanaDriver($rpc->config());
        $run = fn () => $driver->sweep($rpc->key, $rpc->vault);
        $result = $run();
        $this->assertSame(892999, unpack('P', substr($rpc->sent[0], -8))[1]);
        $rpc->height = 151;
        $rpc->statuses = [['confirmationStatus' => 'processed']];
        $this->assertTrue($run()->meta['pending']);
        $rpc->statuses = [];
        $this->assertTrue($run()->meta['pending']);
        $rpc->statuses = [null];
        $expired = $run();
        $this->assertFalse($expired->success);
        $this->assertFalse($expired->meta['pending']);
        $this->assertSame($result->txHash, $expired->txHash);
        $this->assertCount(1, $rpc->sent);
        $run();
        $this->assertCount(2, $rpc->sent);
    }

    public function test_invalid_receipt_stays_pending_and_on_chain_failure_stops_funding(): void
    {
        $rpc = new SolanaRpcFake;
        $rpc->confirm = false;
        $driver = new SolanaDriver($rpc->config());
        $run = fn () => $driver->sweepTokenWithGasSponsorship($rpc->key, $rpc->sponsorKey, $rpc->vault, $rpc->mint);
        $hash = $run()->txHash;
        $rpc->confirmHash($hash);
        unset($rpc->receipts[$hash]['meta']['err']);
        $this->assertTrue($run()->meta['pending']);
        $rpc->receipts[$hash]['meta']['err'] = ['InstructionError' => [0, 'InvalidArgument']];
        $this->assertFalse($run()->success);
        $this->assertCount(1, $rpc->sent);
    }

    public static function invalidPlans(): array
    {
        return [
            'wrong program' => ['program'], 'underfunded sponsor' => ['poor'], 'oversized' => ['size'],
            'wrong mint' => ['mint'], 'wrong owner' => ['owner'], 'frozen' => ['state'],
        ];
    }

    #[DataProvider('invalidPlans')]
    public function test_rejects_invalid_plan_before_funding(string $problem): void
    {
        $rpc = new SolanaRpcFake;
        $rpc->balance = 0;
        if ($problem === 'program') {
            $rpc->sponsorAccount['owner'] = SolanaTransactionSigner::TOKEN;
        } elseif ($problem === 'poor') {
            $rpc->sponsorAccount['lamports'] = 3834161;
        } elseif ($problem === 'size') {
            $rpc->amounts = array_fill(0, 25, '1');
        } else {
            $rpc->destination = $rpc->tokenAccount($rpc->vault, '0');
            $rpc->destination['data']['parsed']['info'][$problem] = 'invalid';
        }
        $result = (new SolanaDriver($rpc->config()))->sweepTokenWithGasSponsorship($rpc->key, $rpc->sponsorKey, $rpc->vault, $rpc->mint);
        $this->assertFalse($result->success);
        $this->assertSame([], $rpc->sent);
    }

    public function test_missing_token_accounts_are_not_a_zero_balance(): void
    {
        $rpc = new SolanaRpcFake;
        $rpc->missingAccounts = true;
        $this->expectException(RuntimeException::class);
        (new SolanaDriver($rpc->config()))->getBalance($rpc->owner, $rpc->mint);
    }

    public function test_destination_owner_also_signing_uses_one_writable_payer_key(): void
    {
        $rpc = new SolanaRpcFake;
        $message = (new SolanaTransactionSigner)->message([
            'from_address' => $rpc->owner, 'to_address' => $rpc->owner, 'token_contract' => $rpc->mint,
            'create_destination' => true, 'sources' => [$rpc->vault => '1'], 'decimals' => 6,
            'recent_blockhash' => $rpc->sponsor,
        ]);
        $this->assertSame("\x01\x00\x04\x07", substr($message, 0, 4));
        $this->assertSame(1, substr_count($message, Base58::decode($rpc->owner)));
        $this->assertSame("\x02\x06\x06\x00\x02\x00", substr($message, 260, 6));
    }

    public function test_missing_sol_is_unavailable(): void
    {
        $rpc = new SolanaRpcFake;
        $rpc->balance = null;
        $this->expectException(RuntimeException::class);
        (new SolanaDriver($rpc->config()))->getBalance($rpc->owner);
    }
}

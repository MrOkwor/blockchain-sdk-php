<?php

namespace BlockchainSdk\Tests;

use BlockchainSdk\Crypto\Bech32;
use BlockchainSdk\Drivers\Bitcoin\BitcoinDriver;
use BlockchainSdk\Drivers\Bitcoin\BitcoinTransactionBuilder;
use BlockchainSdk\Drivers\Bitcoin\BitcoinTransactionSigner;
use BlockchainSdk\Drivers\Bitcoin\BitcoinWalletGenerator;
use BlockchainSdk\DTOs\TransactionResult;
use BlockchainSdk\Http\RpcClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BitcoinWithdrawalTest extends TestCase
{
    private const NATIVE = 'bc1qw508d6qejxtdg4y5r3zarvary0c5xw7kv8f3t4';
    private const KEY = '1111111111111111111111111111111111111111111111111111111111111111';

    private static function coin(int $value, int $index = 0): array
    {
        return ['txid' => str_repeat('a', 64), 'vout' => $index, 'value' => $value, 'status' => ['confirmed' => true]];
    }

    private function driver(array $rows, bool $broadcast = true, array $config = []): BitcoinDriver
    {
        $driver = $this->getMockBuilder(BitcoinDriver::class)->setConstructorArgs([$config + ['rpc_nodes' => []]])
            ->onlyMethods(['broadcastRawTransaction'])->getMock();
        $driver->expects($broadcast ? $this->once() : $this->never())->method('broadcastRawTransaction')
            ->willReturnCallback(fn ($raw) => new TransactionResult(true, str_repeat('b', 64), $raw));
        $rpc = $this->createMock(RpcClient::class);
        $rpc->method('get')->willReturn($rows);
        (new \ReflectionProperty(BitcoinDriver::class, 'rpc'))->setValue($driver, $rpc);

        return $driver;
    }

    private function outputs(TransactionResult $result, int $inputs = 1): array
    {
        $this->assertTrue($result->success, $result->errorMessage ?? '');
        $raw = hex2bin($result->rawSignedHex);
        $this->assertSame("\x01\0\0\0\0\x01", substr($raw, 0, 6));
        $this->assertSame($inputs, ord($raw[6]));
        $offset = 7 + 41 * $inputs;
        $count = ord($raw[$offset++]);
        $outputs = [];
        for ($i = 0; $i < $count; $i++) {
            $value = unpack('P', $raw, $offset)[1];
            $offset += 8;
            $length = ord($raw[$offset++]);
            $outputs[] = [$value, bin2hex(substr($raw, $offset, $length))];
            $offset += $length;
        }
        for ($i = 0; $i < $inputs; $i++) {
            $this->assertSame(2, ord($raw[$offset++]));
            $size = ord($raw[$offset++]);
            $this->assertSame(0x30, ord($raw[$offset]));
            $offset += $size;
            $this->assertSame(33, ord($raw[$offset++]));
            $offset += 33;
        }
        $this->assertSame("\0\0\0\0", substr($raw, $offset));

        return $outputs;
    }

    public static function addresses(): iterable
    {
        $program = str_repeat('ab', 32);
        yield 'Legacy' => ['16QbUWztyHiXXyWTgJqP1ymD2KfmAhb7RT', '76a9143b4ef94e28a45a9a1320225c3a3e9850e68dac3b88ac', 34, 546];
        yield 'P2SH' => ['3J98t1WpEZ73CNmQviecrnyiWrnqRhWNLy', 'a914b472a266d0bd89c13706a4132ccfb16f7c3b9fcb87', 32, 540];
        yield 'P2WPKH' => [self::NATIVE, '0014751e76e8199196d454941c45d1b3a323f1433bd6', 31, 294];
        yield 'P2WSH' => [Bech32::encodeSegwit('bc', 0, hex2bin($program)), '0020'.$program, 43, 330];
        yield 'Taproot' => ['bc1p0xlxvlhemja6c4dqv22uapctqupfhlxm9h8z3k2e72q4k9hcz7vqzk5jj0', '512079be667ef9dcbbac55a06295ce870b07029bfcdb2dce28d959f2815b16f81798', 43, 330];
    }

    #[DataProvider('addresses')]
    public function test_signed_payment_and_sweep(string $address, string $script, int $size, int $dust): void
    {
        $driver = $this->driver([self::coin(150000)]);
        $this->assertTrue($driver->validateAddress($address));
        $result = $driver->sendTransaction(['private_key' => self::KEY, 'to' => $address, 'amount' => '0.001']);
        $change = BitcoinTransactionSigner::addressToScriptPubKey((new BitcoinWalletGenerator)->privateKeyToAddress(self::KEY));
        $this->assertSame([[100000, $script], [50000 - 20 * (11 + 68 + $size + 31), $change]], $this->outputs($result));
        $sweep = $this->driver([self::coin(150000), self::coin(50000, 1)])->sweep(self::KEY, $address);
        $this->assertSame([[200000 - 20 * (11 + 136 + $size), $script]], $this->outputs($sweep, 2));
        $this->assertNotNull(BitcoinTransactionSigner::buildUnsignedSegwitTx([self::coin(150000)], $address, $dust, self::NATIVE));
        $this->assertNull(BitcoinTransactionSigner::buildUnsignedSegwitTx([self::coin(150000)], $address, $dust - 1, self::NATIVE));
    }

    public function test_invalid_addresses_fail_before_signing(): void
    {
        $driver = $this->driver([], false);
        $this->assertTrue($driver->validateAddress(strtoupper(self::NATIVE)));
        $v0 = [0, ...array_fill(0, 32, 1)];
        $v1 = [1, ...array_fill(0, 52, 0)];
        foreach (['16QbUWztyHiXXyWTgJqP1ymD2KfmAhb7RU', self::NATIVE.'x', ucfirst(self::NATIVE),
            Bech32::encodeSegwit('tb', 0, str_repeat('a', 20)), Bech32::encodeSegwit('bc', 2, str_repeat('b', 32)),
            Bech32::encodeSegwit('bc', 1, str_repeat('b', 20)), Bech32::encodeSegwit('bc', 0, str_repeat('a', 21)),
            Bech32::encode('bc', $v0, true), Bech32::encode('bc', $v1), Bech32::encode('bc', [...$v0, 0]),
            Bech32::encode('bc', [1, ...array_fill(0, 51, 0), 1], true)] as $bad) {
            $this->assertFalse($driver->validateAddress($bad), $bad);
            $this->assertNull(BitcoinTransactionSigner::addressToScriptPubKey($bad));
            $this->assertFalse($driver->sendTransaction(['amount_sat' => 5000, 'to' => $bad])->success);
        }
    }

    public function test_fixed_amount_with_small_change_and_multiple_inputs(): void
    {
        $params = ['private_key' => self::KEY, 'amount_sat' => 100000, 'to' => self::NATIVE];
        foreach ([102200, 103000, 103113] as $value) {
            $outputs = $this->outputs($this->driver([self::coin($value)])->sendTransaction($params));
            $this->assertCount(1, $outputs);
            $this->assertSame(100000, $outputs[0][0]);
        }
        $this->assertSame(294, $this->outputs($this->driver([self::coin(103114)])->sendTransaction($params))[1][0]);
        $driver = $this->driver([self::coin(101000), self::coin(5000, 1), self::coin(100, 2)]);
        $this->assertSame([100000, 1820], array_column($this->outputs($driver->sendTransaction($params), 2), 0));
    }

    public function test_invalid_inputs_never_reach_broadcast(): void
    {
        $params = ['private_key' => self::KEY, 'to' => self::NATIVE];
        $coin = self::coin(200000);
        foreach ([
            [[$coin, $coin], 'Duplicate'], [[self::coin(-1)], 'Invalid Bitcoin UTXO'],
            [[self::coin(101000)], 'Insufficient BTC'], [[], 'No spendable'],
            [[['status' => ['confirmed' => false]] + $coin], 'No spendable'],
        ] as [$rows, $error]) {
            $result = $this->driver($rows, false)->sendTransaction($params + ['amount_sat' => 100000]);
            $this->assertStringContainsString($error, $result->errorMessage);
        }
        foreach (['0', '-1', '0.000000001', '1e-4', 'not-btc'] as $amount) {
            $result = $this->driver([$coin], false)->sendTransaction($params + ['amount' => $amount]);
            $this->assertStringContainsString('Invalid Bitcoin withdrawal amount', $result->errorMessage);
        }
    }

    public function test_custom_fee_and_dust_policy(): void
    {
        $driver = $this->driver([self::coin(120000)], true, ['fee_rate' => 5]);
        $this->assertSame(19295, $this->outputs($driver->sendTransaction([
            'amount_sat' => 100000, 'private_key' => self::KEY, 'to' => self::NATIVE,
        ]))[1][0]);
        $driver = $this->driver([], false, ['dust_relay_rate' => 4]);
        $this->assertStringContainsString('dust threshold', $driver->sendTransaction([
            'amount_sat' => 391, 'private_key' => self::KEY, 'to' => self::NATIVE,
        ])->errorMessage);
    }

    public function test_rpc_signing_and_broadcast_errors_are_distinct(): void
    {
        $params = ['amount_sat' => 100000, 'private_key' => self::KEY, 'to' => self::NATIVE];
        $driver = $this->driver([], false);
        $rpc = $this->createMock(RpcClient::class);
        $rpc->method('get')->willThrowException(new \RuntimeException('offline'));
        (new \ReflectionProperty(BitcoinDriver::class, 'rpc'))->setValue($driver, $rpc);
        $this->assertStringContainsString('RPC failed', $driver->sendTransaction($params)->errorMessage);

        $driver = $this->driver([self::coin(150000)], false);
        $signer = $this->createMock(BitcoinTransactionSigner::class);
        $signer->method('signTransaction')->willThrowException(new \RuntimeException('sensitive'));
        (new \ReflectionProperty(BitcoinDriver::class, 'signer'))->setValue($driver, $signer);
        $this->assertSame('Bitcoin transaction signing failed.', $driver->sendTransaction($params)->errorMessage);

        $driver = $this->getMockBuilder(BitcoinDriver::class)->setConstructorArgs([['rpc_nodes' => []]])
            ->onlyMethods(['fetchUtxos', 'broadcastRawTransaction'])->getMock();
        $driver->expects($this->once())->method('fetchUtxos')->willReturn([self::coin(150000)]);
        $driver->expects($this->once())->method('broadcastRawTransaction')->willThrowException(new \RuntimeException('offline'));
        $this->assertStringContainsString('broadcast failed', $driver->sendTransaction($params)->errorMessage);
    }

    public function test_compact_size_boundary(): void
    {
        $coins = array_map(fn ($i) => self::coin(10000, $i), range(0, 252));
        $tx = BitcoinTransactionBuilder::build($coins, self::NATIVE, self::NATIVE, null, 1);
        $this->assertSame(2530000 - (13 + 253 * 68 + 31), $tx['outputs'][0]['amount']);
    }
}

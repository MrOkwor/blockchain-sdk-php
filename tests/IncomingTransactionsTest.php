<?php

namespace BlockchainSdk\Tests;

use BlockchainSdk\Crypto\Base58;
use BlockchainSdk\Drivers\Bitcoin\BitcoinDriver;
use BlockchainSdk\Drivers\Evm\EvmDriver;
use BlockchainSdk\Drivers\Evm\EvmWalletGenerator;
use BlockchainSdk\Drivers\Solana\SolanaDriver;
use BlockchainSdk\Drivers\Tron\TronDriver;
use BlockchainSdk\Drivers\Tron\TronWalletGenerator;
use BlockchainSdk\DTOs\TokenBalance;
use BlockchainSdk\DTOs\TransactionReceipt;
use BlockchainSdk\DTOs\TransactionResult;
use BlockchainSdk\Http\RpcClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class IncomingTransactionsTest extends TestCase
{
    private function injectRpc(object $driver, RpcClient $rpc): void
    {
        $reflector = new ReflectionProperty($driver, 'rpc');
        $reflector->setValue($driver, $rpc);
    }

    public function test_erc20_send_resolves_decimals_before_encoding_the_transfer(): void
    {
        $contract = '0x1111111111111111111111111111111111111111';
        $recipient = '0x2222222222222222222222222222222222222222';
        $gasEstimate = null;
        $rpc = $this->createMock(RpcClient::class);
        $rpc->expects($this->exactly(3))
            ->method('call')
            ->willReturnCallback(function (string $method, array $params) use (&$gasEstimate): array {
                if ($method === 'eth_estimateGas') {
                    $gasEstimate = $params[0];

                    throw new \RuntimeException('execution reverted');
                }

                return match ($method) {
                    'eth_gasPrice' => ['result' => '0x1'],
                    'eth_call' => ['result' => '0x'.str_pad('6', 64, '0', STR_PAD_LEFT)],
                };
            });

        $driver = new EvmDriver([]);
        $this->injectRpc($driver, $rpc);
        $driver->sendTransaction([
            'private_key' => '0x'.str_pad('1', 64, '0', STR_PAD_LEFT),
            'to' => $recipient,
            'token_contract' => $contract,
            'amount' => '1',
            'nonce' => 0,
        ]);

        $this->assertSame($contract, $gasEstimate['to']);
        $this->assertSame('0xa9059cbb'.str_pad(substr($recipient, 2), 64, '0', STR_PAD_LEFT).str_pad('f4240', 64, '0', STR_PAD_LEFT), $gasEstimate['data']);
    }

    public function test_evm_estimation_normalizes_user_supplied_calldata(): void
    {
        $data = 'a9059cbb'.str_repeat('0', 128);
        foreach (['', '0x', '0X'] as $prefix) {
            $estimate = null;
            $rpc = $this->createMock(RpcClient::class);
            $rpc->expects($this->once())->method('call')->with('eth_estimateGas')
                ->willReturnCallback(function (string $method, array $params) use (&$estimate): array {
                    $estimate = $params[0]['data'];
                    throw new \RuntimeException('execution reverted');
                });
            $driver = new EvmDriver([]);
            $this->injectRpc($driver, $rpc);
            $driver->sendTransaction([
                'private_key' => str_pad('1', 64, '0', STR_PAD_LEFT),
                'to' => '0x'.str_repeat('1', 40),
                'gas_price' => '1',
                'value' => '0',
                'data' => $prefix.$data,
            ]);
            $this->assertSame('0x'.$data, $estimate);
        }
    }

    #[DataProvider('erc20FeeCases')]
    public function test_erc20_sweep_uses_the_actual_transfer_and_exact_final_quote(
        array $prices, array $balances, array $expectedTopUps, ?string $error = null,
    ): void {
        $key = str_pad('1', 64, '0', STR_PAD_LEFT);
        $sponsor = str_pad('2', 64, '0', STR_PAD_LEFT);
        $generator = new EvmWalletGenerator;
        $sender = $generator->privateKeyToAddress($key);
        $recipient = '0x'.str_repeat('2', 40);
        $token = '0x'.str_repeat('3', 40);
        $data = '0xa9059cbb'.str_pad(substr($recipient, 2), 64, '0', STR_PAD_LEFT).str_pad('64', 64, '0', STR_PAD_LEFT);
        $lastPrice = null;
        $rpc = $this->createMock(RpcClient::class);
        $rpc->method('call')->willReturnCallback(function (string $method, array $args) use ($sender, $token, $data, &$prices, &$balances, &$lastPrice, $error): array {
            if ($method === 'eth_estimateGas') {
                $this->assertSame('0x0', $args[0]['gasPrice']);
                if (! isset($args[0]['data'])) {
                    return ['result' => '0x5208'];
                }
                $this->assertSame(['from' => $sender, 'to' => $token, 'data' => $data, 'value' => '0x0', 'gasPrice' => '0x0'], $args[0]);
                if ($error === 'execution reverted') {
                    throw new \RuntimeException($error);
                }

                return ['result' => $error === 'invalid gas estimate' ? '0x0' : '0x11171']; // 70,001 gas
            }
            if ($method === 'eth_gasPrice') {
                $lastPrice = array_shift($prices);

                return ['result' => $lastPrice];
            }
            if ($method === 'eth_getBalance' && $args[0] === $sender) {
                $this->assertSame('latest', $args[1]);

                return ['result' => array_shift($balances)];
            }
            if ($method === 'eth_getBalance') {
                $this->assertSame('pending', $args[1]);

                return ['result' => $error === 'Sponsor wallet' ? '0x29044' : '0xffffff'];
            }

            throw new \LogicException("Unexpected RPC {$method}");
        });

        $driver = $this->getMockBuilder(EvmDriver::class)->setConstructorArgs([['chain_id' => random_int(100000, PHP_INT_MAX)]])
            ->onlyMethods(['sendTransaction', 'waitForTransactionReceipt'])->getMock();
        (new ReflectionProperty(EvmDriver::class, 'rpc'))->setValue($driver, $rpc);
        $driver->method('waitForTransactionReceipt')->willReturnCallback(
            static fn (string $hash) => new TransactionReceipt($hash, 100, '21000', '1', true, raw: ['status' => '0x1'])
        );
        $attempts = [];
        $driver->method('sendTransaction')->willReturnCallback(function (array $params) use (&$attempts, &$lastPrice, $sender, $token, $data): TransactionResult {
            $this->assertSame((string) hexdec($lastPrice), $params['gas_price']);
            if ($params['to'] === $sender) {
                $params['before_sign']();
                $attempts[] = $params['value'];
                $hash = '0x'.str_repeat(dechex(count($attempts)), 64);
                $params['before_broadcast']($hash);

                return new TransactionResult(true, $hash);
            }
            $this->assertSame($token, $params['to']);
            $this->assertSame($data, $params['data']);
            $this->assertSame(84002, $params['gas_limit']);

            return new TransactionResult(true, 'sweep');
        });

        $result = $driver->sweepTokenWithGasSponsorship($key, $sponsor, $recipient, $token, '100');
        $this->assertSame($expectedTopUps, $attempts);
        if ($error === null) {
            $this->assertSame('sweep', $result->txHash);
        } else {
            $this->assertFalse($result->success);
            $this->assertStringContainsString($error, $result->errorMessage);
        }
    }

    public static function erc20FeeCases(): array
    {
        return [
            'over 65k with existing ETH' => [['0x2', '0x2'], ['0x64', '0x29044'], ['167904']],
            'higher price after funding' => [['0x2', '0x3', '0x3'], ['0x64', '0x29044', '0x3d866'], ['167904', '84002']],
            'bounded increases' => [['0x2', '0x3', '0x4'], ['0x64', '0x29044', '0x3d866'], ['167904', '84002'], 'Deposit wallet'],
            'insufficient sponsor' => [['0x2'], ['0x0'], [], 'Sponsor wallet'],
            'bad estimate' => [[], [], [], 'invalid gas estimate'],
            'bad price' => [['0x0'], [], [], 'invalid gas price'],
            'reverted estimation' => [[], [], [], 'execution reverted'],
        ];
    }

    public function test_erc20_unresolved_funding_prevents_a_second_top_up(): void
    {
        $key = str_pad('1', 64, '0', STR_PAD_LEFT);
        $sponsor = str_pad('2', 64, '0', STR_PAD_LEFT);
        $recipient = '0x'.str_repeat('2', 40);
        $token = '0x'.str_repeat('3', 40);
        $chain = random_int(100000, PHP_INT_MAX);
        $sender = (new EvmWalletGenerator)->privateKeyToAddress($key);
        $file = sys_get_temp_dir().DIRECTORY_SEPARATOR.'blockchainsdk_evm_funding_'.$chain.'_'.strtolower($sender).'.state';
        $hash = '0x'.str_repeat('b', 64);
        $rpc = $this->createMock(RpcClient::class);
        $rpc->method('call')->willReturnCallback(static fn (string $method, array $args): array => match ($method) {
            'eth_estimateGas' => ['result' => '0x11171'],
            'eth_gasPrice' => ['result' => '0x2'],
            'eth_getBalance' => ['result' => $args[1] === 'pending' ? '0xffffff' : '0x0'],
            'eth_getTransactionReceipt' => ['result' => null],
        });
        $driver = $this->getMockBuilder(EvmDriver::class)->setConstructorArgs([['chain_id' => $chain]])
            ->onlyMethods(['sendTransaction', 'waitForTransactionReceipt'])->getMock();
        (new ReflectionProperty(EvmDriver::class, 'rpc'))->setValue($driver, $rpc);
        $driver->expects($this->once())->method('sendTransaction')->willReturnCallback(static function (array $params) use ($hash): TransactionResult {
            $params['before_broadcast']($hash);

            return new TransactionResult(true, $hash);
        });
        $driver->expects($this->once())->method('waitForTransactionReceipt')->with($hash)->willReturn(null);

        try {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $result = $driver->sweepTokenWithGasSponsorship($key, $sponsor, $recipient, $token, '100');
                $this->assertFalse($result->success);
                $this->assertStringContainsString("Gas funding {$hash} is unresolved.", $result->errorMessage);
            }
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function test_evm_reuses_the_pending_nonce_after_a_rejected_broadcast(): void
    {
        $broadcasts = [];
        $rpc = $this->createMock(RpcClient::class);
        $rpc->method('call')->willReturnCallback(function (string $method, array $params) use (&$broadcasts): array {
            switch ($method) {
                case 'eth_getTransactionCount':
                    $this->assertSame('pending', $params[1]);

                    return ['result' => '0x7'];
                case 'eth_sendRawTransaction':
                    $broadcasts[] = $params[0];
                    if (count($broadcasts) === 1) {
                        throw new \RuntimeException('Rejected by node');
                    }

                    return ['result' => '0xaccepted'];
                case 'eth_gasPrice':
                    return ['result' => '0x1'];
                default:
                    return ['result' => null];
            }
        });

        $driver = new EvmDriver([]);
        $this->injectRpc($driver, $rpc);
        $params = [
            'private_key' => '0x'.str_pad('1', 64, '0', STR_PAD_LEFT),
            'to' => '0x2222222222222222222222222222222222222222',
            'value' => '1',
            'gas_limit' => 21000,
        ];

        $first = $driver->sendTransaction($params);
        $this->assertFalse($first->success);
        $this->assertArrayHasKey('candidate_tx_hash', $first->meta);
        $this->assertTrue($driver->sendTransaction($params)->success);
        $this->assertCount(2, $broadcasts);
        $this->assertSame($broadcasts[0], $broadcasts[1]);
    }

    public function test_tron_records_signed_funding_before_broadcast(): void
    {
        $address = Base58::encodeCheck(hex2bin('418840e6c55b9ada3265940315e6b7201a1d07f772'));
        $rawHex = '0a02abcd';
        $hash = hash('sha256', hex2bin($rawHex));
        $recorded = null;
        $rpc = $this->createMock(RpcClient::class);
        $rpc->expects($this->exactly(2))->method('post')
            ->willReturnCallback(function (string $method, array $body) use (&$recorded, $rawHex, $hash): array {
                if ($method === 'wallet/createtransaction') {
                    return ['raw_data_hex' => $rawHex];
                }

                $this->assertSame('wallet/broadcasttransaction', $method);
                $this->assertSame($recorded, $body);

                return ['result' => true, 'txid' => $hash];
            });

        $driver = new TronDriver([]);
        $this->injectRpc($driver, $rpc);
        $result = $driver->sendTransaction([
            'from_private_key' => str_pad('1', 64, '0', STR_PAD_LEFT),
            'to' => $address,
            'amount_sun' => '100',
            'before_broadcast' => function (string $id, string $signed) use (&$recorded, $hash): void {
                $this->assertSame($hash, $id);
                $recorded = json_decode($signed, true, flags: JSON_THROW_ON_ERROR);
                $this->assertNotEmpty($recorded['signature']);
            },
        ]);

        $this->assertTrue($result->success);
        $this->assertSame($hash, $result->txHash);
    }

    #[DataProvider('tronSweepCases')]
    public function test_tron_sweep_checks_activation_simulation_and_funding(
        bool $inactive, array $returnValue, string $execution, bool $matches, bool $pending, array $amounts, bool $success
    ): void {
        $key = str_pad('1', 64, '0', STR_PAD_LEFT);
        $hex = '418840e6c55b9ada3265940315e6b7201a1d07f772';
        $address = Base58::encodeCheck(hex2bin($hex));
        $sender = (new TronWalletGenerator)->privateKeyToAddress($key);
        $senderHex = bin2hex(Base58::decodeCheck($sender));
        $event = [
            'address' => substr($hex, 2),
            'topics' => [
                'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
                str_pad(substr($senderHex, 2), 64, '0', STR_PAD_LEFT),
                str_pad(substr($hex, 2), 64, '0', STR_PAD_LEFT),
            ],
            'data' => str_pad($matches ? 'f4240' : 'f4241', 64, '0', STR_PAD_LEFT),
        ];
        $rpc = $this->createMock(RpcClient::class);
        $rpc->method('get')->willReturn(['chainParameter' => [
            ['key' => 'getEnergyFee', 'value' => 100],
            ['key' => 'getTransactionFee', 'value' => 1000],
        ]]);
        $order = [];
        $rpc->method('post')->willReturnCallback(static function (string $method) use (&$order, $inactive, $senderHex, $returnValue, $execution, $event): array {
            $order[] = $method;

            return match ($method) {
                'wallet/getaccount' => $inactive ? [] : ['address' => $senderHex],
                'wallet/triggerconstantcontract' => [
                    'result' => ['result' => true],
                    'energy_used' => 10000,
                    'constant_result' => $returnValue,
                    'transaction' => ['raw_data_hex' => str_repeat('ab', 250), 'ret' => [['contractRet' => $execution]]],
                    'logs' => [$event],
                ],
                'wallet/getaccountresource' => ['EnergyLimit' => 9000, 'freeNetLimit' => 600],
            };
        });

        $driver = $this->getMockBuilder(TronDriver::class)->setConstructorArgs([[]])
            ->onlyMethods(['getBalance', 'sendTransaction', 'waitForTransactionReceipt'])->getMock();
        (new ReflectionProperty(TronDriver::class, 'rpc'))->setValue($driver, $rpc);
        $driver->method('getBalance')->willReturn(new TokenBalance('TRX', '100000', '0.1', 6));
        $driver->method('waitForTransactionReceipt')->willReturnCallback(static function () use (&$order, $pending) {
            $order[] = 'funding-receipt';

            return $pending ? null : new TransactionReceipt('funding', 1, '0', '1', true);
        });
        $funding = [];
        $driver->expects($this->exactly(count($amounts) + (int) $success))->method('sendTransaction')
            ->willReturnCallback(function (array $params) use (&$funding): TransactionResult {
                if (isset($params['amount_sun'])) {
                    $funding[] = $params['amount_sun'];

                    return new TransactionResult(true, 'funding');
                }
                $this->assertSame(1150000, $params['fee_limit']);

                return new TransactionResult(true, 'sweep');
            });

        $result = $driver->sweepTokenWithGasSponsorship($key, $key, $address, $address, '1000000');
        $this->assertSame($success, $result->success);
        $this->assertSame($amounts, $funding);
        if ($inactive && $success) {
            $this->assertSame(['wallet/getaccount', 'funding-receipt', 'wallet/triggerconstantcontract'], array_slice($order, 0, 3));
        }

        $confirmed = new TransactionReceipt('sweep', 1, '0', '1', true, [$event], ['receipt' => ['result' => 'SUCCESS']]);
        $this->assertSame($matches, $driver->confirmsTokenSweep($confirmed, $address, $sender, $address, '1000000'));
    }

    public static function tronSweepCases(): array
    {
        return [
            'activate before estimating, empty return' => [true, [], 'SUCCESS', true, false, ['1', '150000'], true],
            'active, zero return' => [false, [str_repeat('0', 64)], 'SUCCESS', true, false, ['150000'], true],
            'revert with matching event' => [false, [], 'REVERT', true, false, [], false],
            'mismatched amount' => [false, [], 'SUCCESS', false, false, [], false],
            'pending activation' => [true, [], 'SUCCESS', true, true, ['1'], false],
        ];
    }

    public function test_tron_driver_detects_incoming_trc20_token_transfers(): void
    {
        $rpc = $this->createMock(RpcClient::class);

        $recipientHex = '418840e6c55b9ada3265940315e6b7201a1d07f772';
        $recipientBase58 = Base58::encodeCheck(hex2bin($recipientHex));
        $senderHex = '414321432143214321432143214321432143214321';
        $contractHex = '41a614f803b6fd780986a42c78ec9c7f77e6ded13c';
        $contractBase58 = Base58::encodeCheck(hex2bin($contractHex));

        $rpc->expects($this->any())
            ->method('post')
            ->willReturnCallback(function (string $path) use ($recipientHex, $senderHex, $contractHex) {
                if ($path === 'wallet/getnowblock') {
                    return [
                        'block_header' => [
                            'raw_data' => [
                                'number' => 1000,
                            ],
                        ],
                    ];
                }

                if ($path === 'wallet/gettransactioninfobyid') {
                    $logSender = str_pad(substr($senderHex, 2), 64, '0', STR_PAD_LEFT);
                    $logRecipient = str_pad(substr($recipientHex, 2), 64, '0', STR_PAD_LEFT);

                    return [
                        'id' => '0x_tron_token_tx_1',
                        'blockNumber' => 990,
                        'receipt' => ['result' => 'SUCCESS'],
                        'log' => [
                            [
                                'address' => $contractHex,
                                'topics' => [
                                    'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
                                    $logSender,
                                    $logRecipient,
                                ],
                                'data' => '0000000000000000000000000000000000000000000000000000000005f5e100', // 100,000,000 (100 USDT)
                            ],
                        ],
                    ];
                }

                return [];
            });

        $rpc->expects($this->any())
            ->method('get')
            ->willReturnCallback(function (string $path) {
                if (str_contains($path, 'transactions/trc20')) {
                    return [
                        'success' => true,
                        'data' => [
                            ['transaction_id' => '0x_tron_token_tx_1'],
                        ],
                    ];
                }

                return [];
            });

        $driver = new TronDriver([]);
        $this->injectRpc($driver, $rpc);
        $transfers = $driver->getIncomingTransactions($recipientBase58, $contractBase58, 6, 5);

        $this->assertCount(1, $transfers);
        $this->assertSame('0x_tron_token_tx_1', $transfers[0]['tx_hash']);
        $this->assertSame('0x_tron_token_tx_1', $driver->getLatestIncomingTxHash($recipientBase58, $contractBase58));
        $this->assertSame('100.000000', (string) $transfers[0]['amount']);
        $this->assertSame(11, $transfers[0]['confirmations']);
        $this->assertSame(990, $transfers[0]['block_number']);
        $this->assertSame($recipientBase58, $transfers[0]['to_address']);
    }

    public function test_tron_driver_detects_native_trx_transfers(): void
    {
        $rpc = $this->createMock(RpcClient::class);

        $recipientHex = '418840e6c55b9ada3265940315e6b7201a1d07f772';
        $recipientBase58 = Base58::encodeCheck(hex2bin($recipientHex));
        $senderHex = '414321432143214321432143214321432143214321';

        $rpc->expects($this->any())
            ->method('post')
            ->willReturnCallback(function (string $path) {
                if ($path === 'wallet/getnowblock') {
                    return [
                        'block_header' => [
                            'raw_data' => [
                                'number' => 2000,
                            ],
                        ],
                    ];
                }

                if ($path === 'wallet/gettransactioninfobyid') {
                    return [
                        'id' => '0x_tron_native_tx_1',
                        'blockNumber' => 1995,
                        'receipt' => ['result' => 'SUCCESS'],
                    ];
                }

                return [];
            });

        $rpc->expects($this->any())
            ->method('get')
            ->willReturnCallback(function (string $path) use ($recipientHex, $senderHex) {
                if (str_contains($path, '/transactions')) {
                    return [
                        'success' => true,
                        'data' => [
                            [
                                'txID' => '0x_tron_native_tx_1',
                                'raw_data' => [
                                    'contract' => [
                                        [
                                            'type' => 'TransferContract',
                                            'parameter' => [
                                                'value' => [
                                                    'amount' => 50000000, // 50 TRX
                                                    'owner_address' => $senderHex,
                                                    'to_address' => $recipientHex,
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ];
                }

                return [];
            });

        $driver = new TronDriver([]);
        $this->injectRpc($driver, $rpc);
        $transfers = $driver->getIncomingTransactions($recipientBase58, null, 6, 5);

        $this->assertCount(1, $transfers);
        $this->assertSame('0x_tron_native_tx_1', $transfers[0]['tx_hash']);
        $this->assertSame('50.000000', (string) $transfers[0]['amount']);
        $this->assertSame(6, $transfers[0]['confirmations']);
        $this->assertSame(1995, $transfers[0]['block_number']);
    }

    public function test_solana_driver_detects_spl_token_transfers(): void
    {
        $rpc = $this->createStub(RpcClient::class);

        $tokenAccount = 'SolTokenAccount11111111111111111111111111111';
        $ownerAddress = 'SolOwnerAddress11111111111111111111111111111';
        $mintContract = 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v';

        $rpc->method('call')
            ->willReturnCallback(function (string $method) use ($tokenAccount, $ownerAddress, $mintContract) {
                if ($method === 'getTokenAccountsByOwner') {
                    return [
                        'result' => [
                            'value' => [
                                [
                                    'pubkey' => $tokenAccount,
                                    'account' => [
                                        'data' => [
                                            'parsed' => [
                                                'info' => [
                                                    'mint' => $mintContract,
                                                    'owner' => $ownerAddress,
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ];
                }

                if ($method === 'getSignaturesForAddress') {
                    return [
                        'result' => [
                            ['signature' => 'sol_spl_sig_1', 'err' => null],
                        ],
                    ];
                }

                if ($method === 'getSlot') {
                    return [
                        'result' => 250,
                    ];
                }

                if ($method === 'getTransaction') {
                    return [
                        'result' => [
                            'slot' => 240,
                            'meta' => ['err' => null, 'innerInstructions' => []],
                            'transaction' => [
                                'message' => [
                                    'instructions' => [
                                        [
                                            'program' => 'spl-token',
                                            'parsed' => [
                                                'type' => 'transferChecked',
                                                'info' => [
                                                    'destination' => $tokenAccount,
                                                    'source' => 'sender_token_account',
                                                    'mint' => $mintContract,
                                                    'tokenAmount' => [
                                                        'amount' => '15000000',
                                                        'decimals' => 6,
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ];
                }

                return [];
            });

        $driver = new SolanaDriver([]);
        $this->injectRpc($driver, $rpc);
        $transfers = $driver->getIncomingTransactions($ownerAddress, $mintContract, 6, 5);

        $this->assertCount(1, $transfers);
        $this->assertSame('sol_spl_sig_1', $transfers[0]['tx_hash']);
        $this->assertSame('15.000000', (string) $transfers[0]['amount']);
        $this->assertSame(11, $transfers[0]['confirmations']);
        $this->assertSame(240, $transfers[0]['block_number']);
    }

    public function test_solana_driver_detects_native_sol_transfers(): void
    {
        $rpc = $this->createStub(RpcClient::class);
        $ownerAddress = 'SolOwnerAddress11111111111111111111111111111';

        $rpc->method('call')
            ->willReturnCallback(function (string $method) use ($ownerAddress) {
                if ($method === 'getSignaturesForAddress') {
                    return [
                        'result' => [
                            ['signature' => 'sol_native_sig_1', 'err' => null],
                        ],
                    ];
                }

                if ($method === 'getSlot') {
                    return [
                        'result' => 300,
                    ];
                }

                if ($method === 'getTransaction') {
                    return [
                        'result' => [
                            'slot' => 295,
                            'meta' => [
                                'err' => null,
                                'innerInstructions' => [
                                    [
                                        'index' => 0,
                                        'instructions' => [
                                            [
                                                'program' => 'system',
                                                'parsed' => [
                                                    'type' => 'transfer',
                                                    'info' => [
                                                        'destination' => $ownerAddress,
                                                        'source' => 'sol_sender_account',
                                                        'lamports' => 2500000000, // 2.5 SOL
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            'transaction' => [
                                'message' => [
                                    'instructions' => [],
                                ],
                            ],
                        ],
                    ];
                }

                return [];
            });

        $driver = new SolanaDriver([]);
        $this->injectRpc($driver, $rpc);
        $transfers = $driver->getIncomingTransactions($ownerAddress, null, 9, 5);

        $this->assertCount(1, $transfers);
        $this->assertSame('sol_native_sig_1', $transfers[0]['tx_hash']);
        $this->assertSame(0, $transfers[0]['log_index']);
        $this->assertSame('2.500000000', (string) $transfers[0]['amount']);
        $this->assertSame(6, $transfers[0]['confirmations']);
    }

    public function test_bitcoin_driver_detects_incoming_transfers_and_excludes_change(): void
    {
        $rpc = $this->createMock(RpcClient::class);
        $recipient = 'bc1q_btc_deposit_address';

        $rpc->expects($this->any())
            ->method('get')
            ->willReturnCallback(function (string $path) use ($recipient) {
                if ($path === 'blocks') {
                    return [
                        [
                            'height' => 850000,
                        ],
                    ];
                }

                if ($path === "address/{$recipient}/txs") {
                    return [
                        [
                            'txid' => 'btc_valid_incoming_1',
                            'status' => [
                                'confirmed' => true,
                                'block_height' => 849995,
                            ],
                            'vin' => [
                                [
                                    'prevout' => [
                                        'scriptpubkey_address' => 'bc1q_external_sender',
                                        'value' => 100000000,
                                    ],
                                ],
                            ],
                            'vout' => [
                                [
                                    'scriptpubkey_address' => 'bc1q_change_back_to_sender',
                                    'value' => 70000000,
                                ],
                                [
                                    'scriptpubkey_address' => $recipient,
                                    'value' => 30000000, // 0.3 BTC
                                ],
                            ],
                        ],
                        [
                            'txid' => 'btc_outgoing_change_ignored',
                            'status' => [
                                'confirmed' => true,
                                'block_height' => 849990,
                            ],
                            'vin' => [
                                [
                                    'prevout' => [
                                        'scriptpubkey_address' => $recipient,
                                        'value' => 50000000,
                                    ],
                                ],
                            ],
                            'vout' => [
                                [
                                    'scriptpubkey_address' => $recipient,
                                    'value' => 20000000,
                                ],
                            ],
                        ],
                    ];
                }

                return [];
            });

        $driver = new BitcoinDriver([]);
        $this->injectRpc($driver, $rpc);
        $transfers = $driver->getIncomingTransactions($recipient, null, 8, 5);

        $this->assertCount(1, $transfers);
        $this->assertSame('btc_valid_incoming_1', $transfers[0]['tx_hash']);
        $this->assertSame(1, $transfers[0]['log_index']);
        $this->assertSame('0.30000000', (string) $transfers[0]['amount']);
        $this->assertSame(6, $transfers[0]['confirmations']);
    }
}

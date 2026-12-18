<?php

namespace BlockchainSdk\Laravel\Commands;

use App\Models\BlockchainSdkDeposit;
use App\Models\BlockchainSdkSweep;
use App\Models\BlockchainSdkWallet;
use BlockchainSdk\Drivers\Solana\SolanaDriver;
use BlockchainSdk\Drivers\Solana\SolanaWalletGenerator;
use BlockchainSdk\Drivers\Tron\TronDriver;
use BlockchainSdk\DTOs\TransactionReceipt;
use BlockchainSdk\DTOs\TransactionResult;
use BlockchainSdk\Laravel\Events\WalletSwept;
use BlockchainSdk\Laravel\Facades\Blockchain;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SweepCommand extends Command
{
    protected $signature = 'blockchainsdk:sweep 
                            {network? : Target blockchain network (ethereum, bsc, polygon, arbitrum, solana, bitcoin, tron, etc.)} 
                            {--network= : Target blockchain network} 
                            {--token= : Optional token symbol or contract address} 
                            {--sponsor : Automatically sponsor/fuel native gas from master gas station if sub-wallet is dry}
                            {--credit : Automatically record sweep in database and dispatch WalletSwept event to give value to user}
                            {--all : Sweep all tokens first, then sweep native balance last}';

    protected $description = 'Sweep customer sub-wallet balances into central cold/master vaults';

    public function handle(): int
    {
        $network = strtolower($this->argument('network') ?? $this->option('network') ?? config('blockchainsdk.default', 'ethereum'));
        $tokenInput = $this->option('token');
        $shouldSponsor = (bool) $this->option('sponsor');
        $shouldCredit = (bool) $this->option('credit');

        $walletModel = config('blockchainsdk.models.wallet', BlockchainSdkWallet::class);
        $sweepModel = config('blockchainsdk.models.sweep', BlockchainSdkSweep::class);
        $depositModel = config('blockchainsdk.models.deposit', BlockchainSdkDeposit::class);

        if (! class_exists($walletModel) || ! class_exists($sweepModel)) {
            $this->error("BlockchainSdk models not found. Run 'php artisan vendor:publish --tag=blockchainsdk-models'");

            return self::FAILURE;
        }

        if ($this->option('all')) {
            $this->info("Executing ordered token-first sweep for network [{$network}]...");

            // Phase 1: Sweep all enabled tokens first
            $tokens = Blockchain::getSupportedTokens($network, true);
            foreach ($tokens as $sym => $token) {
                $tokenSymbol = is_string($sym) ? $sym : ($token['symbol'] ?? 'TOKEN');
                $this->line("Sweeping token [{$tokenSymbol}]...");
                $this->call('blockchainsdk:sweep', array_filter([
                    'network' => $network,
                    '--token' => $tokenSymbol,
                    '--sponsor' => $shouldSponsor,
                    '--credit' => $shouldCredit,
                ]));
            }

            // Phase 2: Sweep native currency last
            $this->line("Sweeping native currency for [{$network}]...");

            return $this->call('blockchainsdk:sweep', array_filter([
                'network' => $network,
                '--credit' => $shouldCredit,
            ]));
        }

        $masterVault = Blockchain::getMasterWallet($network);
        if (! $masterVault) {
            $this->error("No master vault wallet configured for network [{$network}]. Set BLOCKCHAIN_MASTER_".strtoupper($network)." in .env or run: php artisan blockchainsdk:generate-master-wallets {$network}");

            return self::FAILURE;
        }

        $gasKey = $shouldSponsor ? Blockchain::getMasterGasKey($network) : null;
        if ($shouldSponsor && ! $gasKey) {
            $this->warn('Automated gas sponsorship requested (--sponsor), but no BLOCKCHAIN_GAS_KEY_'.strtoupper($network).' is configured.');
        }

        $driver = Blockchain::driver($network);
        $networkType = config('blockchainsdk.networks.'.$network.'.type', $network);
        $requiresFinality = in_array($networkType, ['xrp', 'litecoin'], true);
        $tokenContract = null;
        $tokenSymbol = 'NATIVE';

        if ($tokenInput) {
            $tokenInfo = Blockchain::findToken($network, $tokenInput, false);
            if ($tokenInfo) {
                $status = $tokenInfo['status'] ?? 'enabled';
                if ($status !== 'enabled' && $status !== true) {
                    $this->error("Token [{$tokenInfo['symbol']}] is currently disabled for sweeping on network [{$network}].");

                    return self::FAILURE;
                }

                $tokenContract = $tokenInfo['contract'] ?? $tokenInput;
                $tokenSymbol = $tokenInfo['symbol'] ?? 'TOKEN';
                $this->line("Target Token: <fg=yellow>{$tokenInfo['name']} ({$tokenSymbol})</> - Status: <fg=green>Enabled</> - Contract: {$tokenContract}");
            } else {
                $tokenContract = $tokenInput;
                $tokenSymbol = 'TOKEN';
                $this->line("Target Contract: <fg=yellow>{$tokenContract}</>");
            }
        } else {
            $this->line('Target Asset: <fg=green>Native Currency</>');
        }

        $this->line("Destination Master Vault: <fg=cyan>{$masterVault}</>");

        $wallets = $walletModel::where('network', $network)
            ->where('is_active', true)
            ->get();

        if ($wallets->isEmpty()) {
            $this->line("No active wallets found for network [{$network}].");

            return self::SUCCESS;
        }

        $this->line("Scanning {$wallets->count()} active sub-wallets on [{$network}]...");

        $sweptCount = 0;
        $isTron = $driver instanceof TronDriver;
        $tronToken = $isTron && $tokenContract !== null;
        $requiresConfirmedRecord = $requiresFinality || $tronToken;
        $tronContracts = $isTron ? array_column(Blockchain::getSupportedTokens($network), 'contract') : [];

        foreach ($wallets as $wallet) {
            $tronKey = 'blockchainsdk:tron-sweep:'.hash('sha256', $network.':'.$wallet->address);
            $lock = $driver instanceof SolanaDriver ? Cache::lock('blockchainsdk:solana-command:'.$wallet->address, 600) : ($isTron ? Cache::lock($tronKey.':lock', 600) : null);
            if ($lock && ! $lock->get()) {
                continue;
            }

            try {
                if ($driver instanceof SolanaDriver) {
                    if ($this->sweepSolana($driver, $wallet, $network, $masterVault, $tokenContract, $tokenSymbol, $gasKey, $sweepModel, $depositModel, $shouldCredit)) {
                        $sweptCount++;
                    }

                    continue;
                }
                $pendingTransfer = $isTron ? Cache::get($tronKey.':transfer') : null;
                $pendingFunding = $isTron ? Cache::get($tronKey.':funding') : null;
                if ($isTron && ! $tronToken) {
                    $hasTokens = false;
                    foreach ($tronContracts as $contract) {
                        if ($contract && bccomp($driver->getBalance($wallet->address, $contract)->balanceRaw, '0', 0) > 0) {
                            $hasTokens = true;
                            break;
                        }
                    }
                    if ($pendingTransfer || $pendingFunding || $hasTokens) {
                        $this->warn("Keeping TRX on [{$wallet->address}] until its token sweep completes.");

                        continue;
                    }
                }
                if ($pendingTransfer && ($pendingTransfer['contract'] !== $tokenContract || $pendingTransfer['vault'] !== $masterVault)) {
                    $this->warn('A different TRC-20 sweep for this wallet is unresolved.');

                    continue;
                }
                $balance = $driver->getBalance($wallet->address, $tokenContract);
                $balanceAmount = $requiresConfirmedRecord ? $balance->balanceFormatted : (float) $balance->balanceFormatted;

                $empty = $requiresFinality ? bccomp((string) $balanceAmount, '0', $balance->decimals) <= 0 : $balanceAmount <= 0;
                if ($empty && ! $pendingTransfer && ! $pendingFunding && ! ($requiresFinality && $driver->hasPendingSweep($wallet->address, $tokenContract))) {
                    continue;
                }

                $this->info("Found balance: {$balanceAmount} {$tokenSymbol} on [{$wallet->address}]. Sweeping...");

                if ($tronToken) {
                    if ($pendingFunding && ! $this->checkTronAttempt($driver, $pendingFunding)) {
                        $this->warn("TRX funding {$pendingFunding['hash']} is awaiting confirmation.");

                        continue;
                    }
                    if ($pendingFunding) {
                        Cache::forget($tronKey.':funding');
                    }

                    $amountRaw = $pendingTransfer['amount'] ?? $balance->balanceRaw;
                    if ($pendingTransfer) {
                        $tronReceipt = $this->checkTronAttempt($driver, $pendingTransfer);
                        if (! $tronReceipt) {
                            $this->warn("TRC-20 sweep {$pendingTransfer['hash']} is awaiting confirmation.");

                            continue;
                        }
                        if (! $tronReceipt->isSuccessful) {
                            Cache::forget($tronKey.':transfer');
                            $this->warn('TRC-20 sweep reverted.');

                            continue;
                        }
                        $result = new TransactionResult(true, $pendingTransfer['hash']);
                        $balanceAmount = $pendingTransfer['formatted'];
                    } else {
                        $tronReceipt = null;
                        $result = $driver->sweepTokenWithTrackedGasSponsorship(
                            $wallet->private_key,
                            $gasKey,
                            $masterVault,
                            $tokenContract,
                            fn (string $hash, string $signed) => $this->recordTronAttempt($tronKey.':funding', ['hash' => $hash, 'signed' => $signed]),
                            $amountRaw,
                            fn (string $hash, string $signed) => $this->recordTronAttempt($tronKey.':transfer', [
                                'hash' => $hash, 'signed' => $signed, 'contract' => $tokenContract, 'vault' => $masterVault,
                                'amount' => $amountRaw, 'formatted' => $balanceAmount,
                            ]),
                        );
                    }
                } elseif ($tokenContract && $shouldSponsor && $gasKey) {
                    $result = $driver->sweepTokenWithGasSponsorship(
                        subWalletPrivateKey: $wallet->private_key,
                        masterGasPrivateKey: $gasKey,
                        toVaultAddress: $masterVault,
                        tokenContract: $tokenContract
                    );
                } else {
                    $result = $driver->sweep(
                        fromPrivateKey: $wallet->private_key,
                        toAddress: $masterVault,
                        tokenContract: $tokenContract
                    );
                }

                if ($result->success && ! empty($result->txHash)) {
                    $this->info("✓ Sweep broadcasted! TxHash: {$result->txHash}");

                    $confirmedFee = '0';
                    $receipt = null;
                    // Confirm on-chain receipt if supported
                    try {
                        $receipt = $tronToken && $tronReceipt ? $tronReceipt : $driver->waitForTransactionReceipt($result->txHash);
                        if ($receipt) {
                            $blockNum = is_numeric($receipt->blockNumber ?? null) ? $receipt->blockNumber : hexdec($receipt['blockNumber'] ?? '0x0');
                            $this->info("✓ Sweep confirmed on-chain in block #{$blockNum}");
                            $confirmedFee = $receipt->feeSpent() ?? '0';
                        }
                    } catch (\Throwable $e) {
                        $this->warn('Sweep receipt check notice: '.$e->getMessage());
                    }

                    if ($requiresFinality && (! $receipt instanceof TransactionReceipt || ! $receipt->isSuccessful)) {
                        $this->warn('Sweep has not succeeded in a confirmed block/validated ledger; no deposit or balance changes were applied.');

                        continue;
                    }

                    if ($tronToken && (! $receipt instanceof TransactionReceipt
                        || ! $driver->confirmsTokenSweep($receipt, $tokenContract, $wallet->address, $masterVault, $amountRaw))) {
                        $this->warn('TRC-20 sweep requires a successful confirmed receipt and the expected Transfer event.');

                        continue;
                    }

                    $values = [
                        'wallet_id' => $wallet->id,
                        'network' => $network,
                        'from_address' => $wallet->address,
                        'to_vault_address' => $masterVault,
                        'token_symbol' => $tokenSymbol,
                        'token_contract' => $tokenContract,
                        'amount' => $requiresFinality ? ($result->meta['amount'] ?? $balanceAmount) : $balanceAmount,
                        'tx_hash' => $result->txHash,
                        'fee_spent' => $confirmedFee,
                        'status' => 'completed',
                        'is_credited' => $shouldCredit,
                        'credited_at' => $shouldCredit ? now() : null,
                    ];
                    $recordSweep = function () use ($requiresFinality, $requiresConfirmedRecord, $isTron, $sweepModel, $result, $values, $depositModel, $wallet, $tokenContract, $networkType, $receipt): Model {
                        $sweepRecord = $requiresConfirmedRecord ? $sweepModel::firstOrCreate(['tx_hash' => $result->txHash], $values) : $sweepModel::create($values);
                        if ($requiresConfirmedRecord && ! $sweepRecord->wasRecentlyCreated) {
                            return $sweepRecord;
                        }
                        if (class_exists($depositModel)) {
                            $deposits = $depositModel::where('wallet_id', $wallet->id)->where('is_swept', false);
                            $updates = [
                                'is_swept' => true,
                                'sweep_tx_hash' => $result->txHash,
                                'status' => 'swept',
                                'swept_at' => now(),
                            ];
                            if ($requiresFinality) {
                                $deposits->where('token_contract', $tokenContract)->whereIn('status', ['confirmed', 'credited']);
                                $this->markCoveredDeposits($deposits, $networkType, $receipt, $result->meta, $updates);
                            } else {
                                if ($isTron) {
                                    $deposits->where('token_contract', $tokenContract)->whereIn('status', ['confirmed', 'credited']);
                                }
                                $deposits->update($updates);
                            }
                        }

                        $wallet->update(['balance' => $requiresFinality ? ($result->meta['retained_balance'] ?? '0') : 0]);

                        return $sweepRecord;
                    };
                    $sweepRecord = $requiresConfirmedRecord ? DB::transaction($recordSweep) : $recordSweep();
                    if ($tronToken) {
                        Cache::forget($tronKey.':funding');
                        Cache::forget($tronKey.':transfer');
                    }
                    if ($requiresConfirmedRecord && ! $sweepRecord->wasRecentlyCreated) {
                        if ($requiresFinality) {
                            $driver->completeSweep($wallet->address, $tokenContract);
                        }

                        continue;
                    }

                    event(new WalletSwept($sweepRecord));

                    if ($requiresFinality) {
                        $driver->completeSweep($wallet->address, $tokenContract);
                    }

                    $sweptCount++;
                } elseif ($requiresFinality && ($result->meta['nothing_to_sweep'] ?? false)) {
                    $this->line('XRP balance is retained for the account reserve; no payment was sent.');
                } else {
                    $errMsg = $result->errorMessage ?? 'Unknown error';
                    $this->error("✗ Sweep failed for [{$wallet->address}]: {$errMsg}");
                    Log::error("Sweep failed for {$wallet->address}: {$errMsg}");
                }
            } catch (\Throwable $e) {
                $this->error("✗ Sweep exception for [{$wallet->address}]: ".$e->getMessage());
                Log::error("Sweep exception for {$wallet->address}: ".$e->getMessage());
            } finally {
                $lock?->release();
            }
        }

        $this->info("Sweep pass complete. Swept {$sweptCount} sub-wallets.");

        return self::SUCCESS;
    }

    private function sweepSolana(SolanaDriver $driver, Model $wallet, string $network, string $vault, ?string $mint, string $symbol, ?string $gasKey, string $sweepModel, string $depositModel, bool $credit): bool
    {
        $address = $wallet->address;
        if ((new SolanaWalletGenerator)->privateKeyToAddress($wallet->private_key) !== $address) {
            throw new \RuntimeException('Solana signing key does not match the wallet.');
        }
        $pending = $driver->hasPendingSweep($address, $mint);
        if (! $pending) {
            if ($driver->hasPendingTransfer($address) || $sweepModel::where('wallet_id', $wallet->id)->where('status', 'pending')->exists()) {
                $this->warn('Unresolved Solana transfer for '.$address);

                return false;
            }
            if (! $mint) {
                foreach (Blockchain::getSupportedTokens($network) as $token) {
                    if ($driver->hasPendingSweep($address, $token['contract']) || bccomp($driver->getBalance($address, $token['contract'])->balanceRaw, '0', 0) > 0) {
                        return false;
                    }
                }
            }
            if (bccomp($driver->getBalance($address, $mint)->balanceRaw, '0', 0) === 0) {
                return false;
            }
        }
        $record = function (array $attempt) use ($sweepModel, $wallet, $network, $address, $vault, $symbol, $mint): void {
            $sweepModel::firstOrCreate(['tx_hash' => $attempt['hash']], [
                'wallet_id' => $wallet->id, 'network' => $network, 'from_address' => $address, 'to_vault_address' => $vault,
                'token_symbol' => $symbol, 'token_contract' => $mint, 'amount' => $attempt['amount'], 'status' => 'pending',
            ]);
        };
        $result = $driver->trackedSweep($wallet->private_key, $vault, $mint, null, $gasKey, $record);
        if ($result->meta['pending'] ?? false) {
            $this->line("Awaiting Solana confirmation for {$result->txHash}.");

            return false;
        }
        if (! $result->txHash || ($result->meta['funding'] ?? false)) {
            $this->warn($result->errorMessage ?? 'SOL funding incomplete.');

            return false;
        }
        $receipt = $result->receipt;
        $completed = DB::transaction(function () use ($result, $receipt, $sweepModel, $credit, $depositModel, $wallet, $mint): ?Model {
            $row = $sweepModel::where('tx_hash', $result->txHash)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'pending') {
                return null;
            }
            if (! $result->success || ! $receipt?->isSuccessful || $receipt->txHash !== $result->txHash) {
                $row->update(['status' => 'failed', 'fee_spent' => $receipt?->feeSpent() ?? '0']);

                return null;
            }
            $row->update(['status' => 'completed', 'fee_spent' => $receipt->feeSpent(), 'is_credited' => $credit, 'credited_at' => $credit ? now() : null]);
            if (class_exists($depositModel)) {
                $remaining = $mint ? $result->meta['amount'] : bcadd($result->meta['amount'], $receipt->feeSpent(), 9);
                $deposits = $depositModel::where('wallet_id', $wallet->id)->where('is_swept', false)->where('token_contract', $mint)
                    ->whereIn('status', ['confirmed', 'credited'])->where('block_number', '<', $receipt->blockNumber)
                    ->orderBy('block_number')->orderBy('id')->lockForUpdate()->get();
                foreach ($deposits as $deposit) {
                    if (bccomp($deposit->amount, $remaining, 9) > 0) {
                        break;
                    }
                    $remaining = bcsub($remaining, $deposit->amount, 9);
                    $deposit->update(['is_swept' => true, 'sweep_tx_hash' => $result->txHash, 'status' => 'swept', 'swept_at' => now()]);
                }
            }

            return $row;
        });
        $driver->completeSweep($address, $result->txHash);
        if (! $completed) {
            return false;
        }
        event(new WalletSwept($completed));

        return true;
    }

    private function recordTronAttempt(string $key, array $attempt): void
    {
        if (! Cache::forever($key, $attempt)) {
            throw new \RuntimeException('Could not persist the signed TRON transaction.');
        }
    }

    private function checkTronAttempt(TronDriver $driver, array $attempt): ?TransactionReceipt
    {
        $receipt = $driver->getTransactionReceipt($attempt['hash']);
        $expiration = json_decode($attempt['signed'], true)['raw_data']['expiration'] ?? null;
        if (! $receipt && is_numeric($expiration) && $expiration > now()->getTimestampMs()) {
            $driver->broadcastRawTransaction($attempt['signed']);
        }

        return $receipt;
    }

    private function markCoveredDeposits(Builder $deposits, string $networkType, TransactionReceipt $receipt, array $meta, array $updates): void
    {
        if ($networkType === 'litecoin') {
            foreach ($receipt->raw['vin'] ?? [] as $input) {
                if (isset($input['txid'], $input['vout'])) {
                    (clone $deposits)->where('tx_hash', $input['txid'])->where('log_index', $input['vout'])->update($updates);
                }
            }

            return;
        }

        $sourceLedger = (int) ($meta['source_ledger'] ?? 0);
        $remaining = (string) ($meta['amount'] ?? '0');
        if ($sourceLedger <= 0 || $sourceLedger >= $receipt->blockNumber || bccomp($remaining, '0', 8) <= 0) {
            return;
        }

        // XRP pools deposits in the account balance. Allocate the swept amount to whole deposits in ledger order.
        $eligible = (clone $deposits)->whereBetween('block_number', [1, $sourceLedger])
            ->orderBy('block_number')->orderBy('id')->lockForUpdate()->get(['id', 'amount']);
        foreach ($eligible as $deposit) {
            $amount = (string) $deposit->amount;
            if (bccomp($amount, $remaining, 8) > 0) {
                break;
            }
            if (bccomp($amount, '0', 8) > 0) {
                (clone $deposits)->whereKey($deposit->getKey())->update($updates);
                $remaining = bcsub($remaining, $amount, 8);
            }
        }
    }
}

<?php

namespace BlockchainSdk\Services;

use BlockchainSdk\Contracts\NetworkDriverInterface;
use BlockchainSdk\Drivers\Evm\EvmDriver;
use BlockchainSdk\Drivers\Solana\SolanaDriver;
use BlockchainSdk\DTOs\SweepResult;

class SweepExecutor
{
    /**
     * Execute an end-to-end wallet sweep with fee accounting and gas sponsorship orchestration.
     */
    public function execute(
        NetworkDriverInterface $driver,
        string $network,
        string $fromAddress,
        string $fromPrivateKey,
        string $toVaultAddress,
        ?string $tokenContract = null,
        ?string $amount = null,
        ?string $masterGasPrivateKey = null,
        bool $isEvmNetwork = true
    ): SweepResult {
        $sponsorshipTxHash = null;
        $sponsorshipFee = '0';

        if ($driver instanceof SolanaDriver) {
            $result = $driver->trackedSweep($fromPrivateKey, $toVaultAddress, $tokenContract, $amount, $masterGasPrivateKey);
            $funding = $result->meta['funding'] ?? false;
            $sweepFee = $funding ? '0' : ($result->feeSpent() ?? '0');
            $sponsorshipFee = $funding ? ($result->feeSpent() ?? '0') : ($result->meta['sponsorship_fee'] ?? '0');

            return new SweepResult($result, $sweepFee, $sponsorshipFee, $funding ? $result->txHash : ($result->meta['sponsorship_tx_hash'] ?? null), bcadd($sweepFee, $sponsorshipFee, 9));
        }

        if ($tokenContract && $masterGasPrivateKey && ! $isEvmNetwork && ! $driver instanceof EvmDriver) {
            $transaction = $driver->sweepTokenWithGasSponsorship(
                $fromPrivateKey,
                $masterGasPrivateKey,
                $toVaultAddress,
                $tokenContract,
                $amount
            );

            if (! $transaction->success || ! $transaction->txHash) {
                return new SweepResult(
                    transaction: $transaction,
                    sweepFeeSpent: '0',
                    sponsorshipFeeSpent: '0',
                    sponsorshipTxHash: null,
                    totalFeeSpent: '0'
                );
            }

            $sweepFee = $this->resolveFee($driver, $transaction->txHash);

            return new SweepResult(
                transaction: $transaction,
                sweepFeeSpent: $sweepFee,
                sponsorshipFeeSpent: '0',
                sponsorshipTxHash: null,
                totalFeeSpent: $sweepFee
            );
        }

        if ($driver instanceof EvmDriver && $tokenContract && $masterGasPrivateKey) {
            $transaction = $driver->sweepTokenWithGasSponsorship(
                $fromPrivateKey, $masterGasPrivateKey, $toVaultAddress, $tokenContract, $amount
            );
            $sponsorshipTxHash = $transaction->meta['sponsorship_tx_hash'] ?? null;
            $sponsorshipFee = $transaction->meta['sponsorship_fee'] ?? '0';
        } else {
            $transaction = $driver->sweep($fromPrivateKey, $toVaultAddress, $tokenContract, $amount);
        }

        if (! $transaction->success || ! $transaction->txHash) {
            return new SweepResult(
                transaction: $transaction,
                sweepFeeSpent: '0',
                sponsorshipFeeSpent: $sponsorshipFee,
                sponsorshipTxHash: $sponsorshipTxHash,
                totalFeeSpent: $sponsorshipFee
            );
        }

        // 4. Resolve on-chain sweep fee
        $sweepFee = $this->resolveFee($driver, $transaction->txHash);

        return new SweepResult(
            transaction: $transaction,
            sweepFeeSpent: $sweepFee,
            sponsorshipFeeSpent: $sponsorshipFee,
            sponsorshipTxHash: $sponsorshipTxHash,
            totalFeeSpent: bcadd($sponsorshipFee, $sweepFee, 18)
        );
    }

    private function resolveFee(NetworkDriverInterface $driver, string $txHash): string
    {
        try {
            $receipt = $driver->getTransactionReceipt($txHash) ?? $driver->waitForTransactionReceipt($txHash, 15);
            if ($receipt) {
                return $receipt->feeSpent();
            }
        } catch (\Throwable) {
            // Receipt lookup fallback
        }

        return '0';
    }
}

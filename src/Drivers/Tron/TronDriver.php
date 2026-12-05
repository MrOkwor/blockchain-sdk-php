<?php

namespace BlockchainSdk\Drivers\Tron;

use BlockchainSdk\Contracts\NetworkDriverInterface;
use BlockchainSdk\Crypto\Base58;
use BlockchainSdk\Crypto\Decimal;
use BlockchainSdk\DTOs\Keypair;
use BlockchainSdk\DTOs\TokenBalance;
use BlockchainSdk\DTOs\TransactionReceipt;
use BlockchainSdk\DTOs\TransactionResult;
use BlockchainSdk\Http\RpcClient;
use GuzzleHttp\Client;

class TronDriver implements NetworkDriverInterface
{
    private TronWalletGenerator $generator;

    private TronTransactionSigner $signer;

    private RpcClient $rpc;

    public function __construct(array $config)
    {
        $this->generator = new TronWalletGenerator;
        $this->signer = new TronTransactionSigner;
        $headers = [];
        if (! empty($config['api_key'])) {
            $headers['TRON-PRO-API-KEY'] = $config['api_key'];
        }
        $this->rpc = new RpcClient(
            $config['rpc_nodes'] ?? ['https://api.trongrid.io', 'https://api.tronstack.io'],
            10,
            $headers,
            $config['verify'] ?? true
        );
    }

    public function generateWallet(): Keypair
    {
        return $this->generator->generateWallet();
    }

    public function validateAddress(string $address): bool
    {
        if (! preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address)) {
            return false;
        }

        try {
            $decoded = Base58::decodeCheck($address);

            return strlen($decoded) === 21 && ord($decoded[0]) === 0x41;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function getBalance(string $address, ?string $tokenContract = null): TokenBalance
    {
        if ($tokenContract) {
            $addrHex = bin2hex(Base58::decodeCheck($address));
            $contractHex = bin2hex(Base58::decodeCheck($tokenContract));
            $data = '70a08231'.str_pad(substr($addrHex, 2), 64, '0', STR_PAD_LEFT);

            $res = $this->rpc->post('wallet/triggerconstantcontract', [
                'owner_address' => $addrHex,
                'contract_address' => $contractHex,
                'function_selector' => 'balanceOf(address)',
                'parameter' => substr($data, 8),
            ]);

            $constantResult = $res['constant_result'][0] ?? '0';
            $rawDec = gmp_strval(gmp_init($constantResult, 16), 10);

            return new TokenBalance(
                symbol: 'TRC20',
                balanceRaw: $rawDec,
                balanceFormatted: bcdiv($rawDec, '1000000', 6),
                decimals: 6
            );
        }

        try {
            $addrHex = str_starts_with($address, '41') && strlen($address) === 42
                ? $address
                : bin2hex(Base58::decodeCheck($address));

            $res = $this->rpc->post('wallet/getaccount', ['address' => $addrHex]);
            $sun = (string) ($res['balance'] ?? 0);

            return new TokenBalance(
                symbol: 'TRX',
                balanceRaw: $sun,
                balanceFormatted: bcdiv($sun, '1000000', 6),
                decimals: 6
            );
        } catch (\Throwable $e) {
            try {
                $client = new Client(['timeout' => 5, 'verify' => false]);
                $res = $client->get("https://api.trongrid.io/v1/accounts/{$address}");
                $data = json_decode($res->getBody()->getContents(), true);
                $sun = (string) ($data['data'][0]['balance'] ?? 0);

                return new TokenBalance(
                    symbol: 'TRX',
                    balanceRaw: $sun,
                    balanceFormatted: bcdiv($sun, '1000000', 6),
                    decimals: 6
                );
            } catch (\Throwable $ex) {
                return new TokenBalance('TRX', '0', '0.000000', 6);
            }
        }
    }

    public function sendTransaction(array $params): TransactionResult
    {
        $fromPrivateKey = $params['from_private_key'] ?? $params['private_key'] ?? '';
        $from = $this->generator->privateKeyToAddress($fromPrivateKey);
        $params['from_private_key'] = $fromPrivateKey;
        $params['private_key'] = $fromPrivateKey;

        $ownerHex = bin2hex(Base58::decodeCheck($from));
        $toHex = bin2hex(Base58::decodeCheck($params['to']));

        $tokenContract = $params['token_contract'] ?? null;

        if ($tokenContract) {
            $decimals = (int) ($params['decimals'] ?? 6);
            $amountSun = (string) ($params['amount_raw'] ?? Decimal::toBaseUnit($params['amount'] ?? '0', $decimals));
            $txData = $this->rpc->post('wallet/triggersmartcontract', $this->tokenTransferCall(
                $ownerHex, $toHex, $tokenContract, $amountSun
            ) + ['fee_limit' => (int) ($params['fee_limit'] ?? 15000000)]);
            $rawTx = $txData['transaction'] ?? [];
        } else {
            $amountSun = (int) ($params['amount_sun'] ?? Decimal::toBaseUnit($params['amount'] ?? '0', 6));
            $rawTx = $this->rpc->post('wallet/createtransaction', [
                'owner_address' => $ownerHex,
                'to_address' => $toHex,
                'amount' => $amountSun,
            ]);
        }

        if (empty($rawTx['raw_data_hex'])) {
            return new TransactionResult(false, null, null, 'Failed to create TRON transaction.');
        }

        $signedJson = $this->signer->signTransaction([
            'private_key' => $fromPrivateKey,
            'raw_data_hex' => $rawTx['raw_data_hex'],
            'transaction_data' => $rawTx,
        ]);

        if (isset($params['before_broadcast'])) {
            $params['before_broadcast'](hash('sha256', hex2bin($rawTx['raw_data_hex'])), $signedJson);
        }

        $broadcast = $this->broadcastRawTransaction($signedJson);
        if ($broadcast->success && ! $broadcast->txHash) {
            return new TransactionResult(true, hash('sha256', hex2bin($rawTx['raw_data_hex'])), $signedJson);
        }

        return $broadcast;
    }

    public function sweep(string $fromPrivateKey, string $toAddress, ?string $tokenContract = null, ?string $amount = null): TransactionResult
    {
        if ($tokenContract) {
            return $this->sweepSponsoredToken($fromPrivateKey, null, $toAddress, $tokenContract, $amount, null);
        }

        $from = $this->generator->privateKeyToAddress($fromPrivateKey);
        $balance = $this->getBalance($from);

        $feeSun = 1500000; // 1.5 TRX standard bandwidth fee
        $sweepable = bcsub($balance->balanceRaw, (string) $feeSun);
        if (bccomp($sweepable, '0') <= 0) {
            return new TransactionResult(false, null, null, 'Insufficient TRX balance to cover network fee.');
        }

        return $this->sendTransaction([
            'from_private_key' => $fromPrivateKey,
            'to' => $toAddress,
            'amount_sun' => $sweepable,
        ]);
    }

    public function estimateTokenTransferGasCost(?string $tokenContract = null): string
    {
        return '15000000'; // 15 TRX in SUN for TRC-20 energy
    }

    public function fuelSubWallet(string $masterGasPrivateKey, string $subWalletAddress, ?string $tokenContract = null): TransactionResult
    {
        $requiredSun = $this->estimateTokenTransferGasCost($tokenContract);
        $currentSun = $this->getBalance($subWalletAddress)->balanceRaw;

        if (bccomp($currentSun, $requiredSun) >= 0) {
            return new TransactionResult(true, null, null, 'Sub-wallet already has sufficient TRX energy balance.');
        }

        $deficit = bcsub($requiredSun, $currentSun);

        return $this->sendTransaction([
            'from_private_key' => $masterGasPrivateKey,
            'to' => $subWalletAddress,
            'amount_sun' => (int) $deficit,
        ]);
    }

    public function sweepTokenWithGasSponsorship(string $subWalletPrivateKey, string $masterGasPrivateKey, string $toVaultAddress, string $tokenContract, ?string $amount = null): TransactionResult
    {
        return $this->sweepSponsoredToken($subWalletPrivateKey, $masterGasPrivateKey, $toVaultAddress, $tokenContract, $amount, null);
    }

    /**
     * Persist the funding transaction ID and signed JSON before the SDK attempts to broadcast.
     *
     * @param callable(string, string): void $recordFunding
     */
    public function sweepTokenWithTrackedGasSponsorship(
        string $subWalletPrivateKey,
        ?string $masterGasPrivateKey,
        string $toVaultAddress,
        string $tokenContract,
        callable $recordFunding,
        ?string $amount = null,
        ?callable $recordTransfer = null,
    ): TransactionResult {
        return $this->sweepSponsoredToken($subWalletPrivateKey, $masterGasPrivateKey, $toVaultAddress, $tokenContract, $amount, $recordFunding, $recordTransfer);
    }

    private function sweepSponsoredToken(
        string $subWalletPrivateKey,
        ?string $masterGasPrivateKey,
        string $toVaultAddress,
        string $tokenContract,
        ?string $amount,
        ?callable $recordFunding,
        ?callable $recordTransfer = null,
    ): TransactionResult {
        try {
            $from = $this->generator->privateKeyToAddress($subWalletPrivateKey);
            $amount ??= $this->getBalance($from, $tokenContract)->balanceRaw;
            if (bccomp($amount, '0', 0) <= 0) {
                return new TransactionResult(false, null, null, 'No TRC-20 balance to sweep.');
            }

            $ownerHex = bin2hex(Base58::decodeCheck($from));
            $toHex = bin2hex(Base58::decodeCheck($toVaultAddress));
            $call = $this->tokenTransferCall($ownerHex, $toHex, $tokenContract, $amount);
            $account = $this->rpc->post('wallet/getaccount', ['address' => $ownerHex]);
            if ($account === []) {
                if (! $masterGasPrivateKey) {
                    return new TransactionResult(false, errorMessage: 'TRON account activation requires a gas sponsor.');
                }

                // A minimal positive TRX transfer activates the account. Price the token call afterward.
                if ($failure = $this->fundAndConfirm($masterGasPrivateKey, $from, '1', $recordFunding)) {
                    return $failure;
                }
            } elseif (empty($account['address'])) {
                return new TransactionResult(false, errorMessage: 'Could not determine whether the TRON account is active.');
            }

            $simulation = $this->rpc->post('wallet/triggerconstantcontract', $call);
            $energy = filter_var($simulation['energy_used'] ?? null, FILTER_VALIDATE_INT);
            $rawHex = $simulation['transaction']['raw_data_hex'] ?? '';
            $execution = $simulation['transaction']['ret'][0] ?? null;
            if (($simulation['result']['result'] ?? false) !== true
                || ! is_array($execution)
                || ! in_array($execution['ret'] ?? 'SUCESS', ['SUCESS', 'SUCCESS'], true)
                || ($execution['contractRet'] ?? 'SUCCESS') !== 'SUCCESS'
                || $energy <= 0
                || ! is_string($rawHex) || ! ctype_xdigit($rawHex) || strlen($rawHex) % 2 !== 0
                || ! $this->hasTransferEvent($simulation['logs'] ?? [], $call)) {
                return new TransactionResult(false, errorMessage: 'TRC-20 simulation did not prove the requested transfer.');
            }

            $prices = array_column(
                $this->rpc->get('wallet/getchainparameters')['chainParameter'] ?? [],
                'value',
                'key'
            );
            $energyPrice = (int) ($prices['getEnergyFee'] ?? 0);
            $bandwidthPrice = (int) ($prices['getTransactionFee'] ?? 0);
            if ($energyPrice <= 0 || $bandwidthPrice <= 0) {
                return new TransactionResult(false, null, null, 'Could not load TRON resource prices.');
            }

            $resources = $this->rpc->post('wallet/getaccountresource', ['address' => $ownerHex]);
            $availableEnergy = max(0, ($resources['EnergyLimit'] ?? 0) - ($resources['EnergyUsed'] ?? 0));
            $stakedBandwidth = ($resources['NetLimit'] ?? 0) - ($resources['NetUsed'] ?? 0);
            $freeBandwidth = ($resources['freeNetLimit'] ?? 0) - ($resources['freeNetUsed'] ?? 0);

            $budgetedEnergy = (int) ceil($energy * 1.15);
            $feeLimit = $budgetedEnergy * $energyPrice;
            // Include the fee-limit field, transaction envelope, one signature and the execution result allowance.
            $bandwidth = intdiv(strlen($rawHex), 2) + 145;
            $bandwidthCost = max($stakedBandwidth, $freeBandwidth) >= $bandwidth ? 0 : $bandwidth * $bandwidthPrice;
            $requiredSun = max(0, $budgetedEnergy - $availableEnergy) * $energyPrice + $bandwidthCost;
            $shortfall = bcsub((string) $requiredSun, $this->getBalance($from)->balanceRaw, 0);

            if (bccomp($shortfall, '0', 0) > 0) {
                if (! $masterGasPrivateKey) {
                    return new TransactionResult(false, errorMessage: 'Insufficient TRX for the simulated token transfer.');
                }

                if ($failure = $this->fundAndConfirm($masterGasPrivateKey, $from, $shortfall, $recordFunding)) {
                    return $failure;
                }
            }

            return $this->sendTransaction([
                'from_private_key' => $subWalletPrivateKey,
                'to' => $toVaultAddress,
                'token_contract' => $tokenContract,
                'amount_raw' => $amount,
                'fee_limit' => $feeLimit,
                'before_broadcast' => $recordTransfer,
            ]);
        } catch (\Throwable $exception) {
            return new TransactionResult(false, null, null, $exception->getMessage());
        }
    }

    private function fundAndConfirm(string $key, string $address, string $amount, ?callable $recordFunding): ?TransactionResult
    {
        $funding = $this->sendTransaction([
            'from_private_key' => $key,
            'to' => $address,
            'amount_sun' => $amount,
            'before_broadcast' => $recordFunding,
        ]);
        if (! $funding->success || ! $funding->txHash) {
            return new TransactionResult(false, errorMessage: 'Failed to sponsor TRX fee: '.($funding->errorMessage ?? 'Missing funding hash.'));
        }

        $receipt = $this->waitForTransactionReceipt($funding->txHash);

        return $receipt instanceof TransactionReceipt && $receipt->isSuccessful
            ? null
            : new TransactionResult(false, errorMessage: "TRX funding {$funding->txHash} has no successful receipt.");
    }

    public function confirmsTokenSweep(TransactionReceipt $receipt, string $contract, string $from, string $to, string $amount): bool
    {
        return $receipt->isSuccessful && $receipt->blockNumber > 0 && ($receipt->raw['receipt']['result'] ?? null) === 'SUCCESS'
            && $this->hasTransferEvent($receipt->logs, $this->tokenTransferCall(
                bin2hex(Base58::decodeCheck($from)), bin2hex(Base58::decodeCheck($to)), $contract, $amount
            ));
    }

    private function hasTransferEvent(array $logs, array $call): bool
    {
        $sender = str_pad(substr($call['owner_address'], 2), 64, '0', STR_PAD_LEFT);
        $recipient = substr($call['parameter'], 0, 64);
        $amount = substr($call['parameter'], 64);

        foreach ($logs as $log) {
            $address = strtolower($log['address'] ?? '');
            $topics = array_map('strtolower', $log['topics'] ?? []);
            if (in_array($address, [$call['contract_address'], substr($call['contract_address'], 2)], true)
                && $topics === ['ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef', $sender, $recipient]
                && strtolower($log['data'] ?? '') === $amount) {
                return true;
            }
        }

        return false;
    }

    private function tokenTransferCall(string $ownerHex, string $toHex, string $tokenContract, string $amount): array
    {
        return [
            'owner_address' => $ownerHex,
            'contract_address' => bin2hex(Base58::decodeCheck($tokenContract)),
            'function_selector' => 'transfer(address,uint256)',
            'parameter' => str_pad(substr($toHex, 2), 64, '0', STR_PAD_LEFT)
                .str_pad(gmp_strval(gmp_init($amount, 10), 16), 64, '0', STR_PAD_LEFT),
        ];
    }

    public function broadcastRawTransaction(string $signedRawTx): TransactionResult
    {
        try {
            $payload = is_array($signedRawTx) ? $signedRawTx : (json_decode($signedRawTx, true) ?? []);
            $res = $this->rpc->post('wallet/broadcasttransaction', $payload);

            return new TransactionResult($res['result'] ?? false, $res['txid'] ?? null, is_string($signedRawTx) ? $signedRawTx : json_encode($signedRawTx));
        } catch (\Throwable $e) {
            return new TransactionResult(false, null, is_string($signedRawTx) ? $signedRawTx : json_encode($signedRawTx), $e->getMessage());
        }
    }

    public function getIncomingTransactions(string $address, ?string $tokenContract = null, int $decimals = 18, int $limit = 10): array
    {
        $path = "v1/accounts/{$address}/transactions".($tokenContract ? '/trc20' : '');
        $query = ['limit' => min(200, max(1, $limit)), 'only_to' => 'true'];
        if ($tokenContract) {
            $query['contract_address'] = $tokenContract;
        }
        $response = $this->rpc->get($path, $query);
        if (($response['success'] ?? false) !== true || ! is_array($response['data'] ?? null)) {
            throw new \RuntimeException('TRON transaction history is unavailable.');
        }
        $head = $this->rpc->post('wallet/getnowblock');
        $height = $head['block_header']['raw_data']['number'] ?? null;
        if (! is_int($height)) {
            throw new \RuntimeException('TRON chain height is unavailable.');
        }
        $transfers = [];
        $seen = [];
        foreach ($response['data'] as $candidate) {
            $hash = $candidate['transaction_id'] ?? $candidate['txID'] ?? null;
            if (! $hash || isset($seen[$hash])) {
                continue;
            }
            $seen[$hash] = true;
            $receipt = $this->rpc->post('wallet/gettransactioninfobyid', ['value' => $hash]);
            if (($receipt['id'] ?? null) !== $hash || ! isset($receipt['blockNumber'])) {
                continue;
            }
            $result = $receipt['receipt']['result'] ?? ($tokenContract ? null : 'SUCCESS');
            if ($result !== 'SUCCESS' || isset($receipt['result'])) {
                continue;
            }
            $block = (int) $receipt['blockNumber'];
            $confirmations = max(0, $height - $block + 1);
            if ($tokenContract) {
                foreach ($receipt['log'] ?? [] as $index => $log) {
                    $topics = $log['topics'] ?? [];
                    if ($this->depositAddress($log['address'] ?? '') !== $tokenContract
                        || count($topics) !== 3
                        || strtolower($topics[0] ?? '') !== 'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef'
                        || ! preg_match('/^[0-9a-f]{64}$/iD', $topics[1] ?? '')
                        || ! preg_match('/^[0-9a-f]{64}$/iD', $topics[2] ?? '')
                        || $this->depositAddress(substr($topics[2], -40)) !== $address
                        || ! preg_match('/^[0-9a-f]{64}$/iD', $log['data'] ?? '')) {
                        continue;
                    }
                    $raw = gmp_strval(gmp_init($log['data'], 16));
                    if (bccomp($raw, '0') <= 0) {
                        continue;
                    }
                    $transfers[] = [
                        'tx_hash' => $hash, 'log_index' => $index, 'block_number' => $block,
                        'from_address' => $this->depositAddress(substr($topics[1], -40)), 'to_address' => $address,
                        'amount_raw' => $raw, 'amount' => Decimal::fromBaseUnit($raw, $decimals),
                        'decimals' => $decimals, 'confirmations' => $confirmations,
                    ];
                }
            } else {
                foreach ($candidate['raw_data']['contract'] ?? [] as $index => $contract) {
                    $info = $contract['parameter']['value'] ?? [];
                    $raw = (string) ($info['amount'] ?? '0');
                    if (($contract['type'] ?? null) !== 'TransferContract'
                        || $this->depositAddress($info['to_address'] ?? '') !== $address || bccomp($raw, '0') <= 0) {
                        continue;
                    }
                    $transfers[] = [
                        'tx_hash' => $hash, 'log_index' => $index, 'block_number' => $block,
                        'from_address' => $this->depositAddress($info['owner_address'] ?? ''), 'to_address' => $address,
                        'amount_raw' => $raw, 'amount' => Decimal::fromBaseUnit($raw, 6),
                        'decimals' => 6, 'confirmations' => $confirmations,
                    ];
                }
            }
        }

        return $transfers;
    }

    private function depositAddress(string $address): string
    {
        if (preg_match('/^(41)?[0-9a-f]{40}$/iD', $address)) {
            return Base58::encodeCheck(hex2bin('41'.substr($address, -40)));
        }

        return $address;
    }

    public function getLatestIncomingTxHash(string $address, ?string $tokenContract = null): ?string
    {
        try {
            $transfers = $this->getIncomingTransactions($address, $tokenContract, limit: 5);

            return $transfers[0]['tx_hash'] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function getTransactionReceipt(string $txHash): ?TransactionReceipt
    {
        try {
            $res = $this->rpc->post('walletsolidity/gettransactioninfobyid', ['value' => $txHash]);
            if (strcasecmp((string) ($res['id'] ?? ''), $txHash) === 0 && ($res['blockNumber'] ?? 0) > 0) {
                $feeSun = (string) ($res['fee'] ?? '0');
                $blockNumber = (int) ($res['blockNumber'] ?? 0);
                $contractResult = $res['receipt']['result'] ?? $res['result'] ?? 'SUCCESS';
                $isSuccessful = ($contractResult === 'SUCCESS');

                return new TransactionReceipt(
                    txHash: $txHash,
                    blockNumber: $blockNumber,
                    gasUsed: $feeSun,
                    effectiveGasPrice: '1',
                    isSuccessful: $isSuccessful,
                    logs: $res['log'] ?? [],
                    raw: $res,
                    nativeDecimals: 6
                );
            }
        } catch (\Throwable $e) {
            // Pending or node error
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

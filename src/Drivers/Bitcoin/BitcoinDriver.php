<?php

namespace BlockchainSdk\Drivers\Bitcoin;

use BlockchainSdk\Contracts\NetworkDriverInterface;
use BlockchainSdk\Crypto\Decimal;
use BlockchainSdk\Crypto\Secp256k1;
use BlockchainSdk\DTOs\Keypair;
use BlockchainSdk\DTOs\TokenBalance;
use BlockchainSdk\DTOs\TransactionReceipt;
use BlockchainSdk\DTOs\TransactionResult;
use BlockchainSdk\Http\RpcClient;
use GuzzleHttp\Client;

class BitcoinDriver implements NetworkDriverInterface
{
    private BitcoinWalletGenerator $generator;

    private BitcoinTransactionSigner $signer;

    private RpcClient $rpc;

    private array $rpcNodes;

    private int $feeRate;

    private int $dustRelayRate;

    public function __construct(array $config)
    {
        $this->feeRate = BitcoinTransactionBuilder::integer($config['fee_rate'] ?? 20, 100000000, 'Invalid Bitcoin fee rate.');
        $this->dustRelayRate = BitcoinTransactionBuilder::integer($config['dust_relay_rate'] ?? 3, 100000000, 'Invalid Bitcoin dust relay rate.');
        $this->generator = new BitcoinWalletGenerator;
        $this->signer = new BitcoinTransactionSigner;
        $this->rpcNodes = $config['rpc_nodes'] ?? ['https://blockstream.info/api', 'https://mempool.space/api'];
        $this->rpc = new RpcClient(
            $this->rpcNodes,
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
        return BitcoinTransactionSigner::addressToScriptPubKey($address) !== null;
    }

    public function getBalance(string $address, ?string $tokenContract = null): TokenBalance
    {
        try {
            $data = $this->rpc->get("address/{$address}");
            $funded = $data['chain_stats']['funded_txo_sum'] ?? 0;
            $spent = $data['chain_stats']['spent_txo_sum'] ?? 0;
            $satoshis = (string) ($funded - $spent);

            return new TokenBalance(
                symbol: 'BTC',
                balanceRaw: $satoshis,
                balanceFormatted: bcdiv($satoshis, '100000000', 8),
                decimals: 8
            );
        } catch (\Throwable $e) {
            return new TokenBalance('BTC', '0', '0.00000000', 8);
        }
    }

    public function fetchUtxos(string $address): array
    {
        $rows = $this->rpc->get("address/{$address}/utxo");
        if (! array_is_list($rows)) {
            throw new \RuntimeException('Malformed Bitcoin UTXO response.');
        }

        return array_values(array_filter($rows, static fn (array $row): bool => ($row['status']['confirmed'] ?? false) === true));
    }

    public function sendTransaction(array $params): TransactionResult
    {
        $error = 'Invalid Bitcoin withdrawal amount.';
        try {
            if (array_key_exists('amount_sat', $params)) {
                $raw = $params['amount_sat'];
            } else {
                $btc = $params['amount'] ?? null;
                if ((! is_string($btc) && ! is_int($btc)) || ! preg_match('/^([0-9]+)(?:\.([0-9]{1,8}))?$/D', (string) $btc, $parts)) {
                    throw new \InvalidArgumentException($error);
                }
                $raw = $parts[1].str_pad($parts[2] ?? '', 8, '0');
            }
            $amount = BitcoinTransactionBuilder::integer($raw, BitcoinTransactionBuilder::MAX_SAT, $error);
            $rate = BitcoinTransactionBuilder::integer($params['fee_rate'] ?? $this->feeRate, 100000000, 'Invalid Bitcoin fee rate.');
        } catch (\InvalidArgumentException $e) {
            return new TransactionResult(false, errorMessage: $e->getMessage());
        }

        return $this->pay($params['from_private_key'] ?? $params['private_key'] ?? '', $params['to'] ?? '', $amount, $rate);
    }

    public function sweep(string $fromPrivateKey, string $toAddress, ?string $tokenContract = null, ?string $amount = null): TransactionResult
    {
        return $this->pay($fromPrivateKey, $toAddress, null, $this->feeRate);
    }

    private function pay(mixed $key, mixed $to, ?int $amount, int $rate): TransactionResult
    {
        try {
            $script = BitcoinTransactionBuilder::script(is_string($to) ? $to : '');
            if ($amount !== null) {
                BitcoinTransactionBuilder::checkAmount($amount, $script, $this->dustRelayRate);
            }
        } catch (\InvalidArgumentException $e) {
            return new TransactionResult(false, errorMessage: $e->getMessage());
        }

        try {
            if (! is_string($key) || ! preg_match('/^(?:0x)?([0-9a-f]{1,64})$/iD', $key, $matches)
                || trim($matches[1], '0') === '' || gmp_cmp(gmp_init($matches[1], 16), gmp_init(Secp256k1::N_HEX, 16)) >= 0) {
                return new TransactionResult(false, errorMessage: 'Bitcoin transaction signing failed: invalid sender key.');
            }
            $key = $matches[1];
            $from = $this->generator->privateKeyToAddress($key);
        } catch (\Throwable) {
            return new TransactionResult(false, errorMessage: 'Bitcoin transaction signing failed: invalid sender key.');
        }
        try {
            $utxos = $this->fetchUtxos($from);
        } catch (\Throwable) {
            return new TransactionResult(false, errorMessage: 'Bitcoin RPC failed while fetching UTXOs.');
        }
        try {
            $tx = BitcoinTransactionBuilder::build($utxos, $to, $from, $amount, $rate, $this->dustRelayRate);
        } catch (\InvalidArgumentException $e) {
            return new TransactionResult(false, errorMessage: $e->getMessage());
        }
        try {
            $signed = $this->signer->signTransaction(['tx' => $tx, 'private_key' => $key]);
        } catch (\Throwable) {
            return new TransactionResult(false, errorMessage: 'Bitcoin transaction signing failed.');
        }
        try {
            return $this->broadcastRawTransaction($signed);
        } catch (\Throwable) {
            return new TransactionResult(false, rawSignedHex: $signed, errorMessage: 'Bitcoin broadcast failed. Check transaction status before retrying.');
        }
    }

    public function estimateTokenTransferGasCost(?string $tokenContract = null): string
    {
        return '2500'; // ~2500 sats standard UTXO fee
    }

    public function fuelSubWallet(string $masterGasPrivateKey, string $subWalletAddress, ?string $tokenContract = null): TransactionResult
    {
        return new TransactionResult(true, null, null, 'Bitcoin UTXO inputs cover fees directly.');
    }

    public function sweepTokenWithGasSponsorship(string $subWalletPrivateKey, string $masterGasPrivateKey, string $toVaultAddress, string $tokenContract, ?string $amount = null): TransactionResult
    {
        return $this->sweep($subWalletPrivateKey, $toVaultAddress, $tokenContract, $amount);
    }

    public function broadcastRawTransaction(string $signedRawTx): TransactionResult
    {
        $client = new Client([
            'timeout' => 10,
            'verify' => false,
        ]);

        $nodes = $this->rpcNodes ?? ['https://blockstream.info/api', 'https://mempool.space/api'];
        $lastError = null;

        foreach ($nodes as $baseUrl) {
            try {
                $endpoint = rtrim($baseUrl, '/').'/tx';
                $res = $client->post($endpoint, [
                    'headers' => [
                        'Content-Type' => 'text/plain',
                        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
                    ],
                    'body' => trim($signedRawTx),
                ]);

                $txid = trim((string) $res->getBody());
                if (preg_match('/^[a-f0-9]{64}$/iD', $txid)) {
                    return new TransactionResult(
                        success: true,
                        txHash: $txid,
                        rawSignedHex: $signedRawTx
                    );
                }
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        return new TransactionResult(false, null, $signedRawTx, 'All Bitcoin broadcast nodes failed. Last error: '.($lastError ?? 'Unknown error'));
    }

    public function getIncomingTransactions(string $address, ?string $tokenContract = null, int $decimals = 18, int $limit = 10): array
    {
        if ($tokenContract !== null) {
            return [];
        }

        $transactions = $this->rpc->get("address/{$address}/txs");
        $blocks = $this->rpc->get('blocks');
        $height = $blocks[0]['height'] ?? null;
        if (! is_int($height)) {
            throw new \RuntimeException('Bitcoin chain height is unavailable.');
        }
        $transfers = [];
        foreach (array_slice($transactions, 0, max(1, $limit)) as $transaction) {
            $inputs = $transaction['vin'] ?? [];
            if (in_array($address, array_column(array_column($inputs, 'prevout'), 'scriptpubkey_address'), true)) {
                continue;
            }
            $block = $transaction['status']['block_height'] ?? null;
            $confirmations = ($transaction['status']['confirmed'] ?? false) && $block !== null
                ? max(0, $height - (int) $block + 1) : 0;
            foreach ($transaction['vout'] ?? [] as $index => $output) {
                $raw = (string) ($output['value'] ?? '0');
                if (($output['scriptpubkey_address'] ?? null) !== $address || empty($transaction['txid']) || bccomp($raw, '0') <= 0) {
                    continue;
                }
                $transfers[] = [
                    'tx_hash' => $transaction['txid'], 'log_index' => $index, 'block_number' => $block,
                    'from_address' => $inputs[0]['prevout']['scriptpubkey_address'] ?? null,
                    'to_address' => $address, 'amount_raw' => $raw, 'amount' => Decimal::fromBaseUnit($raw, 8),
                    'decimals' => 8, 'confirmations' => $confirmations,
                ];
            }
        }

        return $transfers;
    }

    public function getLatestIncomingTxHash(string $address, ?string $tokenContract = null): ?string
    {
        $nodes = ['https://blockstream.info/api', 'https://mempool.space/api'];
        $client = new Client(['timeout' => 5, 'verify' => false, 'http_errors' => false]);

        foreach ($nodes as $baseUrl) {
            try {
                $res = $client->get(rtrim($baseUrl, '/')."/address/{$address}/txs");
                if ($res->getStatusCode() === 200) {
                    $txs = json_decode($res->getBody()->getContents(), true);
                    if (! empty($txs[0]['txid'])) {
                        return $txs[0]['txid'];
                    }
                }
            } catch (\Throwable $e) {
                // Try next node
            }
        }

        return null;
    }

    public function getTransactionReceipt(string $txHash): ?TransactionReceipt
    {
        $client = new Client(['timeout' => 5, 'verify' => false, 'http_errors' => false]);
        foreach ($this->rpcNodes as $baseUrl) {
            try {
                $res = $client->get(rtrim($baseUrl, '/')."/tx/{$txHash}");
                if ($res->getStatusCode() === 200) {
                    $data = json_decode($res->getBody()->getContents(), true);
                    if (! empty($data['txid'])) {
                        $status = $data['status'] ?? [];
                        $confirmed = (bool) ($status['confirmed'] ?? false);
                        $blockHeight = (int) ($status['block_height'] ?? 0);
                        $feeSatoshis = (string) ($data['fee'] ?? '0');

                        return new TransactionReceipt(
                            txHash: $txHash,
                            blockNumber: $blockHeight,
                            gasUsed: $feeSatoshis,
                            effectiveGasPrice: '1',
                            isSuccessful: $confirmed,
                            logs: [],
                            raw: $data
                        );
                    }
                }
            } catch (\Throwable $e) {
                // Try next node
            }
        }

        return null;
    }

    public function waitForTransactionReceipt(string $txHash, int $timeoutSeconds = 60, int $pollIntervalMs = 2000): TransactionReceipt|array|null
    {
        $startTime = time();
        while ((time() - $startTime) < $timeoutSeconds) {
            $receipt = $this->getTransactionReceipt($txHash);
            if ($receipt !== null && $receipt->isSuccessful) {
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

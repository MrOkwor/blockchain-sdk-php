<?php

namespace BlockchainSdk\Drivers\Solana;

use BlockchainSdk\Contracts\TransactionSignerInterface;
use BlockchainSdk\Crypto\Base58;
use InvalidArgumentException;
use RuntimeException;

class SolanaTransactionSigner implements TransactionSignerInterface
{
    public const SYSTEM = '11111111111111111111111111111111';

    public const TOKEN = 'TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA';

    private const ASSOCIATED = 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL';

    public function signTransaction(array $params): string
    {
        $key = Base58::decode($params['private_key']);
        $pair = sodium_crypto_sign_seed_keypair(substr($key, 0, 32));
        $secret = sodium_crypto_sign_secretkey($pair);
        if ((strlen($key) !== 32 && ! hash_equals($secret, $key)) ||
            sodium_crypto_sign_publickey($pair) !== self::bytes($params['from_address'] ?? $params['from'])) {
            throw new InvalidArgumentException('Invalid Solana signing key or payer.');
        }
        $message = $this->message($params);

        return base64_encode("\x01".sodium_crypto_sign_detached($message, $secret).$message);
    }

    public function message(array $params): string
    {
        $payer = $params['from_address'] ?? $params['from'];
        $to = $params['to_address'] ?? $params['to'];
        $mint = $params['token_contract'] ?? null;
        $writable = [$payer => true];
        $instructions = [];
        if ($mint) {
            $destination = self::deriveAssociatedTokenAccount($to, $mint);
            if ($params['create_destination'] ?? false) {
                $instructions[] = [self::ASSOCIATED, [$payer, $destination, $to, $mint, self::SYSTEM, self::TOKEN], "\x01"];
            }
            $sources = $params['sources'] ?? [self::deriveAssociatedTokenAccount($payer, $mint) => $params['amount_raw']];
            if (! $sources || ! isset($params['decimals']) || $params['decimals'] < 0 || $params['decimals'] > 255) {
                throw new InvalidArgumentException('Missing SPL sources or invalid mint precision.');
            }
            foreach ($sources as $source => $amount) {
                $writable[$source] = true;
                $instructions[] = [self::TOKEN, [$source, $mint, $destination, $payer], "\x0c".self::amount($amount).chr($params['decimals'])];
            }
            $writable[$destination] = true;
        } else {
            $writable[$to] = true;
            $instructions[] = [self::SYSTEM, [$payer, $to], pack('V', 2).self::amount($params['lamports'])];
        }

        $keys = $writable;
        foreach ($instructions as [$program, $accounts]) {
            foreach ([...$accounts, $program] as $account) {
                $keys[$account] = true;
            }
        }
        if (count($keys) > 64) {
            throw new RuntimeException('Too many Solana transaction accounts.');
        }
        $addresses = array_keys($keys);
        $index = array_flip($addresses);
        $message = "\x01\x00".chr(count($keys) - count($writable)).self::compactU16(count($keys));
        foreach ($addresses as $address) {
            $message .= self::bytes($address);
        }
        $message .= self::bytes($params['recent_blockhash']).self::compactU16(count($instructions));
        foreach ($instructions as [$program, $accounts, $data]) {
            $message .= chr($index[$program]).self::compactU16(count($accounts));
            foreach ($accounts as $account) {
                $message .= chr($index[$account]);
            }
            $message .= self::compactU16(strlen($data)).$data;
        }
        if (strlen($message) + 65 > 1232) {
            throw new RuntimeException('Solana transaction exceeds 1232 bytes.');
        }

        return $message;
    }

    private static function amount(string $value): string
    {
        if (! ctype_digit($value) || bccomp($value, '0', 0) <= 0 || bccomp($value, '18446744073709551615', 0) > 0) {
            throw new InvalidArgumentException('Expected a positive u64 transfer amount.');
        }

        return str_pad(gmp_export(gmp_init($value, 10), 1, GMP_LSW_FIRST), 8, "\0");
    }

    private static function bytes(string $address): string
    {
        $bytes = Base58::decode($address);
        if (strlen($bytes) !== 32) {
            throw new InvalidArgumentException('Expected a 32-byte Solana address or blockhash.');
        }

        return $bytes;
    }

    public static function compactU16(int $val): string
    {
        if ($val < 0 || $val > 65535) {
            throw new InvalidArgumentException('Invalid compact u16.');
        }
        $encoded = '';
        do {
            $byte = $val & 127;
            $val >>= 7;
            $encoded .= chr($val ? $byte | 128 : $byte);
        } while ($val);

        return $encoded;
    }

    public static function deriveAssociatedTokenAccount(string $walletAddress, string $mintAddress): string
    {
        $seeds = self::bytes($walletAddress).self::bytes(self::TOKEN).self::bytes($mintAddress);
        $suffix = self::bytes(self::ASSOCIATED).'ProgramDerivedAddress';
        for ($bump = 255; $bump >= 0; $bump--) {
            $hash = hash('sha256', $seeds.chr($bump).$suffix, true);
            if (! self::isOnCurve($hash)) {
                return Base58::encode($hash);
            }
        }
        throw new RuntimeException('Unable to derive associated token account.');
    }

    /** Solana tests Edwards decompression, including points outside the prime-order subgroup. */
    private static function isOnCurve(string $encoded): bool
    {
        $encoded[31] = chr(ord($encoded[31]) & 127);
        $p = gmp_sub(gmp_pow(2, 255), 19);
        $y = gmp_import($encoded, 1, GMP_LSW_FIRST);
        $yy = gmp_mod($y * $y, $p);
        // x² = 121666(y² - 1)/(121666 - 121665y²). Multiplying by the squared denominator preserves residuosity.
        $denominator = 121666 - 121665 * $yy;

        return gmp_legendre(121666 * ($yy - 1) * $denominator, $p) >= 0;
    }
}

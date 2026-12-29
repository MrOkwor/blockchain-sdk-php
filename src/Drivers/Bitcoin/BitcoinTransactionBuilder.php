<?php

namespace BlockchainSdk\Drivers\Bitcoin;

use BlockchainSdk\Crypto\Base58;
use BlockchainSdk\Crypto\Bech32;
use InvalidArgumentException;

final class BitcoinTransactionBuilder
{
    public const MAX_SAT = 2100000000000000;

    public static function script(string $address): string
    {
        $invalid = 'Invalid Bitcoin destination address.';
        $unsupported = 'Unsupported Bitcoin address format or network.';
        if (strlen($address) > 90 || $address === '') {
            throw new InvalidArgumentException($invalid);
        }

        if (! str_starts_with(strtolower($address), 'bc1')) {
            if (str_starts_with(strtolower($address), 'tb1') || str_starts_with(strtolower($address), 'bcrt1')) {
                throw new InvalidArgumentException($unsupported);
            }
            try {
                $payload = Base58::decodeCheck($address);
            } catch (InvalidArgumentException) {
                throw new InvalidArgumentException($invalid);
            }
            if (strlen($payload) !== 21) {
                throw new InvalidArgumentException($invalid);
            }
            $hash = bin2hex(substr($payload, 1));

            return match (ord($payload[0])) {
                0 => '76a914'.$hash.'88ac',
                5 => 'a914'.$hash.'87',
                default => throw new InvalidArgumentException($unsupported),
            };
        }

        $decoded = Bech32::decode($address) ?? Bech32::decode($address, true);
        if (! $decoded || $decoded[0] !== 'bc' || empty($decoded[1])) {
            throw new InvalidArgumentException($invalid);
        }
        $version = $decoded[1][0];
        if ($version > 1) {
            throw new InvalidArgumentException($unsupported);
        }
        $program = pack('C*', ...Bech32::convertBits(array_slice($decoded[1], 1), 5, 8, false));
        // Re-encoding checks the checksum variant, leftover padding and canonical length.
        if (Bech32::encodeSegwit('bc', $version, $program) !== strtolower($address)) {
            throw new InvalidArgumentException($invalid);
        }

        return match ([$version, strlen($program)]) {
            [0, 20] => '0014'.bin2hex($program),
            [0, 32] => '0020'.bin2hex($program),
            [1, 32] => '5120'.bin2hex($program),
            default => throw new InvalidArgumentException($invalid),
        };
    }

    public static function integer(mixed $value, int $max, string $error, int $min = 1): int
    {
        if ((! is_int($value) && ! is_string($value)) || ! ctype_digit((string) $value)
            || (int) $value < $min || (int) $value > $max) {
            throw new InvalidArgumentException($error);
        }

        return (int) $value;
    }

    private static function outputSize(string $script): int
    {
        $bytes = intdiv(strlen($script), 2);

        return 8 + strlen(BitcoinTransactionSigner::writeVarInt($bytes)) + $bytes;
    }

    private static function dust(string $script, int $relayRate): int
    {
        $spend = in_array(substr($script, 0, 2), ['00', '51'], true) ? 67 : 148;

        return (self::outputSize($script) + $spend) * $relayRate;
    }

    private static function fee(int $count, array $scripts, int $rate): int
    {
        $overhead = 8 + strlen(BitcoinTransactionSigner::writeVarInt($count))
            + strlen(BitcoinTransactionSigner::writeVarInt(count($scripts)));
        $base = $overhead + 41 * $count + array_sum(array_map(self::outputSize(...), $scripts));
        // Marker and flag plus up to 108 witness bytes per P2WPKH input.
        return intdiv(4 * $base + 2 + 108 * $count + 3, 4) * $rate;
    }

    public static function checkAmount(int $amount, string $script, int $relayRate): void
    {
        self::integer($amount, self::MAX_SAT, 'Invalid Bitcoin withdrawal amount.');
        if ($amount < self::dust($script, $relayRate)) {
            throw new InvalidArgumentException('Withdrawal amount below the Bitcoin dust threshold.');
        }
    }

    public static function build(array $utxos, string $destination, string $sender, ?int $amount, int $rate, int $relayRate = 3): array
    {
        self::integer($rate, 100000000, 'Invalid Bitcoin fee rate.');
        self::integer($relayRate, 100000000, 'Invalid Bitcoin dust relay rate.');
        $to = self::script($destination);
        $change = self::script($sender);
        if (! str_starts_with($change, '0014')) {
            throw new InvalidArgumentException('Bitcoin sender must use P2WPKH.');
        }
        if ($amount !== null) {
            self::checkAmount($amount, $to, $relayRate);
        }
        $available = [];
        $seen = [];
        $sum = 0;
        foreach ($utxos as $utxo) {
            $error = 'Invalid Bitcoin UTXO.';
            if (! is_array($utxo) || ! is_string($utxo['txid'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/iD', $utxo['txid'])) {
                throw new InvalidArgumentException($error);
            }
            $txid = strtolower($utxo['txid']);
            $vout = self::integer($utxo['vout'] ?? null, 0xffffffff, $error, 0);
            $value = self::integer($utxo['value'] ?? null, self::MAX_SAT, $error);
            $key = $txid.':'.$vout;
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Duplicate Bitcoin UTXO outpoint.');
            }
            $seen[$key] = true;
            if ((isset($utxo['status']) && ($utxo['status']['confirmed'] ?? false) !== true)
                || ($utxo['confirmed'] ?? true) !== true || ($utxo['spent'] ?? false) || ($utxo['spendable'] ?? true) !== true) {
                continue;
            }
            if (($sum += $value) > self::MAX_SAT) {
                throw new InvalidArgumentException($error);
            }
            $available[] = ['txid' => $txid, 'vout' => $vout, 'sequence' => 0xffffffff,
                'amount' => $value, 'scriptPubKey' => $change, 'witness' => []];
        }
        if (! $available) {
            throw new InvalidArgumentException('No spendable Bitcoin UTXOs available.');
        }
        usort($available, static fn ($a, $b) => $b['amount'] <=> $a['amount']);
        $inputs = [];
        $total = 0;
        foreach ($available as $input) {
            $inputs[] = $input;
            $total += $input['amount'];
            if ($amount !== null && $total >= $amount + self::fee(count($inputs), [$to], $rate)) {
                break;
            }
        }
        $net = $total - self::fee(count($inputs), [$to], $rate);
        if ($net <= 0 || ($amount !== null && $net < $amount)) {
            throw new InvalidArgumentException('Insufficient BTC to cover withdrawal and mining fees.');
        }
        $recipient = $amount ?? $net;
        self::checkAmount($recipient, $to, $relayRate);
        $outputs = [['amount' => $recipient, 'scriptPubKey' => $to]];
        if ($amount !== null) {
            $remaining = $total - $amount - self::fee(count($inputs), [$to, $change], $rate);
            if ($remaining >= self::dust($change, $relayRate)) {
                $outputs[] = ['amount' => $remaining, 'scriptPubKey' => $change];
            }
        }

        return ['version' => 1, 'inputs' => $inputs, 'outputs' => $outputs, 'locktime' => 0];
    }
}

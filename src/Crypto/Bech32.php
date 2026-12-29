<?php

namespace BlockchainSdk\Crypto;

class Bech32
{
    const CHARSET = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

    public static function encode(string $hrp, array $data, bool $bech32m = false): string
    {
        $combined = array_merge($data, self::createChecksum($hrp, $data, $bech32m));
        $result = $hrp.'1';
        foreach ($combined as $val) {
            $result .= self::CHARSET[$val];
        }

        return $result;
    }

    public static function encodeSegwit(string $hrp, int $version, string $program): string
    {
        $data = array_merge([$version], self::convertBits(unpack('C*', $program), 8, 5, true));

        return self::encode($hrp, $data, $version !== 0);
    }

    public static function decode(string $bech, bool $bech32m = false): ?array
    {
        if (strtolower($bech) !== $bech && strtoupper($bech) !== $bech) {
            return null;
        }
        $bech = strtolower($bech);
        $pos = strrpos($bech, '1');
        if ($pos === false || $pos < 1 || $pos + 7 > strlen($bech) || strlen($bech) > 90) {
            return null;
        }

        $hrp = strtolower(substr($bech, 0, $pos));
        $data = [];
        for ($i = $pos + 1; $i < strlen($bech); $i++) {
            $d = strpos(self::CHARSET, strtolower($bech[$i]));
            if ($d === false) {
                return null;
            }
            $data[] = $d;
        }

        if (! self::verifyChecksum($hrp, $data, $bech32m)) {
            return null;
        }

        return [$hrp, array_slice($data, 0, count($data) - 6)];
    }

    private static function verifyChecksum(string $hrp, array $data, bool $bech32m): bool
    {
        return self::polymod(array_merge(self::hrpExpand($hrp), $data)) === ($bech32m ? 0x2bc830a3 : 1);
    }

    private static function polymod(array $values): int
    {
        $chk = 1;
        $gen = [0x3B6A57B2, 0x26508E6D, 0x1EA119FA, 0x3D4233DD, 0x2A1462B3];
        foreach ($values as $v) {
            $b = $chk >> 25;
            $chk = (($chk & 0x1FFFFFF) << 5) ^ $v;
            for ($i = 0; $i < 5; $i++) {
                if (($b >> $i) & 1) {
                    $chk ^= $gen[$i];
                }
            }
        }

        return $chk;
    }

    private static function hrpExpand(string $hrp): array
    {
        $ret = [];
        for ($i = 0; $i < strlen($hrp); $i++) {
            $ret[] = ord($hrp[$i]) >> 5;
        }
        $ret[] = 0;
        for ($i = 0; $i < strlen($hrp); $i++) {
            $ret[] = ord($hrp[$i]) & 31;
        }

        return $ret;
    }

    private static function createChecksum(string $hrp, array $data, bool $bech32m): array
    {
        $values = array_merge(self::hrpExpand($hrp), $data, [0, 0, 0, 0, 0, 0]);
        $mod = self::polymod($values) ^ ($bech32m ? 0x2bc830a3 : 1);
        $ret = [];
        for ($i = 0; $i < 6; $i++) {
            $ret[] = ($mod >> 5 * (5 - $i)) & 31;
        }

        return $ret;
    }

    public static function convertBits(array $data, int $fromBits, int $toBits, bool $pad = true): array
    {
        $acc = 0;
        $bits = 0;
        $ret = [];
        $maxv = (1 << $toBits) - 1;
        foreach ($data as $value) {
            $acc = ($acc << $fromBits) | $value;
            $bits += $fromBits;
            while ($bits >= $toBits) {
                $bits -= $toBits;
                $ret[] = ($acc >> $bits) & $maxv;
            }
        }
        if ($pad && $bits > 0) {
            $ret[] = ($acc << ($toBits - $bits)) & $maxv;
        }

        return $ret;
    }
}

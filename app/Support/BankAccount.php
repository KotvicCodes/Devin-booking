<?php

namespace App\Support;

/** Czech domestic account number, e.g. 19-2000145399 / 0800. */
final class BankAccount
{
    /** Checks the format and the mod 11 checksum every Czech bank uses, which catches most typos. */
    public static function isValidNumber(string $number): bool
    {
        if (! preg_match('/^(?:(\d{1,6})-)?(\d{2,10})$/', $number, $match)) {
            return false;
        }

        return self::checksum($match[1]) && self::checksum($match[2]) && (int) $match[2] !== 0;
    }

    public static function isValidBankCode(string $code): bool
    {
        return (bool) preg_match('/^\d{4}$/', $code);
    }

    private static function checksum(string $digits): bool
    {
        $sum = 0;

        foreach (str_split(strrev($digits)) as $position => $digit) {
            $sum += (int) $digit * (2 ** $position % 11);
        }

        return $sum % 11 === 0;
    }
}

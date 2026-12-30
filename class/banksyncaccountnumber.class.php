<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

/**
 * Bank account number comparison that ignores how the number was written down.
 */
class BankSyncAccountNumber
{
    public static function normalize($value)
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $value));
    }

    /**
     * One comparable form. Hungarian accounts are published with 16 digits (as the tax
     * office does), exported by banks with 24, and may be entered as an IBAN.
     */
    public static function canonical($value)
    {
        $value = self::normalize($value);
        if (preg_match('/^HU\d{26}$/', $value)) return substr($value, 4);
        if (preg_match('/^\d{16}$/', $value)) return $value.'00000000';
        return $value;
    }

    public static function same($a, $b)
    {
        $a = self::canonical($a);
        return $a !== '' && $a === self::canonical($b);
    }
}

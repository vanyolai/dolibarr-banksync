<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

/**
 * Text normalization and bank-counterparty <-> Dolibarr-partner name comparison.
 */
class BankSyncNameMatcher
{
    /** Payment gateways that put "GATEWAY*merchant" into the counterparty name. "Mol*" is Mollie, not the MOL oil company. */
    const GATEWAY_PREFIX = '/^\s*(?:simplep(?:ay)?|mol(?:lie)?|barion|paypal|sumup|zettle|izettle)\s*\*\s*/i';

    /** @return int 0 = no match, 1 = similar, 2 = strong match */
    public static function strength($bankName, $targetName, $isCard = false)
    {
        if ($isCard) {
            $merchant = self::merchantName($bankName);
            if ($merchant !== '' && self::merchantMatches($merchant, $targetName)) return 2;
            $bankName = $merchant;
        }
        $a = self::normalizeCompanyName($bankName);
        $b = self::normalizeCompanyName($targetName);
        if ($a === '' || $b === '') return 0;
        $compactA = str_replace(' ', '', $a);
        $compactB = str_replace(' ', '', $b);
        // Below four letters only whole words count: "mol" is not in "molnar".
        if (strpos(' '.$a.' ', ' '.$b.' ') !== false || strpos(' '.$b.' ', ' '.$a.' ') !== false) return 2;
        if (strlen($compactA) >= 4 && strlen($compactB) >= 4 && (strpos($compactA, $compactB) !== false || strpos($compactB, $compactA) !== false)) return 2;
        similar_text($a, $b, $percentSpaced);
        similar_text($compactA, $compactB, $percentCompact);
        if (max($percentSpaced, $percentCompact) >= 72) return 1;
        return $isCard && self::startsWithFirstWord($bankName, $targetName) ? 1 : 0;
    }

    /** Merchant part of a card counterparty: "SIMPLEP*RIEL.HU" -> "RIEL". */
    public static function merchantName($bankName)
    {
        $name = trim((string) preg_replace(self::GATEWAY_PREFIX, '', (string) $bankName));
        // "Mol*OrderNr 3387037" names no merchant at all.
        if (preg_match('/^(?:order|rendel[eé]s)[a-z.: #-]*[0-9][0-9 -]*$/iu', $name)) return '';
        // Only a bare web address loses its ending; "tarhely.eu" may be the company name itself,
        // which still starts with the shortened form.
        if (preg_match('/^(?:www\.)?([a-z0-9][a-z0-9-]*)\.(?:hu|eu|com|net|org|shop|store)$/i', $name, $m)) return $m[1];
        return $name;
    }

    /** Name without the shop number and what follows it: "MOL 25055 sz. toltoall" -> "mol". Empty without a number. */
    public static function chainName($merchant)
    {
        return preg_match('/^([a-z][a-z ]*?) [a-z]*[0-9]/', self::normalizeText($merchant), $m) ? trim($m[1]) : '';
    }

    /** The name starts with one of the listed names, one per line: "Express One" covers "Express One - Softpos". */
    public static function startsWithAnyName($name, $list)
    {
        $name = self::normalizeCompanyName($name).' ';
        foreach (preg_split('/[\r\n;]+/', (string) $list) as $entry) {
            $entry = self::normalizeCompanyName($entry);
            if (strlen($entry) >= 3 && strpos($name, $entry.' ') === 0) return true;
        }
        return false;
    }

    /**
     * The merchant text is often a cut-off form of the legal name, so compare it with the
     * name from the start of any word: "powerbizt" fits "Power Biztonságtechnikai Kft.".
     */
    private static function merchantMatches($merchant, $targetName)
    {
        $needle = str_replace(' ', '', self::normalizeCompanyName($merchant));
        if (strlen($needle) < 4) return false;
        $words = explode(' ', self::normalizeCompanyName($targetName));
        while (!empty($words)) {
            if (strpos(implode('', $words), $needle) === 0) return true;
            array_shift($words);
        }
        return false;
    }

    /** "anrodiszlec" starts with the first word of "ANRO Épületdíszítés Kft.": a hint, not a proof. */
    private static function startsWithFirstWord($merchant, $targetName)
    {
        $words = explode(' ', self::normalizeCompanyName($targetName));
        // Everyday first words say nothing about the company.
        $common = array('auto', 'buda', 'budapest', 'elso', 'euro', 'europa', 'global', 'haza', 'hazai', 'hungaria', 'hungary', 'inter', 'magyar', 'online', 'pest', 'super', 'szuper', 'uzlet');
        if (strlen($words[0]) < 3 || in_array($words[0], $common, true)) return false;
        // "MOL 25055 sz. toltoall": as a separate word, three letters are enough.
        if (explode(' ', self::normalizeCompanyName($merchant))[0] === $words[0]) return true;
        return strlen($words[0]) >= 4 && strpos(str_replace(' ', '', self::normalizeCompanyName($merchant)), $words[0]) === 0;
    }

    public static function normalizeCompanyName($value)
    {
        $value = ' '.self::normalizeText($value).' ';
        $value = str_replace(array(
            ' korlatolt felelossegu tarsasag ', ' zartkoruen mukodo reszvenytarsasag ',
            ' nyilvanosan mukodo reszvenytarsasag ', ' beteti tarsasag ', ' kozkereseti tarsasag ',
        ), ' ', $value);
        $parts = array_values(array_filter(explode(' ', $value), function ($part) {
            return $part !== '' && !in_array($part, array('kft', 'bt', 'zrt', 'nyrt', 'kkt', 'ev', 'egyeni', 'vallalkozo'), true);
        }));
        return implode(' ', $parts);
    }

    public static function normalizeText($value)
    {
        $value = strtolower(self::ascii((string) $value));
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value);
        return trim(preg_replace('/\s+/', ' ', $value));
    }

    public static function ascii($value)
    {
        // The explicit map comes first: under the "C" locale, common for web servers,
        // iconv turns accented letters into "?" and would tear the words apart.
        $value = strtr((string) $value, array(
            'á'=>'a','Á'=>'A','é'=>'e','É'=>'E','í'=>'i','Í'=>'I','ó'=>'o','Ó'=>'O','ö'=>'o','Ö'=>'O','ő'=>'o','Ő'=>'O',
            'ú'=>'u','Ú'=>'U','ü'=>'u','Ü'=>'U','ű'=>'u','Ű'=>'U','ä'=>'a','Ä'=>'A','ß'=>'ss','č'=>'c','Č'=>'C','š'=>'s','Š'=>'S','ž'=>'z','Ž'=>'Z'
        ));
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if ($converted !== false) return $converted;
        }
        return $value;
    }
}

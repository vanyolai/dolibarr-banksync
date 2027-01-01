<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

/**
 * The open amount of an invoice as the bank account sees it.
 *
 * Dolibarr closes an invoice by its amount in the company currency. A bank transaction, and the
 * allocation that belongs to it, are in the currency of the bank account. This class translates
 * between the two. It only calculates and reads, and never writes.
 */
class BankSyncInvoiceCurrency
{
    /** Invoice and bank account are both in the company currency. */
    const MODE_SAME = 'same';
    /** An invoice in a foreign currency, paid from an account in the company currency. */
    const MODE_EXCHANGE = 'exchange';
    /** Invoice and bank account are in the same foreign currency. */
    const MODE_FOREIGN = 'foreign';

    /** A payment this close to the book value settles the invoice; the rest is an exchange difference. */
    const FULL_BAND = 0.05;

    /** Columns that view() needs, for a query with the invoice table as f. */
    public static function sqlFields($db, $targetType)
    {
        $isCustomer = (string) $targetType === 'customer_invoice';
        $sql = ' f.multicurrency_code, f.multicurrency_tx, f.multicurrency_total_ttc,';
        $sql .= ' COALESCE((SELECT SUM(pm.multicurrency_amount) FROM '.$db->prefix().($isCustomer ? 'paiement_facture' : 'paiementfourn_facturefourn').' AS pm';
        $sql .= ' WHERE pm.'.($isCustomer ? 'fk_facture' : 'fk_facturefourn').' = f.rowid), 0) AS paid_multicurrency,';
        return $sql;
    }

    /** @return object|null The amounts of one invoice, with the columns of sqlFields() */
    public static function load($db, $entity, $targetType, $targetId)
    {
        $isCustomer = (string) $targetType === 'customer_invoice';
        $sql = 'SELECT'.self::sqlFields($db, $targetType).' f.total_ttc,';
        $sql .= ' COALESCE((SELECT SUM(pf.amount) FROM '.$db->prefix().($isCustomer ? 'paiement_facture' : 'paiementfourn_facturefourn').' AS pf';
        $sql .= ' WHERE pf.'.($isCustomer ? 'fk_facture' : 'fk_facturefourn').' = f.rowid), 0) AS paid_amount';
        $sql .= ' FROM '.$db->prefix().($isCustomer ? 'facture' : 'facture_fourn').' AS f WHERE f.entity = '.((int) $entity).' AND f.rowid = '.((int) $targetId);
        $resql = $db->query($sql);
        if (!$resql) throw new RuntimeException($db->lasterror());
        $obj = $db->fetch_object($resql);
        $db->free($resql);
        return $obj ?: null;
    }

    /**
     * @param string $bankCurrency    Currency of the bank transaction
     * @param string $companyCurrency
     * @param object $invoice         Columns of sqlFields() and total_ttc
     * @param float  $openBase        Open amount in the company currency
     * @return array{mode:string,currency:string,rate:float,open:float,open_base:float,open_foreign:float}|null
     *         open is in the currency of the bank; null when the account cannot pay this invoice
     */
    public static function view($bankCurrency, $companyCurrency, $invoice, $openBase)
    {
        $bank = self::code($bankCurrency);
        $company = self::code($companyCurrency);
        $code = self::code($invoice->multicurrency_code);
        $rate = (float) $invoice->multicurrency_tx;
        $openBase = (float) $openBase;
        if ($code === '' || $code === $company || $rate <= 0 || abs((float) $invoice->multicurrency_total_ttc) < 0.005) {
            if ($bank !== $company) return null;
            return array('mode' => self::MODE_SAME, 'currency' => $company, 'rate' => 1.0, 'open' => $openBase, 'open_base' => $openBase, 'open_foreign' => $openBase);
        }
        if ($bank !== $company && $bank !== $code) return null;

        // The stored amount is exact, the converted one may be off by the rounding of the company currency.
        $stored = (float) $invoice->multicurrency_total_ttc - (float) $invoice->paid_multicurrency;
        $foreign = round($openBase * $rate, 2);
        if (abs($openBase - (float) $invoice->total_ttc) < 0.00001) $foreign = (float) $invoice->multicurrency_total_ttc;
        elseif (abs($openBase) > 0.00001 && abs($stored - $foreign) < 0.025) $foreign = round($stored, 2);
        $mode = $bank === $company ? self::MODE_EXCHANGE : self::MODE_FOREIGN;
        return array('mode' => $mode, 'currency' => $code, 'rate' => $rate, 'open' => $mode === self::MODE_EXCHANGE ? $openBase : $foreign, 'open_base' => $openBase, 'open_foreign' => $foreign);
    }

    /**
     * What an allocation settles of the invoice in the company currency.
     *
     * @param array<string,mixed> $view
     * @param float               $allocated In the currency of the bank
     * @param bool|null           $full      The person's answer whether the invoice is settled in full, null when not asked
     * @param float|null          $original  Amount in the currency of the invoice, when the bank told it
     * @return float|null Null for an invoice in the company currency, which the allocation itself settles
     */
    public static function settled(array $view, $allocated, $full = null, $original = null, $decimals = 2)
    {
        $allocated = (float) $allocated;
        if ($view['mode'] === self::MODE_SAME) return null;
        if ($view['mode'] === self::MODE_FOREIGN) {
            if (abs($allocated - $view['open_foreign']) < 0.005) return $view['open_base'];
            return round($allocated / $view['rate'], $decimals);
        }
        if ($full === true) return $view['open_base'];
        if ($original !== null) {
            $original = $allocated < 0 ? -abs($original) : abs($original);
            if ($full === null && abs($original - $view['open_foreign']) < 0.015) return $view['open_base'];
            return round($original / $view['rate'], $decimals);
        }
        if ($full === null && self::isNear($allocated, $view['open_base'])) return $view['open_base'];
        return $allocated;
    }

    /** The bank amount when the payment looks like the whole invoice, otherwise as much as both have. */
    public static function defaultAllocation(array $view, $bankAmount, $original = null)
    {
        $bankAmount = (float) $bankAmount;
        $isWhole = $original !== null ? abs(abs($original) - $view['open_foreign']) < 0.015 : self::isNear($bankAmount, $view['open_base']);
        if ($view['mode'] === self::MODE_EXCHANGE && $view['open_base'] > 0 && ($isWhole || $original !== null)) return $bankAmount;
        return min($bankAmount, $view['open']);
    }

    /** Within the band in which a difference comes from the exchange rate, and not from a part payment. */
    public static function isNear($amount, $openBase)
    {
        return (float) $amount * (float) $openBase > 0 && abs((float) $amount - (float) $openBase) <= self::FULL_BAND * abs((float) $openBase) + 0.00001;
    }

    /**
     * The amount that the partner asked for, when the bank converted it. Wise tells it, and the import
     * writes it at the end of the reference: "Order 12 (517.85 EUR)". In the text of any other
     * bank the same pattern would be the partner's own words, so it is not read there.
     *
     * @return array{amount:float,currency:string}|null
     */
    public static function original($transaction)
    {
        if (strpos((string) $transaction->provider, 'wise') !== 0) return null;
        if (!preg_match('/(?:^|\s)\((\d+(?:\.\d+)?) ([A-Z]{3})\)$/', trim((string) $transaction->reference), $m)) return null;
        return array('amount' => (float) $m[1], 'currency' => $m[2]);
    }

    /** The same, only when it is in the currency of this invoice. */
    public static function originalFor($transaction, array $view)
    {
        $original = self::original($transaction);
        return $original !== null && $view['mode'] === self::MODE_EXCHANGE && $original['currency'] === $view['currency'] ? $original['amount'] : null;
    }

    /** @return array{exchange:bool,invoice_currency:string,invoice_open:string} Part of a candidate: what the pages show of an invoice in a foreign currency */
    public static function fields(array $view)
    {
        $isForeign = $view['mode'] !== self::MODE_SAME;
        return array(
            'exchange' => $view['mode'] === self::MODE_EXCHANGE,
            'invoice_currency' => $isForeign ? (string) $view['currency'] : '',
            'invoice_open' => $isForeign ? number_format($view['open_foreign'], 8, '.', '') : '',
        );
    }

    private static function code($value)
    {
        return strtoupper(trim((string) $value));
    }
}

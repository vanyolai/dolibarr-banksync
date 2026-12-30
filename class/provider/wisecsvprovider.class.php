<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/../bankdataproviderinterface.class.php';
require_once __DIR__.'/../bankstatement.class.php';
require_once __DIR__.'/../banktransaction.class.php';

/**
 * Parser for the "transaction history" CSV export of Wise.
 *
 * The file holds the movements of every currency balance, so it becomes one statement per
 * currency. The headers are in the language of the Wise account, so the columns are read by
 * their position, and every row is checked strictly instead.
 */
class WiseCsvProvider implements BankDataProviderInterface
{
    const PROVIDER_KEY = 'wise_csv';
    /** Wise exports carry no account number; the currency tells the balances apart. */
    const ACCOUNT_NUMBER = 'WISE';
    /** Code of the fee entries that this parser splits off. */
    const CODE_FEE = 'FEE';
    /** Marks an entry of the API whose amount includes a fee that only the CSV export states. */
    const RAW_FEE_INCLUDED = 'banksync_fee_included';

    const COL_ID = 0;
    const COL_STATUS = 1;
    const COL_DIRECTION = 2;
    const COL_CREATED = 3;
    const COL_FINISHED = 4;
    const COL_SOURCE_FEE = 5;
    const COL_SOURCE_FEE_CURRENCY = 6;
    const COL_TARGET_FEE = 7;
    const COL_TARGET_FEE_CURRENCY = 8;
    const COL_SOURCE_NAME = 9;
    const COL_SOURCE_AMOUNT = 10;
    const COL_SOURCE_CURRENCY = 11;
    const COL_TARGET_NAME = 12;
    const COL_TARGET_AMOUNT = 13;
    const COL_TARGET_CURRENCY = 14;
    const COL_REFERENCE = 16;
    const COL_CATEGORY = 19;

    /** @var array<string,BankStatement> */
    private $statements = array();
    /** @var int */
    private $ignoredRows = 0;

    public function getKey()
    {
        return self::PROVIDER_KEY;
    }

    public function getLabel()
    {
        return 'Wise CSV';
    }

    public function getSourceType()
    {
        return 'file';
    }

    /** Id of an entry, the same for the CSV export and the API. */
    public static function entryId($id, $side, $currency)
    {
        return hash('sha256', implode("\x1f", array(self::PROVIDER_KEY, $id, $side, $currency)));
    }

    /** Rows of the last file that moved no money: pending or cancelled ones, or moves within the account. */
    public function getIgnoredRows()
    {
        return $this->ignoredRows;
    }

    public function fetchAll(array $context)
    {
        if (empty($context['path']) || !is_string($context['path'])) throw new InvalidArgumentException('Wise CSV provider requires context[path].');
        if (!is_readable($context['path'])) throw new RuntimeException('CSV file is not readable.');
        $handle = fopen($context['path'], 'rb');
        if ($handle === false) throw new RuntimeException('Unable to open CSV file.');

        $this->statements = array();
        $this->ignoredRows = 0;
        $headers = null;
        $line = 0;
        try {
            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                $line++;
                $row = array_map(function ($value) { return trim((string) $value); }, $row);
                if (implode('', $row) === '') continue;
                if ($headers === null) {
                    $row[0] = trim(preg_replace('/^\xEF\xBB\xBF/', '', $row[0]), " \"");
                    if (count($row) <= self::COL_REFERENCE) throw new RuntimeException('This is not a Wise transaction history CSV file.');
                    $headers = $row;
                    continue;
                }
                $this->readRow($headers, $row, $line);
            }
        } finally {
            fclose($handle);
        }
        if ($headers === null) throw new RuntimeException('The CSV file is empty.');
        if (empty($this->statements) && $this->ignoredRows === 0) throw new RuntimeException('The Wise CSV file contains no transactions.');

        ksort($this->statements);
        return array_values($this->statements);
    }

    private function readRow(array $headers, array $row, $line)
    {
        if (count($row) <= self::COL_REFERENCE || !preg_match('/^([A-Z][A-Z_]*)-\S+$/', $row[self::COL_ID], $match) || !preg_match('/^[A-Z_]+$/', $row[self::COL_STATUS])) {
            throw new RuntimeException('Unexpected Wise CSV row on line '.((int) $line).'.');
        }
        // CARD_TRANSACTION, BALANCE_TRANSACTION: the short form is enough in the list.
        $code = preg_replace('/_TRANSACTION$/', '', $match[1]);
        $direction = $row[self::COL_DIRECTION];
        if (!in_array($direction, array('IN', 'OUT', 'NEUTRAL'), true)) throw new RuntimeException('Invalid direction on CSV line '.((int) $line).'.');
        // A refund of a card payment is a row of its own with this status, and its money did arrive.
        $refund = $code === 'CARD' && $row[self::COL_STATUS] === 'REFUNDED' && $direction === 'IN';
        if ($row[self::COL_STATUS] !== 'COMPLETED' && !$refund) {
            $this->ignoredRows++;
            return;
        }

        $source = array($this->amount($row[self::COL_SOURCE_AMOUNT], $line), $this->currency($row[self::COL_SOURCE_CURRENCY], $line));
        $target = array($this->amount($row[self::COL_TARGET_AMOUNT], $line), $this->currency($row[self::COL_TARGET_CURRENCY], $line));
        if ($direction === 'NEUTRAL' && $source[1] === $target[1]) {
            // Moved between a balance and a jar of the same account.
            $this->ignoredRows++;
            return;
        }

        $raw = array();
        foreach ($row as $i => $value) $raw[isset($headers[$i]) && $headers[$i] !== '' ? $headers[$i] : 'column '.$i] = $value;
        $date = $this->date($row[self::COL_FINISHED] !== '' ? $row[self::COL_FINISHED] : $row[self::COL_CREATED], $line);
        // What the merchant or the partner charged, when Wise converted it.
        $converted = $source[1] !== $target[1];
        $base = array('id' => $row[self::COL_ID], 'code' => $code, 'date' => $date, 'line' => $line, 'raw' => $raw,
            'type' => isset($row[self::COL_CATEGORY]) ? $row[self::COL_CATEGORY] : '');

        // Both amounts are net of the fee of their own side. The fee gets an entry of its own, so
        // that the payment equals the invoice and the entries together equal the balance movement.
        if ($direction !== 'IN') {
            $note = $converted ? $target[0].' '.$target[1] : '';
            $this->add($base, 'out', '-'.$source[0], $source[1], $row[self::COL_TARGET_NAME], $row[self::COL_REFERENCE], $note);
            $this->addFee($base, 'fee-out', $row[self::COL_SOURCE_FEE], $row[self::COL_SOURCE_FEE_CURRENCY], $source[1], $row[self::COL_TARGET_NAME], $line);
        }
        if ($direction !== 'OUT') {
            $note = $converted ? $source[0].' '.$source[1] : '';
            $fee = $this->feeAmount($row[self::COL_TARGET_FEE], $row[self::COL_TARGET_FEE_CURRENCY], $target[1], $line);
            $gross = $fee === '' ? $target[0] : number_format((float) $target[0] + (float) $fee, 2, '.', '');
            $this->add($base, 'in', $gross, $target[1], $row[self::COL_SOURCE_NAME], $row[self::COL_REFERENCE], $note);
            $this->addFee($base, 'fee-in', $row[self::COL_TARGET_FEE], $row[self::COL_TARGET_FEE_CURRENCY], $target[1], $row[self::COL_SOURCE_NAME], $line);
        }
    }

    /** The fee that lowers the balance of this side, or '' when there is none. */
    private function feeAmount($value, $feeCurrency, $balanceCurrency, $line)
    {
        if ($value === '') return '';
        $amount = $this->amount($value, $line);
        if ((float) $amount <= 0) return '';
        if ($feeCurrency !== '' && $this->currency($feeCurrency, $line) !== $balanceCurrency) {
            throw new RuntimeException('The fee currency differs from the balance currency on CSV line '.((int) $line).'.');
        }
        return $amount;
    }

    private function addFee(array $base, $side, $value, $feeCurrency, $balanceCurrency, $partner, $line)
    {
        $amount = $this->feeAmount($value, $feeCurrency, $balanceCurrency, $line);
        if ($amount === '') return;
        $base['code'] = self::CODE_FEE;
        $this->add($base, $side, '-'.$amount, $balanceCurrency, 'Wise', $partner, '');
    }

    private function add(array $base, $side, $amount, $currency, $partner, $reference, $note)
    {
        if ((float) $amount == 0.0) return;
        if (!isset($this->statements[$currency])) {
            $statement = new BankStatement();
            $statement->provider = $this->getKey();
            $statement->accountNumber = self::ACCOUNT_NUMBER;
            $statement->currency = $currency;
            $this->statements[$currency] = $statement;
        }
        $statement = $this->statements[$currency];
        if ($statement->periodStart === '' || $base['date'] < $statement->periodStart) $statement->periodStart = $base['date'];
        if ($statement->periodEnd === '' || $base['date'] > $statement->periodEnd) $statement->periodEnd = $base['date'];

        $transaction = new BankTransaction();
        $transaction->provider = $this->getKey();
        $transaction->accountNumber = self::ACCOUNT_NUMBER;
        $transaction->externalTransactionId = $base['id'];
        // Only the id and the side: Wise may complete the other fields of a row later.
        $transaction->externalEntryId = self::entryId($base['id'], $side, $currency);
        $transaction->valueDate = $base['date'];
        $transaction->bookingDate = $base['date'];
        $transaction->direction = $amount[0] === '-' ? 'debit' : 'credit';
        $transaction->amount = $amount;
        $transaction->currency = $currency;
        $transaction->transactionType = $base['type'];
        $transaction->transactionCode = substr($base['code'], 0, 32);
        $transaction->counterpartyName = $partner;
        $transaction->reference = trim($reference.($note !== '' ? ' ('.$note.')' : ''));
        $transaction->sourceLine = (int) $base['line'];
        $transaction->rawData = $base['raw'];
        $statement->addTransaction($transaction);
    }

    private function amount($value, $line)
    {
        if (!preg_match('/^\d+(?:\.\d+)?$/', $value)) throw new RuntimeException('Invalid amount on CSV line '.((int) $line).': '.$value);
        return $value;
    }

    private function currency($value, $line)
    {
        if (!preg_match('/^[A-Z]{3}$/', $value)) throw new RuntimeException('Invalid currency on CSV line '.((int) $line).': '.$value);
        return $value;
    }

    private function date($value, $line)
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));
        if ($date === false || $date->format('Y-m-d') !== substr($value, 0, 10)) throw new RuntimeException('Invalid date on CSV line '.((int) $line).': '.$value);
        return $date->format('Y-m-d');
    }
}

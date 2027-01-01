<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/banksyncinvoicecurrency.class.php';

/**
 * Generic reconciliation allocation manager.
 *
 * One bank transaction may have multiple allocations. The target is intentionally
 * polymorphic so later posting handlers can translate targets into native Dolibarr
 * payment/settlement objects.
 */
class BankSyncMatchManager
{
    const TARGET_CUSTOMER_INVOICE = 'customer_invoice';
    const TARGET_SUPPLIER_INVOICE = 'supplier_invoice';
    const TARGET_SALARY = 'salary';
    const TARGET_SOCIAL_CONTRIBUTION = 'social_contribution';
    const TARGET_VAT = 'vat';
    const TARGET_EXPENSE_REPORT = 'expense_report';
    const TARGET_TAX = 'tax';
    const TARGET_BANK_FEE = 'bank_fee';
    const TARGET_INTERNAL_TRANSFER = 'internal_transfer';
    /** The opposite bank transaction of money sent by mistake and sent back; both point at each other. */
    const TARGET_RETURNED_PAYMENT = 'returned_payment';
    const TARGET_OTHER = 'other';

    /** Start of the match method when the partner is known only from earlier matches. */
    const METHOD_LEARNED = 'auto-confirm:learned:';

    /** Match method of a confirmed match that was released because its document is gone. */
    const METHOD_TARGET_DELETED = 'released:target-deleted';

    /** Table that holds the documents of a target type. */
    const TARGET_TABLES = array(
        self::TARGET_CUSTOMER_INVOICE => 'facture',
        self::TARGET_SUPPLIER_INVOICE => 'facture_fourn',
        self::TARGET_SALARY => 'salary',
        self::TARGET_SOCIAL_CONTRIBUTION => 'chargesociales',
        self::TARGET_VAT => 'tva',
        self::TARGET_INTERNAL_TRANSFER => 'bank_account',
        self::TARGET_RETURNED_PAYMENT => 'banksync_transaction',
    );

    /** @var DoliDB */
    private $db;
    /** @var int */
    private $entity;

    public function __construct($db, $entity)
    {
        $this->db = $db;
        $this->entity = (int) $entity;
    }

    /** @param bool|null $full The person's answer whether an invoice in a foreign currency is settled in full */
    public function upsert($transactionId, $targetType, $targetId, $allocatedAmount, $confidence, $method, $status, $userId, $full = null)
    {
        $transactionId = (int) $transactionId;
        $targetId = (int) $targetId;
        $confidence = max(0, min(100, (int) $confidence));
        $status = in_array($status, array('suggested', 'confirmed', 'rejected', 'posted'), true) ? $status : 'suggested';
        $allocatedAmount = $this->allocationFor($transactionId, $allocatedAmount);
        if ($transactionId <= 0 || $targetId <= 0 || trim((string) $targetType) === '') {
            throw new InvalidArgumentException('Invalid reconciliation target.');
        }

        $settled = in_array($status, array('confirmed', 'posted'), true) ? $this->settlementFor($transactionId, $targetType, $targetId, $allocatedAmount, $full) : null;
        $existing = $this->findExisting($transactionId, $targetType, $targetId);
        if ($existing) {
            $id = (int) $existing->rowid;
            $sql = 'UPDATE '.$this->db->prefix().'banksync_match SET';
            $sql .= " allocated_amount = '".$this->db->escape($allocatedAmount)."', settled_amount = ".self::nullableAmount($settled);
            $sql .= ', confidence = '.$confidence;
            $sql .= ", match_method = '".$this->db->escape((string) $method)."'";
            $sql .= ", status = '".$this->db->escape($status)."'";
            $sql .= ', fk_user_modif = '.((int) $userId);
            $sql .= ' WHERE rowid = '.$id.' AND entity = '.$this->entity;
            if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());
            $this->syncTransactionStatus($transactionId);
            return $id;
        }

        $id = $this->insert($transactionId, $targetType, $targetId, $allocatedAmount, $confidence, $method, $status, $userId, $settled);
        $this->syncTransactionStatus($transactionId);
        return $id;
    }

    public function upsertSuggestion($transactionId, $targetType, $targetId, $allocatedAmount, $confidence, $method, $userId)
    {
        $existing = $this->findExisting($transactionId, $targetType, $targetId);
        if ($existing) {
            if ((string) $existing->status !== 'suggested') return (int) $existing->rowid;
            $sql = 'UPDATE '.$this->db->prefix().'banksync_match SET';
            $sql .= " allocated_amount = '".$this->db->escape($this->allocationFor($transactionId, $allocatedAmount))."'";
            $sql .= ', confidence = '.max(0, min(100, (int) $confidence));
            $sql .= ", match_method = '".$this->db->escape((string) $method)."'";
            $sql .= ', fk_user_modif = '.((int) $userId);
            $sql .= ' WHERE rowid = '.((int) $existing->rowid).' AND entity = '.$this->entity;
            if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());
            return (int) $existing->rowid;
        }
        return $this->insert($transactionId, $targetType, $targetId, $allocatedAmount, $confidence, $method, 'suggested', $userId);
    }

    public function clearSuggested($transactionId)
    {
        $sql = 'DELETE FROM '.$this->db->prefix().'banksync_match';
        $sql .= ' WHERE entity = '.$this->entity.' AND fk_transaction = '.((int) $transactionId);
        $sql .= " AND status = 'suggested'";
        if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());
    }

    /** @param bool|null $full See upsert() */
    public function setStatus($matchId, $status, $userId, $transactionId = 0, $allocatedAmount = null, $full = null)
    {
        if (!in_array($status, array('suggested', 'confirmed', 'rejected', 'posted'), true)) {
            throw new InvalidArgumentException('Invalid reconciliation status.');
        }
        $sql = 'SELECT fk_transaction, target_type, target_id, allocated_amount FROM '.$this->db->prefix().'banksync_match';
        $sql .= ' WHERE rowid = '.((int) $matchId).' AND entity = '.$this->entity;
        if ((int) $transactionId > 0) $sql .= ' AND fk_transaction = '.((int) $transactionId);
        $sql .= ' LIMIT 1';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$obj) throw new RuntimeException('Reconciliation match not found.');
        $actualTransactionId = (int) $obj->fk_transaction;
        if ((string) $obj->target_type === self::TARGET_RETURNED_PAYMENT && in_array($status, array('confirmed', 'rejected'), true)) {
            if ($status === 'confirmed') $this->confirmReturnedPayment($actualTransactionId, (int) $obj->target_id, 0, 'manual', $userId);
            else $this->rejectReturnedPayment($actualTransactionId, (int) $obj->target_id, $userId);
            return;
        }

        $sql = 'UPDATE '.$this->db->prefix().'banksync_match';
        $sql .= " SET status = '".$this->db->escape($status)."', fk_user_modif = ".((int) $userId);
        if ($allocatedAmount !== null && $allocatedAmount !== '') {
            $allocatedAmount = $this->allocationFor($actualTransactionId, $allocatedAmount);
            $sql .= ", allocated_amount = '".$this->db->escape($allocatedAmount)."'";
        } else {
            $allocatedAmount = (string) $obj->allocated_amount;
        }
        if ($status === 'confirmed') $sql .= ', settled_amount = '.self::nullableAmount($this->settlementFor($actualTransactionId, (string) $obj->target_type, (int) $obj->target_id, $allocatedAmount, $full));
        $sql .= ' WHERE rowid = '.((int) $matchId).' AND entity = '.$this->entity;
        if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());
        $this->syncTransactionStatus($actualTransactionId);
    }

    /** Approves both sides of a returned payment, or neither. */
    public function confirmReturnedPayment($transactionId, $otherId, $confidence, $method, $userId)
    {
        $this->db->begin();
        try {
            $sides = array();
            $sql = 'SELECT rowid, amount, currency, status FROM '.$this->db->prefix().'banksync_transaction';
            $sql .= ' WHERE entity = '.$this->entity.' AND rowid IN ('.((int) $transactionId).', '.((int) $otherId).') ORDER BY rowid FOR UPDATE';
            $resql = $this->db->query($sql);
            if (!$resql) throw new RuntimeException($this->db->lasterror());
            while ($obj = $this->db->fetch_object($resql)) $sides[(int) $obj->rowid] = $obj;
            $this->db->free($resql);
            if (count($sides) !== 2) throw new RuntimeException('BankSyncReturnedOtherTaken');
            list($a, $b) = array_values($sides);
            if (abs((float) $a->amount + (float) $b->amount) > 0.00001 || (string) $a->currency !== (string) $b->currency) throw new RuntimeException('BankSyncReturnedOtherTaken');
            foreach (array((int) $transactionId => (int) $otherId, (int) $otherId => (int) $transactionId) as $id => $target) {
                $settled = false;
                foreach ($this->getForTransaction($id) as $match) {
                    if (!in_array((string) $match->status, array('confirmed', 'posted'), true)) continue;
                    if ((string) $match->target_type !== self::TARGET_RETURNED_PAYMENT || (int) $match->target_id !== $target) throw new RuntimeException('BankSyncReturnedOtherTaken');
                    $settled = true;
                }
                // A side that is posted already, or approved before, stays as it is.
                if ($settled) continue;
                if (in_array((string) $sides[$id]->status, array('ignored', 'posted'), true)) throw new RuntimeException('BankSyncReturnedOtherTaken');
                $this->upsert($id, self::TARGET_RETURNED_PAYMENT, $target, number_format(abs((float) $sides[$id]->amount), 8, '.', ''), $confidence, $method, 'confirmed', $userId);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    private function rejectReturnedPayment($transactionId, $otherId, $userId)
    {
        $pairs = 'entity = '.$this->entity." AND target_type = '".self::TARGET_RETURNED_PAYMENT."'";
        $pairs .= ' AND ((fk_transaction = '.((int) $transactionId).' AND target_id = '.((int) $otherId).') OR (fk_transaction = '.((int) $otherId).' AND target_id = '.((int) $transactionId).'))';
        $this->db->begin();
        try {
            $resql = $this->db->query('SELECT rowid FROM '.$this->db->prefix().'banksync_match WHERE '.$pairs." AND status = 'posted'");
            if (!$resql) throw new RuntimeException($this->db->lasterror());
            $posted = $this->db->num_rows($resql) > 0;
            $this->db->free($resql);
            if ($posted) throw new RuntimeException('BankSyncReturnedOtherPosted');
            if (!$this->db->query('UPDATE '.$this->db->prefix()."banksync_match SET status = 'rejected', fk_user_modif = ".((int) $userId).' WHERE '.$pairs)) throw new RuntimeException($this->db->lasterror());
            $this->syncTransactionStatus($transactionId);
            $this->syncTransactionStatus($otherId);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    /** @return int The other side of an approved returned payment, 0 without one */
    public function returnedCounterpart($transactionId)
    {
        foreach ($this->getForTransaction($transactionId) as $match) {
            if ((string) $match->target_type === self::TARGET_RETURNED_PAYMENT && in_array((string) $match->status, array('confirmed', 'posted'), true)) return (int) $match->target_id;
        }
        return 0;
    }

    /**
     * Amounts already confirmed for other transactions but not posted yet. Posted ones are
     * Dolibarr payments and lower the open balance by themselves. Invoices are counted in the
     * company currency, whatever the currency of the bank account is.
     *
     * @return array<int,array{amount:float,transaction_id:int}> Keyed by target id
     */
    public function getReservedAmounts($targetType, $exceptTransactionId)
    {
        $reserved = array();
        $sql = 'SELECT target_id, SUM(COALESCE(settled_amount, allocated_amount)) AS amount, MIN(fk_transaction) AS fk_transaction FROM '.$this->db->prefix().'banksync_match';
        $sql .= ' WHERE entity = '.$this->entity." AND status = 'confirmed' AND fk_transaction <> ".((int) $exceptTransactionId);
        $sql .= " AND target_type = '".$this->db->escape((string) $targetType)."' GROUP BY target_id";
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        while ($obj = $this->db->fetch_object($resql)) $reserved[(int) $obj->target_id] = array('amount' => (float) $obj->amount, 'transaction_id' => (int) $obj->fk_transaction);
        $this->db->free($resql);
        return $reserved;
    }

    /**
     * What an allocation settles of an invoice in a foreign currency, in the company currency.
     *
     * @return float|null Null when the allocation itself is that amount
     */
    public function settlementFor($transactionId, $targetType, $targetId, $allocated, $full = null)
    {
        global $conf;
        if (!in_array((string) $targetType, array(self::TARGET_CUSTOMER_INVOICE, self::TARGET_SUPPLIER_INVOICE), true)) return null;
        $invoice = BankSyncInvoiceCurrency::load($this->db, $this->entity, $targetType, $targetId);
        if (!$invoice) return null;
        $sql = 'SELECT currency, provider, reference FROM '.$this->db->prefix().'banksync_transaction WHERE rowid = '.((int) $transactionId).' AND entity = '.$this->entity;
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $transaction = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$transaction) return null;
        $reserved = $this->getReservedAmounts($targetType, $transactionId);
        $used = (float) $invoice->paid_amount + (isset($reserved[(int) $targetId]) ? $reserved[(int) $targetId]['amount'] : 0.0);
        $view = BankSyncInvoiceCurrency::view((string) $transaction->currency, (string) $conf->currency, $invoice, self::openAmount((float) $invoice->total_ttc, $used));
        if ($view === null) return null;
        return BankSyncInvoiceCurrency::settled($view, $allocated, $full, $this->originalOfWhole($transactionId, $transaction, $targetType, $targetId, $view), getDolGlobalInt('MAIN_MAX_DECIMALS_TOT', 2));
    }

    /** The converted amount that the bank told belongs to the whole payment, so it says nothing once the payment is divided. */
    private function originalOfWhole($transactionId, $transaction, $targetType, $targetId, array $view)
    {
        foreach ($this->getForTransaction($transactionId) as $match) {
            if (in_array((string) $match->status, array('confirmed', 'posted'), true) && ((string) $match->target_type !== (string) $targetType || (int) $match->target_id !== (int) $targetId)) return null;
        }
        return BankSyncInvoiceCurrency::originalFor($transaction, $view);
    }

    private static function nullableAmount($amount)
    {
        return $amount === null ? 'NULL' : number_format((float) $amount, 8, '.', '');
    }

    /**
     * Releases confirmed, not yet posted matches whose document was deleted in Dolibarr, for
     * example to be imported again. Otherwise they would keep the transaction reconciled with
     * nothing to show for it. The rows stay as rejected ones, with their own method.
     *
     * @param int $transactionId 0 = all transactions
     * @return int Number of released matches
     */
    public function releaseDeletedTargets($userId, $transactionId = 0)
    {
        $released = array();
        foreach (self::TARGET_TABLES as $type => $table) {
            $sql = 'SELECT m.rowid, m.fk_transaction FROM '.$this->db->prefix().'banksync_match AS m';
            $sql .= ' INNER JOIN '.$this->db->prefix().'banksync_transaction AS t ON t.rowid = m.fk_transaction AND t.entity = m.entity';
            $sql .= ' LEFT JOIN '.$this->db->prefix().$table.' AS d ON d.rowid = m.target_id';
            $sql .= ' WHERE m.entity = '.$this->entity." AND m.target_type = '".$this->db->escape($type)."' AND m.status = 'confirmed'";
            $sql .= " AND t.status <> 'posted' AND d.rowid IS NULL";
            if ((int) $transactionId > 0) $sql .= ' AND m.fk_transaction = '.((int) $transactionId);
            $resql = $this->db->query($sql);
            if (!$resql) throw new RuntimeException($this->db->lasterror());
            while ($obj = $this->db->fetch_object($resql)) $released[(int) $obj->rowid] = (int) $obj->fk_transaction;
            $this->db->free($resql);
        }
        foreach ($released as $matchId => $id) {
            $sql = 'UPDATE '.$this->db->prefix()."banksync_match SET match_method = '".$this->db->escape(self::METHOD_TARGET_DELETED)."'";
            $sql .= ' WHERE rowid = '.$matchId.' AND entity = '.$this->entity;
            if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());
            $this->setStatus($matchId, 'rejected', $userId, $id);
        }
        return count($released);
    }

    /** True when other confirmed matches already cover the whole bank amount. */
    public function isCoveredByOthers($transactionId, $targetType, $targetId)
    {
        $summary = $this->getAllocationSummary($transactionId);
        $others = 0.0;
        $found = false;
        foreach ($this->getForTransaction($transactionId) as $match) {
            if (!in_array((string) $match->status, array('confirmed', 'posted'), true)) continue;
            if ((string) $match->target_type === (string) $targetType && (int) $match->target_id === (int) $targetId) continue;
            $others += (float) $match->allocated_amount;
            $found = true;
        }
        return $found && abs((float) $summary['target_amount'] - $others) <= (float) $summary['tolerance'] + 0.00001;
    }

    public function getForTransaction($transactionId)
    {
        $rows = array();
        $sql = 'SELECT rowid, target_type, target_id, allocated_amount, settled_amount, confidence, match_method, status';
        $sql .= ' FROM '.$this->db->prefix().'banksync_match';
        $sql .= ' WHERE entity = '.$this->entity.' AND fk_transaction = '.((int) $transactionId);
        $sql .= " ORDER BY CASE status WHEN 'confirmed' THEN 0 WHEN 'posted' THEN 1 WHEN 'suggested' THEN 2 ELSE 3 END, confidence DESC, rowid ASC";
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        while ($obj = $this->db->fetch_object($resql)) $rows[] = $obj;
        $this->db->free($resql);
        return $rows;
    }

    public function getAllocationSummary($transactionId)
    {
        $transactionId = (int) $transactionId;
        $sql = 'SELECT amount, currency FROM '.$this->db->prefix().'banksync_transaction';
        $sql .= ' WHERE rowid = '.$transactionId.' AND entity = '.$this->entity.' LIMIT 1';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $tx = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$tx) throw new RuntimeException('BankSync transaction not found.');

        $sql = 'SELECT';
        $sql .= " COALESCE(SUM(CASE WHEN status IN ('confirmed','posted') THEN allocated_amount ELSE 0 END),0) AS allocated_amount,";
        $sql .= " SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_count,";
        $sql .= " SUM(CASE WHEN status = 'posted' THEN 1 ELSE 0 END) AS posted_count";
        $sql .= ' FROM '.$this->db->prefix().'banksync_match';
        $sql .= ' WHERE entity = '.$this->entity.' AND fk_transaction = '.$transactionId;
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $sum = $this->db->fetch_object($resql);
        $this->db->free($resql);

        $target = abs((float) $tx->amount);
        $allocated = (float) $sum->allocated_amount;
        $remaining = $target - $allocated;
        $tolerance = self::roundingTolerance((string) $tx->currency);
        $exact = abs($remaining) <= 0.00001;
        $balanced = abs($remaining) <= $tolerance;
        $roundingDifference = $balanced && !$exact ? $remaining : 0.0;

        return array(
            'transaction_amount' => (float) $tx->amount,
            'target_amount' => $target,
            'allocated_amount' => $allocated,
            'remaining_amount' => $remaining,
            'rounding_difference' => $roundingDifference,
            'tolerance' => $tolerance,
            'exact' => $exact,
            'confirmed_count' => (int) $sum->confirmed_count,
            'posted_count' => (int) $sum->posted_count,
            'balanced' => $balanced,
            'currency' => (string) $tx->currency,
        );
    }

    private function findExisting($transactionId, $targetType, $targetId)
    {
        $sql = 'SELECT rowid, status FROM '.$this->db->prefix().'banksync_match';
        $sql .= ' WHERE entity = '.$this->entity.' AND fk_transaction = '.((int) $transactionId);
        $sql .= " AND target_type = '".$this->db->escape((string) $targetType)."'";
        $sql .= ' AND target_id = '.((int) $targetId).' LIMIT 1';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return $obj ?: null;
    }

    private function insert($transactionId, $targetType, $targetId, $allocatedAmount, $confidence, $method, $status, $userId, $settled = null)
    {
        $sql = 'INSERT INTO '.$this->db->prefix().'banksync_match (';
        $sql .= 'entity, fk_transaction, target_type, target_id, allocated_amount, settled_amount, confidence, match_method, status, date_creation, fk_user_create';
        $sql .= ') VALUES (';
        $sql .= $this->entity.', '.((int) $transactionId);
        $sql .= ", '".$this->db->escape((string) $targetType)."', ".((int) $targetId);
        $sql .= ", '".$this->db->escape($this->allocationFor($transactionId, $allocatedAmount))."', ".self::nullableAmount($settled);
        $sql .= ', '.max(0, min(100, (int) $confidence));
        $sql .= ", '".$this->db->escape((string) $method)."'";
        $sql .= ", '".$this->db->escape((string) $status)."'";
        $sql .= ", '".$this->db->idate(dol_now())."'";
        $sql .= ', '.((int) $userId).')';
        if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());
        return (int) $this->db->last_insert_id($this->db->prefix().'banksync_match');
    }

    /** Derives the status from the matches; posted, ignored and failed transactions keep theirs. */
    public function syncTransactionStatus($transactionId)
    {
        $transactionId = (int) $transactionId;
        if ($transactionId <= 0) return;
        $sql = 'SELECT status FROM '.$this->db->prefix().'banksync_transaction';
        $sql .= ' WHERE rowid = '.$transactionId.' AND entity = '.$this->entity.' LIMIT 1';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $tx = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$tx || in_array((string) $tx->status, array('posted', 'ignored', 'error'), true)) return;

        $summary = $this->getAllocationSummary($transactionId);
        if ((int) $summary['confirmed_count'] + (int) $summary['posted_count'] === 0) $status = 'new';
        elseif (!empty($summary['balanced'])) $status = 'matched';
        else $status = 'partially_matched';

        $sql = 'UPDATE '.$this->db->prefix().'banksync_transaction';
        $sql .= " SET status = '".$this->db->escape($status)."'";
        $sql .= ' WHERE rowid = '.$transactionId.' AND entity = '.$this->entity;
        if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());
    }

    /** What is left of a document. Credit notes have a negative total and stay negative until used up. */
    public static function openAmount($total, $used)
    {
        $left = (float) $total - (float) $used;
        // No bank transfer can settle a fraction of a forint, so nothing is open any more.
        if (abs((float) $used) > 0.00001 && self::isUnpayableFraction($left)) return 0.0;
        return (float) $total < 0 ? min(0.0, $left) : max(0.0, $left);
    }

    /**
     * True when an allocation has the sign of the open amount and does not take more than that.
     *
     * @param string $currency Currency of the two amounts, empty for the company currency
     */
    public static function allocationFits($allocated, $open, $currency = '')
    {
        $allocated = (float) $allocated;
        $open = (float) $open;
        $excess = $allocated < 0 ? min(0.0, $open) - $allocated : $allocated - max(0.0, $open);
        // A whole-forint payment may exceed a total like 34,694.98 by the missing fraction.
        return $excess <= 0.00001 || (self::isWhole($allocated) && self::isUnpayableFraction($excess, $currency));
    }

    /** True for a difference smaller than the forint, the smallest amount a bank can move. */
    public static function isUnpayableFraction($amount, $currency = '')
    {
        global $conf;
        return strtoupper(trim((string) $currency) !== '' ? trim((string) $currency) : (string) $conf->currency) === 'HUF' && abs((float) $amount) > 0.00001 && abs((float) $amount) < 0.99999;
    }

    /**
     * A card purchase in Hungary is normally in whole forints, so a fraction suggests that the
     * bank converted another currency. The BinX statement does not say so itself.
     */
    public static function isLikelyForeignPurchase($transaction)
    {
        return (string) $transaction->bank_event_type === 'card' && strtoupper((string) $transaction->currency) === 'HUF' && !self::isWhole($transaction->amount);
    }

    private static function isWhole($amount)
    {
        return abs((float) $amount - round((float) $amount)) <= 0.00001;
    }

    /** Whole forints for a bank transaction in whole forints; every other amount is left alone. */
    public static function wholeAmount($amount, $bankAmount, $currency)
    {
        return strtoupper(trim((string) $currency)) === 'HUF' && self::isWhole($bankAmount) ? round((float) $amount) : (float) $amount;
    }

    public static function roundingTolerance($currency)
    {
        $currency = strtoupper(trim((string) $currency));
        if ($currency === 'HUF') return 1.0;
        return 0.01;
    }

    /** The amount to store for a transaction, see wholeAmount(). */
    private function allocationFor($transactionId, $value)
    {
        $value = $this->normalizeAmount($value);
        $sql = 'SELECT amount, currency FROM '.$this->db->prefix().'banksync_transaction';
        $sql .= ' WHERE rowid = '.((int) $transactionId).' AND entity = '.$this->entity;
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $tx = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return $tx ? number_format(self::wholeAmount($value, $tx->amount, $tx->currency), 8, '.', '') : $value;
    }

    private function normalizeAmount($value)
    {
        $value = trim((string) $value);
        $value = str_replace(array("\xc2\xa0", ' '), '', $value);
        if (substr_count($value, ',') === 1 && strpos($value, '.') === false) $value = str_replace(',', '.', $value);
        if (!is_numeric($value)) throw new InvalidArgumentException('Invalid allocation amount.');
        return number_format((float) $value, 8, '.', '');
    }
}

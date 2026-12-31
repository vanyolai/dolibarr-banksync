<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/banksyncmatchmanager.class.php';

/**
 * Persists BankSync-owned posting metadata and enforces one native posting per
 * staged bank transaction.
 *
 * This class only writes BankSync-owned tables. Dolibarr core business records
 * are created by BankSyncPostingService through native domain APIs.
 */
class BankSyncPostingManager
{
    /** Core tables of the native objects that a posting can create. */
    const NATIVE_TABLES = array(
        'payment' => 'paiement',
        'payment_supplier' => 'paiementfourn',
        'payment_social' => 'paiementcharge',
        'payment_vat' => 'payment_vat',
        'payment_salary' => 'payment_salary',
        'payment_various' => 'payment_various',
        'bank_transfer' => 'bank',
    );
    /** The native objects were deleted in Dolibarr; the row stays for its history and may be used again. */
    const STATUS_REVERSED = 'reversed';

    /** @var DoliDB */
    private $db;
    /** @var int */
    private $entity;

    public function __construct($db, $entity)
    {
        $this->db = $db;
        $this->entity = (int) $entity;
    }

    /** @return object|null */
    public function getForTransaction($transactionId)
    {
        $sql = 'SELECT rowid, fk_transaction, posting_kind, native_object_type, native_object_id, fk_bank, status, error_message, date_creation, date_posted, fk_user_create, fk_user_post';
        $sql .= ' FROM '.$this->db->prefix().'banksync_posting';
        $sql .= ' WHERE entity = '.$this->entity.' AND fk_transaction = '.((int) $transactionId)." AND status <> '".self::STATUS_REVERSED."' LIMIT 1";
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return $obj ?: null;
    }

    /**
     * Reopens posted transactions whose payment was deleted in Dolibarr. Their matches count as
     * confirmed again, so that the transaction can be posted anew or matched to something else.
     * As long as one of several native objects is left, the transaction stays posted.
     *
     * @param int $transactionId 0 = all transactions
     * @return int Number of reopened transactions
     */
    public function releaseDeletedPostings($userId, $transactionId = 0)
    {
        $gone = array();
        foreach (self::NATIVE_TABLES as $type => $table) {
            $sql = 'SELECT p.rowid, p.fk_transaction, p.native_object_type, p.native_object_id, p.fk_bank, p.date_posted';
            $sql .= ' FROM '.$this->db->prefix().'banksync_posting AS p';
            $sql .= ' LEFT JOIN '.$this->db->prefix().$table.' AS n ON n.rowid = p.native_object_id';
            $sql .= ' WHERE p.entity = '.$this->entity." AND p.status = 'posted' AND p.native_object_type = '".$this->db->escape($type)."'";
            $sql .= ' AND n.rowid IS NULL';
            if ((int) $transactionId > 0) $sql .= ' AND p.fk_transaction = '.((int) $transactionId);
            $resql = $this->db->query($sql);
            if (!$resql) throw new RuntimeException($this->db->lasterror());
            while ($obj = $this->db->fetch_object($resql)) $gone[] = $obj;
            $this->db->free($resql);
        }

        $released = 0;
        foreach ($gone as $posting) {
            $items = $this->getItemsForPosting((int) $posting->rowid);
            foreach ($items as $item) {
                if ($this->nativeExists((string) $item->native_object_type, (int) $item->native_object_id)) continue 2;
            }
            $this->reverse($posting, $items, $userId);
            $released++;
        }
        return $released;
    }

    /** True when the native object of a posting or posting item is still there; unknown types count as existing. */
    public function nativeExists($type, $id)
    {
        if (!isset(self::NATIVE_TABLES[$type])) return true;
        $resql = $this->db->query('SELECT rowid FROM '.$this->db->prefix().self::NATIVE_TABLES[$type].' WHERE rowid = '.((int) $id));
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $found = $this->db->num_rows($resql) > 0;
        $this->db->free($resql);
        return $found;
    }

    /** @param object[] $items */
    private function reverse($posting, array $items, $userId)
    {
        $objects = array((string) $posting->native_object_type.' #'.(int) $posting->native_object_id.' (bank #'.(int) $posting->fk_bank.')');
        foreach ($items as $item) $objects[] = (string) $item->native_object_type.' #'.(int) $item->native_object_id.' (bank #'.(int) $item->fk_bank.')';
        $history = 'reversed '.dol_print_date(dol_now(), 'dayhourrfc').', user #'.(int) $userId.', posted '.(string) $posting->date_posted.': '.implode(', ', array_unique($objects));
        $prefix = $this->db->prefix();
        $id = (int) $posting->fk_transaction;
        $this->db->begin('BankSync posting reversal');
        try {
            foreach (array(
                'UPDATE '.$prefix."banksync_posting SET status = '".self::STATUS_REVERSED."', native_object_type = NULL, native_object_id = NULL, fk_bank = NULL,"
                    ." error_message = CONCAT(COALESCE(CONCAT(error_message, '\n'), ''), '".$this->db->escape($history)."')"
                    .' WHERE rowid = '.((int) $posting->rowid).' AND entity = '.$this->entity,
                'DELETE FROM '.$prefix.'banksync_posting_item WHERE fk_posting = '.((int) $posting->rowid).' AND entity = '.$this->entity,
                'UPDATE '.$prefix."banksync_match SET status = 'confirmed', fk_user_modif = ".((int) $userId).' WHERE fk_transaction = '.$id.' AND entity = '.$this->entity." AND status = 'posted'",
                'UPDATE '.$prefix."banksync_transaction SET status = 'new' WHERE rowid = ".$id.' AND entity = '.$this->entity." AND status = 'posted'",
            ) as $sql) {
                if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());
            }
            (new BankSyncMatchManager($this->db, $this->entity))->syncTransactionStatus($id);
            $this->db->commit('BankSync posting reversal');
        } catch (Throwable $e) {
            $this->db->rollback('BankSync posting reversal');
            throw $e;
        }
    }

    /** @return array<int,object> */
    public function getItemsForPosting($postingId)
    {
        $rows = array();
        $sql = 'SELECT rowid, fk_posting, target_type, target_id, native_object_type, native_object_id, fk_bank, amount, date_creation';
        $sql .= ' FROM '.$this->db->prefix().'banksync_posting_item';
        $sql .= ' WHERE entity = '.$this->entity.' AND fk_posting = '.((int) $postingId);
        $sql .= ' ORDER BY rowid ASC';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        while ($obj = $this->db->fetch_object($resql)) $rows[] = $obj;
        $this->db->free($resql);
        return $rows;
    }

    /**
     * Reserve the transaction for posting. Unique(entity,fk_transaction) is the
     * hard idempotency boundary and also serializes accidental double submits.
     */
    public function acquire($transactionId, $postingKind, $userId)
    {
        $existing = $this->getForTransaction($transactionId);
        if ($existing) {
            if ((string) $existing->status === 'posted') throw new RuntimeException('BankSyncPostingAlreadyPosted');
            throw new RuntimeException('BankSyncPostingAlreadyInProgress');
        }

        // The lock serializes posting against ignoring the same transaction.
        $sql = 'SELECT status FROM '.$this->db->prefix().'banksync_transaction';
        $sql .= ' WHERE entity = '.$this->entity.' AND rowid = '.((int) $transactionId).' FOR UPDATE';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $transaction = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if ($transaction && (string) $transaction->status === 'ignored') throw new RuntimeException('BankSyncPostingTransactionIgnored');

        $sql = 'SELECT rowid FROM '.$this->db->prefix().'banksync_posting';
        $sql .= ' WHERE entity = '.$this->entity.' AND fk_transaction = '.((int) $transactionId)." AND status = '".self::STATUS_REVERSED."' FOR UPDATE";
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $reversed = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if ($reversed) {
            $sql = 'UPDATE '.$this->db->prefix()."banksync_posting SET status = 'processing', posting_kind = '".$this->db->escape((string) $postingKind)."'";
            $sql .= ' WHERE rowid = '.((int) $reversed->rowid);
            if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());
            return (int) $reversed->rowid;
        }

        $sql = 'INSERT INTO '.$this->db->prefix().'banksync_posting (';
        $sql .= 'entity, fk_transaction, posting_kind, status, date_creation, fk_user_create';
        $sql .= ') VALUES (';
        $sql .= $this->entity.', '.((int) $transactionId);
        $sql .= ", '".$this->db->escape((string) $postingKind)."', 'processing', '".$this->db->idate(dol_now())."', ".((int) $userId).')';
        if (!$this->db->query($sql)) {
            $existing = $this->getForTransaction($transactionId);
            if ($existing) throw new RuntimeException('BankSyncPostingAlreadyInProgress');
            throw new RuntimeException($this->db->lasterror());
        }
        return (int) $this->db->last_insert_id($this->db->prefix().'banksync_posting');
    }

    public function addItem($postingId, $targetType, $targetId, $nativeType, $nativeId, $bankLineId, $amount)
    {
        $sql = 'INSERT INTO '.$this->db->prefix().'banksync_posting_item (';
        $sql .= 'entity, fk_posting, target_type, target_id, native_object_type, native_object_id, fk_bank, amount, date_creation';
        $sql .= ') VALUES (';
        $sql .= $this->entity.', '.((int) $postingId).', ';
        $sql .= "'".$this->db->escape((string) $targetType)."', ".((int) $targetId).', ';
        $sql .= "'".$this->db->escape((string) $nativeType)."', ".((int) $nativeId).', ';
        $sql .= ((int) $bankLineId).", '".$this->db->escape(number_format((float) $amount, 8, '.', ''))."', '".$this->db->idate(dol_now())."')";
        if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());
    }

    public function markPosted($postingId, $nativeType, $nativeId, $bankLineId, $userId)
    {
        $sql = 'UPDATE '.$this->db->prefix().'banksync_posting SET';
        $sql .= " native_object_type = '".$this->db->escape((string) $nativeType)."'";
        $sql .= ', native_object_id = '.((int) $nativeId);
        $sql .= ', fk_bank = '.((int) $bankLineId);
        $sql .= ", status = 'posted'";
        $sql .= ", date_posted = '".$this->db->idate(dol_now())."'";
        $sql .= ', fk_user_post = '.((int) $userId);
        $sql .= ' WHERE rowid = '.((int) $postingId).' AND entity = '.$this->entity;
        if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());
    }

    public function markBankSyncObjectsPosted($transactionId, $userId)
    {
        $transactionId = (int) $transactionId;
        $sql = 'UPDATE '.$this->db->prefix().'banksync_match SET';
        $sql .= " status = 'posted', fk_user_modif = ".((int) $userId);
        $sql .= ' WHERE entity = '.$this->entity.' AND fk_transaction = '.$transactionId;
        $sql .= " AND status = 'confirmed'";
        if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());

        $sql = 'UPDATE '.$this->db->prefix().'banksync_transaction SET status = \'posted\'';
        $sql .= ' WHERE entity = '.$this->entity.' AND rowid = '.$transactionId;
        if (!$this->db->query($sql)) throw new RuntimeException($this->db->lasterror());
    }
}

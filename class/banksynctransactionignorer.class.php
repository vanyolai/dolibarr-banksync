<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

/**
 * Marks a staged transaction as ignored, for rows that must never be booked, and restores it.
 *
 * Ignoring is refused for anything that reached the books or is about to: a posted row, a row
 * with a posting record or a confirmed match. The person, time and reason stay on the row.
 *
 * Based on BankSyncTransactionIgnorer of SdWa5/banksync 1.3.0 (GPL-3.0-or-later),
 * https://github.com/SdWa5/banksync
 */
class BankSyncTransactionIgnorer
{
    const STATUS_IGNORED = 'ignored';

    /** @var DoliDB */
    private $db;
    /** @var int */
    private $entity;

    public function __construct($db, $entity)
    {
        $this->db = $db;
        $this->entity = (int) $entity;
    }

    public function ignore($transactionId, $note, $userId)
    {
        $transactionId = (int) $transactionId;
        $note = trim((string) $note);
        if ($note === '') throw new InvalidArgumentException('BankSyncIgnoreNoteRequired');
        if (function_exists('mb_substr')) $note = mb_substr($note, 0, 255, 'UTF-8');
        else $note = substr($note, 0, 255);

        $prefix = $this->db->prefix();
        $this->db->begin();
        try {
            $status = $this->lockStatus($transactionId);
            if ($status === self::STATUS_IGNORED) throw new DomainException('BankSyncIgnoreAlreadyIgnored');
            if ($status === 'posted' || $this->count('banksync_posting', $transactionId) > 0) throw new DomainException('BankSyncIgnoreRefusedPosted');
            if ($this->count('banksync_match', $transactionId, " AND status IN ('confirmed', 'posted')") > 0) throw new DomainException('BankSyncIgnoreRefusedConfirmed');

            $this->write("DELETE FROM {$prefix}banksync_match WHERE entity = ".$this->entity.' AND fk_transaction = '.$transactionId." AND status = 'suggested'");
            $this->write("UPDATE {$prefix}banksync_transaction SET status = '".self::STATUS_IGNORED."'"
                .", ignore_note = '".$this->db->escape($note)."'"
                .", date_ignore = '".$this->db->idate(dol_now())."'"
                .', fk_user_ignore = '.((int) $userId)
                .' WHERE entity = '.$this->entity.' AND rowid = '.$transactionId);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    /** Puts an ignored transaction back into the reconciliation workflow. */
    public function restore($transactionId)
    {
        $transactionId = (int) $transactionId;
        $this->db->begin();
        try {
            if ($this->lockStatus($transactionId) !== self::STATUS_IGNORED) throw new DomainException('BankSyncIgnoreNotIgnored');
            // A bank fee has nothing to reconcile, so it is "matched" from the start.
            $this->write('UPDATE '.$this->db->prefix().'banksync_transaction'
                ." SET status = CASE WHEN bank_event_type = 'bank_fee' THEN 'matched' ELSE 'new' END"
                .', ignore_note = NULL, date_ignore = NULL, fk_user_ignore = NULL'
                .' WHERE entity = '.$this->entity.' AND rowid = '.$transactionId);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    private function lockStatus($transactionId)
    {
        $resql = $this->write('SELECT status FROM '.$this->db->prefix().'banksync_transaction WHERE entity = '.$this->entity.' AND rowid = '.$transactionId.' FOR UPDATE');
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$obj) throw new DomainException('BankSync transaction not found.');
        return (string) $obj->status;
    }

    private function count($table, $transactionId, $extra = '')
    {
        $resql = $this->write('SELECT COUNT(*) AS nb FROM '.$this->db->prefix().$table.' WHERE entity = '.$this->entity.' AND fk_transaction = '.$transactionId.$extra);
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return (int) $obj->nb;
    }

    private function write($sql)
    {
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        return $resql;
    }
}

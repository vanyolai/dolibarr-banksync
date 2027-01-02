<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/banksyncbulkposting.class.php';
require_once __DIR__.'/banksyncmanualsearch.class.php';
require_once __DIR__.'/banksynctransactionlist.class.php';

/**
 * Approval of a match, with the checks that the review page and the list share, and the posting
 * that follows it when the setup says so.
 */
class BankSyncAssigner
{
    /** @var DoliDB */
    private $db;
    /** @var int */
    private $entity;
    /** @var BankSyncMatchManager */
    private $matches;

    public function __construct($db, $entity)
    {
        $this->db = $db;
        $this->entity = (int) $entity;
        $this->matches = new BankSyncMatchManager($db, $this->entity);
    }

    /** Several payments may share a target, but together they cannot take more than its open balance. */
    public function checkAllocation(BankSyncManualSearch $search, $targetType, $targetId, $amount, $transactionId, $full)
    {
        $target = $search->fetchTarget($targetType, $targetId, $transactionId);
        if (!$target) return;
        $amount = (float) price2num($amount);
        if ($amount * (float) $target['remaining_amount'] < 0) throw new RuntimeException('BankSyncAllocationWrongSign');
        if (abs($search->reservedAmount((int) $targetId)) <= 0.00001) return;
        $currency = '';
        if (!empty($target['exchange'])) $amount = (float) $this->matches->settlementFor($transactionId, $targetType, $targetId, $amount, $full);
        elseif (!empty($target['invoice_currency'])) $currency = (string) $target['invoice_currency'];
        if (!BankSyncMatchManager::allocationFits($amount, (float) $target['remaining_amount'], $currency)) throw new RuntimeException('BankSyncAllocationTakenElsewhere');
    }

    /**
     * Posts transactions that are reconciled in full.
     *
     * @param int[] $ids
     * @return array{posted:int[],skipped:array<int,array<string,mixed>>}
     */
    public function post(array $ids, $user)
    {
        $none = array('posted' => array(), 'skipped' => array());
        if (!$user->hasRight('banksync', 'post')) return $none;
        $matcher = new BankSyncCandidateMatcher($this->db, $this->entity);
        $ready = array();
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $row = $matcher->fetchTransaction($id);
            if (!$row || ((string) $row->status !== 'matched' && ((string) $row->bank_event_type !== 'bank_fee' || in_array((string) $row->status, array('posted', 'ignored'), true)))) continue;
            $ready[] = $id;
            // The two sides of a returned payment were approved together.
            $other = (int) $this->matches->returnedCounterpart($id);
            if ($other > 0) $ready[] = $other;
        }
        return $ready ? (new BankSyncBulkPosting($this->db, $this->entity))->post(array_values(array_unique($ready)), $user) : $none;
    }

    /**
     * Approves the strong suggestion that the list showed. The candidates are searched again first, as
     * invoices and payments may have changed since; whatever is no longer clear is left to the review page.
     *
     * @param string $shown Target that the list showed, as "type:id"
     * @return bool Whether the transaction is now reconciled with that target
     */
    public function assign($transactionId, $shown, $user)
    {
        $transactionId = (int) $transactionId;
        $matcher = new BankSyncCandidateMatcher($this->db, $this->entity);
        $transaction = $matcher->fetchTransaction($transactionId);
        if (!$transaction || (string) $transaction->status !== 'new') return false;
        $candidates = $matcher->refreshSuggestions($transactionId, (int) $user->id);

        $transaction = $matcher->fetchTransaction($transactionId);
        $transaction->matches = array();
        $chosen = null;
        foreach ($this->matches->getForTransaction($transactionId) as $match) {
            if ((string) $match->target_type.':'.(int) $match->target_id !== (string) $shown) {
                if ((string) $match->status === 'confirmed') return false;
            } elseif ((string) $match->status === 'confirmed') {
                $chosen = $match;
            }
            $transaction->matches[] = $match;
        }
        // The search may have approved the same match by itself.
        if ($chosen) return (string) $transaction->status === 'matched';

        $match = BankSyncTransactionList::assignable($transaction);
        if (!$match || (string) $match->target_type.':'.(int) $match->target_id !== (string) $shown) return false;
        foreach ($candidates as $candidate) {
            if ((int) $candidate['match_id'] !== (int) $match->rowid) continue;
            if (!empty($candidate['auto_blocker']) || !empty($candidate['exchange']) || !empty($candidate['split_with'])) return false;
            $this->checkAllocation(new BankSyncManualSearch($this->db, $this->entity), (string) $match->target_type, (int) $match->target_id, $match->allocated_amount, $transactionId, null);
            $this->matches->setStatus((int) $match->rowid, 'confirmed', (int) $user->id, $transactionId);
            return (string) $matcher->fetchTransaction($transactionId)->status === 'matched';
        }
        return false;
    }
}

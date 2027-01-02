<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/banksynccandidatematcher.class.php';
require_once __DIR__.'/banksyncpostingservice.class.php';

/**
 * Posts several transactions, or one right after its approval. Every transaction goes through
 * BankSyncPostingService::post() in its own database transaction, so a failure leaves the others alone.
 */
class BankSyncBulkPosting
{
    const MODE_MANUAL = 'manual';
    const MODE_APPROVAL = 'approval';
    const MODE_AUTO = 'auto';

    /** @var DoliDB */
    private $db;
    /** @var BankSyncCandidateMatcher */
    private $matcher;
    /** @var BankSyncPostingService */
    private $service;

    public function __construct($db, $entity)
    {
        $this->db = $db;
        $this->matcher = new BankSyncCandidateMatcher($db, (int) $entity);
        $this->service = new BankSyncPostingService($db, (int) $entity);
    }

    /** When a reconciled transaction is posted: on any approval (default), only on the user's own, or by a separate step. */
    public static function mode()
    {
        $mode = getDolGlobalString('BANKSYNC_POSTING_MODE');
        return in_array($mode, array(self::MODE_MANUAL, self::MODE_APPROVAL), true) ? $mode : self::MODE_AUTO;
    }

    /**
     * Native rights are the ones that Dolibarr asks for on its own payment screens.
     *
     * @param array<string,mixed> $preview
     */
    public static function canPost($user, array $preview)
    {
        if (!$user->hasRight('banksync', 'post')) return false;
        // Rounding and exchange differences become various payments of the bank module.
        if ((!empty($preview['rounding_adjustment']) || !empty($preview['exchange_adjustment'])) && !$user->hasRight('banque', 'modifier')) return false;
        switch ((string) $preview['kind']) {
            case BankSyncMatchManager::TARGET_CUSTOMER_INVOICE: return (bool) $user->hasRight('facture', 'paiement');
            case BankSyncMatchManager::TARGET_SUPPLIER_INVOICE: return $user->hasRight('fournisseur', 'facture', 'creer') || $user->hasRight('supplier_invoice', 'creer');
            case BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION:
            case BankSyncMatchManager::TARGET_VAT: return (bool) $user->hasRight('tax', 'charges', 'creer');
            case BankSyncMatchManager::TARGET_SALARY: return (bool) $user->hasRight('salaries', 'write');
            case BankSyncMatchManager::TARGET_RETURNED_PAYMENT:
            case BankSyncMatchManager::TARGET_BANK_FEE: return (bool) $user->hasRight('banque', 'modifier');
            case BankSyncMatchManager::TARGET_INTERNAL_TRANSFER: return (bool) $user->hasRight('banque', 'transfer');
            default: return false;
        }
    }

    /**
     * What posting the transactions would do. Writes nothing.
     *
     * @param int[] $ids
     * @return array{ready:array<int,array<string,mixed>>,skipped:array<int,array<string,mixed>>}
     */
    public function plan(array $ids, $user)
    {
        $plan = array('ready' => array(), 'skipped' => array());
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $entry = $this->check($id, $user);
            if ($entry) $plan[$entry['reason'] === '' ? 'ready' : 'skipped'][$id] = $entry;
        }
        return $plan;
    }

    /**
     * @param int[] $ids
     * @return array{posted:int[],skipped:array<int,array<string,mixed>>}
     */
    public function post(array $ids, $user)
    {
        $result = array('posted' => array(), 'skipped' => array());
        // Oldest first, as the payments were made.
        $ids = array_unique(array_map('intval', $ids));
        sort($ids);
        foreach ($ids as $id) {
            // Checked again right before posting: an earlier one of the list may have paid the same document.
            $entry = $this->check($id, $user);
            if (!$entry) continue;
            if ($entry['reason'] === '') {
                try {
                    $this->service->post($entry['transaction'], $user);
                    $result['posted'][] = $id;
                    continue;
                } catch (Throwable $e) {
                    dol_syslog('BankSync posting of transaction '.$id.' failed: '.$e->getMessage(), LOG_ERR);
                    $entry['reason'] = $e->getMessage();
                }
            }
            $result['skipped'][$id] = $entry;
        }
        return $result;
    }

    /** @return array{transaction:object,preview:array<string,mixed>,reason:string}|null */
    private function check($id, $user)
    {
        $transaction = $this->matcher->fetchTransaction($id);
        if (!$transaction) return null;
        $preview = array('kind' => '');
        try {
            $preview = $this->service->buildPreview($transaction);
            if (empty($preview['postable'])) $reason = !empty($preview['errors']) ? (string) $preview['errors'][0] : 'BankSyncPostingBlocked';
            elseif (!self::canPost($user, $preview)) $reason = 'BankSyncPostingNoPermission';
            // Only the preview page shows the two bank lines, so the decision belongs there.
            elseif (!empty($preview['possible_duplicate'])) $reason = 'BankSyncPostingPossibleDuplicate';
            elseif (!empty($preview['exchange_unusual'])) $reason = 'BankSyncPostingExchangeUnusual';
            else $reason = '';
        } catch (Throwable $e) {
            $reason = $e->getMessage() !== '' ? $e->getMessage() : 'BankSyncPostingBlocked';
        }
        return array('transaction' => $transaction, 'preview' => $preview, 'reason' => $reason);
    }
}

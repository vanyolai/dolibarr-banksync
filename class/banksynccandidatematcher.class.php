<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/banksyncmatchmanager.class.php';
require_once __DIR__.'/banksyncpostingmanager.class.php';
require_once __DIR__.'/banksynctaxaccountmanager.class.php';
require_once __DIR__.'/banksyncvataccountmanager.class.php';
require_once __DIR__.'/banksyncnamematcher.class.php';

/**
 * Finds Dolibarr business objects that may explain a staged bank transaction.
 *
 * Matching is normally advisory: this class never creates native Dolibarr payments.
 * A deliberately narrow class of unambiguous invoice matches and explicitly mapped
 * tax/VAT destination-account groups may be auto-confirmed; whether that also posts them
 * is decided outside this class, see BankSyncBulkPosting::mode().
 */
class BankSyncCandidateMatcher
{
    /** @var DoliDB */
    private $db;
    /** @var int */
    private $entity;
    /** @var BankSyncMatchManager */
    private $matchManager;
    /** @var BankSyncPostingManager */
    private $postingManager;
    /** @var int[] */
    private $scannedIds = array();
    /** @var int */
    private $unscanned = 0;
    /** @var int[] Other sides that a search approved together with a transaction */
    private $paired = array();
    /** @var BankSyncTaxAccountManager */
    private $taxAccountManager;
    /** @var BankSyncVatAccountManager */
    private $vatAccountManager;
    /** @var array<int,array<int,string>> */
    private $partnerAccounts = array();

    /** Days between the two statements of one transfer between own accounts. */
    const TRANSFER_DAYS = 3;
    /** Days between money sent by mistake and its return. */
    const RETURN_DAYS = 60;
    /** Transactions one candidate search works through. */
    const SCAN_LIMIT = 1000;

    /** Reason codes that identify the partner beyond doubt. */
    const PARTNER_PROOFS = array('partner', 'partner_history');

    /** @var array<string,array<string,array<int,array<int,bool>>>> Target type, bank counterparty, partner, transactions */
    private $partnerHistory = array();
    /** @var array<int,bool> */
    private $collectors = array();
    /** @var array<string,array<int,array{amount:float,transaction_id:int}>> */
    private $reservedAmounts = array();
    /** @var array<string,bool> */
    private $fullyReserved = array();

    public function __construct($db, $entity)
    {
        $this->db = $db;
        $this->entity = (int) $entity;
        $this->matchManager = new BankSyncMatchManager($db, $this->entity);
        $this->postingManager = new BankSyncPostingManager($db, $this->entity);
        $this->taxAccountManager = new BankSyncTaxAccountManager($db, $this->entity);
        $this->vatAccountManager = new BankSyncVatAccountManager($db, $this->entity);
    }

    /** @return array<int,array<string,mixed>> */
    public function refreshSuggestions($transactionId, $userId, $limit = 8)
    {
        global $conf;
        $transaction = $this->fetchTransaction($transactionId);
        if (!$transaction) throw new RuntimeException('BankSync transaction not found.');

        $this->matchManager->clearSuggested($transactionId);
        if ($this->postingManager->releaseDeletedPostings($userId, $transactionId) > 0) $transaction = $this->fetchTransaction($transactionId);
        if ($this->matchManager->releaseDeletedTargets($userId, $transactionId) > 0) $transaction = $this->fetchTransaction($transactionId);
        if ((string) $transaction->bank_event_type === 'bank_fee' || (string) $transaction->status === 'ignored') return array();

        $preservedDecisions = array();
        $hasConfirmedOrPosted = false;
        foreach ($this->matchManager->getForTransaction($transactionId) as $existingMatch) {
            $key = (string) $existingMatch->target_type.':'.(int) $existingMatch->target_id;
            $preservedDecisions[$key] = (string) $existingMatch->status;
            if (in_array((string) $existingMatch->status, array('confirmed', 'posted'), true)) $hasConfirmedOrPosted = true;
        }

        $this->loadReservedAmounts((int) $transactionId);
        $candidates = array();
        $isCredit = ((string) $transaction->direction === 'credit' || (float) $transaction->amount > 0);
        $isDebit = !$isCredit;
        $eventType = (string) $transaction->bank_event_type;

        // Explicit destination-account mappings are stronger than generic heuristics.
        // Social/fiscal contributions and VAT are separate Dolibarr domains, but both
        // can be identified from the bank destination account.
        $taxMappings = array();
        $vatMapping = null;
        // Taxes and salaries are kept in the company currency.
        $isCompanyCurrency = strtoupper((string) $transaction->currency) === strtoupper((string) $conf->currency);
        if ($isDebit && $isCompanyCurrency && in_array($eventType, array('transfer', 'other'), true)) {
            $taxMappings = $this->taxAccountManager->getMappingsByAccount((string) $transaction->counterparty_account);
            $vatMapping = $this->vatAccountManager->findByAccount((string) $transaction->counterparty_account);
        }

        if (!empty($taxMappings) || $vatMapping) {
            if (!empty($taxMappings)) $candidates = array_merge($candidates, $this->findSocialContributions($transaction, $taxMappings));
            if ($vatMapping) $candidates = array_merge($candidates, $this->findVatDeclarations($transaction, true));
        } else {
            if ($isCredit && in_array($eventType, array('transfer', 'refund', 'other'), true)) {
                $candidates = array_merge($candidates, $this->findCustomerInvoices($transaction));
            }
            if ($isDebit && in_array($eventType, array('transfer', 'card', 'direct_debit', 'other'), true)) {
                $candidates = array_merge($candidates, $this->findSupplierInvoices($transaction));
            }
            if ($isDebit && $isCompanyCurrency && in_array($eventType, array('transfer', 'other'), true)) {
                $candidates = array_merge($candidates, $this->findSalaries($transaction));
                $candidates = array_merge($candidates, $this->findSocialContributions($transaction));
                $candidates = array_merge($candidates, $this->findVatDeclarations($transaction, false));
            }
        }

        if (in_array($eventType, array('transfer', 'internal_transfer', 'other'), true)) $candidates = array_merge($candidates, $this->findInternalTransfers($transaction));

        if (in_array($eventType, array('transfer', 'refund', 'other'), true)) $candidates = array_merge($candidates, $this->findReturnedPayments($transaction));

        // Targets other payments already use stay visible with that payment, also when nothing is left of them.
        foreach ($candidates as &$candidate) {
            $blocker = $this->findConfirmedElsewhere($candidate);
            if ($blocker === null) continue;
            $candidate['auto_blocker'] = $blocker;
            $candidate['auto_confirm_group'] = false;
            if ($this->isFullyReserved((string) $candidate['target_type'], (int) $candidate['target_id'])) $candidate['remaining_amount'] = $candidate['allocated_amount'] = '0.00000000';
        }
        unset($candidate);

        $candidates = $this->roundAllocations($transaction, $candidates);

        usort($candidates, function ($a, $b) {
            if ((int) $a['confidence'] !== (int) $b['confidence']) return ((int) $a['confidence'] > (int) $b['confidence']) ? -1 : 1;
            $dateA = isset($a['date_distance']) ? (int) $a['date_distance'] : PHP_INT_MAX;
            $dateB = isset($b['date_distance']) ? (int) $b['date_distance'] : PHP_INT_MAX;
            if ($dateA !== $dateB) return $dateA < $dateB ? -1 : 1;
            $amountA = isset($a['amount_distance']) ? (float) $a['amount_distance'] : PHP_INT_MAX;
            $amountB = isset($b['amount_distance']) ? (float) $b['amount_distance'] : PHP_INT_MAX;
            if ($amountA != $amountB) return $amountA < $amountB ? -1 : 1;
            return strcmp((string) $a['target_type'].':'.(string) $a['target_id'], (string) $b['target_type'].':'.(string) $b['target_id']);
        });

        // Never truncate a strict mapped group; every component is needed for balancing.
        $autoGroupSizes = array();
        foreach ($candidates as $candidate) {
            if (!empty($candidate['auto_confirm_group']) && !empty($candidate['group_key'])) {
                $gk = (string) $candidate['group_key'];
                if (!isset($autoGroupSizes[$gk])) $autoGroupSizes[$gk] = 0;
                $autoGroupSizes[$gk]++;
            }
        }
        $effectiveLimit = max(1, (int) $limit);
        if (!empty($autoGroupSizes)) $effectiveLimit = max($effectiveLimit, max($autoGroupSizes));

        $deduped = array();
        $seen = array();
        foreach ($candidates as $candidate) {
            if ((int) $candidate['confidence'] < 45) continue;
            $key = (string) $candidate['target_type'].':'.(int) $candidate['target_id'];
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $deduped[] = $candidate;
            if (count($deduped) >= $effectiveLimit) break;
        }

        foreach ($deduped as $candidate) {
            $method = 'auto:'.implode('+', array_slice($candidate['reason_codes'], 0, 4));
            $this->matchManager->upsertSuggestion(
                (int) $transactionId,
                (string) $candidate['target_type'],
                (int) $candidate['target_id'],
                (string) $candidate['allocated_amount'],
                (int) $candidate['confidence'],
                substr($method, 0, 64),
                (int) $userId
            );
        }

        // Before the invoices: the text of a returned payment often names the invoice it was mistaken for.
        if (!$hasConfirmedOrPosted) {
            foreach ($deduped as $candidate) {
                $key = (string) $candidate['target_type'].':'.(int) $candidate['target_id'];
                if (empty($candidate['returned_auto']) || (isset($preservedDecisions[$key]) && $preservedDecisions[$key] === 'rejected')) continue;
                $this->matchManager->confirmReturnedPayment((int) $transactionId, (int) $candidate['target_id'], 100, 'auto-confirm:returned-payment+both-sides', (int) $userId);
                $this->paired[] = (int) $candidate['target_id'];
                $hasConfirmedOrPosted = true;
                break;
            }
        }

        // Strict invoice auto-confirm stays intentionally narrow.
        if (!$hasConfirmedOrPosted) {
            $autoConfirmCandidate = null;
            foreach ($deduped as $index => $candidate) {
                $key = (string) $candidate['target_type'].':'.(int) $candidate['target_id'];
                if (isset($preservedDecisions[$key]) && $preservedDecisions[$key] === 'rejected') continue;
                $isPaymentMatch = $this->isPaymentCandidate($transaction, $candidate);
                $isReferenceMatch = $this->isAutoConfirmableInvoiceCandidate($candidate);
                if (!$isPaymentMatch && !$isReferenceMatch) continue;
                $blocker = $this->findConfirmedElsewhere($candidate);
                $ambiguity = $isPaymentMatch ? $this->findAmbiguity($transaction, $candidate, $candidates, $preservedDecisions) : null;
                if ($blocker === null && !$isReferenceMatch) $blocker = $ambiguity;
                if ($blocker !== null) {
                    // Shown on the review page, so that a held back 100% match explains itself.
                    $deduped[$index]['auto_blocker'] = $blocker;
                    continue;
                }
                $isUniqueMatch = $isPaymentMatch && $ambiguity === null;
                $candidate['auto_method'] = $isUniqueMatch ? (in_array('amount', $candidate['reason_codes'], true) ? 'auto-confirm:unique-partner+exact-amount+date' : 'auto-confirm:unique-partner+rounded-amount+date')
                    : (in_array('amount', $candidate['reason_codes'], true) ? 'auto-confirm:exact-amount+reference+identity' : 'auto-confirm:rounded-amount+reference+identity');
                // Marked, so that a learned match never serves as evidence for the next one.
                if (in_array('partner_history', $candidate['reason_codes'], true)) $candidate['auto_method'] = BankSyncMatchManager::METHOD_LEARNED.substr((string) $candidate['auto_method'], strlen('auto-confirm:'));
                if ($autoConfirmCandidate !== null) {
                    $autoConfirmCandidate = false;
                    break;
                }
                $autoConfirmCandidate = $candidate;
            }
            if (is_array($autoConfirmCandidate)) {
                $this->matchManager->upsert(
                    (int) $transactionId,
                    (string) $autoConfirmCandidate['target_type'],
                    (int) $autoConfirmCandidate['target_id'],
                    (string) $autoConfirmCandidate['allocated_amount'],
                    (int) $autoConfirmCandidate['confidence'],
                    (string) $autoConfirmCandidate['auto_method'],
                    'confirmed',
                    (int) $userId
                );
                $hasConfirmedOrPosted = true;
            }
        }

        // Two payments for one invoice are confirmed together, or not at all.
        if (!$hasConfirmedOrPosted) {
            $splits = array();
            foreach ($deduped as $candidate) {
                $key = (string) $candidate['target_type'].':'.(int) $candidate['target_id'];
                if (!empty($candidate['split_with']) && !(isset($preservedDecisions[$key]) && $preservedDecisions[$key] === 'rejected')) $splits[] = $candidate;
            }
            if (count($splits) === 1 && !empty($splits[0]['split_auto']) && $this->findConfirmedElsewhere($splits[0]) === null) {
                $split = $splits[0];
                $method = (in_array('partner_history', $split['reason_codes'], true) ? BankSyncMatchManager::METHOD_LEARNED : 'auto-confirm:').'split-payments+exact-total';
                $this->db->begin();
                try {
                    foreach (array((int) $transactionId => abs((float) $transaction->amount)) + $split['split_with'] as $id => $paid) {
                        $this->matchManager->upsert($id, (string) $split['target_type'], (int) $split['target_id'], $this->decimalString($paid), (int) $split['confidence'], $method, 'confirmed', (int) $userId);
                    }
                    $this->db->commit();
                } catch (Throwable $e) {
                    $this->db->rollback();
                    throw $e;
                }
                $hasConfirmedOrPosted = true;
            }
        }

        // Exact configured destination account + one unique exact group is deterministic, and so
        // are documents that the bank reference names and that add up to the bank amount.
        // This is used both for grouped social/fiscal contributions and a single VAT
        // declaration. If two domains are both plausible, no automatic confirmation occurs.
        if (!$hasConfirmedOrPosted) {
            $groups = array();
            foreach ($deduped as $candidate) {
                if (empty($candidate['auto_confirm_group']) || empty($candidate['group_key'])) continue;
                $gk = (string) $candidate['group_key'];
                if (!isset($groups[$gk])) $groups[$gk] = array();
                $groups[$gk][] = $candidate;
            }
            if (count($groups) === 1) {
                $group = reset($groups);
                $blocked = false;
                $sum = 0.0;
                foreach ($group as $candidate) {
                    $key = (string) $candidate['target_type'].':'.(int) $candidate['target_id'];
                    if (isset($preservedDecisions[$key]) && $preservedDecisions[$key] === 'rejected') {
                        $blocked = true;
                        break;
                    }
                    $sum += (float) $candidate['allocated_amount'];
                }
                if (!$blocked && $this->moneyEquals($sum, abs((float) $transaction->amount), (string) $transaction->currency)) {
                    foreach ($group as $candidate) {
                        $this->matchManager->upsert(
                            (int) $transactionId,
                            (string) $candidate['target_type'],
                            (int) $candidate['target_id'],
                            (string) $candidate['allocated_amount'],
                            100,
                            isset($candidate['auto_method']) ? (string) $candidate['auto_method'] : 'auto-confirm:mapped-account+period+amount',
                            'confirmed',
                            (int) $userId
                        );
                    }
                }
            }
        }

        $statuses = array();
        foreach ($this->matchManager->getForTransaction($transactionId) as $match) {
            $key = (string) $match->target_type.':'.(int) $match->target_id;
            $statuses[$key] = array(
                'match_id' => (int) $match->rowid,
                'status' => (string) $match->status,
                'allocated_amount' => (string) $match->allocated_amount,
            );
        }
        foreach ($deduped as &$candidate) {
            $key = (string) $candidate['target_type'].':'.(int) $candidate['target_id'];
            if (isset($statuses[$key])) {
                $candidate['match_id'] = $statuses[$key]['match_id'];
                $candidate['status'] = $statuses[$key]['status'];
                $candidate['allocated_amount'] = $statuses[$key]['allocated_amount'];
            } else {
                $candidate['match_id'] = 0;
                $candidate['status'] = 'suggested';
            }
        }
        unset($candidate);
        return $deduped;
    }

    /**
     * Card rows never carry an invoice number, and transfers may carry another one (order,
     * pro forma). The partner, the exact amount and a close date still identify a supplier
     * invoice, provided no second invoice or second payment fits as well.
     */
    private function isPaymentCandidate($transaction, array $candidate)
    {
        if (!in_array((string) $transaction->bank_event_type, array('card', 'transfer'), true)) return false;
        if ((string) $candidate['target_type'] !== BankSyncMatchManager::TARGET_SUPPLIER_INVOICE) return false;
        return $this->amountFits($candidate) && in_array('date', $candidate['reason_codes'], true) && array_intersect(self::PARTNER_PROOFS, $candidate['reason_codes']);
    }

    /** Equal amount, or for HUF a difference within the rounding tolerance. */
    private function amountFits(array $candidate)
    {
        return (bool) array_intersect(array('amount', 'amount_rounding'), $candidate['reason_codes']);
    }

    /**
     * What else fits besides this candidate.
     *
     * @return array{code:string,transaction_id:int}|null Null when nothing does
     */
    private function findAmbiguity($transaction, array $candidate, array $allCandidates, array $decisions)
    {
        $isExact = in_array('amount', $candidate['reason_codes'], true);
        foreach ($allCandidates as $other) {
            $key = (string) $other['target_type'].':'.(int) $other['target_id'];
            if ($key === (string) $candidate['target_type'].':'.(int) $candidate['target_id']) continue;
            if (isset($decisions[$key]) && $decisions[$key] === 'rejected') continue;
            // An exact amount beats a rounded one, never the other way round.
            $sameAmount = in_array('amount', $other['reason_codes'], true) || (!$isExact && $this->amountFits($other));
            $samePartner = isset($other['partner_id']) && (int) $other['partner_id'] === (int) $candidate['partner_id'];
            // A number typed from another partner's invoice of a different amount is a slip, not a second fit.
            $isNamed = in_array('reference', $other['reason_codes'], true) && ($samePartner || $this->amountFits($other));
            if (($sameAmount && ($this->isCollector($transaction) || array_intersect(self::PARTNER_PROOFS, $other['reason_codes']))) || $isNamed) return array('code' => 'other_invoice', 'transaction_id' => 0);
        }

        if ($this->namesAnotherInvoice($transaction, $candidate)) return array('code' => 'other_reference', 'transaction_id' => 0);

        $date = substr((string) $candidate['date'], 0, 10);
        $sql = 'SELECT rowid FROM '.$this->db->prefix().'banksync_transaction';
        $sql .= ' WHERE entity = '.$this->entity.' AND rowid <> '.((int) $transaction->rowid);
        $sql .= " AND bank_event_type = '".$this->db->escape((string) $transaction->bank_event_type)."' AND status = 'new'";
        $sql .= " AND counterparty_name = '".$this->db->escape((string) $transaction->counterparty_name)."'";
        $tolerance = $isExact ? self::exactTolerance((string) $transaction->currency) : max(self::exactTolerance((string) $transaction->currency), BankSyncMatchManager::roundingTolerance((string) $transaction->currency));
        $paid = (float) $candidate['remaining_amount'];
        if (!empty($candidate['exchange'])) {
            // The same price is a different amount at the rate of another day.
            $paid = abs((float) $transaction->amount);
            $tolerance = $paid * BankSyncInvoiceCurrency::FULL_BAND;
        }
        $sql .= " AND currency = '".$this->db->escape((string) $transaction->currency)."'";
        $sql .= ' AND amount < 0 AND ABS(ABS(amount) - '.$paid.') <= '.((float) $tolerance);
        $sql .= $this->dateFilter('booking_date', $date, 14, 14).' ORDER BY booking_date, rowid LIMIT 1';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return $obj ? array('code' => 'other_payment', 'transaction_id' => (int) $obj->rowid) : null;
    }

    /** The bank reference holds the number of a different invoice of this supplier, paid or not. */
    private function namesAnotherInvoice($transaction, array $candidate)
    {
        $reference = (string) $transaction->reference;
        if ($this->normalizeReference($reference) === '' || in_array('reference', $candidate['reason_codes'], true)) return false;
        $sql = 'SELECT ref_supplier FROM '.$this->db->prefix().'facture_fourn';
        $sql .= ' WHERE entity = '.$this->entity.' AND fk_soc = '.((int) $candidate['partner_id']).' AND rowid <> '.((int) $candidate['target_id']);
        $sql .= $this->dateFilter('datef', (string) $transaction->booking_date, 365, 45);
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $found = false;
        while (!$found && ($obj = $this->db->fetch_object($resql))) $found = $this->referenceStrength($reference, array($obj->ref_supplier)) === 2;
        $this->db->free($resql);
        return $found;
    }

    private function loadReservedAmounts($transactionId)
    {
        $this->reservedAmounts = array();
        $this->fullyReserved = array();
        foreach (array(BankSyncMatchManager::TARGET_CUSTOMER_INVOICE, BankSyncMatchManager::TARGET_SUPPLIER_INVOICE, BankSyncMatchManager::TARGET_SALARY, BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION, BankSyncMatchManager::TARGET_VAT) as $type) {
            $this->reservedAmounts[$type] = $this->matchManager->getReservedAmounts($type, $transactionId);
        }
    }

    /**
     * Money moved between the company's own accounts. The proof is the company's own name on one
     * of the two statements and the opposite amount on the other one. While the other statement is
     * not imported yet, the name alone suggests the accounts it can have come from or gone to.
     */
    private function findInternalTransfers($transaction)
    {
        global $mysoc;
        if (empty($transaction->fk_bank_account)) return array();
        $ownName = is_object($mysoc) ? BankSyncNameMatcher::normalizeCompanyName((string) $mysoc->name) : '';
        $isOwn = function ($name) use ($ownName) {
            return $ownName !== '' && BankSyncNameMatcher::normalizeCompanyName((string) $name) === $ownName;
        };
        $named = $isOwn($transaction->counterparty_name);
        $prefix = $this->db->prefix();
        $account = (int) $transaction->fk_bank_account;

        $sql = 'SELECT DISTINCT ba.rowid, ba.ref, ba.label FROM '.$prefix.'banksync_account AS a INNER JOIN '.$prefix.'bank_account AS ba ON ba.rowid = a.fk_bank_account';
        $sql .= ' WHERE a.entity = '.$this->entity.' AND ba.clos = 0 AND ba.rowid <> '.$account;
        $sql .= " AND ba.currency_code = '".$this->db->escape((string) $transaction->currency)."' ORDER BY ba.rowid";
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $accounts = array();
        while ($obj = $this->db->fetch_object($resql)) $accounts[(int) $obj->rowid] = $obj;
        $this->db->free($resql);
        if (empty($accounts)) return array();

        $sql = 'SELECT t.rowid, t.counterparty_name, t.booking_date, a.fk_bank_account FROM '.$prefix.'banksync_transaction AS t';
        $sql .= ' INNER JOIN '.$prefix.'banksync_account AS a ON a.rowid = t.fk_banksync_account';
        $sql .= ' WHERE t.entity = '.$this->entity.' AND a.fk_bank_account IN ('.implode(',', array_keys($accounts)).')';
        $sql .= " AND t.currency = '".$this->db->escape((string) $transaction->currency)."' AND ABS(t.amount + (".$this->decimalString($transaction->amount).')) < 0.00001';
        $sql .= $this->dateFilter('t.booking_date', (string) $transaction->booking_date, self::TRANSFER_DAYS, self::TRANSFER_DAYS);
        $sql .= " AND t.status <> 'ignored' AND COALESCE(t.bank_event_type, '') IN ('transfer', 'internal_transfer', 'other')";
        // The other side may be reconciled already, but only as the same transfer.
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM '.$prefix."banksync_match AS m WHERE m.fk_transaction = t.rowid AND m.status IN ('confirmed', 'posted')";
        $sql .= " AND NOT (m.target_type = '".BankSyncMatchManager::TARGET_INTERNAL_TRANSFER."' AND m.target_id = ".$account.'))';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $others = array();
        while ($obj = $this->db->fetch_object($resql)) $others[] = $obj;
        $this->db->free($resql);

        $found = array();
        foreach ($others as $other) {
            $proven = $named || $isOwn($other->counterparty_name);
            $id = (int) $other->fk_bank_account;
            if (isset($found[$id]) && $found[$id]['confidence'] >= ($proven ? 95 : 55)) continue;
            $found[$id] = array(
                'confidence' => $proven ? 95 : 55,
                'reason_codes' => $proven ? array('own_name', 'transfer_other_side') : array('transfer_other_side'),
                'date' => (string) $other->booking_date,
            );
        }
        // Exactly one opposite movement leaves no doubt.
        if (count($others) === 1) {
            $id = (int) $others[0]->fk_bank_account;
            if ($found[$id]['confidence'] === 95 && $this->isOnlyTransfer($transaction)) {
                $found[$id]['confidence'] = 100;
                $found[$id]['auto_confirm_group'] = true;
                $found[$id]['group_key'] = 'transfer:'.$id;
                $found[$id]['auto_method'] = 'auto-confirm:own-transfer+both-sides';
            }
        }
        if (empty($found) && $named) {
            foreach (array_keys($accounts) as $id) $found[$id] = array('confidence' => 65, 'reason_codes' => array('own_name'), 'date' => '');
        }

        $rows = array();
        $amount = $this->decimalString(abs((float) $transaction->amount));
        foreach ($found as $id => $row) {
            $rows[] = $row + array(
                'target_type' => BankSyncMatchManager::TARGET_INTERNAL_TRANSFER,
                'target_id' => $id,
                'ref' => (string) $accounts[$id]->ref,
                'label' => (string) $accounts[$id]->label,
                'remaining_amount' => $amount,
                'allocated_amount' => $amount,
                'url' => '/compta/bank/card.php?id='.$id,
            );
        }
        return $rows;
    }

    /** False when a second movement of this account could be the same transfer. */
    private function isOnlyTransfer($transaction)
    {
        $sql = 'SELECT COUNT(*) AS nb FROM '.$this->db->prefix().'banksync_transaction AS t';
        $sql .= ' INNER JOIN '.$this->db->prefix().'banksync_account AS a ON a.rowid = t.fk_banksync_account';
        $sql .= ' WHERE t.entity = '.$this->entity.' AND a.fk_bank_account = '.((int) $transaction->fk_bank_account).' AND t.rowid <> '.((int) $transaction->rowid);
        $sql .= " AND t.currency = '".$this->db->escape((string) $transaction->currency)."' AND ABS(t.amount - (".$this->decimalString($transaction->amount).')) < 0.00001';
        $sql .= " AND t.status <> 'ignored' AND COALESCE(t.bank_event_type, '') IN ('transfer', 'internal_transfer', 'other')";
        $sql .= $this->dateFilter('t.booking_date', (string) $transaction->booking_date, 2 * self::TRANSFER_DAYS, 2 * self::TRANSFER_DAYS);
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return (int) $obj->nb === 0;
    }

    /**
     * Money that came by mistake and was sent back, or the other way round: the opposite movement
     * of the same amount with the same partner.
     */
    private function findReturnedPayments($transaction)
    {
        $others = $this->oppositePayments($transaction);
        $rows = array();
        foreach ($others as $other) {
            $marker = max(self::returnMarker((string) $transaction->reference), self::returnMarker((string) $other->reference));
            // Certain only when the text says so and neither side has a second possible pair.
            $isCertain = $marker === 2 && count($others) === 1 && count($this->oppositePayments($other)) === 1;
            $amount = $this->decimalString(abs((float) $transaction->amount));
            $rows[] = array(
                'target_type' => BankSyncMatchManager::TARGET_RETURNED_PAYMENT,
                'target_id' => (int) $other->rowid,
                'ref' => '#'.(int) $other->rowid,
                'label' => trim((string) $other->counterparty_name.' — '.(string) $other->reference, ' —'),
                'date' => (string) $other->booking_date,
                'remaining_amount' => $amount,
                'allocated_amount' => $amount,
                'confidence' => $isCertain ? 100 : ($marker > 0 ? 80 : 55),
                'reasons' => array(),
                'reason_codes' => $marker > 0 ? array('returned_opposite', 'returned_text') : array('returned_opposite'),
                'date_distance' => $this->dayDistance((string) $transaction->booking_date, (string) $other->booking_date),
                'url' => '/banksync/reconcile.php?id='.(int) $other->rowid,
                'returned_auto' => $isCertain,
            );
        }
        return $rows;
    }

    /** @return object[] Movements of the opposite amount with the same partner that nothing else settles */
    private function oppositePayments($transaction)
    {
        global $mysoc;
        // Money that moves between own accounts is a transfer.
        $ownName = is_object($mysoc) ? BankSyncNameMatcher::normalizeCompanyName((string) $mysoc->name) : '';
        if ($ownName !== '' && BankSyncNameMatcher::normalizeCompanyName((string) $transaction->counterparty_name) === $ownName) return array();
        $sql = 'SELECT t.rowid, t.booking_date, t.amount, t.currency, t.counterparty_name, t.counterparty_account, t.reference FROM '.$this->db->prefix().'banksync_transaction AS t';
        $sql .= ' WHERE t.entity = '.$this->entity." AND t.currency = '".$this->db->escape((string) $transaction->currency)."'";
        $sql .= ' AND ABS(t.amount + ('.$this->decimalString($transaction->amount).")) < 0.00001 AND t.status <> 'ignored'";
        $sql .= " AND COALESCE(t.bank_event_type, '') IN ('transfer', 'refund', 'other')";
        $sql .= $this->dateFilter('t.booking_date', (string) $transaction->booking_date, self::RETURN_DAYS, self::RETURN_DAYS);
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM '.$this->db->prefix()."banksync_match AS m WHERE m.fk_transaction = t.rowid AND m.status IN ('confirmed', 'posted')";
        $sql .= " AND NOT (m.target_type = '".BankSyncMatchManager::TARGET_RETURNED_PAYMENT."' AND m.target_id = ".((int) $transaction->rowid).'))';
        $resql = $this->db->query($sql.' ORDER BY t.booking_date, t.rowid');
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $found = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $sameAccount = trim((string) $transaction->counterparty_account) !== '' && trim((string) $obj->counterparty_account) !== '' && BankSyncAccountNumber::same((string) $transaction->counterparty_account, (string) $obj->counterparty_account);
            if ($sameAccount || BankSyncNameMatcher::strength((string) $transaction->counterparty_name, (string) $obj->counterparty_name) === 2) $found[] = $obj;
        }
        $this->db->free($resql);
        return $found;
    }

    /** @return int 2 = the text speaks of a mistake, 1 = of sending money back, which may be a refund for a credit note, 0 = neither */
    public static function returnMarker($text)
    {
        $text = ' '.BankSyncNameMatcher::normalizeText($text);
        if (preg_match('/ (?:teves|tevedes|mistake|erroneous|wrong)/', $text)) return 2;
        return preg_match('/ (?:visszautal|visszakuld|return)/', $text) ? 1 : 0;
    }

    /** Open balance less what other payments already took; a fully taken target is scored by its whole balance. */
    private function unreservedAmount($targetType, $targetId, $remaining)
    {
        if (!isset($this->reservedAmounts[$targetType][$targetId])) return $remaining;
        $left = BankSyncMatchManager::openAmount($remaining, $this->reservedAmounts[$targetType][$targetId]['amount']);
        if (abs($left) > 0.00001) return $left;
        $this->fullyReserved[$targetType.':'.$targetId] = true;
        return $remaining;
    }

    private function isFullyReserved($targetType, $targetId)
    {
        return isset($this->fullyReserved[$targetType.':'.$targetId]);
    }

    /**
     * A target confirmed for another, not yet posted payment is never taken automatically.
     *
     * @return array{code:string,transaction_id:int}|null
     */
    private function findConfirmedElsewhere(array $candidate)
    {
        $type = (string) $candidate['target_type'];
        $id = (int) $candidate['target_id'];
        if (!isset($this->reservedAmounts[$type][$id])) return null;
        return array(
            'code' => $this->isFullyReserved($type, $id) ? 'confirmed_elsewhere' : 'partly_confirmed_elsewhere',
            'transaction_id' => $this->reservedAmounts[$type][$id]['transaction_id'],
        );
    }

    private function isAutoConfirmableInvoiceCandidate(array $candidate)
    {
        if (!in_array((string) $candidate['target_type'], array(
            BankSyncMatchManager::TARGET_CUSTOMER_INVOICE,
            BankSyncMatchManager::TARGET_SUPPLIER_INVOICE,
        ), true)) return false;
        if ((int) $candidate['confidence'] < 100) return false;
        $codes = isset($candidate['reason_codes']) && is_array($candidate['reason_codes']) ? $candidate['reason_codes'] : array();
        if (!in_array('amount', $codes, true) && !in_array('amount_rounding', $codes, true)) return false;
        if (!in_array('reference', $codes, true)) return false;
        return (bool) array_intersect(array_merge(self::PARTNER_PROOFS, array('account')), $codes);
    }

    /** The payee is a configured tax account, or named like the tax authority. */
    public function looksLikeTax($transaction)
    {
        if ($this->mappedTarget($transaction)) return true;
        return $this->hasAnyToken(BankSyncNameMatcher::normalizeText((string) $transaction->counterparty_name), array('nav', 'ado', 'adoja', 'jarulek', 'szocho', 'szja', 'afa', 'tao', 'hipa', 'iparuzesi', 'onkormanyzat', 'onkormanyzata'));
    }

    /**
     * Business domain configured for the destination account of an outgoing transfer.
     *
     * @return array{target_type:string,label:string}|null
     */
    public function mappedTarget($transaction)
    {
        if ((float) $transaction->amount >= 0 || !in_array((string) $transaction->bank_event_type, array('transfer', 'other'), true)) return null;
        $account = (string) $transaction->counterparty_account;
        if ($account === '') return null;
        $labels = array();
        foreach ($this->taxAccountManager->getMappingsByAccount($account) as $mapping) $labels[] = trim((string) $mapping->type_label);
        if (!empty($labels)) return array('target_type' => BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION, 'label' => implode(', ', array_unique(array_filter($labels))));
        if ($this->vatAccountManager->findByAccount($account)) return array('target_type' => BankSyncMatchManager::TARGET_VAT, 'label' => '');
        return null;
    }

    /**
     * Looks for candidates of the open transactions, the newest first.
     *
     * @param string $join  Further joins on t, for the condition
     * @param string $where Further condition, from trusted code
     * @return int Number of transactions scanned
     */
    public function refreshOpenTransactions($userId, $limit = self::SCAN_LIMIT, $join = '', $where = '')
    {
        // First, as it reopens transactions that count as reconciled.
        $this->postingManager->releaseDeletedPostings($userId);
        $this->matchManager->releaseDeletedTargets($userId);
        $sql = 'SELECT t.rowid FROM '.$this->db->prefix().'banksync_transaction AS t'.$join;
        $sql .= ' WHERE t.entity = '.$this->entity;
        if ($where !== '') $sql .= ' AND ('.$where.')';
        $sql .= ' AND t.fk_bank IS NULL';
        $sql .= " AND COALESCE(t.bank_event_type, '') <> 'bank_fee'";
        $sql .= " AND t.status NOT IN ('posted', 'ignored')";
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM '.$this->db->prefix().'banksync_match AS m';
        $sql .= ' WHERE m.entity = t.entity AND m.fk_transaction = t.rowid';
        $sql .= " AND m.status IN ('confirmed', 'posted'))";
        $sql .= ' ORDER BY t.booking_date DESC, t.rowid DESC';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $ids = array();
        while ($obj = $this->db->fetch_object($resql)) $ids[] = (int) $obj->rowid;
        $this->db->free($resql);
        $this->unscanned = max(0, count($ids) - max(1, (int) $limit));
        $ids = array_slice($ids, 0, max(1, (int) $limit));
        foreach ($ids as $id) $this->refreshSuggestions($id, $userId);
        $this->scannedIds = array_values(array_unique(array_merge($ids, $this->paired)));
        return count($ids);
    }

    /** Open transactions that the last scan left out because of its limit. */
    public function unscanned()
    {
        return $this->unscanned;
    }

    /** @return int[] Transactions that the last scan found open and reconciled fully by itself */
    public function reconciledByScan()
    {
        if (empty($this->scannedIds)) return array();
        $sql = 'SELECT rowid FROM '.$this->db->prefix().'banksync_transaction';
        $sql .= ' WHERE entity = '.$this->entity." AND status = 'matched' AND rowid IN (".implode(',', $this->scannedIds).')';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $ids = array();
        while ($obj = $this->db->fetch_object($resql)) $ids[] = (int) $obj->rowid;
        $this->db->free($resql);
        return $ids;
    }

    /** @return object|null */
    public function fetchTransaction($transactionId)
    {
        $sql = 'SELECT t.*, a.fk_bank_account, a.source_account_number, ba.label AS bank_account_label, ba.ref AS bank_account_ref';
        $sql .= ' FROM '.$this->db->prefix().'banksync_transaction AS t';
        $sql .= ' LEFT JOIN '.$this->db->prefix().'banksync_account AS a ON a.rowid = t.fk_banksync_account';
        $sql .= ' LEFT JOIN '.$this->db->prefix().'bank_account AS ba ON ba.rowid = a.fk_bank_account';
        $sql .= ' WHERE t.entity = '.$this->entity.' AND t.rowid = '.((int) $transactionId).' LIMIT 1';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        return $obj ?: null;
    }

    /** Invoices of the bank amount, also in the currency of the bank account or in the one that the bank converted to. */
    private function sameAmountSql($transaction)
    {
        $original = BankSyncInvoiceCurrency::original($transaction);
        $foreign = array((string) $transaction->currency => abs((float) $transaction->amount));
        if ($original !== null) $foreign[$original['currency']] = $original['amount'];
        $sql = 'ABS(f.total_ttc - '.abs((float) $transaction->amount).') <= 1';
        foreach ($foreign as $code => $amount) $sql .= " OR (f.multicurrency_code = '".$this->db->escape($code)."' AND ABS(f.multicurrency_total_ttc - ".((float) $amount).') < 0.015)';
        return $sql;
    }

    private function findCustomerInvoices($transaction)
    {
        global $conf;
        $rows = array();
        $dateFilter = $this->dateFilter('f.datef', (string) $transaction->booking_date, 365, 45);
        $sql = 'SELECT f.rowid, f.ref, f.ref_client, f.datef, f.date_lim_reglement, f.total_ttc, f.fk_soc, s.nom,'.BankSyncInvoiceCurrency::sqlFields($this->db, BankSyncMatchManager::TARGET_CUSTOMER_INVOICE);
        $sql .= ' COALESCE((SELECT SUM(pf.amount) FROM '.$this->db->prefix().'paiement_facture AS pf WHERE pf.fk_facture = f.rowid), 0) AS paid_amount';
        $sql .= ' FROM '.$this->db->prefix().'facture AS f INNER JOIN '.$this->db->prefix().'societe AS s ON s.rowid = f.fk_soc';
        $sql .= ' WHERE f.entity = '.$this->entity.' AND f.paye = 0 AND f.fk_statut = 1 AND f.total_ttc <> 0';
        // Same-amount invoices first, so that the row limit can never hide them.
        $sql .= $dateFilter.' ORDER BY ('.$this->sameAmountSql($transaction).') DESC, f.datef DESC'.$this->db->plimit(250, 0);
        $resql = $this->db->query($sql);
        if (!$resql) return $rows;
        while ($obj = $this->db->fetch_object($resql)) {
            $remaining = BankSyncMatchManager::openAmount((float) $obj->total_ttc, (float) $obj->paid_amount);
            if (abs($remaining) <= 0.00001) continue;
            $remaining = $this->unreservedAmount(BankSyncMatchManager::TARGET_CUSTOMER_INVOICE, (int) $obj->rowid, $remaining);
            $view = BankSyncInvoiceCurrency::view((string) $transaction->currency, (string) $conf->currency, $obj, $remaining);
            if ($view === null) continue;
            $candidate = $this->scoreInvoice($transaction, $obj, BankSyncMatchManager::TARGET_CUSTOMER_INVOICE, $view, array($obj->ref, $obj->ref_client));
            if ($candidate !== null) {
                $candidate['url'] = '/compta/facture/card.php?facid='.(int) $obj->rowid;
                $rows[] = $candidate;
            }
        }
        $this->db->free($resql);
        return $this->findSplitPayments($transaction, $this->groupNamedInvoices($transaction, $this->boostCollectorInvoice($transaction, $this->boostOnlyExactInvoice($transaction, $rows))));
    }

    private function findSupplierInvoices($transaction)
    {
        global $conf;
        $rows = array();
        $dateFilter = $this->dateFilter('f.datef', (string) $transaction->booking_date, 365, 45);
        $sql = 'SELECT f.rowid, f.ref, f.ref_supplier, f.datef, f.date_lim_reglement, f.total_ttc, f.fk_soc, s.nom,'.BankSyncInvoiceCurrency::sqlFields($this->db, BankSyncMatchManager::TARGET_SUPPLIER_INVOICE);
        $sql .= ' COALESCE((SELECT SUM(pf.amount) FROM '.$this->db->prefix().'paiementfourn_facturefourn AS pf WHERE pf.fk_facturefourn = f.rowid), 0) AS paid_amount';
        $sql .= ' FROM '.$this->db->prefix().'facture_fourn AS f INNER JOIN '.$this->db->prefix().'societe AS s ON s.rowid = f.fk_soc';
        $sql .= ' WHERE f.entity = '.$this->entity.' AND f.paye = 0 AND f.fk_statut = 1 AND f.total_ttc <> 0';
        // Same-amount invoices first, so that the row limit can never hide them.
        $sql .= $dateFilter.' ORDER BY ('.$this->sameAmountSql($transaction).') DESC, f.datef DESC'.$this->db->plimit(250, 0);
        $resql = $this->db->query($sql);
        if (!$resql) return $rows;
        while ($obj = $this->db->fetch_object($resql)) {
            $remaining = BankSyncMatchManager::openAmount((float) $obj->total_ttc, (float) $obj->paid_amount);
            if (abs($remaining) <= 0.00001) continue;
            $remaining = $this->unreservedAmount(BankSyncMatchManager::TARGET_SUPPLIER_INVOICE, (int) $obj->rowid, $remaining);
            $view = BankSyncInvoiceCurrency::view((string) $transaction->currency, (string) $conf->currency, $obj, $remaining);
            if ($view === null) continue;
            $candidate = $this->scoreInvoice($transaction, $obj, BankSyncMatchManager::TARGET_SUPPLIER_INVOICE, $view, array($obj->ref_supplier, $obj->ref));
            if ($candidate !== null) {
                $candidate['url'] = '/fourn/facture/card.php?facid='.(int) $obj->rowid;
                $rows[] = $candidate;
            }
        }
        $this->db->free($resql);
        return $this->findSplitPayments($transaction, $this->groupNamedInvoices($transaction, $this->boostCollectorInvoice($transaction, $this->boostOnlyExactInvoice($transaction, $rows))));
    }

    /**
     * A transfer to a clearly identified partner is a strong hint when exactly one of the
     * partner's open invoices has this amount, even if the bank reference is some other
     * number (order, pro forma). It stays advisory: auto-confirm still needs the reference.
     */
    private function boostOnlyExactInvoice($transaction, array $rows)
    {
        if ((string) $transaction->bank_event_type === 'card') return $rows;
        $exact = array();
        foreach ($rows as $i => $row) if (in_array('amount', $row['reason_codes'], true)) $exact[$row['partner_id']][] = $i;
        foreach ($exact as $indexes) {
            if (count($indexes) !== 1) continue;
            $i = $indexes[0];
            if (!array_intersect(array_merge(self::PARTNER_PROOFS, array('account')), $rows[$i]['reason_codes'])) continue;
            $rows[$i]['confidence'] = min(100, $rows[$i]['confidence'] + 15);
            $rows[$i]['reasons'][] = 'Only open invoice of the partner with this amount';
            $rows[$i]['reason_codes'][] = 'amount_unique';
        }
        return $rows;
    }

    /**
     * Several payments of one counterparty that together settle one invoice, as when a web shop
     * charges a later addition to the order separately. The invoice then fits none of them alone.
     */
    private function findSplitPayments($transaction, array $rows)
    {
        if (!in_array((string) $transaction->bank_event_type, array('card', 'transfer'), true) || (string) $transaction->status !== 'new') return $rows;
        $amount = abs((float) $transaction->amount);
        foreach ($rows as $row) if ($this->amountFits($row) && array_intersect(self::PARTNER_PROOFS, $row['reason_codes'])) return $rows;
        foreach ($rows as $i => $row) {
            // Parts in the company currency never add up to an invoice at the rate of another day.
            if (!empty($row['exchange']) || (float) $row['remaining_amount'] <= $amount || !in_array('date', $row['reason_codes'], true)) continue;
            if (!array_intersect(self::PARTNER_PROOFS, $row['reason_codes']) || $this->namesAnotherInvoice($transaction, $row)) continue;
            $payments = array();
            foreach ($this->findSiblingPayments($transaction, $row) as $sibling) {
                if (!$this->namesAnotherInvoice($sibling, $row)) $payments[(int) $sibling->rowid] = abs((float) $sibling->amount);
            }
            $sets = $this->paymentSets($payments, (float) $row['remaining_amount'] - $amount, (string) $transaction->currency);
            // Two ways to add up the same invoice prove neither.
            if (count($sets) !== 1) continue;
            $others = array_intersect_key($payments, array_flip($sets[0]));
            $rows[$i]['confidence'] = max(95, $rows[$i]['confidence']);
            $rows[$i]['reasons'][] = 'Payments of this counterparty add up to the invoice';
            $rows[$i]['reason_codes'][] = 'amount_split';
            $rows[$i]['split_with'] = $others;
            // Three payments fit by chance more easily, and a payment with an invoice of its own amount belongs there.
            $rows[$i]['split_auto'] = count($others) === 1 && !$this->hasInvoiceOfAmount($row, reset($others));
        }
        return $rows;
    }

    /** Untouched payments with the same counterparty name, close to the invoice date, not rejected for this invoice. */
    private function findSiblingPayments($transaction, array $candidate)
    {
        $sql = 'SELECT t.rowid, t.amount, t.reference, t.booking_date FROM '.$this->db->prefix().'banksync_transaction AS t';
        $sql .= ' WHERE t.entity = '.$this->entity.' AND t.rowid <> '.((int) $transaction->rowid)." AND t.status = 'new'";
        $sql .= " AND t.bank_event_type = '".$this->db->escape((string) $transaction->bank_event_type)."'";
        $sql .= " AND t.counterparty_name = '".$this->db->escape((string) $transaction->counterparty_name)."'";
        $sql .= " AND t.currency = '".$this->db->escape((string) $transaction->currency)."'";
        $sql .= ' AND t.amount '.((float) $transaction->amount < 0 ? '<' : '>').' 0 AND ABS(t.amount) < '.((float) $candidate['remaining_amount']);
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM '.$this->db->prefix().'banksync_match AS m WHERE m.fk_transaction = t.rowid';
        $sql .= " AND m.target_type = '".$this->db->escape((string) $candidate['target_type'])."' AND m.target_id = ".((int) $candidate['target_id'])." AND m.status = 'rejected')";
        $sql .= $this->dateFilter('t.booking_date', substr((string) $candidate['date'], 0, 10), 14, 14).' ORDER BY t.booking_date, t.rowid'.$this->db->plimit(30, 0);
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $rows = array();
        while ($obj = $this->db->fetch_object($resql)) $rows[] = $obj;
        $this->db->free($resql);
        return $rows;
    }

    /**
     * One or two payments that give the missing amount, up to a fraction of a forint.
     *
     * @param array<int,float> $payments
     * @return array<int,array<int,int>> Sets of transaction ids
     */
    private function paymentSets(array $payments, $missing, $currency)
    {
        $fits = function ($sum) use ($missing, $currency) {
            return $this->moneyEquals($sum, $missing, $currency) || BankSyncMatchManager::isUnpayableFraction($sum - $missing, $currency);
        };
        $sets = array();
        $ids = array_keys($payments);
        foreach ($ids as $i => $first) {
            if ($fits($payments[$first])) $sets[] = array($first);
            foreach (array_slice($ids, $i + 1) as $second) if ($fits($payments[$first] + $payments[$second])) $sets[] = array($first, $second);
        }
        return $sets;
    }

    /** Another open invoice of the same partner has this amount. */
    private function hasInvoiceOfAmount(array $candidate, $amount)
    {
        $table = (string) $candidate['target_type'] === BankSyncMatchManager::TARGET_CUSTOMER_INVOICE ? 'facture' : 'facture_fourn';
        $sql = 'SELECT rowid FROM '.$this->db->prefix().$table.' WHERE entity = '.$this->entity.' AND paye = 0 AND fk_statut = 1';
        $sql .= ' AND fk_soc = '.((int) $candidate['partner_id']).' AND rowid <> '.((int) $candidate['target_id']);
        if ($candidate['invoice_currency'] === '') $sql .= ' AND ABS(total_ttc - '.((float) $amount).') <= 1';
        else $sql .= " AND multicurrency_code = '".$this->db->escape((string) $candidate['invoice_currency'])."' AND ABS(multicurrency_total_ttc - ".((float) $amount).') < 0.015';
        $sql .= $this->db->plimit(1, 0);
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $found = (bool) $this->db->fetch_object($resql);
        $this->db->free($resql);
        return $found;
    }

    /**
     * The name of a collector does not tell whose invoice was paid, so the amount and the date
     * have to. One fitting invoice among all partners is a strong hint, but never a proof.
     */
    private function boostCollectorInvoice($transaction, array $rows)
    {
        if (!$this->isCollector($transaction)) return $rows;
        $fitting = array();
        foreach ($rows as $i => $row) if ($this->amountFits($row)) $fitting[] = $i;
        if (count($fitting) !== 1) return $rows;
        $i = $fitting[0];
        if (!in_array('date', $rows[$i]['reason_codes'], true) || array_intersect(self::PARTNER_PROOFS, $rows[$i]['reason_codes'])) return $rows;
        $rows[$i]['confidence'] = max(85, $rows[$i]['confidence']);
        $rows[$i]['reasons'][] = 'Collector, and the only open invoice with this amount';
        $rows[$i]['reason_codes'][] = 'collector';
        return $rows;
    }

    /**
     * A counterparty that collects for several companies: a courier with cash on delivery, a
     * marketplace, a payment provider. It is either named in the setup, or people have already
     * confirmed its payments for more than one partner.
     */
    public function isCollector($transaction)
    {
        $id = (int) $transaction->rowid;
        if (isset($this->collectors[$id])) return $this->collectors[$id];
        $name = (string) $transaction->counterparty_name;
        if ((string) $transaction->bank_event_type === 'card') $name = BankSyncNameMatcher::merchantName($name);
        if (BankSyncNameMatcher::startsWithAnyName($name, getDolGlobalString('BANKSYNC_COLLECTOR_NAMES'))) return $this->collectors[$id] = true;

        $targetType = (float) $transaction->amount > 0 ? BankSyncMatchManager::TARGET_CUSTOMER_INVOICE : BankSyncMatchManager::TARGET_SUPPLIER_INVOICE;
        if (!isset($this->partnerHistory[$targetType])) $this->loadPartnerHistory($targetType);
        foreach ($this->counterpartyKeys($transaction) as $key) {
            // The shops of a chain may belong to different companies, but each shop to one.
            if (strpos($key, 'chain:') === 0 || empty($this->partnerHistory[$targetType][$key])) continue;
            if (count($this->earlierPartners($transaction, $targetType, $key)) > 1) return $this->collectors[$id] = true;
        }
        return $this->collectors[$id] = false;
    }

    /**
     * The bank reference names several documents of one partner, and together they give the bank
     * amount. Credit notes count with their negative balance, so an invoice paid less a credit
     * note is recognised, too. Every document is then allocated in full.
     */
    private function groupNamedInvoices($transaction, array $rows)
    {
        $named = array();
        foreach ($rows as $i => $row) if (in_array('reference', $row['reason_codes'], true)) $named[$row['partner_id']][] = $i;
        foreach ($named as $partnerId => $indexes) {
            if (count($indexes) < 2) continue;
            $total = 0.0;
            $identified = true;
            foreach ($indexes as $i) {
                $total += (float) $rows[$i]['remaining_amount'];
                if (!array_intersect(array_merge(self::PARTNER_PROOFS, array('account')), $rows[$i]['reason_codes'])) $identified = false;
            }
            if (!$this->moneyEquals($total, abs((float) $transaction->amount), (string) $transaction->currency)) continue;
            foreach ($indexes as $i) {
                $rows[$i]['confidence'] = min(100, $rows[$i]['confidence'] + 40);
                $rows[$i]['reasons'][] = 'Named documents add up to the bank amount';
                $rows[$i]['reason_codes'][] = 'amount_documents';
                $rows[$i]['allocated_amount'] = $rows[$i]['remaining_amount'];
                $rows[$i]['group_key'] = 'invoices:'.$partnerId;
                $rows[$i]['auto_confirm_group'] = $identified;
                $rows[$i]['auto_method'] = (in_array('partner_history', $rows[$i]['reason_codes'], true) ? BankSyncMatchManager::METHOD_LEARNED : 'auto-confirm:').'named-documents+exact-total';
            }
        }
        return $rows;
    }

    /**
     * Allocates whole forints. When a group adds up to the bank amount, the rounded parts still
     * do: the forint left over goes to the document whose rounding is the furthest off.
     */
    private function roundAllocations($transaction, array $candidates)
    {
        $exact = array();
        $bankAmount = abs((float) $transaction->amount);
        $groups = array();
        foreach ($candidates as $i => $candidate) {
            $exact[$i] = (float) $candidate['allocated_amount'];
            $candidates[$i]['allocated_amount'] = $this->decimalString(BankSyncMatchManager::wholeAmount($exact[$i], $bankAmount, (string) $transaction->currency));
            if (!empty($candidate['group_key'])) $groups[(string) $candidate['group_key']][] = $i;
        }
        foreach ($groups as $indexes) {
            if (count($indexes) < 2 || !$this->moneyEquals(array_sum(array_intersect_key($exact, array_flip($indexes))), $bankAmount, (string) $transaction->currency)) continue;
            $sum = 0.0;
            foreach ($indexes as $i) $sum += (float) $candidates[$i]['allocated_amount'];
            for ($missing = (int) round($bankAmount - $sum); $missing !== 0; $missing -= $step) {
                $step = $missing > 0 ? 1 : -1;
                $furthest = $indexes[0];
                foreach ($indexes as $i) {
                    if ($step * ($exact[$i] - (float) $candidates[$i]['allocated_amount']) > $step * ($exact[$furthest] - (float) $candidates[$furthest]['allocated_amount'])) $furthest = $i;
                }
                $candidates[$furthest]['allocated_amount'] = $this->decimalString((float) $candidates[$furthest]['allocated_amount'] + $step);
            }
        }
        return $candidates;
    }

    /** @param array<string,mixed> $view Open amount of the invoice, see BankSyncInvoiceCurrency::view() */
    private function scoreInvoice($transaction, $invoice, $targetType, array $view, array $refs)
    {
        $remaining = (float) $view['open'];
        $isExchange = $view['mode'] === BankSyncInvoiceCurrency::MODE_EXCHANGE;
        $original = BankSyncInvoiceCurrency::originalFor($transaction, $view);
        $score = 0; $reasons = array(); $reasonCodes = array();
        $amount = abs((float) $transaction->amount);
        $isCard = ((string) $transaction->bank_event_type === 'card');

        if ($isExchange) {
            // The forint amount depends on the rate of the day, so only the original amount can be exact.
            if ($original !== null && abs($original - $view['open_foreign']) < 0.015) {
                $score += 40; $reasons[] = 'Exact amount in the currency of the invoice'; $reasonCodes[] = 'amount'; $reasonCodes[] = 'amount_original';
            } elseif ($original === null && BankSyncInvoiceCurrency::isNear($amount, $remaining)) {
                $score += 25; $reasons[] = 'Amount close to the invoice at its own exchange rate'; $reasonCodes[] = 'amount_exchange';
            }
        } elseif ($this->moneyEquals($amount, $remaining, (string) $transaction->currency)) {
            $score += 40; $reasons[] = 'Exact amount'; $reasonCodes[] = 'amount';
        } elseif ($remaining > 0 && abs($amount - $remaining) <= BankSyncMatchManager::roundingTolerance((string) $transaction->currency) + 0.00001) {
            $score += 35; $reasons[] = 'Amount equal within rounding'; $reasonCodes[] = 'amount_rounding';
        } elseif ($remaining > 0 && $amount > 0 && abs($amount - $remaining) / max($amount, $remaining) <= 0.02) {
            $score += 18; $reasons[] = 'Amount within 2%'; $reasonCodes[] = 'amount_near';
        }
        $referenceStrength = $this->referenceStrength((string) $transaction->reference, $refs);
        if ($referenceStrength === 2) {
            $score += 45; $reasons[] = 'Invoice reference in bank reference'; $reasonCodes[] = 'reference';
        } elseif ($referenceStrength === 1) {
            $score += 25; $reasons[] = 'Partial reference match'; $reasonCodes[] = 'reference_partial';
        }
        $account = (string) $transaction->counterparty_account;
        if (!$isCard && $account !== '' && $this->partnerAccountMatches((int) $invoice->fk_soc, $account)) {
            $score += 35; $reasons[] = 'Counterparty bank account'; $reasonCodes[] = 'account';
        }
        $nameScore = BankSyncNameMatcher::strength((string) $transaction->counterparty_name, (string) $invoice->nom, $isCard);
        // Whom a collector was paid for last time says nothing about this payment.
        $history = $nameScore >= 2 || $this->isCollector($transaction) ? 0 : $this->partnerHistoryStrength($transaction, $targetType, (int) $invoice->fk_soc);
        if ($history === 2) {
            $score += $isCard ? 50 : 20; $reasons[] = 'Earlier matches of this counterparty'; $reasonCodes[] = 'partner_history';
        } elseif ($history === 1) {
            $score += $isCard ? 30 : 10; $reasons[] = 'An earlier match of this counterparty'; $reasonCodes[] = 'partner_history_once';
        } elseif ($nameScore >= 2) {
            $score += $isCard ? 50 : 20; $reasons[] = $isCard ? 'Card merchant name' : 'Counterparty name'; $reasonCodes[] = 'partner';
        } elseif ($nameScore === 1) {
            $score += $isCard ? 30 : 10; $reasons[] = $isCard ? 'Similar card merchant name' : 'Similar counterparty name'; $reasonCodes[] = 'partner_similar';
        }
        $days = $this->dayDistance((string) $transaction->booking_date, (string) $invoice->datef);
        if ($days !== null) {
            if ($isCard) {
                if ($days <= 14) { $score += 15; $reasons[] = 'Card transaction date within 14 days'; $reasonCodes[] = 'date'; }
                elseif ($days <= 45) { $score += 10; $reasons[] = 'Card transaction date within 45 days'; $reasonCodes[] = 'date_near'; }
                elseif ($days <= 90) { $score += 5; $reasons[] = 'Card transaction date within 90 days'; $reasonCodes[] = 'date_near'; }
            } else {
                if ($days <= 14) { $score += 10; $reasons[] = 'Date within 14 days'; $reasonCodes[] = 'date'; }
                elseif ($days <= 60) { $score += 5; $reasons[] = 'Date within 60 days'; $reasonCodes[] = 'date_near'; }
            }
        }
        $score = min(100, $score);
        if ($score < 45) return null;
        if ($remaining < 0) { $reasons[] = 'Credit note, lowers the payment'; $reasonCodes[] = 'credit_note'; }
        $ref = '';
        foreach ($refs as $refCandidate) {
            if (trim((string) $refCandidate) !== '') { $ref = (string) $refCandidate; break; }
        }
        return array(
            'target_type' => $targetType,
            'target_id' => (int) $invoice->rowid,
            'ref' => $ref,
            'label' => (string) $invoice->nom,
            'partner_id' => (int) $invoice->fk_soc,
            'date' => (string) $invoice->datef,
            'remaining_amount' => $this->decimalString($remaining),
            'allocated_amount' => $this->decimalString(BankSyncInvoiceCurrency::defaultAllocation($view, $amount, $original)),
            'confidence' => $score,
            'reasons' => $reasons,
            'reason_codes' => $reasonCodes,
            'date_distance' => $days === null ? PHP_INT_MAX : $days,
            'amount_distance' => abs($amount - $remaining),
            'url' => '',
        ) + BankSyncInvoiceCurrency::fields($view);
    }

    private function findSalaries($transaction)
    {
        $rows = array();
        $periodFilter = $this->dateFilter('COALESCE(s.dateep, s.datesp, s.datep)', (string) $transaction->booking_date, 180, 45);
        $sql = 'SELECT s.rowid, s.ref, s.datep, s.datev, s.amount, s.label, s.datesp, s.dateep, s.fk_user,';
        $sql .= ' u.firstname, u.lastname, COALESCE((SELECT SUM(ps.amount) FROM '.$this->db->prefix().'payment_salary AS ps WHERE ps.fk_salary = s.rowid), 0) AS paid_amount';
        $sql .= ' FROM '.$this->db->prefix().'salary AS s INNER JOIN '.$this->db->prefix().'user AS u ON u.rowid = s.fk_user';
        $sql .= ' WHERE s.entity = '.$this->entity.' AND s.paye = 0 AND s.amount > 0';
        $sql .= $periodFilter.' ORDER BY COALESCE(s.dateep, s.datesp, s.datep) DESC, s.rowid DESC'.$this->db->plimit(150, 0);
        $resql = $this->db->query($sql);
        if (!$resql) return $rows;

        $bankText = BankSyncNameMatcher::normalizeText((string) $transaction->counterparty_name.' '.(string) $transaction->reference);
        $salaryMarker = $this->hasAnyToken($bankText, array('munkaber', 'berfizetes', 'salary', 'wage', 'payroll'));
        $amount = abs((float) $transaction->amount);
        while ($obj = $this->db->fetch_object($resql)) {
            $remaining = max(0, (float) $obj->amount - (float) $obj->paid_amount);
            if ($remaining <= 0.00001) continue;
            $remaining = $this->unreservedAmount(BankSyncMatchManager::TARGET_SALARY, (int) $obj->rowid, $remaining);
            $score = 0; $reasons = array(); $reasonCodes = array();
            if ($this->moneyEquals($amount, $remaining)) { $score += 45; $reasons[] = 'Exact amount'; $reasonCodes[] = 'amount'; }
            elseif ($remaining > 0 && $amount > 0 && abs($amount - $remaining) / max($amount, $remaining) <= 0.02) { $score += 20; $reasons[] = 'Amount within 2%'; $reasonCodes[] = 'amount_near'; }
            if ($salaryMarker) { $score += 25; $reasons[] = 'Salary marker in bank text'; $reasonCodes[] = 'salary_marker'; }
            $employee = trim((string) $obj->lastname.' '.(string) $obj->firstname);
            $nameScore = BankSyncNameMatcher::strength((string) $transaction->counterparty_name, $employee);
            if ($nameScore >= 2) { $score += 30; $reasons[] = 'Employee name'; $reasonCodes[] = 'employee'; }
            elseif ($nameScore === 1) { $score += 15; $reasons[] = 'Similar employee name'; $reasonCodes[] = 'employee_similar'; }
            $periodStart = (string) $obj->datesp;
            $periodEnd = (string) $obj->dateep;
            $periodDate = trim($periodEnd) !== '' ? $periodEnd : (trim($periodStart) !== '' ? $periodStart : (string) $obj->datep);
            $days = $this->dayDistance((string) $transaction->booking_date, $periodDate);
            if ($days !== null && $days <= 10) { $score += 20; $reasons[] = 'Salary period close to bank date'; $reasonCodes[] = 'salary_period'; }
            elseif ($days !== null && $days <= 31) { $score += 10; $reasons[] = 'Salary period near bank date'; $reasonCodes[] = 'date'; }
            elseif ($days !== null && $days <= 62) { $score += 5; $reasons[] = 'Salary period within 62 days'; $reasonCodes[] = 'date_near'; }
            $score = min(100, $score);
            if ($score < 45) continue;
            $rows[] = array(
                'target_type' => BankSyncMatchManager::TARGET_SALARY,
                'target_id' => (int) $obj->rowid,
                'ref' => trim((string) $obj->ref) !== '' ? (string) $obj->ref : '#'.(int) $obj->rowid,
                'label' => $employee,
                'date' => $this->salaryPeriodLabel($periodStart, $periodEnd, (string) $obj->datep),
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'remaining_amount' => $this->decimalString($remaining),
                'allocated_amount' => $this->decimalString(min($amount, $remaining)),
                'confidence' => $score,
                'reasons' => $reasons,
                'reason_codes' => $reasonCodes,
                'date_distance' => $days === null ? PHP_INT_MAX : $days,
                'amount_distance' => abs($amount - $remaining),
                'url' => '/salaries/card.php?id='.(int) $obj->rowid,
            );
        }
        $this->db->free($resql);
        return $rows;
    }

    /**
     * @param object $transaction
     * @param array<int,object> $taxMappings Empty means heuristic mode; otherwise all
     *        configured contribution types for the exact destination bank account.
     * @return array<int,array<string,mixed>>
     */
    private function findSocialContributions($transaction, array $taxMappings = array())
    {
        $rows = array();
        $dateFilter = $this->dateFilter('c.date_ech', (string) $transaction->booking_date, 180, 90);
        $sql = 'SELECT c.rowid, c.ref, c.date_ech, c.libelle, c.amount, c.periode, c.fk_type,';
        $sql .= ' ct.libelle AS type_label, ct.code AS type_code,';
        $sql .= ' COALESCE((SELECT SUM(pc.amount) FROM '.$this->db->prefix().'paiementcharge AS pc WHERE pc.fk_charge = c.rowid), 0) AS paid_amount';
        $sql .= ' FROM '.$this->db->prefix().'chargesociales AS c LEFT JOIN '.$this->db->prefix().'c_chargesociales AS ct ON ct.id = c.fk_type';
        $sql .= ' WHERE c.entity = '.$this->entity.' AND c.paye = 0 AND c.amount > 0';

        $mappedTypeIds = array();
        $mappedTypeLabels = array();
        if (!empty($taxMappings)) {
            foreach ($taxMappings as $mapping) {
                $id = (int) $mapping->fk_charge_type;
                if ($id > 0) $mappedTypeIds[$id] = $id;
                $label = trim((string) $mapping->type_label);
                if ($label !== '') $mappedTypeLabels[$label] = $label;
            }
            if (!empty($mappedTypeIds)) $sql .= ' AND c.fk_type IN ('.implode(',', $mappedTypeIds).')';
        }
        $sql .= $dateFilter.' ORDER BY c.periode DESC, c.date_ech DESC, c.rowid DESC'.$this->db->plimit(250, 0);
        $resql = $this->db->query($sql);
        if (!$resql) return $rows;

        $bankText = BankSyncNameMatcher::normalizeText((string) $transaction->counterparty_name.' '.(string) $transaction->reference);
        $taxMarker = $this->hasAnyToken($bankText, array('nav', 'ado', 'jarulek', 'szocho', 'szja', 'tb', 'social', 'tax'));
        $amount = abs((float) $transaction->amount);
        $open = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $remaining = max(0, (float) $obj->amount - (float) $obj->paid_amount);
            if ($remaining <= 0.00001) continue;
            $remaining = $this->unreservedAmount(BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION, (int) $obj->rowid, $remaining);
            $obj->_remaining = $remaining;
            $open[] = $obj;
        }
        $this->db->free($resql);

        if (!empty($taxMappings)) {
            $groups = array();
            $accountKey = BankSyncTaxAccountManager::normalizeAccount((string) $transaction->counterparty_account);
            foreach ($open as $obj) {
                $period = trim((string) $obj->periode);
                if ($period === '') $period = trim((string) $obj->date_ech);
                $groupKey = 'tax:'.$accountKey.':'.$period;
                if (!isset($groups[$groupKey])) {
                    $groups[$groupKey] = array('period' => $period, 'total' => 0.0, 'items' => array(), 'due_date' => (string) $obj->date_ech);
                }
                $groups[$groupKey]['total'] += (float) $obj->_remaining;
                $groups[$groupKey]['items'][] = $obj;
                if ((string) $obj->date_ech > (string) $groups[$groupKey]['due_date']) $groups[$groupKey]['due_date'] = (string) $obj->date_ech;
            }

            $exactGroupKeys = array();
            foreach ($groups as $groupKey => $group) if ($this->moneyEquals($amount, (float) $group['total'])) $exactGroupKeys[] = $groupKey;
            $uniqueExactGroup = count($exactGroupKeys) === 1 ? (string) $exactGroupKeys[0] : '';
            $typeSummary = implode(' + ', array_values($mappedTypeLabels));

            foreach ($groups as $groupKey => $group) {
                $groupTotal = (float) $group['total'];
                $exactGroup = $this->moneyEquals($amount, $groupTotal);
                $days = $this->dayDistance((string) $transaction->booking_date, (string) $group['due_date']);
                foreach ($group['items'] as $obj) {
                    $score = 50;
                    $reasons = array('Configured destination bank account');
                    $reasonCodes = array('tax_account');
                    if ($exactGroup) { $score += 35; $reasons[] = 'Exact grouped open balance'; $reasonCodes[] = 'amount_group'; }
                    if ($taxMarker) { $score += 5; $reasons[] = 'Tax/social contribution marker'; $reasonCodes[] = 'tax_marker'; }
                    if ($days !== null && $days <= 45) { $score += 10; $reasons[] = 'Contribution period/due date close to bank date'; $reasonCodes[] = 'tax_period'; }
                    elseif ($days !== null && $days <= 90) { $score += 5; $reasons[] = 'Contribution period/due date within 90 days'; $reasonCodes[] = 'date_near'; }
                    $score = min(100, $score);
                    $label = trim((string) $obj->libelle);
                    if (trim((string) $obj->type_label) !== '') $label .= ($label !== '' ? ' — ' : '').(string) $obj->type_label;
                    $rows[] = array(
                        'target_type' => BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION,
                        'target_id' => (int) $obj->rowid,
                        'ref' => trim((string) $obj->ref) !== '' ? (string) $obj->ref : '#'.(int) $obj->rowid,
                        'label' => $label,
                        'date' => (string) $group['period'],
                        'remaining_amount' => $this->decimalString((float) $obj->_remaining),
                        'allocated_amount' => $this->decimalString((float) $obj->_remaining),
                        'confidence' => $score,
                        'reasons' => $reasons,
                        'reason_codes' => $reasonCodes,
                        'date_distance' => $days === null ? PHP_INT_MAX : $days,
                        'amount_distance' => abs($amount - $groupTotal),
                        'url' => '/compta/sociales/card.php?id='.(int) $obj->rowid,
                        'group_key' => $groupKey,
                        'group_label' => $typeSummary.($typeSummary !== '' ? ' — ' : '').(string) $group['period'],
                        'group_total' => $this->decimalString($groupTotal),
                        'group_count' => count($group['items']),
                        'auto_confirm_group' => ($uniqueExactGroup !== '' && $groupKey === $uniqueExactGroup && ($days === null || $days <= 90)),
                    );
                }
            }
            return $rows;
        }

        foreach ($open as $obj) {
            $remaining = (float) $obj->_remaining;
            $score = 0; $reasons = array(); $reasonCodes = array();
            if ($this->moneyEquals($amount, $remaining)) { $score += 45; $reasons[] = 'Exact amount'; $reasonCodes[] = 'amount'; }
            if ($taxMarker) { $score += 20; $reasons[] = 'Tax/social contribution marker'; $reasonCodes[] = 'tax_marker'; }
            $targetText = BankSyncNameMatcher::normalizeText((string) $obj->libelle.' '.(string) $obj->type_label.' '.(string) $obj->type_code);
            $overlap = $this->tokenOverlap($bankText, $targetText);
            if ($overlap >= 2) { $score += 25; $reasons[] = 'Matching tax/contribution terms'; $reasonCodes[] = 'label'; }
            elseif ($overlap === 1) { $score += 12; $reasons[] = 'One matching tax/contribution term'; $reasonCodes[] = 'label_partial'; }
            $days = $this->dayDistance((string) $transaction->booking_date, (string) $obj->date_ech);
            if ($days !== null && $days <= 31) { $score += 10; $reasons[] = 'Due date proximity'; $reasonCodes[] = 'date'; }
            elseif ($days !== null && $days <= 90) { $score += 5; $reasons[] = 'Due date within 90 days'; $reasonCodes[] = 'date_near'; }
            $score = min(100, $score);
            if ($score < 50) continue;
            $label = trim((string) $obj->libelle);
            if (trim((string) $obj->type_label) !== '') $label .= ($label !== '' ? ' — ' : '').(string) $obj->type_label;
            $rows[] = array(
                'target_type' => BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION,
                'target_id' => (int) $obj->rowid,
                'ref' => trim((string) $obj->ref) !== '' ? (string) $obj->ref : '#'.(int) $obj->rowid,
                'label' => $label,
                'date' => (string) $obj->date_ech,
                'remaining_amount' => $this->decimalString($remaining),
                'allocated_amount' => $this->decimalString(min($amount, $remaining)),
                'confidence' => $score,
                'reasons' => $reasons,
                'reason_codes' => $reasonCodes,
                'date_distance' => $days === null ? PHP_INT_MAX : $days,
                'amount_distance' => abs($amount - $remaining),
                'url' => '/compta/sociales/card.php?id='.(int) $obj->rowid,
            );
        }
        return $rows;
    }

    /** @return array<int,array<string,mixed>> */
    private function findVatDeclarations($transaction, $mapped)
    {
        $rows = array();
        $dateFilter = $this->dateFilter('v.datev', (string) $transaction->booking_date, 365, 90);
        $sql = 'SELECT v.rowid, v.datev, v.amount, v.label,';
        $sql .= ' COALESCE((SELECT SUM(pv.amount) FROM '.$this->db->prefix().'payment_vat AS pv WHERE pv.fk_tva = v.rowid), 0) AS paid_amount';
        $sql .= ' FROM '.$this->db->prefix().'tva AS v';
        $sql .= ' WHERE v.entity = '.$this->entity.' AND v.paye = 0 AND v.amount > 0';
        $sql .= $dateFilter.' ORDER BY v.datev DESC, v.rowid DESC'.$this->db->plimit(120, 0);
        $resql = $this->db->query($sql);
        if (!$resql) return $rows;

        $bankText = BankSyncNameMatcher::normalizeText((string) $transaction->counterparty_name.' '.(string) $transaction->reference);
        $vatMarker = $this->hasAnyToken($bankText, array('afa', 'vat'));
        if (!$mapped && !$vatMarker) {
            $this->db->free($resql);
            return $rows;
        }

        $amount = abs((float) $transaction->amount);
        $open = array();
        $exactIds = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $remaining = max(0, (float) $obj->amount - (float) $obj->paid_amount);
            if ($remaining <= 0.00001) continue;
            $remaining = $this->unreservedAmount(BankSyncMatchManager::TARGET_VAT, (int) $obj->rowid, $remaining);
            $obj->_remaining = $remaining;
            $open[] = $obj;
            if ($this->moneyEquals($amount, $remaining)) $exactIds[] = (int) $obj->rowid;
        }
        $this->db->free($resql);
        $uniqueExactId = count($exactIds) === 1 ? (int) $exactIds[0] : 0;
        $accountKey = BankSyncVatAccountManager::normalizeAccount((string) $transaction->counterparty_account);

        foreach ($open as $obj) {
            $remaining = (float) $obj->_remaining;
            $exact = $this->moneyEquals($amount, $remaining);
            $days = $this->dayDistance((string) $transaction->booking_date, (string) $obj->datev);
            $score = 0; $reasons = array(); $reasonCodes = array();
            if ($mapped) {
                $score += 55; $reasons[] = 'Configured VAT destination bank account'; $reasonCodes[] = 'vat_account';
                if ($exact) { $score += 35; $reasons[] = 'Exact VAT open balance'; $reasonCodes[] = 'amount'; }
                if ($vatMarker) { $score += 5; $reasons[] = 'VAT marker in bank text'; $reasonCodes[] = 'vat_marker'; }
                if ($days !== null && $days <= 45) { $score += 10; $reasons[] = 'VAT period close to bank date'; $reasonCodes[] = 'vat_period'; }
                elseif ($days !== null && $days <= 90) { $score += 5; $reasons[] = 'VAT period within 90 days'; $reasonCodes[] = 'date_near'; }
            } else {
                if ($exact) { $score += 45; $reasons[] = 'Exact amount'; $reasonCodes[] = 'amount'; }
                if ($vatMarker) { $score += 35; $reasons[] = 'VAT marker in bank text'; $reasonCodes[] = 'vat_marker'; }
                if ($days !== null && $days <= 45) { $score += 15; $reasons[] = 'VAT period close to bank date'; $reasonCodes[] = 'vat_period'; }
                elseif ($days !== null && $days <= 120) { $score += 5; $reasons[] = 'VAT period within 120 days'; $reasonCodes[] = 'date_near'; }
            }
            $score = min(100, $score);
            if ($score < 50) continue;
            $groupKey = 'vat:'.$accountKey.':'.(int) $obj->rowid;
            $rows[] = array(
                'target_type' => BankSyncMatchManager::TARGET_VAT,
                'target_id' => (int) $obj->rowid,
                'ref' => '#'.(int) $obj->rowid,
                'label' => trim((string) $obj->label) !== '' ? (string) $obj->label : 'VAT',
                'date' => (string) $obj->datev,
                'remaining_amount' => $this->decimalString($remaining),
                'allocated_amount' => $this->decimalString(min($amount, $remaining)),
                'confidence' => $score,
                'reasons' => $reasons,
                'reason_codes' => $reasonCodes,
                'date_distance' => $days === null ? PHP_INT_MAX : $days,
                'amount_distance' => abs($amount - $remaining),
                'url' => '/compta/tva/card.php?id='.(int) $obj->rowid,
                'group_key' => $groupKey,
                'group_label' => 'VAT — '.(string) $obj->datev,
                'group_total' => $this->decimalString($remaining),
                'group_count' => 1,
                'auto_confirm_group' => ($mapped && $uniqueExactId > 0 && (int) $obj->rowid === $uniqueExactId && ($days === null || $days <= 90)),
            );
        }
        return $rows;
    }

    /**
     * What a person decided about the same bank counterparty before: the merchant text (VASUDVAR)
     * is often a brand that has nothing in common with the name of the invoicing company.
     *
     * @return int 0 = nothing, 1 = one match, or several partners behind the name, 2 = at least two
     *             matches and all of them with this partner
     */
    private function partnerHistoryStrength($transaction, $targetType, $partnerId)
    {
        if (!isset($this->partnerHistory[$targetType])) $this->loadPartnerHistory($targetType);
        $strength = 0;
        foreach ($this->counterpartyKeys($transaction) as $key) {
            if (empty($this->partnerHistory[$targetType][$key])) continue;
            $partners = $this->earlierPartners($transaction, $targetType, $key);
            if (!isset($partners[$partnerId])) continue;
            $strength = max($strength, count($partners) === 1 && $partners[$partnerId] >= 2 ? 2 : 1);
        }
        return $strength;
    }

    /** @return array<int,int> Number of other transactions with this key, by the partner they were confirmed for */
    private function earlierPartners($transaction, $targetType, $key)
    {
        $partners = array();
        foreach ($this->partnerHistory[$targetType][$key] as $id => $transactionIds) {
            unset($transactionIds[(int) $transaction->rowid]);
            if ($transactionIds) $partners[$id] = count($transactionIds);
        }
        return $partners;
    }

    private function loadPartnerHistory($targetType)
    {
        $this->partnerHistory[$targetType] = array();
        $table = $targetType === BankSyncMatchManager::TARGET_CUSTOMER_INVOICE ? 'facture' : 'facture_fourn';
        $sql = 'SELECT t.rowid, t.counterparty_name, t.counterparty_account, t.bank_event_type, f.fk_soc FROM '.$this->db->prefix().'banksync_match AS m';
        $sql .= ' INNER JOIN '.$this->db->prefix().'banksync_transaction AS t ON t.rowid = m.fk_transaction AND t.entity = m.entity';
        $sql .= ' INNER JOIN '.$this->db->prefix().$table.' AS f ON f.rowid = m.target_id';
        $sql .= ' WHERE m.entity = '.$this->entity." AND m.target_type = '".$this->db->escape($targetType)."' AND m.status IN ('confirmed', 'posted')";
        $sql .= " AND COALESCE(m.match_method, '') NOT LIKE '".$this->db->escape(BankSyncMatchManager::METHOD_LEARNED)."%'";
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        while ($obj = $this->db->fetch_object($resql)) {
            foreach ($this->counterpartyKeys($obj) as $key) $this->partnerHistory[$targetType][$key][(int) $obj->fk_soc][(int) $obj->rowid] = true;
        }
        $this->db->free($resql);
    }

    /** @return array<int,string> */
    private function counterpartyKeys($transaction)
    {
        $keys = array();
        $isCard = (string) $transaction->bank_event_type === 'card';
        $name = (string) $transaction->counterparty_name;
        if ($isCard) {
            $name = BankSyncNameMatcher::merchantName($name);
            // Every shop of a chain has its own number, but usually the same company behind it.
            $chain = str_replace(' ', '', BankSyncNameMatcher::chainName($name));
            if (strlen($chain) >= 3) $keys[] = 'chain:'.$chain;
        }
        $name = str_replace(' ', '', BankSyncNameMatcher::normalizeCompanyName($name));
        if (strlen($name) >= 3) $keys[] = 'name:'.$name;
        // Card rows carry a card identifier in the account field.
        $account = $isCard ? '' : $this->normalizeAccount((string) $transaction->counterparty_account);
        if ($account !== '') $keys[] = 'account:'.$account;
        return $keys;
    }

    private function partnerAccountMatches($partnerId, $bankAccount)
    {
        $partnerId = (int) $partnerId;
        if ($partnerId <= 0) return false;
        if (!isset($this->partnerAccounts[$partnerId])) {
            $this->partnerAccounts[$partnerId] = array();
            $sql = 'SELECT number, iban_prefix, code_banque, code_guichet, cle_rib FROM '.$this->db->prefix().'societe_rib';
            $sql .= ' WHERE fk_soc = '.$partnerId.' AND entity = '.$this->entity." AND type = 'ban' AND status = 1";
            $resql = $this->db->query($sql);
            if ($resql) {
                while ($obj = $this->db->fetch_object($resql)) {
                    $values = array((string) $obj->number, (string) $obj->iban_prefix, (string) $obj->code_banque.(string) $obj->code_guichet.(string) $obj->number.(string) $obj->cle_rib);
                    foreach ($values as $value) {
                        $normalized = $this->normalizeAccount($value);
                        if ($normalized !== '') $this->partnerAccounts[$partnerId][$normalized] = $normalized;
                    }
                }
                $this->db->free($resql);
            }
        }
        $needle = $this->normalizeAccount($bankAccount);
        return $needle !== '' && isset($this->partnerAccounts[$partnerId][$needle]);
    }

    private function referenceStrength($bankReference, array $refs)
    {
        $bank = $this->normalizeReference($bankReference);
        if ($bank === '') return 0;
        foreach ($refs as $ref) {
            $candidate = $this->normalizeReference((string) $ref);
            // Without a digit it is a word, which any bank reference may hold.
            if (strlen($candidate) < 4 || !preg_match('/\d/', $candidate)) continue;
            if ($bank === $candidate || strpos($bank, $candidate) !== false) return 2;
            if (strlen($candidate) >= 6) {
                $tail = substr($candidate, -6);
                if ($tail !== '' && strpos($bank, $tail) !== false) return 1;
            }
        }
        return 0;
    }

    private function tokenOverlap($a, $b)
    {
        $stop = array('nav' => true, 'kft' => true, 'bt' => true, 'zrt' => true, 'ado' => true, 'tax' => true);
        $ta = array_filter(explode(' ', $a), function ($v) use ($stop) { return strlen($v) >= 2 && !isset($stop[$v]); });
        $tb = array_filter(explode(' ', $b), function ($v) use ($stop) { return strlen($v) >= 2 && !isset($stop[$v]); });
        if (empty($ta) || empty($tb)) return 0;
        return count(array_intersect(array_unique($ta), array_unique($tb)));
    }

    private function hasAnyToken($normalizedText, array $tokens)
    {
        $parts = array_flip(array_filter(explode(' ', trim((string) $normalizedText)), 'strlen'));
        foreach ($tokens as $token) if (isset($parts[$token])) return true;
        return false;
    }

    private function dateFilter($field, $bookingDate, $daysBack, $daysForward)
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bookingDate)) return '';
        $date = $this->db->escape($bookingDate);
        return " AND {$field} BETWEEN DATE_SUB('{$date}', INTERVAL ".((int) $daysBack)." DAY) AND DATE_ADD('{$date}', INTERVAL ".((int) $daysForward)." DAY)";
    }

    private function dayDistance($dateA, $dateB)
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $dateA) || !preg_match('/^\d{4}-\d{2}-\d{2}/', $dateB)) return null;
        $a = strtotime(substr($dateA, 0, 10));
        $b = strtotime(substr($dateB, 0, 10));
        if ($a === false || $b === false) return null;
        return (int) floor(abs($a - $b) / 86400);
    }

    private function salaryPeriodLabel($start, $end, $fallback = '')
    {
        $start = trim((string) $start);
        $end = trim((string) $end);
        if ($start !== '' && $end !== '') return $start.' – '.$end;
        if ($start !== '') return $start;
        if ($end !== '') return $end;
        return trim((string) $fallback);
    }

    /** Half a forint; other currencies have cents. */
    private static function exactTolerance($currency)
    {
        return strtoupper(trim((string) $currency)) === 'HUF' ? 0.5 : 0.005;
    }

    private function moneyEquals($a, $b, $currency = 'HUF')
    {
        return abs((float) $a - (float) $b) <= self::exactTolerance($currency) + 0.00001;
    }

    private function decimalString($value)
    {
        return number_format((float) $value, 8, '.', '');
    }

    private function normalizeReference($value)
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(BankSyncNameMatcher::ascii((string) $value)));
    }

    private function normalizeAccount($value)
    {
        return BankSyncAccountNumber::canonical($value);
    }
}

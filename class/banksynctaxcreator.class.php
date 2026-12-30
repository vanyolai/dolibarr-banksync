<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/banksynccandidatematcher.class.php';

/**
 * Creates the social contribution or VAT declaration that a bank payment settles, for payments
 * whose declaration was never entered in Dolibarr. The bank amount becomes the declared amount.
 */
class BankSyncTaxCreator
{
    const METHOD = 'manual:created-from-bank';
    /** Choice value of a VAT declaration; contributions use the id of their type. */
    const TYPE_VAT = 'vat';

    /** @var DoliDB */
    private $db;
    /** @var int */
    private $entity;
    /** @var BankSyncCandidateMatcher */
    private $matcher;
    /** @var BankSyncMatchManager */
    private $matches;
    /** @var BankSyncTaxAccountManager */
    private $taxAccounts;
    /** @var BankSyncVatAccountManager */
    private $vatAccounts;
    /** @var array<int,object>|null */
    private $types = null;
    /** @var array<string,string>|null Normalized partner name => choice of an earlier match */
    private $earlier = null;
    /** @var array<string,string>|null Normalized partner name => the one bank account seen with it */
    private $accounts = null;

    public function __construct($db, $entity)
    {
        $this->db = $db;
        $this->entity = (int) $entity;
        $this->matcher = new BankSyncCandidateMatcher($db, $this->entity);
        $this->matches = new BankSyncMatchManager($db, $this->entity);
        $this->taxAccounts = new BankSyncTaxAccountManager($db, $this->entity);
        $this->vatAccounts = new BankSyncVatAccountManager($db, $this->entity);
    }

    /** Dolibarr's own right for entering contributions and VAT, and the one for approving matches. */
    public static function canCreate($user)
    {
        return $user->hasRight('banksync', 'import') && $user->hasRight('tax', 'charges', 'creer') && isModEnabled('tax');
    }

    /** @return string Empty when a declaration may be created for it, otherwise a language key */
    public static function whyNot($transaction)
    {
        global $conf;
        if ((float) $transaction->amount >= 0 || !in_array((string) $transaction->bank_event_type, array('transfer', 'other'), true)) return 'BankSyncTaxNotOutgoing';
        if ((string) $transaction->status !== 'new' || (int) $transaction->fk_bank > 0) return 'BankSyncTaxNotOpen';
        if ((string) $transaction->currency !== (string) $conf->currency) return 'BankSyncTaxForeignCurrency';
        return '';
    }

    /** @return array<string,string> Choice value => label */
    public function choices($vatLabel)
    {
        $choices = array(self::TYPE_VAT => $vatLabel);
        foreach ($this->types() as $id => $type) $choices[(string) $id] = (string) $type->libelle;
        return $choices;
    }

    /**
     * @param int[] $ids
     * @return array{ready:array<int,array<string,mixed>>,skipped:array<int,array<string,mixed>>}
     */
    public function plan(array $ids)
    {
        $plan = array('ready' => array(), 'skipped' => array());
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $transaction = $this->matcher->fetchTransaction($id);
            if (!$transaction) continue;
            $reason = self::whyNot($transaction);
            if ($reason !== '') {
                $plan['skipped'][$id] = array('transaction' => $transaction, 'reason' => $reason);
                continue;
            }
            $plan['ready'][$id] = array('transaction' => $transaction, 'choice' => $this->suggestChoice($transaction), 'period' => self::suggestPeriod((string) $transaction->booking_date));
        }
        return $plan;
    }

    /** Taxes are paid after the month they are for: the last day of the month before the payment. */
    public static function suggestPeriod($bookingDate)
    {
        return date('Y-m-d', strtotime(substr((string) $bookingDate, 0, 7).'-01 -1 day'));
    }

    /** @return string A choice value, or empty when nothing points at a single one */
    public function suggestChoice($transaction)
    {
        $name = BankSyncNameMatcher::normalizeText((string) $transaction->counterparty_name);
        $account = trim((string) $transaction->counterparty_account);
        // Some banks do not export the account number; another bank may know it for the same name.
        if ($account === '') $account = $this->accountOf($name);
        if ($account !== '') {
            $ids = array();
            foreach ($this->taxAccounts->getMappingsByAccount($account) as $mapping) $ids[(int) $mapping->fk_charge_type] = true;
            $isVat = (bool) $this->vatAccounts->findByAccount($account);
            if ($isVat && empty($ids)) return self::TYPE_VAT;
            if (!$isVat && count($ids) === 1 && isset($this->types()[key($ids)])) return (string) key($ids);
        }
        $earlier = $this->earlierChoices();
        if (isset($earlier[$name])) return $earlier[$name];
        $names = array();
        foreach ($this->types() as $id => $type) $names[$id] = (string) $type->libelle.' '.(string) $type->code;
        return self::choiceByWords($name.' '.(string) $transaction->reference, $names);
    }

    /**
     * The one type that shares the most words with the bank text.
     *
     * @param array<int,string> $names Type id => name
     */
    public static function choiceByWords($bankText, array $names)
    {
        $words = self::words($bankText);
        if (isset($words['afa']) || isset($words['vat'])) return self::TYPE_VAT;
        $best = array();
        $most = 0;
        foreach ($names as $id => $name) {
            $common = count(array_intersect_key($words, self::words($name)));
            if ($common === 0 || $common < $most) continue;
            if ($common > $most) $best = array();
            $most = $common;
            $best[] = (string) $id;
        }
        return count($best) === 1 ? $best[0] : '';
    }

    /**
     * Creates the declaration and approves its match with the payment, or does neither.
     *
     * @param string $choice TYPE_VAT or the id of a contribution type
     * @param string $period Last day of the period, YYYY-MM-DD
     */
    public function create($transactionId, $choice, $period, $vatLabel, $user)
    {
        if (!self::canCreate($user)) throw new RuntimeException('BankSyncTaxNoPermission');
        $isVat = (string) $choice === self::TYPE_VAT;
        if (!$isVat && !isset($this->types()[(int) $choice])) throw new RuntimeException('BankSyncTaxTypeMissing');
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $period, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) throw new RuntimeException('BankSyncTaxPeriodMissing');

        $this->db->begin();
        try {
            // Locked, so that a double click cannot create the declaration twice.
            $lock = $this->db->query('SELECT rowid FROM '.$this->db->prefix().'banksync_transaction WHERE rowid = '.((int) $transactionId).' AND entity = '.$this->entity.' FOR UPDATE');
            if (!$lock) throw new RuntimeException($this->db->lasterror());
            $this->db->free($lock);
            $transaction = $this->matcher->fetchTransaction($transactionId);
            if (!$transaction) throw new RuntimeException('BankSyncTaxNotOpen');
            $reason = self::whyNot($transaction);
            if ($reason === '') $reason = $this->findExisting($transaction, $choice, $period);
            if ($reason !== '') throw new RuntimeException($reason);

            $amount = abs((float) $transaction->amount);
            if ($isVat) {
                require_once DOL_DOCUMENT_ROOT.'/compta/tva/class/tva.class.php';
                $object = new Tva($this->db);
                $object->datep = $this->db->jdate((string) $transaction->booking_date);
                $object->datev = $this->db->jdate($period);
                $object->label = $vatLabel;
            } else {
                require_once DOL_DOCUMENT_ROOT.'/compta/sociales/class/chargesociales.class.php';
                $object = new ChargeSociales($this->db);
                $object->type = (int) $choice;
                $object->label = (string) $this->types()[(int) $choice]->libelle;
                $object->date_ech = $this->db->jdate((string) $transaction->booking_date);
                $object->period = $this->db->jdate($period);
                $object->periode = $object->period;
            }
            $object->amount = $amount;
            $id = $object->create($user);
            if ($id <= 0) throw new RuntimeException($object->error !== '' ? (string) $object->error : 'BankSyncTaxCreateFailed');

            $this->matches->clearSuggested($transactionId);
            $this->matches->upsert($transactionId, $isVat ? BankSyncMatchManager::TARGET_VAT : BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION, $id, price2num($amount), 100, self::METHOD, 'confirmed', $user->id);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        return (int) $id;
    }

    /**
     * A declaration of the same kind and amount that is for the same month, or that is still
     * unpaid and close enough to be the one this payment settles.
     *
     * @return string Empty when there is none, otherwise a language key
     */
    public function findExisting($transaction, $choice, $period)
    {
        $isVat = (string) $choice === self::TYPE_VAT;
        $table = $isVat ? 'tva' : 'chargesociales';
        $periodField = $isVat ? 'o.datev' : 'o.periode';
        $dateField = $isVat ? 'o.datev' : 'o.date_ech';
        $targetType = $isVat ? BankSyncMatchManager::TARGET_VAT : BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION;
        $month = substr((string) $period, 0, 7).'-01';
        $day = "'".$this->db->escape(substr((string) $transaction->booking_date, 0, 10))."'";
        $sql = 'SELECT MAX(CASE WHEN '.$periodField." >= '".$this->db->escape($month)."' AND ".$periodField." < DATE_ADD('".$this->db->escape($month)."', INTERVAL 1 MONTH) THEN 1 ELSE 0 END) AS same_month, COUNT(*) AS nb";
        $sql .= ' FROM '.$this->db->prefix().$table.' AS o WHERE o.entity = '.$this->entity;
        if (!$isVat) $sql .= ' AND o.fk_type = '.((int) $choice);
        $sql .= ' AND ABS(o.amount - '.abs((float) $transaction->amount).') <= 1';
        $sql .= ' AND (('.$periodField." >= '".$this->db->escape($month)."' AND ".$periodField." < DATE_ADD('".$this->db->escape($month)."', INTERVAL 1 MONTH))";
        $sql .= ' OR (o.paye = 0 AND '.$dateField.' BETWEEN DATE_SUB('.$day.', INTERVAL 180 DAY) AND DATE_ADD('.$day.', INTERVAL 90 DAY)';
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM '.$this->db->prefix()."banksync_match AS m WHERE m.entity = o.entity AND m.target_type = '".$this->db->escape($targetType)."' AND m.target_id = o.rowid AND m.status IN ('confirmed', 'posted'))))";
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$obj || (int) $obj->nb === 0) return '';
        return (int) $obj->same_month === 1 ? 'BankSyncTaxExistsForPeriod' : 'BankSyncTaxExistsUnpaid';
    }

    /** @return array<string,bool> */
    private static function words($text)
    {
        // The authority itself, and words that most of the types share, tell nothing apart.
        $common = array('nav' => 1, 'ado' => 1, 'adoja' => 1, 'jarulek' => 1, 'es' => 1, 'a' => 1, 'az' => 1, 'tax' => 1);
        $words = array();
        foreach (explode(' ', BankSyncNameMatcher::normalizeText($text)) as $word) if (strlen($word) >= 2 && !isset($common[$word]) && !ctype_digit($word)) $words[$word] = true;
        return $words;
    }

    /** @return array<int,object> */
    private function types()
    {
        if ($this->types === null) {
            global $mysoc;
            $this->types = array();
            // The types of the company's country, as Dolibarr offers them, and any others already in use.
            $sql = 'SELECT c.id, c.code, c.libelle FROM '.$this->db->prefix().'c_chargesociales AS c WHERE c.active = 1';
            $sql .= ' AND (c.fk_pays = '.((int) $mysoc->country_id);
            $sql .= ' OR EXISTS (SELECT 1 FROM '.$this->db->prefix().'banksync_tax_account_map AS a WHERE a.entity = '.$this->entity.' AND a.fk_charge_type = c.id)';
            $sql .= ' OR EXISTS (SELECT 1 FROM '.$this->db->prefix().'chargesociales AS o WHERE o.entity = '.$this->entity.' AND o.fk_type = c.id))';
            $sql .= ' ORDER BY c.libelle';
            $resql = $this->db->query($sql);
            if (!$resql) throw new RuntimeException($this->db->lasterror());
            while ($type = $this->db->fetch_object($resql)) $this->types[(int) $type->id] = $type;
            $this->db->free($resql);
        }
        return $this->types;
    }

    /** @return array<string,string> What payments to the same name were matched with before, the latest one */
    private function earlierChoices()
    {
        if ($this->earlier !== null) return $this->earlier;
        $this->earlier = array();
        $sql = 'SELECT t.counterparty_name, m.target_type, c.fk_type FROM '.$this->db->prefix().'banksync_match AS m';
        $sql .= ' INNER JOIN '.$this->db->prefix().'banksync_transaction AS t ON t.rowid = m.fk_transaction';
        $sql .= ' LEFT JOIN '.$this->db->prefix()."chargesociales AS c ON c.rowid = m.target_id AND m.target_type = 'social_contribution'";
        $sql .= ' WHERE m.entity = '.$this->entity." AND m.status IN ('confirmed', 'posted') AND m.target_type IN ('social_contribution', 'vat')";
        $sql .= ' ORDER BY m.rowid';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        while ($obj = $this->db->fetch_object($resql)) {
            $name = BankSyncNameMatcher::normalizeText((string) $obj->counterparty_name);
            if ($name === '') continue;
            if ((string) $obj->target_type === BankSyncMatchManager::TARGET_VAT) $this->earlier[$name] = self::TYPE_VAT;
            elseif (isset($this->types()[(int) $obj->fk_type])) $this->earlier[$name] = (string) (int) $obj->fk_type;
        }
        $this->db->free($resql);
        return $this->earlier;
    }

    private function accountOf($name)
    {
        if ($this->accounts === null) {
            $seen = array();
            $sql = 'SELECT DISTINCT counterparty_name, counterparty_account FROM '.$this->db->prefix().'banksync_transaction';
            $sql .= ' WHERE entity = '.$this->entity." AND amount < 0 AND counterparty_account <> '' AND counterparty_name <> ''";
            $resql = $this->db->query($sql);
            if (!$resql) throw new RuntimeException($this->db->lasterror());
            while ($obj = $this->db->fetch_object($resql)) $seen[BankSyncNameMatcher::normalizeText((string) $obj->counterparty_name)][BankSyncAccountNumber::canonical((string) $obj->counterparty_account)] = (string) $obj->counterparty_account;
            $this->db->free($resql);
            $this->accounts = array();
            foreach ($seen as $key => $numbers) if (count($numbers) === 1) $this->accounts[$key] = reset($numbers);
        }
        return isset($this->accounts[$name]) ? $this->accounts[$name] : '';
    }
}

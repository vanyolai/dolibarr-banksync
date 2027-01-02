<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
require_once __DIR__.'/banksynccandidatematcher.class.php';

/**
 * One list of every bank movement: the staged transactions, and the lines of Dolibarr's own bank
 * accounts that no staged transaction stands for (cash, payments entered by hand). Reads only.
 */
class BankSyncTransactionList
{
    const TAB_TODO = 'todo';
    const TAB_DONE = 'done';
    const TAB_IGNORED = 'ignored';
    const TAB_ALL = 'all';

    /** Value of the account filter for transactions whose source account has no Dolibarr account yet. */
    const UNMAPPED = 'unmapped';

    /** A single suggestion from this score on may be assigned from the list. */
    const STRONG_CONFIDENCE = 80;

    /** @var DoliDB */
    private $db;
    /** @var int */
    private $entity;
    /** @var array<string,string> Result of banksyncNormalizeReturnFilters() */
    private $filters;
    /** @var bool */
    private $withNative;

    /** @param bool $withNative Whether the user may read Dolibarr's own bank lines */
    public function __construct($db, $entity, array $filters, $withNative)
    {
        $this->db = $db;
        $this->entity = (int) $entity;
        $this->filters = $filters;
        $this->withNative = (bool) $withNative;
    }

    /** @return array<string,string[]> Tab => the transaction statuses it shows; an empty list shows all. */
    public static function tabs()
    {
        return array(
            self::TAB_TODO => array('new', 'partially_matched', 'matched', 'error'),
            self::TAB_DONE => array('posted'),
            self::TAB_IGNORED => array('ignored'),
            self::TAB_ALL => array(),
        );
    }

    /** The tab that is open. A status picks its own tab, so that the two cannot contradict each other. */
    public static function tabOf(array $filters)
    {
        if (!empty($filters['filter_status'])) {
            foreach (self::tabs() as $tab => $statuses) if (in_array($filters['filter_status'], $statuses, true)) return $tab;
        }
        return isset($filters['filter_tab']) ? (string) $filters['filter_tab'] : self::TAB_TODO;
    }

    /**
     * What the filters select of the staged transactions, apart from the tab and the status:
     * the joins on t, with the match shown in the list as bm, and the condition.
     *
     * @return string[]
     */
    public function stagedFilter()
    {
        $filters = $this->filters;
        $prefix = $this->db->prefix();
        $where = array('t.entity = '.$this->entity);
        if (!empty($filters['filter_date_from'])) $where[] = "t.booking_date >= '".$this->db->escape($filters['filter_date_from'])."'";
        if (!empty($filters['filter_date_to'])) $where[] = "t.booking_date <= '".$this->db->escape($filters['filter_date_to'])."'";
        if (!empty($filters['filter_event_type'])) $where[] = "t.bank_event_type = '".$this->db->escape($filters['filter_event_type'])."'";
        if (!empty($filters['filter_direction'])) $where[] = $filters['filter_direction'] === 'debit' ? 't.amount < 0' : 't.amount > 0';
        if (!empty($filters['filter_bank'])) $where[] = $filters['filter_bank'] === self::UNMAPPED ? 'a.fk_bank_account IS NULL' : 'a.fk_bank_account = '.((int) $filters['filter_bank']);
        if (!empty($filters['filter_q'])) $where[] = $this->stagedSearch($filters['filter_q']);
        $join = ' LEFT JOIN '.$prefix.'banksync_account AS a ON a.rowid = t.fk_banksync_account';
        if (!empty($filters['filter_target'])) {
            $join .= ' LEFT JOIN '.$prefix.'banksync_match AS bm ON bm.rowid = (';
            $join .= ' SELECT bm2.rowid FROM '.$prefix.'banksync_match AS bm2';
            $join .= ' WHERE bm2.entity = t.entity AND bm2.fk_transaction = t.rowid';
            $join .= " AND bm2.status IN ('confirmed', 'posted', 'suggested')";
            $join .= " ORDER BY CASE bm2.status WHEN 'confirmed' THEN 0 WHEN 'posted' THEN 1 ELSE 2 END, bm2.confidence DESC, bm2.rowid ASC LIMIT 1)";
            $where[] = $this->targetCondition(banksyncTargetFilters()[$filters['filter_target']]);
        }
        return array($join, implode(' AND ', $where));
    }

    private function targetCondition(array $targets)
    {
        $quoted = "'".implode("','", array_map(array($this->db, 'escape'), $targets))."'";
        $shown = array("(COALESCE(t.bank_event_type, '') <> 'bank_fee' AND bm.target_type IN (".$quoted."))");
        if (in_array('bank_fee', $targets, true)) $shown[] = "t.bank_event_type = 'bank_fee'";
        if (in_array('vat', $targets, true)) {
            // Transfers to a configured tax account carry the tax label even before a match is found.
            $accounts = array();
            $rows = $this->fetchAll('SELECT DISTINCT t.counterparty_account FROM '.$this->db->prefix().'banksync_transaction AS t WHERE t.entity = '.$this->entity." AND t.amount < 0 AND t.bank_event_type IN ('transfer', 'other') AND t.counterparty_account <> ''");
            $matcher = new BankSyncCandidateMatcher($this->db, $this->entity);
            foreach ($rows as $row) {
                $probe = (object) array('amount' => -1, 'bank_event_type' => 'transfer', 'counterparty_account' => $row->counterparty_account);
                if ($matcher->mappedTarget($probe)) $accounts[] = "'".$this->db->escape($row->counterparty_account)."'";
            }
            if (!empty($accounts)) $shown[] = "(bm.rowid IS NULL AND t.amount < 0 AND t.bank_event_type IN ('transfer', 'other') AND t.counterparty_account IN (".implode(',', $accounts)."))";
        }
        return "t.status <> 'ignored' AND (".implode(' OR ', $shown).')';
    }

    /** One box finds the bank's text, the account number, the amount, and the documents behind the payment. */
    private function stagedSearch($query)
    {
        $prefix = $this->db->prefix();
        $live = " AND m.status IN ('confirmed', 'posted', 'suggested')";
        $any = array(natural_search(array('t.counterparty_name', 't.reference', 't.counterparty_account', 't.transaction_code', 't.external_transaction_id', 't.ignore_note'), $query, 0, 1));
        $any[] = 't.rowid IN (SELECT m.fk_transaction FROM '.$prefix.'banksync_match AS m INNER JOIN '.$prefix.'facture AS f ON f.rowid = m.target_id LEFT JOIN '.$prefix."societe AS s ON s.rowid = f.fk_soc WHERE m.target_type = 'customer_invoice'".$live.natural_search(array('f.ref', 'f.ref_client', 's.nom'), $query).')';
        $any[] = 't.rowid IN (SELECT m.fk_transaction FROM '.$prefix.'banksync_match AS m INNER JOIN '.$prefix.'facture_fourn AS f ON f.rowid = m.target_id LEFT JOIN '.$prefix."societe AS s ON s.rowid = f.fk_soc WHERE m.target_type = 'supplier_invoice'".$live.natural_search(array('f.ref', 'f.ref_supplier', 's.nom'), $query).')';
        $digits = preg_replace('/[\s-]+/', '', $query);
        // Account numbers are written with and without dashes.
        if (preg_match('/^[A-Za-z]{0,2}\d{8,}$/', $digits)) $any[] = "REPLACE(REPLACE(t.counterparty_account, '-', ''), ' ', '') LIKE '%".$this->db->escape($digits)."%'";
        $amount = self::amountCondition('t.amount', $query);
        if ($amount !== '') $any[] = $amount;
        return '('.implode(' OR ', $any).')';
    }

    private function nativeSearch($query)
    {
        $prefix = $this->db->prefix();
        $any = array(natural_search(array('b.label', 'b.num_chq', 'b.emetteur'), $query, 0, 1));
        $any[] = 'b.rowid IN (SELECT bu.fk_bank FROM '.$prefix."bank_url AS bu WHERE bu.type IN ('company', 'user')".natural_search('bu.label', $query).')';
        $any[] = 'b.rowid IN (SELECT p.fk_bank FROM '.$prefix.'paiement AS p INNER JOIN '.$prefix.'paiement_facture AS pf ON pf.fk_paiement = p.rowid INNER JOIN '.$prefix.'facture AS f ON f.rowid = pf.fk_facture WHERE p.fk_bank > 0'.natural_search(array('f.ref', 'f.ref_client'), $query).')';
        $any[] = 'b.rowid IN (SELECT p.fk_bank FROM '.$prefix.'paiementfourn AS p INNER JOIN '.$prefix.'paiementfourn_facturefourn AS pf ON pf.fk_paiementfourn = p.rowid INNER JOIN '.$prefix.'facture_fourn AS f ON f.rowid = pf.fk_facturefourn WHERE p.fk_bank > 0'.natural_search(array('f.ref', 'f.ref_supplier'), $query).')';
        $amount = self::amountCondition('b.amount', $query);
        if ($amount !== '') $any[] = $amount;
        return '('.implode(' OR ', $any).')';
    }

    /** The sign does not matter, and a whole number also finds amounts with a fraction. */
    private static function amountCondition($field, $query)
    {
        $text = trim(preg_replace('/\s*(Ft|HUF|EUR|€)\s*$/iu', '', $query));
        if (!preg_match('/^[+-]?\d[\d\s\x{a0}\x{202f}.,]*$/u', $text)) return '';
        $value = price2num(preg_replace('/[\s\x{a0}\x{202f}]+/u', '', $text));
        if (!is_numeric($value)) return '';
        $value = abs((float) $value);
        $sql = number_format($value, 2, '.', '');
        return $value == floor($value) ? 'FLOOR(ABS('.$field.')) = '.((int) $value) : 'ABS(ABS('.$field.') - '.$sql.') < 0.005';
    }

    /** Dolibarr's own lines fit no filter that only BankSync knows the answer to. */
    private function showsNative()
    {
        foreach (array('filter_event_type', 'filter_target', 'filter_status') as $key) if (!empty($this->filters[$key])) return false;
        return $this->withNative && (!isset($this->filters['filter_bank']) || $this->filters['filter_bank'] !== self::UNMAPPED);
    }

    /** Condition on b and ba for the bank lines that no staged transaction stands for. */
    private function nativeWhere()
    {
        $prefix = $this->db->prefix();
        $filters = $this->filters;
        $where = array('ba.entity IN ('.getEntity('bank_account').')');
        if (!empty($filters['filter_date_from'])) $where[] = "b.dateo >= '".$this->db->escape($filters['filter_date_from'])."'";
        if (!empty($filters['filter_date_to'])) $where[] = "b.dateo <= '".$this->db->escape($filters['filter_date_to'])."'";
        if (!empty($filters['filter_direction'])) $where[] = $filters['filter_direction'] === 'debit' ? 'b.amount < 0' : 'b.amount > 0';
        if (!empty($filters['filter_bank'])) $where[] = 'b.fk_account = '.((int) $filters['filter_bank']);
        if (!empty($filters['filter_q'])) $where[] = $this->nativeSearch($filters['filter_q']);
        $where[] = 'b.rowid NOT IN (SELECT p.fk_bank FROM '.$prefix."banksync_posting AS p WHERE p.fk_bank IS NOT NULL AND p.status = 'posted')";
        // A posting may have several lines on its own account. The line that a transfer put on the other
        // account is not among them: it waits for the statement of that account.
        $items = 'SELECT i.fk_bank FROM '.$prefix.'banksync_posting_item AS i';
        $items .= ' INNER JOIN '.$prefix."banksync_posting AS ip ON ip.rowid = i.fk_posting AND ip.status = 'posted'";
        $items .= ' INNER JOIN '.$prefix.'banksync_transaction AS it ON it.rowid = ip.fk_transaction';
        $items .= ' INNER JOIN '.$prefix.'banksync_account AS ia ON ia.rowid = it.fk_banksync_account';
        $items .= ' INNER JOIN '.$prefix.'bank AS ib ON ib.rowid = i.fk_bank AND ib.fk_account = ia.fk_bank_account';
        $where[] = 'b.rowid NOT IN ('.$items.')';
        return implode(' AND ', $where);
    }

    private function nativeFrom()
    {
        return ' FROM '.$this->db->prefix().'bank AS b INNER JOIN '.$this->db->prefix().'bank_account AS ba ON ba.rowid = b.fk_account';
    }

    /** @return array<string,int> Tab => number of rows under the other filters */
    public function counts()
    {
        $counts = array_fill_keys(array_keys(self::tabs()), 0);
        list($join, $where) = $this->stagedFilter();
        foreach ($this->fetchAll('SELECT t.status, COUNT(*) AS nb FROM '.$this->db->prefix().'banksync_transaction AS t'.$join.' WHERE '.$where.' GROUP BY t.status') as $row) {
            foreach (self::tabs() as $tab => $statuses) if (!$statuses || in_array((string) $row->status, $statuses, true)) $counts[$tab] += (int) $row->nb;
        }
        // The tabs leave the status filter, so their numbers do not depend on it.
        $filters = $this->filters;
        unset($this->filters['filter_status']);
        if ($this->showsNative()) {
            $rows = $this->fetchAll('SELECT COUNT(*) AS nb'.$this->nativeFrom().' WHERE '.$this->nativeWhere());
            $counts[self::TAB_DONE] += (int) $rows[0]->nb;
            $counts[self::TAB_ALL] += (int) $rows[0]->nb;
        }
        $this->filters = $filters;
        return $counts;
    }

    /** @return string The rows as a union of (native, id, sort value, day) */
    private function union($sortfield)
    {
        $prefix = $this->db->prefix();
        // Dolibarr's tables and the module's may have different collations, which a union refuses to mix.
        $text = function ($expression) {
            return strpos((string) $this->db->type, 'mysql') === 0 ? 'CONVERT('.$expression.' USING utf8mb4) COLLATE utf8mb4_unicode_ci' : $expression;
        };
        $sorts = array(
            't.booking_date' => array('t.booking_date', 'b.dateo'),
            't.amount' => array('t.amount', 'b.amount'),
            't.counterparty_name' => array($text("COALESCE(t.counterparty_name, '')"), $text('COALESCE((SELECT MIN(bu.label) FROM '.$prefix."bank_url AS bu WHERE bu.fk_bank = b.rowid AND bu.type IN ('company', 'user')), b.label, '')")),
            't.status' => array($text('t.status'), $text("'posted'")),
        );
        $sort = isset($sorts[$sortfield]) ? $sorts[$sortfield] : $sorts['t.booking_date'];
        list($join, $where) = $this->stagedFilter();
        $tab = self::tabOf($this->filters);
        $statuses = !empty($this->filters['filter_status']) ? array($this->filters['filter_status']) : self::tabs()[$tab];
        if ($statuses) $where .= " AND t.status IN ('".implode("','", array_map(array($this->db, 'escape'), $statuses))."')";
        $sql = 'SELECT 0 AS native, t.rowid AS id, '.$sort[0].' AS sortvalue, t.booking_date AS day FROM '.$prefix.'banksync_transaction AS t'.$join.' WHERE '.$where;
        if (in_array($tab, array(self::TAB_DONE, self::TAB_ALL), true) && $this->showsNative()) {
            $sql .= ' UNION ALL SELECT 1 AS native, b.rowid AS id, '.$sort[1].' AS sortvalue, b.dateo AS day'.$this->nativeFrom().' WHERE '.$this->nativeWhere();
        }
        return $sql;
    }

    /** @return int Rows of the open tab */
    public function total()
    {
        $rows = $this->fetchAll('SELECT COUNT(*) AS nb FROM ('.$this->union('t.booking_date').') AS x');
        return (int) $rows[0]->nb;
    }

    /** @return object[] Rows in the order of the list; native tells which kind a row is */
    public function rows($sortfield, $sortorder, $limit, $offset)
    {
        $order = strtoupper((string) $sortorder) === 'ASC' ? 'ASC' : 'DESC';
        $sql = 'SELECT x.native, x.id FROM ('.$this->union($sortfield).') AS x ORDER BY x.sortvalue '.$order.', x.day '.$order.', x.native '.$order.', x.id '.$order;
        $sql .= $this->db->plimit((int) $limit, (int) $offset);
        $page = $this->fetchAll($sql);
        $ids = array(0 => array(), 1 => array());
        foreach ($page as $row) $ids[(int) $row->native][] = (int) $row->id;
        $found = array(0 => $this->stagedRows($ids[0]), 1 => $this->nativeRows($ids[1]));
        $rows = array();
        foreach ($page as $row) {
            if (isset($found[(int) $row->native][(int) $row->id])) $rows[] = $found[(int) $row->native][(int) $row->id];
        }
        return $rows;
    }

    /** @return array<int,object> */
    private function stagedRows(array $ids)
    {
        if (!$ids) return array();
        $prefix = $this->db->prefix();
        $sql = 'SELECT 0 AS native, t.rowid, t.booking_date, t.amount, t.currency, t.transaction_type, t.transaction_code, t.counterparty_name, t.counterparty_account,';
        $sql .= ' t.reference, t.status, t.bank_event_type, t.fk_bank, t.ignore_note, a.fk_bank_account, ba.label AS bank_account_label, ba.ref AS bank_account_ref';
        $sql .= ' FROM '.$prefix.'banksync_transaction AS t';
        $sql .= ' LEFT JOIN '.$prefix.'banksync_account AS a ON a.rowid = t.fk_banksync_account';
        $sql .= ' LEFT JOIN '.$prefix.'bank_account AS ba ON ba.rowid = a.fk_bank_account';
        $sql .= ' WHERE t.entity = '.$this->entity.' AND t.rowid IN ('.implode(',', $ids).')';
        $rows = array();
        foreach ($this->fetchAll($sql) as $row) {
            $row->matches = array();
            $rows[(int) $row->rowid] = $row;
        }
        $sql = 'SELECT rowid, fk_transaction, target_type, target_id, allocated_amount, confidence, match_method, status FROM '.$prefix.'banksync_match';
        $sql .= ' WHERE entity = '.$this->entity.' AND fk_transaction IN ('.implode(',', $ids).") AND status IN ('confirmed', 'posted', 'suggested')";
        $sql .= ' ORDER BY confidence DESC, rowid ASC';
        $decided = array();
        $suggested = array();
        foreach ($this->fetchAll($sql) as $match) {
            if ((string) $match->status === 'suggested') $suggested[(int) $match->fk_transaction][] = $match;
            else $decided[(int) $match->fk_transaction][] = $match;
        }
        foreach ($rows as $id => $row) $row->matches = isset($decided[$id]) ? $decided[$id] : (isset($suggested[$id]) ? $suggested[$id] : array());
        return $rows;
    }

    /** @return array<int,object> */
    private function nativeRows(array $ids)
    {
        if (!$ids) return array();
        $prefix = $this->db->prefix();
        $in = implode(',', $ids);
        $sql = 'SELECT 1 AS native, b.rowid, b.dateo AS booking_date, b.amount, b.label, b.fk_type, ba.currency_code AS currency, b.fk_account AS fk_bank_account, ba.label AS bank_account_label, ba.ref AS bank_account_ref';
        $sql .= $this->nativeFrom().' WHERE b.rowid IN ('.$in.')';
        $rows = array();
        foreach ($this->fetchAll($sql) as $row) {
            $row->partners = array();
            $row->documents = array();
            $rows[(int) $row->rowid] = $row;
        }
        foreach ($this->fetchAll('SELECT fk_bank, url_id, label, type FROM '.$prefix.'bank_url WHERE fk_bank IN ('.$in.') ORDER BY rowid') as $link) {
            if (in_array((string) $link->type, array('company', 'user'), true)) $rows[(int) $link->fk_bank]->partners[(string) $link->label] = (string) $link->label;
            elseif (in_array((string) $link->type, array('payment_salary', 'payment_various'), true)) $rows[(int) $link->fk_bank]->documents[] = array((string) $link->type, (int) $link->url_id);
        }
        $paid = array(
            'customer_invoice' => 'SELECT p.fk_bank, pf.fk_facture AS id FROM '.$prefix.'paiement AS p INNER JOIN '.$prefix.'paiement_facture AS pf ON pf.fk_paiement = p.rowid',
            'supplier_invoice' => 'SELECT p.fk_bank, pf.fk_facturefourn AS id FROM '.$prefix.'paiementfourn AS p INNER JOIN '.$prefix.'paiementfourn_facturefourn AS pf ON pf.fk_paiementfourn = p.rowid',
        );
        foreach ($paid as $type => $sql) {
            foreach ($this->fetchAll($sql.' WHERE p.fk_bank IN ('.$in.')') as $link) $rows[(int) $link->fk_bank]->documents[] = array($type, (int) $link->id);
        }
        return $rows;
    }

    /**
     * Open bank and cash accounts with what waits for the user on each, whatever the filters are.
     *
     * @return array{accounts:array<int,array{account:Account,todo:int}>,unmapped:int,todo:int}
     */
    public function accounts()
    {
        $prefix = $this->db->prefix();
        $sql = 'SELECT COALESCE(a.fk_bank_account, 0) AS id, COUNT(*) AS nb FROM '.$prefix.'banksync_transaction AS t';
        $sql .= ' LEFT JOIN '.$prefix.'banksync_account AS a ON a.rowid = t.fk_banksync_account';
        $sql .= ' WHERE t.entity = '.$this->entity." AND t.status IN ('".implode("','", self::tabs()[self::TAB_TODO])."') GROUP BY COALESCE(a.fk_bank_account, 0)";
        $todo = array();
        foreach ($this->fetchAll($sql) as $row) $todo[(int) $row->id] = (int) $row->nb;
        $accounts = array();
        $sql = 'SELECT rowid FROM '.$prefix.'bank_account WHERE entity IN ('.getEntity('bank_account').') AND clos = '.Account::STATUS_OPEN.' ORDER BY courant = '.Account::TYPE_CASH.', label, rowid';
        foreach ($this->fetchAll($sql) as $row) {
            $account = new Account($this->db);
            if ($account->fetch((int) $row->rowid) > 0) $accounts[(int) $row->rowid] = array('account' => $account, 'todo' => isset($todo[(int) $row->rowid]) ? $todo[(int) $row->rowid] : 0);
        }
        return array('accounts' => $accounts, 'unmapped' => isset($todo[0]) ? $todo[0] : 0, 'todo' => array_sum($todo));
    }

    /**
     * The suggestion that one click may assign: the only strong one, and it takes the whole bank amount.
     * BankSyncAssigner checks it again before it does anything.
     *
     * @param object $row Row of rows()
     * @return object|null
     */
    public static function assignable($row)
    {
        if (!empty($row->native) || (string) $row->status !== 'new' || (string) $row->bank_event_type === 'bank_fee' || empty($row->fk_bank_account)) return null;
        $strong = array();
        foreach ($row->matches as $match) if ((string) $match->status === 'suggested' && (int) $match->confidence >= self::STRONG_CONFIDENCE) $strong[] = $match;
        if (count($strong) !== 1) return null;
        $difference = abs(abs((float) $strong[0]->allocated_amount) - abs((float) $row->amount));
        return $difference <= BankSyncMatchManager::roundingTolerance((string) $row->currency) + 0.00001 ? $strong[0] : null;
    }

    /** @return object[] */
    private function fetchAll($sql)
    {
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $rows = array();
        while ($obj = $this->db->fetch_object($resql)) $rows[] = $obj;
        $this->db->free($resql);
        return $rows;
    }
}

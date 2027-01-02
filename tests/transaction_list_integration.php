<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

/**
 * The common transaction list and the one-click assignment, through a real Dolibarr.
 *
 * Needs a scratch Dolibarr with HUF as its currency and the bank, supplier, salaries and
 * banksync modules enabled. All data are rolled back. Not part of the CI, which has no database.
 * To see what production sees, give the BankSync tables another collation than Dolibarr's.
 *
 * Usage: BANKSYNC_INTEGRATION=1 php tests/transaction_list_integration.php
 */

if (PHP_SAPI !== 'cli' || !getenv('BANKSYNC_INTEGRATION')) {
    echo "Set BANKSYNC_INTEGRATION=1 and run this on a scratch Dolibarr only.\n";
    exit(2);
}

define('NOSESSION', '1');
require __DIR__.'/../../../master.inc.php';
require_once __DIR__.'/../lib/banksync.lib.php';
require_once __DIR__.'/../class/banksyncschema.class.php';
require_once __DIR__.'/../class/banksyncassigner.class.php';
require_once __DIR__.'/../class/banksynctransactionlist.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
require_once DOL_DOCUMENT_ROOT.'/salaries/class/salary.class.php';

$user->fetch(1);
$user->loadRights();
// DDL ends a transaction in MySQL, so the tables come first.
BankSyncSchema::ensure($db);

$failed = 0;
$check = function ($name, $ok, $info = null) use (&$failed) {
    echo ($ok ? 'ok    ' : 'FAIL  ').$name.($ok || $info === null ? '' : ' '.json_encode($info, JSON_UNESCAPED_UNICODE))."\n";
    if (!$ok) $failed++;
};
$entity = (int) $conf->entity;
$prefix = $db->prefix();
$insert = function ($table, array $values) use ($db, $prefix) {
    $sql = 'INSERT INTO '.$prefix.$table.' ('.implode(', ', array_keys($values)).') VALUES (';
    $sql .= implode(', ', array_map(function ($value) use ($db) { return $value === null ? 'NULL' : "'".$db->escape((string) $value)."'"; }, $values)).')';
    if (!$db->query($sql)) throw new RuntimeException($db->lasterror());
    return (int) $db->last_insert_id($prefix.$table);
};

$db->begin();
try {
    $now = '2026-12-20 12:00:00';
    $account = new Account($db);
    $account->ref = 'BSLIST';
    $account->label = 'List test';
    $account->type = $account->courant = 1;
    $account->currency_code = $conf->currency;
    $account->country_id = 18;
    $account->date_solde = dol_mktime(12, 0, 0, 1, 1, 2026);
    $account->balance = 1000;
    if ($account->create($user) <= 0) throw new RuntimeException($account->error.implode(',', $account->errors));

    $importId = $insert('banksync_import', array('entity' => $entity, 'provider' => 'binx_csv', 'source_filename' => 'list.csv', 'source_sha256' => 'list-test', 'account_number' => 'list-test', 'currency' => $conf->currency, 'date_creation' => $now, 'status' => 'done'));
    $sourceId = $insert('banksync_account', array('entity' => $entity, 'provider' => 'binx_csv', 'source_account_key' => 'list-test', 'source_account_number' => 'list-test', 'currency' => $conf->currency, 'fk_bank_account' => $account->id, 'mapping_status' => 'confirmed', 'date_creation' => $now));
    $lines = 0;
    $transaction = function ($name, $amount, $status = 'new', $type = 'transfer') use ($insert, $entity, $importId, $sourceId, $conf, $now, &$lines) {
        $lines++;
        return $insert('banksync_transaction', array('entity' => $entity, 'fk_import' => $importId, 'fk_banksync_account' => $sourceId, 'provider' => 'binx_csv', 'account_number' => 'list-test', 'external_entry_id' => 'list-'.$lines, 'value_date' => '2026-12-20', 'booking_date' => '2026-12-20', 'direction' => $amount < 0 ? 'debit' : 'credit', 'amount' => $amount, 'currency' => $conf->currency, 'counterparty_name' => $name, 'reference' => 'Árvíztűrő '.$lines, 'bank_event_type' => $type, 'transaction_code' => 'DMCT', 'dolibarr_payment_code' => 'VIR', 'status' => $status, 'date_creation' => $now));
    };
    $salary = function ($lastname, $amount) use ($db, $user, $insert, $entity) {
        $employee = new User($db);
        $employee->login = 'bslist'.dol_strtolower($lastname);
        $employee->lastname = $lastname;
        $employee->firstname = 'Teszt';
        $employee->employee = 1;
        if ($employee->create($user) <= 0) throw new RuntimeException($employee->error.implode(',', $employee->errors));
        $salary = new Salary($db);
        $salary->fk_user = $employee->id;
        $salary->label = 'Salary '.$lastname;
        $salary->amount = $amount;
        $salary->datesp = dol_mktime(12, 0, 0, 11, 1, 2026);
        $salary->dateep = dol_mktime(12, 0, 0, 11, 30, 2026);
        $salary->type_payment = dol_getIdFromCode($db, 'VIR', 'c_paiement', 'code', 'id', 1);
        if ($salary->create($user) <= 0) throw new RuntimeException($salary->error.implode(',', $salary->errors));
        return (int) $salary->id;
    };
    $salaryA = $salary('Alfaminta', 301000);
    $salaryB = $salary('Betaminta', 302000);
    $txA = $transaction('Alfaminta Teszt', -301000);
    $txB = $transaction('Betaminta Teszt', -302000);
    $txOther = $transaction('Ismeretlen Partner', 777);
    $transaction('Kihagyott', 888, 'ignored');

    $bank = array('filter_bank' => (string) $account->id);
    $list = function (array $filters, $withNative = true) use ($db, $entity, $bank) {
        return new BankSyncTransactionList($db, $entity, array_merge($bank, $filters), $withNative);
    };
    $find = function ($list, $id) {
        foreach ($list->rows('t.booking_date', 'DESC', 100, 0) as $row) if (!$row->native && (int) $row->rowid === $id) return $row;
        return null;
    };

    $check('the tabs count both sources', $list(array())->counts() == array('todo' => 3, 'done' => 1, 'ignored' => 1, 'all' => 5), $list(array())->counts());
    $check('native lines need the right to read the bank', $list(array(), false)->counts() == array('todo' => 3, 'done' => 0, 'ignored' => 1, 'all' => 4));
    $check('rows and total agree on every tab', array_reduce(array('todo', 'done', 'ignored', 'all'), function ($ok, $tab) use ($list) {
        $one = $list(array('filter_tab' => $tab));
        return $ok && count($one->rows('t.counterparty_name', 'ASC', 100, 0)) === $one->total() && $one->total() === $one->counts()[$tab];
    }, true));
    $paged = array();
    foreach (array(0, 2, 4) as $offset) foreach ($list(array('filter_tab' => 'all'))->rows('t.amount', 'ASC', 2, $offset) as $row) $paged[] = (float) $row->amount;
    $check('pages follow each other across both sources', $paged == array(-302000, -301000, 777, 888, 1000), $paged);
    $check('search by partner', $list(array('filter_q' => 'betaminta'))->total() === 1);
    $check('search by amount', $list(array('filter_q' => '301 000'))->total() === 1);
    $check('search with accents', $list(array('filter_q' => 'Árvíztűrő'))->total() === 3);
    $check('direction', $list(array('filter_direction' => 'credit'))->total() === 1 && $list(array('filter_direction' => 'debit'))->total() === 2);
    $check('dates', $list(array('filter_tab' => 'all', 'filter_date_to' => '2026-06-30'))->total() === 1);
    $check('a status picks its tab', BankSyncTransactionList::tabOf(array('filter_status' => 'ignored')) === 'ignored' && $list(array('filter_status' => 'ignored'))->total() === 1);

    $matcher = new BankSyncCandidateMatcher($db, $entity);
    foreach (array($txA, $txB, $txOther) as $id) $matcher->refreshSuggestions($id, (int) $user->id);
    $rowA = $find($list(array()), $txA);
    $suggestion = BankSyncTransactionList::assignable($rowA);
    $check('a strong suggestion can be assigned', $suggestion && (int) $suggestion->target_id === $salaryA, $rowA);
    $check('no suggestion, nothing to assign', BankSyncTransactionList::assignable($find($list(array()), $txOther)) === null);

    $assigner = new BankSyncAssigner($db, $entity);
    $check('another target than the one shown is refused', $assigner->assign($txA, 'salary:'.$salaryB, $user) === false && (string) $find($list(array()), $txA)->status === 'new');
    $check('assignment', $assigner->assign($txA, 'salary:'.$salaryA, $user) === true);
    $check('a second click does nothing', $assigner->assign($txA, 'salary:'.$salaryA, $user) === false);
    $result = $assigner->post(array($txA), $user);
    $check('the payment is recorded', count($result['posted']) === 1, $result);
    $counts = $list(array())->counts();
    $check('the recorded transaction is listed once', $counts == array('todo' => 2, 'done' => 2, 'ignored' => 1, 'all' => 5), $counts);
    $account->fetch($account->id);
    $check('the balance follows', (float) $account->solde(1) === -300000.0, $account->solde(1));
    $paid = new Salary($db);
    $paid->fetch($salaryB);
    $paid->setPaid($user);
    $check('a salary paid meanwhile is refused', $assigner->assign($txB, 'salary:'.$salaryB, $user) === false);
} catch (Throwable $e) {
    $check('exception', false, $e->getMessage().' '.$e->getFile().':'.$e->getLine());
}
$db->rollback();

echo $failed ? $failed." failed\n" : "All passed\n";
exit($failed ? 1 : 0);

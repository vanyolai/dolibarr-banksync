<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/../class/banksynctaxaccountmanager.class.php';

/** Answers each query with the rows of the table it reads. */
class BankSyncFakeDb
{
    public $tables = array();
    public function prefix() { return 'llx_'; }
    public function plimit($limit, $offset) { return ''; }
    public function lasterror() { return ''; }
    public function free($result) {}
    public function fetch_object($result) { return $result->valid() ? array($result->current(), $result->next())[0] : null; }
    public function query($sql)
    {
        foreach ($this->tables as $table => $rows) {
            if (strpos($sql, ' FROM llx_'.$table.' ') !== false) return new ArrayIterator(array_map(function ($row) { return (object) $row; }, $rows));
        }
        throw new RuntimeException('Unexpected query: '.$sql);
    }
}

function observedAccounts($taxMappings, $vatMappings)
{
    $seen = array();
    foreach (array('100320000107686800000000' => 'NAV Áfa', '100320000605595000000000' => 'NAV TB', '117480691542920703540000' => 'Iparűzési Adó', '120000000000000000000001' => 'BestByte') as $account => $name) {
        $seen[] = array('counterparty_account' => (string) $account, 'counterparty_name' => $name, 'bank_reference' => '', 'last_date' => '2026-12-15', 'tx_count' => 1);
    }
    $db = new BankSyncFakeDb();
    $db->tables = array('banksync_tax_account_map' => $taxMappings, 'banksync_vat_account_map' => $vatMappings, 'banksync_transaction' => $seen);
    $manager = new BankSyncTaxAccountManager($db, 1);
    return array_map(function ($row) { return $row->counterparty_name.':'.$row->suggested_kind; }, $manager->getUnmappedObservedAccounts());
}

$vat = 'NAV Áfa:vat';
$tb = 'NAV TB:social_contribution';
$local = 'Iparűzési Adó:social_contribution';
$tbMapping = array('target_account_number' => '10032000-06055950', 'active' => 1);
$cases = array(
    'nothing mapped' => array(array(), array(), array($vat, $tb, $local)),
    'VAT mapped, 24 digits' => array(array(), array(array('target_account_number' => '100320000107686800000000', 'active' => 1)), array($tb, $local)),
    'VAT mapped, 16 digits' => array(array(), array(array('target_account_number' => '1003200001076868', 'active' => 1)), array($tb, $local)),
    'inactive VAT mapping' => array(array(), array(array('target_account_number' => '100320000107686800000000', 'active' => 0)), array($vat, $tb, $local)),
    'contribution mapped' => array(array($tbMapping), array(), array($vat, $local)),
);
foreach ($cases as $name => $case) {
    $actual = observedAccounts($case[0], $case[1]);
    if ($actual !== $case[2]) {
        fwrite(STDERR, $name.': expected '.implode(', ', $case[2]).', got '.implode(', ', $actual).PHP_EOL);
        exit(1);
    }
}
echo "BankSync observed tax accounts smoke test passed.\n";

<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

$res = 0;
if (!$res && !empty($_SERVER['CONTEXT_DOCUMENT_ROOT'])) {
    $res = @include str_replace('..', '', $_SERVER['CONTEXT_DOCUMENT_ROOT']).'/main.inc.php';
}
if (!$res && file_exists('../main.inc.php')) {
    $res = @include '../main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
    $res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
    $res = @include '../../../main.inc.php';
}
if (!$res) {
    die('Include of main fails');
}

require_once __DIR__.'/lib/banksync.lib.php';
require_once __DIR__.'/class/banksyncschema.class.php';

$langs->load('banksync@banksync');

if (!isModEnabled('banksync')) {
    accessforbidden('BankSync module is not enabled.');
}
if (!$user->hasRight('banksync', 'read')) {
    accessforbidden();
}

try {
    BankSyncSchema::ensure($db);
} catch (Exception $e) {
    setEventMessages($langs->trans('BankSyncSchemaMigrationFailed', $e->getMessage()), null, 'errors');
}

$entity = (int) $conf->entity;
$stats = array('imports' => 0, 'transactions' => 0, 'source_accounts' => 0, 'unmapped_accounts' => 0);

$sql = 'SELECT COUNT(*) AS nb FROM '.$db->prefix().'banksync_import WHERE entity = '.$entity;
$resql = $db->query($sql);
if ($resql && ($obj = $db->fetch_object($resql))) {
    $stats['imports'] = (int) $obj->nb;
}

$statusCounts = array('new' => 0, 'partially_matched' => 0, 'matched' => 0, 'posted' => 0, 'ignored' => 0, 'error' => 0);
$sql = 'SELECT status, COUNT(*) AS nb FROM '.$db->prefix().'banksync_transaction WHERE entity = '.$entity.' GROUP BY status';
$resql = $db->query($sql);
while ($resql && ($obj = $db->fetch_object($resql))) {
    $stats['transactions'] += (int) $obj->nb;
    if (isset($statusCounts[(string) $obj->status])) {
        $statusCounts[(string) $obj->status] = (int) $obj->nb;
    }
}

$sql = 'SELECT COUNT(*) AS nb, SUM(CASE WHEN fk_bank_account IS NULL THEN 1 ELSE 0 END) AS nbunmapped';
$sql .= ' FROM '.$db->prefix().'banksync_account WHERE entity = '.$entity;
$resql = $db->query($sql);
if ($resql && ($obj = $db->fetch_object($resql))) {
    $stats['source_accounts'] = (int) $obj->nb;
    $stats['unmapped_accounts'] = (int) $obj->nbunmapped;
}

llxHeader('', $langs->trans('BankSync'));
$transactionsUrl = dol_buildpath('/banksync/transactions.php', 1).'?mainmenu=bank&leftmenu=banksync_transactions';
$accountsUrl = dol_buildpath('/banksync/accounts.php', 1).'?mainmenu=bank&leftmenu=banksync_accounts';
$importUrl = dol_buildpath('/banksync/import.php', 1).'?mainmenu=bank&leftmenu=banksync_import';

$importButton = $user->hasRight('banksync', 'import') ? dolGetButtonTitle($langs->trans('BankSyncImportStatement'), '', 'fa fa-plus-circle', $importUrl) : '';
print load_fiche_titre($langs->trans('BankSync'), $importButton, 'bank');

/**
 * One line of the overview. Only a non-zero count links to its list.
 */
function banksyncOverviewRow($label, $count, $url = '', $badgeClass = '')
{
    $value = $badgeClass !== '' && $count > 0 ? '<span class="badge '.$badgeClass.'">'.((int) $count).'</span>' : (string) ((int) $count);
    if ($url !== '' && $count > 0) {
        $label = '<a href="'.dol_escape_htmltag($url).'">'.$label.'</a>';
        $value = '<a href="'.dol_escape_htmltag($url).'">'.$value.'</a>';
    }
    print '<tr class="oddeven"><td>'.$label.'</td><td class="right">'.$value.'</td></tr>';
}

print '<div class="fichecenter">';
print '<div class="fichehalfleft">';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans('BankSyncTransactions').'</th><th class="right"><a href="'.dol_escape_htmltag($transactionsUrl.'&filter_tab=all').'">'.((int) $stats['transactions']).'</a></th></tr>';
$statusBadges = array('new' => 'badge-status1', 'partially_matched' => 'badge-status1', 'matched' => 'badge-status4', 'posted' => 'badge-status6', 'ignored' => 'badge-status0', 'error' => 'badge-status8');
foreach ($statusCounts as $status => $count) {
    if ($status === 'error' && $count === 0) {
        continue;
    }
    banksyncOverviewRow($langs->trans('BankSyncTransactionStatus_'.$status), $count, $transactionsUrl.'&filter_status='.$status, $statusBadges[$status]);
}
print '</table></div>';
print '</div>';
print '<div class="fichehalfright">';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><th colspan="2">'.$langs->trans('BankSyncOverview').'</th></tr>';
banksyncOverviewRow($langs->trans('BankSyncImports'), $stats['imports']);
banksyncOverviewRow($langs->trans('BankSyncSourceAccounts'), $stats['source_accounts'], $accountsUrl);
banksyncOverviewRow($langs->trans('BankSyncUnmappedAccounts'), $stats['unmapped_accounts'], $accountsUrl, 'badge-status8');
print '</table></div>';
print '</div>';
print '</div>';

print '<div class="clearboth"></div><br>';
print load_fiche_titre($langs->trans('BankSyncRecentImports'), '', 'history');

$sql = 'SELECT i.rowid, i.provider, i.source_filename, i.account_number, i.currency, i.period_start, i.period_end, i.date_creation, i.status,';
$sql .= ' i.transaction_count, i.imported_count, i.skipped_count, a.fk_bank_account, ba.label AS bank_account_label';
$sql .= ' FROM '.$db->prefix().'banksync_import AS i';
$sql .= ' LEFT JOIN '.$db->prefix().'banksync_account AS a ON a.rowid = i.fk_banksync_account';
$sql .= ' LEFT JOIN '.$db->prefix().'bank_account AS ba ON ba.rowid = a.fk_bank_account';
$sql .= ' WHERE i.entity = '.$entity;
$sql .= ' ORDER BY i.rowid DESC';
$sql .= $db->plimit(10, 0);
$resql = $db->query($sql);

print '<div class="div-table-responsive">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans('Date').'</th>';
print '<th>'.$langs->trans('BankSyncProvider').'</th>';
print '<th>'.$langs->trans('BankSyncSourceFile').'</th>';
print '<th>'.$langs->trans('BankSyncAccount').'</th>';
print '<th>'.$langs->trans('BankSyncDolibarrBankAccount').'</th>';
print '<th>'.$langs->trans('BankSyncPeriod').'</th>';
print '<th class="right">'.$langs->trans('BankSyncImported').'</th>';
print '<th class="right">'.$langs->trans('BankSyncSkipped').'</th>';
print '</tr>';

if ($resql) {
    $found = false;
    while ($obj = $db->fetch_object($resql)) {
        $found = true;
        print '<tr class="oddeven">';
        print '<td>'.dol_print_date($db->jdate($obj->date_creation), 'dayhour').'</td>';
        print '<td>'.dol_escape_htmltag(banksyncProviderLabel((string) $obj->provider)).'</td>';
        print '<td>'.dol_escape_htmltag($obj->source_filename).'</td>';
        print '<td>'.dol_escape_htmltag($obj->account_number).' ('.dol_escape_htmltag($obj->currency).')</td>';
        print '<td>'.(!empty($obj->fk_bank_account) ? dol_escape_htmltag($obj->bank_account_label) : '<a href="'.dol_buildpath('/banksync/accounts.php', 1).'?mainmenu=bank&leftmenu=banksync_accounts" class="error">'.$langs->trans('BankSyncUnmapped').'</a>').'</td>';
        print '<td>'.dol_escape_htmltag(banksyncDateLabel((string) $obj->period_start)).' - '.dol_escape_htmltag(banksyncDateLabel((string) $obj->period_end)).'</td>';
        print '<td class="right">'.((int) $obj->imported_count).' / '.((int) $obj->transaction_count).'</td>';
        print '<td class="right">'.((int) $obj->skipped_count).'</td>';
        print '</tr>';
    }
    if (!$found) {
        print '<tr><td colspan="8"><span class="opacitymedium">'.$langs->trans('BankSyncNoImports').'</span></td></tr>';
    }
} else {
    print '<tr><td colspan="8" class="error">'.dol_escape_htmltag($db->lasterror()).'</td></tr>';
}
print '</table>';
print '</div>';

llxFooter();
$db->close();

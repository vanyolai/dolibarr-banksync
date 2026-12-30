<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

$res = 0;
if (!$res && file_exists('../../../main.inc.php')) {
    $res = @include '../../../main.inc.php';
}
if (!$res && file_exists('../../../../main.inc.php')) {
    $res = @include '../../../../main.inc.php';
}
if (!$res) {
    die('Include of main fails');
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once __DIR__.'/../lib/banksync.lib.php';
require_once __DIR__.'/../class/banksyncschema.class.php';
require_once __DIR__.'/../class/banksyncbulkposting.class.php';

$langs->load('banksync@banksync');

if (!$user->admin) {
    accessforbidden();
}

// Constant => language key of its label; the help text is the same key with "Help".
$accountSettings = array(
    'BANKSYNC_BANK_FEE_ACCOUNTANCY_CODE' => 'BankSyncBankFeeAccountancyCode',
    'BANKSYNC_ROUNDING_LOSS_ACCOUNTANCY_CODE' => 'BankSyncRoundingLossAccountancyCode',
    'BANKSYNC_ROUNDING_GAIN_ACCOUNTANCY_CODE' => 'BankSyncRoundingGainAccountancyCode',
);

$action = GETPOST('action', 'aZ09');
if ($action === 'save') {
    $resconst = 1;
    foreach (array_keys($accountSettings) as $name) {
        if (dolibarr_set_const($db, $name, trim((string) GETPOST($name, 'alphanohtml')), 'chaine', 0, '', (int) $conf->entity) <= 0) $resconst = -1;
    }
    $postingMode = GETPOST('BANKSYNC_POSTING_MODE', 'aZ09');
    if (!in_array($postingMode, array(BankSyncBulkPosting::MODE_APPROVAL, BankSyncBulkPosting::MODE_AUTO), true)) $postingMode = BankSyncBulkPosting::MODE_MANUAL;
    if (dolibarr_set_const($db, 'BANKSYNC_POSTING_MODE', $postingMode, 'chaine', 0, '', (int) $conf->entity) <= 0) $resconst = -1;
    if (dolibarr_set_const($db, 'BANKSYNC_COLLECTOR_NAMES', trim((string) GETPOST('BANKSYNC_COLLECTOR_NAMES', 'alphanohtml')), 'chaine', 0, '', (int) $conf->entity) <= 0) $resconst = -1;
    if ($resconst > 0) {
        setEventMessages($langs->trans('BankSyncSetupSaved'), null, 'mesgs');
    } else {
        setEventMessages($langs->trans('BankSyncSetupSaveFailed'), null, 'errors');
    }
}

llxHeader('', $langs->trans('BankSyncSetup'));

$head = banksyncAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans('BankSync'), -1, 'bank');

print '<div class="opacitymedium">'.$langs->trans('BankSyncSetupHelp').'</div><br>';
print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans('Parameter').'</th><th>'.$langs->trans('Value').'</th></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BankSyncVersion').'</td><td>'.dol_escape_htmltag(BankSyncSchema::VERSION).'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BankSyncAvailableProviders').'</td><td>BinX CSV, Wise CSV</td></tr>';
$form = new Form($db);
$postingModes = array();
foreach (array(BankSyncBulkPosting::MODE_MANUAL, BankSyncBulkPosting::MODE_APPROVAL, BankSyncBulkPosting::MODE_AUTO) as $mode) $postingModes[$mode] = $langs->trans('BankSyncPostingMode_'.$mode);
print '<tr class="oddeven"><td>'.$langs->trans('BankSyncPostingMode').'<br><span class="opacitymedium">'.$langs->trans('BankSyncPostingModeHelp').'</span></td>';
print '<td>'.$form->selectarray('BANKSYNC_POSTING_MODE', $postingModes, BankSyncBulkPosting::mode(), 0, 0, 0, '', 0, 0, 0, '', 'minwidth300').'</td></tr>';
foreach ($accountSettings as $name => $labelKey) {
    print '<tr class="oddeven"><td>'.$langs->trans($labelKey).'<br><span class="opacitymedium">'.$langs->trans($labelKey.'Help').'</span></td>';
    print '<td><input type="text" class="minwidth200" name="'.$name.'" value="'.dol_escape_htmltag(getDolGlobalString($name)).'"></td></tr>';
}
print '<tr class="oddeven"><td>'.$langs->trans('BankSyncCollectorNames').'<br><span class="opacitymedium">'.$langs->trans('BankSyncCollectorNamesHelp').'</span></td>';
print '<td><textarea class="minwidth300" rows="4" name="BANKSYNC_COLLECTOR_NAMES">'.dol_escape_htmltag(getDolGlobalString('BANKSYNC_COLLECTOR_NAMES'), 0, 1).'</textarea></td></tr>';
print '</table>';
print '<div class="center"><button type="submit" class="button button-save">'.$langs->trans('Save').'</button></div>';
print '</form>';

print dol_get_fiche_end();
llxFooter();
$db->close();
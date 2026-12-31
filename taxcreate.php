<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

$res = 0;
if (!$res && !empty($_SERVER['CONTEXT_DOCUMENT_ROOT'])) $res = @include str_replace('..', '', $_SERVER['CONTEXT_DOCUMENT_ROOT']).'/main.inc.php';
if (!$res && file_exists('../main.inc.php')) $res = @include '../main.inc.php';
if (!$res && file_exists('../../main.inc.php')) $res = @include '../../main.inc.php';
if (!$res && file_exists('../../../main.inc.php')) $res = @include '../../../main.inc.php';
if (!$res) die('Include of main fails');

require_once __DIR__.'/lib/banksync.lib.php';
require_once __DIR__.'/class/banksyncschema.class.php';
require_once __DIR__.'/class/banksynctaxcreator.class.php';
require_once __DIR__.'/class/banksyncbulkposting.class.php';
require_once __DIR__.'/class/banksynctransactioncard.class.php';

$langs->loadLangs(array('banksync@banksync', 'compta', 'bills'));
if (!isModEnabled('banksync')) accessforbidden('BankSync module is not enabled.');
if (!$user->hasRight('banksync', 'read') || !BankSyncTaxCreator::canCreate($user)) accessforbidden();

try { BankSyncSchema::ensure($db); }
catch (Exception $e) { setEventMessages($langs->trans('BankSyncSchemaMigrationFailed', $e->getMessage()), null, 'errors'); }

// Each row sends several fields, and PHP drops what exceeds max_input_vars.
const BANKSYNC_TAX_ROWS = 150;

$entity = (int) $conf->entity;
$action = GETPOST('action', 'aZ09');
$returnState = GETPOST('return_state', 'alphanohtml');
// One transaction comes in the URL, a selection of the list through the session.
$singleId = GETPOSTINT('id');
$ids = $singleId > 0 ? array($singleId) : (isset($_SESSION['banksync_tax_ids']) ? array_map('intval', (array) $_SESSION['banksync_tax_ids']) : array());

$creator = new BankSyncTaxCreator($db, $entity);
$vatLabel = $langs->transnoentitiesnoconv('VATPayment');
$listUrl = $singleId > 0 ? banksyncTransactionUrl('reconcile', $singleId).($returnState !== '' ? '&return_state='.rawurlencode($returnState) : '') : banksyncReturnToListUrl($returnState);
$pageUrl = dol_buildpath('/banksync/taxcreate.php', 1).'?mainmenu=bank&leftmenu=banksync_transactions'.($singleId > 0 ? '&id='.$singleId : '').($returnState !== '' ? '&return_state='.rawurlencode($returnState) : '');
$postsToo = BankSyncBulkPosting::mode() !== BankSyncBulkPosting::MODE_MANUAL && $user->hasRight('banksync', 'post');

try {
    $plan = $creator->plan($ids);
} catch (Exception $e) {
    $plan = array('ready' => array(), 'skipped' => array());
    setEventMessages($e->getMessage(), null, 'errors');
}
$left = max(0, count($plan['ready']) - BANKSYNC_TAX_ROWS);
$plan['ready'] = array_slice($plan['ready'], 0, BANKSYNC_TAX_ROWS, true);
uasort($plan['ready'], function ($a, $b) {
    return strcmp((string) $a['transaction']->booking_date, (string) $b['transaction']->booking_date);
});

// One kind of tax per partner name: that is how the payee is named in the bank.
$groups = array();
foreach ($plan['ready'] as $id => $entry) {
    $key = md5(BankSyncNameMatcher::normalizeText((string) $entry['transaction']->counterparty_name));
    if (!isset($groups[$key])) $groups[$key] = array('name' => (string) $entry['transaction']->counterparty_name, 'choice' => '', 'ids' => array());
    if ($groups[$key]['choice'] === '') $groups[$key]['choice'] = $entry['choice'];
    $groups[$key]['ids'][] = $id;
}

if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (GETPOST('token', 'alpha') !== currentToken()) accessforbidden();
    if (function_exists('set_time_limit')) set_time_limit(600);
    $selected = GETPOST('toselect', 'array:int');
    $created = array();
    $failed = array();
    foreach ($groups as $key => $group) {
        foreach ($group['ids'] as $id) {
            if (!in_array($id, $selected)) continue;
            $period = sprintf('%04d-%02d-%02d', GETPOSTINT('period_'.$id.'year'), GETPOSTINT('period_'.$id.'month'), GETPOSTINT('period_'.$id.'day'));
            try {
                $creator->create($id, GETPOST('type_'.$key, 'aZ09'), $period, $vatLabel, $user);
                $created[] = $id;
            } catch (Throwable $e) {
                $row = $plan['ready'][$id]['transaction'];
                $failed[$id] = dol_escape_htmltag(banksyncDateLabel((string) $row->booking_date).' '.(string) $row->counterparty_name.' '.price((float) $row->amount, 0, $langs, 1, -1, -1, (string) $row->currency)).': '.dol_escape_htmltag(banksyncPostingMessage($langs, $e->getMessage()));
            }
        }
    }
    if (!empty($created)) setEventMessages($langs->trans('BankSyncTaxCreated', count($created)), null, 'mesgs');
    if (!empty($failed)) {
        $lines = array_slice(array_values($failed), 0, 10);
        if (count($failed) > 10) $lines[] = $langs->trans('BankSyncBulkMore', count($failed) - 10);
        setEventMessages($langs->trans('BankSyncTaxNotCreated', count($failed)), $lines, 'warnings');
    }
    if (empty($created) && empty($failed)) setEventMessages($langs->trans('BankSyncTaxNothingSelected'), null, 'warnings');
    if (!empty($created) && $postsToo) banksyncPostingResultMessages($langs, (new BankSyncBulkPosting($db, $entity))->post($created, $user));
    // What is still to do stays on the page.
    $_SESSION['banksync_tax_ids'] = array_values(array_diff($ids, $created));
    header('Location: '.(empty($failed) && !empty($created) && $left === 0 ? $listUrl : $pageUrl));
    exit;
}

$form = new Form($db);
llxHeader('', $langs->trans('BankSyncTaxCreate'));
print load_fiche_titre($langs->trans('BankSyncTaxCreate'), '<a href="'.dol_escape_htmltag($listUrl).'">'.$langs->trans('BackToList').'</a>', 'bank');
print '<div class="opacitymedium">'.$langs->trans($postsToo ? 'BankSyncTaxCreateHelpPosted' : 'BankSyncTaxCreateHelp').'</div><br>';
if ($left > 0) print BankSyncTransactionCard::info($langs->trans('BankSyncTaxMoreLater', BANKSYNC_TAX_ROWS, $left));

if (!empty($groups)) {
    $choices = $creator->choices($langs->trans('BankSyncTarget_vat'));
    print '<form method="POST" id="searchFormList" action="'.dol_escape_htmltag($pageUrl).'">';
    print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="create">';
    print '<div class="div-table-responsive"><table class="noborder centpercent">';
    print '<tr class="liste_titre"><th class="center">'.$form->showCheckAddButtons('checkforselect', 0).'</th><th>'.$langs->trans('BankSyncBookingDate').'</th><th>'.$langs->trans('BankSyncReference').'</th><th>'.$langs->trans('PeriodEndDate').'</th><th class="right">'.$langs->trans('Amount').'</th><th>'.$langs->trans('Note').'</th></tr>';
    foreach ($groups as $key => $group) {
        print '<tr class="liste_titre"><td colspan="2"><strong>'.dol_escape_htmltag($group['name']).'</strong> <span class="badge marginleftonlyshort">'.count($group['ids']).'</span></td>';
        print '<td colspan="4">'.$form->selectarray('type_'.$key, $choices, $group['choice'], $langs->transnoentitiesnoconv('BankSyncTaxChooseType'), 0, 0, '', 0, 0, 0, '', 'minwidth200 maxwidth500').'</td></tr>';
        foreach ($group['ids'] as $id) {
            $entry = $plan['ready'][$id];
            $row = $entry['transaction'];
            $existing = $group['choice'] !== '' ? $creator->findExisting($row, $group['choice'], $entry['period']) : '';
            print '<tr class="oddeven"><td class="center"><input type="checkbox" class="flat checkforselect" name="toselect[]" value="'.$id.'"'.($existing === '' ? ' checked' : '').'></td>';
            print '<td class="nowraponall"><a href="'.dol_escape_htmltag(banksyncTransactionUrl('reconcile', $id)).'">'.dol_escape_htmltag(banksyncDateLabel((string) $row->booking_date)).'</a></td>';
            print '<td>'.dol_escape_htmltag((string) $row->reference).'</td>';
            print '<td class="nowraponall">'.$form->selectDate($db->jdate($entry['period']), 'period_'.$id, 0, 0, 0, '', 1, 0).'</td>';
            print '<td class="right nowraponall amount">'.BankSyncTransactionCard::money(abs((float) $row->amount), (string) $row->currency).'</td>';
            print '<td>'.($existing !== '' ? img_warning().' '.$langs->trans($existing) : '').'</td></tr>';
        }
    }
    print '</table></div>';
    print '<div class="center"><input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('BankSyncTaxCreateButton')).'"> <a class="button button-cancel" href="'.dol_escape_htmltag($listUrl).'">'.$langs->trans('Cancel').'</a></div></form><br>';
    if ($user->admin) print '<div class="opacitymedium">'.$langs->trans('BankSyncTaxTypesHint', '<a href="'.DOL_URL_ROOT.'/admin/dict.php">', '</a>').'</div>';
} else {
    print '<div class="opacitymedium">'.$langs->trans('BankSyncTaxNothingToCreate').'</div>';
}

if (!empty($plan['skipped'])) {
    print '<br><div class="div-table-responsive-no-min"><table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('BankSyncBulkSkipped').'</th><th class="right">'.$langs->trans('Amount').'</th><th>'.$langs->trans('Reason').'</th></tr>';
    foreach ($plan['skipped'] as $id => $entry) {
        $row = $entry['transaction'];
        print '<tr class="oddeven"><td><a href="'.dol_escape_htmltag(banksyncTransactionUrl('reconcile', $id)).'">'.dol_escape_htmltag(banksyncDateLabel((string) $row->booking_date).' '.(string) $row->counterparty_name).'</a></td>';
        print '<td class="right nowraponall amount">'.BankSyncTransactionCard::money($row->amount, (string) $row->currency).'</td><td>'.$langs->trans($entry['reason']).'</td></tr>';
    }
    print '</table></div>';
}
llxFooter();
$db->close();

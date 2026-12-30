<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

$res = 0;
if (!$res && !empty($_SERVER['CONTEXT_DOCUMENT_ROOT'])) {
    $res = @include str_replace('..', '', $_SERVER['CONTEXT_DOCUMENT_ROOT']).'/main.inc.php';
}
if (!$res && file_exists('../main.inc.php')) $res = @include '../main.inc.php';
if (!$res && file_exists('../../main.inc.php')) $res = @include '../../main.inc.php';
if (!$res && file_exists('../../../main.inc.php')) $res = @include '../../../main.inc.php';
if (!$res) die('Include of main fails');

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once __DIR__.'/lib/banksync.lib.php';
require_once __DIR__.'/class/banksyncschema.class.php';
require_once __DIR__.'/class/banksynccandidatematcher.class.php';
require_once __DIR__.'/class/banksyncbulkposting.class.php';
require_once __DIR__.'/class/banksynctaxcreator.class.php';

$langs->load('banksync@banksync');
if (!isModEnabled('banksync')) accessforbidden('BankSync module is not enabled.');
if (!$user->hasRight('banksync', 'read')) accessforbidden();

try {
    BankSyncSchema::ensure($db);
} catch (Exception $e) {
    setEventMessages($langs->trans('BankSyncSchemaMigrationFailed', $e->getMessage()), null, 'errors');
}

/** Date filter as YYYY-MM-DD, either from the date picker's day/month/year fields or from a list link. */
function banksyncDateFilterInput($name)
{
    if (!GETPOSTISSET($name.'year')) return GETPOST($name, 'alphanohtml');
    $year = GETPOSTINT($name.'year');
    return $year > 0 ? sprintf('%04d-%02d-%02d', $year, GETPOSTINT($name.'month'), GETPOSTINT($name.'day')) : '';
}

function banksyncListConfidencePresentation($langs, $confidence)
{
    $confidence = (int) $confidence;
    if ($confidence >= 100) return array('class' => 'badge-status4', 'label' => $langs->trans('BankSyncConfidenceCertain'));
    if ($confidence >= 80) return array('class' => 'badge-status1', 'label' => $langs->trans('BankSyncConfidenceStrong'));
    if ($confidence >= 60) return array('class' => 'badge-status1', 'label' => $langs->trans('BankSyncConfidencePossible'));
    return array('class' => 'badge-status0', 'label' => $langs->trans('BankSyncConfidenceWeak'));
}

function banksyncTransactionStatusPresentation($langs, $status)
{
    switch ((string) $status) {
        case 'matched': return array('class' => 'badge-status4', 'label' => $langs->trans('BankSyncTransactionStatus_matched'));
        case 'partially_matched': return array('class' => 'badge-status1', 'label' => $langs->trans('BankSyncTransactionStatus_partially_matched'));
        case 'posted': return array('class' => 'badge-status6', 'label' => $langs->trans('BankSyncTransactionStatus_posted'));
        case 'ignored': return array('class' => 'badge-status0', 'label' => $langs->trans('BankSyncTransactionStatus_ignored'));
        case 'error': return array('class' => 'badge-status8', 'label' => $langs->trans('BankSyncTransactionStatus_error'));
        default: return array('class' => 'badge-status0', 'label' => $langs->trans('BankSyncTransactionStatus_new'));
    }
}

/**
 * What the filters select: the join of the match shown in the list, as bm, and the condition on t and bm.
 *
 * @return string[]
 */
function banksyncTransactionListFilter($db, $entity, array $filters)
{
    $where = array('t.entity = '.$entity);
    if (!empty($filters['filter_date_from'])) $where[] = "t.booking_date >= '".$db->escape($filters['filter_date_from'])."'";
    if (!empty($filters['filter_date_to'])) $where[] = "t.booking_date <= '".$db->escape($filters['filter_date_to'])."'";
    if (!empty($filters['filter_event_type'])) $where[] = "t.bank_event_type = '".$db->escape($filters['filter_event_type'])."'";
    if (!empty($filters['filter_code'])) $where[] = "t.transaction_code LIKE '%".$db->escape($filters['filter_code'])."%'";
    if (!empty($filters['filter_counterparty'])) $where[] = "t.counterparty_name LIKE '%".$db->escape($filters['filter_counterparty'])."%'";
    if (!empty($filters['filter_reference'])) $where[] = "t.reference LIKE '%".$db->escape($filters['filter_reference'])."%'";
    if (!empty($filters['filter_account'])) $where[] = 't.fk_banksync_account = '.((int) $filters['filter_account']);
    if (!empty($filters['filter_direction'])) $where[] = $filters['filter_direction'] === 'debit' ? 't.amount < 0' : 't.amount > 0';
    if (!empty($filters['filter_status'])) $where[] = "t.status = '".$db->escape($filters['filter_status'])."'";
    // The match shown in the list; the reconciliation filter has to look at the same one.
    $matchJoin = ' LEFT JOIN '.$db->prefix().'banksync_match AS bm ON bm.rowid = (';
    $matchJoin .= ' SELECT bm2.rowid FROM '.$db->prefix().'banksync_match AS bm2';
    $matchJoin .= ' WHERE bm2.entity = t.entity AND bm2.fk_transaction = t.rowid';
    $matchJoin .= " AND bm2.status IN ('confirmed', 'posted', 'suggested')";
    $matchJoin .= " ORDER BY CASE bm2.status WHEN 'confirmed' THEN 0 WHEN 'posted' THEN 1 ELSE 2 END, bm2.confidence DESC, bm2.rowid ASC LIMIT 1)";
    if (!empty($filters['filter_target'])) {
        $targets = banksyncTargetFilters()[$filters['filter_target']];
        $quoted = "'".implode("','", array_map(array($db, 'escape'), $targets))."'";
        $shown = array("(COALESCE(t.bank_event_type, '') <> 'bank_fee' AND bm.target_type IN (".$quoted."))");
        if (in_array('bank_fee', $targets, true)) $shown[] = "t.bank_event_type = 'bank_fee'";
        if (in_array('vat', $targets, true)) {
            // Transfers to a configured tax account carry the tax label even before a match is found.
            $accounts = array();
            $accountRes = $db->query("SELECT DISTINCT t.counterparty_account FROM ".$db->prefix()."banksync_transaction AS t WHERE t.entity = ".$entity." AND t.amount < 0 AND t.bank_event_type IN ('transfer', 'other') AND t.counterparty_account <> ''");
            if (!$accountRes) dol_print_error($db);
            $accountMatcher = new BankSyncCandidateMatcher($db, $entity);
            while ($accountRes && ($row = $db->fetch_object($accountRes))) {
                $probe = (object) array('amount' => -1, 'bank_event_type' => 'transfer', 'counterparty_account' => $row->counterparty_account);
                if ($accountMatcher->mappedTarget($probe)) $accounts[] = "'".$db->escape($row->counterparty_account)."'";
            }
            if (!empty($accounts)) $shown[] = "(bm.rowid IS NULL AND t.amount < 0 AND t.bank_event_type IN ('transfer', 'other') AND t.counterparty_account IN (".implode(',', $accounts)."))";
        }
        $where[] = "t.status <> 'ignored' AND (".implode(' OR ', $shown).')';
    }
    return array($matchJoin, implode(' AND ', $where));
}

$page = max(0, GETPOSTISSET('pageplusone') ? GETPOSTINT('pageplusone') - 1 : GETPOSTINT('page'));
$limit = GETPOSTINT('limit') > 0 ? GETPOSTINT('limit') : (int) $conf->liste_limit;
$entity = (int) $conf->entity;
$action = GETPOST('action', 'aZ09');

$filters = banksyncNormalizeReturnFilters(array(
    'filter_date_from' => banksyncDateFilterInput('filter_date_from'),
    'filter_date_to' => banksyncDateFilterInput('filter_date_to'),
    'filter_event_type' => GETPOST('filter_event_type', 'alpha'),
    'filter_code' => GETPOST('filter_code', 'alphanohtml'),
    'filter_counterparty' => GETPOST('filter_counterparty', 'alphanohtml'),
    'filter_reference' => GETPOST('filter_reference', 'alphanohtml'),
    'filter_account' => GETPOST('filter_account', 'aZ09'),
    'filter_direction' => GETPOST('filter_direction', 'aZ09'),
    'filter_target' => GETPOST('filter_target', 'aZ09'),
    'filter_status' => GETPOST('filter_status', 'alpha'),
    'sortfield' => GETPOST('sortfield', 'aZ09comma'),
    'sortorder' => strtoupper(GETPOST('sortorder', 'aZ09')),
    'limit' => $limit !== (int) $conf->liste_limit ? $limit : '',
));
$clearFilters = GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter.x', 'alpha') || GETPOST('button_removefilter', 'alpha');
if ($clearFilters) $filters = array_intersect_key($filters, array('sortfield' => 1, 'sortorder' => 1, 'limit' => 1));
if ($clearFilters || GETPOST('button_search_x', 'alpha') || GETPOST('button_search.x', 'alpha') || GETPOST('button_search', 'alpha')) $page = 0;
$sortfield = isset($filters['sortfield']) ? $filters['sortfield'] : 't.booking_date';
$sortorder = isset($filters['sortorder']) ? $filters['sortorder'] : 'DESC';

if ($action === 'scan_candidates') {
    if (!$user->hasRight('banksync', 'import') || GETPOST('token', 'alpha') !== currentToken()) accessforbidden();
    try {
        $matcher = new BankSyncCandidateMatcher($db, $entity);
        if (function_exists('set_time_limit')) set_time_limit(600);
        list($scanJoin, $scanWhere) = banksyncTransactionListFilter($db, $entity, $filters);
        $scanned = $matcher->refreshOpenTransactions($user->id, BankSyncCandidateMatcher::SCAN_LIMIT, $scanJoin, $scanWhere);
        setEventMessages($langs->trans('BankSyncTransactionsScanned', $scanned), null, 'mesgs');
        if ($matcher->unscanned() > 0) setEventMessages($langs->trans('BankSyncTransactionsNotScanned', $matcher->unscanned()), null, 'warnings');
        if (BankSyncBulkPosting::mode() === BankSyncBulkPosting::MODE_AUTO && $user->hasRight('banksync', 'post')) {
            banksyncPostingResultMessages($langs, (new BankSyncBulkPosting($db, $entity))->post($matcher->reconciledByScan(), $user));
        }
    } catch (Exception $e) {
        setEventMessages($langs->trans('BankSyncCandidateSearchFailed', $e->getMessage()), null, 'errors');
    }
    header('Location: '.banksyncListUrl($page, $filters));
    exit;
}

// Mass posting, with Dolibarr's own mass action: select, look at the summary, confirm.
$massaction = GETPOST('confirmmassaction', 'alpha') ? GETPOST('massaction', 'aZ09') : '';
$toselect = GETPOST('toselect', 'array:int');
$bulkPlan = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$clearFilters && $massaction === 'createtax' && !empty($toselect)) {
    if (!BankSyncTaxCreator::canCreate($user) || GETPOST('token', 'alpha') !== currentToken()) accessforbidden();
    $_SESSION['banksync_tax_ids'] = $toselect;
    header('Location: '.dol_buildpath('/banksync/taxcreate.php', 1).'?mainmenu=bank&leftmenu=banksync_transactions&return_state='.rawurlencode(banksyncEncodeReturnState($page, 0, $filters)));
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$clearFilters && ($massaction === 'prepost' || $action === 'bulk_post')) {
    if (!$user->hasRight('banksync', 'post') || GETPOST('token', 'alpha') !== currentToken()) accessforbidden();
    if (count($toselect) > getDolGlobalInt('MAIN_LIMIT_FOR_MASS_ACTIONS', 1000)) {
        setEventMessages($langs->trans('TooManyRecordForMassAction', getDolGlobalInt('MAIN_LIMIT_FOR_MASS_ACTIONS', 1000)), null, 'errors');
    } elseif (!empty($toselect)) {
        if (function_exists('set_time_limit')) set_time_limit(600);
        $bulkPosting = new BankSyncBulkPosting($db, $entity);
        if ($action !== 'bulk_post') $bulkPlan = $bulkPosting->plan($toselect, $user);
        elseif (GETPOST('confirm', 'alpha') === 'yes') banksyncPostingResultMessages($langs, $bulkPosting->post($toselect, $user));
    }
}

// A plain menu click right after a review leads back to where the list was left, once.
$lastReturnState = isset($_SESSION['banksync_return_state']) ? (string) $_SESSION['banksync_return_state'] : '';
unset($_SESSION['banksync_return_state']);
if ($lastReturnState !== '' && $_SERVER['REQUEST_METHOD'] === 'GET' && !array_diff(array_keys($_GET), array('mainmenu', 'leftmenu', 'idmenu'))) {
    header('Location: '.banksyncReturnToListUrl($lastReturnState));
    exit;
}
// Filters are kept in the URL, so that the browser's back button returns to the list without resending a form.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $bulkPlan === null) {
    header('Location: '.banksyncListUrl($page, $filters));
    exit;
}

list($matchJoin, $whereSql) = banksyncTransactionListFilter($db, $entity, $filters);

$totalRows = 0;
$countSql = 'SELECT COUNT(*) AS nb FROM '.$db->prefix().'banksync_transaction AS t'.(!empty($filters['filter_target']) ? $matchJoin : '').' WHERE '.$whereSql;
$countRes = $db->query($countSql);
if ($countRes) {
    $countObj = $db->fetch_object($countRes);
    $totalRows = (int) $countObj->nb;
    $db->free($countRes);
}
$totalPages = max(1, (int) ceil($totalRows / $limit));
if ($page >= $totalPages) $page = $totalPages - 1;
$offset = $page * $limit;

$sql = 'SELECT t.rowid, t.booking_date, t.value_date, t.direction, t.amount, t.currency, t.transaction_type, t.transaction_code,';
$sql .= ' t.counterparty_name, t.counterparty_account, t.reference, t.external_transaction_id, t.status, t.fk_import,';
$sql .= ' t.bank_event_type, t.dolibarr_payment_code, t.classification_confidence, t.classification_method, t.fk_bank, t.ignore_note,';
$sql .= ' a.source_account_number, a.mapping_status, a.fk_bank_account,';
$sql .= ' ba.label AS bank_account_label, ba.ref AS bank_account_ref,';
$sql .= ' bm.rowid AS match_id, bm.target_type AS match_target_type, bm.confidence AS match_confidence, bm.status AS match_status, bm.match_method AS match_method';
$sql .= ' FROM '.$db->prefix().'banksync_transaction AS t';
$sql .= ' LEFT JOIN '.$db->prefix().'banksync_account AS a ON a.rowid = t.fk_banksync_account';
$sql .= ' LEFT JOIN '.$db->prefix().'bank_account AS ba ON ba.rowid = a.fk_bank_account';
$sql .= $matchJoin;
$sql .= ' WHERE '.$whereSql;
$sql .= $db->order($sortfield.',t.rowid', $sortorder.','.$sortorder);
$sql .= $db->plimit($limit, $offset);
$resql = $db->query($sql);

$form = new Form($db);
$param = '&mainmenu=bank&leftmenu=banksync_transactions';
$filterParams = array_diff_key($filters, array('sortfield' => 1, 'sortorder' => 1));
if (!empty($filterParams)) $param .= '&'.http_build_query($filterParams);

// Dolibarr's own list layout: title bar with page navigation, then filters inside the column headers.
$title = $langs->trans('BankSyncTransactions');
llxHeader('', $title, '', '', 0, 0, '', '', '', 'bodyforlist');

print '<form method="POST" id="searchFormList" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="formfilteraction" id="formfilteraction" value="list">';
print '<input type="hidden" name="action" value="list">';
print '<input type="hidden" name="mainmenu" value="bank"><input type="hidden" name="leftmenu" value="banksync_transactions">';
print '<input type="hidden" name="sortfield" value="'.dol_escape_htmltag($sortfield).'"><input type="hidden" name="sortorder" value="'.dol_escape_htmltag($sortorder).'">';
print '<input type="hidden" name="page" value="'.$page.'">';

$scanUrl = banksyncListUrl($page, $filters).'&action=scan_candidates&token='.newToken();
$scanButton = dolGetButtonTitle($langs->trans('BankSyncScanCandidates'), '', 'fa fa-sync-alt', $scanUrl, '', $user->hasRight('banksync', 'import') ? 1 : 0);
$num = $resql ? min($db->num_rows($resql) + ($page < $totalPages - 1 ? 1 : 0), $limit + 1) : 0;
$massActions = array();
if ($bulkPlan === null && $user->hasRight('banksync', 'post')) $massActions['prepost'] = img_picto('', 'payment', 'class="pictofixedwidth"').$langs->trans('BankSyncPostNow');
if ($bulkPlan === null && BankSyncTaxCreator::canCreate($user)) $massActions['createtax'] = img_picto('', 'tax', 'class="pictofixedwidth"').$langs->trans('BankSyncTaxCreate');
$canSelect = !empty($massActions);
$massactionbutton = $canSelect ? $form->selectMassAction('', $massActions) : '';
print_barre_liste($title, $page, $_SERVER['PHP_SELF'], $param, $sortfield, $sortorder, $massactionbutton, $num, $totalRows, 'bank', 0, $scanButton, '', $limit, 0, 0, 1);

if ($bulkPlan !== null) {
    // Only what the summary shows as ready is sent on, whatever is selected in the list.
    foreach (array_keys($bulkPlan['ready']) as $id) print '<input type="hidden" name="toselect[]" value="'.$id.'">';
    $totals = array();
    foreach ($bulkPlan['ready'] as $entry) {
        $key = (string) $entry['preview']['kind'].'|'.(string) $entry['transaction']->currency;
        if (!isset($totals[$key])) $totals[$key] = array(0, 0.0);
        $totals[$key][0]++;
        $totals[$key][1] += (float) $entry['transaction']->amount;
    }
    if (!empty($totals)) {
        print '<div class="div-table-responsive-no-min"><table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('BankSyncBulkReady').'</th><th class="right">'.$langs->trans('Number').'</th><th class="right">'.$langs->trans('Amount').'</th></tr>';
        foreach ($totals as $key => $total) {
            list($kind, $currency) = explode('|', $key);
            print '<tr class="oddeven"><td>'.$langs->trans('BankSyncTarget_'.$kind).'</td><td class="right">'.$total[0].'</td><td class="right nowraponall amount">'.price($total[1]).' '.dol_escape_htmltag($currency).'</td></tr>';
        }
        print '</table></div>';
    }
    if (!empty($bulkPlan['skipped'])) {
        print '<div class="div-table-responsive-no-min"><table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('BankSyncBulkSkipped').'</th><th class="right">'.$langs->trans('Amount').'</th><th>'.$langs->trans('Reason').'</th></tr>';
        foreach ($bulkPlan['skipped'] as $id => $entry) {
            $row = $entry['transaction'];
            print '<tr class="oddeven"><td><a href="'.dol_escape_htmltag(banksyncTransactionUrl('posting', $id)).'">'.dol_escape_htmltag(banksyncDateLabel((string) $row->booking_date).' '.(string) $row->counterparty_name).'</a></td>';
            print '<td class="right nowraponall amount">'.price($row->amount).' '.dol_escape_htmltag((string) $row->currency).'</td><td>'.dol_escape_htmltag(banksyncPostingMessage($langs, $entry['reason'])).'</td></tr>';
        }
        print '</table></div>';
    }
    if (!empty($bulkPlan['ready'])) print $form->formconfirm($_SERVER['PHP_SELF'], $langs->trans('BankSyncPostConfirmTitle'), $langs->trans('BankSyncBulkConfirmQuestion', count($bulkPlan['ready'])), 'bulk_post', null, 'yes', 0, 200, 500, 1);
    else print '<div class="warning">'.$langs->trans('BankSyncBulkNothingReady').'</div>';
}

$filterValue = function ($key) use ($filters) { return dol_escape_htmltag(isset($filters[$key]) ? $filters[$key] : ''); };
$eventTypes = array();
foreach (banksyncAllowedEventTypes() as $type) $eventTypes[$type] = $langs->trans('BankSyncEventType_'.$type);
$statuses = array();
foreach (banksyncAllowedStatuses() as $status) $statuses[$status] = banksyncTransactionStatusPresentation($langs, $status)['label'];
$targetKinds = array();
foreach (array_keys(banksyncTargetFilters()) as $kind) $targetKinds[$kind] = $langs->trans($kind === 'taxes' ? 'BankSyncTargetTaxes' : 'BankSyncTarget_'.$kind);
$accountLabels = array();
$accountSql = 'SELECT a.rowid, a.provider, a.source_account_number, a.currency, ba.label, ba.ref FROM '.$db->prefix().'banksync_account AS a';
$accountSql .= ' LEFT JOIN '.$db->prefix().'bank_account AS ba ON ba.rowid = a.fk_bank_account WHERE a.entity = '.$entity.' ORDER BY a.provider, a.currency, a.rowid';
$accountRes = $db->query($accountSql);
if (!$accountRes) dol_print_error($db);
while ($accountRes && ($row = $db->fetch_object($accountRes))) {
    $label = trim((string) $row->label) !== '' ? $row->label : $row->ref;
    $accountLabels[(int) $row->rowid] = trim((string) $label) !== '' ? $label : banksyncProviderLabel((string) $row->provider).' '.$row->source_account_number.' '.$row->currency;
}
$directions = array('debit' => $langs->trans('BankSyncAllExpenses'), 'credit' => $langs->trans('BankSyncAllIncome'));

print '<div class="div-table-responsive" style="contain:inline-size"><table class="tagtable nobottomiftotal liste">';
print '<tr class="liste_titre_filter">';
if ($conf->main_checkbox_left_column) print '<td class="liste_titre center maxwidthsearch">'.$form->showFilterButtons('left').'</td>';
print '<td class="liste_titre">';
foreach (array('filter_date_from' => 'From', 'filter_date_to' => 'to') as $name => $labelKey) {
    print '<div class="nowrapfordate">'.$form->selectDate(!empty($filters[$name]) ? $db->jdate($filters[$name]) : -1, $name, 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans($labelKey)).'</div>';
}
print '</td>';
print '<td class="liste_titre">'.$form->selectarray('filter_event_type', $eventTypes, isset($filters['filter_event_type']) ? $filters['filter_event_type'] : '', 1, 0, 0, '', 0, 0, 0, '', 'maxwidth100').'</td>';
print '<td class="liste_titre"><input class="flat maxwidth50" type="text" name="filter_code" value="'.$filterValue('filter_code').'"></td>';
print '<td class="liste_titre"><input class="flat maxwidth150" type="text" name="filter_counterparty" value="'.$filterValue('filter_counterparty').'"></td>';
print '<td class="liste_titre"><input class="flat maxwidth100" type="text" name="filter_reference" value="'.$filterValue('filter_reference').'"></td>';
print '<td class="liste_titre">'.$form->selectarray('filter_account', $accountLabels, isset($filters['filter_account']) ? $filters['filter_account'] : '', 1, 0, 0, '', 0, 0, 0, '', 'maxwidth125').'</td>';
print '<td class="liste_titre right">'.$form->selectarray('filter_direction', $directions, isset($filters['filter_direction']) ? $filters['filter_direction'] : '', 1, 0, 0, '', 0, 0, 0, '', 'maxwidth125').'</td>';
print '<td class="liste_titre">'.$form->selectarray('filter_target', $targetKinds, isset($filters['filter_target']) ? $filters['filter_target'] : '', 1, 0, 0, '', 0, 0, 0, '', 'maxwidth100').'</td>';
print '<td class="liste_titre">'.$form->selectarray('filter_status', $statuses, isset($filters['filter_status']) ? $filters['filter_status'] : '', 1, 0, 0, '', 0, 0, 0, '', 'maxwidth100').'</td>';
if (!$conf->main_checkbox_left_column) print '<td class="liste_titre center maxwidthsearch">'.$form->showFilterButtons().'</td>';
print '</tr>';

$columns = array(
    array('BankSyncBookingDate', 't.booking_date', ''),
    array('BankSyncBankEventType', 't.bank_event_type', ''),
    array('BankSyncTransactionCode', 't.transaction_code', ''),
    array('BankSyncCounterparty', 't.counterparty_name', ''),
    array('BankSyncReference', 't.reference', ''),
    array('BankSyncDolibarrBankAccount', 'ba.label', ''),
    array('Amount', 't.amount', 'right '),
    array('BankSyncReconciliation', '', ''),
    array('Status', 't.status', ''),
);
print '<tr class="liste_titre">';
$checkAll = $canSelect ? $form->showCheckAddButtons('checkforselect', 1) : '';
if ($conf->main_checkbox_left_column) print getTitleFieldOfList($checkAll, 0, $_SERVER['PHP_SELF'], '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch ');
foreach ($columns as $column) print_liste_field_titre($column[0], $_SERVER['PHP_SELF'], $column[1], '', $param, '', $sortfield, $sortorder, $column[2]);
if (!$conf->main_checkbox_left_column) print getTitleFieldOfList($checkAll, 0, $_SERVER['PHP_SELF'], '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch ');
print '</tr>';

$listMatcher = new BankSyncCandidateMatcher($db, $entity);
$rows = array();
if ($resql) {
    while ($obj = $db->fetch_object($resql)) $rows[(int) $obj->rowid] = $obj;
    $db->free($resql);
}
$num = count($rows);
$returnRow = GETPOSTINT('return_row');
$standInPosition = ($returnRow > 0 && $num > 0 && !isset($rows[$returnRow])) ? min(max(0, GETPOSTINT('return_pos')), $num - 1) : -1;
// Keeps the row that is returned to clear of the fixed top menu, with some context above it.
$scrollStyle = ' style="scroll-margin-top:35vh"';
if ($num > 0) {
    $position = -1;
    foreach ($rows as $obj) {
        $position++;
        if ($position === $standInPosition) print '<tr id="banksync-tx-'.$returnRow.'"'.$scrollStyle.'></tr>';
        // Selectable is what the posting preview would open for as well.
        $selectable = isset($massActions['prepost']) && ((string) $obj->status === 'matched' || ((string) $obj->bank_event_type === 'bank_fee' && !in_array((string) $obj->status, array('posted', 'ignored'), true)));
        if (isset($massActions['createtax']) && BankSyncTaxCreator::whyNot($obj) === '' && $listMatcher->looksLikeTax($obj)) $selectable = true;
        $checkbox = '<td class="nowrap center">'.($selectable ? '<input id="cb'.(int) $obj->rowid.'" class="flat checkforselect" type="checkbox" name="toselect[]" value="'.(int) $obj->rowid.'">' : '').'</td>';
        print '<tr id="banksync-tx-'.(int) $obj->rowid.'" class="oddeven"'.$scrollStyle.'>'.($conf->main_checkbox_left_column ? $checkbox : '').'<td class="nowrap">'.dol_escape_htmltag(banksyncDateLabel((string) $obj->booking_date)).'</td><td>';
        $eventType = !empty($obj->bank_event_type) ? $obj->bank_event_type : 'other';
        print dol_escape_htmltag($langs->trans('BankSyncEventType_'.$eventType));
        if (!empty($obj->dolibarr_payment_code)) print '<br><span class="opacitymedium small">'.dol_escape_htmltag($obj->dolibarr_payment_code).'</span>';
        print '</td><td title="'.dol_escape_htmltag($obj->transaction_type).'">'.dol_escape_htmltag($obj->transaction_code).'</td>';
        print '<td>'.dol_escape_htmltag($obj->counterparty_name);
        if (!empty($obj->counterparty_account)) print '<br><span class="opacitymedium small">'.dol_escape_htmltag($obj->counterparty_account).'</span>';
        print '</td><td>'.dol_escape_htmltag($obj->reference).'</td><td>';
        if (!empty($obj->fk_bank_account)) {
            $bankLabel = trim((string) $obj->bank_account_label);
            if ($bankLabel === '') $bankLabel = trim((string) $obj->bank_account_ref);
            print dol_escape_htmltag($bankLabel);
        } else {
            print '<a href="'.dol_buildpath('/banksync/accounts.php', 1).'?mainmenu=bank&leftmenu=banksync_accounts" class="error">'.$langs->trans('BankSyncUnmapped').'</a>';
        }
        if (!empty($obj->source_account_number)) print '<br><span class="opacitymedium small">'.dol_escape_htmltag($obj->source_account_number).'</span>';
        print '</td><td class="right nowrap">'.price($obj->amount).' '.dol_escape_htmltag($obj->currency).'</td><td>';

        $returnState = banksyncEncodeReturnState($page, (int) $obj->rowid, $filters, $position);
        $reconcileUrl = dol_buildpath('/banksync/reconcile.php', 1).'?mainmenu=bank&leftmenu=banksync_transactions&id='.(int) $obj->rowid.'&return_state='.rawurlencode($returnState);
        if ((string) $obj->status === 'ignored') {
            print '<a class="small" href="'.dol_escape_htmltag($reconcileUrl).'">'.$langs->trans('BankSyncReview').'</a>';
        } elseif ($eventType === 'bank_fee') {
            print '<span class="badge badge-status4">'.$langs->trans('BankSyncTarget_bank_fee').'</span><br><a class="small" href="'.dol_escape_htmltag($reconcileUrl).'">'.$langs->trans('BankSyncReview').'</a>';
        } elseif (!empty($obj->match_id)) {
            $targetKey = 'BankSyncTarget_'.(string) $obj->match_target_type;
            $targetLabel = $langs->trans($targetKey);
            if ($targetLabel === $targetKey) $targetLabel = (string) $obj->match_target_type;
            $confidence = (int) $obj->match_confidence;
            $cp = banksyncListConfidencePresentation($langs, $confidence);
            $manual = ((string) $obj->match_method === 'manual');
            if ((string) $obj->match_status === 'confirmed') {
                print '<span class="badge badge-status4" style="white-space:normal">'.dol_escape_htmltag($targetLabel).' — '.($manual ? $langs->trans('BankSyncManual') : $confidence.'%').'</span>';
                print '<br><span class="small opacitymedium">'.$langs->trans('BankSyncMatchConfirmedStatus').'</span>';
            } elseif ((string) $obj->match_status === 'posted') {
                print '<span class="badge badge-status6" style="white-space:normal">'.dol_escape_htmltag($targetLabel).' — '.($manual ? $langs->trans('BankSyncManual') : $confidence.'%').'</span>';
                print '<br><span class="small opacitymedium">'.$langs->trans('BankSyncMatchPostedStatus').'</span>';
            } else {
                print '<span class="badge '.dol_escape_htmltag($cp['class']).'" style="white-space:normal">'.dol_escape_htmltag($targetLabel).' — '.$confidence.'%</span>';
                print '<br><span class="small opacitymedium">'.dol_escape_htmltag($cp['label']).'</span>';
            }
            print '<br><a class="small" href="'.dol_escape_htmltag($reconcileUrl).'">'.$langs->trans('BankSyncReview').'</a>';
        } else {
            $mapped = $listMatcher->mappedTarget($obj);
            if ($mapped) print '<span class="badge badge-status0" style="white-space:normal">'.dol_escape_htmltag($langs->trans('BankSyncTarget_'.$mapped['target_type'])).'</span><br>';
            print '<a href="'.dol_escape_htmltag($reconcileUrl).'">'.$langs->trans('BankSyncFindCandidates').'</a>';
        }
        print '</td><td>';
        $sp = banksyncTransactionStatusPresentation($langs, (string) $obj->status);
        print '<span class="badge '.dol_escape_htmltag($sp['class']).'">'.dol_escape_htmltag($sp['label']).'</span>';
        if ((string) $obj->status === 'ignored' && trim((string) $obj->ignore_note) !== '') print '<br><span class="small opacitymedium">'.dol_escape_htmltag((string) $obj->ignore_note).'</span>';
        print '</td>'.($conf->main_checkbox_left_column ? '' : $checkbox).'</tr>';
    }
}

if ($num === 0) print '<tr><td colspan="10"><span class="opacitymedium">'.$langs->trans('BankSyncNoTransactions').'</span></td></tr>';
print '</table></div></form>';

llxFooter();
$db->close();
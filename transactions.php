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
require_once __DIR__.'/class/banksyncassigner.class.php';
require_once __DIR__.'/class/banksynctransactioncard.class.php';

$langs->loadLangs(array('banks', 'bills', 'banksync@banksync'));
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

/** Tells whether a sent form changes what the list shows. */
function banksyncFilterHash(array $filters)
{
    return md5((string) json_encode(array_diff_key($filters, array('sortfield' => 1, 'sortorder' => 1, 'limit' => 1))));
}

/** Previous month, quarter and year, as label key => first and last day. */
function banksyncDatePresets()
{
    $now = dol_getdate(dol_now(), true);
    $year = (int) $now['year'];
    $month = (int) $now['mon'];
    $day = function ($y, $m, $d) { return dol_print_date(dol_mktime(12, 0, 0, $m, $d, $y, 'gmt'), '%Y-%m-%d', 'gmt'); };
    $range = function ($y, $m, $months) use ($day) {
        $last = dol_time_plus_duree(dol_mktime(12, 0, 0, $m, 1, $y, 'gmt'), $months, 'm') - 86400;
        return array($day($y, $m, 1), dol_print_date($last, '%Y-%m-%d', 'gmt'));
    };
    $previous = dol_get_prev_month($month, $year);
    $quarter = intdiv($month - 1, 3);
    return array(
        'BankSyncPreviousMonth' => $range((int) $previous['year'], (int) $previous['month'], 1),
        'BankSyncPreviousQuarter' => $quarter > 0 ? $range($year, $quarter * 3 - 2, 3) : $range($year - 1, 10, 3),
        'BankSyncPreviousYear' => $range($year - 1, 1, 12),
    );
}

/** What speaks for a suggestion; the matcher keeps its reasons in the method. */
function banksyncMatchReasons($langs, $match)
{
    if (strpos((string) $match->match_method, 'auto:') !== 0) return (string) $match->match_method === 'manual' ? $langs->trans('BankSyncReason_manual') : '';
    $labels = array();
    foreach (array_slice(explode('+', substr((string) $match->match_method, 5)), 0, 2) as $code) {
        $key = 'BankSyncReason_'.$code;
        // The column cuts a long list of codes, which can leave half a code at the end.
        if ($langs->trans($key) !== $key) $labels[] = $langs->trans($key);
    }
    return implode(', ', $labels);
}

$page = max(0, GETPOSTISSET('pageplusone') ? GETPOSTINT('pageplusone') - 1 : GETPOSTINT('page'));
$limit = GETPOSTINT('limit') > 0 ? GETPOSTINT('limit') : (int) $conf->liste_limit;
$entity = (int) $conf->entity;
$action = GETPOST('action', 'aZ09');

$filters = banksyncNormalizeReturnFilters(array(
    'filter_date_from' => banksyncDateFilterInput('filter_date_from'),
    'filter_date_to' => banksyncDateFilterInput('filter_date_to'),
    'filter_tab' => GETPOST('filter_tab', 'aZ09'),
    'filter_q' => GETPOST('filter_q', 'alphanohtml'),
    'filter_bank' => GETPOST('filter_bank', 'aZ09'),
    'filter_direction' => GETPOST('filter_direction', 'aZ09'),
    'filter_event_type' => GETPOST('filter_event_type', 'alpha'),
    'filter_target' => GETPOST('filter_target', 'aZ09'),
    'filter_status' => GETPOST('filter_status', 'alpha'),
    'sortfield' => GETPOST('sortfield', 'aZ09comma'),
    'sortorder' => strtoupper(GETPOST('sortorder', 'aZ09')),
    'limit' => $limit !== (int) $conf->liste_limit ? $limit : '',
));
$clearFilters = GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter.x', 'alpha') || GETPOST('button_removefilter', 'alpha');
if ($clearFilters) $filters = array_intersect_key($filters, array('sortfield' => 1, 'sortorder' => 1, 'limit' => 1));
if ($clearFilters || GETPOST('button_search_x', 'alpha') || GETPOST('button_search.x', 'alpha') || GETPOST('button_search', 'alpha')) $page = 0;
// The Enter key sends the form without naming a button.
if (GETPOSTISSET('filters_shown') && GETPOST('filters_shown', 'aZ09') !== banksyncFilterHash($filters)) $page = 0;
$sortfield = isset($filters['sortfield']) ? $filters['sortfield'] : 't.booking_date';
$sortorder = isset($filters['sortorder']) ? $filters['sortorder'] : 'DESC';
$list = new BankSyncTransactionList($db, $entity, $filters, $user->hasRight('banque', 'lire'));

if ($action === 'scan_candidates') {
    if (!$user->hasRight('banksync', 'import') || GETPOST('token', 'alpha') !== currentToken()) accessforbidden();
    try {
        $matcher = new BankSyncCandidateMatcher($db, $entity);
        if (function_exists('set_time_limit')) set_time_limit(600);
        list($scanJoin, $scanWhere) = $list->stagedFilter();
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

// Assigning the money means the payment is made: the match is approved and, unless the setup keeps posting apart, posted.
$assignIds = GETPOSTINT('assign') > 0 ? array(GETPOSTINT('assign')) : array();
if (GETPOST('confirmmassaction', 'alpha') && GETPOST('massaction', 'aZ09') === 'assign' && !$clearFilters) $assignIds = array_map('intval', GETPOST('toselect', 'array:int'));
$recordId = GETPOSTINT('record');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($assignIds || $recordId > 0)) {
    if (GETPOST('token', 'alpha') !== currentToken()) accessforbidden();
    if (!$user->hasRight('banksync', $recordId > 0 ? 'post' : 'import')) accessforbidden();
    if (function_exists('set_time_limit')) set_time_limit(600);
    $assigner = new BankSyncAssigner($db, $entity);
    $assigned = array();
    $unclear = array();
    foreach ($assignIds as $id) {
        try {
            if ($assigner->assign($id, GETPOST('suggestion_'.(int) $id, 'alphanohtml'), $user)) $assigned[] = (int) $id;
            else $unclear[] = (int) $id;
        } catch (Exception $e) {
            $unclear[] = (int) $id;
            setEventMessages($langs->trans('BankSyncMatchActionFailed', $langs->transnoentitiesnoconv($e->getMessage())), null, 'errors');
        }
    }
    $post = $recordId > 0 ? array($recordId) : (BankSyncBulkPosting::mode() !== BankSyncBulkPosting::MODE_MANUAL ? $assigned : array());
    $result = $assigner->post($post, $user);
    banksyncPostingResultMessages($langs, $result);
    if ($assigned && empty($result['posted'])) setEventMessages($langs->trans('BankSyncAssigned', count($assigned)), null, 'mesgs');
    if ($unclear) setEventMessages($langs->trans('BankSyncAssignUnclear', count($unclear)), null, 'warnings');
    if ($unclear && count($assignIds) === 1) {
        // One transaction that needs a decision opens right away.
        header('Location: '.banksyncTransactionUrl('reconcile', $unclear[0]).'&return_state='.rawurlencode(banksyncEncodeReturnState($page, $unclear[0], $filters)));
        exit;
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

$counts = $list->counts();
$totalRows = $list->total();
$totalPages = max(1, (int) ceil($totalRows / $limit));
if ($page >= $totalPages) $page = $totalPages - 1;
$rows = $list->rows($sortfield, $sortorder, $limit, $page * $limit);

$form = new Form($db);
$param = '&mainmenu=bank&leftmenu=banksync_transactions';
$filterParams = array_diff_key($filters, array('sortfield' => 1, 'sortorder' => 1));
if (!empty($filterParams)) $param .= '&'.http_build_query($filterParams);

// Dolibarr's own list, with the accounts, the filters and the tabs above the table instead of in its header.
$title = $langs->trans('BankSyncTransactions');
llxHeader('', $title, '', '', 0, 0, '', array('/banksync/css/banksync.css'), '', 'bodyforlist');

print '<form method="POST" id="searchFormList" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="formfilteraction" id="formfilteraction" value="list">';
print '<input type="hidden" name="action" value="list">';
print '<input type="hidden" name="mainmenu" value="bank"><input type="hidden" name="leftmenu" value="banksync_transactions">';
print '<input type="hidden" name="sortfield" value="'.dol_escape_htmltag($sortfield).'"><input type="hidden" name="sortorder" value="'.dol_escape_htmltag($sortorder).'">';
print '<input type="hidden" name="page" value="'.$page.'">';
print '<input type="hidden" name="filters_shown" value="'.banksyncFilterHash($filters).'">';
foreach (array('filter_tab', 'filter_bank', 'filter_direction') as $name) print '<input type="hidden" name="'.$name.'" value="'.dol_escape_htmltag(isset($filters[$name]) ? $filters[$name] : '').'">';

$scanUrl = banksyncListUrl($page, $filters).'&action=scan_candidates&token='.newToken();
$scanButton = dolGetButtonTitle($langs->trans('BankSyncScanCandidates'), '', 'fa fa-sync-alt', $scanUrl, '', $user->hasRight('banksync', 'import') ? 1 : 0);
$num = min(count($rows) + ($page < $totalPages - 1 ? 1 : 0), $limit + 1);
$massActions = array();
$canAssign = $bulkPlan === null && $user->hasRight('banksync', 'import');
if ($canAssign) $massActions['assign'] = img_picto('', 'check', 'class="pictofixedwidth"').$langs->trans('BankSyncAssign');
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

$tab = BankSyncTransactionList::tabOf($filters);
// A link that changes some of the filters and keeps the others.
$filterUrl = function (array $change) use ($filters) {
    return dol_escape_htmltag(banksyncListUrl(0, array_merge($filters, $change)));
};

// Accounts
$overview = $list->accounts();
$selectedBank = isset($filters['filter_bank']) ? $filters['filter_bank'] : '';
$accountCard = function ($value, $name, $balance, $note, $noteClass) use ($filterUrl, $selectedBank) {
    print '<a class="banksync-account'.($selectedBank === (string) $value ? ' selected' : '').'" href="'.$filterUrl(array('filter_bank' => (string) $value)).'">';
    print '<span class="opacitymedium">'.$name.'</span><span class="banksync-balance">'.$balance.'</span><span class="small '.$noteClass.'">'.$note.'</span></a>';
};
print '<div class="banksync-accounts">';
$accountCard('', $langs->trans('BankSyncAllAccounts'), $langs->trans('BankSyncTodoCount', $overview['todo']), $langs->trans('BankSyncAllAccountsTogether'), 'opacitymedium');
foreach ($overview['accounts'] as $id => $entry) {
    $account = $entry['account'];
    $balance = $user->hasRight('banque', 'lire') ? '<span class="inline-block" title="'.dol_escape_htmltag($langs->trans('BankSyncBalanceHelp')).'">'.BankSyncTransactionCard::money($account->solde(1), (string) $account->currency_code).'</span>' : '&nbsp;';
    $accountCard($id, dol_escape_htmltag(trim((string) $account->label) !== '' ? $account->label : $account->ref), $balance, $entry['todo'] > 0 ? $langs->trans('BankSyncWaiting', $entry['todo']) : $langs->trans('BankSyncNothingWaiting'), $entry['todo'] > 0 ? 'warning' : 'opacitymedium');
}
if ($overview['unmapped'] > 0) $accountCard(BankSyncTransactionList::UNMAPPED, $langs->trans('BankSyncUnmapped'), '&nbsp;', $langs->trans('BankSyncWaiting', $overview['unmapped']), 'warning');
print '</div>';

// Filters
$eventTypes = array();
foreach (banksyncAllowedEventTypes() as $type) $eventTypes[$type] = $langs->trans('BankSyncEventType_'.$type);
$targetKinds = array();
foreach (array_keys(banksyncTargetFilters()) as $kind) $targetKinds[$kind] = $langs->trans($kind === 'taxes' ? 'BankSyncTargetTaxes' : 'BankSyncTarget_'.$kind);
$statuses = array();
foreach (banksyncAllowedStatuses() as $status) $statuses[$status] = $langs->trans('BankSyncTransactionStatus_'.$status);
$filterSelect = function ($name, array $options, $labelKey) use ($form, $filters, $langs) {
    return $form->selectarray($name, $options, isset($filters[$name]) ? $filters[$name] : '', $langs->trans($labelKey), 0, 0, '', 0, 0, 0, '', 'maxwidth200');
};
print '<div class="banksync-filters"><div>';
print '<input class="flat banksync-search" type="search" name="filter_q" value="'.dol_escape_htmltag(isset($filters['filter_q']) ? $filters['filter_q'] : '').'" placeholder="'.dol_escape_htmltag($langs->trans('BankSyncSearchPlaceholder')).'" aria-label="'.dol_escape_htmltag($langs->trans('Search')).'">';
print '<span class="banksync-direction">';
foreach (array('' => 'All', 'credit' => 'BankSyncIncoming', 'debit' => 'BankSyncOutgoing') as $value => $labelKey) {
    $isShown = (isset($filters['filter_direction']) ? $filters['filter_direction'] : '') === (string) $value;
    print '<a'.($isShown ? ' class="selected"' : '').' href="'.$filterUrl(array('filter_direction' => (string) $value)).'">'.$langs->trans($labelKey).'</a>';
}
print '</span></div><div>';
foreach (array('filter_date_from' => 'BankSyncDateFrom', 'filter_date_to' => 'BankSyncDateTo') as $name => $labelKey) {
    print '<span class="nowrapfordate">'.$form->selectDate(!empty($filters[$name]) ? $db->jdate($filters[$name]) : -1, $name, 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans($labelKey)).'</span>';
}
foreach (banksyncDatePresets() as $labelKey => $range) print '<a href="'.$filterUrl(array('filter_date_from' => $range[0], 'filter_date_to' => $range[1])).'">'.$langs->trans($labelKey).'</a>';
print '</div><div>';
print $filterSelect('filter_event_type', $eventTypes, 'BankSyncBankEventType');
print $filterSelect('filter_target', $targetKinds, 'BankSyncReconciliation');
print $filterSelect('filter_status', $statuses, 'Status');
print '<span class="banksync-end">'.$form->showFilterButtons().'</span></div></div>';

// Tabs
$head = array();
foreach (array(BankSyncTransactionList::TAB_TODO => 'BankSyncTabTodo', BankSyncTransactionList::TAB_DONE => 'BankSyncTabDone', BankSyncTransactionList::TAB_IGNORED => 'BankSyncTabIgnored', BankSyncTransactionList::TAB_ALL => 'All') as $key => $labelKey) {
    $head[] = array(html_entity_decode($filterUrl(array('filter_tab' => $key, 'filter_status' => ''))), $langs->trans($labelKey).'<span class="badge marginleftonlyshort">'.$counts[$key].'</span>', $key);
}
print dol_get_fiche_head($head, $tab, '', -1, '');

$columns = array(
    array('Date', 't.booking_date', ''),
    array('BankSyncCounterparty', 't.counterparty_name', ''),
    array('BankSyncDocument', '', ''),
    array('Amount', 't.amount', 'right '),
    array('BankSyncTabTodo', 't.status', 'right '),
);
print '<div class="div-table-responsive" style="contain:inline-size"><table class="tagtable nobottomiftotal liste">';
print '<tr class="liste_titre">';
$checkAll = $canSelect ? $form->showCheckAddButtons('checkforselect', 1) : '';
$checkTitle = getTitleFieldOfList($checkAll, 0, $_SERVER['PHP_SELF'], '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch ');
if ($conf->main_checkbox_left_column) print $checkTitle;
foreach ($columns as $column) print_liste_field_titre($column[0], $_SERVER['PHP_SELF'], $column[1], '', $param, '', $sortfield, $sortorder, $column[2]);
if (!$conf->main_checkbox_left_column) print $checkTitle;
print '</tr>';

$listMatcher = new BankSyncCandidateMatcher($db, $entity);
$targets = new BankSyncManualSearch($db, $entity);
$num = count($rows);
$returnRow = GETPOSTINT('return_row');
$isReturnRowShown = false;
foreach ($rows as $row) if (!$row->native && (int) $row->rowid === $returnRow) $isReturnRowShown = true;
$standInPosition = ($returnRow > 0 && $num > 0 && !$isReturnRowShown) ? min(max(0, GETPOSTINT('return_pos')), $num - 1) : -1;
// Keeps the row that is returned to clear of the fixed top menu, with some context above it.
$scrollStyle = ' style="scroll-margin-top:35vh"';
foreach ($rows as $position => $row) {
    $id = (int) $row->rowid;
    if ($position === $standInPosition) print '<tr id="banksync-tx-'.$returnRow.'"'.$scrollStyle.'></tr>';
    $isNative = (bool) $row->native;
    $suggestion = $canAssign ? BankSyncTransactionList::assignable($row) : null;
    $selectable = false;
    $documents = '';
    $note = '';
    $todo = '';
    if ($isNative) {
        $label = (string) $row->label;
        // Dolibarr stores the label of its own entries as a translation key in brackets.
        if (preg_match('/^\((.+)\)$/', $label, $reg)) $label = $langs->transnoentitiesnoconv($reg[1]);
        $partner = $row->partners ? implode(', ', $row->partners) : $label;
        $url = DOL_URL_ROOT.'/compta/bank/line.php?rowid='.$id.'&save_lastsearch_values=1';
        $details = $row->partners ? $label : '';
        $links = array();
        foreach ($row->documents as $document) {
            $links[] = in_array($document[0], array('customer_invoice', 'supplier_invoice'), true) ? BankSyncTransactionCard::targetLink($db, $document[0], $document[1], '#'.$document[1], '') : BankSyncTransactionCard::nativeLink($db, $document[0], $document[1], '');
        }
        $documents = implode('<br>', $links);
        $note = $langs->trans('BankSyncRecordedInDolibarr');
        $todo = '<span class="badge badge-status4">'.$langs->trans('BankSyncTabDone').'</span>';
    } else {
        $eventType = !empty($row->bank_event_type) ? (string) $row->bank_event_type : 'other';
        $eventLabel = $langs->transnoentitiesnoconv('BankSyncEventType_'.$eventType);
        $status = (string) $row->status;
        $partner = trim((string) $row->counterparty_name) !== '' ? (string) $row->counterparty_name : $eventLabel;
        $details = implode(' · ', array_filter(array(trim($eventLabel.' '.$row->transaction_code), trim((string) $row->reference)), 'strlen'));
        $returnState = banksyncEncodeReturnState($page, $id, $filters, $position);
        $url = banksyncTransactionUrl('reconcile', $id).'&return_state='.rawurlencode($returnState);
        $isSuggested = $row->matches && (string) $row->matches[0]->status === 'suggested';
        // Everything that is decided, but only the best of the suggestions.
        $shownMatches = $suggestion ? array($suggestion) : ($isSuggested ? array_slice($row->matches, 0, 1) : $row->matches);
        $links = array();
        foreach ($status === 'ignored' ? array() : $shownMatches as $match) {
            $type = (string) $match->target_type;
            $ref = '#'.(int) $match->target_id;
            $targetUrl = '';
            if (!in_array($type, array(BankSyncMatchManager::TARGET_CUSTOMER_INVOICE, BankSyncMatchManager::TARGET_SUPPLIER_INVOICE), true)) {
                $target = $targets->fetchTarget($type, (int) $match->target_id, $id);
                $ref = $langs->transnoentitiesnoconv('BankSyncTarget_'.$type).($target ? ': '.$target['label'] : '');
                $targetUrl = $target ? (string) $target['url'] : '';
            }
            $links[] = BankSyncTransactionCard::targetLink($db, $type, (int) $match->target_id, $ref, $targetUrl);
        }
        $documents = implode('<br>', $links);
        if ($status === 'ignored') {
            $note = dol_escape_htmltag((string) $row->ignore_note);
        } elseif ($eventType === 'bank_fee') {
            $documents = $langs->trans('BankSyncTarget_bank_fee');
        } elseif ($isSuggested) {
            $note = $shownMatches[0]->confidence.'% '.banksyncMatchReasons($langs, $shownMatches[0]);
            $more = count($row->matches) - 1;
            if ($more > 0) $note .= '<br>'.$langs->trans('BankSyncMoreSuggestions', $more);
        } elseif (!$row->matches) {
            $mapped = $status === 'new' ? $listMatcher->mappedTarget($row) : null;
            $documents = '<span class="opacitymedium">'.$langs->trans($mapped ? 'BankSyncTarget_'.$mapped['target_type'] : 'BankSyncNoSuggestion').'</span>';
        } elseif ($status === 'partially_matched') {
            $assigned = 0.0;
            foreach ($row->matches as $match) $assigned += (float) $match->allocated_amount;
            $note = $langs->trans('BankSyncStillOpen', BankSyncTransactionCard::money(max(0, abs((float) $row->amount) - $assigned), (string) $row->currency));
        } elseif ($status === 'matched') {
            $note = $langs->trans('BankSyncNotRecordedYet');
        }
        if ($status === 'posted') $todo = '<span class="badge badge-status4">'.$langs->trans('BankSyncTabDone').'</span>';
        elseif ($status === 'ignored') $todo = '<span class="badge badge-status0">'.$langs->trans('BankSyncTabIgnored').'</span>';
        elseif ($suggestion) $todo = '<button type="submit" class="banksync-do" name="assign" value="'.$id.'">'.$langs->trans('BankSyncAssign').'</button><input type="hidden" name="suggestion_'.$id.'" value="'.dol_escape_htmltag($suggestion->target_type.':'.(int) $suggestion->target_id).'">';
        elseif ($status === 'matched' && $bulkPlan === null && $user->hasRight('banksync', 'post')) $todo = '<button type="submit" class="banksync-do" name="record" value="'.$id.'">'.$langs->trans($eventType === 'bank_fee' ? 'BankSyncPostFee' : 'BankSyncRecordPayment').'</button>';
        else $todo = '<a class="banksync-do banksync-choose" href="'.dol_escape_htmltag($url).'">'.$langs->trans($status === 'matched' ? 'BankSyncReview' : 'BankSyncChoose').'</a>';
        // Selectable is what one of the mass actions can work with.
        $selectable = $suggestion || (isset($massActions['prepost']) && ($status === 'matched' || ($eventType === 'bank_fee' && !in_array($status, array('posted', 'ignored'), true))));
        if (isset($massActions['createtax']) && BankSyncTaxCreator::whyNot($row) === '' && $listMatcher->looksLikeTax($row)) $selectable = true;
    }

    $checkbox = '<td class="nowrap center">'.($selectable ? '<input id="cb'.$id.'" class="flat checkforselect" type="checkbox" name="toselect[]" value="'.$id.'">' : '').'</td>';
    print '<tr'.($isNative ? '' : ' id="banksync-tx-'.$id.'"').' class="oddeven"'.$scrollStyle.'>'.($conf->main_checkbox_left_column ? $checkbox : '');
    $bankLabel = trim((string) $row->bank_account_label) !== '' ? (string) $row->bank_account_label : (string) $row->bank_account_ref;
    print '<td class="nowraponall">'.dol_escape_htmltag(banksyncDateLabel((string) $row->booking_date)).'<br>';
    if (!empty($row->fk_bank_account)) print '<span class="opacitymedium small">'.dol_escape_htmltag($bankLabel).'</span>';
    else print '<a href="'.dol_buildpath('/banksync/accounts.php', 1).'?mainmenu=bank&leftmenu=banksync_accounts" class="error small">'.$langs->trans('BankSyncUnmapped').'</a>';
    $isIncoming = (float) $row->amount > 0;
    print '</td><td><div class="banksync-partner"><span class="banksync-arrow fas '.($isIncoming ? 'fa-arrow-right banksync-in' : 'fa-arrow-left').'" title="'.dol_escape_htmltag($langs->trans($isIncoming ? 'BankSyncIncoming' : 'BankSyncOutgoing')).'"></span>';
    print '<div><a href="'.dol_escape_htmltag($url).'"'.(!$isNative && !empty($row->counterparty_account) ? ' title="'.dol_escape_htmltag((string) $row->counterparty_account).'"' : '').'>'.dol_escape_htmltag($partner).'</a>';
    if (trim($details) !== '') print '<br><span class="opacitymedium small">'.dol_escape_htmltag($details).'</span>';
    print '</div></div></td><td>'.$documents.($note !== '' ? ($documents !== '' ? '<br>' : '').'<span class="opacitymedium small">'.$note.'</span>' : '').'</td>';
    print '<td class="right nowraponall"><span class="amount">'.BankSyncTransactionCard::money($row->amount, (string) $row->currency).'</span></td><td class="right nowraponall">'.$todo.'</td>';
    print ($conf->main_checkbox_left_column ? '' : $checkbox).'</tr>';
}

if ($num === 0) print '<tr><td colspan="6"><span class="opacitymedium">'.$langs->trans($counts[BankSyncTransactionList::TAB_ALL] > 0 || $tab !== BankSyncTransactionList::TAB_TODO ? 'BankSyncNothingHere' : 'BankSyncNoTransactions').'</span></td></tr>';
print '</table></div>';
print dol_get_fiche_end();
print '</form>';

llxFooter();
$db->close();

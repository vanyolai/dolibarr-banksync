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

require_once __DIR__.'/lib/banksync.lib.php';
require_once __DIR__.'/class/banksyncschema.class.php';
require_once __DIR__.'/class/banksyncmatchmanager.class.php';
require_once __DIR__.'/class/banksynccandidatematcher.class.php';
require_once __DIR__.'/class/banksyncmanualsearch.class.php';
require_once __DIR__.'/class/banksynctransactionignorer.class.php';

$langs->load('banksync@banksync');

if (!isModEnabled('banksync')) accessforbidden('BankSync module is not enabled.');
if (!$user->hasRight('banksync', 'read')) accessforbidden();

try {
    BankSyncSchema::ensure($db);
} catch (Exception $e) {
    setEventMessages($langs->trans('BankSyncSchemaMigrationFailed', $e->getMessage()), null, 'errors');
}

function banksyncReconcileUrl($transactionId, $returnState = '')
{
    $params = array('mainmenu' => 'bank', 'leftmenu' => 'banksync_transactions', 'id' => (int) $transactionId);
    if (trim((string) $returnState) !== '') $params['return_state'] = (string) $returnState;
    return dol_buildpath('/banksync/reconcile.php', 1).'?'.http_build_query($params);
}

/** Several payments may share a target, but together they cannot take more than its open balance. */
function banksyncCheckAllocation(BankSyncManualSearch $search, $targetType, $targetId, $amount, $transactionId)
{
    $target = $search->fetchTarget($targetType, $targetId, $transactionId);
    if (!$target) return;
    $amount = (float) price2num($amount);
    if ($amount * (float) $target['remaining_amount'] < 0) throw new RuntimeException('BankSyncAllocationWrongSign');
    if (abs($search->reservedAmount((int) $targetId)) <= 0.00001) return;
    if (!BankSyncMatchManager::allocationFits($amount, (float) $target['remaining_amount'])) throw new RuntimeException('BankSyncAllocationTakenElsewhere');
}

function banksyncCompactDecimalInput($value)
{
    $value = trim((string) $value);
    if ($value === '' || strpos($value, '.') === false) return $value;
    $value = rtrim(rtrim($value, '0'), '.');
    return ($value === '' || $value === '-0') ? '0' : $value;
}

$entity = (int) $conf->entity;
$transactionId = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');
$returnState = GETPOST('return_state', 'alphanohtml');
if ($transactionId <= 0) accessforbidden('Missing transaction id.');
// Lets the plain menu link lead back to the same place in the list as well.
if ($returnState !== '') $_SESSION['banksync_return_state'] = $returnState;

$matchManager = new BankSyncMatchManager($db, $entity);
$matcher = new BankSyncCandidateMatcher($db, $entity);
$manualSearch = new BankSyncManualSearch($db, $entity);
$transaction = $matcher->fetchTransaction($transactionId);
if (!$transaction) accessforbidden('BankSync transaction not found.');

$manualType = GETPOST('manual_type', 'alpha');
$manualQuery = GETPOST('manual_q', 'alphanohtml');
$manualRequested = GETPOSTINT('manual_search') > 0;
$isIgnored = (string) $transaction->status === BankSyncTransactionIgnorer::STATUS_IGNORED;
if ($manualType === '' && (string) $transaction->bank_event_type === 'internal_transfer') $manualType = BankSyncMatchManager::TARGET_INTERNAL_TRANSFER;
if ($manualType === '') {
    $isCredit = ((string) $transaction->direction === 'credit' || (float) $transaction->amount > 0);
    $manualType = $isCredit ? BankSyncMatchManager::TARGET_CUSTOMER_INVOICE : BankSyncMatchManager::TARGET_SUPPLIER_INVOICE;
}

if (in_array($action, array('confirm', 'reject', 'refresh', 'manual_confirm', 'ignore', 'restore'), true) && !$user->hasRight('banksync', 'import')) accessforbidden();

try {
    if ($action === 'ignore') {
        (new BankSyncTransactionIgnorer($db, $entity))->ignore($transactionId, GETPOST('ignore_note', 'alphanohtml'), $user->id);
        setEventMessages($langs->trans('BankSyncIgnoreDone'), null, 'mesgs');
        header('Location: '.banksyncReconcileUrl($transactionId, $returnState)); exit;
    }
    if ($action === 'restore') {
        (new BankSyncTransactionIgnorer($db, $entity))->restore($transactionId);
        setEventMessages($langs->trans('BankSyncRestoreDone'), null, 'mesgs');
        header('Location: '.banksyncReconcileUrl($transactionId, $returnState)); exit;
    }
    if ($isIgnored && in_array($action, array('confirm', 'reject', 'refresh', 'manual_confirm'), true)) throw new RuntimeException('BankSyncPostingTransactionIgnored');
    if ($action === 'confirm') {
        foreach ($matchManager->getForTransaction($transactionId) as $match) {
            if ((int) $match->rowid !== GETPOSTINT('match_id')) continue;
            $requested = GETPOST('allocated_amount', 'alphanohtml');
            banksyncCheckAllocation($manualSearch, (string) $match->target_type, (int) $match->target_id, $requested !== '' ? $requested : $match->allocated_amount, $transactionId);
        }
        $matchManager->setStatus(GETPOSTINT('match_id'), 'confirmed', $user->id, $transactionId, GETPOST('allocated_amount', 'alphanohtml'));
        setEventMessages($langs->trans('BankSyncMatchConfirmed'), null, 'mesgs');
        header('Location: '.banksyncReconcileUrl($transactionId, $returnState)); exit;
    }
    if ($action === 'reject') {
        $matchManager->setStatus(GETPOSTINT('match_id'), 'rejected', $user->id, $transactionId);
        setEventMessages($langs->trans('BankSyncMatchRejected'), null, 'mesgs');
        header('Location: '.banksyncReconcileUrl($transactionId, $returnState)); exit;
    }
    if ($action === 'refresh') {
        $matcher->refreshSuggestions($transactionId, $user->id);
        setEventMessages($langs->trans('BankSyncCandidatesRefreshed'), null, 'mesgs');
        header('Location: '.banksyncReconcileUrl($transactionId, $returnState)); exit;
    }
    if ($action === 'manual_confirm') {
        $targetType = GETPOST('target_type', 'alpha');
        $targetId = GETPOSTINT('target_id');
        $allocatedAmount = GETPOST('allocated_amount', 'alphanohtml');
        banksyncCheckAllocation($manualSearch, $targetType, $targetId, $allocatedAmount, $transactionId);
        $matchManager->upsert($transactionId, $targetType, $targetId, $allocatedAmount, 0, 'manual', 'confirmed', $user->id);
        setEventMessages($langs->trans('BankSyncManualMatchConfirmed'), null, 'mesgs');
        header('Location: '.banksyncReconcileUrl($transactionId, $returnState)); exit;
    }
} catch (Exception $e) {
    setEventMessages($langs->trans('BankSyncMatchActionFailed', $langs->transnoentitiesnoconv($e->getMessage())), null, 'errors');
}

$candidates = array(); $allocationSummary = array(); $manualResults = array();
try {
    if ((string) $transaction->bank_event_type !== 'bank_fee') $candidates = $matcher->refreshSuggestions($transactionId, $user->id);
    $candidateKeys = array();
    foreach ($candidates as $candidate) $candidateKeys[(string) $candidate['target_type'].':'.(int) $candidate['target_id']] = true;
    foreach ($matchManager->getForTransaction($transactionId) as $storedMatch) {
        if (!in_array((string) $storedMatch->status, array('confirmed', 'posted'), true)) continue;
        $key = (string) $storedMatch->target_type.':'.(int) $storedMatch->target_id;
        if (isset($candidateKeys[$key])) continue;
        $target = $manualSearch->fetchTarget((string) $storedMatch->target_type, (int) $storedMatch->target_id, $transactionId);
        if (!$target) continue;
        $target['allocated_amount'] = (string) $storedMatch->allocated_amount;
        if ((string) $storedMatch->target_type === BankSyncMatchManager::TARGET_INTERNAL_TRANSFER) $target['remaining_amount'] = $target['allocated_amount'];
        $target['confidence'] = (int) $storedMatch->confidence;
        $target['reason_codes'] = array('manual');
        $target['match_id'] = (int) $storedMatch->rowid;
        $target['status'] = (string) $storedMatch->status;
        $target['match_method'] = (string) $storedMatch->match_method;
        $candidates[] = $target;
        $candidateKeys[$key] = true;
    }
    // The search above may have confirmed a match and changed the status.
    $transaction = $matcher->fetchTransaction($transactionId);
    $allocationSummary = $matchManager->getAllocationSummary($transactionId);
    if ($manualRequested && (string) $transaction->bank_event_type !== 'bank_fee') $manualResults = $manualSearch->search($transaction, $manualType, $manualQuery, 30);
} catch (Exception $e) {
    setEventMessages($langs->trans('BankSyncCandidateSearchFailed', $e->getMessage()), null, 'errors');
}

function banksyncTargetLabel($langs, $type)
{
    $key = 'BankSyncTarget_'.$type; $label = $langs->trans($key); return $label === $key ? $type : $label;
}
function banksyncReasonLabel($langs, $code)
{
    $key = 'BankSyncReason_'.$code; $label = $langs->trans($key); return $label === $key ? $code : $label;
}
function banksyncConfidencePresentation($langs, $confidence)
{
    $confidence = (int) $confidence;
    if ($confidence >= 100) return array('class' => 'badge-status4', 'label' => $langs->trans('BankSyncConfidenceCertain'));
    if ($confidence >= 80) return array('class' => 'badge-status1', 'label' => $langs->trans('BankSyncConfidenceStrong'));
    if ($confidence >= 60) return array('class' => 'badge-status1', 'label' => $langs->trans('BankSyncConfidencePossible'));
    return array('class' => 'badge-status0', 'label' => $langs->trans('BankSyncConfidenceWeak'));
}

llxHeader('', $langs->trans('BankSyncReconciliation'));
print load_fiche_titre($langs->trans('BankSyncReconciliation').' #'.$transactionId, '', 'bank');
$backToListUrl = banksyncReturnToListUrl($returnState);
print '<div class="tabsAction"><a class="butAction" href="'.dol_escape_htmltag($backToListUrl).'">'.$langs->trans('BackToList').'</a>';
$canPreviewPosting = !$isIgnored && ((string) $transaction->bank_event_type === 'bank_fee' || in_array((string) $transaction->status, array('matched', 'posted'), true));
if ($canPreviewPosting) {
    $postingUrl = dol_buildpath('/banksync/posting.php', 1).'?mainmenu=bank&leftmenu=banksync_transactions&id='.$transactionId;
    if ($returnState !== '') $postingUrl .= '&return_state='.rawurlencode($returnState);
    print '<a class="butAction" href="'.dol_escape_htmltag($postingUrl).'">'.$langs->trans('BankSyncOpenPostingPreview').'</a>';
}
if (!$isIgnored && $user->hasRight('banksync', 'import') && (string) $transaction->bank_event_type !== 'bank_fee') {
    print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" class="inline-block"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="id" value="'.$transactionId.'"><input type="hidden" name="action" value="refresh">';
    if ($returnState !== '') print '<input type="hidden" name="return_state" value="'.dol_escape_htmltag($returnState).'">';
    print '<button type="submit" class="butAction">'.$langs->trans('BankSyncRefreshCandidates').'</button></form>';
}
print '</div>';

print '<table class="border centpercent">';
print '<tr><td class="titlefield">'.$langs->trans('BankSyncBookingDate').'</td><td>'.dol_escape_htmltag(banksyncDateLabel((string) $transaction->booking_date)).'</td></tr>';
print '<tr><td>'.$langs->trans('BankSyncBankEventType').'</td><td>'.dol_escape_htmltag($langs->trans('BankSyncEventType_'.(string) $transaction->bank_event_type)).(!empty($transaction->dolibarr_payment_code) ? ' <span class="opacitymedium">('.dol_escape_htmltag($transaction->dolibarr_payment_code).')</span>' : '').'</td></tr>';
print '<tr><td>'.$langs->trans('BankSyncTransactionCode').'</td><td>'.dol_escape_htmltag((string) $transaction->transaction_code).' <span class="opacitymedium">'.dol_escape_htmltag((string) $transaction->transaction_type).'</span></td></tr>';
print '<tr><td>'.$langs->trans('BankSyncCounterparty').'</td><td>'.dol_escape_htmltag((string) $transaction->counterparty_name);
if (!empty($transaction->counterparty_account)) print '<br><span class="opacitymedium">'.dol_escape_htmltag((string) $transaction->counterparty_account).'</span>';
print '</td></tr><tr><td>'.$langs->trans('BankSyncReference').'</td><td>'.dol_escape_htmltag((string) $transaction->reference).'</td></tr>';
print '<tr><td>'.$langs->trans('Amount').'</td><td><strong>'.price($transaction->amount).' '.dol_escape_htmltag((string) $transaction->currency).'</strong></td></tr>';
print '<tr><td>'.$langs->trans('BankSyncDolibarrBankAccount').'</td><td>'.(!empty($transaction->fk_bank_account) ? dol_escape_htmltag(trim((string) $transaction->bank_account_label) !== '' ? (string) $transaction->bank_account_label : (string) $transaction->bank_account_ref) : '<span class="error">'.$langs->trans('BankSyncUnmapped').'</span>').'</td></tr>';
$statusLabelKey = 'BankSyncTransactionStatus_'.(string) $transaction->status; $statusLabel = $langs->trans($statusLabelKey); if ($statusLabel === $statusLabelKey) $statusLabel = (string) $transaction->status;
print '<tr><td>'.$langs->trans('Status').'</td><td>'.dol_escape_htmltag($statusLabel).'</td></tr></table>';

if ($isIgnored) {
    $ignoredBy = new User($db);
    $ignoredByName = ((int) $transaction->fk_user_ignore > 0 && $ignoredBy->fetch((int) $transaction->fk_user_ignore) > 0) ? $ignoredBy->getFullName($langs) : '';
    print '<br><div class="info">'.$langs->trans('BankSyncIgnoredInfo').'<br><strong>'.$langs->trans('BankSyncIgnoreNote').':</strong> '.dol_escape_htmltag((string) $transaction->ignore_note);
    print '<br><span class="opacitymedium">'.dol_escape_htmltag(trim($ignoredByName.' '.dol_print_date($db->jdate($transaction->date_ignore), 'dayhour'))).'</span></div>';
    if ($user->hasRight('banksync', 'import')) {
        print '<div class="center"><form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="id" value="'.$transactionId.'"><input type="hidden" name="action" value="restore">';
        if ($returnState !== '') print '<input type="hidden" name="return_state" value="'.dol_escape_htmltag($returnState).'">';
        print '<button type="submit" class="button">'.$langs->trans('BankSyncRestoreTransaction').'</button></form></div>';
    }
    llxFooter();
    $db->close();
    exit;
}

if (!empty($allocationSummary) && (string) $transaction->bank_event_type !== 'bank_fee') {
    print '<br>'.load_fiche_titre($langs->trans('BankSyncAllocationSummary'), '', 'payment').'<table class="border centpercent">';
    print '<tr><td class="titlefield">'.$langs->trans('BankSyncBankAmount').'</td><td>'.price($allocationSummary['target_amount']).' '.dol_escape_htmltag($allocationSummary['currency']).'</td></tr>';
    print '<tr><td>'.$langs->trans('BankSyncAllocatedAmount').'</td><td>'.price($allocationSummary['allocated_amount']).' '.dol_escape_htmltag($allocationSummary['currency']).'</td></tr><tr><td>'.$langs->trans('BankSyncAllocationDifference').'</td><td>';
    if (!empty($allocationSummary['balanced'])) {
        print '<span class="badge badge-status4">'.$langs->trans('BankSyncTransactionStatus_matched').'</span>';
        if (abs((float) $allocationSummary['rounding_difference']) > 0.00001) print ' <span class="opacitymedium">'.$langs->trans('BankSyncRoundingDifference').':</span> '.price(abs((float) $allocationSummary['rounding_difference'])).' '.dol_escape_htmltag($allocationSummary['currency']);
    } else print '<span class="badge badge-status1">'.$langs->trans('BankSyncRemainingToAllocate').'</span> '.price($allocationSummary['remaining_amount']).' '.dol_escape_htmltag($allocationSummary['currency']);
    print '</td></tr></table>';
}

print '<br>'.load_fiche_titre($langs->trans('BankSyncCandidates'), '', 'search');
if (empty($allocationSummary['balanced']) && BankSyncMatchManager::isLikelyForeignPurchase($transaction)) print '<div class="info">'.$langs->trans('BankSyncLikelyForeignPurchase').'</div>';
if ((string) $transaction->bank_event_type === 'bank_fee') print '<div class="info">'.$langs->trans('BankSyncBankFeeNoBusinessMatch').'</div>';
elseif (empty($candidates)) {
    $mapped = $matcher->mappedTarget($transaction);
    if (!$mapped) print '<div class="opacitymedium">'.$langs->trans('BankSyncNoCandidates').'</div>';
    elseif ($mapped['target_type'] === BankSyncMatchManager::TARGET_VAT) print '<div class="info">'.$langs->trans('BankSyncMappedVatNoOpenTarget').'</div>';
    else print '<div class="info">'.$langs->trans('BankSyncMappedTaxNoOpenTarget', dol_escape_htmltag($mapped['label'])).'</div>';
}
else {
    print '<div class="div-table-responsive" style="contain:inline-size"><table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('BankSyncMatchTarget').'</th><th>'.$langs->trans('Ref').'</th><th>'.$langs->trans('Label').'</th><th>'.$langs->trans('Date').'</th><th class="right">'.$langs->trans('BankSyncRemainingAmount').'</th><th class="right">'.$langs->trans('BankSyncAllocation').'</th><th class="center">'.$langs->trans('BankSyncConfidence').'</th><th>'.$langs->trans('BankSyncMatchReasons').'</th><th>'.$langs->trans('Status').'</th><th class="right">'.$langs->trans('Action').'</th></tr>';
    foreach ($candidates as $candidate) {
        $status = isset($candidate['status']) ? (string) $candidate['status'] : 'suggested'; $confidence = isset($candidate['confidence']) ? (int) $candidate['confidence'] : 0; $cp = banksyncConfidencePresentation($langs, $confidence); $isManual = isset($candidate['match_method']) && (string) $candidate['match_method'] === 'manual';
        print '<tr class="oddeven"><td>'.dol_escape_htmltag(banksyncTargetLabel($langs, (string) $candidate['target_type'])).'</td><td>';
        if (!empty($candidate['url'])) print '<a href="'.dol_buildpath((string) $candidate['url'], 1).'">'.dol_escape_htmltag((string) $candidate['ref']).'</a>'; else print dol_escape_htmltag((string) $candidate['ref']);
        print '</td><td>'.dol_escape_htmltag((string) $candidate['label']).'</td><td>'.dol_escape_htmltag(banksyncDateLabel((string) $candidate['date'])).'</td><td class="right nowrap">'.price($candidate['remaining_amount']).' '.dol_escape_htmltag((string) $transaction->currency).'</td><td class="right nowrap">'.price($candidate['allocated_amount']).' '.dol_escape_htmltag((string) $transaction->currency).'</td><td class="center">'.($isManual ? '<span class="badge badge-status0">'.$langs->trans('BankSyncManual').'</span>' : '<span class="badge '.dol_escape_htmltag($cp['class']).'">'.$confidence.'%</span>').'</td>';
        $reasonLabels = array(); foreach ($candidate['reason_codes'] as $reasonCode) $reasonLabels[] = banksyncReasonLabel($langs, (string) $reasonCode);
        print '<td>'.dol_escape_htmltag(implode(', ', $reasonLabels)).'</td><td>';
        if ($status === 'confirmed') print '<span class="badge badge-status4">'.$langs->trans('BankSyncMatchConfirmedStatus').'</span>'; elseif ($status === 'rejected') print '<span class="badge badge-status8">'.$langs->trans('BankSyncMatchRejectedStatus').'</span>'; elseif ($status === 'posted') print '<span class="badge badge-status6">'.$langs->trans('BankSyncMatchPostedStatus').'</span>'; else print '<span class="badge '.dol_escape_htmltag($cp['class']).'">'.dol_escape_htmltag($cp['label']).'</span>';
        print '</td><td class="right">';
        if ($user->hasRight('banksync', 'import') && !empty($candidate['match_id'])) {
            $isTaken = !empty($candidate['auto_blocker']) && (string) $candidate['auto_blocker']['code'] === 'confirmed_elsewhere';
            if ($status !== 'confirmed' && $status !== 'posted' && !$isTaken) {
                print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" class="inline-block"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="id" value="'.$transactionId.'"><input type="hidden" name="match_id" value="'.(int) $candidate['match_id'].'"><input type="hidden" name="action" value="confirm">';
                if ($returnState !== '') print '<input type="hidden" name="return_state" value="'.dol_escape_htmltag($returnState).'">';
                print '<input class="right" style="width:110px" type="text" name="allocated_amount" value="'.dol_escape_htmltag(banksyncCompactDecimalInput($candidate['allocated_amount'])).'"> <button type="submit" class="button button-save">'.$langs->trans('BankSyncConfirmMatch').'</button></form> ';
            }
            if ($status !== 'rejected' && $status !== 'posted') {
                print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" class="inline-block"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="id" value="'.$transactionId.'"><input type="hidden" name="match_id" value="'.(int) $candidate['match_id'].'"><input type="hidden" name="action" value="reject">';
                if ($returnState !== '') print '<input type="hidden" name="return_state" value="'.dol_escape_htmltag($returnState).'">';
                print '<button type="submit" class="button">'.$langs->trans('BankSyncRejectMatch').'</button></form>';
            }
        }
        print '</td></tr>';
        if ($status === 'suggested' && !empty($candidate['auto_blocker'])) {
            // Full-width line below the candidate: the reason column is too narrow for a sentence.
            $blockingId = (int) $candidate['auto_blocker']['transaction_id'];
            print '<tr class="oddeven"><td colspan="10"><span class="warning">'.img_warning().' '.$langs->trans('BankSyncAutoBlocker_'.$candidate['auto_blocker']['code']).'</span>';
            if ($blockingId > 0) print ' <a href="'.dol_escape_htmltag(banksyncReconcileUrl($blockingId, $returnState)).'">'.$langs->trans('BankSyncAutoBlockerOpenOther').'</a>';
            print '</td></tr>';
        }
    }
    print '</table></div>';
}

if ((string) $transaction->bank_event_type !== 'bank_fee') {
    print '<br>'.load_fiche_titre($langs->trans('BankSyncManualReconciliation'), '', 'search').'<div class="opacitymedium">'.$langs->trans('BankSyncManualReconciliationHelp').'</div><br>';
    print '<form method="GET" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'"><input type="hidden" name="mainmenu" value="bank"><input type="hidden" name="leftmenu" value="banksync_transactions"><input type="hidden" name="id" value="'.$transactionId.'"><input type="hidden" name="manual_search" value="1">';
    if ($returnState !== '') print '<input type="hidden" name="return_state" value="'.dol_escape_htmltag($returnState).'">';
    print '<select name="manual_type" class="flat">';
    $types = array(BankSyncMatchManager::TARGET_CUSTOMER_INVOICE, BankSyncMatchManager::TARGET_SUPPLIER_INVOICE, BankSyncMatchManager::TARGET_SALARY, BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION, BankSyncMatchManager::TARGET_VAT, BankSyncMatchManager::TARGET_INTERNAL_TRANSFER);
    foreach ($types as $type) print '<option value="'.dol_escape_htmltag($type).'"'.($manualType === $type ? ' selected' : '').'>'.dol_escape_htmltag(banksyncTargetLabel($langs, $type)).'</option>';
    print '</select> <input type="text" class="minwidth300" name="manual_q" value="'.dol_escape_htmltag((string) $manualQuery).'" placeholder="'.dol_escape_htmltag($langs->trans('BankSyncManualSearchPlaceholder')).'"> <button type="submit" class="button">'.$langs->trans('Search').'</button></form>';
    if ($manualRequested) {
        print '<br><div class="div-table-responsive" style="contain:inline-size"><table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('Ref').'</th><th>'.$langs->trans('Label').'</th><th>'.$langs->trans('Date').'</th><th class="right">'.$langs->trans('BankSyncRemainingAmount').'</th><th class="right">'.$langs->trans('Action').'</th></tr>';
        if (empty($manualResults)) print '<tr><td colspan="5"><span class="opacitymedium">'.$langs->trans('BankSyncManualNoResults').'</span></td></tr>';
        else foreach ($manualResults as $result) {
            $freeAmount = isset($allocationSummary['remaining_amount']) ? max(0, (float) $allocationSummary['remaining_amount']) : abs((float) $transaction->amount);
            $defaultAllocation = min((float) $result['remaining_amount'], $freeAmount > 0 ? $freeAmount : (float) $result['remaining_amount']);
            $defaultAllocation = BankSyncMatchManager::wholeAmount($defaultAllocation, (float) $transaction->amount, (string) $transaction->currency);
            print '<tr class="oddeven"><td><a href="'.dol_buildpath((string) $result['url'], 1).'">'.dol_escape_htmltag((string) $result['ref']).'</a></td><td>'.dol_escape_htmltag((string) $result['label']).'</td><td>'.dol_escape_htmltag(banksyncDateLabel((string) $result['date'])).'</td><td class="right nowrap">'.price($result['remaining_amount']).' '.dol_escape_htmltag((string) $transaction->currency).'</td><td class="right nowrap"><form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" class="inline-block"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="id" value="'.$transactionId.'"><input type="hidden" name="action" value="manual_confirm"><input type="hidden" name="target_type" value="'.dol_escape_htmltag((string) $result['target_type']).'"><input type="hidden" name="target_id" value="'.(int) $result['target_id'].'">';
            if ($returnState !== '') print '<input type="hidden" name="return_state" value="'.dol_escape_htmltag($returnState).'">';
            print '<input class="right" style="width:110px" type="text" name="allocated_amount" value="'.dol_escape_htmltag(banksyncCompactDecimalInput(number_format($defaultAllocation, 8, '.', ''))).'"> '.dol_escape_htmltag((string) $transaction->currency).' <button type="submit" class="button button-save">'.$langs->trans('BankSyncManualAssign').'</button></form></td></tr>';
        }
        print '</table></div>';
    }
}

$hasConfirmedMatch = !empty($allocationSummary) && ($allocationSummary['confirmed_count'] + $allocationSummary['posted_count']) > 0;
if ($user->hasRight('banksync', 'import') && (string) $transaction->status !== 'posted' && !$hasConfirmedMatch) {
    print '<br>'.load_fiche_titre($langs->trans('BankSyncIgnoreTransaction'), '', '').'<div class="opacitymedium">'.$langs->trans('BankSyncIgnoreHelp').'</div><br>';
    print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="id" value="'.$transactionId.'"><input type="hidden" name="action" value="ignore">';
    if ($returnState !== '') print '<input type="hidden" name="return_state" value="'.dol_escape_htmltag($returnState).'">';
    print '<input type="text" class="minwidth300" name="ignore_note" maxlength="255" required placeholder="'.dol_escape_htmltag($langs->trans('BankSyncIgnoreNote')).'"> <button type="submit" class="button">'.$langs->trans('BankSyncIgnoreButton').'</button></form>';
}

print '<br><div class="opacitymedium">'.$langs->trans('BankSyncReconciliationHelp').'</div>';
llxFooter();
$db->close();

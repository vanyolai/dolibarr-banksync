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
require_once __DIR__.'/class/banksyncbulkposting.class.php';
require_once __DIR__.'/class/banksynctaxcreator.class.php';
require_once __DIR__.'/class/banksyncmanualsearch.class.php';
require_once __DIR__.'/class/banksynctransactionignorer.class.php';
require_once __DIR__.'/class/banksynctransactioncard.class.php';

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
function banksyncCheckAllocation(BankSyncManualSearch $search, BankSyncMatchManager $matches, $targetType, $targetId, $amount, $transactionId, $full)
{
    $target = $search->fetchTarget($targetType, $targetId, $transactionId);
    if (!$target) return;
    $amount = (float) price2num($amount);
    if ($amount * (float) $target['remaining_amount'] < 0) throw new RuntimeException('BankSyncAllocationWrongSign');
    if (abs($search->reservedAmount((int) $targetId)) <= 0.00001) return;
    $currency = '';
    if (!empty($target['exchange'])) $amount = (float) $matches->settlementFor($transactionId, $targetType, $targetId, $amount, $full);
    elseif (!empty($target['invoice_currency'])) $currency = (string) $target['invoice_currency'];
    if (!BankSyncMatchManager::allocationFits($amount, (float) $target['remaining_amount'], $currency)) throw new RuntimeException('BankSyncAllocationTakenElsewhere');
}

/** The answer of the box that says an invoice in a foreign currency is settled in full; null when it was not shown. */
function banksyncFullSettlement()
{
    return GETPOSTISSET('settles_full') ? GETPOSTINT('settles_full') > 0 : null;
}

/** @param array<string,mixed> $candidate A candidate of the matcher or of the manual search */
function banksyncFullSettlementBox($langs, array $candidate, $allocation)
{
    if (empty($candidate['exchange'])) return '';
    $isFull = in_array('amount_original', isset($candidate['reason_codes']) ? $candidate['reason_codes'] : array(), true) || BankSyncInvoiceCurrency::isNear($allocation, $candidate['remaining_amount']);
    return '<input type="hidden" name="settles_full" value="0"><label class="nowraponall" title="'.dol_escape_htmltag($langs->trans('BankSyncSettlesFullHelp')).'"><input type="checkbox" name="settles_full" value="1"'.($isFull ? ' checked' : '').'> '.$langs->trans('BankSyncSettlesFull').'</label> ';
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

/** Posts a transaction that is reconciled in full. */
function banksyncPostReconciled($db, $entity, $transactionId, $user, $langs)
{
    if (!$user->hasRight('banksync', 'post')) return false;
    if (GETPOST('token', 'alpha') !== currentToken()) return false;
    $row = (new BankSyncCandidateMatcher($db, $entity))->fetchTransaction($transactionId);
    if (!$row || ((string) $row->status !== 'matched' && ((string) $row->bank_event_type !== 'bank_fee' || in_array((string) $row->status, array('posted', 'ignored'), true)))) return false;
    // The two sides of a returned payment were approved together.
    $ids = array_filter(array($transactionId, (new BankSyncMatchManager($db, $entity))->returnedCounterpart($transactionId)));
    $result = (new BankSyncBulkPosting($db, $entity))->post($ids, $user);
    banksyncPostingResultMessages($langs, $result);
    return !empty($result['posted']);
}

/** Posts the transaction that the user has just approved in full, unless the setup keeps it a separate step. */
function banksyncPostApproved($db, $entity, $transactionId, $user, $langs)
{
    return BankSyncBulkPosting::mode() !== BankSyncBulkPosting::MODE_MANUAL && banksyncPostReconciled($db, $entity, $transactionId, $user, $langs);
}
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

if ($action === 'post_now' && !$user->hasRight('banksync', 'post')) accessforbidden();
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
            if ($matchManager->isCoveredByOthers($transactionId, (string) $match->target_type, (int) $match->target_id)) throw new RuntimeException('BankSyncAlreadyFullyMatched');
            $requested = GETPOST('allocated_amount', 'alphanohtml');
            banksyncCheckAllocation($manualSearch, $matchManager, (string) $match->target_type, (int) $match->target_id, $requested !== '' ? $requested : $match->allocated_amount, $transactionId, banksyncFullSettlement());
        }
        $matchManager->setStatus(GETPOSTINT('match_id'), 'confirmed', $user->id, $transactionId, GETPOST('allocated_amount', 'alphanohtml'), banksyncFullSettlement());
        if (!banksyncPostApproved($db, $entity, $transactionId, $user, $langs)) setEventMessages($langs->trans('BankSyncMatchConfirmed'), null, 'mesgs');
        header('Location: '.banksyncReconcileUrl($transactionId, $returnState)); exit;
    }
    if ($action === 'reject') {
        $matchManager->setStatus(GETPOSTINT('match_id'), 'rejected', $user->id, $transactionId);
        setEventMessages($langs->trans('BankSyncMatchRejected'), null, 'mesgs');
        header('Location: '.banksyncReconcileUrl($transactionId, $returnState)); exit;
    }
    if ($action === 'post_now') {
        banksyncPostReconciled($db, $entity, $transactionId, $user, $langs);
        header('Location: '.banksyncReconcileUrl($transactionId, $returnState)); exit;
    }
    if ($action === 'refresh') {
        $matcher->refreshSuggestions($transactionId, $user->id);
        if (BankSyncBulkPosting::mode() !== BankSyncBulkPosting::MODE_AUTO || !banksyncPostReconciled($db, $entity, $transactionId, $user, $langs)) setEventMessages($langs->trans('BankSyncCandidatesRefreshed'), null, 'mesgs');
        header('Location: '.banksyncReconcileUrl($transactionId, $returnState)); exit;
    }
    if ($action === 'manual_confirm') {
        $targetType = GETPOST('target_type', 'alpha');
        $targetId = GETPOSTINT('target_id');
        $allocatedAmount = GETPOST('allocated_amount', 'alphanohtml');
        if ($matchManager->isCoveredByOthers($transactionId, $targetType, $targetId)) throw new RuntimeException('BankSyncAlreadyFullyMatched');
        banksyncCheckAllocation($manualSearch, $matchManager, $targetType, $targetId, $allocatedAmount, $transactionId, banksyncFullSettlement());
        $matchManager->upsert($transactionId, $targetType, $targetId, $allocatedAmount, 0, 'manual', 'confirmed', $user->id, banksyncFullSettlement());
        if (!banksyncPostApproved($db, $entity, $transactionId, $user, $langs)) setEventMessages($langs->trans('BankSyncManualMatchConfirmed'), null, 'mesgs');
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
    // What makes up the allocated amount comes first; the order is otherwise kept.
    $settled = array_filter($candidates, function ($candidate) {
        return in_array((string) $candidate['status'], array('confirmed', 'posted'), true);
    });
    $candidates = array_merge($settled, array_diff_key($candidates, $settled));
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
$form = new Form($db);
$card = new BankSyncTransactionCard($db, $transaction);
$pageUrl = banksyncReconcileUrl($transactionId, $returnState);
$currency = (string) $transaction->currency;
$isFee = (string) $transaction->bank_event_type === 'bank_fee';
$canEdit = $user->hasRight('banksync', 'import');
$hasConfirmedMatch = !empty($allocationSummary) && ($allocationSummary['confirmed_count'] + $allocationSummary['posted_count']) > 0;
$canIgnore = !$isIgnored && $canEdit && (string) $transaction->status !== 'posted' && !$hasConfirmedMatch;

if ($action === 'ask_ignore' && $canIgnore) {
    $question = array(array('type' => 'text', 'name' => 'ignore_note', 'label' => $langs->trans('BankSyncIgnoreNote'), 'value' => '', 'morecss' => 'minwidth300'));
    print $form->formconfirm($pageUrl, $langs->trans('BankSyncIgnoreTransaction'), $langs->trans('BankSyncIgnoreHelp'), 'ignore', $question, 'yes', 1, 260);
}

$card->printHead('reconcile', $returnState);
print '<div class="fichehalfleft"><table class="border tableforfield centpercent">';
$card->printBankFields();
print '</table></div><div class="fichehalfright">';
if ($isIgnored) {
    $ignoredBy = new User($db);
    print '<table class="border tableforfield centpercent">';
    BankSyncTransactionCard::printField($langs->trans('BankSyncIgnoreNote'), dol_escape_htmltag((string) $transaction->ignore_note));
    BankSyncTransactionCard::printField($langs->trans('User'), (int) $transaction->fk_user_ignore > 0 && $ignoredBy->fetch((int) $transaction->fk_user_ignore) > 0 ? $ignoredBy->getNomUrl(-1) : '');
    BankSyncTransactionCard::printField($langs->trans('Date'), dol_escape_htmltag(dol_print_date($db->jdate($transaction->date_ignore), 'dayhour')));
    print '</table>';
} elseif (!empty($allocationSummary) && !$isFee) {
    print '<table class="border tableforfield centpercent">';
    BankSyncTransactionCard::printField($langs->trans('BankSyncBankAmount'), '<span class="amount">'.BankSyncTransactionCard::money($allocationSummary['target_amount'], $currency).'</span>');
    BankSyncTransactionCard::printField($langs->trans('BankSyncAllocatedAmount'), '<span class="amount">'.BankSyncTransactionCard::money($allocationSummary['allocated_amount'], $currency).'</span>');
    if (empty($allocationSummary['balanced'])) BankSyncTransactionCard::printField($langs->trans('BankSyncRemainingToAllocate'), '<span class="amount">'.BankSyncTransactionCard::money($allocationSummary['remaining_amount'], $currency).'</span>');
    elseif (abs((float) $allocationSummary['rounding_difference']) > 0.00001) BankSyncTransactionCard::printField($langs->trans('BankSyncRoundingDifference'), '<span class="amount">'.BankSyncTransactionCard::money(abs((float) $allocationSummary['rounding_difference']), $currency).'</span>');
    print '</table>';
}
print '</div></div><div class="clearboth"></div>';
if ($isIgnored) print BankSyncTransactionCard::info($langs->trans('BankSyncIgnoredInfo'));
$isPaymentMissing = $card->hasPosting() && (string) $transaction->status !== 'posted';
if ($isPaymentMissing && !$isFee) print BankSyncTransactionCard::info($langs->trans('BankSyncPaymentNotRecorded'));
print dol_get_fiche_end();

print '<div class="tabsAction">';
if ($isIgnored) {
    print dolGetButtonAction('', $langs->trans('BankSyncRestoreTransaction'), 'default', $pageUrl.'&action=restore&token='.newToken(), '', $canEdit);
} else {
    if ($canEdit && !$isFee && (string) $transaction->status !== 'posted') print dolGetButtonAction('', $langs->trans('BankSyncRefreshCandidates'), 'default', $pageUrl.'&action=refresh&token='.newToken());
    if (BankSyncTaxCreator::canCreate($user) && !$isFee && $matcher->looksLikeTax($transaction) && BankSyncTaxCreator::whyNot($transaction) === '') print dolGetButtonAction('', $langs->trans('BankSyncTaxCreate'), 'default', dol_buildpath('/banksync/taxcreate.php', 1).'?mainmenu=bank&leftmenu=banksync_transactions&id='.$transactionId.($returnState !== '' ? '&return_state='.urlencode($returnState) : ''));
    if ($isPaymentMissing && $user->hasRight('banksync', 'post')) print dolGetButtonAction('', $langs->trans('BankSyncRecordPayment'), 'default', $pageUrl.'&action=post_now&token='.newToken());
    if ($card->hasPosting()) print dolGetButtonAction('', $langs->trans('BankSyncOpenPostingPreview'), 'default', dol_buildpath('/banksync/posting.php', 1).'?mainmenu=bank&leftmenu=banksync_transactions&id='.$transactionId.($returnState !== '' ? '&return_state='.urlencode($returnState) : ''));
    if ($canIgnore) print dolGetButtonAction('', $langs->trans('BankSyncIgnoreTransaction'), 'default', $pageUrl.'&action=ask_ignore&token='.newToken());
}
print '</div>';
if ($isIgnored) {
    llxFooter();
    $db->close();
    exit;
}

print load_fiche_titre($langs->trans('BankSyncCandidates'), '', '');
if (empty($allocationSummary['balanced'])) {
    foreach ($matchManager->getForTransaction($transactionId) as $match) {
        if ((string) $match->match_method !== BankSyncMatchManager::METHOD_TARGET_DELETED) continue;
        print BankSyncTransactionCard::info($langs->trans('BankSyncTargetDeleted', price($match->allocated_amount).' '.$currency));
    }
}
if (empty($allocationSummary['balanced']) && BankSyncMatchManager::isLikelyForeignPurchase($transaction) && !array_filter(array_column($candidates, 'exchange'))) print BankSyncTransactionCard::info($langs->trans('BankSyncLikelyForeignPurchase'));
if (empty($allocationSummary['balanced']) && in_array((string) $transaction->bank_event_type, array('card', 'transfer', 'direct_debit', 'other'), true) && $matcher->isCollector($transaction)) print BankSyncTransactionCard::info($langs->trans('BankSyncCollectorHint'));
if ((string) $transaction->bank_event_type === 'bank_fee') print BankSyncTransactionCard::info($langs->trans('BankSyncBankFeeNoBusinessMatch'));
elseif (empty($candidates)) {
    $mapped = $matcher->mappedTarget($transaction);
    if (!$mapped) print '<div class="opacitymedium">'.$langs->trans('BankSyncNoCandidates').'</div>';
    elseif ($mapped['target_type'] === BankSyncMatchManager::TARGET_VAT) print BankSyncTransactionCard::info($langs->trans('BankSyncMappedVatNoOpenTarget'));
    else print BankSyncTransactionCard::info($langs->trans('BankSyncMappedTaxNoOpenTarget', dol_escape_htmltag($mapped['label'])));
}
else {
    print '<div class="div-table-responsive" style="contain:inline-size"><table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('BankSyncMatchTarget').'</th><th>'.$langs->trans('Ref').'</th><th>'.$langs->trans('Label').'</th><th>'.$langs->trans('Date').'</th><th class="right">'.$langs->trans('BankSyncRemainingAmount').'</th><th class="right">'.$langs->trans('BankSyncAllocation').'</th><th class="center">'.$langs->trans('BankSyncConfidence').'</th><th>'.$langs->trans('BankSyncMatchReasons').'</th><th>'.$langs->trans('Status').'</th><th class="right">'.$langs->trans('Action').'</th></tr>';
    foreach ($candidates as $candidate) {
        $status = isset($candidate['status']) ? (string) $candidate['status'] : 'suggested'; $confidence = isset($candidate['confidence']) ? (int) $candidate['confidence'] : 0; $cp = banksyncConfidencePresentation($langs, $confidence); $isManual = isset($candidate['match_method']) && (string) $candidate['match_method'] === 'manual';
        print '<tr class="oddeven"><td>'.dol_escape_htmltag(banksyncTargetLabel($langs, (string) $candidate['target_type'])).'</td><td>';
        print BankSyncTransactionCard::targetLink($db, (string) $candidate['target_type'], (int) $candidate['target_id'], (string) $candidate['ref'], isset($candidate['url']) ? (string) $candidate['url'] : '');
        print '</td><td>'.dol_escape_htmltag((string) $candidate['label']).'</td><td>'.dol_escape_htmltag(banksyncDateLabel((string) $candidate['date'])).'</td><td class="right nowraponall amount">'.BankSyncTransactionCard::money($candidate['remaining_amount'], $currency).BankSyncTransactionCard::foreignAmount($candidate).'</td><td class="right nowraponall amount">'.BankSyncTransactionCard::money($candidate['allocated_amount'], $currency).'</td><td class="center">'.($isManual ? '<span class="badge badge-status0">'.$langs->trans('BankSyncManual').'</span>' : '<span class="badge '.dol_escape_htmltag($cp['class']).'">'.$confidence.'%</span>').'</td>';
        $reasonLabels = array(); foreach ($candidate['reason_codes'] as $reasonCode) $reasonLabels[] = banksyncReasonLabel($langs, (string) $reasonCode);
        print '<td>'.dol_escape_htmltag(implode(', ', $reasonLabels)).'</td><td>';
        if ($status === 'confirmed') print '<span class="badge badge-status4">'.$langs->trans('BankSyncMatchConfirmedStatus').'</span>'; elseif ($status === 'rejected') print '<span class="badge badge-status8">'.$langs->trans('BankSyncMatchRejectedStatus').'</span>'; elseif ($status === 'posted') print '<span class="badge badge-status6">'.$langs->trans('BankSyncMatchPostedStatus').'</span>'; else print '<span class="badge '.dol_escape_htmltag($cp['class']).'">'.dol_escape_htmltag($cp['label']).'</span>';
        print '</td><td class="right">';
        if ($user->hasRight('banksync', 'import') && !empty($candidate['match_id'])) {
            $isTaken = !empty($candidate['auto_blocker']) && (string) $candidate['auto_blocker']['code'] === 'confirmed_elsewhere';
            if ($status !== 'confirmed' && $status !== 'posted' && !$isTaken && empty($allocationSummary['balanced'])) {
                print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" class="inline-block"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="id" value="'.$transactionId.'"><input type="hidden" name="match_id" value="'.(int) $candidate['match_id'].'"><input type="hidden" name="action" value="confirm">';
                if ($returnState !== '') print '<input type="hidden" name="return_state" value="'.dol_escape_htmltag($returnState).'">';
                print '<input class="flat right width100" type="text" name="allocated_amount" value="'.dol_escape_htmltag(banksyncCompactDecimalInput($candidate['allocated_amount'])).'"> '.banksyncFullSettlementBox($langs, $candidate, (float) $candidate['allocated_amount']).'<button type="submit" class="button button-save">'.$langs->trans('BankSyncConfirmMatch').'</button></form> ';
            }
            if ($status !== 'rejected' && $status !== 'posted') {
                print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" class="inline-block"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="id" value="'.$transactionId.'"><input type="hidden" name="match_id" value="'.(int) $candidate['match_id'].'"><input type="hidden" name="action" value="reject">';
                if ($returnState !== '') print '<input type="hidden" name="return_state" value="'.dol_escape_htmltag($returnState).'">';
                print '<button type="submit" class="button">'.$langs->trans('BankSyncRejectMatch').'</button></form>';
            }
        }
        print '</td></tr>';
        if (!empty($candidate['split_with'])) {
            $links = array();
            foreach ($candidate['split_with'] as $otherId => $otherAmount) $links[] = '<a href="'.dol_escape_htmltag(banksyncReconcileUrl($otherId, $returnState)).'">#'.((int) $otherId).'</a> ('.BankSyncTransactionCard::money($otherAmount, $currency).')';
            print '<tr class="oddeven"><td colspan="10">'.img_info().' '.$langs->trans('BankSyncSplitWith', implode(', ', $links)).'</td></tr>';
        }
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
    print '<br>'.load_fiche_titre($langs->trans('BankSyncManualReconciliation'), '', '').'<div class="opacitymedium">'.$langs->trans('BankSyncManualReconciliationHelp').'</div><br>';
    print '<form method="GET" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'"><input type="hidden" name="mainmenu" value="bank"><input type="hidden" name="leftmenu" value="banksync_transactions"><input type="hidden" name="id" value="'.$transactionId.'"><input type="hidden" name="manual_search" value="1">';
    if ($returnState !== '') print '<input type="hidden" name="return_state" value="'.dol_escape_htmltag($returnState).'">';
    print '<select name="manual_type" class="flat">';
    $types = array(BankSyncMatchManager::TARGET_CUSTOMER_INVOICE, BankSyncMatchManager::TARGET_SUPPLIER_INVOICE, BankSyncMatchManager::TARGET_SALARY, BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION, BankSyncMatchManager::TARGET_VAT, BankSyncMatchManager::TARGET_INTERNAL_TRANSFER);
    foreach ($types as $type) print '<option value="'.dol_escape_htmltag($type).'"'.($manualType === $type ? ' selected' : '').'>'.dol_escape_htmltag(banksyncTargetLabel($langs, $type)).'</option>';
    print '</select> <input type="text" class="flat minwidth300" name="manual_q" value="'.dol_escape_htmltag((string) $manualQuery).'" placeholder="'.dol_escape_htmltag($langs->trans('BankSyncManualSearchPlaceholder')).'"> <button type="submit" class="button">'.$langs->trans('Search').'</button></form>';
    if ($manualRequested) {
        print '<br><div class="div-table-responsive" style="contain:inline-size"><table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('Ref').'</th><th>'.$langs->trans('Label').'</th><th>'.$langs->trans('Date').'</th><th class="right">'.$langs->trans('BankSyncRemainingAmount').'</th><th class="right">'.$langs->trans('Action').'</th></tr>';
        if (empty($manualResults)) print '<tr><td colspan="5"><span class="opacitymedium">'.$langs->trans('BankSyncManualNoResults').'</span></td></tr>';
        else foreach ($manualResults as $result) {
            $freeAmount = isset($allocationSummary['remaining_amount']) ? max(0, (float) $allocationSummary['remaining_amount']) : abs((float) $transaction->amount);
            $defaultAllocation = min((float) $result['remaining_amount'], $freeAmount > 0 ? $freeAmount : (float) $result['remaining_amount']);
            if (!empty($result['exchange'])) $defaultAllocation = BankSyncInvoiceCurrency::defaultAllocation($result['view'], $freeAmount > 0 ? $freeAmount : (float) $result['remaining_amount']);
            $defaultAllocation = BankSyncMatchManager::wholeAmount($defaultAllocation, (float) $transaction->amount, (string) $transaction->currency);
            print '<tr class="oddeven"><td>'.BankSyncTransactionCard::targetLink($db, (string) $result['target_type'], (int) $result['target_id'], (string) $result['ref'], (string) $result['url']).'</td><td>'.dol_escape_htmltag((string) $result['label']).'</td><td>'.dol_escape_htmltag(banksyncDateLabel((string) $result['date'])).'</td><td class="right nowraponall amount">'.BankSyncTransactionCard::money($result['remaining_amount'], $currency).BankSyncTransactionCard::foreignAmount($result).'</td><td class="right nowrap"><form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" class="inline-block"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="id" value="'.$transactionId.'"><input type="hidden" name="action" value="manual_confirm"><input type="hidden" name="target_type" value="'.dol_escape_htmltag((string) $result['target_type']).'"><input type="hidden" name="target_id" value="'.(int) $result['target_id'].'">';
            if ($returnState !== '') print '<input type="hidden" name="return_state" value="'.dol_escape_htmltag($returnState).'">';
            print '<input class="flat right width100" type="text" name="allocated_amount" value="'.dol_escape_htmltag(banksyncCompactDecimalInput(number_format($defaultAllocation, 8, '.', ''))).'"> '.dol_escape_htmltag((string) $transaction->currency).' '.banksyncFullSettlementBox($langs, $result, $defaultAllocation).'<button type="submit" class="button button-save">'.$langs->trans('BankSyncManualAssign').'</button></form></td></tr>';
        }
        print '</table></div>';
    }
}

print '<br><div class="opacitymedium">'.$langs->trans('BankSyncReconciliationHelp').'</div>';
llxFooter();
$db->close();

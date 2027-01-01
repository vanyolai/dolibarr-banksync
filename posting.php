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
require_once __DIR__.'/class/banksynccandidatematcher.class.php';
require_once __DIR__.'/class/banksyncpostingservice.class.php';
require_once __DIR__.'/class/banksyncbulkposting.class.php';
require_once __DIR__.'/class/banksynctransactioncard.class.php';

$langs->load('banksync@banksync');
if (!isModEnabled('banksync')) accessforbidden('BankSync module is not enabled.');
if (!$user->hasRight('banksync', 'read')) accessforbidden();

try { BankSyncSchema::ensure($db); }
catch (Exception $e) { setEventMessages($langs->trans('BankSyncSchemaMigrationFailed', $e->getMessage()), null, 'errors'); }

$transactionId = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');
$confirm = GETPOST('confirm', 'alpha');
$returnState = GETPOST('return_state', 'alphanohtml');
if ($transactionId <= 0) accessforbidden('Missing transaction id.');

$matcher = new BankSyncCandidateMatcher($db, (int) $conf->entity);
$postingManager = new BankSyncPostingManager($db, (int) $conf->entity);
try {
    if ($postingManager->releaseDeletedPostings($user->id, $transactionId) > 0) setEventMessages($langs->trans('BankSyncPostingReopened'), null, 'warnings');
} catch (Exception $e) {
    setEventMessages($e->getMessage(), null, 'errors');
}
$transaction = $matcher->fetchTransaction($transactionId);
if (!$transaction) accessforbidden('BankSync transaction not found.');

$posting = new BankSyncPostingService($db, (int) $conf->entity);
try {
    $preview = $posting->buildPreview($transaction);
} catch (Exception $e) {
    $preview = array(
        'postable' => false, 'kind' => '', 'payment_code' => '', 'payment_mode_id' => 0,
        'bank_account_id' => 0, 'bank_account_label' => '', 'bank_amount' => abs((float) $transaction->amount),
        'signed_bank_amount' => (float) $transaction->amount, 'currency' => (string) $transaction->currency,
        'booking_date' => (string) $transaction->booking_date, 'reference' => (string) $transaction->reference,
        'counterparty' => (string) $transaction->counterparty_name, 'rows' => array(), 'warnings' => array(),
        'errors' => array($e->getMessage()), 'rounding_difference' => 0.0, 'existing_posting' => null,
        'bank_fee_accountancy_code' => '', 'posting_items' => array(),
    );
}

function banksyncPostingOperationLabel($langs, $kind)
{
    switch ((string) $kind) {
        case BankSyncMatchManager::TARGET_CUSTOMER_INVOICE: return $langs->trans('BankSyncPostingNativeCustomerPayment');
        case BankSyncMatchManager::TARGET_SUPPLIER_INVOICE: return $langs->trans('BankSyncPostingNativeSupplierPayment');
        case BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION: return $langs->trans('BankSyncPostingNativeSocialContribution');
        case BankSyncMatchManager::TARGET_VAT: return $langs->trans('BankSyncPostingNativeVatPayment');
        case BankSyncMatchManager::TARGET_SALARY: return $langs->trans('BankSyncPostingNativeSalary');
        case BankSyncMatchManager::TARGET_BANK_FEE: return $langs->trans('BankSyncPostingNativeBankFee');
        case BankSyncMatchManager::TARGET_INTERNAL_TRANSFER: return $langs->trans('BankSyncPostingNativeTransfer');
        case BankSyncMatchManager::TARGET_RETURNED_PAYMENT: return $langs->trans('BankSyncPostingNativeReturned');
        default: return $langs->trans('BankSyncPostingTargetNotSupportedYet');
    }
}

function banksyncNativeObjectUrl($type, $id)
{
    $id = (int) $id;
    if ($id <= 0) return '';
    switch ((string) $type) {
        case 'payment': return '/compta/paiement/card.php?id='.$id;
        case 'payment_supplier': return '/fourn/paiement/card.php?id='.$id;
        case 'payment_social': return '/compta/payment_sc/card.php?id='.$id;
        case 'payment_vat': return '/compta/tva/payments.php?mode=tvaonly';
        case 'payment_salary': return '/salaries/payment_salary/card.php?id='.$id;
        case 'payment_various': return '/compta/bank/various_payment/card.php?id='.$id;
        case 'bank_transfer': return '/compta/bank/line.php?rowid='.$id;
        default: return '';
    }
}

function banksyncPostingSelfUrl($transactionId, $returnState, $extra = '')
{
    $url = dol_buildpath('/banksync/posting.php', 1).'?mainmenu=bank&leftmenu=banksync_transactions&id='.(int) $transactionId;
    if ((string) $returnState !== '') $url .= '&return_state='.rawurlencode((string) $returnState);
    if ($extra !== '') $url .= '&'.$extra;
    return $url;
}

$canPost = BankSyncBulkPosting::canPost($user, $preview);

if ($action === 'post' && $confirm === 'yes') {
    if (!$canPost) accessforbidden($langs->trans('BankSyncPostingNoPermission'));
    try {
        if ((bool) GETPOSTINT('link_line') !== !empty($preview['transfer_existing_line'])) throw new RuntimeException('BankSyncPostingTransferChanged');
        $result = $posting->post($transaction, $user);
        if (!empty($result['items']) && count($result['items']) > 1) {
            setEventMessages($langs->trans('BankSyncPostingCompositeSuccess', count($result['items'])), null, 'mesgs');
        } else {
            setEventMessages($langs->trans('BankSyncPostingSuccess', (int) $result['native_object_id'], (int) $result['bank_line_id']), null, 'mesgs');
        }
        header('Location: '.banksyncPostingSelfUrl($transactionId, $returnState));
        exit;
    } catch (Throwable $e) {
        setEventMessages($langs->trans('BankSyncPostingFailed', banksyncPostingMessage($langs, $e->getMessage())), null, 'errors');
        try { $preview = $posting->buildPreview($transaction); } catch (Throwable $ignored) {}
    }
}

$existingPosting = isset($preview['existing_posting']) ? $preview['existing_posting'] : null;
$alreadyPosted = ($existingPosting && (string) $existingPosting->status === 'posted');

llxHeader('', $langs->trans('BankSyncPostingPreview'));
$form = new Form($db);
$currency = (string) $preview['currency'];
$pageUrl = banksyncPostingSelfUrl($transactionId, $returnState);
$postable = !empty($preview['postable']) && !$alreadyPosted;
if ($action === 'ask_post' && $postable && $canPost) {
    $linkLine = !empty($preview['transfer_existing_line']) ? (int) $preview['transfer_existing_line']['line_id'] : 0;
    $hidden = $linkLine > 0 ? array(array('type' => 'hidden', 'name' => 'link_line', 'value' => $linkLine)) : array();
    print $form->formconfirm($pageUrl, $langs->trans('BankSyncPostConfirmTitle'), $langs->trans($linkLine > 0 ? 'BankSyncPostConfirmLinkQuestion' : 'BankSyncPostConfirmQuestion'), 'post', $hidden, 'yes', 1, 240, 600);
}

$transaction = $matcher->fetchTransaction($transactionId);
$card = new BankSyncTransactionCard($db, $transaction);
$card->printHead('posting', $returnState);
print '<div class="fichehalfleft"><table class="border tableforfield centpercent">';
$card->printBankFields();
print '</table></div><div class="fichehalfright"><table class="border tableforfield centpercent">';
BankSyncTransactionCard::printField($langs->trans('BankSyncPostingPlannedOperation'), dol_escape_htmltag(banksyncPostingOperationLabel($langs, $preview['kind'])));
if (!empty($preview['payment_code'])) BankSyncTransactionCard::printField($langs->trans('BankSyncPostingPaymentCode'), dol_escape_htmltag((string) $preview['payment_code']));
if ((string) $preview['kind'] === BankSyncMatchManager::TARGET_BANK_FEE && trim((string) $preview['bank_fee_accountancy_code']) !== '') {
    BankSyncTransactionCard::printField($langs->trans('BankSyncBankFeeAccountancyCode'), dol_escape_htmltag((string) $preview['bank_fee_accountancy_code']));
}
if (!$alreadyPosted) BankSyncTransactionCard::printField($langs->trans('Status'), $postable ? dolGetStatus($langs->trans('BankSyncPostingReady'), '', '', 'status4', 2) : dolGetStatus($langs->trans('BankSyncPostingBlocked'), '', '', 'status8', 2));
print '</table></div></div><div class="clearboth"></div>';
print dol_get_fiche_end();

print '<div class="tabsAction">';
if ($postable) print dolGetButtonAction($canPost ? '' : $langs->trans('BankSyncPostingNoPermission'), $langs->trans('BankSyncPostNow'), 'default', $pageUrl.'&action=ask_post&token='.newToken(), '', $canPost);
print '</div>';

if ($alreadyPosted) {
    $nativeUrl = banksyncNativeObjectUrl((string) $existingPosting->native_object_type, (int) $existingPosting->native_object_id);
    print '<div class="ok">'.$langs->trans('BankSyncPostingAlreadyPostedInfo').' ';
    if ((int) $existingPosting->native_object_id > 0) print BankSyncTransactionCard::nativeLink($db, (string) $existingPosting->native_object_type, (int) $existingPosting->native_object_id, $nativeUrl);
    if ((int) $existingPosting->fk_bank > 0) print ' · '.$langs->trans('BankSyncPostingBankLine').' #'.((int) $existingPosting->fk_bank);
    print '</div><br>';

    $nativeObjects = array(array((string) $existingPosting->native_object_type, (int) $existingPosting->native_object_id));
    foreach ($preview['posting_items'] as $item) $nativeObjects[] = array((string) $item->native_object_type, (int) $item->native_object_id);
    foreach ($nativeObjects as $native) {
        if ($postingManager->nativeExists($native[0], $native[1])) continue;
        // One object is left at least, otherwise the transaction would have been reopened above.
        print '<div class="warning">'.$langs->trans('BankSyncPostingPartlyDeleted').'</div>';
        break;
    }

    if (!empty($preview['posting_items']) && count($preview['posting_items']) > 1) {
        print '<div class="div-table-responsive"><table class="noborder centpercent">';
        print '<tr class="liste_titre"><th>'.$langs->trans('BankSyncPostingNativeObject').'</th><th class="right">'.$langs->trans('Amount').'</th><th class="right">'.$langs->trans('BankSyncPostingBankLine').'</th></tr>';
        foreach ($preview['posting_items'] as $item) {
            $url = banksyncNativeObjectUrl((string) $item->native_object_type, (int) $item->native_object_id);
            print '<tr class="oddeven"><td>';
            print BankSyncTransactionCard::nativeLink($db, (string) $item->native_object_type, (int) $item->native_object_id, $url);
            print '</td><td class="right">'.BankSyncTransactionCard::money($item->amount, $currency).'</td>';
            print '<td class="right">#'.((int) $item->fk_bank).'</td></tr>';
        }
        print '</table></div><br>';
    }
}

if (!empty($preview['errors'])) {
    $visibleErrors = array();
    foreach (array_unique($preview['errors']) as $message) {
        if ($alreadyPosted && (string) $message === 'BankSyncPostingAlreadyPosted') continue;
        $visibleErrors[] = $message;
    }
    if (!empty($visibleErrors)) {
        print '<div class="error">';
        foreach ($visibleErrors as $message) print '<div>'.dol_escape_htmltag(banksyncPostingMessage($langs, $message)).'</div>';
        print '</div>';
    }
}
if (!empty($preview['warnings'])) {
    print '<div class="warning">';
    foreach (array_unique($preview['warnings']) as $message) print '<div>'.dol_escape_htmltag(banksyncPostingMessage($langs, $message)).'</div>';
    foreach (array('transfer_existing_line', 'possible_duplicate') as $lineKey) {
        if (empty($preview[$lineKey])) continue;
        $line = $preview[$lineKey];
        print '<div><a href="'.dol_buildpath('/compta/bank/line.php?rowid='.(int) $line['line_id'], 1).'">'.$langs->trans('BankSyncPostingBankLine').' #'.((int) $line['line_id']).'</a> ('.dol_escape_htmltag(banksyncDateLabel((string) $line['date'])).')</div>';
    }
    print '</div>';
}

print load_fiche_titre($langs->trans('BankSyncPostingTarget'), '', '');
print '<div class="div-table-responsive"><table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans('BankSyncMatchTarget').'</th><th>'.$langs->trans('Ref').'</th><th>'.$langs->trans('Label').'</th><th class="right">'.$langs->trans('BankSyncAllocation').'</th><th class="right">'.$langs->trans('BankSyncPostingRemainingBefore').'</th><th class="right">'.$langs->trans('BankSyncPostingRemainingAfter').'</th></tr>';
if (empty($preview['rows'])) {
    print '<tr><td colspan="6"><span class="opacitymedium">'.$langs->trans('BankSyncNoCandidates').'</span></td></tr>';
} else {
    foreach ($preview['rows'] as $row) {
        $targetKey = 'BankSyncTarget_'.(string) $row['target_type'];
        $targetLabel = $langs->trans($targetKey);
        if ($targetLabel === $targetKey) $targetLabel = (string) $row['target_type'];
        print '<tr class="oddeven"><td>'.dol_escape_htmltag($targetLabel).'</td><td>';
        print BankSyncTransactionCard::targetLink($db, (string) $row['target_type'], (int) $row['target_id'], (string) $row['ref'], (string) $row['url']);
        print '</td><td>'.dol_escape_htmltag((string) $row['label']).'</td>';
        print '<td class="right nowraponall amount">'.BankSyncTransactionCard::money($row['allocated_amount'], $currency).'</td>';
        print '<td class="right nowraponall amount">'.($row['remaining_before'] === null ? '—' : BankSyncTransactionCard::money($row['remaining_before'], $currency).($alreadyPosted ? '' : BankSyncTransactionCard::foreignAmount($row))).'</td>';
        print '<td class="right nowraponall amount">'.($row['remaining_after'] === null ? '—' : BankSyncTransactionCard::money($row['remaining_after'], $currency)).'</td></tr>';
    }
}
print '</table></div>';

if (!empty($preview['rounding_adjustment'])) {
    $rounding = $preview['rounding_adjustment'];
    print BankSyncTransactionCard::info($langs->trans($rounding['is_loss'] ? 'BankSyncPostingRoundingLoss' : 'BankSyncPostingRoundingGain', price($rounding['amount']).' '.(string) $preview['currency'], (string) $rounding['accountancy_code']));
} elseif (abs((float) $preview['rounding_difference']) > 0.00001) {
    print '<br><div class="warning">'.$langs->trans('BankSyncRoundingDifference').': <strong>'.price(abs((float) $preview['rounding_difference'])).' '.dol_escape_htmltag((string) $preview['currency']).'</strong></div>';
}

if (!empty($preview['exchange_adjustment'])) {
    $exchange = $preview['exchange_adjustment'];
    $account = (string) $exchange['accountancy_code'] !== '' ? (string) $exchange['accountancy_code'] : '—';
    print BankSyncTransactionCard::info($langs->trans($exchange['is_loss'] ? 'BankSyncPostingExchangeLoss' : 'BankSyncPostingExchangeGain', price($exchange['amount']).' '.$currency, $account));
}

print '<br><div class="opacitymedium">'.$langs->trans('BankSyncPostingPreviewOnly').'</div>';
llxFooter();
$db->close();

<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/paiementfourn.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/paymentvarious.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/sociales/class/chargesociales.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/sociales/class/paymentsocialcontribution.class.php';
require_once DOL_DOCUMENT_ROOT.'/salaries/class/salary.class.php';
require_once DOL_DOCUMENT_ROOT.'/salaries/class/paymentsalary.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/tva/class/tva.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/tva/class/paymentvat.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/accountancy/class/accountingaccount.class.php';
require_once __DIR__.'/banksyncmatchmanager.class.php';
require_once __DIR__.'/banksyncpostingmanager.class.php';

/**
 * Builds a posting preview and, after explicit confirmation, creates native
 * Dolibarr payment objects through Dolibarr domain APIs.
 *
 * IMPORTANT: no direct SQL writes to Dolibarr core business tables are made here.
 * SQL in this class is limited to BankSync-owned staging/audit metadata.
 */
class BankSyncPostingService
{
    /** Days that may lie between the two bank statements' booking dates of one transfer. */
    const TRANSFER_WINDOW_DAYS = 7;
    /** Days around the bank date in which an unlinked bank line of the same amount may be the same payment. */
    const DUPLICATE_WINDOW_DAYS = 7;

    /** @var DoliDB */
    private $db;
    /** @var int */
    private $entity;
    /** @var BankSyncMatchManager */
    private $matchManager;
    /** @var BankSyncPostingManager */
    private $postingManager;

    public function __construct($db, $entity)
    {
        $this->db = $db;
        $this->entity = (int) $entity;
        $this->matchManager = new BankSyncMatchManager($db, $entity);
        $this->postingManager = new BankSyncPostingManager($db, $entity);
    }

    /** @return array<string,mixed> */
    public function buildPreview($transaction)
    {
        global $conf;

        $preview = array(
            'postable' => false,
            'kind' => '',
            'payment_code' => '',
            'payment_mode_id' => 0,
            'bank_account_id' => !empty($transaction->fk_bank_account) ? (int) $transaction->fk_bank_account : 0,
            'bank_account_label' => trim((string) (!empty($transaction->bank_account_label) ? $transaction->bank_account_label : $transaction->bank_account_ref)),
            'bank_amount' => abs((float) $transaction->amount,
            ),
            'signed_bank_amount' => (float) $transaction->amount,
            'currency' => (string) $transaction->currency,
            'booking_date' => (string) $transaction->booking_date,
            'reference' => (string) $transaction->reference,
            'counterparty' => (string) $transaction->counterparty_name,
            'rows' => array(),
            'warnings' => array(),
            'errors' => array(),
            'rounding_difference' => 0.0,
            'rounding_adjustment' => null,
            'exchange_adjustment' => null,
            'exchange_unusual' => false,
            'bank_fee_accountancy_code' => '',
            'existing_posting' => null,
            'transfer_existing_line' => null,
            'possible_duplicate' => null,
            'posting_items' => array(),
        );

        $existingPosting = $this->postingManager->getForTransaction((int) $transaction->rowid);
        $existingIsPosted = $existingPosting && (string) $existingPosting->status === 'posted';
        if ($existingPosting) {
            $preview['existing_posting'] = $existingPosting;
            $preview['posting_items'] = $this->postingManager->getItemsForPosting((int) $existingPosting->rowid);
            $preview['errors'][] = $existingIsPosted ? 'BankSyncPostingAlreadyPosted' : 'BankSyncPostingAlreadyInProgress';
        }

        if ((string) $transaction->status === 'ignored') $preview['errors'][] = 'BankSyncPostingTransactionIgnored';

        if ($preview['bank_account_id'] <= 0) {
            $preview['errors'][] = 'BankSyncPostingMissingBankAccount';
        } else {
            $account = new Account($this->db);
            if ($account->fetch($preview['bank_account_id']) <= 0) {
                $preview['errors'][] = 'BankSyncPostingBankAccountNotFound';
            } else {
                $preview['bank_account_label'] = trim((string) $account->label) !== '' ? (string) $account->label : (string) $account->ref;
                $accountCurrency = trim((string) $account->currency_code);
                if (!$existingIsPosted && $accountCurrency !== '' && strtoupper($accountCurrency) !== strtoupper($preview['currency'])) {
                    $preview['errors'][] = 'BankSyncPostingBankCurrencyMismatch';
                }
            }
        }

        $isForeignAccount = strtoupper($preview['currency']) !== strtoupper((string) $conf->currency);
        $foreignUnsupported = !$existingIsPosted && $isForeignAccount;

        if ((string) $transaction->bank_event_type === 'bank_fee') {
            if ($foreignUnsupported) $preview['errors'][] = 'BankSyncPostingForeignCurrencyNotSupportedYet';
            $preview['kind'] = BankSyncMatchManager::TARGET_BANK_FEE;
            $preview['payment_code'] = $this->inferBankFeePaymentCode($transaction);
            $preview['payment_mode_id'] = (int) dol_getIdFromCode($this->db, $preview['payment_code'], 'c_paiement', 'code', 'id', 1);
            if (!$existingIsPosted && $preview['payment_mode_id'] <= 0) $preview['errors'][] = 'BankSyncPostingPaymentCodeNotFound';

            $preview['bank_fee_accountancy_code'] = getDolGlobalString('BANKSYNC_BANK_FEE_ACCOUNTANCY_CODE');
            if (!$existingIsPosted && isModEnabled('accounting')) {
                if (trim($preview['bank_fee_accountancy_code']) === '') {
                    $preview['errors'][] = 'BankSyncPostingBankFeeAccountancyCodeRequired';
                } else {
                    $accountingAccount = new AccountingAccount($this->db);
                    $accountResult = $accountingAccount->fetch(0, (string) $preview['bank_fee_accountancy_code'], 1);
                    if ($accountResult <= 0 || empty($accountingAccount->active)) $preview['errors'][] = 'BankSyncPostingBankFeeAccountancyCodeInvalid';
                }
            }

            $preview['rows'][] = array(
                'target_type' => BankSyncMatchManager::TARGET_BANK_FEE,
                'target_id' => 0,
                'ref' => (string) $transaction->transaction_code,
                'label' => trim((string) $transaction->transaction_type) !== '' ? (string) $transaction->transaction_type : (string) $transaction->counterparty_name,
                'thirdparty' => (string) $transaction->counterparty_name,
                'allocated_amount' => abs((float) $transaction->amount),
                'remaining_before' => null,
                'remaining_after' => null,
                'url' => '',
            );
            $preview = $this->flagDuplicate($transaction, $preview, $existingIsPosted);
            $preview['postable'] = empty($preview['errors']);
            return $preview;
        }

        $summary = $this->matchManager->getAllocationSummary((int) $transaction->rowid);
        $preview['rounding_difference'] = (float) $summary['rounding_difference'];
        if (!$existingIsPosted && empty($summary['balanced'])) $preview['errors'][] = 'BankSyncPostingTransactionNotBalanced';

        $settlements = array();
        foreach ($this->matchManager->getForTransaction((int) $transaction->rowid) as $match) {
            if ((string) $match->status === 'confirmed' || ($existingIsPosted && (string) $match->status === 'posted')) {
                $settlements[] = $match;
            } elseif ((string) $match->status === 'posted') {
                $preview['errors'][] = 'BankSyncPostingAlreadyPosted';
            }
        }
        if (empty($settlements)) {
            if (!$existingIsPosted) $preview['errors'][] = 'BankSyncPostingNoConfirmedMatches';
            return $preview;
        }

        $targetType = (string) $settlements[0]->target_type;
        // Only the payment of an invoice carries its amount in the company currency to the bank line.
        if ($foreignUnsupported && !in_array($targetType, array(BankSyncMatchManager::TARGET_CUSTOMER_INVOICE, BankSyncMatchManager::TARGET_SUPPLIER_INVOICE), true)) $preview['errors'][] = 'BankSyncPostingForeignCurrencyNotSupportedYet';
        if (!$existingIsPosted && abs((float) $summary['rounding_difference']) > 0.00001
            && !in_array($targetType, array(BankSyncMatchManager::TARGET_CUSTOMER_INVOICE, BankSyncMatchManager::TARGET_SUPPLIER_INVOICE), true)) {
            $preview['errors'][] = 'BankSyncPostingRoundingPolicyRequired';
        }
        if ($targetType === BankSyncMatchManager::TARGET_INTERNAL_TRANSFER) {
            return $this->buildTransferPreview($transaction, $settlements, $preview, $existingIsPosted);
        }
        if ($targetType === BankSyncMatchManager::TARGET_RETURNED_PAYMENT) {
            return $this->buildReturnedPreview($transaction, $settlements, $preview, $existingIsPosted);
        }
        if (!in_array($targetType, array(
            BankSyncMatchManager::TARGET_CUSTOMER_INVOICE,
            BankSyncMatchManager::TARGET_SUPPLIER_INVOICE,
            BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION,
            BankSyncMatchManager::TARGET_VAT,
            BankSyncMatchManager::TARGET_SALARY,
        ), true)) {
            $preview['errors'][] = 'BankSyncPostingTargetNotSupportedYet';
            return $preview;
        }
        $preview['kind'] = $targetType;
        $preview['payment_code'] = trim((string) $transaction->dolibarr_payment_code);
        // A bank code that the classifier does not know yet should not block the posting.
        if ($preview['payment_code'] === '' && in_array((string) $transaction->bank_event_type, array('', 'other'), true)) $preview['payment_code'] = 'VIR';
        if (!$existingIsPosted) {
            if ($preview['payment_code'] === '') {
                $preview['errors'][] = 'BankSyncPostingMissingPaymentCode';
            } else {
                $preview['payment_mode_id'] = (int) dol_getIdFromCode($this->db, $preview['payment_code'], 'c_paiement', 'code', 'id', 1);
                if ($preview['payment_mode_id'] <= 0) $preview['errors'][] = 'BankSyncPostingPaymentCodeNotFound';
            }
        } elseif ($preview['payment_code'] !== '') {
            $preview['payment_mode_id'] = (int) dol_getIdFromCode($this->db, $preview['payment_code'], 'c_paiement', 'code', 'id', 1);
        }

        $thirdpartyTotals = array();
        $exchangeDifference = 0.0;
        foreach ($settlements as $match) {
            if ((string) $match->target_type !== $targetType) {
                $preview['errors'][] = 'BankSyncPostingMixedTargetTypes';
                continue;
            }
            $allocated = (float) $match->allocated_amount;
            $isInvoice = in_array($targetType, array(BankSyncMatchManager::TARGET_CUSTOMER_INVOICE, BankSyncMatchManager::TARGET_SUPPLIER_INVOICE), true);
            // Only a credit note may lower the payment.
            if (abs($allocated) <= 0.00001 || ($allocated < 0 && !$isInvoice)) {
                $preview['errors'][] = 'BankSyncPostingInvalidAllocation';
                continue;
            }

            $invoiceThirdpartyId = 0;
            $view = null;
            $settled = null;
            if ($targetType === BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION) {
                $charge = new ChargeSociales($this->db);
                if ($charge->fetch((int) $match->target_id) <= 0) {
                    $preview['errors'][] = 'BankSyncPostingSocialContributionNotFound';
                    continue;
                }
                $remaining = (float) $charge->amount - (float) $charge->getSommePaiement();
                $ref = (string) $charge->ref;
                $period = !empty($charge->period) ? dol_print_date($charge->period, 'day') : '';
                $label = trim((string) $charge->label);
                if (trim((string) $charge->type_label) !== '') $label .= ($label !== '' ? ' — ' : '').(string) $charge->type_label;
                if ($period !== '') $label .= ' ['.$period.']';
                $url = '/compta/sociales/card.php?id='.(int) $charge->id;
            } elseif ($targetType === BankSyncMatchManager::TARGET_VAT) {
                $vat = new Tva($this->db);
                if ($vat->fetch((int) $match->target_id) <= 0) {
                    $preview['errors'][] = 'BankSyncPostingVatNotFound';
                    continue;
                }
                $remaining = (float) $vat->amount - (float) $vat->getSommePaiement();
                $ref = '#'.(int) $vat->id;
                $label = trim((string) $vat->label) !== '' ? (string) $vat->label : 'VAT';
                $url = '/compta/tva/card.php?id='.(int) $vat->id;
            } elseif ($targetType === BankSyncMatchManager::TARGET_SALARY) {
                $salary = new Salary($this->db);
                if ($salary->fetch((int) $match->target_id) <= 0 || (int) $salary->id <= 0) { // fetch() returns 1 for a missing salary too
                    $preview['errors'][] = 'BankSyncPostingSalaryNotFound';
                    continue;
                }
                $remaining = (float) $salary->amount - (float) $salary->getSommePaiement();
                $ref = trim((string) $salary->ref) !== '' ? (string) $salary->ref : '#'.(int) $salary->id;
                $employee = new User($this->db);
                $label = (int) $salary->fk_user > 0 && $employee->fetch((int) $salary->fk_user) > 0 ? $employee->getFullName($GLOBALS['langs']) : trim((string) $salary->label);
                if (!empty($salary->dateep)) $label .= ' ['.dol_print_date($salary->datesp, 'day').' – '.dol_print_date($salary->dateep, 'day').']';
                $url = '/salaries/card.php?id='.(int) $salary->id;
            } elseif ($targetType === BankSyncMatchManager::TARGET_CUSTOMER_INVOICE) {
                $invoice = new Facture($this->db);
                if ($invoice->fetch((int) $match->target_id) <= 0) {
                    $preview['errors'][] = 'BankSyncPostingInvoiceNotFound';
                    continue;
                }
                $invoice->fetch_thirdparty();
                $invoiceThirdpartyId = !empty($invoice->thirdparty->id) ? (int) $invoice->thirdparty->id : (int) $invoice->socid;
                $remaining = (float) $invoice->total_ttc - (float) $invoice->getSommePaiement();
                $ref = (string) $invoice->ref;
                $url = '/compta/facture/card.php?facid='.(int) $invoice->id;
                $label = !empty($invoice->thirdparty->name) ? (string) $invoice->thirdparty->name : '';
            } else {
                $invoice = new FactureFournisseur($this->db);
                if ($invoice->fetch((int) $match->target_id) <= 0) {
                    $preview['errors'][] = 'BankSyncPostingInvoiceNotFound';
                    continue;
                }
                $invoice->fetch_thirdparty();
                $invoiceThirdpartyId = !empty($invoice->thirdparty->id) ? (int) $invoice->thirdparty->id : (int) $invoice->socid;
                $remaining = (float) $invoice->total_ttc - (float) $invoice->getSommePaiement();
                $ref = trim((string) $invoice->ref_supplier) !== '' ? (string) $invoice->ref_supplier : (string) $invoice->ref;
                $url = '/fourn/facture/card.php?facid='.(int) $invoice->id;
                $label = !empty($invoice->thirdparty->name) ? (string) $invoice->thirdparty->name : '';
            }

            $amountCurrency = '';
            if ($isInvoice) {
                $money = BankSyncInvoiceCurrency::load($this->db, $this->entity, $targetType, (int) $match->target_id);
                $view = $money ? BankSyncInvoiceCurrency::view($preview['currency'], (string) $conf->currency, $money, $remaining) : null;
                if ($view === null) {
                    $preview['errors'][] = 'BankSyncPostingInvoiceOtherCurrency';
                    continue;
                }
                if ($view['mode'] !== BankSyncInvoiceCurrency::MODE_SAME) {
                    $settled = $match->settled_amount !== null ? (float) $match->settled_amount : $this->matchManager->settlementFor((int) $transaction->rowid, $targetType, (int) $match->target_id, $allocated);
                }
                if ($view['mode'] === BankSyncInvoiceCurrency::MODE_FOREIGN) {
                    $remaining = (float) $view['open'];
                    $amountCurrency = (string) $view['currency'];
                    // Without the module Dolibarr would take the foreign amount for the company currency.
                    if (!$existingIsPosted && !isModEnabled('multicurrency')) $preview['errors'][] = 'BankSyncPostingMulticurrencyRequired';
                    // Dolibarr rounds both amounts of a payment to this many decimals.
                    if (!$existingIsPosted && abs($allocated - round($allocated, getDolGlobalInt('MAIN_MAX_DECIMALS_TOT', 2))) > 0.00001) $preview['errors'][] = 'BankSyncPostingDecimalsRequired';
                }
            }
            $isExchange = $view !== null && $view['mode'] === BankSyncInvoiceCurrency::MODE_EXCHANGE;
            // What the native payment records, in the currency of the bank account.
            $paymentAmount = $isExchange ? (float) $settled : $allocated;
            if ($isExchange) {
                $exchangeDifference += $allocated - $paymentAmount;
                if (!BankSyncInvoiceCurrency::isNear($allocated, $paymentAmount)) $preview['exchange_unusual'] = true;
            }

            $partnerKey = $invoiceThirdpartyId.'|'.($view !== null ? (string) $view['currency'] : '');
            if ($isInvoice) {
                if (!isset($thirdpartyTotals[$partnerKey])) $thirdpartyTotals[$partnerKey] = 0.0;
                $thirdpartyTotals[$partnerKey] += $paymentAmount;
            }

            if (!$existingIsPosted && !BankSyncMatchManager::allocationFits($paymentAmount, $remaining, $amountCurrency)) $preview['errors'][] = 'BankSyncPostingAllocationExceedsCurrentRemaining';

            $remainingBefore = $existingIsPosted ? $remaining + $paymentAmount : $remaining;
            $remainingAfter = $existingIsPosted ? $remaining : $remaining - $paymentAmount;
            $preview['rows'][] = array(
                'target_type' => $targetType,
                'target_id' => (int) $match->target_id,
                'match_id' => (int) $match->rowid,
                'ref' => $ref,
                'label' => $label,
                'thirdparty' => $label,
                'thirdparty_id' => $invoiceThirdpartyId,
                'allocated_amount' => $allocated,
                'payment_amount' => $paymentAmount,
                'payment_key' => $partnerKey,
                'remaining_before' => $remainingBefore,
                'remaining_after' => $remainingAfter,
                'url' => $url,
                'amount_currency' => $amountCurrency,
            ) + ($view !== null ? BankSyncInvoiceCurrency::fields($view) : array());
            if (!$existingIsPosted && BankSyncMatchManager::isUnpayableFraction($remainingAfter, $amountCurrency)) $preview['warnings'][] = 'BankSyncPostingFractionSettled';
        }

        if (!$existingIsPosted && $targetType === BankSyncMatchManager::TARGET_CUSTOMER_INVOICE && (float) $transaction->amount < 0) $preview['errors'][] = 'BankSyncPostingUnexpectedDirection';
        if (!$existingIsPosted && $targetType === BankSyncMatchManager::TARGET_SUPPLIER_INVOICE && (float) $transaction->amount > 0) $preview['errors'][] = 'BankSyncPostingUnexpectedDirection';
        if (!$existingIsPosted && in_array($targetType, array(BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION, BankSyncMatchManager::TARGET_VAT, BankSyncMatchManager::TARGET_SALARY), true) && (float) $transaction->amount > 0) $preview['errors'][] = 'BankSyncPostingUnexpectedDirection';

        if ($targetType === BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION && count($preview['rows']) > 1) $preview['warnings'][] = 'BankSyncPostingSocialContributionSplitBankLines';
        if ($targetType === BankSyncMatchManager::TARGET_VAT && count($preview['rows']) > 1) $preview['warnings'][] = 'BankSyncPostingVatSplitBankLines';
        if ($targetType === BankSyncMatchManager::TARGET_SALARY && count($preview['rows']) > 1) $preview['warnings'][] = 'BankSyncPostingSalarySplitBankLines';

        if (count($thirdpartyTotals) > 1) {
            $preview['warnings'][] = count(array_unique(array_column($preview['rows'], 'thirdparty_id'))) > 1 ? 'BankSyncPostingPartnerSplitBankLines' : 'BankSyncPostingCurrencySplitBankLines';
            // A payment cannot be negative, so a credit note needs a larger invoice of its own partner.
            if (!$existingIsPosted && min($thirdpartyTotals) <= 0.00001) $preview['errors'][] = 'BankSyncPostingPartnerTotalNotPositive';
        }

        if (!$existingIsPosted && in_array($targetType, array(BankSyncMatchManager::TARGET_CUSTOMER_INVOICE, BankSyncMatchManager::TARGET_SUPPLIER_INVOICE), true)) {
            $preview = $isForeignAccount ? $preview : $this->planRounding($transaction, $preview);
            if ($isForeignAccount && abs((float) $preview['rounding_difference']) > 0.00001) $preview['errors'][] = 'BankSyncPostingForeignRounding';
            $preview = $this->planExchange($transaction, $preview, $exchangeDifference);
        }
        $preview = $this->flagDuplicate($transaction, $preview, $existingIsPosted);

        $preview['postable'] = empty($preview['errors']);
        return $preview;
    }

    /**
     * A payment entered by hand can leave its document open, or belong to another one. Posting the
     * transaction would then put the same money into the books twice.
     *
     * @return array<string,mixed>
     */
    private function flagDuplicate($transaction, array $preview, $existingIsPosted)
    {
        if ($existingIsPosted || $preview['bank_account_id'] <= 0) return $preview;
        $prefix = $this->db->prefix();
        $date = "'".$this->db->escape((string) $transaction->booking_date)."'";
        $sql = 'SELECT b.rowid, b.dateo, b.label FROM '.$prefix.'bank AS b';
        $sql .= ' WHERE b.fk_account = '.((int) $preview['bank_account_id']);
        $sql .= ' AND ABS(b.amount - ('.number_format((float) $transaction->amount, 8, '.', '').')) < 0.00001';
        $sql .= ' AND ABS(DATEDIFF(b.dateo, '.$date.')) <= '.self::DUPLICATE_WINDOW_DAYS;
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM '.$prefix."banksync_posting AS p WHERE p.fk_bank = b.rowid AND p.status = 'posted')";
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM '.$prefix.'banksync_posting_item AS i WHERE i.fk_bank = b.rowid)';
        $sql .= ' ORDER BY ABS(DATEDIFF(b.dateo, '.$date.')) ASC, b.rowid ASC LIMIT 1';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$obj) return $preview;
        $preview['possible_duplicate'] = array('line_id' => (int) $obj->rowid, 'date' => (string) $obj->dateo);
        $preview['warnings'][] = 'BankSyncPostingPossibleDuplicate';
        return $preview;
    }

    /**
     * The bank moved up to the rounding tolerance more or less than the invoice total. The invoice
     * is paid in full, and the difference becomes a separate various payment on the account that
     * the accountant named. The two bank lines together give the bank amount.
     *
     * @return array<string,mixed>
     */
    private function planRounding($transaction, array $preview)
    {
        $difference = (float) $preview['rounding_difference'];
        $isIncoming = (float) $transaction->amount > 0;
        $shortRow = null;
        if (abs($difference) <= 0.00001) {
            // Less was paid: the allocation is the paid amount, and the rest is still open.
            $short = array();
            foreach ($preview['rows'] as $i => $row) {
                $left = (float) $row['remaining_after'];
                if ($left > 0.00001 && $left <= BankSyncMatchManager::roundingTolerance((string) $transaction->currency) + 0.00001 && !BankSyncMatchManager::isUnpayableFraction($left)) $short[] = $i;
            }
            if (count($short) !== 1) return $preview;
            $shortRow = $short[0];
            $difference = -(float) $preview['rows'][$shortRow]['remaining_after'];
        }

        // More money out or less money in than invoiced is a loss, the opposite is a gain.
        $isLoss = $isIncoming ? $difference < 0 : $difference > 0;
        $code = trim(getDolGlobalString($isLoss ? 'BANKSYNC_ROUNDING_LOSS_ACCOUNTANCY_CODE' : 'BANKSYNC_ROUNDING_GAIN_ACCOUNTANCY_CODE'));
        if ($code === '') {
            if ($shortRow === null) $preview['errors'][] = 'BankSyncPostingRoundingAccountRequired';
            else $preview['warnings'][] = 'BankSyncPostingRoundingLeavesOpen';
            return $preview;
        }
        if (isModEnabled('accounting')) {
            $accountingAccount = new AccountingAccount($this->db);
            if ($accountingAccount->fetch(0, $code, 1) <= 0 || empty($accountingAccount->active)) $preview['errors'][] = 'BankSyncPostingRoundingAccountInvalid';
        }
        if ($shortRow !== null) {
            $preview['rows'][$shortRow]['allocated_amount'] -= $difference;
            $preview['rows'][$shortRow]['payment_amount'] -= $difference;
            $preview['rows'][$shortRow]['remaining_after'] = 0.0;
            $preview['rounding_difference'] = $difference;
        }
        $preview['rounding_adjustment'] = array('amount' => abs($difference), 'difference' => $difference, 'is_loss' => $isLoss, 'accountancy_code' => $code);
        return $preview;
    }

    /**
     * The bank converted at another rate than the one of the invoice. The invoice is paid at its own
     * rate, and the difference becomes a separate various payment, like a rounding difference.
     *
     * @return array<string,mixed>
     */
    private function planExchange($transaction, array $preview, $difference)
    {
        if (abs($difference) <= 0.00001) return $preview;
        // Allocations are positive, so for an outgoing payment more than the book value is a loss.
        $isLoss = (float) $transaction->amount > 0 ? $difference < 0 : $difference > 0;
        $code = trim(getDolGlobalString($isLoss ? 'BANKSYNC_EXCHANGE_LOSS_ACCOUNTANCY_CODE' : 'BANKSYNC_EXCHANGE_GAIN_ACCOUNTANCY_CODE'));
        if ($code === '') {
            $preview['errors'][] = 'BankSyncPostingExchangeAccountRequired';
        } elseif (isModEnabled('accounting')) {
            $accountingAccount = new AccountingAccount($this->db);
            if ($accountingAccount->fetch(0, $code, 1) <= 0 || empty($accountingAccount->active)) $preview['errors'][] = 'BankSyncPostingExchangeAccountInvalid';
        }
        if ($preview['exchange_unusual']) $preview['warnings'][] = 'BankSyncPostingExchangeUnusual';
        $preview['exchange_adjustment'] = array('amount' => abs($difference), 'difference' => $difference, 'is_loss' => $isLoss, 'accountancy_code' => $code);
        return $preview;
    }

    /** @return array<string,mixed> */
    public function post($transaction, $user)
    {
        $preview = $this->buildPreview($transaction);
        if (empty($preview['postable'])) {
            throw new RuntimeException(!empty($preview['errors']) ? (string) $preview['errors'][0] : 'BankSyncPostingBlocked');
        }

        $depth = (int) $this->db->transaction_opened;
        $this->db->begin('BankSync native posting');
        try {
            $postingId = $this->postingManager->acquire((int) $transaction->rowid, (string) $preview['kind'], (int) $user->id);

            if ((string) $preview['kind'] === BankSyncMatchManager::TARGET_CUSTOMER_INVOICE
                || (string) $preview['kind'] === BankSyncMatchManager::TARGET_SUPPLIER_INVOICE) {
                $native = $this->postInvoicePayments($transaction, $preview, $user);
            } elseif ((string) $preview['kind'] === BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION) {
                $native = $this->postSocialContributions($transaction, $preview, $user);
            } elseif ((string) $preview['kind'] === BankSyncMatchManager::TARGET_VAT) {
                $native = $this->postVatPayments($transaction, $preview, $user);
            } elseif ((string) $preview['kind'] === BankSyncMatchManager::TARGET_SALARY) {
                $native = $this->postSalaries($transaction, $preview, $user);
            } elseif ((string) $preview['kind'] === BankSyncMatchManager::TARGET_BANK_FEE) {
                $native = $this->postBankFee($transaction, $preview, $user);
            } elseif ((string) $preview['kind'] === BankSyncMatchManager::TARGET_INTERNAL_TRANSFER) {
                $native = $this->postTransfer($transaction, $preview, $user);
            } elseif ((string) $preview['kind'] === BankSyncMatchManager::TARGET_RETURNED_PAYMENT) {
                $native = $this->postReturned($transaction, $preview, $user);
            } else {
                throw new RuntimeException('BankSyncPostingTargetNotSupportedYet');
            }

            $this->settleFractions($preview, $user);
            if (!empty($preview['rounding_adjustment']) || !empty($preview['exchange_adjustment'])) $native['items'] = $this->postDifferences($transaction, $preview, $native, $user);

            if (!empty($native['items']) && is_array($native['items'])) {
                foreach ($native['items'] as $item) {
                    $this->postingManager->addItem(
                        $postingId,
                        isset($item['target_type']) ? (string) $item['target_type'] : '',
                        isset($item['target_id']) ? (int) $item['target_id'] : 0,
                        (string) $item['native_object_type'],
                        (int) $item['native_object_id'],
                        (int) $item['bank_line_id'],
                        (float) $item['amount']
                    );
                }
            }

            $this->postingManager->markPosted($postingId, $native['native_object_type'], $native['native_object_id'], $native['bank_line_id'], (int) $user->id);
            $this->postingManager->markBankSyncObjectsPosted((int) $transaction->rowid, (int) $user->id);
            $this->db->commit('BankSync native posting');

            return array(
                'posting_id' => $postingId,
                'native_object_type' => $native['native_object_type'],
                'native_object_id' => $native['native_object_id'],
                'bank_line_id' => $native['bank_line_id'],
                'items' => isset($native['items']) ? $native['items'] : array(),
            );
        } catch (Throwable $e) {
            // A native method that throws leaves its own nested level open; the next posting of a list
            // would then never be committed.
            do {
                $this->db->rollback('BankSync native posting');
            } while ((int) $this->db->transaction_opened > $depth);
            throw $e;
        }
    }

    /** @return array<int,array<string,mixed>> Posting items: the invoice payments, the rounding and the exchange difference */
    private function postDifferences($transaction, array $preview, array $native, $user)
    {
        global $langs;
        $langs->load('banksync@banksync');
        $differences = array();
        foreach (array('rounding_adjustment' => 'BankSyncRoundingDifference', 'exchange_adjustment' => 'BankSyncExchangeDifference') as $key => $labelKey) {
            if (empty($preview[$key])) continue;
            $plan = $preview[$key];
            $label = $langs->transnoentitiesnoconv($labelKey).' '.implode(', ', array_column($preview['rows'], 'ref'));
            $payment = $this->createVariousPayment($transaction, $preview, $user, $plan['amount'], $plan['is_loss'] ? 0 : 1, dol_trunc($label, 250), $plan['accountancy_code']);
            $differences[] = array('native_object_type' => 'payment_various', 'native_object_id' => (int) $payment->id, 'bank_line_id' => (int) $payment->fk_bank, 'amount' => (float) $plan['difference']);
        }

        // Keep the match in step with the payment, which covers the whole invoice.
        $paid = 0.0;
        foreach ($preview['rows'] as $row) {
            $paid += (float) $row['payment_amount'];
            // An exchange difference leaves the match as it is: the bank amount stays allocated.
            if (!empty($row['exchange'])) continue;
            $this->matchManager->setStatus((int) $row['match_id'], 'confirmed', (int) $user->id, (int) $transaction->rowid, number_format((float) $row['allocated_amount'], 8, '.', ''));
        }
        $items = !empty($native['items']) ? $native['items']
            : array(array('native_object_type' => $native['native_object_type'], 'native_object_id' => $native['native_object_id'], 'bank_line_id' => $native['bank_line_id'], 'amount' => $paid));
        return array_merge($items, $differences);
    }

    /** Dolibarr closes a document only at a difference of exactly zero, so close it when just a fraction of a forint is left. */
    private function settleFractions(array $preview, $user)
    {
        foreach ($preview['rows'] as $row) {
            if ($row['remaining_after'] === null) continue;
            $type = (string) $row['target_type'];
            $currency = isset($row['amount_currency']) ? (string) $row['amount_currency'] : '';
            if ($currency !== '') {
                // Fully paid in its own currency, but the conversion may leave a forint open.
                if (abs((float) $row['remaining_after']) > 0.005) continue;
            } elseif (!BankSyncMatchManager::isUnpayableFraction($row['remaining_after'])) continue;
            if ($type === BankSyncMatchManager::TARGET_CUSTOMER_INVOICE) $target = new Facture($this->db);
            elseif ($type === BankSyncMatchManager::TARGET_SUPPLIER_INVOICE) $target = new FactureFournisseur($this->db);
            elseif ($type === BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION) $target = new ChargeSociales($this->db);
            elseif ($type === BankSyncMatchManager::TARGET_VAT) $target = new Tva($this->db);
            elseif ($type === BankSyncMatchManager::TARGET_SALARY) $target = new Salary($this->db);
            else continue;
            if ($target->fetch((int) $row['target_id']) <= 0) throw new RuntimeException('BankSyncPostingFractionSettleFailed');
            if ($currency !== '' && !empty($target->paye)) continue;
            if ($target->setPaid($user) < 0) throw new RuntimeException('BankSyncPostingFractionSettleFailed');
        }
    }

    /**
     * One native payment with its own bank line for each partner. Dolibarr's bank journal knows
     * the partner of a bank line only when there is a single one. A payment holds invoices of one
     * currency only, so a partner with several currencies gets one for each.
     *
     * @return array<string,mixed>
     */
    private function postInvoicePayments($transaction, $preview, $user)
    {
        $byPartner = array();
        foreach ($preview['rows'] as $row) $byPartner[(string) $row['payment_key']][] = $row;
        $items = array();
        foreach ($byPartner as $rows) {
            $native = $this->postInvoicePayment($transaction, $preview, $rows, (int) $rows[0]['thirdparty_id'], $user);
            $native['amount'] = array_sum(array_column($rows, 'payment_amount'));
            $items[] = $native;
        }
        if (empty($items)) throw new RuntimeException('BankSyncPostingNoConfirmedMatches');
        return array_merge($items[0], array('items' => count($items) > 1 ? $items : array()));
    }

    /** @return array<string,mixed> */
    private function postInvoicePayment($transaction, $preview, array $rows, $partnerId, $user)
    {
        global $conf;
        $thirdparty = new Societe($this->db);
        if ((int) $partnerId <= 0 || $thirdparty->fetch((int) $partnerId) <= 0) throw new RuntimeException('BankSyncPostingThirdpartyNotFound');

        $amounts = array(); $foreignAmounts = array(); $multicurrencyCode = array(); $multicurrencyTx = array();
        foreach ($rows as $row) {
            $id = (int) $row['target_id'];
            if ((string) $row['amount_currency'] !== '') $foreignAmounts[$id] = (float) $row['payment_amount'];
            else $amounts[$id] = (float) $row['payment_amount'];
            $invoice = ((string) $preview['kind'] === BankSyncMatchManager::TARGET_CUSTOMER_INVOICE) ? new Facture($this->db) : new FactureFournisseur($this->db);
            if ($invoice->fetch($id) <= 0) throw new RuntimeException('BankSyncPostingInvoiceNotFound');
            $multicurrencyCode[$id] = trim((string) $invoice->multicurrency_code) !== '' ? (string) $invoice->multicurrency_code : (string) $conf->currency;
            $multicurrencyTx[$id] = !empty($invoice->multicurrency_tx) ? (float) $invoice->multicurrency_tx : 1.0;
        }

        if ((string) $preview['kind'] === BankSyncMatchManager::TARGET_CUSTOMER_INVOICE) {
            $payment = new Paiement($this->db); $mode = 'payment'; $label = '(CustomerInvoicePayment)'; $nativeType = 'payment';
        } else {
            $payment = new PaiementFourn($this->db); $mode = 'payment_supplier'; $label = '(SupplierInvoicePayment)'; $nativeType = 'payment_supplier';
        }
        $payment->datepaye = $this->sqlDateToTimestamp((string) $preview['booking_date']);
        $payment->amounts = $amounts;
        // Dolibarr calculates the other side of the two at the rate of each invoice.
        $payment->multicurrency_amounts = $foreignAmounts;
        $payment->multicurrency_code = $multicurrencyCode;
        $payment->multicurrency_tx = $multicurrencyTx;
        $payment->paiementcode = (string) $preview['payment_code'];
        $payment->paiementid = (int) $preview['payment_mode_id'];
        $payment->num_payment = $this->bankReference($transaction);
        $payment->note_private = $this->auditNote($transaction);
        $payment->fk_account = (int) $preview['bank_account_id'];
        $paymentId = $payment->create($user, 1, $thirdparty);
        if ($paymentId <= 0) throw new RuntimeException($payment->error ? $payment->error : 'BankSyncPostingPaymentCreateFailed');
        $bankLineId = $payment->addPaymentToBank($user, $mode, $label, (int) $preview['bank_account_id'], '', '');
        if ($bankLineId <= 0) throw new RuntimeException($payment->error ? $payment->error : 'BankSyncPostingBankLineCreateFailed');
        return array('native_object_type' => $nativeType, 'native_object_id' => (int) $paymentId, 'bank_line_id' => (int) $bankLineId);
    }

    /** @return array<string,mixed> */
    private function postSocialContributions($transaction, $preview, $user)
    {
        $items = array();
        foreach ($preview['rows'] as $row) {
            $chargeId = (int) $row['target_id'];
            $amount = (float) $row['allocated_amount'];
            $payment = new PaymentSocialContribution($this->db);
            $payment->chid = $chargeId;
            $payment->fk_charge = $chargeId;
            $payment->datepaye = $this->sqlDateToTimestamp((string) $preview['booking_date']);
            $payment->amounts = array($chargeId => $amount);
            $payment->paiementtype = (int) $preview['payment_mode_id'];
            $payment->fk_typepaiement = (int) $preview['payment_mode_id'];
            $payment->num_payment = $this->bankReference($transaction);
            $payment->note = $this->auditNote($transaction);
            $payment->note_private = $payment->note;

            $paymentId = $payment->create($user, 1);
            if ($paymentId <= 0) throw new RuntimeException($payment->error ? $payment->error : 'BankSyncPostingPaymentCreateFailed');
            $result = $payment->addPaymentToBank($user, 'payment_sc', '(SocialContributionPayment)', (int) $preview['bank_account_id'], '', '');
            if ($result <= 0) throw new RuntimeException($payment->error ? $payment->error : 'BankSyncPostingBankLineCreateFailed');
            if ($payment->fetch((int) $paymentId) <= 0 || (int) $payment->fk_bank <= 0) throw new RuntimeException('BankSyncPostingBankLineCreateFailed');

            $items[] = array(
                'target_type' => BankSyncMatchManager::TARGET_SOCIAL_CONTRIBUTION,
                'target_id' => $chargeId,
                'native_object_type' => 'payment_social',
                'native_object_id' => (int) $paymentId,
                'bank_line_id' => (int) $payment->fk_bank,
                'amount' => $amount,
            );
        }
        if (empty($items)) throw new RuntimeException('BankSyncPostingNoConfirmedMatches');
        $first = $items[0];
        return array(
            'native_object_type' => 'payment_social',
            'native_object_id' => (int) $first['native_object_id'],
            'bank_line_id' => (int) $first['bank_line_id'],
            'items' => $items,
        );
    }

    /** @return array<string,mixed> One native payment with its own bank line for each salary, as Dolibarr links them one to one */
    private function postSalaries($transaction, $preview, $user)
    {
        $items = array();
        foreach ($preview['rows'] as $row) {
            $salaryId = (int) $row['target_id'];
            $amount = (float) $row['allocated_amount'];
            $payment = new PaymentSalary($this->db);
            $payment->fk_salary = $salaryId;
            $payment->datep = $this->sqlDateToTimestamp((string) $preview['booking_date']);
            $payment->datev = $payment->datep;
            $payment->amounts = array($salaryId => $amount);
            $payment->fk_typepayment = (int) $preview['payment_mode_id'];
            $payment->num_payment = $this->bankReference($transaction);
            $payment->note = $this->auditNote($transaction);
            $payment->note_private = $payment->note;

            $paymentId = $payment->create($user, 1);
            if ($paymentId <= 0) throw new RuntimeException($payment->error ? $payment->error : 'BankSyncPostingPaymentCreateFailed');
            $result = $payment->addPaymentToBank($user, 'payment_salary', '(SalaryPayment)', (int) $preview['bank_account_id'], '', '');
            if ($result <= 0) throw new RuntimeException($payment->error ? $payment->error : 'BankSyncPostingBankLineCreateFailed');
            if ($payment->fetch((int) $paymentId) <= 0 || (int) $payment->fk_bank <= 0) throw new RuntimeException('BankSyncPostingBankLineCreateFailed');

            $items[] = array(
                'target_type' => BankSyncMatchManager::TARGET_SALARY,
                'target_id' => $salaryId,
                'native_object_type' => 'payment_salary',
                'native_object_id' => (int) $paymentId,
                'bank_line_id' => (int) $payment->fk_bank,
                'amount' => $amount,
            );
        }
        if (empty($items)) throw new RuntimeException('BankSyncPostingNoConfirmedMatches');
        return array(
            'native_object_type' => 'payment_salary',
            'native_object_id' => (int) $items[0]['native_object_id'],
            'bank_line_id' => (int) $items[0]['bank_line_id'],
            'items' => $items,
        );
    }

    /** @return array<string,mixed> */
    private function postVatPayments($transaction, $preview, $user)
    {
        $items = array();
        foreach ($preview['rows'] as $row) {
            $vatId = (int) $row['target_id'];
            $amount = (float) $row['allocated_amount'];
            $payment = new PaymentVAT($this->db);
            $payment->chid = $vatId;
            $payment->fk_tva = $vatId;
            $payment->datepaye = $this->sqlDateToTimestamp((string) $preview['booking_date']);
            $payment->amounts = array($vatId => $amount);
            $payment->paiementtype = (int) $preview['payment_mode_id'];
            $payment->fk_typepaiement = (int) $preview['payment_mode_id'];
            $payment->num_payment = $this->bankReference($transaction);
            $payment->note = $this->auditNote($transaction);
            $payment->note_private = $payment->note;

            $paymentId = $payment->create($user, 1);
            if ($paymentId <= 0) throw new RuntimeException($payment->error ? $payment->error : 'BankSyncPostingPaymentCreateFailed');
            $result = $payment->addPaymentToBank($user, 'payment_vat', '(VATPayment)', (int) $preview['bank_account_id'], '', '');
            if ($result <= 0) throw new RuntimeException($payment->error ? $payment->error : 'BankSyncPostingBankLineCreateFailed');
            if ($payment->fetch((int) $paymentId) <= 0 || (int) $payment->fk_bank <= 0) throw new RuntimeException('BankSyncPostingBankLineCreateFailed');

            $items[] = array(
                'target_type' => BankSyncMatchManager::TARGET_VAT,
                'target_id' => $vatId,
                'native_object_type' => 'payment_vat',
                'native_object_id' => (int) $paymentId,
                'bank_line_id' => (int) $payment->fk_bank,
                'amount' => $amount,
            );
        }
        if (empty($items)) throw new RuntimeException('BankSyncPostingNoConfirmedMatches');
        $first = $items[0];
        return array(
            'native_object_type' => 'payment_vat',
            'native_object_id' => (int) $first['native_object_id'],
            'bank_line_id' => (int) $first['bank_line_id'],
            'items' => $items,
        );
    }

    /** @return array<string,mixed> */
    private function postBankFee($transaction, $preview, $user)
    {
        $label = trim((string) $transaction->transaction_type) !== '' ? (string) $transaction->transaction_type : 'Bank fee';
        $payment = $this->createVariousPayment($transaction, $preview, $user, abs((float) $transaction->amount), ((float) $transaction->amount < 0) ? 0 : 1, $label, (string) $preview['bank_fee_accountancy_code']);
        return array('native_object_type' => 'payment_various', 'native_object_id' => (int) $payment->id, 'bank_line_id' => (int) $payment->fk_bank, 'items' => array());
    }

    /**
     * Money sent by mistake and its return settle no document. Each side is a various payment on
     * the same account, where the two cancel out.
     *
     * @return array<string,mixed>
     */
    private function buildReturnedPreview($transaction, array $settlements, array $preview, $existingIsPosted)
    {
        $preview['kind'] = BankSyncMatchManager::TARGET_RETURNED_PAYMENT;
        $otherId = (int) $settlements[0]->target_id;
        if (count($settlements) !== 1) $preview['errors'][] = 'BankSyncPostingMixedTargetTypes';
        $preview['payment_code'] = trim((string) $transaction->dolibarr_payment_code) !== '' ? trim((string) $transaction->dolibarr_payment_code) : 'VIR';
        $preview['payment_mode_id'] = (int) dol_getIdFromCode($this->db, $preview['payment_code'], 'c_paiement', 'code', 'id', 1);
        $preview['returned_accountancy_code'] = trim(getDolGlobalString('BANKSYNC_RETURNED_ACCOUNTANCY_CODE'));
        if (!$existingIsPosted) {
            if ($preview['payment_mode_id'] <= 0) $preview['errors'][] = 'BankSyncPostingPaymentCodeNotFound';
            if ($this->matchManager->returnedCounterpart($otherId) !== (int) $transaction->rowid) $preview['errors'][] = 'BankSyncReturnedOtherTaken';
            if (isModEnabled('accounting')) {
                $accountingAccount = new AccountingAccount($this->db);
                if ($preview['returned_accountancy_code'] === '') $preview['errors'][] = 'BankSyncPostingReturnedAccountRequired';
                elseif ($accountingAccount->fetch(0, $preview['returned_accountancy_code'], 1) <= 0 || empty($accountingAccount->active)) $preview['errors'][] = 'BankSyncPostingReturnedAccountInvalid';
            }
        }
        $preview['rows'][] = array(
            'target_type' => BankSyncMatchManager::TARGET_RETURNED_PAYMENT,
            'target_id' => $otherId,
            'match_id' => (int) $settlements[0]->rowid,
            'ref' => '#'.$otherId,
            'label' => (string) $transaction->reference,
            'thirdparty' => (string) $transaction->counterparty_name,
            'allocated_amount' => abs((float) $transaction->amount),
            'remaining_before' => null,
            'remaining_after' => null,
            'url' => '/banksync/reconcile.php?id='.$otherId,
        );
        $preview = $this->flagDuplicate($transaction, $preview, $existingIsPosted);
        $preview['postable'] = empty($preview['errors']);
        return $preview;
    }

    /** @return array<string,mixed> */
    private function postReturned($transaction, array $preview, $user)
    {
        global $langs;
        $langs->load('banksync@banksync');
        $label = dol_trunc($langs->transnoentitiesnoconv('BankSyncTarget_returned_payment').': '.(string) $transaction->counterparty_name, 250);
        $payment = $this->createVariousPayment($transaction, $preview, $user, abs((float) $transaction->amount), (float) $transaction->amount < 0 ? 0 : 1, $label, (string) $preview['returned_accountancy_code']);
        return array('native_object_type' => 'payment_various', 'native_object_id' => (int) $payment->id, 'bank_line_id' => (int) $payment->fk_bank, 'items' => array());
    }

    /** Dolibarr creates and links the bank line of a various payment. $sens: 0 = money out, 1 = money in. */
    private function createVariousPayment($transaction, $preview, $user, $amount, $sens, $label, $accountancyCode)
    {
        $payment = new PaymentVarious($this->db);
        $payment->fk_account = (int) $preview['bank_account_id'];
        $payment->accountid = $payment->fk_account;
        $payment->datep = $this->sqlDateToTimestamp((string) $preview['booking_date']);
        $payment->datev = $payment->datep;
        $payment->amount = (float) $amount;
        $payment->label = (string) $label;
        $payment->note_private = $this->auditNote($transaction);
        $payment->note = $payment->note_private;
        $payment->type_payment = (int) $preview['payment_mode_id'];
        $payment->num_payment = $this->bankReference($transaction);
        $payment->fk_user_author = (int) $user->id;
        $payment->accountancy_code = (string) $accountancyCode;
        $payment->subledger_account = '';
        $payment->sens = (int) $sens;
        $paymentId = $payment->create($user);
        if ($paymentId <= 0) throw new RuntimeException($payment->error ? $payment->error : 'BankSyncPostingPaymentCreateFailed');
        if ($payment->fetch($paymentId, $user) <= 0) throw new RuntimeException('BankSyncPostingPaymentFetchFailed');
        if ((int) $payment->fk_bank <= 0) throw new RuntimeException('BankSyncPostingBankLineCreateFailed');
        return $payment;
    }

    /**
     * A transfer moves the whole bank amount between the transaction's bank account and one
     * other account of the books.
     *
     * buildTransferPreview() and postTransfer() are based on SdWa5/banksync 1.2.0
     * (GPL-3.0-or-later), https://github.com/SdWa5/banksync
     *
     * @return array<string,mixed>
     */
    private function buildTransferPreview($transaction, array $settlements, array $preview, $existingIsPosted)
    {
        $preview['kind'] = BankSyncMatchManager::TARGET_INTERNAL_TRANSFER;
        if (count($settlements) !== 1) {
            $preview['errors'][] = 'BankSyncPostingTransferSingleTarget';
            return $preview;
        }
        $match = $settlements[0];
        $other = new Account($this->db);
        if ((int) $match->target_id <= 0 || $other->fetch((int) $match->target_id) <= 0) {
            $preview['errors'][] = 'BankSyncPostingTransferAccountNotFound';
            return $preview;
        }

        if (!$existingIsPosted) {
            if ((int) $other->id === (int) $preview['bank_account_id']) $preview['errors'][] = 'BankSyncPostingTransferSameAccount';
            if (strtoupper(trim((string) $other->currency_code)) !== strtoupper($preview['currency'])) $preview['errors'][] = 'BankSyncPostingBankCurrencyMismatch';

            $preview['transfer_existing_line'] = $this->findBookedTransfer($transaction, (int) $other->id);
            if ($preview['transfer_existing_line']) {
                $preview['warnings'][] = 'BankSyncPostingTransferAlreadyBooked';
            } else {
                if (!empty($other->clos)) $preview['errors'][] = 'BankSyncPostingTransferAccountClosed';
                $preview['payment_code'] = $this->transferPaymentCode($transaction, $other);
                $preview['payment_mode_id'] = (int) dol_getIdFromCode($this->db, $preview['payment_code'], 'c_paiement', 'code', 'id', 1);
                if ($preview['payment_mode_id'] <= 0) $preview['errors'][] = 'BankSyncPostingPaymentCodeNotFound';
            }
        }

        $label = trim((string) $other->label) !== '' ? (string) $other->label : (string) $other->ref;
        $preview['rows'][] = array(
            'target_type' => BankSyncMatchManager::TARGET_INTERNAL_TRANSFER,
            'target_id' => (int) $other->id,
            'ref' => (string) $other->ref,
            'label' => ((float) $transaction->amount < 0 ? '→ ' : '← ').$label,
            'thirdparty' => '',
            'allocated_amount' => (float) $match->allocated_amount,
            'remaining_before' => null,
            'remaining_after' => null,
            'url' => '/compta/bank/card.php?id='.(int) $other->id,
        );
        $preview['postable'] = empty($preview['errors']);
        return $preview;
    }

    /**
     * Books the transfer like Dolibarr's own transfer screen: one line on each account, linked to
     * each other. When both accounts are imported, each statement holds its own side of the same
     * transfer. The side posted second therefore takes over the line that is already booked.
     *
     * @return array<string,mixed>
     */
    private function postTransfer($transaction, $preview, $user)
    {
        $otherId = (int) $preview['rows'][0]['target_id'];
        $booked = $this->findBookedTransfer($transaction, $otherId);
        // The person confirmed either "book" or "link", so a change in between needs a new look.
        if ((bool) $booked !== (bool) $preview['transfer_existing_line']) throw new RuntimeException('BankSyncPostingTransferChanged');
        if ($booked) {
            return $this->transferResult((int) $booked['line_id'], (int) $booked['other_line_id'], $otherId, abs((float) $transaction->amount));
        }

        $own = new Account($this->db);
        if ($own->fetch((int) $preview['bank_account_id']) <= 0) throw new RuntimeException('BankSyncPostingBankAccountNotFound');
        $other = new Account($this->db);
        if ($other->fetch($otherId) <= 0) throw new RuntimeException('BankSyncPostingTransferAccountNotFound');

        $amount = (float) $transaction->amount;
        $type = (string) $preview['payment_code'];
        $date = $this->sqlDateToTimestamp((string) $preview['booking_date']);
        $label = $this->transferLabel($transaction);
        $reference = $this->bankReference($transaction);
        $note = $this->auditNote($transaction);

        $ownLine = $own->addline($date, $type, $label, $amount, $reference, 0, $user, '', '', '', null, '', null, $note);
        if ($ownLine <= 0) throw new RuntimeException($own->error ? $own->error : 'BankSyncPostingBankLineCreateFailed');
        $otherLine = $other->addline($date, $type, $label, -$amount, $reference, 0, $user, '', '', '', null, '', null, $note);
        if ($otherLine <= 0) throw new RuntimeException($other->error ? $other->error : 'BankSyncPostingBankLineCreateFailed');
        $lineUrl = DOL_URL_ROOT.'/compta/bank/line.php?rowid=';
        if ($own->add_url_line($ownLine, $otherLine, $lineUrl, '(banktransfert)', 'banktransfert') <= 0
            || $other->add_url_line($otherLine, $ownLine, $lineUrl, '(banktransfert)', 'banktransfert') <= 0) {
            throw new RuntimeException('BankSyncPostingTransferLinkFailed');
        }

        return $this->transferResult((int) $ownLine, (int) $otherLine, $otherId, abs($amount));
    }

    private function transferResult($ownLine, $otherLine, $otherAccountId, $amount)
    {
        return array(
            'native_object_type' => 'bank_transfer',
            'native_object_id' => $ownLine,
            'bank_line_id' => $ownLine,
            'items' => array(array(
                'target_type' => BankSyncMatchManager::TARGET_INTERNAL_TRANSFER,
                'target_id' => $otherAccountId,
                'native_object_type' => 'bank_transfer',
                'native_object_id' => $otherLine,
                'bank_line_id' => $otherLine,
                'amount' => $amount,
            )),
        );
    }

    /**
     * Finds a transfer between the two accounts that is already in the books, posted from the
     * other account's statement or entered by hand, and that no transaction has claimed yet.
     * Only `banksync_posting.fk_bank` is a claim; the posting item names the other account's line,
     * which stays free for that account's own statement.
     *
     * @return array{line_id:int,other_line_id:int,date:string}|null
     */
    private function findBookedTransfer($transaction, $otherAccountId)
    {
        $prefix = $this->db->prefix();
        $date = "'".$this->db->escape((string) $transaction->booking_date)."'";
        $sql = 'SELECT b.rowid, bo.rowid AS other_rowid, b.dateo';
        $sql .= ' FROM '.$prefix.'bank AS b';
        $sql .= ' INNER JOIN '.$prefix."bank_url AS bu ON bu.fk_bank = b.rowid AND bu.type = 'banktransfert'";
        $sql .= ' INNER JOIN '.$prefix.'bank AS bo ON bo.rowid = bu.url_id AND bo.fk_account = '.((int) $otherAccountId);
        $sql .= ' WHERE b.fk_account = '.((int) $transaction->fk_bank_account);
        $sql .= ' AND ABS(b.amount - ('.number_format((float) $transaction->amount, 8, '.', '').')) < 0.00001';
        $sql .= ' AND ABS(DATEDIFF(b.dateo, '.$date.')) <= '.self::TRANSFER_WINDOW_DAYS;
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM '.$prefix.'banksync_posting AS p WHERE p.fk_bank = b.rowid)';
        $sql .= ' ORDER BY ABS(DATEDIFF(b.dateo, '.$date.')) ASC, b.rowid ASC LIMIT 1';
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);
        if (!$obj) return null;
        return array('line_id' => (int) $obj->rowid, 'other_line_id' => (int) $obj->other_rowid, 'date' => (string) $obj->dateo);
    }

    /** Dolibarr's cash accounts accept nothing but cash lines, as its own transfer screen knows. */
    private function transferPaymentCode($transaction, $other)
    {
        if ((int) $other->type === Account::TYPE_CASH) return 'LIQ';
        $own = new Account($this->db);
        if ((int) $transaction->fk_bank_account > 0 && $own->fetch((int) $transaction->fk_bank_account) > 0 && (int) $own->type === Account::TYPE_CASH) return 'LIQ';
        $code = trim((string) $transaction->dolibarr_payment_code);
        return $code !== '' ? $code : 'VIR';
    }

    private function transferLabel($transaction)
    {
        $label = trim(trim((string) $transaction->counterparty_name).' '.trim((string) $transaction->reference));
        if ($label === '') return '(banktransfert)';
        return function_exists('mb_substr') ? mb_substr($label, 0, 255, 'UTF-8') : substr($label, 0, 255);
    }

    private function inferBankFeePaymentCode($transaction)
    {
        if (strtoupper(trim((string) $transaction->transaction_code)) === 'PPCF') return 'CB';
        if (trim((string) $transaction->dolibarr_payment_code) !== '') return (string) $transaction->dolibarr_payment_code;
        if (trim((string) $transaction->external_transaction_id) !== '') {
            $sql = 'SELECT dolibarr_payment_code FROM '.$this->db->prefix().'banksync_transaction';
            $sql .= ' WHERE entity = '.$this->entity.' AND rowid <> '.((int) $transaction->rowid);
            $sql .= " AND provider = '".$this->db->escape((string) $transaction->provider)."'";
            $sql .= " AND external_transaction_id = '".$this->db->escape((string) $transaction->external_transaction_id)."'";
            $sql .= " AND dolibarr_payment_code IS NOT NULL AND dolibarr_payment_code <> '' ORDER BY rowid ASC LIMIT 1";
            $resql = $this->db->query($sql);
            if ($resql) {
                $obj = $this->db->fetch_object($resql); $this->db->free($resql);
                if ($obj && trim((string) $obj->dolibarr_payment_code) !== '') return (string) $obj->dolibarr_payment_code;
            }
        }
        return 'VIR';
    }

    private function bankReference($transaction)
    {
        $value = trim((string) $transaction->reference);
        if ($value === '') $value = trim((string) $transaction->external_transaction_id);
        if ($value === '') $value = trim((string) $transaction->external_entry_id);
        if (function_exists('mb_substr')) return mb_substr($value, 0, 50, 'UTF-8');
        return substr($value, 0, 50);
    }

    private function auditNote($transaction)
    {
        $parts = array('BankSync #'.((int) $transaction->rowid));
        if (trim((string) $transaction->provider) !== '') $parts[] = 'provider='.(string) $transaction->provider;
        if (trim((string) $transaction->external_entry_id) !== '') $parts[] = 'entry='.(string) $transaction->external_entry_id;
        if (trim((string) $transaction->reference) !== '') $parts[] = 'reference='.(string) $transaction->reference;
        return implode(' | ', $parts);
    }

    private function sqlDateToTimestamp($date)
    {
        $parts = explode('-', trim((string) $date));
        if (count($parts) !== 3) throw new RuntimeException('BankSyncPostingInvalidDate');
        return dol_mktime(12, 0, 0, (int) $parts[1], (int) $parts[2], (int) $parts[0]);
    }
}

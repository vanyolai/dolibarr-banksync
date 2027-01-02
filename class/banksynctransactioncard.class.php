<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';

/**
 * A staged transaction as Dolibarr's own card components expect it (banner, tabs, previous
 * and next arrows). It only displays; the transaction itself is changed elsewhere.
 */
class BankSyncTransactionCard extends CommonObject
{
    public $element = 'banksync_transaction';
    public $table_element = 'banksync_transaction';
    public $picto = 'bank_account';
    public $ismultientitymanaged = 1;

    /** @var object Row of BankSyncCandidateMatcher::fetchTransaction() */
    private $row;

    public function __construct($db, $row)
    {
        $this->db = $db;
        $this->row = $row;
        $this->id = (int) $row->rowid;
        $this->ref = (string) $this->id;
        $this->entity = (int) $row->entity;
    }

    public function getLibStatut($mode = 0)
    {
        return self::statusBadge((string) $this->row->status, $mode);
    }

    public static function statusBadge($status, $mode = 2)
    {
        global $langs;
        $types = array('matched' => 'status4', 'partially_matched' => 'status1', 'posted' => 'status6', 'error' => 'status8');
        $key = 'BankSyncTransactionStatus_'.$status;
        $label = $langs->transnoentitiesnoconv($key);
        if ($label === $key) $label = $status;
        return dolGetStatus($label, $label, '', isset($types[$status]) ? $types[$status] : 'status0', $mode);
    }

    /** Tabs and banner, up to the start of the card's content. */
    public function printHead($tab, $returnState)
    {
        global $langs;
        $param = '&mainmenu=bank&leftmenu=banksync_transactions'.((string) $returnState !== '' ? '&return_state='.urlencode((string) $returnState) : '');
        $head = array();
        foreach (array('reconcile' => 'BankSyncReconciliation', 'posting' => 'BankSyncOpenPostingPreview') as $page => $label) {
            if ($page === 'posting' && $tab !== $page && !$this->hasPosting()) continue;
            $head[] = array(dol_buildpath('/banksync/'.$page.'.php', 1).'?id='.$this->id.$param, $langs->trans($label), $page);
        }
        print dol_get_fiche_head($head, $tab, $langs->trans('BankSyncTransaction'), -1, $this->picto);
        $linkback = '<a href="'.dol_escape_htmltag(banksyncReturnToListUrl($returnState)).'">'.$langs->trans('BackToList').'</a>';
        $subtitle = '<div class="refidno">'.dol_escape_htmltag((string) $this->row->counterparty_name).'</div>';
        dol_banner_tab($this, 'id', $linkback, 1, 'rowid', 'ref', $subtitle, $param);
        print '<div class="fichecenter"><div class="underbanner clearboth"></div>';
    }

    /** Only a fee or a fully reconciled transaction can be posted. */
    public function hasPosting()
    {
        if ((string) $this->row->status === 'ignored') return false;
        return (string) $this->row->bank_event_type === 'bank_fee' || in_array((string) $this->row->status, array('matched', 'posted'), true);
    }

    /** What the bank statement says, as rows of a tableforfield. */
    public function printBankFields()
    {
        global $langs;
        $row = $this->row;
        $grey = function ($text) {
            return trim((string) $text) === '' ? '' : ' <span class="opacitymedium">'.dol_escape_htmltag((string) $text).'</span>';
        };
        $account = trim((string) $row->bank_account_label) !== '' ? (string) $row->bank_account_label : (string) $row->bank_account_ref;
        $bank = '<span class="error">'.$langs->trans('BankSyncUnmapped').'</span>';
        if (!empty($row->fk_bank_account)) {
            require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
            $bankAccount = new Account($this->db);
            $bank = $bankAccount->fetch((int) $row->fk_bank_account) > 0 ? $bankAccount->getNomUrl(1) : dol_escape_htmltag($account);
        }
        $fields = array(
            'BankSyncBookingDate' => dol_escape_htmltag(banksyncDateLabel((string) $row->booking_date)),
            'BankSyncBankEventType' => dol_escape_htmltag($langs->trans('BankSyncEventType_'.(string) $row->bank_event_type)).$grey($row->dolibarr_payment_code),
            'BankSyncTransactionCode' => dol_escape_htmltag((string) $row->transaction_code).$grey($row->transaction_type),
            'BankSyncCounterparty' => dol_escape_htmltag((string) $row->counterparty_name).$grey($row->counterparty_account),
            'BankSyncReference' => dol_escape_htmltag((string) $row->reference),
            'Amount' => '<span class="amount">'.self::money($row->amount, $row->currency).'</span>',
            'BankSyncDolibarrBankAccount' => $bank,
        );
        foreach ($fields as $label => $value) self::printField($langs->trans($label), $value);
    }

    public static function printField($label, $html)
    {
        print '<tr><td class="titlefield">'.$label.'</td><td>'.$html.'</td></tr>';
    }

    public static function money($amount, $currency)
    {
        global $langs;
        return price($amount, 0, $langs, 1, -1, -1, (string) $currency);
    }

    /** Second line of an amount: the open amount of the invoice in its own currency. */
    public static function foreignAmount(array $row)
    {
        if (empty($row['exchange'])) return '';
        return '<br><span class="opacitymedium">'.self::money($row['invoice_open'], (string) $row['invoice_currency']).'</span>';
    }

    /** Dolibarr's own link of the document, and the supplier's number, which is the one people look for. */
    public static function targetLink($db, $type, $id, $ref, $url)
    {
        $invoice = null;
        if ($type === BankSyncMatchManager::TARGET_SUPPLIER_INVOICE) {
            require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
            $invoice = new FactureFournisseur($db);
        } elseif ($type === BankSyncMatchManager::TARGET_CUSTOMER_INVOICE) {
            require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
            $invoice = new Facture($db);
        }
        if ($invoice && $invoice->fetch((int) $id) > 0) {
            $supplierRef = $type === BankSyncMatchManager::TARGET_SUPPLIER_INVOICE ? trim((string) $invoice->ref_supplier) : '';
            return '<span class="nowraponall">'.($type === BankSyncMatchManager::TARGET_SUPPLIER_INVOICE ? self::supplierInvoiceLink($invoice) : $invoice->getNomUrl(1)).'</span>'.($supplierRef !== '' && $supplierRef !== (string) $invoice->ref ? '<br><span class="opacitymedium">'.dol_escape_htmltag($supplierRef).'</span>' : '');
        }
        $ref = dol_escape_htmltag((string) $ref);
        return trim((string) $url) !== '' ? '<a href="'.dol_buildpath((string) $url, 1).'">'.$ref.'</a>' : $ref;
    }

    /**
     * Dolibarr's own link of a supplier invoice, with the right payment status in its tooltip.
     *
     * Dolibarr shows an unpaid supplier invoice as partially paid there when it does not know the paid
     * amount: getSommePaiement() leaves it empty without a payment, and a tooltip loaded by ajax never asks.
     * So the amount is set here, and the tooltip is built with the page.
     */
    private static function supplierInvoiceLink($invoice)
    {
        global $conf;
        $invoice->totalpaid = (float) $invoice->getSommePaiement();
        $ajax = getDolGlobalInt('MAIN_ENABLE_AJAX_TOOLTIP');
        $conf->global->MAIN_ENABLE_AJAX_TOOLTIP = 0;
        $link = $invoice->getNomUrl(1);
        $conf->global->MAIN_ENABLE_AJAX_TOOLTIP = $ajax;
        return $link;
    }

    /** Dolibarr's own link of a payment that a posting created. */
    public static function nativeLink($db, $type, $id, $url)
    {
        $files = array(
            'payment' => array('/compta/paiement/class/paiement.class.php', 'Paiement'),
            'payment_supplier' => array('/fourn/class/paiementfourn.class.php', 'PaiementFourn'),
            'payment_salary' => array('/salaries/class/paymentsalary.class.php', 'PaymentSalary'),
            'payment_various' => array('/compta/bank/class/paymentvarious.class.php', 'PaymentVarious'),
        );
        if (isset($files[$type])) {
            require_once DOL_DOCUMENT_ROOT.$files[$type][0];
            $payment = new $files[$type][1]($db);
            if ($payment->fetch((int) $id) > 0) return $payment->getNomUrl(1);
        }
        $text = dol_escape_htmltag($type).' #'.((int) $id);
        return $url !== '' ? '<a href="'.dol_buildpath($url, 1).'">'.$text.'</a>' : $text;
    }

    /** Explanation box in Dolibarr's style, visible on phones as well. */
    public static function info($html)
    {
        return info_admin($html, 0, 0, '1', '');
    }
}

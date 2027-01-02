<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

/**
 * Payment of invoices in a foreign currency, through a real Dolibarr.
 *
 * Needs a scratch Dolibarr with HUF as its currency and the bank, invoice, supplier,
 * multicurrency and banksync modules enabled. All data are rolled back.
 * Not part of the CI, which has no database.
 *
 * Usage: BANKSYNC_INTEGRATION=1 php tests/foreign_currency_integration.php
 */

if (PHP_SAPI !== 'cli' || !getenv('BANKSYNC_INTEGRATION')) {
    echo "Set BANKSYNC_INTEGRATION=1 and run this on a scratch Dolibarr only.\n";
    exit(2);
}

define('NOSESSION', '1');
require __DIR__.'/../../../master.inc.php';
require_once __DIR__.'/../class/banksyncschema.class.php';
require_once __DIR__.'/../class/banksyncbulkposting.class.php';
require_once __DIR__.'/../class/banksyncmanualsearch.class.php';
require_once __DIR__.'/../class/banksynctransactioncard.class.php';
require_once DOL_DOCUMENT_ROOT.'/multicurrency/class/multicurrency.class.php';

$user->fetch(1);
$user->loadRights();
// DDL ends a transaction in MySQL, so the tables come first.
BankSyncSchema::ensure($db);

$failed = 0;
$check = function ($name, $ok, $info = null) use (&$failed) {
    echo ($ok ? 'ok    ' : 'FAIL  ').$name.($ok || $info === null ? '' : ' '.json_encode($info, JSON_UNESCAPED_UNICODE))."\n";
    if (!$ok) $failed++;
};
$entity = (int) $conf->entity;
$prefix = $db->prefix();
$run = function ($sql) use ($db) {
    if (!$db->query($sql)) throw new RuntimeException($db->lasterror());
};
$rows = function ($sql) use ($db) {
    $resql = $db->query($sql);
    if (!$resql) throw new RuntimeException($db->lasterror());
    $found = array();
    while ($obj = $db->fetch_row($resql)) $found[] = count($obj) > 1 ? array_map('floatval', $obj) : (float) $obj[0];
    return $found;
};

$numbers = 0;
$partner = function ($name) use ($db, $user) {
    $company = new Societe($db);
    $company->name = $name;
    $company->client = 1;
    $company->fournisseur = 1;
    $company->code_client = 'auto';
    $company->code_fournisseur = 'auto';
    if ($company->create($user) <= 0) throw new RuntimeException($company->error.implode(',', $company->errors));
    return (int) $company->id;
};
/** An open invoice. $base replaces the calculated total, as NAV reports its own rounded amounts. */
$invoice = function ($supplier, $partnerId, $ref, $amount, $currency = 'EUR', $base = 0, $tx = 0.0025) use ($db, $user, $run, $prefix, $conf) {
    // The NAV import keeps the cents, whatever this setting is.
    $decimals = $conf->global->MAIN_MAX_DECIMALS_TOT;
    $conf->global->MAIN_MAX_DECIMALS_TOT = '2';
    $doc = $supplier ? new FactureFournisseur($db) : new Facture($db);
    $doc->socid = $partnerId;
    $doc->type = 0;
    $doc->date = dol_mktime(12, 0, 0, 12, 1, 2026);
    $doc->date_echeance = $doc->date;
    $doc->multicurrency_code = $currency;
    $doc->multicurrency_tx = $currency === 'HUF' ? 1 : $tx;
    if ($supplier) $doc->ref_supplier = $ref;
    else $doc->ref_client = $ref;
    if ($doc->create($user) <= 0) throw new RuntimeException('invoice: '.$doc->error.implode(',', $doc->errors));
    $foreign = $currency === 'HUF' ? 0 : $amount;
    $price = $currency === 'HUF' ? $amount : 0;
    $result = $supplier ? $doc->addline('test', $price, 0, 0, 0, 1, 0, 0, 0, 0, 0, '', 'HT', 1, -1, 0, array(), null, 0, $foreign)
        : $doc->addline('test', $price, 1, 0, 0, 0, 0, 0, '', '', 0, 0, 0, 'HT', 0, 1, -1, 0, '', 0, 0, null, 0, '', array(), 100, 0, null, $foreign);
    if ($result <= 0) throw new RuntimeException('line: '.$doc->error.implode(',', $doc->errors));
    if ($doc->validate($user) <= 0) throw new RuntimeException('validate: '.$doc->error.implode(',', $doc->errors));
    if ($base) $run('UPDATE '.$prefix.($supplier ? 'facture_fourn' : 'facture').' SET total_ttc = '.((float) $base).', total_ht = '.((float) $base).' WHERE rowid = '.((int) $doc->id));
    $conf->global->MAIN_MAX_DECIMALS_TOT = $decimals;
    return (int) $doc->id;
};
$isPaid = function ($supplier, $id) use ($db) {
    $doc = $supplier ? new FactureFournisseur($db) : new Facture($db);
    $doc->fetch($id);
    return (int) $doc->paye === 1;
};

foreach (array('0', '2') as $decimals) {
    $conf->global->MAIN_MAX_DECIMALS_TOT = $decimals;
    echo '--- MAIN_MAX_DECIMALS_TOT='.$decimals."\n";
    $db->begin();
    try {
        $run('DELETE FROM '.$prefix."multicurrency WHERE code = 'EUR'");
        $currency = new MultiCurrency($db);
        $currency->code = 'EUR';
        $currency->name = 'Euro';
        if ($currency->create($user) <= 0) throw new RuntimeException('currency: '.implode(',', $currency->errors));
        $sources = array();
        foreach (array('HUF', 'EUR') as $code) {
            $bank = new Account($db);
            $bank->ref = 'T-'.$code;
            $bank->label = 'Test '.$code;
            $bank->courant = Account::TYPE_CURRENT;
            $bank->type = Account::TYPE_CURRENT;
            $bank->currency_code = $code;
            $bank->country_id = 18;
            $bank->date_solde = dol_mktime(0, 0, 0, 1, 1, 2026);
            if ($bank->create($user) <= 0) throw new RuntimeException('bank: '.$bank->error.implode(',', $bank->errors));
            $run('INSERT INTO '.$prefix."banksync_account (entity, provider, source_account_key, source_account_number, currency, fk_bank_account, mapping_status, date_creation) VALUES (".$entity.", 'test', 'T', 'T', '".$code."', ".((int) $bank->id).", 'mapped', '2026-12-01')");
            $sources[$code] = array('id' => (int) $db->last_insert_id($prefix.'banksync_account'), 'bank' => (int) $bank->id);
        }
        $transaction = function ($amount, $code, $name, $reference, $provider = 'binx_csv', $type = 'transfer') use ($db, $run, $prefix, $entity, $sources, &$numbers) {
            $numbers++;
            $run('INSERT INTO '.$prefix.'banksync_transaction (entity, fk_import, fk_banksync_account, provider, account_number, external_entry_id, value_date, booking_date, direction, amount, currency, counterparty_name, reference, bank_event_type, dolibarr_payment_code, date_creation) VALUES ('
                .$entity.', 0, '.$sources[$code]['id'].", '".$provider."', 'T', 'entry-".$numbers."', '2026-12-05', '2026-12-05', '".($amount < 0 ? 'debit' : 'credit')."', ".$amount.", '".$code."', '".$db->escape($name)."', '".$db->escape($reference)."', '".$type."', '".($type === 'card' ? 'CB' : 'VIR')."', '2026-12-05')");
            return (int) $db->last_insert_id($prefix.'banksync_transaction');
        };
        $matcher = new BankSyncCandidateMatcher($db, $entity);
        $matches = new BankSyncMatchManager($db, $entity);
        $service = new BankSyncPostingService($db, $entity);
        $bulk = new BankSyncBulkPosting($db, $entity);
        $find = function ($id, $target) use ($matcher, $user) {
            foreach ($matcher->refreshSuggestions($id, $user->id) as $candidate) if ((int) $candidate['target_id'] === $target) return $candidate;
            return null;
        };
        $confirm = function ($id, $type, $target, $amount, $full = null) use ($matches, $user) {
            $matches->upsert($id, $type, $target, (string) $amount, 0, 'manual', 'confirmed', $user->id, $full);
        };
        $preview = function ($id) use ($matcher, $service) { return $service->buildPreview($matcher->fetchTransaction($id)); };
        $post = function ($id) use ($matcher, $service, $user) { return $service->post($matcher->fetchTransaction($id), $user); };
        $lines = function ($code) use ($rows, $prefix, $sources) { return $rows('SELECT amount FROM '.$prefix.'bank WHERE fk_account = '.$sources[$code]['bank'].' AND rowid > (SELECT MIN(b.rowid) FROM '.$prefix.'bank AS b WHERE b.fk_account = '.$sources[$code]['bank'].') ORDER BY rowid'); };
        $SUPPLIER = BankSyncMatchManager::TARGET_SUPPLIER_INVOICE;
        $CUSTOMER = BankSyncMatchManager::TARGET_CUSTOMER_INVOICE;
        $conf->global->BANKSYNC_EXCHANGE_LOSS_ACCOUNTANCY_CODE = '';
        $conf->global->BANKSYNC_EXCHANGE_GAIN_ACCOUNTANCY_CODE = '';
        $voltus = $partner('Voltus GmbH');

        // 1. The bank does not say that it converted: an advisory candidate.
        $doc = $invoice(true, $voltus, 'V-1', 100, 'EUR', 40001);
        $id = $transaction(-41234.56, 'HUF', 'Voltus GmbH', 'Order 1', 'binx_csv', 'card');
        $candidate = $find($id, $doc);
        $check('HUF card payment finds the EUR invoice', $candidate && in_array('amount_exchange', $candidate['reason_codes'], true) && $candidate['status'] === 'suggested', $candidate);
        $check('  the whole bank amount is allocated', $candidate && (float) $candidate['allocated_amount'] === 41234.56 && (float) $candidate['remaining_amount'] === 40001.0 && (float) $candidate['invoice_open'] === 100.0, $candidate);
        $matches->setStatus($candidate['match_id'], 'confirmed', $user->id, $id, $candidate['allocated_amount']);
        $check('  reconciled', $matcher->fetchTransaction($id)->status === 'matched');
        $check('  blocked without the accounts', in_array('BankSyncPostingExchangeAccountRequired', $preview($id)['errors'], true), $preview($id)['errors']);
        $conf->global->BANKSYNC_EXCHANGE_LOSS_ACCOUNTANCY_CODE = '8760';
        $conf->global->BANKSYNC_EXCHANGE_GAIN_ACCOUNTANCY_CODE = '9760';
        $plan = $preview($id);
        $check('  exchange loss', $plan['postable'] && $plan['exchange_adjustment']['is_loss'] && abs($plan['exchange_adjustment']['amount'] - 1233.56) < 0.001, array($plan['errors'], $plan['exchange_adjustment']));
        $post($id);
        $check('  two bank lines give the bank amount', $lines('HUF') === array(-40001.0, -1233.56), $lines('HUF'));
        $check('  invoice is paid', $isPaid(true, $doc));
        $check('  the match keeps the bank amount', $rows('SELECT allocated_amount, settled_amount FROM '.$prefix.'banksync_match WHERE fk_transaction = '.$id." AND status = 'posted'") === array(array(41234.56, 40001.0)));
        $after = $preview($id);
        $check('  the posted page shows the same', $after['rows'][0]['remaining_before'] === 40001.0 && abs($after['rows'][0]['remaining_after']) < 0.001, $after['rows']);

        // 2. Wise tells the original amount, so the match is certain.
        $doc = $invoice(true, $voltus, 'V-2', 517.85);
        $id = $transaction(-201000, 'HUF', 'Voltus GmbH', 'Order 2 (517.85 EUR)', 'wise_csv', 'card');
        $candidate = $find($id, $doc);
        $check('Wise payment with the original amount is confirmed', $candidate && $candidate['status'] === 'confirmed', $candidate);
        $result = $bulk->post(array($id), $user);
        $check('  posted from the list, with a gain', $result['posted'] === array($id) && array_slice($lines('HUF'), -2) === array(-207140.0, 6140.0), array($result['skipped'], $lines('HUF')));
        $check('  invoice is paid', $isPaid(true, $doc));

        // 3. The same price twice is not certain.
        $first = $invoice(true, $voltus, 'V-3', 20);
        $second = $invoice(true, $voltus, 'V-4', 20);
        $id = $transaction(-8100, 'HUF', 'Voltus GmbH', 'Order 3 (20.00 EUR)', 'wise_csv', 'card');
        $candidate = $find($id, $first);
        $check('two invoices with the same price stay suggestions', $candidate && $candidate['status'] === 'suggested', $candidate);
        $confirm($id, $SUPPLIER, $first, 8100);
        $other = $transaction(-8100, 'HUF', 'Voltus GmbH', 'Order 3', 'binx_csv', 'card');
        $candidate = $find($other, $first);
        $check('  the confirmed one is taken', $candidate && (float) $candidate['remaining_amount'] === 0.0, $candidate);

        // 4. One payment from two Wise balances.
        $doc = $invoice(true, $partner('Ketto Balance GmbH'), 'K-1', 100, 'EUR', 40003);
        $id = $transaction(-30, 'EUR', 'Ketto Balance GmbH', 'Order K', 'wise_csv', 'card');
        $rest = $transaction(-28500, 'HUF', 'Ketto Balance GmbH', 'Order K (70.00 EUR)', 'wise_csv', 'card');
        $confirm($id, $SUPPLIER, $doc, 30);
        $confirm($rest, $SUPPLIER, $doc, 28500);
        $check('the two parts settle the invoice', $rows('SELECT settled_amount FROM '.$prefix.'banksync_match WHERE target_id = '.$doc." AND target_type = 'supplier_invoice' ORDER BY rowid") === array(12000.0, 28003.0), $rows('SELECT settled_amount FROM '.$prefix.'banksync_match WHERE target_id = '.$doc));
        $post($id);
        $check('  open after the first', !$isPaid(true, $doc));
        $post($rest);
        $check('  paid after the second', $isPaid(true, $doc));
        $check('  lines', $lines('EUR') === array(-30.0) && array_slice($lines('HUF'), -2) === array(-28003.0, -497.0), array($lines('EUR'), $lines('HUF')));

        // Without decimals Dolibarr cannot record cents.
        if ($decimals === '0') {
            $id = $transaction(-10.5, 'EUR', 'Voltus GmbH', 'V-0');
            $confirm($id, $SUPPLIER, $invoice(true, $voltus, 'V-0', 10.5), 10.5);
            $check('cents are blocked without decimals', in_array('BankSyncPostingDecimalsRequired', $preview($id)['errors'], true), $preview($id)['errors']);
            $conf->global->MAIN_MAX_DECIMALS_TOT = '2';
        }

        // 5. A EUR account pays a EUR invoice. NAV rounded the lines, so the total is not exactly the converted one.
        $doc = $invoice(true, $voltus, 'V-5', 250.5, 'EUR', 98014, 0.00255578);
        $id = $transaction(-250.5, 'EUR', 'Voltus GmbH', 'V-5');
        $candidate = $find($id, $doc);
        $check('EUR transfer finds the EUR invoice by its own amount', $candidate && $candidate['status'] === 'confirmed' && (float) $candidate['allocated_amount'] === 250.5, $candidate);
        $plan = $preview($id);
        $check('  no exchange difference', $plan['postable'] && $plan['exchange_adjustment'] === null, $plan['errors']);
        $posted = $post($id);
        $line = $rows('SELECT amount, amount_main_currency FROM '.$prefix.'bank WHERE rowid = '.((int) $posted['bank_line_id']));
        $check('  the line is in EUR, with its HUF value', $line[0][0] === -250.5 && abs($line[0][1] + 98014) <= 3, $line);
        $check('  invoice is paid', $isPaid(true, $doc));

        // 6. Part payment from the EUR account.
        $doc = $invoice(true, $voltus, 'V-6', 300);
        $id = $transaction(-100.5, 'EUR', 'Voltus GmbH', 'V-6');
        $confirm($id, $SUPPLIER, $doc, 100.5);
        $post($id);
        $check('part payment leaves the invoice open', !$isPaid(true, $doc));
        $id = $transaction(-199.5, 'EUR', 'Voltus GmbH', 'V-6');
        $candidate = $find($id, $doc);
        $check('  the rest is known in EUR', $candidate && (float) $candidate['remaining_amount'] === 199.5, $candidate);
        $id = $transaction(-199.0, 'EUR', 'Voltus GmbH', 'V-6');
        $candidate = $find($id, $doc);
        $check('  50 cents less is not the same amount', $candidate && !in_array('amount', $candidate['reason_codes'], true), $candidate);
        $confirm($id, $SUPPLIER, $doc, 199);
        $post($id);
        $check('  and leaves it open', !$isPaid(true, $doc));

        // 7. Customer invoice.
        $customer = $partner('Kunde GmbH');
        $doc = $invoice(false, $customer, 'K-7', 1000);
        $id = $transaction(395000, 'HUF', 'Kunde GmbH', 'K-7');
        $confirm($id, $CUSTOMER, $doc, 395000);
        $plan = $preview($id);
        $check('customer paid less in HUF: loss', $plan['postable'] && $plan['exchange_adjustment']['is_loss'] && (float) $plan['exchange_adjustment']['amount'] === 5000.0, array($plan['errors'], $plan['exchange_adjustment']));
        $post($id);
        $check('  lines', array_slice($lines('HUF'), -2) === array(400000.0, -5000.0), $lines('HUF'));
        $check('  invoice is paid', $isPaid(false, $doc));
        $doc = $invoice(false, $customer, 'K-8', 77.77, 'EUR', 30431, 0.00255578);
        $id = $transaction(77.77, 'EUR', 'Kunde GmbH', 'K-8');
        $confirm($id, $CUSTOMER, $doc, 77.77);
        $post($id);
        $check('customer paid in EUR', $isPaid(false, $doc));

        // 8. HUF and EUR invoice of one partner in one payment.
        $forint = $invoice(true, $voltus, 'V-8', 10000, 'HUF');
        $euro = $invoice(true, $voltus, 'V-9', 50);
        $id = $transaction(-30300, 'HUF', 'Voltus GmbH', 'V-8, V-9');
        $confirm($id, $SUPPLIER, $forint, 10000);
        $confirm($id, $SUPPLIER, $euro, 20300);
        $plan = $preview($id);
        $check('two currencies, two payments', $plan['postable'] && in_array('BankSyncPostingCurrencySplitBankLines', $plan['warnings'], true), array($plan['errors'], $plan['warnings']));
        $post($id);
        $check('  lines', array_slice($lines('HUF'), -3) === array(-10000.0, -20000.0, -300.0), $lines('HUF'));
        $check('  both are paid', $isPaid(true, $forint) && $isPaid(true, $euro));

        // 9. The person decides about a payment outside the band.
        $doc = $invoice(true, $voltus, 'V-10', 100);
        $id = $transaction(-34000, 'HUF', 'Voltus GmbH', 'V-10');
        $confirm($id, $SUPPLIER, $doc, 34000);
        $check('85% is a part payment', $preview($id)['exchange_adjustment'] === null && abs($preview($id)['rows'][0]['remaining_after'] - 6000) < 0.001);
        $confirm($id, $SUPPLIER, $doc, 34000, true);
        $plan = $preview($id);
        $check('  unless the person says it is the whole', $plan['postable'] && (float) $plan['exchange_adjustment']['amount'] === 6000.0, $plan['errors']);
        $check('  which is not posted from the list', $bulk->post(array($id), $user)['skipped'][$id]['reason'] === 'BankSyncPostingExchangeUnusual');
        $id = $transaction(-39000, 'HUF', 'Voltus GmbH', 'V-10');
        $matches->setStatus($matches->upsert($id, $SUPPLIER, $invoice(true, $voltus, 'V-11', 100), '39000', 0, 'manual', 'suggested', $user->id), 'confirmed', $user->id, $id, '39000', false);
        $check('  and a near amount can be a part payment', $preview($id)['exchange_adjustment'] === null && abs($preview($id)['rows'][0]['remaining_after'] - 1000) < 0.001);

        // 10. What cannot be posted.
        $forint = $invoice(true, $voltus, 'V-12', 100, 'HUF');
        $id = $transaction(-100, 'EUR', 'Voltus GmbH', 'V-12');
        $check('100 EUR is not 100 HUF', $find($id, $forint) === null);
        $check('  nor in the manual search', !in_array($forint, array_column((new BankSyncManualSearch($db, $entity))->search($matcher->fetchTransaction($id), $SUPPLIER, 'V-12'), 'target_id'), true));
        $confirm($id, $SUPPLIER, $forint, 100);
        $check('  and is blocked', in_array('BankSyncPostingInvoiceOtherCurrency', $preview($id)['errors'], true), $preview($id)['errors']);
        $id = $transaction(-5, 'EUR', 'Wise', '', 'wise_csv', 'bank_fee');
        $check('a fee on a EUR account is blocked', in_array('BankSyncPostingForeignCurrencyNotSupportedYet', $preview($id)['errors'], true), $preview($id)['errors']);

        // 11. Nothing changed for forints.
        $conf->global->BANKSYNC_ROUNDING_LOSS_ACCOUNTANCY_CODE = '8636';
        $doc = $invoice(true, $partner('Forint Kft.'), 'F-1', 361112, 'HUF');
        $tooltip = BankSyncTransactionCard::targetLink($db, $SUPPLIER, $doc, '', '');
        $check('an unpaid invoice is unpaid in its tooltip', strpos($tooltip, $langs->trans('BillStatusNotPaid')) !== false && strpos($tooltip, $langs->trans('BillStatusStarted')) === false, $tooltip);
        $id = $transaction(-361113, 'HUF', 'Forint Kft.', 'F-1');
        $candidate = $find($id, $doc);
        $check('1 HUF rounding is still confirmed', $candidate && $candidate['status'] === 'confirmed' && in_array('amount_rounding', $candidate['reason_codes'], true), $candidate);
        $post($id);
        $check('  and posted', array_slice($lines('HUF'), -2) === array(-361112.0, -1.0) && $isPaid(true, $doc), $lines('HUF'));
        $check('  without a settled amount', $rows('SELECT COUNT(*) FROM '.$prefix.'banksync_match WHERE fk_transaction = '.$id.' AND settled_amount IS NULL') === array(1.0));
    } catch (Throwable $e) {
        $failed++;
        echo 'ERROR '.$e->getMessage().' at '.basename($e->getFile()).':'.$e->getLine()."\n";
    }
    while ($db->transaction_opened > 0) $db->rollback();
}

echo $failed ? $failed." failed\n" : "all passed\n";
exit($failed ? 1 : 0);

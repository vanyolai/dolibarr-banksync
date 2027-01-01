<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/../class/banksyncinvoicecurrency.class.php';

$failures = array();
$check = function ($name, $actual, $expected) use (&$failures) {
    $same = is_float($expected) && is_numeric($actual) ? abs($actual - $expected) < 0.00001 : $actual === $expected;
    if (!$same) $failures[] = $name.': '.var_export($actual, true).' instead of '.var_export($expected, true);
};
$invoice = function ($total, $code = '', $foreign = 0, $tx = 1, $paidForeign = 0) {
    return (object) array('total_ttc' => $total, 'multicurrency_code' => $code, 'multicurrency_total_ttc' => $foreign, 'multicurrency_tx' => $tx, 'paid_multicurrency' => $paidForeign);
};
$view = function ($bank, $row, $open = null) {
    return BankSyncInvoiceCurrency::view($bank, 'HUF', $row, $open === null ? $row->total_ttc : $open);
};
$rate = 0.0025; // 400 HUF for 1 EUR
$eur = $invoice(40000, 'EUR', 100, $rate);

$check('company currency', $view('HUF', $invoice(1000, 'HUF', 1000, 1))['mode'], 'same');
$check('no currency stored', $view('HUF', $invoice(1000))['open'], 1000.0);
$check('company currency settles itself', BankSyncInvoiceCurrency::settled($view('HUF', $invoice(1000)), 1000), null);
$check('HUF invoice from a EUR account', $view('EUR', $invoice(1000)), null);
$check('EUR invoice from a USD account', $view('USD', $eur), null);

$v = $view('HUF', $eur);
$check('exchange', array($v['mode'], $v['open'], $v['open_foreign']), array('exchange', 40000.0, 100.0));
$check('paid more, in full', BankSyncInvoiceCurrency::settled($v, 41000), 40000.0);
$check('paid less, in full', BankSyncInvoiceCurrency::settled($v, 38500), 40000.0);
$check('half is a part payment', BankSyncInvoiceCurrency::settled($v, 20000), 20000.0);
$check('the person says in full', BankSyncInvoiceCurrency::settled($v, 30000, true), 40000.0);
$check('the person says in part', BankSyncInvoiceCurrency::settled($v, 39000, false), 39000.0);
$check('the bank told the whole amount', BankSyncInvoiceCurrency::settled($v, 47000, null, 100.0), 40000.0);
$check('the bank told a part', BankSyncInvoiceCurrency::settled($v, 16800, null, 40.0), 16000.0);
$check('allocation in full', BankSyncInvoiceCurrency::defaultAllocation($v, 41000), 41000.0);
$check('allocation of a larger payment', BankSyncInvoiceCurrency::defaultAllocation($v, 90000), 40000.0);

$note = $view('HUF', $invoice(-4000, 'EUR', -10, $rate));
$check('credit note', BankSyncInvoiceCurrency::settled($note, -4100), -4000.0);
$check('wrong sign is not near', BankSyncInvoiceCurrency::isNear(4000, -4000), false);

$v = $view('EUR', $invoice(40001, 'EUR', 100, $rate));
$check('foreign account', array($v['mode'], $v['open']), array('foreign', 100.0));
$check('foreign, in full with the rounding', BankSyncInvoiceCurrency::settled($v, 100), 40001.0);
$check('foreign, in part', BankSyncInvoiceCurrency::settled($v, 30), 12000.0);
$check('foreign, no decimals', BankSyncInvoiceCurrency::settled($view('EUR', $invoice(39127, 'EUR', 100, 1 / 391.27)), 33.33, null, null, 0), 13041.0);
$check('the rest after a payment', $view('EUR', $invoice(40001, 'EUR', 100, $rate, 30), 28001)['open'], 70.0);
$check('fully taken', $view('EUR', $invoice(40001, 'EUR', 100, $rate), 0)['open'], 0.0);

$tx = function ($reference, $provider = 'wise_csv') { return (object) array('provider' => $provider, 'reference' => $reference); };
$check('original amount', BankSyncInvoiceCurrency::original($tx('Order 12 (517.85 EUR)')), array('amount' => 517.85, 'currency' => 'EUR'));
$check('only the amount', BankSyncInvoiceCurrency::original($tx('(20.00 USD)')), array('amount' => 20.0, 'currency' => 'USD'));
$check('not at the end', BankSyncInvoiceCurrency::original($tx('(20.00 USD) fee')), null);
$check('not from another bank', BankSyncInvoiceCurrency::original($tx('Order (20.00 USD)', 'binx_csv')), null);

if ($failures) {
    fwrite(STDERR, "Invoice currency test failed:\n- ".implode("\n- ", $failures)."\n");
    exit(1);
}
echo "Invoice currency test passed.\n";

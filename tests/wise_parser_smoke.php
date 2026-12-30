<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/../class/provider/wisecsvprovider.class.php';
require_once __DIR__.'/../class/banksynctransactionclassifier.class.php';

$provider = new WiseCsvProvider();
$classifier = new BankSyncTransactionClassifier();
$found = array();
$ids = array();
foreach ($provider->fetchAll(array('path' => __DIR__.'/fixtures/wise-sample.csv')) as $statement) {
    foreach ($statement->transactions as $t) {
        $classifier->classify($t);
        $found[] = implode('|', array($statement->currency, $t->bookingDate, $t->amount, $t->counterpartyName, $t->reference, $t->bankEventType, $t->dolibarrPaymentCode));
        $ids[] = $t->externalEntryId;
    }
}
$expected = array(
    'EUR|2026-12-14|100.00|Minta Saját Kft.|(36600.00 HUF)|conversion|',
    'HUF|2026-12-28|65000.0|Minta Saját Korlátolt Felelősségű Társaság||transfer|VIR',
    'HUF|2026-12-28|-63972.84|Minta Szoftver|(174.99 EUR)|card|CB',
    'HUF|2026-12-28|-345.00|Wise|Minta Szoftver|bank_fee|',
    'HUF|2026-12-15|27722.0|Minta Vevő Kft.|E-DN-2026-81|transfer|VIR',
    'HUF|2026-12-14|-36600.00|Minta Saját Kft.|(100.00 EUR)|conversion|',
    'HUF|2026-12-14|-150.00|Wise|Minta Saját Kft.|bank_fee|',
    'HUF|2026-12-13|3134.00|Minta Bolt||refund|CB',
);
if ($found !== $expected || count(array_unique($ids)) !== count($expected) || $provider->getIgnoredRows() !== 1) {
    fwrite(STDERR, "FAILED:\n".implode("\n", $found).PHP_EOL);
    exit(1);
}

// A BinX file must be refused, not misread.
try {
    $provider->fetchAll(array('path' => __DIR__.'/fixtures/binx-sample.csv'));
    fwrite(STDERR, "FAILED: BinX file accepted\n");
    exit(1);
} catch (RuntimeException $e) {
    fwrite(STDOUT, "Wise parser smoke test: OK\n");
}

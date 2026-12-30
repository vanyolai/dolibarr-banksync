<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/../class/provider/wiseapiprovider.class.php';

function activity($type, $resource, $id, $title, $primary, $secondary = '', $status = 'COMPLETED')
{
    return array('id' => 'x'.$id, 'type' => $type, 'resource' => array('type' => $resource, 'id' => (string) $id), 'title' => '<strong>'.$title.'</strong>', 'description' => '',
        'primaryAmount' => $primary, 'secondaryAmount' => $secondary, 'status' => $status, 'createdOn' => '2026-12-28T02:25:58.000Z', 'updatedOn' => '2026-12-28T02:25:58.000Z');
}

$quote = function ($source, $fee) {
    return array('paymentOptions' => array(
        array('payIn' => 'CARD', 'sourceAmount' => $source + 500, 'sourceCurrency' => 'HUF', 'fee' => array('total' => $fee + 500)),
        array('payIn' => 'BALANCE', 'sourceAmount' => $source, 'sourceCurrency' => 'HUF', 'fee' => array('total' => $fee)),
    ));
};
$answers = array(
    '/v2/profiles' => array(array('id' => 1, 'type' => 'PERSONAL', 'firstName' => 'Minta', 'lastName' => 'Magda'), array('id' => 2, 'type' => 'BUSINESS', 'businessName' => 'Minta Kft.')),
    '/v1/profiles/2/activities' => array('cursor' => 'next', 'activities' => array(
        activity('CARD_PAYMENT', 'CARD_TRANSACTION', 11, 'Minta &amp; Szoftver', '174.99 EUR', '64,317.84 HUF'),
        activity('CARD_PAYMENT', 'CARD_TRANSACTION', 12, 'Minta Bolt', '6,980 HUF'),
        activity('CARD_CHECK', 'CARD_TRANSACTION', 13, 'Minta', '1 EUR'),
        activity('CARD_PAYMENT', 'CARD_TRANSACTION', 14, 'Minta Bolt', '100 HUF', '', 'IN_PROGRESS'),
        activity('CARD_PAYMENT', 'CARD_TRANSACTION', 15, 'Megvan', '200 HUF'),
    )),
    'next' => array('cursor' => null, 'activities' => array(
        activity('TRANSFER', 'TRANSFER', 21, 'Minta Vevő Kft.', '<positive>+ 27,722 HUF</positive>'),
        activity('TRANSFER', 'TRANSFER', 22, 'Minta Szállító', '100 EUR', '36,750 HUF'),
        activity('TRANSFER', 'TRANSFER', 23, 'Nem jön ki', '100 EUR', '36,750 HUF'),
        activity('BALANCE_CASHBACK', 'BALANCE_CASHBACK', 24, 'Cashback', '<positive>+ 123.45 HUF</positive>'),
        activity('AUTO_CONVERSION', 'BALANCE_TRANSACTION', 25, 'EUR', '100 EUR', '36,600 HUF'),
        activity('CARD_PAYMENT', 'CARD_TRANSACTION', 26, 'Fura összeg', '1.234,50 HUF'),
        activity('CASH_WITHDRAWAL', 'CARD_TRANSACTION', 28, 'Minta Automata', '100,000 HUF'),
        activity('CARD_PAYMENT', 'CARD_TRANSACTION', 27, 'Két egyenlegről', '517.85 EUR', 'EUR, HUF'),
    )),
    '/v1/transfers/21' => array('reference' => '', 'details' => array('reference' => 'E-DN-2026-81')),
    '/v1/transfers/22' => array('reference' => 'SZ-1', 'sourceValue' => 36600, 'targetValue' => 100, 'rate' => 0.00273224, 'sourceCurrency' => 'HUF', 'targetCurrency' => 'EUR', 'quoteUuid' => 'q22'),
    '/v1/transfers/23' => array('reference' => '', 'sourceValue' => 36600, 'targetValue' => 100, 'rate' => 0.00273224, 'sourceCurrency' => 'HUF', 'targetCurrency' => 'EUR', 'quoteUuid' => 'q23'),
    '/v3/profiles/2/quotes/q22' => $quote(36750, 150),
    '/v3/profiles/2/quotes/q23' => $quote(39000, 150),
);
$status = 200;
$provider = new WiseApiProvider('titok', function ($url, array $headers) use ($answers, &$status) {
    if ($headers[0] !== 'Authorization: Bearer titok' || strpos($url, 'https://api.wise.com/') !== 0) throw new LogicException('Bad request');
    $path = parse_url($url, PHP_URL_PATH);
    $key = strpos($url, 'nextCursor=next') !== false ? 'next' : $path;
    return array('http_code' => isset($answers[$key]) ? $status : 404, 'content' => isset($answers[$key]) ? json_encode($answers[$key]) : '');
});

$profiles = $provider->profiles();
$context = array('profile' => 2, 'since' => 1, 'until' => 2, 'known' => function ($id) { return $id === 'CARD_TRANSACTION-15'; });
$found = array($profiles[0]['name'].'|'.$profiles[1]['name'].'|'.$profiles[1]['type']);
$ids = array();
foreach ($provider->fetchAll($context) as $statement) {
    foreach ($statement->transactions as $t) {
        $found[] = implode('|', array($statement->currency, $t->externalTransactionId, $t->transactionCode, $t->amount, $t->counterpartyName, $t->reference));
        $ids[$t->externalTransactionId.$t->transactionCode] = $t->externalEntryId;
    }
}
$expected = array(
    'Minta Magda|Minta Kft.|business',
    'HUF|CARD_TRANSACTION-11|CARD|-64317.84|Minta & Szoftver|(174.99 EUR)',
    'HUF|CARD_TRANSACTION-12|CARD|-6980|Minta Bolt|',
    'HUF|TRANSFER-21|TRANSFER|27722|Minta Vevő Kft.|E-DN-2026-81',
    'HUF|TRANSFER-22|TRANSFER|-36600.00|Minta Szállító|SZ-1 (100.00 EUR)',
    'HUF|TRANSFER-22|FEE|-150.00|Wise|Minta Szállító',
    'HUF|BALANCE_CASHBACK-24|BALANCE_CASHBACK|123.45|Cashback|',
    'HUF|CARD_TRANSACTION-28|CARD|-100000|Minta Automata|',
);
$ok = $found === $expected && count($provider->getUnsupported()) === 5 && $provider->getPending() === 1;
// The CSV import has to find the same entry again.
$ok = $ok && $ids['CARD_TRANSACTION-11CARD'] === WiseCsvProvider::entryId('CARD_TRANSACTION-11', 'out', 'HUF');
foreach (array(401 => 'BankSyncWiseTokenRejected', 429 => 'BankSyncWiseRateLimit', 500 => 'BankSyncWiseHttpError') as $status => $message) {
    try {
        $provider->fetchAll($context);
        $ok = false;
    } catch (WiseApiException $e) {
        $ok = $ok && $e->getMessage() === $message;
    }
}
if (!$ok) {
    fwrite(STDERR, "FAILED:\n".implode("\n", $found)."\n".implode("\n", $provider->getUnsupported()).PHP_EOL);
    exit(1);
}
fwrite(STDOUT, "Wise API smoke test: OK\n");

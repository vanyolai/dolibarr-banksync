<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/../class/banksynccandidatematcher.class.php';

// bank reference, invoice numbers, expected strength (2: the whole number, 1: its end, 0: none)
$cases = array(
    array('Vat012594-25', array('VAT012594-25', 'SI2502-0379'), 2),
    array('vat012594-25 szamla', array('VAT012594-25'), 2),
    array('VAT012594-25', array('vat 012594/25'), 2),
    array('Számla: hs/26/087110', array('HS/26/087110'), 2),
    array('012594-25', array('VAT012594-25'), 1),
    array('Vat012595-25', array('VAT012594-25'), 0),
    array('Havi bérlet', array('BÉRLET'), 0),
    array('', array('VAT012594-25'), 0),
    array('25', array('A25'), 0),
);

$matcher = (new ReflectionClass('BankSyncCandidateMatcher'))->newInstanceWithoutConstructor();
$strength = new ReflectionMethod('BankSyncCandidateMatcher', 'referenceStrength');
if (PHP_VERSION_ID < 80100) $strength->setAccessible(true);
foreach ($cases as $case) {
    $actual = $strength->invoke($matcher, $case[0], $case[1]);
    if ($actual !== $case[2]) {
        fwrite(STDERR, 'Reference "'.$case[0].'" against "'.implode('", "', $case[1]).'": expected '.$case[2].', got '.$actual.PHP_EOL);
        exit(1);
    }
}
// 2: a mistake, 1: money sent back, 0: neither
foreach (array('u4/26/66 helyesbítő téves utalása' => 2, 'TÉVEDÉSBŐL érkezett összeg' => 2, 'Visszautalás' => 1, 'U4/26/66' => 0, 'Kötéves bérlet' => 0) as $text => $marker) {
    if (BankSyncCandidateMatcher::returnMarker($text) !== $marker) {
        fwrite(STDERR, 'Return marker of "'.$text.'": expected '.$marker.PHP_EOL);
        exit(1);
    }
}
echo "BankSync reference smoke test passed.\n";

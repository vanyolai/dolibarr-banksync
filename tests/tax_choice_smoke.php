<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/../class/banksynctaxcreator.class.php';

$types = array(1 => 'SZJA', 2 => 'TB járulék', 3 => 'Szociális hozzájárulási adó SZOCHO', 4 => 'Társasági adó TAO', 5 => 'TB járulék minimum');
// bank text, expected type
$choices = array(
    array('NAV Áfa 12345678-2-42', 'vat'),
    array('NAV SZJA 12345678-2-42', '1'),
    array('NAV SZocHo', '3'),
    array('NAV TAO', '4'),
    array('NAV TB', ''),
    array('NAV Vám', ''),
    array('NAV járulék adó', ''),
);
foreach ($choices as $case) {
    $actual = BankSyncTaxCreator::choiceByWords($case[0], $types);
    if ($actual !== $case[1]) {
        fwrite(STDERR, '"'.$case[0].'": expected "'.$case[1].'", got "'.$actual.'"'.PHP_EOL);
        exit(1);
    }
}
foreach (array('2025-01-22' => '2024-12-31', '2024-03-12' => '2024-02-29', '2025-05-31' => '2025-04-30') as $paid => $period) {
    if (BankSyncTaxCreator::suggestPeriod($paid) !== $period) {
        fwrite(STDERR, 'Period of '.$paid.': expected '.$period.', got '.BankSyncTaxCreator::suggestPeriod($paid).PHP_EOL);
        exit(1);
    }
}
echo "BankSync tax choice smoke test passed.\n";

<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/../class/banksyncnamematcher.class.php';

// bank name, partner name, card?, expected strength
$cases = array(
    array('SIMPLEP*powerbizt', 'Power Biztonságtechnikai Kereskedelmi Kft.', true, 2),
    array('SIMPLEP*RIEL.HU', 'RIEL Elektronikai Korlátolt Felelősségű Társaság', true, 2),
    array('SIMPLEP*tarhely.eu', 'TÁRHELY.EU SZOLGÁLTATÓ KFT.', true, 2),
    array('SIMPLEP*RIEL.HU', 'Power Biztonságtechnikai Kereskedelmi Kft.', true, 0),
    array('SIMPLEP*powerbizt', 'RIEL Elektronikai Korlátolt Felelősségű Társaság', true, 0),
    array('SIMPLEP*', 'RIEL Elektronikai Kft.', true, 0),
    array('SIMPLEP*abc.hu', 'ABC Kft.', true, 2),
    array('MYSOFT KFT', 'MySoft Számítástechnikai Kft.', false, 2),
    array('DSC Hungária Kft.', 'DSC Hungária Kft.', false, 2),
    array('Riel Elektronikai Kft.', 'RIEL Elektronikai Korlátolt Felelősségű Társaság', false, 2),
    array('SIMPLEP*anrodiszlec', 'ANRO Épületdíszítés Kft.', true, 1),
    array('MOL 25055 sz. toltoall', 'MOL MAGYAR OLAJ- ÉS GÁZIPARI NYILVÁNOSAN MŰKÖDŐ RÉSZVÉNYTÁRSASÁG ÁLTAL KÉPVISELT CSOPORTOS ÁFA', true, 1),
    array('Mol*OrderNr 3387037', 'MOL Nyrt.', true, 0),
    array('Mol*Voltus GmbH', 'Voltus GmbH', true, 2),
    array('MOLNAR PEKSEG', 'MOL Nyrt.', true, 0),
    array('SIMPLEP*autoszerviz', 'Autó Alkatrész Kft.', true, 0),
    array('anrodiszlec', 'ANRO Épületdíszítés Kft.', false, 0),
    array('Alfa Kft.', 'Korlátolt Felelősségű Társaság', false, 0),
);

$failures = 0;
foreach (array('C.UTF-8', 'C') as $locale) {
    setlocale(LC_CTYPE, $locale);
    foreach ($cases as $case) {
        $actual = BankSyncNameMatcher::strength($case[0], $case[1], $case[2]);
        if ($actual === $case[3]) continue;
        fwrite(STDERR, $locale.': '.$case[0].' <-> '.$case[1].': expected '.$case[3].', got '.$actual."\n");
        $failures++;
    }
}
foreach (array('MOL 25055 sz. toltoall' => 'mol', 'TESCO EXPRESS 41040' => 'tesco express', 'VASUDVAR' => '', '4IG' => '') as $merchant => $chain) {
    if (BankSyncNameMatcher::chainName((string) $merchant) === $chain) continue;
    fwrite(STDERR, 'chainName '.$merchant.': got '.BankSyncNameMatcher::chainName((string) $merchant)."\n");
    $failures++;
}
foreach (array('Express One - Softpos' => true, 'EXPRESS ONE Hungary Kft.' => true, 'Expressz Onelli' => false, 'My Express One' => false, 'Foxpost Zrt.' => true, '' => false) as $name => $expected) {
    if (BankSyncNameMatcher::startsWithAnyName($name, "Express One\r\n\r\nFOXPOST") === $expected) continue;
    fwrite(STDERR, 'startsWithAnyName '.$name."\n");
    $failures++;
}
if ($failures) exit(1);
echo "BankSync name matcher smoke test passed.\n";

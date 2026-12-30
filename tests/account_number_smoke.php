<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/../class/banksyncaccountnumber.class.php';

$bank = '100320000605595000000000';
$ok = BankSyncAccountNumber::same('10032000-06055950', $bank)
    && BankSyncAccountNumber::same('10032000-06055950-00000000', $bank)
    && BankSyncAccountNumber::same('HU55 1003 2000 0605 5950 0000 0000', $bank)
    && !BankSyncAccountNumber::same('10032000-06055819', $bank)
    && !BankSyncAccountNumber::same('10918001-00000068-62780007', '10918001-00000068')
    && !BankSyncAccountNumber::same('', '');
if (!$ok) { fwrite(STDERR, "BankSync account number smoke test failed.\n"); exit(1); }
echo "BankSync account number smoke test passed.\n";

<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

/**
 * Show database dates in the format of the user's language (translation key FormatDateShort).
 * Works on period labels too ("2026-11-01 – 2026-11-30"); other text is left as it is.
 *
 * @param string $value Text holding zero or more YYYY-MM-DD dates, with or without a time
 * @return string
 */
function banksyncDateLabel($value)
{
    return preg_replace_callback('/(\d{4})-(\d{2})-(\d{2})(?: \d{2}:\d{2}:\d{2})?/', function ($m) {
        return dol_print_date(dol_mktime(12, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1], 'gmt'), 'day', 'gmt');
    }, (string) $value);
}

/**
 * Return BankSync admin tabs.
 *
 * @return array<int,array<int,string>>
 */
function banksyncAdminPrepareHead()
{
    global $langs, $conf;

    $langs->load('banksync@banksync');
    $head = array();
    $h = 0;

    $head[$h][0] = dol_buildpath('/banksync/admin/setup.php', 1);
    $head[$h][1] = $langs->trans('Settings');
    $head[$h][2] = 'settings';
    $h++;

    $head[$h][0] = dol_buildpath('/banksync/admin/taxaccounts.php', 1);
    $head[$h][1] = $langs->trans('BankSyncTaxAccountMappings');
    $head[$h][2] = 'taxaccounts';
    $h++;

    complete_head_from_modules($conf, $langs, null, $head, $h, 'banksync@banksync');

    return $head;
}

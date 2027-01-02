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

function banksyncAllowedEventTypes()
{
    return array('transfer', 'card', 'direct_debit', 'bank_fee', 'cash', 'conversion', 'internal_transfer', 'refund', 'other');
}

function banksyncAllowedStatuses()
{
    return array('new', 'partially_matched', 'matched', 'posted', 'ignored', 'error');
}

/** Everything that makes up the state of the transaction list, apart from the page number. */
function banksyncFilterKeys()
{
    return array('filter_tab', 'filter_q', 'filter_date_from', 'filter_date_to', 'filter_bank', 'filter_direction', 'filter_event_type', 'filter_target', 'filter_status', 'sortfield', 'sortorder', 'limit');
}

function banksyncNormalizeReturnFilters($filters)
{
    $clean = array();
    if (!is_array($filters)) return $clean;
    foreach (banksyncFilterKeys() as $key) {
        if (!isset($filters[$key])) continue;
        $value = trim((string) $filters[$key]);
        if ($value === '') continue;
        if (($key === 'filter_date_from' || $key === 'filter_date_to') && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) continue;
        if ($key === 'filter_event_type' && !in_array($value, banksyncAllowedEventTypes(), true)) continue;
        if ($key === 'filter_status' && !in_array($value, banksyncAllowedStatuses(), true)) continue;
        if ($key === 'filter_direction' && !in_array($value, array('debit', 'credit'), true)) continue;
        if ($key === 'filter_target' && !array_key_exists($value, banksyncTargetFilters())) continue;
        if ($key === 'filter_bank' && $value !== 'unmapped' && !preg_match('/^[1-9]\d*$/', $value)) continue;
        // The open work is what the list shows by itself.
        if ($key === 'filter_tab' && !in_array($value, array('done', 'ignored', 'all'), true)) continue;
        if ($key === 'sortfield' && !in_array($value, banksyncSortFields(), true)) continue;
        if ($key === 'sortorder' && !in_array($value, array('ASC', 'DESC'), true)) continue;
        if ($key === 'limit' && (int) $value <= 0) continue;
        $clean[$key] = dol_substr($value, 0, 120);
    }
    return $clean;
}

function banksyncListUrl($page, array $filters)
{
    $params = array('mainmenu' => 'bank', 'leftmenu' => 'banksync_transactions');
    if ((int) $page > 0) $params['page'] = (int) $page;
    foreach (banksyncNormalizeReturnFilters($filters) as $key => $value) $params[$key] = $value;
    return dol_buildpath('/banksync/transactions.php', 1).'?'.http_build_query($params);
}

function banksyncEncodeReturnState($page, $row, array $filters, $position = 0)
{
    $payload = json_encode(array(
        'page' => max(0, (int) $page),
        'row' => max(0, (int) $row),
        'pos' => max(0, (int) $position),
        'filters' => banksyncNormalizeReturnFilters($filters),
    ));
    return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
}

/** Kinds of reconciliation offered as a list filter => the match targets each covers. */
function banksyncTargetFilters()
{
    return array(
        'supplier_invoice' => array('supplier_invoice'),
        'customer_invoice' => array('customer_invoice'),
        'salary' => array('salary'),
        'taxes' => array('social_contribution', 'vat', 'tax'),
        'internal_transfer' => array('internal_transfer'),
        'returned_payment' => array('returned_payment'),
        'bank_fee' => array('bank_fee'),
    );
}

function banksyncSortFields()
{
    return array('t.booking_date', 't.counterparty_name', 't.amount', 't.status');
}

/** List URL that leads back to the row a review page was opened from. */
function banksyncReturnToListUrl($returnState)
{
    $encoded = strtr(trim((string) $returnState), '-_', '+/');
    $decoded = base64_decode($encoded.str_repeat('=', (4 - strlen($encoded) % 4) % 4), true);
    $state = $decoded ? json_decode($decoded, true) : null;
    if (!is_array($state)) return banksyncListUrl(0, array());
    $url = banksyncListUrl(isset($state['page']) ? max(0, (int) $state['page']) : 0, isset($state['filters']) && is_array($state['filters']) ? $state['filters'] : array());
    $row = isset($state['row']) ? max(0, (int) $state['row']) : 0;
    if ($row <= 0) return $url;
    // The position stands in for the row when it no longer fits the filters, e.g. after confirming it.
    return $url.'&return_row='.$row.'&return_pos='.(isset($state['pos']) ? max(0, (int) $state['pos']) : 0).'#banksync-tx-'.$row;
}

/** Reasons of the posting service are language keys; anything else is a message of Dolibarr itself. */
function banksyncPostingMessage($langs, $key)
{
    $translated = $langs->trans((string) $key);
    return $translated === (string) $key ? (string) $key : $translated;
}

function banksyncTransactionUrl($page, $transactionId)
{
    return dol_buildpath('/banksync/'.$page.'.php', 1).'?mainmenu=bank&leftmenu=banksync_transactions&id='.(int) $transactionId;
}

/**
 * Tells what was posted and why the rest was not.
 *
 * @param array{posted:int[],skipped:array<int,array<string,mixed>>} $result
 */
function banksyncPostingResultMessages($langs, array $result)
{
    if (!empty($result['posted'])) setEventMessages($langs->trans('BankSyncBulkPosted', count($result['posted'])), null, 'mesgs');
    if (empty($result['skipped'])) return;
    $lines = array();
    foreach ($result['skipped'] as $id => $entry) {
        $row = $entry['transaction'];
        $text = trim((string) $row->counterparty_name).' '.price((float) $row->amount, 0, $langs, 1, -1, -1, (string) $row->currency);
        $lines[] = '<a href="'.dol_escape_htmltag(banksyncTransactionUrl('posting', $id)).'">'.dol_escape_htmltag(trim($text)).'</a>: '.dol_escape_htmltag(banksyncPostingMessage($langs, $entry['reason']));
    }
    $more = count($lines) - 10;
    if ($more > 0) $lines = array_merge(array_slice($lines, 0, 10), array($langs->trans('BankSyncBulkMore', $more)));
    setEventMessages($langs->trans('BankSyncBulkNotPosted', count($result['skipped'])), $lines, 'warnings');
}

/** Name of the bank behind a stored provider key: a bank's files and its API share one key. */
function banksyncProviderLabel($key)
{
    $labels = array('binx_csv' => 'BinX', 'wise_csv' => 'Wise');
    return isset($labels[$key]) ? $labels[$key] : (string) $key;
}

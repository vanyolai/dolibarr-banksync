<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

$res = 0;
if (!$res && !empty($_SERVER['CONTEXT_DOCUMENT_ROOT'])) {
    $res = @include str_replace('..', '', $_SERVER['CONTEXT_DOCUMENT_ROOT']).'/main.inc.php';
}
if (!$res && file_exists('../main.inc.php')) {
    $res = @include '../main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
    $res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
    $res = @include '../../../main.inc.php';
}
if (!$res) {
    die('Include of main fails');
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once __DIR__.'/lib/banksync.lib.php';
require_once __DIR__.'/class/banksyncschema.class.php';
require_once __DIR__.'/class/provider/binxcsvprovider.class.php';
require_once __DIR__.'/class/provider/wisecsvprovider.class.php';
require_once __DIR__.'/class/banksyncimporter.class.php';
require_once __DIR__.'/class/banksyncwisesync.class.php';

$langs->load('banksync@banksync');

if (!isModEnabled('banksync')) {
    accessforbidden('BankSync module is not enabled.');
}
if (!$user->hasRight('banksync', 'import')) {
    accessforbidden();
}

try {
    BankSyncSchema::ensure($db);
} catch (Exception $e) {
    setEventMessages($langs->trans('BankSyncSchemaMigrationFailed', $e->getMessage()), null, 'errors');
}

$action = GETPOST('action', 'aZ09');
$providerKey = GETPOST('provider', 'aZ09');
if ($providerKey === '') {
    $providerKey = BinxCsvProvider::PROVIDER_KEY;
}

$providers = array();
foreach (array(new BinxCsvProvider(), new WiseCsvProvider()) as $provider) $providers[$provider->getKey()] = $provider;
/** @var array<int,array{statement:BankStatement,result:array<string,mixed>}> $imports */
$imports = array();

if ($action === 'import') {
    if (!isset($providers[$providerKey])) {
        setEventMessages($langs->trans('BankSyncUnsupportedProvider'), null, 'errors');
    } elseif (empty($_FILES['statement_file']) || !isset($_FILES['statement_file']['error'])) {
        setEventMessages($langs->trans('BankSyncFileRequired'), null, 'errors');
    } elseif ((int) $_FILES['statement_file']['error'] !== UPLOAD_ERR_OK) {
        setEventMessages($langs->trans('BankSyncUploadFailed', (int) $_FILES['statement_file']['error']), null, 'errors');
    } elseif ((int) $_FILES['statement_file']['size'] > 10 * 1024 * 1024) {
        setEventMessages($langs->trans('BankSyncFileTooLarge'), null, 'errors');
    } else {
        $originalName = dol_sanitizeFileName($_FILES['statement_file']['name']);
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if ($extension !== 'csv') {
            setEventMessages($langs->trans('BankSyncCsvRequired'), null, 'errors');
        } else {
            $tempDir = DOL_DATA_ROOT.'/banksync/temp';
            if (dol_mkdir($tempDir) < 0 && !is_dir($tempDir)) {
                setEventMessages($langs->trans('ErrorFailedToCreateDir', $tempDir), null, 'errors');
            } else {
                $tempPath = $tempDir.'/'.dol_print_date(dol_now(), '%Y%m%d%H%M%S').'-'.uniqid('', true).'-'.$originalName;
                $moveResult = dol_move_uploaded_file($_FILES['statement_file']['tmp_name'], $tempPath, 1, 0, $_FILES['statement_file']['error']);

                if (!is_numeric($moveResult) || (int) $moveResult <= 0) {
                    $moveError = is_string($moveResult) ? ': '.$moveResult : '';
                    setEventMessages($langs->trans('ErrorFailedToSaveFile').$moveError, null, 'errors');
                } else {
                    try {
                        $sourceHash = hash_file('sha256', $tempPath);
                        if ($sourceHash === false) {
                            throw new RuntimeException('Unable to hash uploaded CSV.');
                        }

                        $provider = $providers[$providerKey];
                        $statements = $provider->fetchAll(array('path' => $tempPath));
                        $importer = new BankSyncImporter($db, $user->id, $conf->entity);
                        // One file with several currencies is stored whole or not at all.
                        $db->begin();
                        try {
                            foreach ($statements as $statement) {
                                $hash = count($statements) > 1 ? hash('sha256', $sourceHash.$statement->currency) : $sourceHash;
                                $imports[] = array('statement' => $statement, 'result' => $importer->importStatement($statement, $originalName, $hash));
                            }
                            $db->commit();
                        } catch (Throwable $e) {
                            $imports = array();
                            $db->rollback();
                            throw $e;
                        }

                        foreach ($imports as $import) {
                            $result = $import['result'];
                            if (!empty($result['duplicate_file'])) {
                                setEventMessages($langs->trans('BankSyncDuplicateFile', $result['import_id']), null, 'warnings');
                            } else {
                                setEventMessages($langs->trans('BankSyncImportSuccess', $result['imported_count'], $result['skipped_count']).(count($imports) > 1 ? ' ('.$import['statement']->currency.')' : ''), null, 'mesgs');
                            }
                            if (empty($result['fk_bank_account'])) setEventMessages($langs->trans('BankSyncSourceAccountNeedsMapping', $import['statement']->accountNumber.' '.$import['statement']->currency), null, 'warnings');
                        }
                        if ($provider instanceof WiseCsvProvider && $provider->getIgnoredRows() > 0) {
                            setEventMessages($langs->trans('BankSyncRowsNotCompleted', $provider->getIgnoredRows()), null, 'warnings');
                        }
                    } catch (Exception $e) {
                        dol_syslog('BankSync import failed: '.$e->getMessage(), LOG_ERR);
                        setEventMessages($langs->trans('BankSyncImportError', $e->getMessage()), null, 'errors');
                    }

                    dol_delete_file($tempPath);
                }
            }
        }
    }
}

if ($action === 'wisesync') {
    $since = dol_mktime(0, 0, 0, GETPOSTINT('sincemonth'), GETPOSTINT('sinceday'), GETPOSTINT('sinceyear'));
    if (!$since) {
        setEventMessages($langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('BankSyncWiseSince')), null, 'errors');
    } else {
        try {
            $sync = new BankSyncWiseSync($db);
            $messages = BankSyncWiseSync::messages($langs, $sync->run($since, $user));
            setEventMessages(dol_escape_htmltag(array_shift($messages)), null, 'mesgs');
            if ($messages) setEventMessages('', array_map('dol_escape_htmltag', $messages), 'warnings');
        } catch (Throwable $e) {
            dol_syslog('BankSync Wise synchronization failed: '.$e->getMessage(), LOG_ERR);
            setEventMessages(dol_escape_htmltag(BankSyncWiseSync::errorMessage($langs, $e)), null, 'errors');
        }
    }
}

llxHeader('', $langs->trans('BankSyncImport'));
print load_fiche_titre($langs->trans('BankSyncImport'), '', 'upload');

print '<div class="opacitymedium">'.$langs->trans('BankSyncImportHelp').'</div><br>';

print '<form method="POST" enctype="multipart/form-data" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'?mainmenu=bank&leftmenu=banksync_import">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="import">';

print '<table class="border centpercent">';
print '<tr><td class="titlefieldcreate fieldrequired">'.$langs->trans('BankSyncProvider').'</td><td>';
print '<select name="provider" class="flat minwidth200">';
foreach ($providers as $key => $provider) print '<option value="'.$key.'"'.($providerKey === $key ? ' selected' : '').'>'.dol_escape_htmltag($provider->getLabel()).'</option>';
print '</select>';
print '</td></tr>';
print '<tr><td class="fieldrequired">'.$langs->trans('BankSyncStatementFile').'</td><td>';
print '<input type="file" name="statement_file" accept=".csv,text/csv" required>';
print ' <span class="opacitymedium">'.$langs->trans('BankSyncMaxFileSize').'</span>';
print '</td></tr>';
print '</table>';

print '<div class="center">';
print '<input type="submit" class="button button-save" value="'.$langs->trans('BankSyncImportToStaging').'">';
print '</div>';
print '</form>';

if (BankSyncWiseSync::isConfigured()) {
    $form = new Form($db);
    print '<br>';
    print load_fiche_titre($langs->trans('BankSyncWiseSync'), '', 'bank');
    print '<div class="opacitymedium">'.$langs->trans('BankSyncWiseSyncHelp').'</div><br>';
    print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'?mainmenu=bank&leftmenu=banksync_import">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="wisesync">';
    print '<table class="border centpercent">';
    print '<tr><td class="titlefieldcreate">'.$langs->trans('BankSyncWiseProfile').'</td><td>'.dol_escape_htmltag(getDolGlobalString('BANKSYNC_WISE_PROFILE_NAME')).'</td></tr>';
    $lastSync = getDolGlobalInt('BANKSYNC_WISE_LAST_SYNC');
    print '<tr><td>'.$langs->trans('BankSyncWiseLastSync').'</td><td>'.($lastSync > 0 ? dol_print_date($lastSync, 'dayhour', 'tzuserrel') : $langs->trans('Never')).'</td></tr>';
    print '<tr><td class="fieldrequired">'.$langs->trans('BankSyncWiseSince').'</td><td>'.$form->selectDate(BankSyncWiseSync::defaultSince(), 'since', 0, 0, 0, '', 1, 0).'</td></tr>';
    print '</table>';
    print '<div class="center"><input type="submit" class="button" value="'.$langs->trans('BankSyncWiseSyncNow').'"></div>';
    print '</form>';
}

foreach ($imports as $import) {
    $statement = $import['statement'];
    $lastResult = $import['result'];
    print '<br>';
    print load_fiche_titre($langs->trans('BankSyncParsedStatement'), '', 'bank');
    print '<table class="border centpercent">';
    print '<tr><td class="titlefield">'.$langs->trans('BankSyncAccount').'</td><td>'.dol_escape_htmltag($statement->accountNumber).'</td></tr>';
    print '<tr><td>'.$langs->trans('Currency').'</td><td>'.dol_escape_htmltag($statement->currency).'</td></tr>';
    print '<tr><td>'.$langs->trans('BankSyncPeriod').'</td><td>'.dol_escape_htmltag(banksyncDateLabel($statement->periodStart)).' - '.dol_escape_htmltag(banksyncDateLabel($statement->periodEnd)).'</td></tr>';
    print '<tr><td>'.$langs->trans('BankSyncTransactions').'</td><td>'.count($statement->transactions).'</td></tr>';
    print '<tr><td>'.$langs->trans('BankSyncImported').'</td><td>'.((int) $lastResult['imported_count']).'</td></tr>';
    print '<tr><td>'.$langs->trans('BankSyncSkipped').'</td><td>'.((int) $lastResult['skipped_count']).'</td></tr>';
    print '<tr><td>'.$langs->trans('BankSyncAccountMapping').'</td><td>';
    if (!empty($lastResult['fk_bank_account'])) {
        print '<span class="badge badge-status4">'.$langs->trans('BankSyncMapped').'</span>';
    } elseif (!empty($lastResult['suggested_fk_bank_account'])) {
        print '<span class="badge badge-status1">'.$langs->trans('BankSyncSuggested').'</span> ';
        print '<a href="'.dol_buildpath('/banksync/accounts.php', 1).'?mainmenu=bank&leftmenu=banksync_accounts">'.$langs->trans('BankSyncReviewMapping').'</a>';
    } else {
        print '<span class="badge badge-status0">'.$langs->trans('BankSyncUnmapped').'</span> ';
        print '<a href="'.dol_buildpath('/banksync/accounts.php', 1).'?mainmenu=bank&leftmenu=banksync_accounts">'.$langs->trans('BankSyncMapAccount').'</a>';
    }
    print '</td></tr>';
    print '</table>';

    print '<div class="center">';
    print '<a class="butAction" href="'.dol_buildpath('/banksync/transactions.php', 1).'?mainmenu=bank&leftmenu=banksync_transactions">'.$langs->trans('BankSyncViewTransactions').'</a>';
    print '<a class="butAction" href="'.dol_buildpath('/banksync/accounts.php', 1).'?mainmenu=bank&leftmenu=banksync_accounts">'.$langs->trans('BankSyncAccounts').'</a>';
    print '</div>';
}

llxFooter();
$db->close();

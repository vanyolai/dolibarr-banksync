<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/banksyncschema.class.php';
require_once __DIR__.'/banksyncimporter.class.php';
require_once __DIR__.'/provider/wiseapiprovider.class.php';

/**
 * Brings the new movements of the selected Wise profile into staging, on request or as a scheduled job.
 */
class BankSyncWiseSync
{
    /** First run without a start date. */
    const FIRST_DAYS = 60;
    /** Later runs look back this far, for activities that were still pending. */
    const OVERLAP_DAYS = 14;

    /** @var DoliDB */
    private $db;
    /** @var string Result shown by the scheduled jobs module */
    public $output = '';
    /** @var string */
    public $error = '';

    public function __construct($db)
    {
        $this->db = $db;
    }

    public static function isConfigured()
    {
        return getDolGlobalString('BANKSYNC_WISE_API_KEY') !== '' && getDolGlobalInt('BANKSYNC_WISE_PROFILE') > 0;
    }

    /** Where the next run starts. */
    public static function defaultSince()
    {
        $last = getDolGlobalInt('BANKSYNC_WISE_LAST_SYNC');
        return $last > 0 ? $last - self::OVERLAP_DAYS * 86400 : dol_now() - self::FIRST_DAYS * 86400;
    }

    /**
     * @param int $since Timestamp
     * @return array{imported:int,pending:int,unsupported:string[],unmapped:string[]}
     * @throws Exception
     */
    public function run($since, $user)
    {
        global $conf;
        if (!self::isConfigured()) throw new WiseApiException('BankSyncWiseNotConfigured');
        BankSyncSchema::ensure($this->db);

        $until = dol_now();
        $entity = (int) $conf->entity;
        $provider = new WiseApiProvider(getDolGlobalString('BANKSYNC_WISE_API_KEY'));
        $statements = $provider->fetchAll(array('profile' => getDolGlobalInt('BANKSYNC_WISE_PROFILE'), 'since' => $since, 'until' => $until, 'known' => function ($id) use ($provider, $entity) {
            return $this->isKnown($provider->getKey(), $id, $entity);
        }));

        $result = array('imported' => 0, 'pending' => $provider->getPending(), 'unsupported' => $provider->getUnsupported(), 'unmapped' => array());
        $importer = new BankSyncImporter($this->db, (int) $user->id, $entity);
        $this->db->begin();
        try {
            foreach ($statements as $statement) {
                $entries = array();
                foreach ($statement->transactions as $transaction) $entries[] = $transaction->externalEntryId;
                $import = $importer->importStatement($statement, 'Wise API', hash('sha256', implode("\n", $entries)));
                $result['imported'] += (int) $import['imported_count'];
                if (empty($import['fk_bank_account'])) $result['unmapped'][] = $statement->accountNumber.' '.$statement->currency;
            }
            require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
            if (dolibarr_set_const($this->db, 'BANKSYNC_WISE_LAST_SYNC', (string) $until, 'chaine', 0, '', $entity) <= 0) throw new RuntimeException($this->db->lasterror());
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        return $result;
    }

    /**
     * Scheduled job.
     *
     * @return int 0 when done, as the scheduled jobs module expects
     */
    public function runScheduledSync()
    {
        global $langs, $user;
        $langs->load('banksync@banksync');
        if (!self::isConfigured()) {
            $this->output = $langs->transnoentitiesnoconv('BankSyncWiseNotConfigured');
            return 0;
        }
        try {
            $result = $this->run(self::defaultSince(), $user);
        } catch (Throwable $e) {
            $this->error = self::errorMessage($langs, $e);
            dol_syslog('BankSync Wise synchronization failed: '.$this->error, LOG_ERR);
            return -1;
        }
        $this->output = implode("\n", self::messages($langs, $result));
        return 0;
    }

    public static function errorMessage($langs, $e)
    {
        return $e instanceof WiseApiException ? $langs->transnoentitiesnoconv($e->getMessage(), $e->detail) : $e->getMessage();
    }

    /** @return string[] Plain texts: first the outcome, then what the user has to know */
    public static function messages($langs, array $result)
    {
        $messages = array($langs->transnoentitiesnoconv('BankSyncWiseSyncDone', $result['imported']));
        if ($result['pending'] > 0) $messages[] = $langs->transnoentitiesnoconv('BankSyncWisePending', $result['pending']);
        if ($result['unsupported']) $messages[] = $langs->transnoentitiesnoconv('BankSyncWiseUnsupported', implode('; ', $result['unsupported']));
        if ($result['unmapped']) $messages[] = $langs->transnoentitiesnoconv('BankSyncSourceAccountNeedsMapping', implode(', ', $result['unmapped']));
        return $messages;
    }

    private function isKnown($provider, $id, $entity)
    {
        $sql = 'SELECT rowid FROM '.$this->db->prefix().'banksync_transaction WHERE entity = '.((int) $entity);
        $sql .= " AND provider = '".$this->db->escape($provider)."' AND external_transaction_id = '".$this->db->escape($id)."' LIMIT 1";
        $resql = $this->db->query($sql);
        if (!$resql) throw new RuntimeException($this->db->lasterror());
        $known = $this->db->num_rows($resql) > 0;
        $this->db->free($resql);
        return $known;
    }
}

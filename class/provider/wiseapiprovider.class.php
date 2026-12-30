<?php
/* SPDX-License-Identifier: GPL-3.0-or-later */

require_once __DIR__.'/../bankdataproviderinterface.class.php';
require_once __DIR__.'/../bankstatement.class.php';
require_once __DIR__.'/../banktransaction.class.php';
require_once __DIR__.'/wisecsvprovider.class.php';

/** The message is a language key; $detail fills its placeholder. */
class WiseApiException extends RuntimeException
{
    /** @var string */
    public $detail;

    public function __construct($key, $detail = '')
    {
        parent::__construct($key);
        $this->detail = (string) $detail;
    }
}

/**
 * Reads the movements of a Wise profile over the API. Only GET requests are sent.
 *
 * Wise refuses balance statements to personal tokens of accounts in the EU, but serves the list of
 * activities. Its amounts are formatted texts that include the fee, and it has no payment
 * reference, so transfers are completed from their own details. An activity whose effect on the
 * balance is not certain is not guessed: it is reported, and the CSV import can bring it in.
 *
 * The transactions carry the provider key, the account and the ids of the CSV import, so an entry
 * that came over one way is recognized when it comes over the other.
 */
class WiseApiProvider implements BankDataProviderInterface
{
    const BASE_URL = 'https://api.wise.com';
    const PAGE_SIZE = 100;
    const MAX_PAGES = 50;

    /** Activities with one amount that simply enters or leaves the balance. */
    const SIMPLE_TYPES = array('CARD_PAYMENT', 'CASH_WITHDRAWAL', 'CARD_CASHBACK', 'BALANCE_CASHBACK', 'BALANCE_INTEREST',
        'BALANCE_HOLD_FEE', 'BALANCE_ASSET_FEE', 'DIRECT_DEBIT_TRANSACTION', 'FEE_REFUND');
    /** Activities that move no money of the balance. */
    const IGNORED_TYPES = array('CARD_CHECK', 'PAYMENT_REQUEST');

    /** @var string */
    private $token;
    /** @var callable */
    private $http;
    /** @var array<string,BankStatement> */
    private $statements = array();
    /** @var string[] */
    private $unsupported = array();
    /** @var int */
    private $pending = 0;

    /**
     * @param string $token Personal API token
     * @param callable|null $http function(string $url, array $headers): array{http_code:int,content:string}, for tests
     */
    public function __construct($token, $http = null)
    {
        $this->token = (string) $token;
        $this->http = $http ?: function ($url, array $headers) {
            require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
            return getURLContent($url, 'GET', '', 0, $headers, array('https'), 0, -1, 10, 30);
        };
    }

    public function getKey()
    {
        return WiseCsvProvider::PROVIDER_KEY;
    }

    public function getLabel()
    {
        return 'Wise API';
    }

    public function getSourceType()
    {
        return 'api';
    }

    /** @return string[] Activities of the last run that have to come from the CSV export */
    public function getUnsupported()
    {
        return $this->unsupported;
    }

    /** Activities of the last run that are not completed yet. */
    public function getPending()
    {
        return $this->pending;
    }

    /** @return array<int,array{id:int,type:string,name:string}> */
    public function profiles()
    {
        $profiles = array();
        foreach ($this->get('/v2/profiles') as $row) {
            if (!is_array($row) || empty($row['id'])) throw new WiseApiException('BankSyncWiseUnexpectedAnswer', '/v2/profiles');
            $details = isset($row['details']) && is_array($row['details']) ? $row['details'] : array();
            $name = '';
            foreach (array($row, $details) as $source) {
                foreach (array('businessName', 'name', 'fullName') as $field) {
                    if ($name === '' && !empty($source[$field]) && is_string($source[$field])) $name = $source[$field];
                }
                if ($name === '' && !empty($source['firstName'])) $name = trim($source['firstName'].' '.(isset($source['lastName']) ? $source['lastName'] : ''));
            }
            $profiles[] = array('id' => (int) $row['id'], 'type' => strtolower(isset($row['type']) ? (string) $row['type'] : ''), 'name' => $name);
        }
        return $profiles;
    }

    /**
     * @param array<string,mixed> $context profile (int), since and until (timestamps), and optionally
     *                                     known: function(string $externalTransactionId): bool
     */
    public function fetchAll(array $context)
    {
        if (empty($context['profile']) || empty($context['since']) || empty($context['until'])) throw new InvalidArgumentException('Wise API provider requires context[profile], [since] and [until].');
        $this->statements = array();
        $this->unsupported = array();
        $this->pending = 0;

        $query = array('since' => gmdate('Y-m-d\TH:i:s.000\Z', $context['since']), 'until' => gmdate('Y-m-d\TH:i:s.000\Z', $context['until']), 'size' => self::PAGE_SIZE);
        $path = '/v1/profiles/'.((int) $context['profile']).'/activities?';
        $activities = array();
        for ($page = 1; ; $page++) {
            // A shortened list would look like a complete one, so it is an error.
            if ($page > self::MAX_PAGES) throw new WiseApiException('BankSyncWiseTooManyActivities');
            $answer = $this->get($path.http_build_query($query));
            if (!isset($answer['activities']) || !is_array($answer['activities'])) throw new WiseApiException('BankSyncWiseUnexpectedAnswer', '/activities');
            foreach ($answer['activities'] as $activity) $activities[] = $activity;
            if (empty($answer['cursor']) || !$answer['activities']) break;
            $query['nextCursor'] = $answer['cursor'];
        }

        foreach ($activities as $activity) {
            if (!isset($activity['type'], $activity['status'], $activity['createdOn'], $activity['resource']['type'], $activity['resource']['id'])) throw new WiseApiException('BankSyncWiseUnexpectedAnswer', '/activities');
            if (in_array($activity['type'], self::IGNORED_TYPES, true) || $activity['status'] === 'CANCELLED') continue;
            if ($activity['status'] !== 'COMPLETED') {
                $this->pending++;
                continue;
            }
            $id = $activity['resource']['type'].'-'.$activity['resource']['id'];
            if (!empty($context['known']) && call_user_func($context['known'], $id)) continue;
            $this->readActivity($activity, $id, (int) $context['profile']);
        }
        ksort($this->statements);
        return array_values($this->statements);
    }

    private function readActivity(array $activity, $id, $profile)
    {
        $primary = self::amount(isset($activity['primaryAmount']) ? $activity['primaryAmount'] : '');
        $secondary = self::amount(isset($activity['secondaryAmount']) ? $activity['secondaryAmount'] : '');
        $partner = self::text(isset($activity['title']) ? $activity['title'] : '');
        $base = array('id' => $id, 'date' => substr($activity['createdOn'], 0, 10), 'type' => (string) $activity['type'],
            'code' => preg_replace('/_TRANSACTION$/', '', $activity['resource']['type']), 'raw' => array('activity' => $activity));

        // A payment taken from several balances states only their currencies ("EUR, HUF"), not the amounts.
        $unclear = !$secondary && self::text(isset($activity['secondaryAmount']) ? $activity['secondaryAmount'] : '') !== '';
        if (!$primary || $unclear || !preg_match('/^\d{4}-\d\d-\d\d$/', $base['date'])) {
            $this->unsupported[] = $this->describe($activity, $partner);
            return;
        }

        if ($activity['type'] === 'TRANSFER' && $activity['resource']['type'] === 'TRANSFER') {
            $transfer = $this->get('/v1/transfers/'.rawurlencode((string) $activity['resource']['id']));
            $base['raw']['transfer'] = $transfer;
            $reference = '';
            if (!empty($transfer['details']['reference'])) $reference = trim((string) $transfer['details']['reference']);
            elseif (!empty($transfer['reference'])) $reference = trim((string) $transfer['reference']);

            if ($primary['positive']) {
                $this->add($base, 'in', $primary['value'], $primary['currency'], $partner, $reference, $secondary && $secondary['currency'] !== $primary['currency'] ? $secondary : null);
                return;
            }
            $out = $this->outgoingTransfer($transfer, $profile);
            if (!$out) {
                $this->unsupported[] = $this->describe($activity, $partner);
                return;
            }
            $this->add($base, 'out', '-'.$out['net'], $out['currency'], $partner, $reference, $out['converted']);
            if ((float) $out['fee'] > 0) {
                $base['code'] = WiseCsvProvider::CODE_FEE;
                $this->add($base, 'fee-out', '-'.$out['fee'], $out['currency'], 'Wise', $partner, null);
            }
            return;
        }

        if (!in_array($activity['type'], self::SIMPLE_TYPES, true)) {
            $this->unsupported[] = $this->describe($activity, $partner);
            return;
        }

        // The fee of a cash withdrawal is only in the CSV export, which then adds just the fee.
        if ($activity['type'] === 'CASH_WITHDRAWAL') $this->unsupported[] = $this->describe($activity, $partner);

        // Converted: the merchant's amount comes first, the one of the balance second.
        $converted = $secondary && $secondary['currency'] !== $primary['currency'];
        $moved = $converted ? $secondary : $primary;
        // Wise tells the fee of a card payment only in the CSV export; the amount includes it.
        if ($converted && !$primary['positive']) $base['raw'][WiseCsvProvider::RAW_FEE_INCLUDED] = true;
        $this->add($base, $primary['positive'] ? 'in' : 'out', ($primary['positive'] ? '' : '-').$moved['value'], $moved['currency'], $partner, self::text(isset($activity['description']) ? $activity['description'] : ''), $converted ? $primary : null);
    }

    /**
     * What an outgoing transfer took from the balance: the amount and the fee apart.
     *
     * @return array{net:string,fee:string,currency:string,converted:?array<string,mixed>}|null null when the numbers do not add up
     */
    private function outgoingTransfer(array $transfer, $profile)
    {
        foreach (array('sourceValue', 'targetValue', 'rate') as $field) {
            if (!isset($transfer[$field]) || !is_numeric($transfer[$field]) || (float) $transfer[$field] <= 0) return null;
        }
        if (empty($transfer['sourceCurrency']) || empty($transfer['targetCurrency']) || empty($transfer['quoteUuid'])) return null;
        $quote = $this->get('/v3/profiles/'.$profile.'/quotes/'.rawurlencode((string) $transfer['quoteUuid']));
        $net = (float) $transfer['targetValue'] / (float) $transfer['rate'];
        // Rounding of the target amount, seen in the source currency.
        $tolerance = max(0.02, 0.011 / (float) $transfer['rate']);

        foreach (isset($quote['paymentOptions']) && is_array($quote['paymentOptions']) ? $quote['paymentOptions'] : array() as $option) {
            if (!isset($option['payIn'], $option['sourceAmount'], $option['fee']['total']) || $option['payIn'] !== 'BALANCE') continue;
            if (isset($option['sourceCurrency']) && $option['sourceCurrency'] !== $transfer['sourceCurrency']) continue;
            $gross = (float) $option['sourceAmount'];
            $fee = (float) $option['fee']['total'];
            if ($fee < 0 || abs($gross - $fee - $net) > $tolerance) continue;
            // The transfer states either the amount with the fee or the one without it.
            if (abs((float) $transfer['sourceValue'] - $gross) > 0.02 && abs((float) $transfer['sourceValue'] - ($gross - $fee)) > 0.02) continue;
            return array('net' => number_format($gross - $fee, 2, '.', ''), 'fee' => number_format($fee, 2, '.', ''), 'currency' => (string) $transfer['sourceCurrency'],
                'converted' => $transfer['sourceCurrency'] !== $transfer['targetCurrency'] ? array('value' => number_format((float) $transfer['targetValue'], 2, '.', ''), 'currency' => (string) $transfer['targetCurrency']) : null);
        }
        return null;
    }

    private function add(array $base, $side, $amount, $currency, $partner, $reference, $original)
    {
        if ((float) $amount == 0.0) return;
        if (!isset($this->statements[$currency])) {
            $statement = new BankStatement();
            $statement->provider = $this->getKey();
            $statement->accountNumber = WiseCsvProvider::ACCOUNT_NUMBER;
            $statement->currency = $currency;
            $this->statements[$currency] = $statement;
        }
        $statement = $this->statements[$currency];
        if ($statement->periodStart === '' || $base['date'] < $statement->periodStart) $statement->periodStart = $base['date'];
        if ($statement->periodEnd === '' || $base['date'] > $statement->periodEnd) $statement->periodEnd = $base['date'];

        $transaction = new BankTransaction();
        $transaction->provider = $this->getKey();
        $transaction->accountNumber = WiseCsvProvider::ACCOUNT_NUMBER;
        $transaction->externalTransactionId = $base['id'];
        $transaction->externalEntryId = WiseCsvProvider::entryId($base['id'], $side, $currency);
        $transaction->valueDate = $base['date'];
        $transaction->bookingDate = $base['date'];
        $transaction->direction = $amount[0] === '-' ? 'debit' : 'credit';
        $transaction->amount = $amount;
        $transaction->currency = $currency;
        $transaction->transactionType = $base['type'];
        $transaction->transactionCode = substr($base['code'], 0, 32);
        $transaction->counterpartyName = $partner;
        $transaction->reference = trim($reference.($original ? ' ('.$original['value'].' '.$original['currency'].')' : ''));
        $transaction->rawData = $base['raw'];
        $statement->addTransaction($transaction);
    }

    /** "<positive>+ 65,000 HUF</positive>" as its parts, or null when it is not one amount. */
    private static function amount($value)
    {
        $value = is_string($value) ? $value : '';
        $plain = self::text($value);
        if (!preg_match('/^([+-]?)\s*(\d{1,3}(?:,\d{3})+|\d+)(\.\d+)?\s([A-Z]{3})$/u', $plain, $m)) return null;
        return array('value' => str_replace(',', '', $m[2]).$m[3], 'currency' => $m[4], 'positive' => $m[1] === '+' || strpos($value, '<positive>') !== false);
    }

    private static function text($value)
    {
        return trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function describe(array $activity, $partner)
    {
        return substr($activity['createdOn'], 0, 10).' '.$partner.' '.self::text(isset($activity['primaryAmount']) ? $activity['primaryAmount'] : '').' ('.$activity['type'].')';
    }

    /** @return array<mixed> */
    private function get($path)
    {
        $answer = call_user_func($this->http, self::BASE_URL.$path, array('Authorization: Bearer '.$this->token, 'Accept: application/json'));
        $code = isset($answer['http_code']) ? (int) $answer['http_code'] : 0;
        $endpoint = preg_replace('/\?.*$/', '', $path);
        if ($code === 401) throw new WiseApiException('BankSyncWiseTokenRejected');
        if ($code === 429) throw new WiseApiException('BankSyncWiseRateLimit');
        if ($code === 0 || !empty($answer['curl_error_no'])) throw new WiseApiException('BankSyncWiseUnreachable', isset($answer['curl_error_msg']) ? $answer['curl_error_msg'] : '');
        if ($code !== 200) throw new WiseApiException('BankSyncWiseHttpError', $code.' '.$endpoint);
        $data = json_decode((string) $answer['content'], true);
        if (!is_array($data)) throw new WiseApiException('BankSyncWiseUnexpectedAnswer', $endpoint);
        return $data;
    }
}

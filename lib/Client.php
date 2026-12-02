<?php
/**
 * Cryptoinfra payment gateway — the PHP core every PHP plugin ships.
 *
 * One class, no dependencies, PHP 7.4+. It speaks exactly the public API in
 * docs/openapi.yaml (the Gateway tag): create a payment, read it, cancel it,
 * and verify a webhook. Every plugin wraps this; none talks HTTP itself, so a
 * fix lands once.
 *
 * Copied into each plugin by integrations/build.sh under the plugin's own lib/
 * directory; the class_exists guards let two plugins on one site share one copy.
 */

namespace Cryptoinfra\Gateway;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists(__NAMESPACE__ . '\\Client', false)) {

class ApiException extends \RuntimeException
{
    /** @var string */
    public $errorCode;
    /** @var int */
    public $httpStatus;
    /** @var array<string,mixed>|null */
    public $body;

    /** @param array<string,mixed>|null $body */
    public function __construct(string $message, string $errorCode, int $httpStatus, ?array $body = null)
    {
        parent::__construct($message, $httpStatus);
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;
        $this->body = $body;
    }
}

class Client
{
    const VERSION = '1.1.0';
    const LIVE_URL = 'https://api.cryptoinfra.build';
    const SANDBOX_URL = 'https://merchant.cryptoinfra.build/sandbox';

    /** @var string */
    private $apiKey;
    /** @var string */
    private $baseUrl;
    /** @var string */
    private $userAgent;
    /** @var callable|null fn(string $method, string $url, array $headers, ?string $body): array{0:int,1:string} */
    private $transport;
    /** @var int */
    private $timeout;

    /**
     * @param array{sandbox?:bool, base_url?:string, user_agent?:string, timeout?:int, transport?:callable} $opts
     */
    public function __construct(string $apiKey, array $opts = [])
    {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message for the caller's log, never printed
            throw new \InvalidArgumentException('Cryptoinfra: an API key is required');
        }
        $this->apiKey = $apiKey;
        $default = !empty($opts['sandbox']) ? self::SANDBOX_URL : self::LIVE_URL;
        $this->baseUrl = rtrim(isset($opts['base_url']) && $opts['base_url'] !== '' ? $opts['base_url'] : $default, '/');
        $this->userAgent = 'cryptoinfra-php/' . self::VERSION . (isset($opts['user_agent']) ? ' ' . $opts['user_agent'] : '');
        $this->timeout = isset($opts['timeout']) ? (int) $opts['timeout'] : 20;
        $this->transport = isset($opts['transport']) ? $opts['transport'] : null;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Create (or, for the same order_id and terms, get back) a payment.
     *
     * @param array{order_id:string, amount:string, asset_id?:string, description?:string,
     *              callback_url?:string, return_url?:string, customer_email?:string,
     *              metadata?:array<string,scalar|null>, ttl_seconds?:int} $params
     * @return array<string,mixed> the payment; `checkout_url` is where to send the payer
     */
    public function createPayment(array $params): array
    {
        foreach (['order_id', 'amount'] as $k) {
            if (!isset($params[$k]) || (string) $params[$k] === '') {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message for the caller's log, never printed
                throw new \InvalidArgumentException("Cryptoinfra: $k is required");
            }
        }
        $params['order_id'] = (string) $params['order_id'];
        try {
            $params['amount'] = self::usd($params['amount']);
        } catch (\InvalidArgumentException $e) {
            // an order total is store DATA, not a programming error: surface it the
            // way every other refusal surfaces, so a plugin's one catch handles it
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message for the caller's log, never printed
            throw new ApiException($e->getMessage(), 'invalid_amount', 0);
        }
        return $this->request('POST', '/v1/payments', $params);
    }

    /** @return array<string,mixed> */
    public function getPayment(string $id): array
    {
        return $this->request('GET', '/v1/payments/' . rawurlencode($id));
    }

    /** @return array<string,mixed> */
    public function getPaymentByOrder(string $orderId): array
    {
        return $this->request('GET', '/v1/payments/by-order/' . rawurlencode($orderId));
    }

    /** @return array<string,mixed> */
    public function cancelPayment(string $id): array
    {
        return $this->request('POST', '/v1/payments/' . rawurlencode($id) . '/cancel', []);
    }

    /** @return array<string,mixed> */
    public function settings(): array
    {
        return $this->request('GET', '/v1/payments/settings');
    }

    /** @return array<string,mixed> what a payer can pay with right now */
    public function assets(): array
    {
        return $this->request('GET', '/v1/payments/assets');
    }


    /**
     * A USD amount as the API wants it: a plain decimal string, at most 8
     * decimals, never a float's exponent form ("1.0E-5") or a locale comma.
     *
     * @param string|int|float $amount
     */
    public static function usd($amount): string
    {
        if (is_float($amount)) {
            $s = number_format($amount, 8, '.', '');
        } else {
            $s = trim((string) $amount);
        }
        if (!preg_match('/^\d+(\.\d+)?$/', $s)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message for the caller's log, never printed
            throw new \InvalidArgumentException("Cryptoinfra: not a USD amount: $s");
        }
        if (strpos($s, '.') !== false) {
            list($w, $f) = explode('.', $s, 2);
            $f = rtrim(substr($f, 0, 8), '0');
            $w = ltrim($w, '0');
            $s = ($w === '' ? '0' : $w) . ($f === '' ? '' : '.' . $f);
        } else {
            $s = ltrim($s, '0');
            if ($s === '') {
                $s = '0';
            }
        }
        if ($s === '0') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message for the caller's log, never printed
            throw new \InvalidArgumentException('Cryptoinfra: amount must be above zero');
        }
        if (strlen(explode('.', $s)[0]) > 7) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message for the caller's log, never printed
            throw new \InvalidArgumentException('Cryptoinfra: amount is above 9,999,999.99999999 USD');
        }
        return $s;
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    public function request(string $method, string $path, ?array $body = null): array
    {
        $url = $this->baseUrl . $path;
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Accept: application/json',
            'User-Agent: ' . $this->userAgent,
        ];
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode((object) $body, JSON_UNESCAPED_SLASHES);
            if ($payload === false) {
                // invalid UTF-8 in a field (a description, an email) would otherwise send an empty body
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message for the caller's log, never printed
                throw new ApiException('Cryptoinfra: the request could not be encoded as JSON: ' . json_last_error_msg(), 'invalid_request', 0);
            }
        }
        list($status, $raw) = $this->send($method, $url, $headers, $payload);
        $data = json_decode($raw, true);
        if ($status >= 200 && $status < 300) {
            if (!is_array($data)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message for the caller's log, never printed
                throw new ApiException('Cryptoinfra: the API answered with something that is not JSON', 'bad_response', $status);
            }
            return $data;
        }
        $code = is_array($data) && isset($data['error']) ? (string) $data['error'] : 'http_' . $status;
        $msg = is_array($data) && isset($data['message']) ? (string) $data['message'] : "Cryptoinfra API error ($code)";
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message for the caller's log, never printed
        throw new ApiException($msg, $code, $status, is_array($data) ? $data : null);
    }

    /**
     * @param string[] $headers
     * @return array{0:int,1:string}
     */
    private function send(string $method, string $url, array $headers, ?string $payload): array
    {
        if ($this->transport !== null) {
            return call_user_func($this->transport, $method, $url, $headers, $payload);
        }
        // inside WordPress: its own HTTP API (proxies, certificates, the site's settings)
        if (function_exists('wp_remote_request')) {
            return $this->sendWordPress($method, $url, $headers, $payload);
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message for the caller's log, never printed
        throw new ApiException('Cryptoinfra: no way to reach the API on this server', 'network_error', 0);
    }

    /**
     * The WordPress HTTP API (wp_remote_request), used whenever it exists.
     *
     * @param string[] $headers
     * @return array{0:int,1:string}
     */
    private function sendWordPress(string $method, string $url, array $headers, ?string $payload): array
    {
        $assoc = [];
        foreach ($headers as $h) {
            list($k, $v) = array_map('trim', explode(':', $h, 2));
            $assoc[$k] = $v;
        }
        $args = [
            'method' => $method,
            'headers' => $assoc,
            'timeout' => $this->timeout,
            'redirection' => 0,
        ];
        if ($payload !== null) {
            $args['body'] = $payload;
        }
        $res = wp_remote_request($url, $args);
        if (is_wp_error($res)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message for the caller's log, never printed
            throw new ApiException('Cryptoinfra: could not reach the API: ' . $res->get_error_message(), 'network_error', 0);
        }
        return [(int) wp_remote_retrieve_response_code($res), (string) wp_remote_retrieve_body($res)];
    }
}

class Webhook
{
    /** Statuses after which an order is paid and may be fulfilled. */
    const PAID = ['paid', 'overpaid'];

    /**
     * Verify a delivery: `x-cryptoinfra-signature` is hex HMAC-SHA256 of the RAW
     * body with the project's callback secret. Compare in constant time.
     */
    public static function verify(string $rawBody, ?string $signature, string $secret): bool
    {
        if ($signature === null || $signature === '' || $secret === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $rawBody, $secret);
        return hash_equals($expected, strtolower(trim($signature)));
    }

    /**
     * Verify and decode, or null. The event name is the header's; the payload
     * carries `id`, `order_id`, `status`, amounts and your `metadata`.
     *
     * @return array<string,mixed>|null
     */
    public static function parse(string $rawBody, ?string $signature, string $secret): ?array
    {
        if (!self::verify($rawBody, $signature, $secret)) {
            return null;
        }
        $data = json_decode($rawBody, true);
        return is_array($data) ? $data : null;
    }

    /**
     * Read the signature header from the current request on any server
     * (Apache, nginx/FPM, built-in), whatever its case.
     */
    public static function signatureFromRequest(): ?string
    {
        if (isset($_SERVER['HTTP_X_CRYPTOINFRA_SIGNATURE'])) {
            if (function_exists('sanitize_text_field') && function_exists('wp_unslash')) {
                return self::signature(sanitize_text_field(wp_unslash($_SERVER['HTTP_X_CRYPTOINFRA_SIGNATURE'])));
            }
        }
        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $k => $v) {
                if (strtolower((string) $k) === 'x-cryptoinfra-signature') {
                    return self::signature((string) $v);
                }
            }
        }
        return null;
    }

    /**
     * A signature is 64 hex characters (hex HMAC-SHA256); anything else is not one.
     */
    public static function signature(string $value): ?string
    {
        $value = strtolower(trim($value));
        return preg_match('/^[0-9a-f]{64}$/', $value) === 1 ? $value : null;
    }

    /**
     * A payment id as the API mints it (`pay_` and letters or digits), or null.
     * A webhook body is verified before this is read, but what it names still goes
     * to the store's queries and logs, so only that shape is let through.
     *
     * @param mixed $value
     */
    public static function paymentId($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return preg_match('/^pay_[A-Za-z0-9]{1,64}$/', $value) === 1 ? $value : null;
    }

    /**
     * What a store should do with an order for a payment status.
     *  'paid'    — fulfil;  'review' — money arrived but not cleanly (underpaid,
     *  late): put on hold for a person;  'cancel' — nothing arrived;  'wait' — keep waiting.
     */
    public static function action(string $status): string
    {
        if (in_array($status, self::PAID, true)) {
            return 'paid';
        }
        if ($status === 'underpaid' || $status === 'expired_paid') {
            return 'review';
        }
        if ($status === 'expired' || $status === 'cancelled') {
            return 'cancel';
        }
        return 'wait';
    }
}

}

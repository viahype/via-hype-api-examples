<?php
/**
 * Via Hype Reseller API v2 client for PHP 8.1+ (cURL extension, no Composer packages).
 *
 * Docs: https://viahype.store/developers · Spec: https://viahype.store/openapi.json
 */
declare(strict_types=1);

namespace ViaHype;

/** Any error returned by the API or raised by the transport. */
class ViaHypeError extends \RuntimeException
{
    /**
     * @param int|null $httpStatus 401, 429, or 200 for business errors; null for transport errors
     * @param int|null $retryAfter seconds, set on HTTP 429
     */
    public function __construct(string $message, public readonly ?int $httpStatus = null, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }
}

/**
 * The add request may or may not have created an order (timeout, dropped connection or a
 * temporary server failure). If you sent a reference, repeat the same call with the same
 * reference. If you did not, check your dashboard before trying again.
 */
class UncertainOrderError extends ViaHypeError
{
}

class ViaHypeClient
{
    public const DEFAULT_BASE_URL = 'https://viahype.store';
    public const BATCH_LIMIT = 100;

    private string $key;
    private string $url;

    public function __construct(?string $key = null, ?string $baseUrl = null, private float $timeout = 20.0)
    {
        $key = $key ?: getenv('VIA_HYPE_API_KEY');
        if (!$key) {
            throw new \InvalidArgumentException('Missing API key: pass $key or set VIA_HYPE_API_KEY');
        }
        $this->key = $key;
        $this->url = rtrim($baseUrl ?: getenv('VIA_HYPE_BASE_URL') ?: self::DEFAULT_BASE_URL, '/') . '/api/v2';
    }

    /** Current catalog in the account currency. `rate` is a reference price per 1,000. */
    public function services(): array
    {
        return $this->call('services');
    }

    /** ['balance' => '12.34', 'currency' => 'USD' | 'BRL'] */
    public function balance(): array
    {
        return $this->call('balance');
    }

    /**
     * Creates an order and charges the prepaid balance. Returns the order ID, always as a string.
     *
     * $reference is your own ID for the order (1-100 characters: A-Z a-z 0-9 . _ : -), unique per
     * API key. Repeating the same call with the same reference returns the same order without a
     * new charge, so save it before calling. Never call add to check a price.
     *
     * @param string|string[]|null $comments Custom Comments services only, one comment per line
     */
    public function add(int $service, string $link, int $quantity, string|array|null $comments = null, ?string $reference = null): string
    {
        $fields = ['service' => $service, 'link' => $link, 'quantity' => $quantity];
        if ($comments !== null) {
            $fields['comments'] = is_array($comments) ? implode("\n", $comments) : $comments;
        }
        if ($reference !== null) {
            // The API ignores an empty reference, which would silently drop the protection.
            if (!preg_match('/^[A-Za-z0-9._:-]{1,100}$/D', $reference)) {
                throw new \InvalidArgumentException('Invalid reference: use 1-100 characters A-Z a-z 0-9 . _ : -');
            }
            $fields['reference'] = $reference;
        }
        $data = $this->call('add', $fields);
        $order = $data['order'] ?? null;
        if (!is_string($order) && !is_int($order)) {
            throw new UncertainOrderError('Unexpected response without an order ID', 200);
        }
        return (string) $order;
    }

    /** Status of one order: charge, start_count, status, remains, currency. */
    public function status(string $order): array
    {
        return $this->call('status', ['order' => $order]);
    }

    /** Status of many orders, 100 per request. Unknown IDs come back as ['error' => ...] items. */
    public function statuses(array $orders): array
    {
        $result = [];
        foreach ($this->batches($orders) as $batch) {
            $result += $this->call('status', ['orders' => $batch]);
        }
        return $result;
    }

    /** Requests a refill for one eligible order. Returns the refill ID, always as a string. */
    public function refill(string $order): string
    {
        return (string) $this->call('refill', ['order' => $order])['refill'];
    }

    /** Refills for many orders, 100 per request: [['order' => ..., 'refill' => id | ['error' => ...]]]. */
    public function refills(array $orders): array
    {
        $result = [];
        foreach ($this->batches($orders) as $batch) {
            array_push($result, ...$this->call('refill', ['orders' => $batch]));
        }
        return $result;
    }

    /** ['status' => 'Pending' | 'In progress' | 'Completed' | 'Rejected', 'reason' => ...] */
    public function refillStatus(string $refill): array
    {
        return $this->call('refill_status', ['refill' => $refill]);
    }

    /** Many refill statuses, 100 per request: [['refill' => ..., 'status' => ..., 'reason' => ...?]]. */
    public function refillStatuses(array $refills): array
    {
        $result = [];
        foreach ($this->batches($refills) as $batch) {
            array_push($result, ...$this->call('refill_status', ['refills' => $batch]));
        }
        return $result;
    }

    /** @return string[] comma-separated groups of at most 100 IDs */
    private function batches(array $ids): array
    {
        if (!$ids) {
            throw new \InvalidArgumentException('Provide at least one ID');
        }
        return array_map(fn (array $group) => implode(',', $group), array_chunk($ids, self::BATCH_LIMIT));
    }

    private function call(string $action, array $fields = []): array
    {
        $isAdd = $action === 'add';
        $retryAfter = null;
        $curl = curl_init($this->url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['key' => $this->key, 'action' => $action] + $fields, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
            CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$retryAfter): int {
                if (preg_match('/^retry-after:\s*(\d+)\s*$/i', $line, $match)) {
                    $retryAfter = (int) $match[1];
                }
                return strlen($line);
            },
        ]);
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($raw === false) { // timeouts included
            $message = 'Request failed before a response (' . curl_error($curl) . ')';
            throw $isAdd ? new UncertainOrderError($message) : new ViaHypeError($message);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $message = "Unexpected non-JSON response (HTTP $status)";
            throw $isAdd ? new UncertainOrderError($message, $status) : new ViaHypeError($message, $status);
        }
        $error = is_string($data['error'] ?? null) ? $data['error'] : null;
        if ($status !== 200 || $error !== null) {
            $message = $error ?? "HTTP $status";
            // A server failure during add can happen after the order was stored.
            if ($isAdd && ($status >= 500 || $message === 'Service temporarily unavailable')) {
                throw new UncertainOrderError($message, $status);
            }
            throw new ViaHypeError($message, $status, $status === 429 ? $retryAfter ?? 60 : null);
        }
        return $data;
    }
}

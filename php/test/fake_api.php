<?php
/**
 * Local stand-in for POST /api/v2, following the documented contract closely enough to test the client.
 * Run by client_test.php with PHP's built-in server; state lives in the FAKE_API_STATE file.
 *
 * Keys: "vh_test" works, "vh_limited" gets HTTP 429, anything else gets HTTP 401.
 * add: a link containing "slow" stores the order and answers after 2 s, "flaky" stores it and returns
 * "Service temporarily unavailable", "gateway" returns HTTP 504, "broke" returns "Insufficient balance" and
 * "numeric" creates an order whose IDs are JSON numbers instead of strings.
 */
declare(strict_types=1);

const SERVICE = [
    'service' => 101, 'name' => 'Instagram Followers', 'type' => 'Default', 'category' => 'instagram / Followers',
    'rate' => '1.80', 'min' => 10, 'max' => 10000, 'refill' => true, 'cancel' => false, 'contasReais' => false,
    'start_time' => '0-1 hour', 'speed_per_day' => ['min' => 5000, 'max' => 10000], 'refill_days' => 30,
    'refill_lifetime' => false, 'refill_guarantee' => true, 'quality' => 'advanced',
    'link_example' => 'https://www.instagram.com/example', 'description' => '',
];

function send(int $status, array $data, array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    foreach ($headers as $header) {
        header($header);
    }
    echo json_encode($data);
    exit;
}

function uuid(): string
{
    return implode('-', array_map(fn (int $bytes) => bin2hex(random_bytes($bytes)), [4, 2, 2, 2, 6]));
}

$file = getenv('FAKE_API_STATE');
$state = json_decode((string) @file_get_contents($file), true) ?: ['requests' => [], 'orders' => [], 'references' => []];
$body = json_decode(file_get_contents('php://input'), true) ?: [];
$state['requests'][] = ['path' => $_SERVER['REQUEST_URI'], 'content_type' => $_SERVER['CONTENT_TYPE'] ?? '', 'body' => $body];
$save = function () use (&$state, $file): void {
    file_put_contents($file, json_encode($state), LOCK_EX);
};
$save();

if (($body['key'] ?? '') === 'vh_limited') {
    send(429, ['error' => 'Rate limit exceeded'], ['Retry-After: 45']);
}
if (($body['key'] ?? '') !== 'vh_test') {
    send(401, ['error' => 'Invalid API key']);
}

$one = fn (string $id): array => isset($state['orders'][$id])
    ? ['charge' => '0.18', 'start_count' => 0, 'status' => $state['orders'][$id], 'remains' => 100, 'currency' => 'USD']
    : ['error' => 'Invalid order ID'];

switch ($body['action'] ?? '') {
    case 'services':
        send(200, [SERVICE]);
    case 'balance':
        send(200, ['balance' => '10.00', 'currency' => 'USD']);
    case 'add':
        if (str_contains($body['link'], 'broke')) {
            send(200, ['error' => 'Insufficient balance']);
        }
        if ($body['quantity'] < SERVICE['min'] || $body['quantity'] > SERVICE['max']) {
            send(200, ['error' => 'Invalid link, quantity or comments']);
        }
        $reference = $body['reference'] ?? null;
        $payload = [$body['service'], $body['link'], $body['quantity']];
        $known = $reference === null ? null : $state['references'][$reference] ?? null;
        if ($known) { // a repeated reference always returns the stored order
            send(200, $known['payload'] === $payload ? ['order' => $known['order']] : ['error' => 'Reference already used for a different order']);
        }
        $id = str_contains($body['link'], 'numeric') ? random_int(100000000, 2147483647) : uuid();
        $state['orders'][$id] = 'Pending';
        if ($reference !== null) {
            $state['references'][$reference] = ['order' => $id, 'payload' => $payload];
        }
        $save();
        if (str_contains($body['link'], 'slow')) {
            sleep(2);
        }
        if (str_contains($body['link'], 'flaky')) {
            send(200, ['error' => 'Service temporarily unavailable']);
        }
        if (str_contains($body['link'], 'gateway')) { // hosting platforms answer with an error object
            send(504, ['error' => ['code' => '504', 'message' => 'Timed out']]);
        }
        send(200, ['order' => $id]);
    case 'status':
        send(200, isset($body['orders'])
            ? array_reduce(explode(',', $body['orders']), fn (array $all, string $id) => $all + [$id => $one($id)], [])
            : $one($body['order']));
    case 'refill':
        send(200, isset($body['orders'])
            ? array_map(fn (string $id) => ['order' => $id, 'refill' => isset($state['orders'][$id]) ? uuid() : ['error' => 'Invalid order ID']], explode(',', $body['orders']))
            : (isset($state['orders'][$body['order']]) ? ['refill' => is_numeric($body['order']) ? 1207459386 : uuid()] : ['error' => 'Invalid order ID']));
    case 'refill_status':
        send(200, isset($body['refills'])
            ? array_map(fn (string $id) => ['refill' => $id, 'status' => 'Pending'], explode(',', $body['refills']))
            : ['status' => 'Rejected', 'reason' => 'Count is below the initial count']);
    default:
        send(200, ['error' => 'Invalid action']);
}

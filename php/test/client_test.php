<?php
/** Tests against a local stand-in for POST /api/v2. Run: php test/client_test.php */
declare(strict_types=1);

use ViaHype\{UncertainOrderError, ViaHypeClient, ViaHypeError};

error_reporting(E_ALL);
set_error_handler(fn (int $level, string $message, string $file, int $line) => error_reporting() & $level // 0 for @-silenced calls
    ? throw new ErrorException($message, 0, $level, $file, $line)
    : true);
require_once __DIR__ . '/../ViaHype.php';
require_once __DIR__ . '/../export_catalog.php';

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new Exception('expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

/** Runs $call, which must throw exactly $class, and returns the exception. */
function thrown(string $class, callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        same($class, $e::class);
        return $e;
    }
    throw new Exception("expected $class, nothing was thrown");
}

$stateFile = tempnam(sys_get_temp_dir(), 'viahype');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$server = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/fake_api.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['FAKE_API_STATE' => $stateFile, 'PHP_CLI_SERVER_WORKERS' => '4'] + getenv());
register_shutdown_function(function () use (&$server, $stateFile): void {
    proc_terminate($server);
    @unlink($stateFile);
});
for ($i = 0; $i < 100 && !@stream_socket_client("tcp://$address"); $i++) {
    usleep(50_000);
}

$base = "http://$address";
$client = new ViaHypeClient('vh_test', $base, 1.0);
$profile = 'https://www.instagram.com/example';
$state = fn (): array => json_decode(file_get_contents($stateFile), true);
$reset = fn () => file_put_contents($stateFile, '');

$tests = [
    'requires a key' => function () {
        putenv('VIA_HYPE_API_KEY');
        same(true, str_contains(thrown(InvalidArgumentException::class, fn () => new ViaHypeClient())->getMessage(), 'Missing API key'));
    },
    'key and action go in the JSON body' => function () use ($client, $state) {
        same(['balance' => '10.00', 'currency' => 'USD'], $client->balance());
        same([['path' => '/api/v2', 'content_type' => 'application/json', 'body' => ['key' => 'vh_test', 'action' => 'balance']]], $state()['requests']);
    },
    'services, add and status' => function () use ($client, $profile, $state) {
        same(101, $client->services()[0]['service']);
        same('Pending', $client->status($client->add(101, $profile, 100))['status']);
        same(false, array_key_exists('reference', $state()['requests'][1]['body']));
    },
    'comments are sent one per line' => function () use ($client, $profile, $state) {
        $client->add(101, $profile, 10, ['Nice', 'Great']);
        same("Nice\nGreat", $state()['requests'][0]['body']['comments']);
    },
    'business error on HTTP 200' => function () use ($client, $profile) {
        $e = thrown(ViaHypeError::class, fn () => $client->add(101, $profile, 1));
        same(['Invalid link, quantity or comments', 200, null], [$e->getMessage(), $e->httpStatus, $e->retryAfter]);
    },
    'HTTP 401 and 429' => function () use ($base) {
        $e = thrown(ViaHypeError::class, fn () => (new ViaHypeClient('vh_wrong', $base))->balance());
        same(['Invalid API key', 401], [$e->getMessage(), $e->httpStatus]);
        $e = thrown(ViaHypeError::class, fn () => (new ViaHypeClient('vh_limited', $base))->services());
        same([429, 45], [$e->httpStatus, $e->retryAfter]);
    },
    'uncertain add, solved by repeating the reference' => function () use ($client, $profile, $state) {
        foreach (['slow', 'flaky', 'gateway'] as $case) {
            thrown(UncertainOrderError::class, fn () => $client->add(101, "$profile-$case", 100, reference: "sale-$case"));
        }
        same(3, count($state()['orders']));
        same($state()['references']['sale-slow']['order'], $client->add(101, "$profile-slow", 100, reference: 'sale-slow'));
        same(3, count($state()['orders']));
    },
    'only add is uncertain' => function () {
        thrown(ViaHypeError::class, fn () => (new ViaHypeClient('vh_test', 'http://127.0.0.1:9', 0.5))->balance());
        thrown(UncertainOrderError::class, fn () => (new ViaHypeClient('vh_test', 'http://127.0.0.1:9', 0.5))->add(101, 'x', 100));
    },
    'references are validated before the request' => function () use ($client, $profile, $state) {
        foreach (['', 'with space', "line\n", str_repeat('a', 101)] as $reference) {
            thrown(InvalidArgumentException::class, fn () => $client->add(101, $profile, 100, reference: $reference));
        }
        $client->add(101, $profile, 100, reference: 'sale-1');
        same(1, count($state()['requests']));
        $e = thrown(ViaHypeError::class, fn () => $client->add(101, $profile, 200, reference: 'sale-1'));
        same('Reference already used for a different order', $e->getMessage());
    },
    'batches of at most 100' => function () use ($client, $profile, $state, $reset) {
        $known = $client->add(101, $profile, 100);
        $ids = [$known, ...array_map(fn (int $i) => sprintf('00000000-0000-4000-8000-%012d', $i), range(1, 249))];
        $result = $client->statuses($ids);
        same([100, 100, 50], array_map(fn (array $r) => count(explode(',', $r['body']['orders'])), array_slice($state()['requests'], 1)));
        same(250, count($result));
        same('Pending', $result[$known]['status']);
        same(['error' => 'Invalid order ID'], $result[$ids[1]]);
        $refills = $client->refills(array_slice($ids, 0, 120));
        same(120, count($refills));
        same(true, is_string($refills[0]['refill']));
        same(['error' => 'Invalid order ID'], $refills[1]['refill']);
        same(2, count($client->refillStatuses(['a', 'b'])));
        thrown(InvalidArgumentException::class, fn () => $client->statuses([]));
    },
    'numeric IDs are returned as strings and accepted back' => function () use ($client, $profile) {
        $order = $client->add(101, "$profile-numeric", 100, reference: 'sale-numeric');
        same(true, ctype_digit($order));
        same('Pending', $client->status($order)['status']);
        same('Pending', $client->statuses([$order])[$order]['status']);
        same('1207459386', $client->refill($order));
    },
    'refill one order' => function () use ($client, $profile) {
        same(36, strlen($client->refill($client->add(101, $profile, 100))));
        same(['status' => 'Rejected', 'reason' => 'Count is below the initial count'], $client->refillStatus('x'));
    },
    'markup rounds up to cents without float noise' => function () {
        same(['2.20', '1.85', '1.80', '0.02', '12.35'], [your_rate('2.00', '1.1'), your_rate('1.23', '1.5'), your_rate('1.80', '1'), your_rate('0.01', '1.0001'), your_rate('9.88', '1.25')]);
    },
];

$failed = 0;
foreach ($tests as $name => $test) {
    $reset();
    try {
        $test();
        echo "ok      $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAILED  $name: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n";
    }
}
echo count($tests) - $failed, ' of ', count($tests), " passed\n";
exit($failed ? 1 : 0);

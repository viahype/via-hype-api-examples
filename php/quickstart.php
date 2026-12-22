<?php
/**
 * Quickstart: balance, a filtered look at the catalog and, only when asked, one order.
 *
 *     VIA_HYPE_API_KEY=... php quickstart.php                       # read-only
 *     VIA_HYPE_API_KEY=... php quickstart.php instagram             # filter by category text
 *     VIA_HYPE_API_KEY=... php quickstart.php --order 123 https://www.instagram.com/yourprofile 100
 *
 * --order creates a real order and charges your balance.
 */
declare(strict_types=1);

use ViaHype\{UncertainOrderError, ViaHypeClient, ViaHypeError};

require_once __DIR__ . '/ViaHype.php';

$args = array_slice($argv, 1);

try {
    $client = new ViaHypeClient();
    ['balance' => $balance, 'currency' => $currency] = $client->balance();
    echo "Balance: $balance $currency\n";

    if (($args[0] ?? '') === '--order') {
        if (count($args) !== 4) {
            fwrite(STDERR, "Usage: --order <service> <link> <quantity>\n");
            exit(2);
        }
        // In your system, store the reference with the sale before calling add.
        $reference = 'quickstart-' . bin2hex(random_bytes(8));
        echo "Reference: $reference\n";
        $order = $client->add((int) $args[1], $args[2], (int) $args[3], reference: $reference);
        echo "Order created: $order\n";
        echo json_encode($client->status($order)), "\n";
        exit(0);
    }

    $text = strtolower($args[0] ?? '');
    $services = array_filter($client->services(), fn (array $s) => $text === '' || str_contains(strtolower($s['category']), $text));
    echo count($services), ' services', $text === '' ? '' : " matching \"$text\"", ":\n";
    foreach (array_slice($services, 0, 15) as $s) {
        $refill = $s['refill_lifetime'] ? 'lifetime refill' : ($s['refill_days'] ? "{$s['refill_days']}-day refill" : 'no refill');
        echo "  #{$s['service']}  {$s['name']}  ·  {$s['rate']} $currency/1000  ·  {$s['min']}-{$s['max']}  ·  $refill\n";
    }
} catch (UncertainOrderError $e) {
    fwrite(STDERR, "The order may have been created: {$e->getMessage()}. Check your dashboard, or repeat add with the same reference.\n");
    exit(1);
} catch (ViaHypeError $e) {
    fwrite(STDERR, ($e->retryAfter ? "Rate limited: wait {$e->retryAfter} seconds." : $e->getMessage()) . "\n");
    exit(1);
}

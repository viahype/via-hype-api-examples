<?php
/**
 * Exports the current catalog to CSV with your own selling price per 1,000.
 *
 *     VIA_HYPE_API_KEY=... php export_catalog.php --markup 1.5 > catalog.csv
 *
 * The markup multiplies the reference `rate`. The amount actually charged by `add` is
 * calculated for each quantity and can differ slightly from rate × quantity / 1000.
 */
declare(strict_types=1);

require_once __DIR__ . '/ViaHype.php';

/** Integer math only, rounded up to cents: float multiplication would add a cent to some prices. */
function your_rate(string $rate, string $markup): string
{
    [$whole, $decimals] = explode('.', $markup) + [1 => ''];
    [$units, $cents] = explode('.', $rate) + [1 => '00'];
    $scale = 10 ** strlen($decimals);
    $product = (int) ($units . $cents) * (int) ($whole . $decimals);
    $total = intdiv($product + $scale - 1, $scale);
    return sprintf('%d.%02d', intdiv($total, 100), $total % 100);
}

if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return; // loaded by the tests
}

$markup = getopt('', ['markup:'])['markup'] ?? '1';
if (!is_string($markup) || !preg_match('/^[1-9]\d{0,3}(\.\d{1,4})?$/', $markup)) {
    fwrite(STDERR, "--markup must be a number >= 1 with up to 4 decimals\n");
    exit(2);
}

try {
    $client = new ViaHype\ViaHypeClient();
    $currency = $client->balance()['currency'];
    $services = $client->services();
} catch (ViaHype\ViaHypeError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
$row = fn (array $fields) => fputcsv(STDOUT, $fields, ',', '"', '');
$row(['service', 'category', 'name', 'type', 'min', 'max', 'rate', 'your_rate', 'currency', 'refill_days', 'refill_lifetime', 'quality']);
foreach ($services as $s) {
    $row([$s['service'], $s['category'], $s['name'], $s['type'], $s['min'], $s['max'], $s['rate'],
        your_rate($s['rate'], $markup), $currency, $s['refill_days'], $s['refill_lifetime'] ? 'true' : 'false', $s['quality']]);
}

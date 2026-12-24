# Via Hype SMM Reseller API v2: Node.js, Python, PHP and WooCommerce examples

Small, dependency-free clients and examples for the [Via Hype](https://viahype.store) SMM panel Reseller API v2, in **Node.js**, **Python** and **PHP**, plus a [WooCommerce plugin](woocommerce/README.md) and a Postman collection.

The API follows the common SMM panel v2 conventions: one `POST /api/v2` endpoint, with `key` and `action` in the body. These clients add what integrations usually get wrong: errors returned with HTTP 200, rate limits, batches above 100 IDs, and orders whose outcome is unknown after a timeout.

- Documentation: [viahype.store/developers](https://viahype.store/developers) ([Português](https://viahype.store/pt/desenvolvedores), [Español](https://viahype.store/es/desarrolladores))
- OpenAPI 3.1 spec: [viahype.store/openapi.json](https://viahype.store/openapi.json)
- Reseller program and access: [viahype.store/reseller](https://viahype.store/reseller)

## Before you start

API keys are available to approved resellers only:

1. Create an account and request reseller access in the dashboard.
2. After approval, create a key in the API dashboard. The full key is shown once.
3. Keep the key on your server, in the `VIA_HYPE_API_KEY` environment variable. Never put it in browser JavaScript or in an app your customers can download.

## Node.js (20 or later)

Copy [`node/viahype.mjs`](node/viahype.mjs) into your project. It has no dependencies.

```js
import { ViaHypeClient, UncertainOrderError } from "./viahype.mjs";

const client = new ViaHypeClient(); // reads VIA_HYPE_API_KEY

const { balance, currency } = await client.balance();
const services = await client.services();

const order = await client.add({ service: 101, link: "https://www.instagram.com/yourprofile", quantity: 100 });
console.log(await client.status(order));
```

Examples:

```bash
cd node
VIA_HYPE_API_KEY=... node quickstart.mjs instagram
VIA_HYPE_API_KEY=... node export-catalog.mjs --markup 1.5 > catalog.csv
```

## Python (3.11 or later)

Copy [`python/viahype.py`](python/viahype.py) into your project. It uses the standard library only.

```python
from viahype import ViaHypeClient, UncertainOrderError

client = ViaHypeClient()  # reads VIA_HYPE_API_KEY

account = client.balance()
services = client.services()

order = client.add(service=101, link="https://www.instagram.com/yourprofile", quantity=100)
print(client.status(order))
```

Examples:

```bash
cd python
VIA_HYPE_API_KEY=... python3 quickstart.py instagram
VIA_HYPE_API_KEY=... python3 export_catalog.py --markup 1.5 > catalog.csv
```

`quickstart` only reads (balance and catalog) unless you pass `--order <service> <link> <quantity>`, which creates a real order and charges your balance.

## PHP (8.1 or later)

Install it with [Composer](https://getcomposer.org):

```bash
composer require viahype/smm-panel-api
```

Or copy [`php/ViaHype.php`](php/ViaHype.php) into your project and load it with `require_once 'ViaHype.php';`. Either way, it needs only the cURL extension.

```php
use ViaHype\{UncertainOrderError, ViaHypeClient};

require_once __DIR__ . '/vendor/autoload.php';

$client = new ViaHypeClient(); // reads VIA_HYPE_API_KEY

$account = $client->balance();
$services = $client->services();

$order = $client->add(101, 'https://www.instagram.com/yourprofile', 100, reference: 'sale-1042');
print_r($client->status($order));
```

`reference` is your own ID for the order. Save it before calling `add`: repeating the same call with the same reference returns the same order without a new charge. It is unique per API key and accepts 1 to 100 characters (`A-Z a-z 0-9 . _ : -`).

Examples:

```bash
cd php
VIA_HYPE_API_KEY=... php quickstart.php instagram
VIA_HYPE_API_KEY=... php export_catalog.php --markup 1.5 > catalog.csv
```

## WooCommerce

[`woocommerce/via-hype-orders`](woocommerce/via-hype-orders) is a small WordPress plugin built on the PHP client. It asks the customer for the link, sends each paid item to the API and updates the delivery status in the store. Follow the [WooCommerce guide](woocommerce/README.md) to install it and create your first product.

## Postman

Import [`postman/via-hype-reseller-api.postman_collection.json`](postman/via-hype-reseller-api.postman_collection.json) (Postman collection v2.1). It has one request per action, including the batch forms, with example responses and error cases.

Put your key in a Postman environment variable named `key` (type *secret*), not in the collection, and never share an exported environment that contains it. After `add` and `refill`, the collection stores the returned IDs in `order_id` and `refill_id`. The `add` requests create real orders and charge your balance.

## Methods

| Node.js | Python | PHP | Action | Returns |
|---|---|---|---|---|
| `services()` | `services()` | `services()` | `services` | Current catalog in the account currency |
| `balance()` | `balance()` | `balance()` | `balance` | `{ balance, currency }` |
| `add({ service, link, quantity, comments? })` | `add(service, link, quantity, comments=None)` | `add($service, $link, $quantity, $comments?, $reference?)` | `add` | Order ID |
| `status(order)` | `status(order)` | `status($order)` | `status` | `{ charge, start_count, status, remains, currency }` |
| `statuses(orders)` | `statuses(orders)` | `statuses($orders)` | `status` with `orders` | Map of order ID to status or `{ error }` |
| `refill(order)` | `refill(order)` | `refill($order)` | `refill` | Refill ID |
| `refills(orders)` | `refills(orders)` | `refills($orders)` | `refill` with `orders` | `[{ order, refill }]` |
| `refillStatus(refill)` | `refill_status(refill)` | `refillStatus($refill)` | `refill_status` | `{ status, reason }` |
| `refillStatuses(refills)` | `refill_statuses(refills)` | `refillStatuses($refills)` | `refill_status` with `refills` | `[{ refill, status, reason? }]` |

The batch methods accept any number of IDs and send them 100 per request, one request after another. Per-item errors stay in the result instead of failing the whole batch.

Cancellation and drip-feed (`runs`, `interval`) are not available through the API.

## Errors

All clients raise `ViaHypeError` for errors returned by the API or by the connection, with:

- `httpStatus` (`http_status` in Python): `401` for an invalid, revoked or blocked key, `429` for a rate or order limit, and `200` for business errors such as `Insufficient balance` or `Invalid service`. The API returns those with HTTP 200, so checking the status code alone is not enough.
- `retryAfter` (`retry_after` in Python): seconds to wait after a `429` (the API sends `Retry-After: 60`).

`UncertainOrderError` is a subclass raised only by `add`, when the request timed out, the connection dropped, the server failed (HTTP 5xx) or the API answered `Service temporarily unavailable`. **The order may already exist.** Check your dashboard or the status of recent orders before calling `add` again. In PHP, if you sent a `reference`, you can instead repeat the same call with the same reference. No client retries `add` on its own.

## Limits

Default limits (the per-key limits can be adjusted per reseller):

- 120 requests per minute per key;
- 20 `add` attempts per minute per key;
- 30 orders per rolling 10 minutes per account, website and API combined;
- 100 IDs per `status`, `refill` or `refill_status` request;
- 64 KiB per request body.

## Prices

`rate` is a reference price per 1,000 units in the account currency (USD or BRL), rounded up to cents. `add` calculates the charge for the exact quantity, rounded up to cents with a one-cent minimum. The result can differ slightly from `rate × quantity / 1000`. Never call `add` just to check a price: it creates the order and charges your balance.

## Tests

The tests run against a local stand-in for the API, so they need no key and create no orders.

```bash
cd node && node --test test/*.test.mjs
cd python && python3 -m unittest -v
cd php && php test/client_test.php
```

To try your own integration against a mock server, set `VIA_HYPE_BASE_URL` (for example `http://127.0.0.1:8080`). Without it, the clients call `https://viahype.store`.

## Support

Questions about the API or your reseller account: [hello@viahype.store](mailto:hello@viahype.store).

## License

[MIT](LICENSE)

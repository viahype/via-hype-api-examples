# Connect WooCommerce to the Via Hype Reseller API

`via-hype-orders` is a small WordPress plugin that sells Via Hype services in your WooCommerce store:

1. The customer picks a product and enters the public link to their profile or post.
2. When the order is paid, the plugin sends it to the [Reseller API v2](https://viahype.store/developers) in the background.
3. Every 15 minutes it updates the delivery status, which the customer sees in their order.
4. When everything in the order is delivered, the WooCommerce order is marked as completed.

You keep your own brand, prices and payment methods.

## Requirements

- WordPress 6.5 or later with WooCommerce, on PHP 8.1 or later with the cURL extension.
- An approved [Via Hype reseller account](https://viahype.store/reseller), an API key and a prepaid balance.

Tested with WordPress 7.2, WooCommerce 11.4 and PHP 8.3, with both WooCommerce order storage modes.

## 1. Install the plugin

1. Download this repository (**Code > Download ZIP**) and extract it.
2. Compress the `woocommerce/via-hype-orders` folder into its own ZIP file. It must contain `via-hype-orders.php` and `ViaHype.php`.
3. In WordPress, open **Plugins > Add New > Upload Plugin**, choose that ZIP file and activate it.

If your store is not in English, change `LINK_LABEL` and `STATUS_LABEL` at the top of `via-hype-orders.php` **before the first sale**. Customers see these two labels, and the plugin also uses them to store the values.

## 2. Add your API key

In `wp-config.php`, above the line that says "That's all, stop editing!":

```php
define( 'VIA_HYPE_API_KEY', 'your key' );
```

The key stays on your server. Do not paste it into a page, a theme option or browser JavaScript.

## 3. Choose the services and set your prices

Export the current catalog with your markup, using any of the clients in this repository:

```bash
cd php
VIA_HYPE_API_KEY=... php export_catalog.php --markup 1.5 > catalog.csv
```

For each service you want to sell, note the `service` ID, `min`, `max` and `your_rate` (your price per 1,000). The rate is in the currency of your Via Hype account. Prices can change, so export the catalog again from time to time and review your products.

The plugin supports services of type `Default`. `Custom Comments` services need one text per comment, which this example does not collect.

## 4. Create a product

**One pack:** create a *Simple product*, tick **Virtual** and fill in, on the **General** tab:

| Field | Example |
|---|---|
| Regular price | your price for the pack |
| Via Hype service ID | the `service` value from the catalog |
| Via Hype units per item | `1000` for a pack of 1,000 followers |

**Several packs of the same service:** create a *Variable product*, enter the service ID on the product, then set **Via Hype units per item** and the price on each variation.

The quantity sent is *units per item × items bought*, and it must stay between the service's `min` and `max`. To always sell one pack at a time, tick **Sold individually** on the **Inventory** tab.

Tell the customer in the product description which link to use: the profile for followers, the post or video for likes and views. The account or post must be public.

## 5. Place a test order

Buy the smallest pack in your own store and pay for it. **This creates a real order and charges your Via Hype balance.** Within a minute or two, the order in **WooCommerce > Orders** shows a private note with the Via Hype order ID, and the item shows its delivery status.

If nothing happens, open **WooCommerce > Status > Scheduled Actions** and look for `via_hype_send_item`. These actions depend on WP-Cron, which only runs when someone visits the site. On a store with few visits, ask your host for a [real cron job](https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/).

## What happens in each case

| Situation | What the plugin does | What you do |
|---|---|---|
| Order not paid, or cash on delivery not yet completed | Sends nothing | Nothing |
| Timeout, temporary failure or rate limit | Tries again every 10 minutes, up to 12 attempts, always with the same `reference`, so the order is not charged twice | Nothing, unless you get an email |
| Insufficient balance | Adds a private note and emails the store admin | Top up, then use the order action **Send unsent items to Via Hype** |
| Wrong link | Same note and email | Set the order to **On hold**, correct the link in the item, then set it back to **Processing** |
| Service unavailable or price changed | Same note and email | Update the product with a current service ID or price, then use the same order action |
| Partial or canceled delivery | Note and email with the quantity not delivered. The undelivered amount returns to your Via Hype balance | Decide what to refund to your customer. The plugin never refunds anyone |
| Item refunded before it was sent | Sends nothing | Nothing |

Orders that also contain other products are not completed automatically.

## Good to know

- **Personal data:** only the service ID, link, quantity and a random reference are sent. Your customer's name, email, phone number and address never leave your store.
- **Your brand:** customers see only the link and the delivery status. Notes that mention Via Hype are private.
- **Copies of your store:** remove `VIA_HYPE_API_KEY` from staging and test copies, so they cannot place real orders.
- **Changing the key:** a reference is unique per key. Before replacing the key, wait until no `via_hype_send_item` action is pending.
- **Limits:** by default, 20 `add` attempts per minute per key and 30 orders per rolling 10 minutes per account. Above that, items wait and are sent later.
- **Refills:** request them with the `refill` method of the clients, for services that offer refills.
- **Rules:** the [Reseller terms](https://viahype.store/reseller-terms) apply to your store and your customers.

## Test without real orders

The repository includes a local stand-in for the API. Start it with:

```bash
cd php
FAKE_API_STATE=/tmp/fake-api.json php -S 127.0.0.1:8080 test/fake_api.php
```

Then, in the `wp-config.php` of a test store on the same machine, use the test key and address:

```php
define( 'VIA_HYPE_API_KEY', 'vh_test' );
define( 'VIA_HYPE_BASE_URL', 'http://127.0.0.1:8080' );
```

The stand-in has one service, with ID `101`.

## Support

Questions about the API or your reseller account: [hello@viahype.store](mailto:hello@viahype.store). The plugin is an open example under the [MIT license](../LICENSE), for you to adapt to your store.

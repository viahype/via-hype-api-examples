<?php
/**
 * Plugin Name: Via Hype Orders for WooCommerce
 * Plugin URI: https://github.com/viahype/via-hype-api-examples/tree/main/woocommerce
 * Description: Sends paid WooCommerce items to the Via Hype Reseller API v2 and keeps their delivery status up to date.
 * Version: 1.0.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * Author: Via Hype
 * Author URI: https://viahype.store/reseller
 * License: MIT
 * Text Domain: via-hype-orders
 *
 * Set the key in wp-config.php: define( 'VIA_HYPE_API_KEY', '...' );
 *
 * Product meta:    _via_hype_service (service ID), _via_hype_quantity (units per item sold, also on variations)
 * Order item meta: _via_hype_quantity (units bought), _via_hype_reference, _via_hype_attempts, _via_hype_order,
 *                  plus the two visible labels below
 * Order meta:      _via_hype_open ("yes" while a delivery is being tracked)
 */
declare(strict_types=1);

namespace ViaHype\WooCommerce;

use ViaHype\{UncertainOrderError, ViaHypeClient, ViaHypeError};

defined('ABSPATH') || exit;
require_once __DIR__ . '/ViaHype.php';

// Shown to the customer in the cart and in the order. Set them once, before the first sale:
// they are also the names under which the values are stored.
const LINK_LABEL = 'Link';
const STATUS_LABEL = 'Delivery status';

const GROUP = 'via-hype';
const RETRY_DELAY = 10 * 60; // seconds; also the length of the API's rolling order window
const MAX_ATTEMPTS = 12;
const SYNC_INTERVAL = 15 * 60;
const FINAL_STATUSES = ['Completed', 'Partial', 'Canceled'];

function client(): ?ViaHypeClient
{
    $key = defined('VIA_HYPE_API_KEY') ? VIA_HYPE_API_KEY : null;
    $baseUrl = defined('VIA_HYPE_BASE_URL') ? VIA_HYPE_BASE_URL : null; // for tests against a mock server
    // The API may take up to 60 seconds to answer add. This runs in the background, so waiting is fine.
    return $key ? new ViaHypeClient($key, $baseUrl, 65.0) : null;
}

/** Service ID of a product, or of the parent when given a variation. 0 means "not a Via Hype product". */
function service_id(\WC_Product $product): int
{
    $parent = $product->get_parent_id() ? wc_get_product($product->get_parent_id()) : null;
    return (int) ($parent ?: $product)->get_meta('_via_hype_service');
}

/** Units delivered for each item sold: the variation's own value, or the product's. */
function units(\WC_Product $product): int
{
    $parent = $product->get_parent_id() ? wc_get_product($product->get_parent_id()) : null;
    return (int) ($product->get_meta('_via_hype_quantity') ?: $parent?->get_meta('_via_hype_quantity'));
}

function posted_link(): string
{
    $link = wp_unslash($_POST['via_hype_link'] ?? ''); // phpcs:ignore WordPress.Security.NonceVerification
    return is_string($link) ? trim($link) : '';
}

function valid_link(string $link): bool
{
    return strlen($link) <= 2000 && str_starts_with($link, 'https://') && filter_var($link, FILTER_VALIDATE_URL) && sanitize_url($link) === $link;
}

/** Order items that belong to Via Hype and were not sent yet. */
function unsent_items(\WC_Order $order): array
{
    return array_filter($order->get_items(), fn ($item) => $item->get_meta('_via_hype_quantity') && !$item->get_meta('_via_hype_order'));
}

/** Private order note plus an email to the store admin: a paid item is waiting for a person. */
function needs_attention(\WC_Order $order, string $message): void
{
    $order->add_order_note($message);
    wp_mail(get_option('admin_email'), sprintf('Order #%s needs attention', $order->get_order_number()), $message . "\n\n" . $order->get_edit_order_url());
}

// ---------------------------------------------------------------- Setup

add_action('before_woocommerce_init', function (): void {
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__);
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__);
});

add_action('admin_notices', function (): void {
    if (!client() && current_user_can('manage_woocommerce')) {
        echo '<div class="notice notice-error"><p>', esc_html__('Via Hype Orders: add VIA_HYPE_API_KEY to wp-config.php. Paid items are not being sent.', 'via-hype-orders'), '</p></div>';
    }
});

add_action('action_scheduler_init', function (): void {
    if (!as_has_scheduled_action('via_hype_sync', [], GROUP)) {
        as_schedule_recurring_action(time() + SYNC_INTERVAL, SYNC_INTERVAL, 'via_hype_sync', [], GROUP);
    }
});

register_deactivation_hook(__FILE__, function (): void {
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('via_hype_sync', [], GROUP);
    }
});

// ---------------------------------------------------------------- Product fields

add_action('woocommerce_product_options_general_product_data', function (): void {
    echo '<div class="options_group">';
    woocommerce_wp_text_input([
        'id' => '_via_hype_service', 'label' => __('Via Hype service ID', 'via-hype-orders'), 'type' => 'number',
        'custom_attributes' => ['min' => 1, 'step' => 1], 'desc_tip' => true,
        'description' => __('ID returned by the services action. Leave empty for products not delivered by Via Hype.', 'via-hype-orders'),
    ]);
    woocommerce_wp_text_input([
        'id' => '_via_hype_quantity', 'label' => __('Via Hype units per item', 'via-hype-orders'), 'type' => 'number',
        'custom_attributes' => ['min' => 1, 'step' => 1], 'desc_tip' => true,
        'description' => __('For example, 1000 for a pack of 1,000 followers. Variations can have their own value.', 'via-hype-orders'),
    ]);
    echo '</div>';
});

add_action('woocommerce_admin_process_product_object', function (\WC_Product $product): void {
    foreach (['_via_hype_service', '_via_hype_quantity'] as $key) {
        $value = absint($_POST[$key] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification -- checked by WooCommerce
        $value ? $product->update_meta_data($key, $value) : $product->delete_meta_data($key);
    }
});

add_action('woocommerce_variation_options_pricing', function (int $index, array $data, \WP_Post $variation): void {
    woocommerce_wp_text_input([
        'id' => "via_hype_quantity_$index", 'name' => "via_hype_quantity[$index]", 'type' => 'number',
        'label' => __('Via Hype units per item', 'via-hype-orders'), 'wrapper_class' => 'form-row form-row-full',
        'custom_attributes' => ['min' => 1, 'step' => 1], 'value' => get_post_meta($variation->ID, '_via_hype_quantity', true),
    ]);
}, 10, 3);

add_action('woocommerce_admin_process_variation_object', function (\WC_Product_Variation $variation, int $index): void {
    $value = absint($_POST['via_hype_quantity'][$index] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification -- checked by WooCommerce
    $value ? $variation->update_meta_data('_via_hype_quantity', $value) : $variation->delete_meta_data('_via_hype_quantity');
}, 10, 2);

// ---------------------------------------------------------------- Link: product page, cart and order

add_action('woocommerce_before_add_to_cart_button', function (): void {
    global $product;
    if (service_id($product)) {
        printf(
            '<p class="via-hype-link"><label for="via_hype_link">%s</label><br><input type="url" id="via_hype_link" name="via_hype_link" value="%s" placeholder="https://" pattern="https://.*" maxlength="2000" class="input-text" style="width:100%%" required></p>',
            esc_html__('Public link to your profile or post', 'via-hype-orders'),
            esc_attr(posted_link())
        );
    }
});

// Without a link, the shop page's quick "Add to cart" button leads to the product page instead.
add_filter('woocommerce_product_supports', fn ($supports, $feature, $product) => $feature === 'ajax_add_to_cart' && service_id($product) ? false : $supports, 10, 3);
add_filter('woocommerce_product_add_to_cart_url', fn ($url, $product) => service_id($product) ? $product->get_permalink() : $url, 10, 2);

add_filter('woocommerce_add_to_cart_validation', function ($passed, $productId, $quantity, $variationId = 0, $variations = [], $cartItem = []) {
    $product = wc_get_product($variationId ?: $productId);
    if ($product && service_id($product) && !valid_link($cartItem['via_hype_link'] ?? posted_link())) {
        wc_add_notice(__('Enter the full public link, starting with https://', 'via-hype-orders'), 'error');
        return false;
    }
    return $passed;
}, 10, 6);

add_filter('woocommerce_add_cart_item_data', function ($data, $productId) {
    $product = wc_get_product($productId);
    // The link is part of the cart item, so two links of the same product stay on separate lines.
    return $product && service_id($product) && valid_link(posted_link()) ? $data + ['via_hype_link' => posted_link()] : $data;
}, 10, 2);

// "Order again" keeps the link of the original order.
add_filter('woocommerce_order_again_cart_item_data', fn ($data, $item) => $item->get_meta('_via_hype_quantity') ? $data + ['via_hype_link' => $item->get_meta(LINK_LABEL)] : $data, 10, 2);

add_filter('woocommerce_get_item_data', fn ($rows, $cartItem) => isset($cartItem['via_hype_link']) ? [...$rows, ['key' => LINK_LABEL, 'value' => $cartItem['via_hype_link']]] : $rows, 10, 2);

add_action('woocommerce_checkout_create_order_line_item', function (\WC_Order_Item_Product $item, $key, $cartItem): void {
    if (service_id($cartItem['data'])) {
        // Stored at purchase time: later edits to the product must not change what this customer bought.
        $item->add_meta_data('_via_hype_quantity', max(1, units($cartItem['data'])) * $item->get_quantity(), true);
        $item->add_meta_data(LINK_LABEL, $cartItem['via_hype_link'] ?? '', true);
    }
}, 10, 3);

// ---------------------------------------------------------------- Sending paid items

/** Queues every unsent item of a paid order. Safe to call more than once. */
function queue_order(int $orderId): void
{
    $order = wc_get_order($orderId);
    // date_paid stays empty for cash on delivery, so unpaid orders are never sent.
    if (!$order || !$order->get_date_paid()) {
        return;
    }
    foreach (unsent_items($order) as $item) {
        $args = [$orderId, $item->get_id()];
        if (!as_has_scheduled_action('via_hype_send_item', $args, GROUP)) {
            $item->update_meta_data('_via_hype_attempts', 0);
            $item->save();
            as_enqueue_async_action('via_hype_send_item', $args, GROUP);
        }
    }
}
add_action('woocommerce_order_status_processing', __NAMESPACE__ . '\queue_order');
add_action('woocommerce_order_status_completed', __NAMESPACE__ . '\queue_order');

// Order screen > Order actions > "Send unsent items to Via Hype", for use after fixing a problem.
add_filter('woocommerce_order_actions', fn ($actions, $order = null) => $order instanceof \WC_Order && $order->get_date_paid() && unsent_items($order)
    ? $actions + ['via_hype_send' => __('Send unsent items to Via Hype', 'via-hype-orders')] : $actions, 10, 2);
add_action('woocommerce_order_action_via_hype_send', fn (\WC_Order $order) => queue_order($order->get_id()));

add_action('via_hype_send_item', function (int $orderId, int $itemId): void {
    $order = wc_get_order($orderId);
    $item = $order ? $order->get_item($itemId) : null;
    if (!$item || $item->get_meta('_via_hype_order') || !$order->has_status(['processing', 'completed']) || $order->get_qty_refunded_for_item($itemId)) {
        return; // already sent, canceled or refunded in the meantime
    }
    $product = $item->get_product();
    $service = $product ? service_id($product) : 0;
    $client = client();
    if (!$client || !$service) {
        $problem = $client ? 'the product has no Via Hype service ID' : 'VIA_HYPE_API_KEY is missing in wp-config.php';
        needs_attention($order, sprintf('"%s" was not sent to Via Hype: %s.', $item->get_name(), $problem));
        return;
    }

    // Saved before the request: if the answer is lost, repeating the same reference returns the
    // same order instead of creating and charging another one.
    if (!$item->get_meta('_via_hype_reference')) {
        $item->update_meta_data('_via_hype_reference', 'wc-' . wp_generate_uuid4());
        $item->save();
    }

    try {
        $viaHypeOrder = $client->add(
            $service,
            (string) $item->get_meta(LINK_LABEL),
            (int) $item->get_meta('_via_hype_quantity'),
            reference: $item->get_meta('_via_hype_reference')
        );
    } catch (ViaHypeError $e) {
        $attempts = (int) $item->get_meta('_via_hype_attempts') + 1;
        $item->update_meta_data('_via_hype_attempts', $attempts);
        $item->save();
        if ($attempts < MAX_ATTEMPTS && ($e instanceof UncertainOrderError || $e->httpStatus === 429)) {
            as_schedule_single_action(time() + RETRY_DELAY, 'via_hype_send_item', [$orderId, $itemId], GROUP);
            return;
        }
        needs_attention($order, sprintf('"%s" was not confirmed by Via Hype: %s. Fix the cause, then use the order action "Send unsent items to Via Hype".', $item->get_name(), $e->getMessage()));
        return;
    }

    $item->update_meta_data('_via_hype_order', $viaHypeOrder);
    $item->update_meta_data(STATUS_LABEL, 'Pending');
    $item->save();
    $order->update_meta_data('_via_hype_open', 'yes');
    $order->save();
    $order->add_order_note(sprintf('"%s" sent to Via Hype: order %s.', $item->get_name(), $viaHypeOrder));
}, 10, 2);

// ---------------------------------------------------------------- Tracking deliveries

add_action('via_hype_sync', function (): void {
    $client = client();
    $orders = $client ? wc_get_orders(['limit' => -1, 'meta_key' => '_via_hype_open', 'meta_value' => 'yes']) : [];
    $open = []; // Via Hype order ID => order item
    foreach ($orders as $order) {
        foreach ($order->get_items() as $item) {
            if ($item->get_meta('_via_hype_order') && !in_array($item->get_meta(STATUS_LABEL), FINAL_STATUSES, true)) {
                $open[$item->get_meta('_via_hype_order')] = $item;
            }
        }
    }
    try {
        $statuses = $open ? $client->statuses(array_keys($open)) : [];
    } catch (ViaHypeError $e) {
        wc_get_logger()->warning('Status update failed: ' . $e->getMessage(), ['source' => 'via-hype-orders']);
        return; // the next run tries again
    }
    foreach ($statuses as $id => $result) {
        if (isset($result['status']) && $result['status'] !== $open[$id]->get_meta(STATUS_LABEL)) {
            $open[$id]->update_meta_data(STATUS_LABEL, $result['status']);
            $open[$id]->save();
        }
    }
    foreach ($orders as $order) {
        finish_order(wc_get_order($order->get_id()), $statuses);
    }
});

/** Reports partial and canceled deliveries, and closes the order when there is nothing left to track. */
function finish_order(\WC_Order $order, array $statuses): void
{
    $states = [];
    foreach ($order->get_items() as $item) {
        $state = $states[] = $item->get_meta('_via_hype_order') ? $item->get_meta(STATUS_LABEL) : null;
        $result = $statuses[$item->get_meta('_via_hype_order')] ?? null;
        if ($result && in_array($state, ['Partial', 'Canceled'], true)) {
            needs_attention($order, sprintf(
                '"%s": Via Hype order %s ended as %s, with %d not delivered. The undelivered amount went back to your Via Hype balance; decide what to refund to the customer.',
                $item->get_name(), $item->get_meta('_via_hype_order'), $state, $result['remains']
            ));
        }
    }
    if (array_filter($states, fn ($state) => $state !== null && !in_array($state, FINAL_STATUSES, true))) {
        return; // still delivering
    }
    $order->delete_meta_data('_via_hype_open');
    $order->save();
    if ($order->has_status('processing') && array_unique($states) === ['Completed']) {
        $order->update_status('completed', 'All items delivered by Via Hype.');
    }
}

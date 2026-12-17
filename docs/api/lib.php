<?php
// Shared code for the store's Stripe endpoints. Defines functions only; requesting it directly outputs nothing.
declare(strict_types=1);

const SITE_URL = 'https://4ambertechel.com';
const ORDER_CODE_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

// Secrets live outside public_html (domains/4ambertechel.com/stripe-config.php), never in the repo:
//   <?php return ['secret_key' => 'rk_live_...'];
function config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $path = getenv('STORE_CONFIG') ?: dirname(__DIR__, 2) . '/stripe-config.php';
        $cfg = is_file($path) ? require $path : [];
        if (empty($cfg['secret_key'])) {
            error_log("store: missing secret_key in $path");
            fail(500, 'Checkout is not set up yet. Please try again later.');
        }
    }
    return $cfg;
}

function fail(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['error' => $message]);
    exit;
}

// Prices and shipping are read from the store page itself, so what the page shows and what Stripe charges can't disagree.
function load_store(?string $html = null): array
{
    $html ??= (string) @file_get_contents(dirname(__DIR__) . '/order/index.html');
    if (!preg_match('/const PRODUCTS = (\[.*?\]);\s*$/m', $html, $p)
        || !preg_match('/const SHIPPING_ZONES = \{(.*?)\};/s', $html, $z)
        || !preg_match('/const SHIPPING_RATES = \{(.*?)\};/s', $html, $r)) {
        throw new RuntimeException('store data not found in order/index.html');
    }
    $products = json_decode($p[1], true, 16, JSON_THROW_ON_ERROR);
    preg_match_all('/([A-Z]{2}):\s*(\d+)/', $z[1], $zm, PREG_SET_ORDER);
    preg_match_all('/(\d+):\s*([\d.]+)/', $r[1], $rm, PREG_SET_ORDER);
    $zones = [];
    foreach ($zm as [, $state, $zone]) $zones[$state] = (int) $zone;
    $rates = [];
    foreach ($rm as [, $zone, $rate]) $rates[(int) $zone] = (float) $rate;
    if (!$products || count($zones) < 50 || !$rates) {
        throw new RuntimeException('store data in order/index.html is incomplete');
    }
    return ['products' => $products, 'zones' => $zones, 'rates' => $rates];
}

function title_case(string $s): string
{
    // Same as the page's titleCase(): uppercase the first letter of each word.
    return preg_replace_callback('/\b[a-z]/', fn($m) => strtoupper($m[0]), $s);
}

function shipping_cents(array $store, string $state): int
{
    // Whole dollars, rounded up, as on the page (Math.ceil).
    return (int) ceil($store['rates'][$store['zones'][$state]]) * 100;
}

function new_order_code(): string
{
    $code = 'AT';
    for ($i = 0; $i < 6; $i++) $code .= ORDER_CODE_CHARS[random_int(0, strlen(ORDER_CODE_CHARS) - 1)];
    return $code;
}

// ---- Printify (clothing). Token: 'printify_token' in the config file; products come live from her Pop-Up store.
const PRINTIFY_SHOP_ID = 26496134;  // "Amber Techel Merch" (Pop-Up store)
const PRINTIFY_CACHE_SECONDS = 300;

function printify_request(string $method, string $path, ?array $body = null): array
{
    $cfg = config();
    $url = 'https://api.printify.com' . $path;
    $payload = $body === null ? '' : json_encode($body);
    if (isset($cfg['transport'])) {
        [$status, $raw] = ($cfg['transport'])($method, $url, $payload);
    } else {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . ($cfg['printify_token'] ?? ''), 'Content-Type: application/json', 'User-Agent: 4ambertechel-store'],
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    }
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($data)) {
        throw new RuntimeException("Printify $method $path failed ($status) " . substr((string) $raw, 0, 300));
    }
    return $data;
}

// Published products (visible, with a store listing) with only their enabled, in-stock variants. Cached for 5 minutes; on a Printify outage the last good copy is used.
function printify_products(): array
{
    if (empty(config()['printify_token'])) return [];
    $file = getenv('STORE_PRINTIFY_CACHE') ?: dirname(__DIR__, 2) . '/printify-cache.json';
    $cached = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (is_array($cached) && time() - ($cached['at'] ?? 0) < PRINTIFY_CACHE_SECONDS) return $cached['products'];
    try {
        $out = [];
        for ($page = 1, $last = 1; $page <= $last && $page <= 20; $page++) {
            $r = printify_request('GET', '/v1/shops/' . PRINTIFY_SHOP_ID . "/products.json?limit=50&page=$page");
            $last = (int) ($r['last_page'] ?? 1);
            foreach ($r['data'] ?? [] as $p) {
                // Only products published to the store: API-created drafts are 'visible' too, but have no 'external' listing yet.
                if (empty($p['visible']) || empty($p['external'])) continue;
                // Option values (e.g. color, size) ranked in Printify's own list order: White, Black... / XS, S, M...
                $rank = $valTitle = [];
                foreach ($p['options'] ?? [] as $oi => $o) {
                    foreach ($o['values'] ?? [] as $vi => $val) {
                        $rank[$val['id']] = [$oi, $vi];
                        $valTitle[$val['id']] = (string) $val['title'];
                    }
                }
                $variants = $keys = [];
                $used = [];  // option index => [value rank => title] for the values kept variants use
                foreach ($p['variants'] ?? [] as $v) {
                    if (empty($v['is_enabled']) || ($v['is_available'] ?? true) === false) continue;
                    $img = '';  // first default mockup showing this variant, else any mockup showing it
                    foreach ($p['images'] ?? [] as $i) {
                        if (in_array($v['id'], $i['variant_ids'] ?? [], true) && ($img === '' || !empty($i['is_default']))) {
                            $img = $i['src'];
                            if (!empty($i['is_default'])) break;
                        }
                    }
                    $opts = $key = [];
                    foreach ($v['options'] ?? [] as $valId) {
                        if (!isset($rank[$valId])) continue;
                        [$oi, $vi] = $rank[$valId];
                        $opts[$oi] = $valTitle[$valId];
                        $key[$oi] = $vi;
                        $used[$oi][$vi] = $valTitle[$valId];
                    }
                    ksort($opts);
                    ksort($key);
                    $keys[$v['id']] = array_values($key);
                    $variants[] = ['id' => (int) $v['id'], 'title' => (string) $v['title'], 'price' => (int) $v['price'], 'image' => $img, 'options' => array_values($opts)];
                }
                if (!$variants) continue;
                usort($variants, fn($a, $b) => $keys[$a['id']] <=> $keys[$b['id']]);  // color, then size
                ksort($used);
                $options = [];
                foreach ($used as $oi => $vals) {
                    ksort($vals);
                    $o = $p['options'][$oi];
                    $options[] = ['name' => ['color' => 'Color', 'size' => 'Size'][$o['type'] ?? ''] ?? (string) $o['name'], 'values' => array_values($vals)];
                }
                $desc = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '</li>'], ' ', (string) ($p['description'] ?? ''))))));
                $out[] = ['id' => (string) $p['id'], 'title' => (string) $p['title'], 'description' => $desc, 'options' => $options, 'variants' => $variants];
            }
        }
        $tmp = "$file.tmp" . getmypid();
        if (@file_put_contents($tmp, json_encode(['at' => time(), 'products' => $out])) !== false) @rename($tmp, $file);
        return $out;
    } catch (RuntimeException $e) {
        error_log('store: ' . $e->getMessage());
        return is_array($cached) ? $cached['products'] : [];
    }
}

// "PF-<product id>-<variant id>" -> [product id, variant id], or null.
function printify_code(string $code): ?array
{
    return preg_match('/^PF-([0-9a-f]{24})-(\d{1,9})$/i', $code, $m) ? [strtolower($m[1]), (int) $m[2]] : null;
}

// Printify's own standard shipping for these items, in cents.
// shortcut: quoted at a fixed Ohio address because the calculator needs a full address and its US rate was the same in every state tested (OH, AK, HI); quote per real address if that changes.
function printify_shipping_cents(array $lineItems): int
{
    $r = printify_request('POST', '/v1/shops/' . PRINTIFY_SHOP_ID . '/orders/shipping.json', [
        'line_items' => $lineItems,
        'address_to' => ['first_name' => 'Quote', 'last_name' => 'Only', 'email' => 'quote@example.com', 'phone' => '5555550100',
            'country' => 'US', 'region' => 'OH', 'city' => 'Columbus', 'address1' => '1 Main St', 'zip' => '43215'],
    ]);
    if (!isset($r['standard'])) throw new RuntimeException('Printify shipping quote had no standard rate');
    return (int) $r['standard'];
}

// Creates the Printify order for a paid checkout. It waits "on hold" in Printify until Amber approves it. Returns the Printify order id.
function printify_submit_order(string $orderCode, array $lineItems, array $ship, array $customer): string
{
    $a = $ship['address'] ?? [];
    $parts = preg_split('/\s+/', trim((string) ($ship['name'] ?? $customer['name'] ?? '')), 2);
    $r = printify_request('POST', '/v1/shops/' . PRINTIFY_SHOP_ID . '/orders.json', [
        'external_id' => $orderCode,
        'label' => $orderCode,
        'line_items' => $lineItems,
        'shipping_method' => 1,
        'send_shipping_notification' => true,
        'address_to' => [
            'first_name' => $parts[0] ?? '', 'last_name' => $parts[1] ?? '-',
            'email' => (string) ($customer['email'] ?? ''), 'phone' => (string) ($customer['phone'] ?? ''),
            'country' => (string) ($a['country'] ?? 'US'), 'region' => (string) ($a['state'] ?? ''),
            'address1' => (string) ($a['line1'] ?? ''), 'address2' => (string) ($a['line2'] ?? ''),
            'city' => (string) ($a['city'] ?? ''), 'zip' => (string) ($a['postal_code'] ?? ''),
        ],
    ]);
    if (empty($r['id'])) throw new RuntimeException('Printify order response had no id');
    return (string) $r['id'];
}

// Validates the cart and returns Stripe Checkout Session parameters. Throws InvalidArgumentException on bad input.
// $printify: printify_products(); $printifyShipping: fn(line items) => cents (a parameter so tests don't call Printify).
function build_session_params(array $in, array $store, string $base, string $orderCode, array $printify = [], ?callable $printifyShipping = null): array
{
    $state = strtoupper(trim((string) ($in['state'] ?? '')));
    if (!isset($store['zones'][$state])) throw new InvalidArgumentException('Please choose a shipping state.');
    $items = $in['items'] ?? null;
    if (!is_array($items) || !$items || count($items) > 50) throw new InvalidArgumentException('Your cart is empty.');

    $byCode = $byName = [];
    foreach ($store['products'] as $p) {
        $byCode[strtoupper($p['code'])] = $p;
        $byName[$p['name']] = $p;
    }

    foreach ($printify as $pp) {
        foreach ($pp['variants'] as $v) {
            $code = strtoupper("PF-{$pp['id']}-{$v['id']}");
            $byCode[$code] = ['code' => $code, 'name' => "{$pp['title']} - {$v['title']}", 'price' => $v['price'] / 100,
                'image_url' => $v['image'], 'printify' => ['product_id' => $pp['id'], 'variant_id' => $v['id']]];
        }
    }

    $qty = [];  // code => quantity, merging duplicate lines
    foreach ($items as $item) {
        $code = strtoupper(trim((string) ($item['code'] ?? '')));
        if (printify_code($code) && !isset($byCode[$code])) {
            throw new InvalidArgumentException('An item in your cart is sold out or no longer available. Please remove it and try again.');
        }
        $p = $byCode[$code] ?? $byName[(string) ($item['name'] ?? '')] ?? null;
        if ($p === null) throw new InvalidArgumentException('An item in your cart is no longer available. Please remove it and try again.');
        if ($p['price'] === null) throw new InvalidArgumentException(title_case($p['name']) . ' needs a quote; please use the contact page.');
        $q = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]]);
        if ($q === false) throw new InvalidArgumentException('Quantities must be between 1 and 99.');
        $qty[$p['code']] = min(99, ($qty[$p['code']] ?? 0) + $q);
    }

    $lines = $pfLines = [];
    $hasOwn = false;  // items Amber ships herself
    foreach ($qty as $code => $q) {
        $p = $byCode[strtoupper($code)];
        $product = ['name' => title_case($p['name']), 'metadata' => ['code' => $p['code']]];
        if (isset($p['printify'])) {
            $pfLines[] = $p['printify'] + ['quantity' => $q];
            if ($p['image_url'] !== '') $product['images'] = [$p['image_url']];
        } else {
            $hasOwn = true;
        }
        if (!empty($p['image'])) {
            $file = preg_replace('#^images/#', '', $p['image']);
            $product['images'] = [$base . '/order/images/' . rawurlencode($file)];
        }
        $lines[] = [
            'quantity' => $q,
            'price_data' => [
                'currency' => 'usd',
                'unit_amount' => (int) round($p['price'] * 100),
                'product_data' => $product,
            ],
        ];
    }

    // Makeup ships from Amber (zone rate); clothing ships from Printify (its own rate). Mixed carts pay both.
    $shipCents = $hasOwn ? shipping_cents($store, $state) : 0;
    if ($pfLines) $shipCents += ($printifyShipping ?? 'printify_shipping_cents')($pfLines);
    $shipName = $hasOwn && $pfLines ? "Priority Mail ($state) + clothing shipping" : ($pfLines ? 'Standard shipping (clothing)' : "Priority Mail ($state)");

    return [
        'mode' => 'payment',
        'line_items' => $lines,
        'shipping_address_collection' => ['allowed_countries' => ['US']],
        'shipping_options' => [[
            'shipping_rate_data' => [
                'type' => 'fixed_amount',
                'display_name' => $shipName,
                'fixed_amount' => ['amount' => $shipCents, 'currency' => 'usd'],
            ],
        ]],
        ...($pfLines ? ['phone_number_collection' => ['enabled' => 'true']] : []),  // Printify requires a phone number to ship
        'client_reference_id' => $orderCode,
        'metadata' => ['order_code' => $orderCode, 'quoted_state' => $state],
        'payment_intent_data' => ['metadata' => ['order_code' => $orderCode]],
        'success_url' => $base . '/order/?paid={CHECKOUT_SESSION_ID}',
        'cancel_url' => $base . '/order/',
    ];
}

// Posts a paid-order alert to Discord if 'discord_webhook' is set in the config. Never blocks the order: failures are only logged.
function notify_discord(array $o): void
{
    $cfg = config();
    $hook = (string) ($cfg['discord_webhook'] ?? '');
    if (!preg_match('#^https://(discord|discordapp)\.com/api/webhooks/\d+/[\w-]+$#', $hook)) return;

    $lines = ["🛍️ **New paid order #{$o['order']}**: \$" . number_format($o['total'], 2)];
    foreach ($o['items'] as $i) {
        $lines[] = "• {$i['name']} × {$i['quantity']}: \$" . number_format($i['amount'], 2);
    }
    $lines[] = 'Shipping: $' . number_format($o['shipping'], 2);
    $lines[] = 'Ship to:';
    foreach (array_filter(array_merge([$o['name']], explode("\n", $o['address']))) as $l) $lines[] = '> ' . $l;
    if ($o['state_mismatch'] !== '') $lines[] = "⚠️ Shipping was charged for {$o['state_mismatch']}, but the address is in a different state.";
    if (($o['printify'] ?? '') === 'created') $lines[] = "👕 Clothing sent to Printify as order {$o['order']}: **approve it in Printify** to print and ship.";
    if (($o['printify'] ?? '') === 'failed') $lines[] = "⚠️ **Clothing could NOT be sent to Printify.** Create order {$o['order']} in Printify by hand.";
    $lines[] = 'Full details are in the order email and the Stripe dashboard.';

    $payload = json_encode([
        'content' => mb_substr(implode("\n", $lines), 0, 1900),
        'allowed_mentions' => ['parse' => []],  // customer text can't trigger @everyone or pings
    ]);
    if (isset($cfg['transport'])) {
        [$status] = ($cfg['transport'])('POST', $hook, $payload);
    } else {
        $ch = curl_init($hook);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    }
    if ($status < 200 || $status >= 300) error_log("store: Discord alert for order {$o['order']} failed ($status)");
}

function stripe_request(string $method, string $path, array $params = []): array
{
    $cfg = config();
    $body = http_build_query($params);
    if (isset($cfg['transport'])) {  // tests only: a fake Stripe, fn(method, path, body) => [status, raw json]
        [$status, $raw] = ($cfg['transport'])($method, $path, $body);
        $err = '';
    } else {
        $url = 'https://api.stripe.com' . $path;
        $ch = curl_init($method === 'GET' && $body !== '' ? "$url?$body" : $url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $cfg['secret_key'], 'Stripe-Version: 2024-06-20'],
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
    }
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($data)) {
        error_log("store: Stripe $method $path failed ($status) $err " . substr((string) $raw, 0, 500));
        fail(502, 'The payment service is not responding. Please try again in a minute.');
    }
    return $data;
}

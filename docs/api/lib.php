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

// Validates the cart and returns Stripe Checkout Session parameters. Throws InvalidArgumentException on bad input.
function build_session_params(array $in, array $store, string $base, string $orderCode): array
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

    $qty = [];  // code => quantity, merging duplicate lines
    foreach ($items as $item) {
        $code = strtoupper(trim((string) ($item['code'] ?? '')));
        $p = $byCode[$code] ?? $byName[(string) ($item['name'] ?? '')] ?? null;
        if ($p === null) throw new InvalidArgumentException('An item in your cart is no longer available. Please remove it and try again.');
        if ($p['price'] === null) throw new InvalidArgumentException(title_case($p['name']) . ' needs a quote; please use the contact page.');
        $q = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]]);
        if ($q === false) throw new InvalidArgumentException('Quantities must be between 1 and 99.');
        $qty[$p['code']] = min(99, ($qty[$p['code']] ?? 0) + $q);
    }

    $lines = [];
    foreach ($qty as $code => $q) {
        $p = $byCode[strtoupper($code)];
        $product = ['name' => title_case($p['name']), 'metadata' => ['code' => $p['code']]];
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

    return [
        'mode' => 'payment',
        'line_items' => $lines,
        'shipping_address_collection' => ['allowed_countries' => ['US']],
        'shipping_options' => [[
            'shipping_rate_data' => [
                'type' => 'fixed_amount',
                'display_name' => "Priority Mail ($state)",
                'fixed_amount' => ['amount' => shipping_cents($store, $state), 'currency' => 'usd'],
            ],
        ]],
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
    $cityState = trim((string) strtok((string) strrchr("\n" . $o['address'], "\n"), "\n"));  // last address line: "City, ST ZIP"
    $lines[] = 'Ship to: ' . trim($o['name'] . ($cityState !== '' ? " ($cityState)" : ''));
    if ($o['state_mismatch'] !== '') $lines[] = "⚠️ Shipping was charged for {$o['state_mismatch']}, but the address is in a different state.";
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

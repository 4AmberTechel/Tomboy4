<?php
// POST {state, items:[{code, name, quantity}]} -> {url} of a Stripe Checkout page for exactly that cart.
declare(strict_types=1);
require __DIR__ . '/lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'POST only');
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) fail(400, 'Bad request');

try {
    $params = build_session_params($in, load_store(), config()['site_url'] ?? SITE_URL, new_order_code(), printify_products());
} catch (InvalidArgumentException $e) {
    fail(400, $e->getMessage());
} catch (RuntimeException $e) {
    error_log('store: ' . $e->getMessage());
    fail(500, 'The store is temporarily unavailable.');
}

// {quote: true}: just the shipping total, so the checkout pop-up shows exactly what Stripe will charge.
if (!empty($in['quote'])) {
    header('Content-Type: application/json');
    echo json_encode(['shipping' => $params['shipping_options'][0]['shipping_rate_data']['fixed_amount']['amount'] / 100]);
    exit;
}

$session = stripe_request('POST', '/v1/checkout/sessions', $params);
header('Content-Type: application/json');
echo json_encode(['url' => $session['url']]);

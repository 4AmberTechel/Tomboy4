<?php
// GET ?session_id=cs_... -> the paid order's details, checked with Stripe.
// "first" is true only on the first call per order, so the page sends Amber's order email once;
// the Discord alert (if configured) is posted here, server-side, on that same first call.
declare(strict_types=1);
require __DIR__ . '/lib.php';

$id = (string) ($_GET['session_id'] ?? '');
if (!preg_match('/^cs_(live|test)_[A-Za-z0-9]{10,200}$/', $id)) fail(400, 'Bad session id');

$s = stripe_request('GET', "/v1/checkout/sessions/$id", ['expand' => ['line_items.data.price.product']]);
header('Content-Type: application/json');
if (($s['payment_status'] ?? '') !== 'paid') {
    echo json_encode(['paid' => false]);
    exit;
}

$order = preg_replace('/[^A-Z0-9]/', '', (string) ($s['metadata']['order_code'] ?? $s['client_reference_id'] ?? ''));
$dir = getenv('STORE_ORDERS_DIR') ?: dirname(__DIR__, 2) . '/orders-notified';
if (!is_dir($dir)) @mkdir($dir, 0700, true);
$marker = @fopen("$dir/" . ($order ?: hash('sha256', $id)), 'x');  // 'x' fails if it already exists
$first = $marker !== false;
if ($first) fclose($marker);

// Stripe moved shipping_details to collected_information.shipping_details in newer API versions; accept both.
$ship = $s['shipping_details'] ?? $s['collected_information']['shipping_details'] ?? [];
$addr = $ship['address'] ?? [];
$state = (string) ($addr['state'] ?? '');
$quoted = (string) ($s['metadata']['quoted_state'] ?? '');

$result = [
    'paid' => true,
    'first' => $first,
    'order' => $order,
    'email' => $s['customer_details']['email'] ?? '',
    'name' => $ship['name'] ?? $s['customer_details']['name'] ?? '',
    'items' => array_map(fn($l) => [
        'name' => $l['description'] ?? '',
        'quantity' => $l['quantity'] ?? 0,
        'amount' => ($l['amount_total'] ?? 0) / 100,
    ], $s['line_items']['data'] ?? []),
    'subtotal' => ($s['amount_subtotal'] ?? 0) / 100,
    'shipping' => ($s['total_details']['amount_shipping'] ?? 0) / 100,
    'total' => ($s['amount_total'] ?? 0) / 100,
    'address' => trim(implode("\n", array_filter([
        $addr['line1'] ?? '', $addr['line2'] ?? '',
        trim(($addr['city'] ?? '') . ', ' . $state . ' ' . ($addr['postal_code'] ?? ''), ' ,'),
    ]))),
    'state_mismatch' => $quoted !== '' && $state !== '' && strtoupper($state) !== $quoted ? $quoted : '',
    'printify' => '',  // '' = no clothing; 'created' = sent to Printify (on hold for approval); 'failed' = must be created by hand
];

// Clothing goes to Printify once per order (the marker above). A failure never hides the paid order; it is flagged instead.
$pfLines = [];
foreach ($s['line_items']['data'] ?? [] as $l) {
    $pf = printify_code((string) ($l['price']['product']['metadata']['code'] ?? ''));
    if ($pf) $pfLines[] = ['product_id' => $pf[0], 'variant_id' => $pf[1], 'quantity' => (int) ($l['quantity'] ?? 1)];
}
if ($first && $pfLines) {
    try {
        printify_submit_order($order, $pfLines, $ship, $s['customer_details'] ?? []);
        $result['printify'] = 'created';
    } catch (RuntimeException $e) {
        error_log("store: Printify order for $order failed: " . $e->getMessage());
        $result['printify'] = 'failed';
    }
}
if ($first) notify_discord($result);
echo json_encode($result);

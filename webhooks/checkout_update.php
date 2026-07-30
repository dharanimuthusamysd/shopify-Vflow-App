<?php
require_once '../db_config.php';
require_once '../config.php';

$payload = json_decode(file_get_contents('php://input'), true);
$shop = $_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN'] ?? '';

if (!$shop || !$payload) {
    http_response_code(400);
    exit;
}

/* ---------------- GET SHOP ID ---------------- */
$stmt = $pdo->prepare("SELECT id FROM shops WHERE shop_domain = ?");
$stmt->execute([$shop]);
$shopData = $stmt->fetch();

if (!$shopData) {
    http_response_code(404);
    exit;
}

$shopId    = $shopData['id'];
$cartToken = $payload['token'] ?? '';

if (!$cartToken) {
    http_response_code(400);
    exit;
}

/* ---------------- BASIC DATA ---------------- */
$email      = $payload['email'] ?? ($payload['customer']['email'] ?? null);
$totalPrice = $payload['total_price'] ?? 0;
$itemCount  = count($payload['line_items'] ?? []);

/* ---------------- NAME & PHONE ---------------- */
$firstName = $payload['shipping_address']['first_name']
    ?? $payload['customer']['first_name']
    ?? null;

$lastName = $payload['shipping_address']['last_name']
    ?? $payload['customer']['last_name']
    ?? null;

$phone = $payload['shipping_address']['phone']
    ?? $payload['customer']['phone']
    ?? null;

/* ---------------- SHIPPING ADDRESS (PLAIN TEXT) ---------------- */
$shippingAddress = null;
if (!empty($payload['shipping_address'])) {
    $a = $payload['shipping_address'];
    $shippingAddress = trim(implode(', ', array_filter([
        $a['address1'] ?? '',
        $a['address2'] ?? '',
        trim(($a['city'] ?? '') . (!empty($a['zip']) ? ' - ' . $a['zip'] : '')),
        $a['province'] ?? '',
        $a['country'] ?? ''
    ])));
}

/* ---------------- BILLING ADDRESS (PLAIN TEXT) ---------------- */
$billingAddress = null;
if (!empty($payload['billing_address'])) {
    $b = $payload['billing_address'];
    $billingAddress = trim(implode(', ', array_filter([
        $b['address1'] ?? '',
        $b['address2'] ?? '',
        trim(($b['city'] ?? '') . (!empty($b['zip']) ? ' - ' . $b['zip'] : '')),
        $b['province'] ?? '',
        $b['country'] ?? ''
    ])));
}

/* ---------------- UPDATE DATABASE ---------------- */
$stmt = $pdo->prepare("
    UPDATE cart_references
    SET
        customer_email      = COALESCE(?, customer_email),
        customer_first_name = COALESCE(?, customer_first_name),
        customer_last_name  = COALESCE(?, customer_last_name),
        customer_phone      = COALESCE(?, customer_phone),
        total_price         = ?,
        item_count          = ?,
        shipping_address    = COALESCE(?, shipping_address),
        billing_address     = COALESCE(?, billing_address),
        updated_at          = NOW()
    WHERE cart_token = ? AND shop_id = ?
");

$stmt->execute([
    $email,
    $firstName,
    $lastName,
    $phone,
    $totalPrice,
    $itemCount,
    $shippingAddress,
    $billingAddress,
    $cartToken,
    $shopId
]);

http_response_code(200);
echo 'Checkout updated successfully';
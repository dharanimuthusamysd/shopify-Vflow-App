<?php
require_once '../db_config.php';
require_once '../config.php';

$payload = json_decode(file_get_contents('php://input'), true);
$shop = $_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN'] ?? '';

if (!$shop || !$payload) {
    http_response_code(400);
    exit;
}

// Get shop ID
$stmt = $pdo->prepare("SELECT id FROM shops WHERE shop_domain = ?");
$stmt->execute([$shop]);
$shopData = $stmt->fetch();
if (!$shopData) exit;

$shopId = $shopData['id'];

$cartToken = $payload['token'] ?? '';
if (!$cartToken) exit;

// ---- BASIC DATA ----
$checkoutId = $payload['id'] ?? null;
$email      = $payload['email'] ?? null;
$totalPrice = $payload['total_price'] ?? 0;
$currency   = $payload['currency'] ?? 'USD';
$itemCount  = count($payload['line_items'] ?? []);

// ---- ADDRESS (OPTIONAL) ----
$shippingAddress = !empty($payload['shipping_address'])
    ? json_encode($payload['shipping_address'])
    : null;

$billingAddress = !empty($payload['billing_address'])
    ? json_encode($payload['billing_address'])
    : null;


// ---- PHONE & NAME ----
$customerPhone = $payload['shipping_address']['phone'] ?? $payload['billing_address']['phone'] ?? $payload['customer']['phone'] ?? null;
$customerName = $payload['shipping_address']['first_name'] ?? $payload['billing_address']['first_name'] ?? $payload['customer']['first_name'] ?? 'Customer';

// ---- INSERT ----
$stmt = $pdo->prepare("
    INSERT INTO cart_references (
        shop_id,
        cart_token,
        checkout_id,
        customer_email,
        customer_phone,
        customer_first_name,
        total_price,
        currency,
        item_count,
        shipping_address,
        billing_address,
        status,
        created_at,
        updated_at
    ) VALUES (
        ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'abandoned', NOW(), NOW()
    )
");

$stmt->execute([
    $shopId,
    $cartToken,
    $checkoutId,
    $email,
    $customerPhone,
    $customerName,
    $totalPrice,
    $currency,
    $itemCount,
    $shippingAddress,
    $billingAddress
]);

http_response_code(200);
echo 'Checkout created';
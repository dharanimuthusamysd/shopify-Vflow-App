<?php
declare(strict_types=1);

/**
 * Shopify OAuth Callback – With Token Regeneration Prevention
 */

/* ================= CONFIG ================= */
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

ini_set('error_log', __DIR__ . '/callback_error.log');

session_start();

require_once 'config.php';
require_once 'db_config.php';

/* ================= HELPERS ================= */

function verifyHmac(array $params, string $secret): bool {
    $hmac = $params['hmac'] ?? '';
    unset($params['hmac'], $params['signature']);
    ksort($params);
    $computed = hash_hmac('sha256', http_build_query($params), $secret);
    return hash_equals($hmac, $computed);
}

/* ================= OAUTH PARAMS ================= */

$shop  = $_GET['shop']  ?? '';
$code  = $_GET['code']  ?? '';
$state = $_GET['state'] ?? '';
$host  = $_GET['host']  ?? '';
$hmac  = $_GET['hmac']  ?? '';

if (!$shop || !$code || !$hmac) {
    http_response_code(400);
    exit('Missing OAuth parameters');
}

/* ================= CHECK IF ALREADY HAS TOKEN ================= */

// Clean shop domain
$shop = preg_replace('/https?:\/\//', '', $shop);
$shop = preg_replace('/\.myshopify\.com.*/', '', $shop);
$shop .= '.myshopify.com';

try {
    $stmt = $pdo->prepare("SELECT id, access_token, scopes FROM shops WHERE shop_domain = ?");
    $stmt->execute([$shop]);
    $existingShop = $stmt->fetch(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("Callback.php database check error: " . $e->getMessage());
}

/* ================= SECURITY ================= */

// HMAC verification
if (!verifyHmac($_GET, SHOPIFY_API_SECRET)) {
    http_response_code(401);
    error_log("Callback.php: HMAC validation failed for $shop");
    exit('HMAC validation failed');
}

// CSRF state verification
$storedState = $_SESSION['shopify_oauth_state'] ?? '';
if ($storedState && $state && !hash_equals($storedState, $state)) {
    http_response_code(401);
    error_log("Callback.php: State mismatch for $shop");
    exit('State mismatch');
}

// Clear OAuth session data
unset($_SESSION['shopify_oauth_state'], $_SESSION['shopify_shop']);

/* ================= ACCESS TOKEN EXCHANGE ================= */

$tokenUrl = "https://{$shop}/admin/oauth/access_token";

$ch = curl_init($tokenUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query([
        'client_id'     => SHOPIFY_API_KEY,
        'client_secret' => SHOPIFY_API_SECRET,
        'code'          => $code
    ]),
    CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded']
]);

$tokenRes = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($httpCode !== 200) {
    error_log("Callback.php: Token exchange failed for $shop - HTTP $httpCode - Response: $tokenRes");
    http_response_code(500);
    exit('Failed to get access token');
}

$tokenData = json_decode($tokenRes, true);
$accessToken = $tokenData['access_token'] ?? '';

if (!$accessToken) {
    error_log("Callback.php: No access token in response for $shop - Response: $tokenRes");
    http_response_code(500);
    exit('Access token missing in response');
}

error_log("Callback.php: Successfully generated new token for $shop");

/* ================= WEBHOOK REGISTRATION ================= */

// First, check if this shop already has webhooks
$checkWebhooks = curl_init("https://{$shop}/admin/api/2024-01/webhooks.json");
curl_setopt_array($checkWebhooks, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
]);
$webhooksResponse = curl_exec($checkWebhooks);
$httpCode = curl_getinfo($checkWebhooks, CURLINFO_HTTP_CODE);
curl_close($checkWebhooks);

$existingWebhooks = [];
if ($httpCode == 200) {
    $data = json_decode($webhooksResponse, true);
    $existingWebhooks = $data['webhooks'] ?? [];
}

// Create array of existing topics for quick lookup
$existingTopics = [];
foreach ($existingWebhooks as $webhook) {
    $existingTopics[] = $webhook['topic'];
}

// Define webhooks to register
$webhooksToRegister = [
    'checkouts/create' => APP_URL . '/webhooks/checkout_create.php',
    'checkouts/update' => APP_URL . '/webhooks/checkout_update.php',
    'orders/create'    => APP_URL . '/webhooks/order_create.php',
    'orders/update'    => APP_URL . '/webhooks/order_update.php',
    'orders/fulfilled' => APP_URL . '/webhooks/order_update.php',
    'orders/cancelled' => APP_URL . '/webhooks/order_update.php',
    'products/create'  => APP_URL . '/webhooks/product_create.php', 
    'app/uninstalled'  => APP_URL . '/webhooks/app_uninstalled.php',
];

foreach ($webhooksToRegister as $topic => $url) {
    // Skip if webhook already exists
    if (in_array($topic, $existingTopics)) {
        file_put_contents(
            __DIR__ . '/webhook_debug.log',
            date('c') . " | {$shop} | {$topic} | SKIPPED (already exists)\n",
            FILE_APPEND
        );
        continue;
    }

    $payload = json_encode([
        'webhook' => [
            'topic'   => $topic,
            'address' => $url,
            'format'  => 'json'
        ]
    ]);

    $ch = curl_init("https://{$shop}/admin/api/2024-01/webhooks.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-Shopify-Access-Token: ' . $accessToken
        ]
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // Log webhook creation result
    file_put_contents(
        __DIR__ . '/webhook_debug.log',
        date('c') . " | {$shop} | {$topic} | HTTP {$httpCode} | {$response}\n",
        FILE_APPEND
    );
}

/* ================= STORE IN DATABASE ================= */

try {
    if ($existingShop) {
        // Update existing shop (reuse $existingShop from line 60)
        $stmt = $pdo->prepare("
            UPDATE shops 
            SET access_token = ?, 
                scopes = ?, 
                billing_status = 'active',
                updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([$accessToken, SHOPIFY_APP_SCOPES, $existingShop['id']]);
        $shopId = $existingShop['id'];
        error_log("Callback.php: Updated token for existing shop $shop");
    } else {
        // Insert new shop
        $stmt = $pdo->prepare("
            INSERT INTO shops (shop_domain, access_token, scopes, billing_status, created_at, updated_at)
            VALUES (?, ?, ?, 'active', NOW(), NOW())
        ");
        $stmt->execute([$shop, $accessToken, SHOPIFY_APP_SCOPES]);
        $shopId = (int)$pdo->lastInsertId();
        error_log("Callback.php: Created new shop $shop");
    }
} catch (PDOException $e) {
    error_log("Callback.php: Database error - " . $e->getMessage());
    http_response_code(500);
    exit('Failed to save shop data');
}

/* ================= SESSION ================= */

$_SESSION = [
    'shop'         => $shop,
    'access_token' => $accessToken,
    'host'         => $host ?: base64_encode("{$shop}/admin"),
    'shop_id'      => $shopId
];

/* ================= REDIRECT ================= */

$redirect = APP_URL . "/dashboard.php?shop=" . urlencode($shop) .
            "&host=" . urlencode($_SESSION['host']);

// VFlow redirect
if (!empty($_SESSION["business_id"])) {
    // Update VFlow businesses table
    $vflow_db = new PDO("mysql:host=localhost;dbname=vflowpro_db;charset=utf8mb4", "vflowpro_user", "Vflow@2024");
    $stmt = $vflow_db->prepare("UPDATE businesses SET shopify_domain=?, shopify_token=? WHERE id=?");
    $stmt->execute([$shop, $access_token, $_SESSION["business_id"]]);
    header("Location: https://whatsapp.vflow.pro/integrations?shopify=connected");
} else {
    header("Location: " . $redirect);
}
exit;
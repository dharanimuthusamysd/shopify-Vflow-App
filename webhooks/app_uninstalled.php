<?php
declare(strict_types=1);

/**
 * Shopify App Uninstalled Webhook
 * Handles app/uninstalled events from Shopify
 * Cleans up shop data when app is removed
 */

require_once __DIR__ . '/../db_config.php';
require_once __DIR__ . '/../config.php';

// Get webhook data
$payload = json_decode(file_get_contents('php://input'), true);
$shop = $_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN'] ?? '';
$hmac = $_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256'] ?? '';

// Verify webhook is from Shopify
$data = file_get_contents('php://input');
$calculatedHmac = base64_encode(hash_hmac('sha256', $data, SHOPIFY_API_SECRET, true));

if (!hash_equals($hmac, $calculatedHmac)) {
    http_response_code(401);
    exit('Invalid HMAC');
}

if (!$shop) {
    http_response_code(400);
    exit('Missing shop');
}

try {
    // Mark shop as uninstalled (keep data but disable)
    $stmt = $pdo->prepare("
        UPDATE shops
        SET 
            billing_status = 'uninstalled',
            access_token = NULL,
            uninstalled_at = NOW()
        WHERE shop_domain = ?
    ");
    $stmt->execute([$shop]);
    
    // Optional: Log uninstall
    file_put_contents(
        __DIR__ . '/uninstall_webhook.log', 
        date('c') . " | {$shop} | App uninstalled\n", 
        FILE_APPEND
    );

    http_response_code(200);
    exit('OK');

} catch (Exception $e) {
    error_log("Uninstall webhook error: " . $e->getMessage());
    http_response_code(500);
    exit('Server error');
}
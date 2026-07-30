<?php
$hmac_header = $_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256'] ?? '';
$data = file_get_contents('php://input');
$shared_secret = '****************';

$calculated_hmac = base64_encode(hash_hmac('sha256', $data, $shared_secret, true));

if (hash_equals($hmac_header, $calculated_hmac)) {
    // HMAC verified
    file_put_contents("log.txt", "✅ customer_redact received:\n$data\n", FILE_APPEND);
    http_response_code(200);
    echo "Webhook processed";
} else {
    // HMAC invalid but respond 200 anyway for Shopify compliance
    file_put_contents("log.txt", "❌ HMAC mismatch on customer_redact\n", FILE_APPEND);
    http_response_code(200);
    echo "Processed (invalid HMAC)";
}
?>

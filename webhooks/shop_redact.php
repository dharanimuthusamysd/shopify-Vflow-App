<?php

$secret = '************************';

// Read raw request body
$data = file_get_contents('php://input');

// Read HMAC safely
$hmac_header = $_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256'] ?? null;

// ❌ Missing HMAC → reject immediately
if (!$hmac_header) {
    http_response_code(401);
    echo 'Missing HMAC header';
    exit;
}

// Calculate HMAC
$calculated_hmac = base64_encode(
    hash_hmac('sha256', $data, $secret, true)
);

// Compare securely
if (!hash_equals($calculated_hmac, $hmac_header)) {
    http_response_code(403);
    echo 'Invalid HMAC';
    exit;
}

// ✅ Webhook verified
http_response_code(200);
echo 'Verified';

<?php
// refresh_token.php - Token Refresh Utility
require_once 'config.php';
require_once 'db_config.php';

/**
 * Refresh Shopify access token using refresh token
 * 
 * @param string $shop Shop domain
 * @param string $refreshToken Current refresh token
 * @return string|false New access token or false on failure
 */
function refreshShopifyToken($shop, $refreshToken) {
    $url = "https://{$shop}/admin/oauth/access_token";
    
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_POSTFIELDS => http_build_query([
            'client_id'     => SHOPIFY_API_KEY,
            'client_secret' => SHOPIFY_API_SECRET,
            'refresh_token' => $refreshToken,
            'grant_type'    => 'refresh_token'
        ]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded']
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode !== 200) {
        error_log("Token refresh failed for $shop: HTTP $httpCode - Response: $response");
        return false;
    }
    
    $data = json_decode($response, true);
    
    if (!isset($data['access_token'])) {
        error_log("Token refresh: No access token in response for $shop");
        return false;
    }
    
    // Update database with new tokens
    try {
        global $pdo;
        $stmt = $pdo->prepare("
            UPDATE shops 
            SET access_token = ?, 
                refresh_token = ?,
                updated_at = NOW()
            WHERE shop_domain = ?
        ");
        $stmt->execute([
            $data['access_token'],
            $data['refresh_token'] ?? $refreshToken,
            $shop
        ]);
        
        error_log("Token refresh successful for $shop");
        return $data['access_token'];
        
    } catch (PDOException $e) {
        error_log("Token refresh database update failed: " . $e->getMessage());
        return false;
    }
}

/**
 * Make Shopify API request with auto token refresh
 * 
 * @param string $shop Shop domain
 * @param string $endpoint API endpoint (e.g., 'admin/api/2024-01/products.json')
 * @param string $method HTTP method (GET, POST, PUT, DELETE)
 * @param array|null $data Request data for POST/PUT
 * @return array Response data
 */
function shopifyRequest($shop, $endpoint, $method = 'GET', $data = null) {
    global $pdo;
    
    // Get shop tokens
    $stmt = $pdo->prepare("SELECT access_token, refresh_token FROM shops WHERE shop_domain = ?");
    $stmt->execute([$shop]);
    $shopData = $stmt->fetch();
    
    if (!$shopData) {
        return ['error' => 'Shop not found'];
    }
    
    $url = "https://{$shop}/{$endpoint}";
    
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $shopData['access_token']]
    ]);
    
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($data) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge(
                curl_getinfo($ch, CURLOPT_HTTPHEADER),
                ['Content-Type: application/json']
            ));
        }
    } elseif ($method === 'PUT') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
        if ($data) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge(
                curl_getinfo($ch, CURLOPT_HTTPHEADER),
                ['Content-Type: application/json']
            ));
        }
    } elseif ($method === 'DELETE') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
    }
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    // If token expired (401), refresh and retry once
    if ($httpCode === 401 && !empty($shopData['refresh_token'])) {
        error_log("Token expired for $shop, attempting refresh");
        
        $newToken = refreshShopifyToken($shop, $shopData['refresh_token']);
        if ($newToken) {
            // Retry request with new token
            return shopifyRequest($shop, $endpoint, $method, $data);
        }
    }
    
    return [
        'response' => json_decode($response, true),
        'http_code' => $httpCode
    ];
}

// Example usage:
// $result = shopifyRequest('store.myshopify.com', 'admin/api/2024-01/products.json', 'GET');
?>
<?php
declare(strict_types=1);

/**
 * Order Update Webhook Handler
 * Updates order data in database when order is updated
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db_config.php';

function verifyWebhook($data, $hmacHeader, $secret) {
    $calculatedHmac = base64_encode(hash_hmac('sha256', $data, $secret, true));
    return hash_equals($calculatedHmac, $hmacHeader);
}

$hmacHeader = $_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256'] ?? '';
$shopDomain = $_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN'] ?? '';
$rawData = file_get_contents('php://input');

if (!verifyWebhook($rawData, $hmacHeader, SHOPIFY_API_SECRET)) {
    http_response_code(401);
    exit('Invalid webhook signature');
}

$order = json_decode($rawData, true);

if (!$order || !isset($order['id'])) {
    http_response_code(400);
    exit('Invalid order data');
}

try {
    $stmt = $pdo->prepare("SELECT id FROM shops WHERE shop_domain = ?");
    $stmt->execute([$shopDomain]);
    $shopData = $stmt->fetch();
    
    if (!$shopData) {
        throw new Exception("Shop not found: {$shopDomain}");
    }
    
    $shopId = $shopData['id'];
    
    // Update order in database (reuse same save function)
    require_once __DIR__ . '/order_create.php';
    saveOrderToDatabase($pdo, $shopId, $order);
    updateDashboardStats($pdo, $shopId);
    
    // Send tracking message if fulfilled
    $fulfillmentStatus = $order['fulfillment_status'] ?? '';
    $trackingNumber = $order['fulfillments'][0]['tracking_number'] ?? '';
    $customerPhone = $order['shipping_address']['phone'] ?? $order['billing_address']['phone'] ?? $order['customer']['phone'] ?? '';
    $customerName = $order['shipping_address']['first_name'] ?? $order['customer']['first_name'] ?? 'Customer';
    
    if ($fulfillmentStatus === 'fulfilled' && !empty($trackingNumber) && !empty($customerPhone)) {
        // Get business info from VFlow
        $vflow = new PDO("mysql:host=localhost;dbname=vflowpro_db;charset=utf8mb4", "vflowpro_user", "Vflow@2024");
        $bizStmt = $vflow->prepare("SELECT id, phone_number_id, access_token FROM businesses WHERE shop_id=?");
        $bizStmt->execute([$shopId]);
        $biz = $bizStmt->fetch(PDO::FETCH_ASSOC);
        
        if ($biz) {
            // Format phone
            $phone = preg_replace('/[^0-9]/', '', $customerPhone);
            if (substr($phone, 0, 1) === '0') $phone = '91' . substr($phone, 1);
            if (substr($phone, 0, 2) !== '91') $phone = '91' . $phone;
            
            // Check if already sent (avoid duplicate)
            $checkStmt = $vflow->prepare("SELECT id FROM messages WHERE business_id=? AND message LIKE ? AND created_at >= NOW() - INTERVAL 1 DAY");
            $checkStmt->execute([$biz['id'], '%' . $trackingNumber . '%']);
            if (!$checkStmt->fetch()) {
                // Send WhatsApp template
                $payload = json_encode([
                    'messaging_product' => 'whatsapp',
                    'to' => $phone,
                    'type' => 'template',
                    'template' => [
                        'name' => 'order_shipped_tracking',
                        'language' => ['code' => 'en_US'],
                        'components' => [[
                            'type' => 'body',
                            'parameters' => [
                                ['type' => 'text', 'text' => $customerName],
                                ['type' => 'text', 'text' => $trackingNumber]
                            ]
                        ]]
                    ]
                ]);
                
                $ch = curl_init("https://graph.facebook.com/v19.0/{$biz['phone_number_id']}/messages");
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'Authorization: Bearer ' . $biz['access_token']]);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                $result = curl_exec($ch);
                curl_close($ch);
                
                error_log("Tracking msg sent to {$phone}: {$result}");
            }
        }
    }
    
    http_response_code(200);
    echo json_encode(['success' => true]);
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
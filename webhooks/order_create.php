<?php
declare(strict_types=1);

/**
 * Order Create Webhook Handler - COMPLETE VERSION WITH ADDRESSES
 * Captures ALL data including text customizations, user_agent, full_url, billing/shipping addresses
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db_config.php';

// Function to verify webhook authenticity
function verifyWebhook($data, $hmacHeader, $secret) {
    $calculatedHmac = base64_encode(hash_hmac('sha256', $data, $secret, true));
    return hash_equals($calculatedHmac, $hmacHeader);
}

// Get Shopify webhook headers
$hmacHeader = $_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256'] ?? '';
$shopDomain = $_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN'] ?? '';
$topic = $_SERVER['HTTP_X_SHOPIFY_TOPIC'] ?? '';

// Get the raw POST data
$rawData = file_get_contents('php://input');

// Log webhook receipt
file_put_contents(
    __DIR__ . '/webhook_orders.log',
    date('c') . " | Order webhook received from: {$shopDomain} | Topic: {$topic}\n",
    FILE_APPEND
);

// Verify webhook is from Shopify
if (!verifyWebhook($rawData, $hmacHeader, SHOPIFY_API_SECRET)) {
    http_response_code(401);
    file_put_contents(
        __DIR__ . '/webhook_errors.log',
        date('c') . " | Invalid webhook signature from: {$shopDomain}\n",
        FILE_APPEND
    );
    exit('Invalid webhook signature');
}

// Decode order data
$order = json_decode($rawData, true);

if (!$order || !isset($order['id'])) {
    file_put_contents(
        __DIR__ . '/webhook_errors.log',
        date('c') . " | Invalid order data from: {$shopDomain}\n",
        FILE_APPEND
    );
    http_response_code(400);
    exit('Invalid order data');
}

try {
    // Get shop ID from database
    $stmt = $pdo->prepare("SELECT id FROM shops WHERE shop_domain = ?");
    $stmt->execute([$shopDomain]);
    $shopData = $stmt->fetch();
    
    if (!$shopData) {
        throw new Exception("Shop not found: {$shopDomain}");
    }
    
    $shopId = $shopData['id'];
    
    // ========== EXTRACT ALL ADDITIONAL DATA ==========
    $additionalData = extractAdditionalData($order);
    
    // ========== EXTRACT AUDIO FILES ==========
    $audioFiles = extractAudioFiles($order);
    if (!empty($audioFiles)) {
        file_put_contents(
            __DIR__ . '/webhook_audio.log',
            date('c') . " | Order #{$order['order_number']} | Found " . count($audioFiles) . " audio files\n",
            FILE_APPEND
        );
    }
    
    // ========== CUSTOMIZATION SECTION ==========
    $customTags = [];
    if (floatval($order['total_price'] ?? 0) > 50000) {
        $customTags[] = 'high-value';
    }
    if (($order['financial_status'] ?? '') === 'paid') {
        $customTags[] = 'pre-paid';
    }
    if (count($order['line_items'] ?? []) > 10) {
        $customTags[] = 'bulk-order';
    }
    if (!empty($audioFiles)) {
        $customTags[] = 'has-audio';
    }
    if (!empty($additionalData['gift_message'])) {
        $customTags[] = 'has-gift-message';
    }
    
    // Calculate custom metrics
    $customMetrics = [
        'average_item_price' => 0,
        'is_express_shipping' => false,
        'customer_loyalty_tier' => 'bronze',
        'has_audio' => !empty($audioFiles),
        'audio_count' => count($audioFiles),
        'has_gift_message' => !empty($additionalData['gift_message'])
    ];
    
    $totalItems = 0;
    $totalItemValue = 0;
    foreach ($order['line_items'] ?? [] as $item) {
        $totalItems += $item['quantity'];
        $totalItemValue += floatval($item['price']) * $item['quantity'];
    }
    if ($totalItems > 0) {
        $customMetrics['average_item_price'] = $totalItemValue / $totalItems;
    }
    
    // Check for express shipping
    foreach ($order['shipping_lines'] ?? [] as $shipping) {
        if (stripos($shipping['title'] ?? '', 'express') !== false) {
            $customMetrics['is_express_shipping'] = true;
        }
    }
    
    // Determine loyalty tier
    $customerEmail = $order['customer']['email'] ?? '';
    if ($customerEmail) {
        $stmt = $pdo->prepare("
            SELECT SUM(total_price) as total_spent 
            FROM shop_orders 
            WHERE customer_email = ? AND cancelled_at IS NULL
        ");
        $stmt->execute([$customerEmail]);
        $customerHistory = $stmt->fetch();
        $totalSpent = floatval($customerHistory['total_spent'] ?? 0) + floatval($order['total_price'] ?? 0);
        
        if ($totalSpent > 100000) {
            $customMetrics['customer_loyalty_tier'] = 'platinum';
        } elseif ($totalSpent > 50000) {
            $customMetrics['customer_loyalty_tier'] = 'gold';
        } elseif ($totalSpent > 10000) {
            $customMetrics['customer_loyalty_tier'] = 'silver';
        }
    }
    
    // Add custom notes based on payment method
    $customNote = null;
    $gateway = $order['gateway'] ?? '';
    if ($gateway === 'cod') {
        $customNote = 'Cash on Delivery - Requires confirmation call';
    } elseif ($gateway === 'paypal') {
        $customNote = 'PayPal payment - Verified';
    }
    
    // Check if this is a repeat customer
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as order_count 
        FROM shop_orders 
        WHERE customer_email = ? AND id != ?
    ");
    $stmt->execute([$customerEmail, $order['id']]);
    $repeatData = $stmt->fetch();
    $isRepeatCustomer = ($repeatData['order_count'] ?? 0) > 0;
    
    // Add seasonal tags
    $currentMonth = date('n', strtotime($order['created_at']));
    if ($currentMonth == 11 || $currentMonth == 12) {
        $customTags[] = 'holiday-season';
    }
    
    $customData = [
        'custom_tags' => implode(',', $customTags),
        'custom_metrics' => json_encode($customMetrics),
        'custom_note' => $customNote,
        'is_repeat_customer' => $isRepeatCustomer ? 1 : 0,
        'customer_loyalty_tier' => $customMetrics['customer_loyalty_tier'],
        'has_audio' => !empty($audioFiles) ? 1 : 0,
        'audio_count' => count($audioFiles)
    ];
    
    // ========== SAVE ORDER WITH ALL DATA ==========
    saveOrderToDatabase($pdo, $shopId, $order, $customData, $additionalData);
    
    // Save photos if any
    if (!empty($additionalData['photos'])) {
        saveOrderPhotos($pdo, $order['id'], $additionalData['photos']);
    }
    
    // Save audio files if any
    if (!empty($audioFiles)) {
        saveOrderAudio($pdo, $order['id'], $audioFiles);
    }
    
    // Save line item customizations (text values like Kishok, Ranji, Zia)
    if (!empty($additionalData['line_item_customizations'])) {
        saveLineItemCustomizations($pdo, $order['id'], $additionalData['line_item_customizations']);
    }
    
    // Update dashboard stats
    updateDashboardStats($pdo, $shopId);
    
    // Mark cart as purchased - stop abandon cart messages
    $customerPhone = $order['shipping_address']['phone'] ?? $order['customer']['phone'] ?? null;
    $customerEmail = $order['customer']['email'] ?? null;
    if ($customerPhone || $customerEmail) {
        $stmt = $pdo->prepare("
            UPDATE cart_references 
            SET status='purchased', recovered_at=NOW()
            WHERE shop_id=? AND status='abandoned'
            AND (customer_phone=? OR customer_email=?)
        ");
        $stmt->execute([$shopId, $customerPhone, $customerEmail]);
    }
    
    // Trigger custom actions
    triggerCustomActions($order, $customData, $shopDomain, $audioFiles);
    
    http_response_code(200);
    echo json_encode(['success' => true, 'message' => 'Order saved with all data including addresses']);
    
    file_put_contents(
        __DIR__ . '/webhook_orders.log',
        date('c') . " | Order #{$order['order_number']} saved | Text customizations: " . count($additionalData['line_item_customizations']) . " | Audio: " . count($audioFiles) . " | Addresses captured\n",
        FILE_APPEND
    );
    
} catch (Exception $e) {
    http_response_code(500);
    file_put_contents(
        __DIR__ . '/webhook_errors.log',
        date('c') . " | Error: {$e->getMessage()}\n",
        FILE_APPEND
    );
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

/**
 * Extract audio files from order
 */
function extractAudioFiles($order) {
    $audioFiles = [];
    $audioExtensions = ['mp3', 'wav', 'ogg', 'm4a', 'aac', 'flac', 'webm', 'mp4', '3gp'];
    $audioPatterns = ['audio', 'voice', 'recording', 'sound', 'music', 'mp3', 'song', 'message', 'podcast', 'voiceover'];
    
    // Check note attributes for audio
    $noteAttributes = $order['note_attributes'] ?? [];
    foreach ($noteAttributes as $attr) {
        $name = strtolower($attr['name']);
        $value = $attr['value'];
        
        if (filter_var($value, FILTER_VALIDATE_URL)) {
            $path = parse_url($value, PHP_URL_PATH);
            if ($path) {
                $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                if (in_array($extension, $audioExtensions)) {
                    $audioFiles[] = [
                        'url' => $value,
                        'type' => $attr['name'],
                        'file_name' => basename($path),
                        'extension' => $extension,
                        'source' => 'note_attribute',
                        'file_size' => 0,
                        'duration' => 0
                    ];
                }
            }
        }
    }
    
    // Check line item properties for audio
    foreach ($order['line_items'] as $itemIndex => $item) {
        $properties = $item['properties'] ?? [];
        
        foreach ($properties as $prop) {
            $propName = strtolower($prop['name'] ?? '');
            $propValue = $prop['value'] ?? '';
            
            $isAudioName = false;
            foreach ($audioPatterns as $pattern) {
                if (strpos($propName, $pattern) !== false) {
                    $isAudioName = true;
                    break;
                }
            }
            
            if (filter_var($propValue, FILTER_VALIDATE_URL)) {
                $path = parse_url($propValue, PHP_URL_PATH);
                if ($path) {
                    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                    if (in_array($extension, $audioExtensions) || $isAudioName) {
                        $audioFiles[] = [
                            'url' => $propValue,
                            'type' => $prop['name'],
                            'file_name' => basename($path),
                            'extension' => $extension,
                            'source' => 'line_item',
                            'line_item_index' => $itemIndex,
                            'product_title' => $item['title'] ?? '',
                            'file_size' => $prop['value_size'] ?? 0,
                            'duration' => 0
                        ];
                    }
                }
            }
        }
    }
    
    return $audioFiles;
}

/**
 * Save order audio files
 */
function saveOrderAudio($pdo, $orderId, $audioFiles) {
    $stmt = $pdo->prepare("DELETE FROM shop_order_audio WHERE order_id = ?");
    $stmt->execute([$orderId]);
    
    if (empty($audioFiles)) {
        return;
    }
    
    $stmt = $pdo->prepare("INSERT INTO shop_order_audio (order_id, audio_url, audio_type, file_name, file_size, duration) VALUES (?, ?, ?, ?, ?, ?)");
    foreach ($audioFiles as $audio) {
        $stmt->execute([
            $orderId,
            $audio['url'],
            $audio['type'],
            $audio['file_name'] ?? null,
            $audio['file_size'] ?? 0,
            $audio['duration'] ?? 0
        ]);
    }
    
    $stmt = $pdo->prepare("UPDATE shop_orders SET has_audio = 1, audio_count = ? WHERE id = ?");
    $stmt->execute([count($audioFiles), $orderId]);
}

/**
 * Extract all additional data from order - WITH ADDRESSES
 */
function extractAdditionalData($order) {
    $data = [
        'photos' => [],
        'line_item_customizations' => [],
        'cart_token' => null,
        'gokwik_cid' => null,
        'deliver_order_count' => 0,
        'gift_message' => null,
        'gpo_options' => null,
        'gpo_addon_products' => null,
        'customer_ip' => null,
        'user_agent' => null,
        'full_url' => null,
        'customer_phone' => null,  // 👈 ADD THIS LINE
        'utm_source' => null,
        'utm_medium' => null,
        'utm_campaign' => null,
        'utm_content' => null,
        'utm_term' => null,
        'gokwik_payment_id' => null,
        'payment_provider_name' => null,
        'payment_provider_payment_id' => null,
        'custom_attributes' => [],
        // Address fields
        'billing_address' => null,
        'shipping_address' => null,
        'shipping_same_as_billing' => false
    ];
    
    // ========== EXTRACT BILLING & SHIPPING ADDRESSES ==========
    if (isset($order['billing_address']) && is_array($order['billing_address'])) {
        $data['billing_address'] = json_encode($order['billing_address']);
    }
    
    if (isset($order['shipping_address']) && is_array($order['shipping_address'])) {
        $data['shipping_address'] = json_encode($order['shipping_address']);
    }
    
    // If no shipping address but billing exists, use billing as shipping
    if (empty($data['shipping_address']) && !empty($data['billing_address'])) {
        $data['shipping_address'] = $data['billing_address'];
        $data['shipping_same_as_billing'] = true;
    }
    
        // 👉 ADD THIS NEW SECTION - EXTRACT CUSTOMER PHONE NUMBER
    // ========== EXTRACT CUSTOMER PHONE ==========
    if (!empty($order['customer']['phone'])) {
        $data['customer_phone'] = $order['customer']['phone'];
    } elseif (!empty($order['shipping_address']['phone'])) {
        $data['customer_phone'] = $order['shipping_address']['phone'];
    } elseif (!empty($order['billing_address']['phone'])) {
        $data['customer_phone'] = $order['billing_address']['phone'];
    }
    
    // ========== EXTRACT FROM note_attributes (WHERE YOUR DATA IS) ==========
    $noteAttributes = $order['note_attributes'] ?? [];
    
    foreach ($noteAttributes as $attr) {
        $name = $attr['name'];
        $value = $attr['value'];
        
        switch (strtolower($name)) {
            case 'cart_token':
                $data['cart_token'] = $value;
                break;
            case 'gokwik_cid':
                $data['gokwik_cid'] = $value;
                break;
            case 'deliver_order_count':
                $data['deliver_order_count'] = (int)$value;
                break;
            case 'gift_message':
                $data['gift_message'] = $value;
                break;
            case '_gpo_options':
                $data['gpo_options'] = $value;
                break;
            case '_gpo_addon_products':
                $data['gpo_addon_products'] = $value;
                break;
            case 'user_agent':
                $data['user_agent'] = $value;
                break;
            case 'full_url':
                $data['full_url'] = $value;
                break;
            case 'customer_ip':
                $data['customer_ip'] = $value;
                break;
            case 'utm_source':
                $data['utm_source'] = $value;
                break;
            case 'utm_medium':
                $data['utm_medium'] = $value;
                break;
            case 'utm_campaign':
                $data['utm_campaign'] = $value;
                break;
            case 'utm_content':
                $data['utm_content'] = $value;
                break;
            case 'utm_term':
                $data['utm_term'] = $value;
                break;
            case 'gokwik_payment_id':
                $data['gokwik_payment_id'] = $value;
                break;
            case 'payment_provider_name':
                $data['payment_provider_name'] = $value;
                break;
            case 'payment_provider_payment_id':
                $data['payment_provider_payment_id'] = $value;
                break;
            default:
                $data['custom_attributes'][$name] = $value;
        }
    }
    
    // ========== EXTRACT TEXT CUSTOMIZATIONS FROM LINE ITEMS ==========
    // This captures "Text": "Kishok", "Ranji", "Zia" from your magnets
    foreach ($order['line_items'] as $index => $item) {
        $properties = $item['properties'] ?? [];
        
        foreach ($properties as $prop) {
            $propName = $prop['name'] ?? '';
            $propValue = $prop['value'] ?? '';
            
            // Store all customizations
            $data['line_item_customizations'][$index][] = [
                'name' => $propName,
                'value' => $propValue
            ];
            
            // Check for gift message in line item properties
            if (stripos($propName, 'gift') !== false || stripos($propName, 'message') !== false) {
                if (empty($data['gift_message'])) {
                    $data['gift_message'] = $propValue;
                }
            }
            
            // Check for photo URLs
            $audioExtensions = ['mp3', 'wav', 'ogg', 'm4a', 'aac', 'flac', 'webm'];
            $isAudio = false;
            if (filter_var($propValue, FILTER_VALIDATE_URL)) {
                $path = parse_url($propValue, PHP_URL_PATH);
                if ($path) {
                    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                    if (in_array($extension, $audioExtensions)) {
                        $isAudio = true;
                    }
                }
            }
            
            // Check for photo URLs (skip audio)
            if (preg_match('/photo|image|picture|img|upload/i', $propName) && !$isAudio) {
                if (filter_var($propValue, FILTER_VALIDATE_URL)) {
                    $data['photos'][] = [
                        'url' => $propValue,
                        'type' => 'customer_upload',
                        'line_item_index' => $index,
                        'property_name' => $propName
                    ];
                }
            }
        }
    }
    
    // ========== FALLBACK: Check root level if not found ==========
    if (empty($data['user_agent'])) {
        $data['user_agent'] = $order['user_agent'] ?? $order['browser_ip'] ?? null;
    }
    if (empty($data['full_url'])) {
        $data['full_url'] = $order['referring_site'] ?? $order['source_url'] ?? null;
    }
    if (empty($data['customer_ip'])) {
        $data['customer_ip'] = $order['browser_ip'] ?? null;
    }
    
    // ========== LOG EXTRACTED DATA ==========
    file_put_contents(
        __DIR__ . '/webhook_extracted.log',
        date('c') . " | Order #{$order['order_number']}\n" .
        "  - user_agent: " . ($data['user_agent'] ? substr($data['user_agent'], 0, 50) : 'NULL') . "\n" .
        "  - full_url: " . ($data['full_url'] ? 'FOUND' : 'NULL') . "\n" .
        "  - customer_ip: " . ($data['customer_ip'] ?? 'NULL') . "\n" .
        "  - cart_token: " . ($data['cart_token'] ? 'FOUND' : 'NULL') . "\n" .
        "  - gokwik_cid: " . ($data['gokwik_cid'] ?? 'NULL') . "\n" .
        "  - gift_message: " . ($data['gift_message'] ? 'FOUND' : 'NULL') . "\n" .
        "  - Text customizations: " . count($data['line_item_customizations']) . " items\n" .
        "  - Billing Address: " . ($data['billing_address'] ? 'FOUND' : 'MISSING') . "\n" .
        "  - Shipping Address: " . ($data['shipping_address'] ? 'FOUND' : 'MISSING') . "\n" .
        "  - Shipping Same as Billing: " . ($data['shipping_same_as_billing'] ? 'Yes' : 'No') . "\n\n",
        FILE_APPEND
    );
    
    return $data;
}

/**
 * Save order to database with all custom and additional data
 */
function saveOrderToDatabase($pdo, $shopId, $order, $customData, $additionalData) {
    // Extract customer info
    $customer = $order['customer'] ?? [];
    $customer_name = trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? ''));
    
    // Merge existing tags with custom tags
    $existingTags = $order['tags'] ?? '';
    $newTags = $customData['custom_tags'] ?? '';
    $allTags = $existingTags;
    if ($newTags) {
        $allTags = $existingTags ? $existingTags . ',' . $newTags : $newTags;
    }
    
    // Prepare complete order data with ALL fields
    $orderData = [
        // Primary fields
        'id' => $order['id'],
        'shop_id' => $shopId,
        'order_number' => $order['order_number'],
        'customer_id' => $customer['id'] ?? null,
        'customer_name' => $customer_name ?: 'Guest',
        'customer_email' => $customer['email'] ?? null,
        'customer_phone' => $additionalData['customer_phone'] ?? null,  
        
        // Financial fields
        'total_price' => floatval($order['total_price'] ?? 0),
        'currency' => $order['currency'] ?? 'INR',
        'financial_status' => $order['financial_status'] ?? 'pending',
        'fulfillment_status' => $order['fulfillment_status'] ?? 'unfulfilled',
        
        // Timestamps
        'created_at' => date('Y-m-d H:i:s', strtotime($order['created_at'])),
        'updated_at' => date('Y-m-d H:i:s', strtotime($order['updated_at'])),
        'processed_at' => !empty($order['processed_at']) ? date('Y-m-d H:i:s', strtotime($order['processed_at'])) : null,
        'cancelled_at' => !empty($order['cancelled_at']) ? date('Y-m-d H:i:s', strtotime($order['cancelled_at'])) : null,
        'cancel_reason' => $order['cancel_reason'] ?? null,
        
        // Payment & shipping
        'gateway' => $order['gateway'] ?? null,
        'subtotal_price' => floatval($order['subtotal_price'] ?? 0),
        'total_tax' => floatval($order['total_tax'] ?? 0),
        'total_discounts' => floatval($order['total_discounts'] ?? 0),
        'total_shipping' => floatval($order['total_shipping_price_set']['shop_money']['amount'] ?? 0),
        
        // Additional info
        'note' => $customData['custom_note'] ?? $order['note'] ?? null,
        'tags' => $allTags,
        'order_data' => json_encode($order),
        'last_synced_at' => date('Y-m-d H:i:s'),
        'processed_by_webhook_at' => date('Y-m-d H:i:s'),
        
        // Custom fields
        'custom_tags' => $customData['custom_tags'] ?? null,
        'custom_metrics' => $customData['custom_metrics'] ?? null,
        'is_repeat_customer' => $customData['is_repeat_customer'] ?? 0,
        'customer_loyalty_tier' => $customData['customer_loyalty_tier'] ?? 'bronze',
        
        // Audio fields
        'has_audio' => $customData['has_audio'] ?? 0,
        'audio_count' => $customData['audio_count'] ?? 0,
        
        // Fields from note_attributes
        'cart_token' => $additionalData['cart_token'] ?? null,
        'customer_ip' => $additionalData['customer_ip'] ?? null,
        'user_agent' => $additionalData['user_agent'] ?? null,
        'full_url' => $additionalData['full_url'] ?? null,
        'gokwik_cid' => $additionalData['gokwik_cid'] ?? null,
        'deliver_order_count' => $additionalData['deliver_order_count'] ?? 0,
        'gift_message' => $additionalData['gift_message'] ?? null,
        'gpo_options' => $additionalData['gpo_options'] ?? null,
        'gpo_addon_products' => $additionalData['gpo_addon_products'] ?? null,
        
        // Address fields (JSON)
        'billing_address' => $additionalData['billing_address'] ?? null,
        'shipping_address' => $additionalData['shipping_address'] ?? null,
        'shipping_same_as_billing' => ($additionalData['shipping_same_as_billing'] ?? false) ? 1 : 0
    ];
    
    // Insert or update order
    $fields = implode(', ', array_keys($orderData));
    $placeholders = ':' . implode(', :', array_keys($orderData));
    $updates = [];
    foreach (array_keys($orderData) as $field) {
        if ($field != 'id' && $field != 'shop_id') {
            $updates[] = "$field = :$field";
        }
    }
    
    $sql = "INSERT INTO shop_orders ($fields) VALUES ($placeholders) 
            ON DUPLICATE KEY UPDATE " . implode(', ', $updates);
    
    $stmt = $pdo->prepare($sql);
    foreach ($orderData as $key => $value) {
        $stmt->bindValue(":$key", $value);
    }
    $stmt->execute();
    
    // Save order items with custom properties
    saveOrderItems($pdo, $order['id'], $order['line_items']);
}

/**
 * Save order items with custom properties - INCLUDES TEXT VALUES
 */
function saveOrderItems($pdo, $orderId, $lineItems) {
    $stmt = $pdo->prepare("DELETE FROM shop_order_items WHERE order_id = ?");
    $stmt->execute([$orderId]);
    
    foreach ($lineItems as $item) {
        $customProperties = [];
        $props = $item['properties'] ?? [];
        
        foreach ($props as $prop) {
            $customProperties[$prop['name']] = $prop['value'];
        }
        
        $stmt = $pdo->prepare("INSERT INTO shop_order_items SET 
            order_id = :order_id,
            product_id = :product_id,
            variant_id = :variant_id,
            title = :title,
            variant_title = :variant_title,
            sku = :sku,
            quantity = :quantity,
            price = :price,
            total = :total,
            fulfillment_status = :fulfillment_status,
            custom_properties = :custom_properties,
            grams = :grams,
            weight_unit = :weight_unit");
        
        $stmt->execute([
            ':order_id' => $orderId,
            ':product_id' => $item['product_id'] ?? null,
            ':variant_id' => $item['variant_id'] ?? null,
            ':title' => $item['title'] ?? '',
            ':variant_title' => $item['variant_title'] ?? '',
            ':sku' => $item['sku'] ?? '',
            ':quantity' => $item['quantity'] ?? 1,
            ':price' => floatval($item['price'] ?? 0),
            ':total' => floatval(($item['price'] ?? 0) * ($item['quantity'] ?? 1)),
            ':fulfillment_status' => $item['fulfillment_status'] ?? 'unfulfilled',
            ':custom_properties' => json_encode($customProperties),
            ':grams' => $item['grams'] ?? 0,
            ':weight_unit' => 'g'
        ]);
    }
}

/**
 * Save order photos
 */
function saveOrderPhotos($pdo, $orderId, $photos) {
    $stmt = $pdo->prepare("DELETE FROM shop_order_photos WHERE order_id = ?");
    $stmt->execute([$orderId]);
    
    $stmt = $pdo->prepare("INSERT INTO shop_order_photos (order_id, photo_url, photo_type) VALUES (?, ?, ?)");
    foreach ($photos as $photo) {
        $stmt->execute([$orderId, $photo['url'], $photo['type']]);
    }
}

/**
 * Save line item customizations (text values like "Kishok", "Ranji", "Zia")
 */
function saveLineItemCustomizations($pdo, $orderId, $customizations) {
    $stmt = $pdo->prepare("SELECT id FROM shop_order_items WHERE order_id = ? ORDER BY id");
    $stmt->execute([$orderId]);
    $itemIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    if (!empty($itemIds)) {
        $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
        $stmt = $pdo->prepare("DELETE FROM shop_order_item_customizations WHERE order_item_id IN ($placeholders)");
        $stmt->execute($itemIds);
    }
    
    $stmt = $pdo->prepare("INSERT INTO shop_order_item_customizations (order_item_id, customization_type, customization_value) VALUES (?, ?, ?)");
    
    foreach ($customizations as $itemIndex => $customs) {
        if (isset($itemIds[$itemIndex])) {
            foreach ($customs as $custom) {
                $stmt->execute([$itemIds[$itemIndex], $custom['name'], $custom['value']]);
            }
        }
    }
}

/**
 * Trigger custom actions after order is saved
 */
function triggerCustomActions($order, $customData, $shopDomain, $audioFiles = []) {
    if (floatval($order['total_price'] ?? 0) > 50000) {
        $adminEmail = "admin@{$shopDomain}";
        $subject = "High Value Order Alert: #{$order['order_number']}";
        $message = "Order value: {$order['total_price']}\nCustomer: {$order['customer']['email']}\nCustom tags: {$customData['custom_tags']}";
        // mail($adminEmail, $subject, $message);
    }
    
    if (!empty($audioFiles)) {
        file_put_contents(
            __DIR__ . '/webhook_audio.log',
            date('c') . " | Order #{$order['order_number']} | Audio files found\n",
            FILE_APPEND
        );
    }
}

/**
 * Update dashboard statistics
 */
function updateDashboardStats($pdo, $shopId) {
    $today = date('Y-m-d');
    
    $stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total_orders,
            SUM(CASE WHEN fulfillment_status = 'unfulfilled' AND cancelled_at IS NULL THEN 1 ELSE 0 END) as unfulfilled_orders,
            SUM(CASE WHEN fulfillment_status = 'fulfilled' AND cancelled_at IS NULL THEN 1 ELSE 0 END) as fulfilled_orders,
            SUM(CASE WHEN cancelled_at IS NOT NULL THEN 1 ELSE 0 END) as cancelled_orders,
            SUM(CASE WHEN financial_status = 'paid' AND cancelled_at IS NULL THEN 1 ELSE 0 END) as paid_orders,
            SUM(CASE WHEN financial_status IN ('pending', 'authorized', 'partially_paid') AND cancelled_at IS NULL THEN 1 ELSE 0 END) as pending_payment,
            SUM(CASE WHEN cancelled_at IS NULL THEN total_price ELSE 0 END) as total_revenue,
            SUM(CASE WHEN fulfillment_status = 'unfulfilled' AND cancelled_at IS NULL THEN total_price ELSE 0 END) as unfulfilled_revenue,
            SUM(CASE WHEN has_audio = 1 THEN 1 ELSE 0 END) as orders_with_audio,
            SUM(audio_count) as total_audio_files
        FROM shop_orders 
        WHERE shop_id = ?
    ");
    $stmt->execute([$shopId]);
    $stats = $stmt->fetch();
    
    $stmt = $pdo->prepare("
        INSERT INTO dashboard_stats (
            shop_id, stat_date, total_orders, unfulfilled_orders, fulfilled_orders,
            cancelled_orders, paid_orders, pending_payment, total_revenue, unfulfilled_revenue,
            updated_at
        ) VALUES (
            :shop_id, :stat_date, :total_orders, :unfulfilled_orders, :fulfilled_orders,
            :cancelled_orders, :paid_orders, :pending_payment, :total_revenue, :unfulfilled_revenue,
            NOW()
        ) ON DUPLICATE KEY UPDATE
            total_orders = :total_orders,
            unfulfilled_orders = :unfulfilled_orders,
            fulfilled_orders = :fulfilled_orders,
            cancelled_orders = :cancelled_orders,
            paid_orders = :paid_orders,
            pending_payment = :pending_payment,
            total_revenue = :total_revenue,
            unfulfilled_revenue = :unfulfilled_revenue,
            updated_at = NOW()
    ");
    
    $stmt->execute([
        ':shop_id' => $shopId,
        ':stat_date' => $today,
        ':total_orders' => $stats['total_orders'] ?? 0,
        ':unfulfilled_orders' => $stats['unfulfilled_orders'] ?? 0,
        ':fulfilled_orders' => $stats['fulfilled_orders'] ?? 0,
        ':cancelled_orders' => $stats['cancelled_orders'] ?? 0,
        ':paid_orders' => $stats['paid_orders'] ?? 0,
        ':pending_payment' => $stats['pending_payment'] ?? 0,
        ':total_revenue' => $stats['total_revenue'] ?? 0,
        ':unfulfilled_revenue' => $stats['unfulfilled_revenue'] ?? 0
    ]);
}
?>
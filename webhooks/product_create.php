<?php
/**
 * Product Create Webhook - MATCHING YOUR EXACT TABLE STRUCTURE
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db_config.php';

// Log file
$logFile = __DIR__ . '/product_save.log';

function logMsg($msg) {
    global $logFile;
    file_put_contents($logFile, date('Y-m-d H:i:s') . " - " . $msg . "\n", FILE_APPEND);
}

logMsg("=== Product webhook received ===");

// Get raw data
$rawData = file_get_contents('php://input');
$shopDomain = $_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN'] ?? '';
$hmacHeader = $_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256'] ?? '';

logMsg("Shop: $shopDomain");

// Verify HMAC
$calculatedHmac = base64_encode(hash_hmac('sha256', $rawData, SHOPIFY_API_SECRET, true));
if (!hash_equals($hmacHeader, $calculatedHmac)) {
    logMsg("HMAC verification FAILED");
    http_response_code(401);
    exit('Invalid signature');
}

logMsg("HMAC verified");

// Decode product
$product = json_decode($rawData, true);
if (!$product || !isset($product['id'])) {
    logMsg("Invalid product data");
    http_response_code(400);
    exit('Invalid product data');
}

logMsg("Product: {$product['title']} (ID: {$product['id']})");

try {
    // Get shop ID
    $stmt = $pdo->prepare("SELECT id FROM shops WHERE shop_domain = ?");
    $stmt->execute([$shopDomain]);
    $shop = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$shop) {
        logMsg("Shop not found: $shopDomain");
        http_response_code(404);
        exit('Shop not found');
    }
    
    $shopId = $shop['id'];
    logMsg("Shop ID: $shopId");
    
    // Extract variant data
    $variants = $product['variants'] ?? [];
    $allVariants = [];
    $totalInventory = 0;
    $minPrice = 0;
    $comparePrice = null;
    
    foreach ($variants as $variant) {
        $price = floatval($variant['price'] ?? 0);
        $compareAtPrice = isset($variant['compare_at_price']) ? floatval($variant['compare_at_price']) : null;
        $inventoryQty = intval($variant['inventory_quantity'] ?? 0);
        
        $totalInventory += $inventoryQty;
        
        if ($minPrice == 0 || $price < $minPrice) {
            $minPrice = $price;
            $comparePrice = $compareAtPrice;
        }
        
        $allVariants[] = [
            'id' => $variant['id'],
            'title' => $variant['title'] ?? 'Default Title',
            'price' => $price,
            'compare_at_price' => $compareAtPrice,
            'inventory_quantity' => $inventoryQty,
            'sku' => $variant['sku'] ?? '',
            'option1' => $variant['option1'] ?? null,
            'option2' => $variant['option2'] ?? null,
            'option3' => $variant['option3'] ?? null
        ];
    }
    
    // Extract images
    $images = [];
    foreach ($product['images'] ?? [] as $image) {
        $images[] = [
            'id' => $image['id'],
            'src' => $image['src'],
            'alt' => $image['alt'] ?? '',
            'position' => $image['position'] ?? 0
        ];
    }
    
    // Extract options
    $options = [];
    foreach ($product['options'] ?? [] as $option) {
        $options[] = [
            'id' => $option['id'],
            'name' => $option['name'],
            'values' => $option['values']
        ];
    }
    
    logMsg("Price: $minPrice, Compare: $comparePrice, Total Inventory: $totalInventory");
    logMsg("Variants: " . count($allVariants) . ", Images: " . count($images));
    
    // Insert or update product - MATCHING YOUR TABLE COLUMNS
    $stmt = $pdo->prepare("
        INSERT INTO shop_products (
            shop_id, product_id, title, handle, description, vendor,
            product_type, status, price, compare_at_price, total_inventory,
            variants, images, options, full_data,
            created_at, updated_at, published_at
        ) VALUES (
            :shop_id, :product_id, :title, :handle, :description, :vendor,
            :product_type, :status, :price, :compare_at_price, :total_inventory,
            :variants, :images, :options, :full_data,
            :created_at, :updated_at, :published_at
        ) ON DUPLICATE KEY UPDATE
            title = VALUES(title),
            handle = VALUES(handle),
            description = VALUES(description),
            vendor = VALUES(vendor),
            product_type = VALUES(product_type),
            status = VALUES(status),
            price = VALUES(price),
            compare_at_price = VALUES(compare_at_price),
            total_inventory = VALUES(total_inventory),
            variants = VALUES(variants),
            images = VALUES(images),
            options = VALUES(options),
            full_data = VALUES(full_data),
            updated_at = VALUES(updated_at),
            published_at = VALUES(published_at)
    ");
    
    $result = $stmt->execute([
        ':shop_id' => $shopId,
        ':product_id' => $product['id'],
        ':title' => $product['title'] ?? '',
        ':handle' => $product['handle'] ?? '',
        ':description' => $product['body_html'] ?? '',
        ':vendor' => $product['vendor'] ?? '',
        ':product_type' => $product['product_type'] ?? '',
        ':status' => $product['status'] ?? 'active',
        ':price' => $minPrice,
        ':compare_at_price' => $comparePrice,
        ':total_inventory' => $totalInventory,
        ':variants' => json_encode($allVariants),
        ':images' => json_encode($images),
        ':options' => json_encode($options),
        ':full_data' => json_encode($product),
        ':created_at' => !empty($product['created_at']) ? date('Y-m-d H:i:s', strtotime($product['created_at'])) : date('Y-m-d H:i:s'),
        ':updated_at' => !empty($product['updated_at']) ? date('Y-m-d H:i:s', strtotime($product['updated_at'])) : date('Y-m-d H:i:s'),
        ':published_at' => !empty($product['published_at']) ? date('Y-m-d H:i:s', strtotime($product['published_at'])) : null
    ]);
    
    if ($result) {
        logMsg("✅ Product saved successfully!");
        logMsg("   - Price: $minPrice");
        logMsg("   - Compare Price: $comparePrice");
        logMsg("   - Total Inventory: $totalInventory");
        
        http_response_code(200);
        echo json_encode([
            'success' => true,
            'product_id' => $product['id'],
            'title' => $product['title'],
            'price' => $minPrice,
            'compare_at_price' => $comparePrice,
            'total_inventory' => $totalInventory
        ]);
    } else {
        logMsg("❌ Insert failed - no error but result false");
        http_response_code(500);
        echo json_encode(['error' => 'Insert failed']);
    }
    
} catch (PDOException $e) {
    logMsg("PDO Error: " . $e->getMessage());
    logMsg("Error Code: " . $e->getCode());
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Exception $e) {
    logMsg("General Error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
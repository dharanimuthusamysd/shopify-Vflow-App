<?php
// products.php - Advanced Product Management with Quick Edit Features
session_start();

// Fix for missing host parameter
if (isset($_GET['shop']) && !isset($_GET['host'])) {
    if (isset($_SESSION['host'])) {
        $host = $_SESSION['host'];
        $_GET['host'] = $host;
    } else {
        $shop_temp = $_GET['shop'];
        $shop_temp = preg_replace('/https?:\/\//', '', $shop_temp);
        $shop_temp = preg_replace('/\.myshopify\.com.*/', '', $shop_temp);
        $shop_temp .= '.myshopify.com';
        $host = base64_encode($shop_temp . "/admin");
        $_GET['host'] = $host;
        $_SESSION['host'] = $host;
    }
}

require_once('config.php');
require_once('db_config.php');

$host = $_GET['host'] ?? '';
$shop = $_GET['shop'] ?? $_SESSION['shop'] ?? '';

if (!$shop) {
    echo "Missing shop context";
    exit;
}

// Clean shop domain
$shop = preg_replace('/https?:\/\//', '', $shop);
$shop = preg_replace('/\.myshopify\.com.*/', '', $shop);
$shop .= '.myshopify.com';

// Get access token
try {
    $stmt = $pdo->prepare("SELECT id, access_token FROM shops WHERE shop_domain = ?");
    $stmt->execute([$shop]);
    $shopData = $stmt->fetch();
    
    if (!$shopData) {
        header("Location: " . APP_URL . "/install.php?shop=" . urlencode($shop));
        exit;
    }
    
    $shopId = $shopData['id'];
    $accessToken = $shopData['access_token'];
    
    $_SESSION['shop'] = $shop;
    $_SESSION['access_token'] = $accessToken;
    $_SESSION['shop_id'] = $shopId;
    
    if (empty($host)) {
        $host = base64_encode($shop . "/admin");
        $_SESSION['host'] = $host;
    }
    
} catch(Exception $e) {
    die("Database error: " . $e->getMessage());
}

// ============ AJAX HANDLER FOR QUICK EDITS ============
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
    header('Content-Type: application/json');
    
    $input = json_decode(file_get_contents('php://input'), true);
    $action = $input['action'] ?? '';
    
    // Quick price update
    if ($action === 'update_price') {
        $variant_id = $input['variant_id'] ?? null;
        $new_price = $input['price'] ?? null;
        $compare_price = $input['compare_price'] ?? null;
        
        if (!$variant_id || !$new_price) {
            echo json_encode(['success' => false, 'message' => 'Missing variant ID or price']);
            exit;
        }
        
        $variant_data = [
            'id' => $variant_id,
            'price' => number_format($new_price, 2)
        ];
        
        if ($compare_price !== null) {
            $variant_data['compare_at_price'] = $compare_price > 0 ? number_format($compare_price, 2) : null;
        }
        
        $payload = ['variant' => $variant_data];
        
        $ch = curl_init("https://{$shop}/admin/api/2024-01/variants/{$variant_id}.json");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'X-Shopify-Access-Token: ' . $accessToken,
                'Content-Type: application/json'
            ]
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpCode == 200) {
            echo json_encode(['success' => true, 'message' => 'Price updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to update price']);
        }
        exit;
    }
    
    // Quick stock update
    if ($action === 'update_stock') {
        $variant_id = $input['variant_id'] ?? null;
        $new_quantity = $input['quantity'] ?? null;
        $inventory_item_id = $input['inventory_item_id'] ?? null;
        
        if (!$variant_id || $new_quantity === null || !$inventory_item_id) {
            echo json_encode(['success' => false, 'message' => 'Missing required data']);
            exit;
        }
        
        // Get inventory level
        $ch = curl_init("https://{$shop}/admin/api/2024-01/inventory_levels.json?inventory_item_ids={$inventory_item_id}");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
        ]);
        $response = curl_exec($ch);
        curl_close($ch);
        
        $inventoryData = json_decode($response, true);
        
        if ($inventoryData && !empty($inventoryData['inventory_levels'])) {
            $location_id = $inventoryData['inventory_levels'][0]['location_id'];
            
            $updatePayload = [
                'location_id' => $location_id,
                'inventory_item_id' => $inventory_item_id,
                'available' => intval($new_quantity)
            ];
            
            $ch = curl_init("https://{$shop}/admin/api/2024-01/inventory_levels/set.json");
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($updatePayload),
                CURLOPT_HTTPHEADER => [
                    'X-Shopify-Access-Token: ' . $accessToken,
                    'Content-Type: application/json'
                ]
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            
            if ($httpCode == 200) {
                echo json_encode(['success' => true, 'message' => 'Stock updated successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to update stock']);
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'Inventory location not found']);
        }
        exit;
    }
    
    // Generate variant combinations
    if ($action === 'generate_combinations') {
        $options = $input['options'] ?? [];
        $basePrice = floatval($input['base_price'] ?? 0);
        $baseComparePrice = $input['base_compare_price'] ? floatval($input['base_compare_price']) : null;
        $baseSku = $input['base_sku'] ?? '';
        
        $combinations = generateCombinations($options);
        
        $variants = [];
        foreach ($combinations as $index => $combination) {
            $variants[] = [
                'title' => implode(' / ', $combination),
                'options' => $combination,
                'price' => $basePrice,
                'compare_price' => $baseComparePrice,
                'sku' => $baseSku ? $baseSku . '-' . ($index + 1) : '',
                'inventory' => 0
            ];
        }
        
        echo json_encode(['success' => true, 'variants' => $variants]);
        exit;
    }
    
    // Add new product
    if ($action === 'add_product') {
        $product_data = $input['product_data'] ?? [];
        
        if (empty($product_data['title'])) {
            echo json_encode(['success' => false, 'message' => 'Product title is required']);
            exit;
        }
        
        // Prepare product data for Shopify API
        $payload = [
            'product' => [
                'title' => $product_data['title'],
                'body_html' => $product_data['description'] ?? '',
                'vendor' => $product_data['vendor'] ?? '',
                'product_type' => $product_data['product_type'] ?? '',
                'tags' => $product_data['tags'] ?? '',
                'status' => $product_data['status'] ?? 'draft',
                'variants' => []
            ]
        ];
        
        // Add options if product has variants
        if (!empty($product_data['options'])) {
            $payload['product']['options'] = [];
            foreach ($product_data['options'] as $option) {
                $payload['product']['options'][] = [
                    'name' => $option['name'],
                    'values' => $option['values']
                ];
            }
        }
        
        // Add collection if selected
        if (!empty($product_data['collection_id'])) {
            $payload['product']['collections'] = [
                ['id' => intval($product_data['collection_id'])]
            ];
        }
        
        // Handle variants or simple product
        $hasVariants = $product_data['has_variants'] ?? false;
        
        if ($hasVariants && !empty($product_data['variants'])) {
            // Product with multiple variants
            foreach ($product_data['variants'] as $variant) {
                $variant_data = [
                    'price' => number_format(floatval($variant['price']), 2),
                    'sku' => $variant['sku'] ?? '',
                    'inventory_quantity' => intval($variant['inventory_quantity'] ?? 0),
                    'inventory_management' => 'shopify'
                ];
                
                // Add compare at price if provided
                if (!empty($variant['compare_price']) && floatval($variant['compare_price']) > 0) {
                    $variant_data['compare_at_price'] = number_format(floatval($variant['compare_price']), 2);
                }
                
                // Add option values for each variant
                if (!empty($variant['options'])) {
                    foreach ($variant['options'] as $idx => $optionValue) {
                        $variant_data['option' . ($idx + 1)] = $optionValue;
                    }
                }
                
                $payload['product']['variants'][] = $variant_data;
            }
        } else {
            // Simple product (no variants)
            $variant_data = [
                'price' => number_format(floatval($product_data['price'] ?? 0), 2),
                'sku' => $product_data['sku'] ?? '',
                'inventory_quantity' => intval($product_data['inventory_quantity'] ?? 0),
                'inventory_management' => 'shopify'
            ];
            
            // Add compare at price for simple product
            if (!empty($product_data['compare_price']) && floatval($product_data['compare_price']) > 0) {
                $variant_data['compare_at_price'] = number_format(floatval($product_data['compare_price']), 2);
            }
            
            $payload['product']['variants'][] = $variant_data;
        }
        
        // Add image if provided (base64)
        if (!empty($product_data['image_base64'])) {
            $payload['product']['images'] = [
                ['attachment' => $product_data['image_base64']]
            ];
        }
        
        $ch = curl_init("https://{$shop}/admin/api/2024-01/products.json");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'X-Shopify-Access-Token: ' . $accessToken,
                'Content-Type: application/json'
            ]
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpCode == 201) {
            // If collection was selected, add product to collection
            if (!empty($product_data['collection_id']) && !empty(json_decode($response, true)['product']['id'])) {
                $productId = json_decode($response, true)['product']['id'];
                $collectPayload = [
                    'collect' => [
                        'product_id' => $productId,
                        'collection_id' => intval($product_data['collection_id'])
                    ]
                ];
                
                $ch2 = curl_init("https://{$shop}/admin/api/2024-01/collects.json");
                curl_setopt_array($ch2, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => json_encode($collectPayload),
                    CURLOPT_HTTPHEADER => [
                        'X-Shopify-Access-Token: ' . $accessToken,
                        'Content-Type: application/json'
                    ]
                ]);
                curl_exec($ch2);
                curl_close($ch2);
            }
            
            echo json_encode(['success' => true, 'message' => 'Product created successfully']);
        } else {
            $error = json_decode($response, true);
            $errorMsg = $error['errors'] ?? 'Failed to create product';
            if (is_array($errorMsg)) {
                $errorMsg = json_encode($errorMsg);
            }
            echo json_encode(['success' => false, 'message' => $errorMsg]);
        }
        exit;
    }
    
    // Get collections list
    if ($action === 'get_collections') {
        $ch = curl_init("https://{$shop}/admin/api/2024-01/custom_collections.json?limit=50");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
        ]);
        $response = curl_exec($ch);
        curl_close($ch);
        
        $collections = json_decode($response, true);
        echo json_encode(['success' => true, 'collections' => $collections['custom_collections'] ?? []]);
        exit;
    }
}

// Helper function to generate combinations
function generateCombinations($options) {
    if (empty($options)) return [];
    
    $combinations = [[]];
    foreach ($options as $option) {
        $newCombinations = [];
        foreach ($combinations as $combination) {
            foreach ($option['values'] as $value) {
                $newCombinations[] = array_merge($combination, [$value]);
            }
        }
        $combinations = $newCombinations;
    }
    return $combinations;
}

// Function to format price with currency
function formatPrice($price, $currency = 'INR', $showStrikethrough = false) {
    if ($price === null || $price == 0) return '';
    
    $symbols = [
        'INR' => '₹',
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£',
        'CAD' => 'C$',
        'AUD' => 'A$',
        'JPY' => '¥',
        'CNY' => '¥'
    ];
    
    $symbol = $symbols[$currency] ?? '₹';
    $formatted = $symbol . number_format($price, 2);
    
    if ($showStrikethrough) {
        return '<span style="text-decoration: line-through; color: #94a3b8; font-size: 13px;">' . $formatted . '</span>';
    }
    
    return $formatted;
}

// Get shop info with currency
$shopInfo = [];
$store_currency = 'INR';
$collections = [];
try {
    $ch = curl_init("https://{$shop}/admin/api/2024-01/shop.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $data = json_decode($response, true);
        $shopInfo = $data['shop'] ?? [];
        $store_currency = $shopInfo['currency'] ?? 'INR';
    }
    curl_close($ch);
    
    // Get collections for the dropdown
    $ch = curl_init("https://{$shop}/admin/api/2024-01/custom_collections.json?limit=50");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $data = json_decode($response, true);
        $collections = $data['custom_collections'] ?? [];
    }
    curl_close($ch);
} catch(Exception $e) {
    // Continue without shop info
}

// Get products from Shopify API
$products = [];
$productStats = [
    'total' => 0,
    'published' => 0,
    'draft' => 0,
    'out_of_stock' => 0,
    'low_stock' => 0,
    'variants' => 0,
    'total_inventory' => 0
];

try {
    // Get product count
    $ch = curl_init("https://{$shop}/admin/api/2024-01/products/count.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $data = json_decode($response, true);
        $productStats['total'] = $data['count'] ?? 0;
    }
    curl_close($ch);
    
    // Get products with full details
    $ch = curl_init("https://{$shop}/admin/api/2024-01/products.json?limit=50");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $data = json_decode($response, true);
        $products = $data['products'] ?? [];
        
        // Calculate stats
        foreach ($products as $product) {
            if ($product['status'] === 'active') {
                $productStats['published']++;
            } else {
                $productStats['draft']++;
            }
            
            $productStats['variants'] += count($product['variants']);
            $totalInventory = 0;
            $hasStock = false;
            
            foreach ($product['variants'] as $variant) {
                $inventory = $variant['inventory_quantity'] ?? 0;
                $totalInventory += $inventory;
                if ($inventory > 0) $hasStock = true;
                if ($inventory > 0 && $inventory < 10) $productStats['low_stock']++;
            }
            
            $productStats['total_inventory'] += $totalInventory;
            
            if (!$hasStock) {
                $productStats['out_of_stock']++;
            }
        }
    }
    curl_close($ch);
    
} catch(Exception $e) {
    error_log("Products error: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Products - <?php echo htmlspecialchars($shopInfo['name'] ?? $shop); ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    
    <script src="https://unpkg.com/@shopify/app-bridge@3"></script>
    <script src="https://unpkg.com/@shopify/app-bridge-utils@3"></script>
    <meta name="shopify-session-token" id="shopify-session-token" content="">
    
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
        }
        
        body {
            background: #f8fafc;
            color: #1e293b;
            min-height: 100vh;
            display: flex;
        }
        
        .sidebar {
            width: 250px;
            background: white;
            border-right: 1px solid #e2e8f0;
            min-height: 100vh;
            position: fixed;
            left: 0;
            top: 0;
            display: flex;
            flex-direction: column;
        }
        
        .sidebar-header {
            padding: 25px 20px;
            border-bottom: 1px solid #e2e8f0;
        }
        
        .logo {
            display: flex;
            align-items: center;
            gap: 12px;
            font-size: 22px;
            font-weight: 700;
            color: #10b981;
        }
        
        .logo-icon {
            background: linear-gradient(135deg, #10b981, #34d399);
            color: white;
            width: 40px;
            height: 40px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
        }
        
        .shop-info {
            color: #64748b;
            font-size: 14px;
            margin-top: 8px;
            padding-left: 52px;
        }
        
        .nav-menu {
            padding: 20px 0;
            flex: 1;
        }
        
        .nav-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 14px 20px;
            color: #64748b;
            text-decoration: none;
            transition: all 0.2s;
            border-left: 3px solid transparent;
        }
        
        .nav-item:hover {
            background: #f8fafc;
            color: #10b981;
        }
        
        .nav-item.active {
            background: #f8fafc;
            color: #10b981;
            border-left-color: #10b981;
            font-weight: 500;
        }
        
        .nav-icon {
            font-size: 20px;
            width: 24px;
            text-align: center;
        }
        
        .nav-text {
            font-size: 15px;
        }
        
        .sidebar-footer {
            padding: 20px;
            border-top: 1px solid #e2e8f0;
            font-size: 12px;
            color: #94a3b8;
            text-align: center;
        }
        
        .main-content {
            flex: 1;
            margin-left: 250px;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        
        .top-header {
            background: white;
            padding: 20px 30px;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }
        
        .page-title {
            font-size: 24px;
            font-weight: 600;
            color: #1e293b;
        }
        
        .connection-status {
            background: #10b981;
            color: white;
            padding: 8px 16px;
            border-radius: 20px;
            font-size: 14px;
            font-weight: 500;
        }
        
        .add-product-btn {
            background: linear-gradient(135deg, #10b981, #059669);
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 10px;
            font-weight: 600;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 8px;
            transition: all 0.2s;
        }
        
        .add-product-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(16, 185, 129, 0.3);
        }
        
        .content-wrapper {
            padding: 30px;
            flex: 1;
        }
        
        /* Modal Styles */
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            z-index: 2000;
            justify-content: center;
            align-items: center;
        }
        
        .modal.active {
            display: flex;
        }
        
        .modal-content {
            background: white;
            border-radius: 20px;
            width: 90%;
            max-width: 1200px;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1);
        }
        
        .modal-header {
            padding: 20px 25px;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            align-items: center;
            position: sticky;
            top: 0;
            background: white;
            border-radius: 20px 20px 0 0;
            z-index: 10;
        }
        
        .modal-header h2 {
            font-size: 20px;
            font-weight: 600;
            color: #1e293b;
        }
        
        .close-modal {
            background: none;
            border: none;
            font-size: 28px;
            cursor: pointer;
            color: #94a3b8;
            transition: color 0.2s;
        }
        
        .close-modal:hover {
            color: #ef4444;
        }
        
        .modal-body {
            padding: 25px;
        }
        
        .form-group {
            margin-bottom: 20px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
            color: #1e293b;
            font-size: 14px;
        }
        
        .form-group input,
        .form-group textarea,
        .form-group select {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            font-size: 14px;
            transition: all 0.2s;
        }
        
        .form-group input:focus,
        .form-group textarea:focus,
        .form-group select:focus {
            outline: none;
            border-color: #10b981;
            box-shadow: 0 0 0 3px rgba(16,185,129,0.1);
        }
        
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
        }
        
        /* Toggle Switch Styles */
        .toggle-switch {
            position: relative;
            display: inline-block;
            width: 50px;
            height: 24px;
        }
        
        .toggle-switch input {
            opacity: 0;
            width: 0;
            height: 0;
        }
        
        .toggle-slider {
            position: absolute;
            cursor: pointer;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background-color: #ccc;
            transition: 0.3s;
            border-radius: 24px;
        }
        
        .toggle-slider:before {
            position: absolute;
            content: "";
            height: 18px;
            width: 18px;
            left: 3px;
            bottom: 3px;
            background-color: white;
            transition: 0.3s;
            border-radius: 50%;
        }
        
        input:checked + .toggle-slider {
            background-color: #10b981;
        }
        
        input:checked + .toggle-slider:before {
            transform: translateX(26px);
        }
        
        /* Options Builder */
        .options-builder {
            background: #f8fafc;
            border-radius: 12px;
            padding: 20px;
            margin-top: 20px;
        }
        
        .option-item {
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 15px;
            margin-bottom: 15px;
        }
        
        .option-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
        }
        
        .option-name-input {
            flex: 1;
            margin-right: 15px;
        }
        
        /* Add Option Button */
        .add-option-btn {
            background: linear-gradient(135deg, #10b981, #059669);
            color: white;
            border: none;
            padding: 12px 24px;
            border-radius: 10px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            font-size: 14px;
            transition: all 0.3s ease;
            margin-top: 15px;
            width: 100%;
            justify-content: center;
            box-shadow: 0 2px 4px rgba(16, 185, 129, 0.2);
        }
        
        .add-option-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(16, 185, 129, 0.3);
            background: linear-gradient(135deg, #059669, #047857);
        }
        
        .add-option-btn:active {
            transform: translateY(0);
        }
        
        /* Add Value Button */
        .add-value-btn {
            background: #10b981;
            color: white;
            border: none;
            padding: 8px 16px;
            border-radius: 8px;
            font-weight: 500;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 13px;
            transition: all 0.2s ease;
        }
        
        .add-value-btn:hover {
            background: #059669;
            transform: scale(1.02);
        }
        
        /* Remove Option Button */
        .remove-option {
            background: linear-gradient(135deg, #ef4444, #dc2626);
            color: white;
            border: none;
            padding: 6px 14px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 12px;
            font-weight: 500;
            transition: all 0.2s ease;
        }
        
        .remove-option:hover {
            background: linear-gradient(135deg, #dc2626, #b91c1c);
            transform: scale(1.02);
        }
        
        .option-values {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 10px;
        }
        
        .value-tag {
            background: #f1f5f9;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 13px;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        
        .value-tag .remove-value {
            cursor: pointer;
            color: #ef4444;
            font-weight: bold;
        }
        
        .add-value-input {
            display: flex;
            gap: 10px;
            margin-top: 10px;
        }
        
        .add-value-input input {
            flex: 1;
            padding: 8px 12px;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            font-size: 13px;
        }
        
        /* Variants Table */
        .variants-table-builder {
            margin-top: 20px;
            overflow-x: auto;
            animation: fadeIn 0.3s ease;
        }
        
        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(-10px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .variants-table-builder table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        
        .variants-table-builder th {
            background: #f8fafc;
            padding: 10px;
            text-align: left;
            border-bottom: 2px solid #e2e8f0;
            font-weight: 600;
        }
        
        .variants-table-builder td {
            padding: 10px;
            border-bottom: 1px solid #e2e8f0;
        }
        
        .variants-table-builder input {
            width: 100%;
            padding: 6px 8px;
            border: 1px solid #e2e8f0;
            border-radius: 4px;
            font-size: 12px;
            transition: all 0.2s ease;
        }
        
        .variants-table-builder input:focus {
            border-color: #10b981;
            box-shadow: 0 0 0 2px rgba(16, 185, 129, 0.1);
            outline: none;
        }
        
        .bulk-edit {
            background: #f8fafc;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 15px;
            display: flex;
            gap: 10px;
            align-items: flex-end;
            flex-wrap: wrap;
        }
        
        .bulk-edit .form-group {
            margin-bottom: 0;
            flex: 1;
        }
        
        /* Bulk Apply Button */
        .bulk-apply-btn {
            background: linear-gradient(135deg, #6366f1, #4f46e5);
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 8px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            transition: all 0.2s ease;
        }
        
        .bulk-apply-btn:hover {
            background: linear-gradient(135deg, #4f46e5, #4338ca);
            transform: translateY(-1px);
            box-shadow: 0 2px 8px rgba(99, 102, 241, 0.3);
        }
        
        .image-preview {
            margin-top: 10px;
            max-width: 150px;
        }
        
        .image-preview img {
            width: 100%;
            border-radius: 8px;
        }
        
        .modal-footer {
            padding: 20px 25px;
            border-top: 1px solid #e2e8f0;
            display: flex;
            justify-content: flex-end;
            gap: 12px;
            position: sticky;
            bottom: 0;
            background: white;
            border-radius: 0 0 20px 20px;
        }
        
        .btn-primary {
            background: #10b981;
            color: white;
            border: none;
            padding: 10px 24px;
            border-radius: 8px;
            font-weight: 600;
            cursor: pointer;
        }
        
        .btn-secondary {
            background: #f1f5f9;
            color: #64748b;
            border: none;
            padding: 10px 24px;
            border-radius: 8px;
            font-weight: 600;
            cursor: pointer;
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }
        
        .stat-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            border: 1px solid #e2e8f0;
        }
        
        .stat-value {
            font-size: 28px;
            font-weight: 700;
            color: #10b981;
            margin-bottom: 4px;
        }
        
        .stat-label {
            font-size: 14px;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 600;
        }
        
        .filter-bar {
            display: flex;
            gap: 15px;
            margin-bottom: 30px;
            flex-wrap: wrap;
        }
        
        .search-input {
            flex: 1;
            padding: 12px 16px;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            font-size: 14px;
            background: white;
        }
        
        .filter-select {
            padding: 12px 16px;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            font-size: 14px;
            background: white;
            cursor: pointer;
        }
        
        .products-grid {
            display: flex;
            flex-direction: column;
            gap: 16px;
        }
        
        .product-item {
            background: white;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            overflow: hidden;
            transition: all 0.2s;
        }
        
        .product-header {
            padding: 20px;
            cursor: pointer;
            display: flex;
            gap: 20px;
            transition: background 0.2s;
        }
        
        .product-header:hover {
            background: #fafcff;
        }
        
        .product-image {
            width: 80px;
            height: 80px;
            object-fit: cover;
            border-radius: 8px;
            flex-shrink: 0;
        }
        
        .product-image-placeholder {
            width: 80px;
            height: 80px;
            background: #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
            color: #94a3b8;
            font-size: 32px;
            flex-shrink: 0;
        }
        
        .product-info {
            flex: 1;
        }
        
        .product-info-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 10px;
            flex-wrap: wrap;
            gap: 10px;
        }
        
        .product-title-section {
            flex: 1;
        }
        
        .product-title {
            font-size: 16px;
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 6px;
        }
        
        .product-vendor {
            color: #64748b;
            font-size: 13px;
        }
        
        .product-price {
            font-size: 18px;
            font-weight: 700;
            color: #059669;
            white-space: nowrap;
        }
        
        .compare-price {
            color: #94a3b8;
            text-decoration: line-through;
            margin-right: 8px;
            font-size: 14px;
            font-weight: normal;
        }
        
        .badge-container {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 12px;
        }
        
        .badge {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            display: inline-block;
        }
        
        .badge-published {
            background: #dcfce7;
            color: #16a34a;
        }
        
        .badge-draft {
            background: #f3f4f6;
            color: #6b7280;
        }
        
        .badge-sale {
            background: #fee2e2;
            color: #dc2626;
        }
        
        .badge-lowstock {
            background: #fef3c7;
            color: #d97706;
        }
        
        .badge-outofstock {
            background: #fee2e2;
            color: #dc2626;
        }
        
        .product-meta {
            display: flex;
            gap: 20px;
            font-size: 13px;
            color: #64748b;
        }
        
        .expand-icon {
            color: #94a3b8;
            font-size: 20px;
            transition: transform 0.2s;
            flex-shrink: 0;
        }
        
        .product-item.expanded .expand-icon {
            transform: rotate(180deg);
        }
        
        .product-details {
            display: none;
            border-top: 1px solid #e2e8f0;
            background: #f8fafc;
            padding: 24px;
        }
        
        .product-item.expanded .product-details {
            display: block;
        }
        
        .variants-section {
            background: white;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            overflow: hidden;
            margin-bottom: 24px;
        }
        
        .variants-header {
            padding: 16px 20px;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            font-weight: 600;
            color: #1e293b;
        }
        
        .variants-table {
            width: 100%;
            border-collapse: collapse;
        }
        
        .variants-table th {
            text-align: left;
            padding: 12px 16px;
            background: #f8fafc;
            font-size: 12px;
            font-weight: 600;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-bottom: 1px solid #e2e8f0;
        }
        
        .variants-table td {
            padding: 14px 16px;
            border-bottom: 1px solid #f1f5f9;
            font-size: 14px;
        }
        
        .quick-edit-btn {
            padding: 4px 8px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            font-size: 11px;
            cursor: pointer;
            transition: all 0.2s;
            margin-left: 8px;
        }
        
        .quick-edit-btn:hover {
            background: #10b981;
            border-color: #10b981;
            color: white;
        }
        
        .quick-edit-input {
            width: 100px;
            padding: 4px 8px;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            font-size: 12px;
        }
        
        .quick-edit-save {
            padding: 4px 8px;
            background: #10b981;
            color: white;
            border: none;
            border-radius: 6px;
            font-size: 11px;
            cursor: pointer;
            margin-left: 4px;
        }
        
        .quick-edit-cancel {
            padding: 4px 8px;
            background: #ef4444;
            color: white;
            border: none;
            border-radius: 6px;
            font-size: 11px;
            cursor: pointer;
            margin-left: 4px;
        }
        
        .toast {
            position: fixed;
            bottom: 20px;
            right: 20px;
            background: white;
            border-radius: 8px;
            padding: 12px 16px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
            border-left: 4px solid #10b981;
            z-index: 1000;
            animation: slideIn 0.3s ease;
        }
        
        .toast.error {
            border-left-color: #ef4444;
        }
        
        @keyframes slideIn {
            from {
                transform: translateX(100%);
                opacity: 0;
            }
            to {
                transform: translateX(0);
                opacity: 1;
            }
        }
        
        .loading-spinner {
            display: inline-block;
            width: 20px;
            height: 20px;
            border: 2px solid #f3f3f3;
            border-top: 2px solid #10b981;
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }
        
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
        
        .action-buttons {
            display: flex;
            gap: 12px;
            margin-top: 20px;
        }
        
        .action-btn {
            flex: 1;
            padding: 10px;
            text-align: center;
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            color: #10b981;
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            transition: all 0.2s;
            cursor: pointer;
        }
        
        .action-btn:hover {
            background: #10b981;
            color: white;
            border-color: #10b981;
        }
        
        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #94a3b8;
        }
        
        .empty-icon {
            font-size: 48px;
            margin-bottom: 20px;
            opacity: 0.5;
        }
        
        @media (max-width: 768px) {
            .sidebar {
                width: 70px;
            }
            .sidebar-header {
                padding: 20px 10px;
            }
            .logo span {
                display: none;
            }
            .shop-info {
                display: none;
            }
            .nav-text {
                display: none;
            }
            .nav-item {
                justify-content: center;
                padding: 15px;
            }
            .nav-icon {
                font-size: 22px;
            }
            .sidebar-footer {
                display: none;
            }
            .main-content {
                margin-left: 70px;
            }
            .top-header {
                padding: 15px 20px;
                flex-direction: column;
                align-items: flex-start;
            }
            .content-wrapper {
                padding: 20px;
            }
            .stats-grid {
                grid-template-columns: 1fr 1fr;
            }
            .product-header {
                flex-direction: column;
            }
            .product-image, .product-image-placeholder {
                width: 100%;
                height: 150px;
            }
            .variants-table {
                display: block;
                overflow-x: auto;
            }
            .form-row {
                grid-template-columns: 1fr;
            }
            .modal-content {
                width: 95%;
            }
            .bulk-edit {
                flex-direction: column;
            }
            .bulk-edit .form-group {
                width: 100%;
            }
        }
        
        @media (max-width: 480px) {
            .sidebar {
                width: 60px;
            }
            .main-content {
                margin-left: 60px;
            }
            .stats-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>

<!-- Sidebar -->
<div class="sidebar">
    <div class="sidebar-header">
        <div class="logo">
            <div class="logo-icon">📦</div>
            <span>ShopFlow</span>
        </div>
        <div class="shop-info">
            <?php echo htmlspecialchars($shopInfo['name'] ?? $shop); ?>
        </div>
    </div>
    
    <div class="nav-menu">
        <a href="dashboard.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item">
            <div class="nav-icon">📊</div>
            <div class="nav-text">Dashboard</div>
        </a>
        <a href="checkout_flow.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item">
            <div class="nav-icon">🛒</div>
            <div class="nav-text">Checkout Flow</div>
        </a>
        <a href="orders.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item">
            <div class="nav-icon">📦</div>
            <div class="nav-text">Orders</div>
        </a>
        <a href="products.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item active">
            <div class="nav-icon">📚</div>
            <div class="nav-text">Products</div>
        </a>
        <a href="customers.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item">
            <div class="nav-icon">👤</div>
            <div class="nav-text">Customers</div>
        </a>
    </div>
    
    <div class="sidebar-footer">
        ShopFlow v2.0
    </div>
</div>

<!-- Main Content -->
<div class="main-content">
    <div class="top-header">
        <h1 class="page-title">📚 Product Management</h1>
        <div style="display: flex; gap: 10px;">
            <button class="add-product-btn" onclick="openAddProductModal()">
                ➕ Add Product
            </button>
            <div class="connection-status">✓ Connected</div>
        </div>
    </div>
    
    <div class="content-wrapper">
        <!-- Stats -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($productStats['total']); ?></div>
                <div class="stat-label">Total Products</div>
            </div>
            
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($productStats['published']); ?></div>
                <div class="stat-label">Active Products</div>
            </div>
            
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($productStats['out_of_stock']); ?></div>
                <div class="stat-label">Out of Stock</div>
            </div>
            
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($productStats['total_inventory']); ?></div>
                <div class="stat-label">Total Inventory</div>
                <div class="stat-sub"><?php echo $productStats['low_stock']; ?> variants low stock</div>
            </div>
        </div>
        
        <!-- Filter Bar -->
        <div class="filter-bar">
            <input type="text" class="search-input" id="productSearch" placeholder="🔍 Search products by name, vendor, or tags..." onkeyup="filterProducts()">
            <select class="filter-select" id="statusFilter" onchange="filterProducts()">
                <option value="all">📋 All Products</option>
                <option value="active">✅ Active Only</option>
                <option value="draft">📝 Draft Only</option>
            </select>
            <select class="filter-select" id="stockFilter" onchange="filterProducts()">
                <option value="all">📦 All Stock</option>
                <option value="instock">🟢 In Stock</option>
                <option value="lowstock">⚠️ Low Stock (&lt;10)</option>
                <option value="outofstock">🔴 Out of Stock</option>
            </select>
        </div>
        
        <!-- Products List -->
        <?php if (!empty($products)): ?>
            <div class="products-grid" id="productsGrid">
                <?php foreach($products as $index => $product):
                    $totalInventory = 0;
                    $hasStock = false;
                    $isLowStock = false;
                    $hasSale = false;
                    
                    foreach ($product['variants'] as $variant) {
                        $inventory = $variant['inventory_quantity'] ?? 0;
                        $totalInventory += $inventory;
                        if ($inventory > 0) {
                            $hasStock = true;
                            if ($inventory < 10) $isLowStock = true;
                        }
                        if (!empty($variant['compare_at_price']) && $variant['compare_at_price'] > $variant['price']) {
                            $hasSale = true;
                        }
                    }
                    
                    $price = $product['variants'][0]['price'] ?? '0.00';
                    $comparePrice = $product['variants'][0]['compare_at_price'] ?? null;
                ?>
                    <div class="product-item" 
                         data-product-id="<?php echo $product['id']; ?>"
                         data-status="<?php echo $product['status']; ?>"
                         data-stock="<?php echo !$hasStock ? 'outofstock' : ($isLowStock ? 'lowstock' : 'instock'); ?>"
                         data-name="<?php echo strtolower(htmlspecialchars($product['title'])); ?>"
                         data-vendor="<?php echo strtolower(htmlspecialchars($product['vendor'] ?? '')); ?>"
                         data-tags="<?php echo strtolower(htmlspecialchars($product['tags'] ?? '')); ?>">
                        
                        <div class="product-header" onclick="toggleProduct(this.parentElement)">
                            <?php if (!empty($product['image']['src'])): ?>
                                <img src="<?php echo htmlspecialchars($product['image']['src']); ?>" 
                                     alt="<?php echo htmlspecialchars($product['title']); ?>" 
                                     class="product-image">
                            <?php else: ?>
                                <div class="product-image-placeholder">📚</div>
                            <?php endif; ?>
                            
                            <div class="product-info">
                                <div class="product-info-top">
                                    <div class="product-title-section">
                                        <div class="product-title"><?php echo htmlspecialchars($product['title']); ?></div>
                                        <?php if (!empty($product['vendor'])): ?>
                                            <div class="product-vendor">🏷️ <?php echo htmlspecialchars($product['vendor']); ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="product-price">
                                        <?php if ($comparePrice && $comparePrice > $price): ?>
                                            <span class="compare-price"><?php echo formatPrice($comparePrice, $store_currency); ?></span>
                                        <?php endif; ?>
                                        <?php echo formatPrice($price, $store_currency); ?>
                                    </div>
                                </div>
                                
                                <div class="badge-container">
                                    <?php if ($product['status'] === 'active'): ?>
                                        <span class="badge badge-published">✅ Published</span>
                                    <?php else: ?>
                                        <span class="badge badge-draft">📝 Draft</span>
                                    <?php endif; ?>
                                    
                                    <?php if ($hasSale): ?>
                                        <span class="badge badge-sale">🏷️ Sale</span>
                                    <?php endif; ?>
                                    
                                    <?php if (!$hasStock): ?>
                                        <span class="badge badge-outofstock">❌ Out of Stock</span>
                                    <?php elseif ($isLowStock): ?>
                                        <span class="badge badge-lowstock">⚠️ Low Stock</span>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="product-meta">
                                    <div>📦 <?php echo count($product['variants']); ?> variants</div>
                                    <div>📊 <?php echo $totalInventory; ?> in stock</div>
                                </div>
                            </div>
                            
                            <div class="expand-icon">▼</div>
                        </div>
                        
                        <div class="product-details">
                            <div class="variants-section">
                                <div class="variants-header">
                                    📦 Product Variants (<?php echo count($product['variants']); ?> variants)
                                </div>
                                
                                <?php if (!empty($product['variants'])): ?>
                                    <table class="variants-table">
                                        <thead>
                                            <tr>
                                                <th>Variant</th>
                                                <th>SKU</th>
                                                <th>Price</th>
                                                <th>Compare Price</th>
                                                <th>Stock</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach($product['variants'] as $variant): 
                                                $stock = $variant['inventory_quantity'] ?? 0;
                                                $comparePrice = $variant['compare_at_price'] ?? null;
                                            ?>
                                                <tr>
                                                    <td>
                                                        <strong><?php echo htmlspecialchars($variant['title']); ?></strong>
                                                        <?php if ($comparePrice && $comparePrice > $variant['price']): ?>
                                                            <span class="badge badge-sale" style="margin-left: 8px;">Sale</span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <td><code><?php echo htmlspecialchars($variant['sku'] ?? '—'); ?></code></div>
                                                    <td>
                                                        <?php echo formatPrice($variant['price'], $store_currency); ?>
                                                        <button class="quick-edit-btn" onclick="quickEditPrice(<?php echo $variant['id']; ?>, <?php echo $variant['price']; ?>, <?php echo json_encode($comparePrice); ?>, this)">✏️</button>
                                                    </div>
                                                    <td>
                                                        <?php if ($comparePrice && $comparePrice > 0): ?>
                                                            <?php echo formatPrice($comparePrice, $store_currency); ?>
                                                        <?php else: ?>
                                                            <span style="color: #94a3b8;">—</span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <td>
                                                        <?php echo number_format($stock); ?> units
                                                        <button class="quick-edit-btn" onclick="quickEditStock(<?php echo $variant['id']; ?>, <?php echo $variant['inventory_item_id']; ?>, <?php echo $stock; ?>, this)">📦</button>
                                                    </div>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                <?php endif; ?>
                            </div>
                            
                            <div class="action-buttons">
                                <a href="https://<?php echo $shop; ?>/admin/products/<?php echo $product['id']; ?>" target="_blank" class="action-btn">
                                    👁️ View in Admin
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="empty-state">
                <div class="empty-icon">📚</div>
                <h3>No Products Found</h3>
                <p>No products have been added to this store yet</p>
                <button class="add-product-btn" onclick="openAddProductModal()" style="margin-top: 20px;">
                    ➕ Create Your First Product
                </button>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Add Product Modal -->
<div id="addProductModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>➕ Add New Product</h2>
            <button class="close-modal" onclick="closeAddProductModal()">&times;</button>
        </div>
        <div class="modal-body">
            <form id="addProductForm">
                <!-- Basic Information -->
                <div class="form-group">
                    <label>Product Title *</label>
                    <input type="text" id="productTitle" required placeholder="e.g., Classic White T-Shirt">
                </div>
                
                <div class="form-group">
                    <label>Description</label>
                    <textarea id="productDescription" rows="4" placeholder="Detailed product description..."></textarea>
                </div>
                
                <div class="form-row">
                    <div class="form-group">
                        <label>Vendor</label>
                        <input type="text" id="productVendor" placeholder="Brand name">
                    </div>
                    <div class="form-group">
                        <label>Product Type</label>
                        <input type="text" id="productType" placeholder="e.g., Clothing, Electronics">
                    </div>
                </div>
                
                <div class="form-group">
                    <label>Tags</label>
                    <input type="text" id="productTags" placeholder="Comma separated tags (e.g., summer, new, sale)">
                </div>
                
                <!-- Collection Selection -->
                <div class="form-group">
                    <label>Collection (Optional)</label>
                    <select id="productCollection">
                        <option value="">-- Select a collection --</option>
                        <?php foreach($collections as $collection): ?>
                            <option value="<?php echo $collection['id']; ?>">
                                <?php echo htmlspecialchars($collection['title']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label>Product Status</label>
                    <select id="productStatus">
                        <option value="draft">📝 Draft</option>
                        <option value="active">✅ Published</option>
                    </select>
                </div>
                
                <!-- Product Image -->
                <div class="form-group">
                    <label>Product Image</label>
                    <input type="file" id="productImage" accept="image/*" onchange="previewImage(this)">
                    <div id="imagePreview" class="image-preview"></div>
                </div>
                
                <!-- Variant Toggle -->
                <div class="form-group">
                    <label style="display: flex; align-items: center; justify-content: space-between;">
                        <span style="font-weight: 600;">🎨 This product has multiple options (Size, Color, etc.)</span>
                        <label class="toggle-switch">
                            <input type="checkbox" id="hasVariantsToggle" onchange="toggleVariantMode()">
                            <span class="toggle-slider"></span>
                        </label>
                    </label>
                </div>
                
                <!-- Simple Product Section (No Variants) -->
                <div class="simple-product-section" id="simpleProductSection">
                    <div class="form-row">
                        <div class="form-group">
                            <label>Price *</label>
                            <input type="number" step="0.01" id="simplePrice" placeholder="0.00">
                        </div>
                        <div class="form-group">
                            <label>Compare at Price (Optional)</label>
                            <input type="number" step="0.01" id="simpleComparePrice" placeholder="0.00">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label>SKU</label>
                            <input type="text" id="simpleSku" placeholder="SKU-001">
                        </div>
                        <div class="form-group">
                            <label>Inventory Quantity</label>
                            <input type="number" id="simpleInventory" value="0">
                        </div>
                    </div>
                </div>
                
                <!-- Options Builder Section -->
                <div class="options-builder" id="optionsBuilder" style="display: none;">
                    <h3 style="margin-bottom: 15px; font-size: 16px;">🎨 Product Options</h3>
                    <div id="optionsContainer"></div>
                    <button type="button" class="add-option-btn" onclick="addOption()">
                        <span style="font-size: 16px;">➕</span> Add Option (Size, Color, Material, etc.)
                    </button>
                    
                    <!-- Bulk Edit for Variants -->
                    <div class="bulk-edit" style="margin-top: 20px;">
                        <div class="form-group">
                            <label>Bulk Price</label>
                            <input type="number" step="0.01" id="bulkPrice" placeholder="Set all prices">
                        </div>
                        <div class="form-group">
                            <label>Bulk Compare Price</label>
                            <input type="number" step="0.01" id="bulkComparePrice" placeholder="Set all compare prices">
                        </div>
                        <div class="form-group">
                            <label>Bulk SKU Prefix</label>
                            <input type="text" id="bulkSkuPrefix" placeholder="SKU prefix">
                        </div>
                        <button type="button" class="bulk-apply-btn" onclick="applyBulkEdit()">
                            <span>⚡</span> Apply to All Variants
                        </button>
                    </div>
                    
                    <!-- Generated Variants Table -->
                    <div class="variants-table-builder" id="variantsTableBuilder" style="display: none;">
                        <h3 style="margin-bottom: 15px; font-size: 16px;">📋 Generated Variants</h3>
                        <div id="variantsTableContainer"></div>
                    </div>
                </div>
            </form>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeAddProductModal()">Cancel</button>
            <button class="btn-primary" onclick="submitProduct()">Create Product</button>
        </div>
    </div>
</div>

<script>
    var AppBridge = window['app-bridge'];
    var actions = AppBridge.actions;
    var AppBridgeUtils = window['app-bridge-utils'];
    
    <?php
    if (empty($host)) {
        $host = base64_encode($shop . "/admin");
    }
    ?>
    
    var app = AppBridge.default({
        apiKey: '<?php echo SHOPIFY_API_KEY; ?>',
        host: '<?php echo $host; ?>',
        forceRedirect: true
    });
    
    const TitleBar = actions.TitleBar;
    TitleBar.create(app, {
        title: 'Products - <?php echo APP_NAME; ?>'
    });
    
    let optionCounter = 0;
    let currentVariants = [];
    
    function toggleProduct(productElement) {
        document.querySelectorAll('.product-item.expanded').forEach(item => {
            if (item !== productElement) {
                item.classList.remove('expanded');
            }
        });
        productElement.classList.toggle('expanded');
    }
    
    function filterProducts() {
        const searchTerm = document.getElementById('productSearch').value.toLowerCase();
        const statusFilter = document.getElementById('statusFilter').value;
        const stockFilter = document.getElementById('stockFilter').value;
        const products = document.querySelectorAll('.product-item');
        
        products.forEach(product => {
            const name = product.getAttribute('data-name') || '';
            const vendor = product.getAttribute('data-vendor') || '';
            const tags = product.getAttribute('data-tags') || '';
            const status = product.getAttribute('data-status') || '';
            const stock = product.getAttribute('data-stock') || '';
            
            const matchesSearch = name.includes(searchTerm) || vendor.includes(searchTerm) || tags.includes(searchTerm);
            const matchesStatus = statusFilter === 'all' || status === statusFilter;
            const matchesStock = stockFilter === 'all' || stock === stockFilter;
            
            if (matchesSearch && matchesStatus && matchesStock) {
                product.style.display = '';
            } else {
                product.style.display = 'none';
                product.classList.remove('expanded');
            }
        });
    }
    
    function toggleVariantMode() {
        const hasVariants = document.getElementById('hasVariantsToggle').checked;
        const simpleSection = document.getElementById('simpleProductSection');
        const optionsBuilder = document.getElementById('optionsBuilder');
        
        if (hasVariants) {
            simpleSection.style.display = 'none';
            optionsBuilder.style.display = 'block';
            if (optionCounter === 0) {
                addOption();
            }
        } else {
            simpleSection.style.display = 'block';
            optionsBuilder.style.display = 'none';
        }
    }
    
    function addOption() {
        optionCounter++;
        const container = document.getElementById('optionsContainer');
        const optionHtml = `
            <div class="option-item" data-option-id="${optionCounter}">
                <div class="option-header">
                    <input type="text" class="option-name-input" placeholder="Option name (e.g., Size, Color)" onchange="generateVariants()">
                    <button type="button" class="remove-option" onclick="removeOption(this)">Remove</button>
                </div>
                <div class="option-values" id="option-values-${optionCounter}"></div>
                <div class="add-value-input">
                    <input type="text" placeholder="Add value (e.g., S, M, L, Red, Blue)" onkeypress="if(event.key==='Enter') { addValue(${optionCounter}, this); return false; }">
                    <button type="button" class="add-value-btn" onclick="addValue(${optionCounter}, this.previousElementSibling)">
                        <span>➕</span> Add
                    </button>
                </div>
            </div>
        `;
        container.insertAdjacentHTML('beforeend', optionHtml);
    }
    
    function removeOption(button) {
        button.closest('.option-item').remove();
        generateVariants();
    }
    
    function addValue(optionId, inputElement) {
        const value = inputElement.value.trim();
        if (!value) return;
        
        const valuesContainer = document.getElementById(`option-values-${optionId}`);
        const valueTag = document.createElement('div');
        valueTag.className = 'value-tag';
        valueTag.innerHTML = `
            ${escapeHtml(value)}
            <span class="remove-value" onclick="this.parentElement.remove(); generateVariants()">×</span>
        `;
        valuesContainer.appendChild(valueTag);
        inputElement.value = '';
        generateVariants();
    }
    
    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }
    
    async function generateVariants() {
        // Collect all options
        const options = [];
        const optionItems = document.querySelectorAll('.option-item');
        
        for (let item of optionItems) {
            const optionName = item.querySelector('.option-name-input').value.trim();
            if (!optionName) continue;
            
            const values = [];
            const valueTags = item.querySelectorAll('.value-tag');
            valueTags.forEach(tag => {
                const valueText = tag.childNodes[0].nodeValue.trim();
                if (valueText) values.push(valueText);
            });
            
            if (values.length > 0) {
                options.push({
                    name: optionName,
                    values: values
                });
            }
        }
        
        if (options.length === 0) {
            document.getElementById('variantsTableBuilder').style.display = 'none';
            return;
        }
        
        // Show loading
        const tableContainer = document.getElementById('variantsTableContainer');
        tableContainer.innerHTML = '<div style="text-align: center; padding: 20px;"><div class="loading-spinner"></div> Generating variants...</div>';
        document.getElementById('variantsTableBuilder').style.display = 'block';
        
        // Send to server to generate combinations
        const response = await fetch(window.location.href, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({
                action: 'generate_combinations',
                options: options,
                base_price: 0,
                base_compare_price: null,
                base_sku: ''
            })
        });
        
        const result = await response.json();
        
        if (result.success) {
            currentVariants = result.variants;
            renderVariantsTable(currentVariants);
        } else {
            tableContainer.innerHTML = '<div style="text-align: center; padding: 20px; color: #ef4444;">Failed to generate variants</div>';
        }
    }
    
    function renderVariantsTable(variants) {
        const tableContainer = document.getElementById('variantsTableContainer');
        
        let html = `
            <table>
                <thead>
                    <tr>
                        <th>Variant</th>
                        <th>Price</th>
                        <th>Compare Price</th>
                        <th>SKU</th>
                        <th>Inventory</th>
                    </tr>
                </thead>
                <tbody>
        `;
        
        variants.forEach((variant, index) => {
            html += `
                <tr>
                    <td><strong>${escapeHtml(variant.title)}</strong></td>
                    <td><input type="number" step="0.01" class="variant-price-input" data-index="${index}" value="${variant.price}" placeholder="Price"></td>
                    <td><input type="number" step="0.01" class="variant-compare-input" data-index="${index}" value="${variant.compare_price || ''}" placeholder="Compare price"></td>
                    <td><input type="text" class="variant-sku-input" data-index="${index}" value="${escapeHtml(variant.sku)}" placeholder="SKU"></td>
                    <td><input type="number" class="variant-inventory-input" data-index="${index}" value="${variant.inventory}" placeholder="Qty"></td>
                </tr>
            `;
        });
        
        html += `
                </tbody>
            </table>
        `;
        
        tableContainer.innerHTML = html;
        
        // Add event listeners to update currentVariants
        document.querySelectorAll('.variant-price-input').forEach(input => {
            input.addEventListener('change', (e) => {
                const index = parseInt(e.target.dataset.index);
                currentVariants[index].price = parseFloat(e.target.value) || 0;
            });
        });
        
        document.querySelectorAll('.variant-compare-input').forEach(input => {
            input.addEventListener('change', (e) => {
                const index = parseInt(e.target.dataset.index);
                currentVariants[index].compare_price = parseFloat(e.target.value) || null;
            });
        });
        
        document.querySelectorAll('.variant-sku-input').forEach(input => {
            input.addEventListener('change', (e) => {
                const index = parseInt(e.target.dataset.index);
                currentVariants[index].sku = e.target.value;
            });
        });
        
        document.querySelectorAll('.variant-inventory-input').forEach(input => {
            input.addEventListener('change', (e) => {
                const index = parseInt(e.target.dataset.index);
                currentVariants[index].inventory = parseInt(e.target.value) || 0;
            });
        });
    }
    
    function applyBulkEdit() {
        const bulkPrice = document.getElementById('bulkPrice').value;
        const bulkComparePrice = document.getElementById('bulkComparePrice').value;
        const bulkSkuPrefix = document.getElementById('bulkSkuPrefix').value;
        
        document.querySelectorAll('.variant-price-input').forEach((input, idx) => {
            if (bulkPrice) {
                input.value = parseFloat(bulkPrice).toFixed(2);
                currentVariants[idx].price = parseFloat(bulkPrice);
            }
        });
        
        document.querySelectorAll('.variant-compare-input').forEach((input, idx) => {
            if (bulkComparePrice) {
                input.value = parseFloat(bulkComparePrice).toFixed(2);
                currentVariants[idx].compare_price = parseFloat(bulkComparePrice);
            }
        });
        
        document.querySelectorAll('.variant-sku-input').forEach((input, idx) => {
            if (bulkSkuPrefix) {
                const sku = bulkSkuPrefix + '-' + (idx + 1).toString().padStart(2, '0');
                input.value = sku;
                currentVariants[idx].sku = sku;
            }
        });
        
        showToast('✅ Bulk edit applied to all variants');
    }
    
    function openAddProductModal() {
        document.getElementById('addProductModal').classList.add('active');
        resetProductForm();
    }
    
    function closeAddProductModal() {
        document.getElementById('addProductModal').classList.remove('active');
    }
    
    function resetProductForm() {
        document.getElementById('productTitle').value = '';
        document.getElementById('productDescription').value = '';
        document.getElementById('productVendor').value = '';
        document.getElementById('productType').value = '';
        document.getElementById('productTags').value = '';
        document.getElementById('productCollection').value = '';
        document.getElementById('productStatus').value = 'draft';
        document.getElementById('productImage').value = '';
        document.getElementById('imagePreview').innerHTML = '';
        document.getElementById('hasVariantsToggle').checked = false;
        document.getElementById('simplePrice').value = '';
        document.getElementById('simpleComparePrice').value = '';
        document.getElementById('simpleSku').value = '';
        document.getElementById('simpleInventory').value = '0';
        
        // Reset options builder
        document.getElementById('optionsContainer').innerHTML = '';
        document.getElementById('variantsTableBuilder').style.display = 'none';
        optionCounter = 0;
        currentVariants = [];
        
        toggleVariantMode();
    }
    
    function previewImage(input) {
        const preview = document.getElementById('imagePreview');
        if (input.files && input.files[0]) {
            const reader = new FileReader();
            reader.onload = function(e) {
                preview.innerHTML = `<img src="${e.target.result}" alt="Product preview">`;
            };
            reader.readAsDataURL(input.files[0]);
        }
    }
    
    async function submitProduct() {
        const title = document.getElementById('productTitle').value.trim();
        if (!title) {
            showToast('Please enter a product title', true);
            return;
        }
        
        const hasVariants = document.getElementById('hasVariantsToggle').checked;
        let productData = {
            title: title,
            description: document.getElementById('productDescription').value,
            vendor: document.getElementById('productVendor').value,
            product_type: document.getElementById('productType').value,
            tags: document.getElementById('productTags').value,
            status: document.getElementById('productStatus').value,
            collection_id: document.getElementById('productCollection').value,
            has_variants: hasVariants
        };
        
        if (hasVariants) {
            // Collect options
            const options = [];
            const optionItems = document.querySelectorAll('.option-item');
            
            for (let item of optionItems) {
                const optionName = item.querySelector('.option-name-input').value.trim();
                if (!optionName) continue;
                
                const values = [];
                const valueTags = item.querySelectorAll('.value-tag');
                valueTags.forEach(tag => {
                    const valueText = tag.childNodes[0].nodeValue.trim();
                    if (valueText) values.push(valueText);
                });
                
                if (values.length > 0) {
                    options.push({
                        name: optionName,
                        values: values
                    });
                }
            }
            
            productData.options = options;
            productData.variants = currentVariants.map(v => ({
                options: v.options,
                price: v.price,
                compare_price: v.compare_price,
                sku: v.sku,
                inventory_quantity: v.inventory
            }));
        } else {
            // Simple product data
            const price = document.getElementById('simplePrice').value;
            if (!price || parseFloat(price) <= 0) {
                showToast('Please enter a valid price', true);
                return;
            }
            
            productData.price = price;
            productData.compare_price = document.getElementById('simpleComparePrice').value || null;
            productData.sku = document.getElementById('simpleSku').value;
            productData.inventory_quantity = document.getElementById('simpleInventory').value || 0;
        }
        
        // Convert image to base64 if provided
        const imageFile = document.getElementById('productImage').files[0];
        if (imageFile) {
            productData.image_base64 = await convertImageToBase64(imageFile);
        }
        
        // Show loading state
        const submitBtn = document.querySelector('#addProductModal .btn-primary');
        const originalText = submitBtn.innerHTML;
        submitBtn.innerHTML = '<span class="loading-spinner"></span> Creating...';
        submitBtn.disabled = true;
        
        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({
                    action: 'add_product',
                    product_data: productData
                })
            });
            
            const result = await response.json();
            
            if (result.success) {
                showToast('✅ Product created successfully!');
                closeAddProductModal();
                setTimeout(() => {
                    location.reload();
                }, 1500);
            } else {
                showToast('❌ ' + result.message, true);
            }
        } catch (error) {
            showToast('❌ Failed to create product: ' + error.message, true);
        } finally {
            submitBtn.innerHTML = originalText;
            submitBtn.disabled = false;
        }
    }
    
    function convertImageToBase64(file) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => {
                const base64 = reader.result.split(',')[1];
                resolve(base64);
            };
            reader.onerror = reject;
            reader.readAsDataURL(file);
        });
    }
    
    // Close modal when clicking outside
    document.getElementById('addProductModal').addEventListener('click', function(e) {
        if (e.target === this) {
            closeAddProductModal();
        }
    });
    
    // Quick Edit Functions
    function quickEditPrice(variantId, currentPrice, currentComparePrice, element) {
        const row = element.closest('tr');
        const priceCell = row.cells[2];
        const originalContent = priceCell.innerHTML;
        
        const priceInput = document.createElement('input');
        priceInput.type = 'number';
        priceInput.step = '0.01';
        priceInput.value = currentPrice;
        priceInput.className = 'quick-edit-input';
        priceInput.style.width = '100px';
        
        const compareInput = document.createElement('input');
        compareInput.type = 'number';
        compareInput.step = '0.01';
        compareInput.value = currentComparePrice !== 'null' && currentComparePrice ? currentComparePrice : '';
        compareInput.className = 'quick-edit-input';
        compareInput.style.width = '100px';
        compareInput.placeholder = 'Compare price';
        
        const saveBtn = document.createElement('button');
        saveBtn.textContent = 'Save';
        saveBtn.className = 'quick-edit-save';
        saveBtn.onclick = async () => {
            const newPrice = priceInput.value;
            const newComparePrice = compareInput.value;
            await updateVariantPrice(variantId, newPrice, newComparePrice, priceCell, originalContent);
        };
        
        const cancelBtn = document.createElement('button');
        cancelBtn.textContent = 'Cancel';
        cancelBtn.className = 'quick-edit-cancel';
        cancelBtn.onclick = () => {
            priceCell.innerHTML = originalContent;
        };
        
        priceCell.innerHTML = '';
        priceCell.appendChild(priceInput);
        priceCell.appendChild(document.createTextNode(' '));
        priceCell.appendChild(compareInput);
        priceCell.appendChild(document.createTextNode(' '));
        priceCell.appendChild(saveBtn);
        priceCell.appendChild(cancelBtn);
        
        priceInput.focus();
    }
    
    function quickEditStock(variantId, inventoryItemId, currentStock, element) {
        const row = element.closest('tr');
        const stockCell = row.cells[4];
        const originalContent = stockCell.innerHTML;
        
        const input = document.createElement('input');
        input.type = 'number';
        input.value = currentStock;
        input.className = 'quick-edit-input';
        input.style.width = '80px';
        
        const saveBtn = document.createElement('button');
        saveBtn.textContent = 'Save';
        saveBtn.className = 'quick-edit-save';
        saveBtn.onclick = async () => {
            const newStock = input.value;
            await updateVariantStock(variantId, inventoryItemId, newStock, stockCell, originalContent);
        };
        
        const cancelBtn = document.createElement('button');
        cancelBtn.textContent = 'Cancel';
        cancelBtn.className = 'quick-edit-cancel';
        cancelBtn.onclick = () => {
            stockCell.innerHTML = originalContent;
        };
        
        stockCell.innerHTML = '';
        stockCell.appendChild(input);
        stockCell.appendChild(saveBtn);
        stockCell.appendChild(cancelBtn);
        input.focus();
    }
    
    async function updateVariantPrice(variantId, newPrice, newComparePrice, priceCell, originalContent) {
        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({
                    action: 'update_price',
                    variant_id: variantId,
                    price: newPrice,
                    compare_price: newComparePrice
                })
            });
            
            const result = await response.json();
            
            if (result.success) {
                const currency = '<?php echo $store_currency; ?>';
                const symbols = {'INR': '₹', 'USD': '$', 'EUR': '€', 'GBP': '£'};
                const symbol = symbols[currency] || currency;
                
                let newHtml = symbol + parseFloat(newPrice).toFixed(2);
                if (newComparePrice && parseFloat(newComparePrice) > 0) {
                    newHtml = `<span style="text-decoration: line-through; color: #94a3b8;">${symbol}${parseFloat(newComparePrice).toFixed(2)}</span> ${newHtml}`;
                }
                newHtml += ` <button class="quick-edit-btn" onclick="quickEditPrice(${variantId}, ${newPrice}, ${newComparePrice || 'null'}, this)">✏️</button>`;
                
                priceCell.innerHTML = newHtml;
                showToast('✅ Price updated successfully');
            } else {
                showToast('❌ ' + result.message, true);
                priceCell.innerHTML = originalContent;
            }
        } catch (error) {
            showToast('❌ Failed to update price', true);
            priceCell.innerHTML = originalContent;
        }
    }
    
    async function updateVariantStock(variantId, inventoryItemId, newStock, stockCell, originalContent) {
        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({
                    action: 'update_stock',
                    variant_id: variantId,
                    inventory_item_id: inventoryItemId,
                    quantity: newStock
                })
            });
            
            const result = await response.json();
            
            if (result.success) {
                stockCell.innerHTML = `${newStock} units <button class="quick-edit-btn" onclick="quickEditStock(${variantId}, ${inventoryItemId}, ${newStock}, this)">📦</button>`;
                showToast('✅ Stock updated successfully');
            } else {
                showToast('❌ ' + result.message, true);
                stockCell.innerHTML = originalContent;
            }
        } catch (error) {
            showToast('❌ Failed to update stock', true);
            stockCell.innerHTML = originalContent;
        }
    }
    
    function showToast(message, isError = false) {
        const existingToast = document.querySelector('.toast');
        if (existingToast) existingToast.remove();
        
        const toast = document.createElement('div');
        toast.className = 'toast' + (isError ? ' error' : '');
        toast.innerHTML = `
            <div style="font-weight: 600; margin-bottom: 4px;">${isError ? '❌ Error' : '✅ Success'}</div>
            <div style="font-size: 13px;">${message}</div>
        `;
        document.body.appendChild(toast);
        setTimeout(() => toast.remove(), 3000);
    }
</script>

</body>
</html>
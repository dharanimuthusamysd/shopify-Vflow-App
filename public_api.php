<?php
// public_api.php - COMPLETE WORKING VERSION WITH COLLECTIONS, UPDATE PRICE, STOCK, STATUS
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once(__DIR__ . '/db_config.php');

$shop = $_GET['shop'] ?? $_POST['shop'] ?? '';
$action = $_GET['action'] ?? $_POST['action'] ?? '';

if (empty($shop)) {
    echo json_encode([
        'success' => false, 
        'error' => 'Shop domain required',
        'example' => '?shop=store.myshopify.com'
    ]);
    exit();
}

// Clean shop domain
$shop = preg_replace('/https?:\/\//', '', $shop);
$shop = preg_replace('/\.myshopify\.com.*/', '', $shop);
$shop .= '.myshopify.com';

try {
    $stmt = $pdo->prepare("SELECT access_token FROM shops WHERE shop_domain = ?");
    $stmt->execute([$shop]);
    $shopData = $stmt->fetch();
    
    if (!$shopData) {
        echo json_encode([
            'success' => false, 
            'error' => 'App not installed for this store'
        ]);
        exit();
    }
    
    $accessToken = $shopData['access_token'];
    
    // Handle different actions
    switch($action) {
        case 'create_product':
            createProduct($shop, $accessToken);
            break;
        case 'get_products':
            getProducts($shop, $accessToken);
            break;
        case 'get_all_products':
            getAllProducts($shop, $accessToken);
            break;
        case 'get_collections':
            getCollections($shop, $accessToken);
            break;
        case 'update_price':
            updateVariantPrice($shop, $accessToken);
            break;
        case 'update_stock':
            updateVariantStock($shop, $accessToken);
            break;
        case 'update_status':
            updateProductStatus($shop, $accessToken);
            break;
        default:
            getProducts($shop, $accessToken);
    }
    
} catch(Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

// ============ GET PRODUCTS WITH CURSOR PAGINATION (NO LIMIT) ============
function getProducts($shop, $token) {
    // Get page_info cursor if provided
    $pageInfo = isset($_GET['page_info']) ? $_GET['page_info'] : '';
    
    // Shopify max per request is 250, but we'll use it to minimize requests
    $limit = 250;
    
    // Build URL
    $url = "https://{$shop}/admin/api/2024-01/products.json?limit={$limit}";
    if (!empty($pageInfo)) {
        $url .= "&page_info={$pageInfo}";
    }
    
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true, // Important: Need headers for pagination links
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $token]
    ]);
    
    $response = curl_exec($ch);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $headers = substr($response, 0, $headerSize);
    $body = substr($response, $headerSize);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode !== 200) {
        echo json_encode([
            'success' => false,
            'error' => 'Failed to fetch products. HTTP: ' . $httpCode
        ]);
        return;
    }
    
    // Extract next page cursor from Link header
    $nextPageInfo = '';
    if (preg_match('/<[^>]*page_info=([^>&]+)[^>]*>; rel="next"/', $headers, $matches)) {
        $nextPageInfo = $matches[1];
    }
    
    $data = json_decode($body, true);
    
    echo json_encode([
        'success' => true,
        'products' => $data['products'] ?? [],
        'next_page_info' => $nextPageInfo,
        'has_next_page' => !empty($nextPageInfo),
        'current_count' => count($data['products'] ?? []),
        'shop' => $shop
    ]);
}

// ============ GET COLLECTIONS ============
function getCollections($shop, $token) {
    $ch = curl_init("https://{$shop}/admin/api/2024-01/custom_collections.json?limit=50");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $token]
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    
    $data = json_decode($response, true);
    echo json_encode([
        'success' => true,
        'collections' => $data['custom_collections'] ?? []
    ]);
}

// ============ CREATE PRODUCT ============
function createProduct($shop, $token) {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input) {
        $input = $_POST;
    }
    
    if (empty($input['title'])) {
        echo json_encode(['success' => false, 'error' => 'Product title required']);
        return;
    }
    
    $hasVariants = $input['has_variants'] ?? false;
    
    // Prepare product data
    $productData = [
        'product' => [
            'title' => $input['title'],
            'body_html' => $input['description'] ?? '',
            'vendor' => $input['vendor'] ?? '',
            'product_type' => $input['product_type'] ?? '',
            'tags' => $input['tags'] ?? '',
            'status' => $input['status'] ?? 'draft',
            'variants' => []
        ]
    ];
    
    // Handle variant products
    if ($hasVariants && !empty($input['variants'])) {
        // Add options to product
        if (!empty($input['options'])) {
            $productData['product']['options'] = [];
            foreach ($input['options'] as $option) {
                $productData['product']['options'][] = [
                    'name' => $option['name'],
                    'values' => $option['values']
                ];
            }
        }
        
        // Add variants
        foreach ($input['variants'] as $variant) {
            $variantData = [
                'price' => number_format(floatval($variant['price'] ?? 0), 2),
                'sku' => $variant['sku'] ?? '',
                'inventory_quantity' => intval($variant['inventory_quantity'] ?? 0),
                'inventory_management' => 'shopify'
            ];
            
            // Add compare price if provided
            if (!empty($variant['compare_price']) && floatval($variant['compare_price']) > 0) {
                $variantData['compare_at_price'] = number_format(floatval($variant['compare_price']), 2);
            }
            
            // Add option values for this variant
            if (!empty($variant['options'])) {
                foreach ($variant['options'] as $index => $optionValue) {
                    $variantData['option' . ($index + 1)] = $optionValue;
                }
            }
            
            $productData['product']['variants'][] = $variantData;
        }
    } else {
        // Simple product (single variant)
        $productData['product']['variants'] = [
            [
                'price' => number_format(floatval($input['price'] ?? 0), 2),
                'sku' => $input['sku'] ?? '',
                'inventory_quantity' => intval($input['inventory'] ?? $input['inventory_quantity'] ?? 0),
                'inventory_management' => 'shopify'
            ]
        ];
        
        // Add compare price for simple product
        if (!empty($input['compare_price']) && floatval($input['compare_price']) > 0) {
            $productData['product']['variants'][0]['compare_at_price'] = number_format(floatval($input['compare_price']), 2);
        }
    }
    
    // Add image if provided
    if (!empty($input['image_base64'])) {
        $productData['product']['images'] = [
            ['attachment' => $input['image_base64']]
        ];
    }
    
    // Add collection if selected
    if (!empty($input['collection_id'])) {
        // We'll add to collection after product creation
        // Store collection ID for later
        $collectionId = $input['collection_id'];
    }
    
    // Send to Shopify API
    $ch = curl_init("https://{$shop}/admin/api/2024-01/products.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($productData),
        CURLOPT_HTTPHEADER => [
            'X-Shopify-Access-Token: ' . $token,
            'Content-Type: application/json'
        ]
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    $responseData = json_decode($response, true);
    
    if ($httpCode == 201) {
        $productId = $responseData['product']['id'];
        
        // Add to collection if selected
        if (!empty($collectionId)) {
            addToCollection($shop, $token, $productId, $collectionId);
        }
        
        echo json_encode([
            'success' => true,
            'message' => 'Product created successfully',
            'product_id' => $productId,
            'product_url' => "https://{$shop}/admin/products/{$productId}",
            'variant_count' => count($responseData['product']['variants'] ?? [])
        ]);
    } else {
        $errorMsg = 'Failed to create product';
        if (isset($responseData['errors'])) {
            $errorMsg = is_array($responseData['errors']) ? json_encode($responseData['errors']) : $responseData['errors'];
        }
        
        echo json_encode([
            'success' => false,
            'error' => $errorMsg,
            'http_code' => $httpCode,
            'details' => $responseData
        ]);
    }
}

// ============ ADD PRODUCT TO COLLECTION ============
function addToCollection($shop, $token, $productId, $collectionId) {
    $payload = [
        'collect' => [
            'product_id' => $productId,
            'collection_id' => intval($collectionId)
        ]
    ];
    
    $ch = curl_init("https://{$shop}/admin/api/2024-01/collects.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => [
            'X-Shopify-Access-Token: ' . $token,
            'Content-Type: application/json'
        ]
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
}

// ============ UPDATE VARIANT PRICE ============
function updateVariantPrice($shop, $token) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (empty($input['variant_id']) || !isset($input['price'])) {
        echo json_encode(['success' => false, 'message' => 'Missing variant ID or price']);
        return;
    }
    
    $variantData = [
        'variant' => [
            'id' => $input['variant_id'],
            'price' => number_format(floatval($input['price']), 2)
        ]
    ];
    
    if (!empty($input['compare_price'])) {
        $variantData['variant']['compare_at_price'] = number_format(floatval($input['compare_price']), 2);
    }
    
    $ch = curl_init("https://{$shop}/admin/api/2024-01/variants/{$input['variant_id']}.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => 'PUT',
        CURLOPT_POSTFIELDS => json_encode($variantData),
        CURLOPT_HTTPHEADER => [
            'X-Shopify-Access-Token: ' . $token,
            'Content-Type: application/json'
        ]
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    echo json_encode([
        'success' => $httpCode == 200,
        'message' => $httpCode == 200 ? 'Price updated successfully' : 'Failed to update price'
    ]);
}

// ============ UPDATE VARIANT STOCK ============
function updateVariantStock($shop, $token) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (empty($input['variant_id']) || !isset($input['quantity']) || empty($input['inventory_item_id'])) {
        echo json_encode(['success' => false, 'message' => 'Missing required data']);
        return;
    }
    
    // Get inventory level
    $ch = curl_init("https://{$shop}/admin/api/2024-01/inventory_levels.json?inventory_item_ids={$input['inventory_item_id']}");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $token]
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    
    $inventoryData = json_decode($response, true);
    
    if (!empty($inventoryData['inventory_levels'][0])) {
        $locationId = $inventoryData['inventory_levels'][0]['location_id'];
        
        $updatePayload = [
            'location_id' => $locationId,
            'inventory_item_id' => $input['inventory_item_id'],
            'available' => intval($input['quantity'])
        ];
        
        $ch = curl_init("https://{$shop}/admin/api/2024-01/inventory_levels/set.json");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($updatePayload),
            CURLOPT_HTTPHEADER => [
                'X-Shopify-Access-Token: ' . $token,
                'Content-Type: application/json'
            ]
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        echo json_encode([
            'success' => $httpCode == 200,
            'message' => $httpCode == 200 ? 'Stock updated successfully' : 'Failed to update stock'
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Inventory location not found']);
    }
}

// ============ UPDATE PRODUCT STATUS ============
function updateProductStatus($shop, $token) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (empty($input['product_id']) || empty($input['status'])) {
        echo json_encode(['success' => false, 'error' => 'Product ID and status required']);
        return;
    }
    
    $payload = ['product' => ['id' => $input['product_id'], 'status' => $input['status']]];
    
    $ch = curl_init("https://{$shop}/admin/api/2024-01/products/{$input['product_id']}.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => 'PUT',
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => [
            'X-Shopify-Access-Token: ' . $token,
            'Content-Type: application/json'
        ]
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    echo json_encode([
        'success' => $httpCode == 200,
        'message' => $httpCode == 200 ? 'Status updated successfully' : 'Failed to update status'
    ]);
}

// ============ GET ALL PRODUCTS (ALL PAGES) ============
function getAllProducts($shop, $token) {
    $allProducts = [];
    $url = "https://{$shop}/admin/api/2024-01/products.json?limit=250&fields=id,title,variants,images";
    
    while ($url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $token]
        ]);
        $response = curl_exec($ch);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $headers = substr($response, 0, $headerSize);
        $body = substr($response, $headerSize);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpCode === 429) {
            sleep(2);
            continue;
        }
        if ($httpCode !== 200) break;
        
        $data = json_decode($body, true);
        $products = $data['products'] ?? [];
        $allProducts = array_merge($allProducts, $products);
        
        $url = null;
        if (preg_match('/<([^>]*)>; rel="next"/', $headers, $matches)) {
            $url = $matches[1];
        }
        
        usleep(500000); // 0.5 sec between pages
    }
    
    echo json_encode([
        'success' => true,
        'products' => $allProducts,
        'total' => count($allProducts)
    ]);
}

?>
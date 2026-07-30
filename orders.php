<?php
// orders.php - Order Management with Enhanced UI and Order Timeline
session_start();

// ============ FIX FOR MISSING HOST PARAMETER ============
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
// =======================================================

require_once('config.php');
require_once('db_config.php');

// Get shop and host from query string
$shop = $_GET['shop'] ?? $_SESSION['shop'] ?? '';
$host = $_GET['host'] ?? '';

// Get current page for pagination
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$limit = 50; // Show 50 per page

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
    
    // Store in session
    $_SESSION['shop'] = $shop;
    $_SESSION['access_token'] = $accessToken;
    $_SESSION['shop_id'] = $shopId;
    $_SESSION['shopify_session_token'] = '';
    
    if (empty($host)) {
        $host = base64_encode($shop . "/admin");
        $_SESSION['host'] = $host;
    }
    
    $api_key = SHOPIFY_API_KEY;
    
} catch(Exception $e) {
    die("Database error: " . $e->getMessage());
}

// Format price function
function formatPrice($price, $currency = 'INR') {
    $symbols = [
        'INR' => '₹', 'USD' => '$', 'EUR' => '€', 'GBP' => '£',
        'CAD' => 'C$', 'AUD' => 'A$', 'JPY' => '¥', 'CNY' => '¥',
        'AED' => 'د.إ', 'SAR' => '﷼',
    ];
    
    $symbol = $symbols[$currency] ?? $currency;
    return $symbol . number_format($price, 2);
}

// Format date function
function formatDate($date) {
    return date('M d, Y g:i A', strtotime($date));
}

// Get payment status badge with colors
function getPaymentBadge($status) {
    $badges = [
        'paid' => 'badge-paid',
        'pending' => 'badge-pending',
        'authorized' => 'badge-pending',
        'partially_paid' => 'badge-pending',
        'refunded' => 'badge-cancelled',
        'voided' => 'badge-cancelled'
    ];
    
    $icons = [
        'paid' => '✅',
        'pending' => '⏳',
        'authorized' => '🔒',
        'partially_paid' => '💰',
        'refunded' => '↩️',
        'voided' => '❌'
    ];
    
    $class = $badges[$status] ?? 'badge-pending';
    $icon = $icons[$status] ?? '📋';
    return "<span class='badge {$class}'><span class='badge-icon'>{$icon}</span> " . ucfirst(str_replace('_', ' ', $status)) . "</span>";
}

// Get fulfillment status badge with colors
function getFulfillmentBadge($status) {
    $badges = [
        'fulfilled' => 'badge-fulfilled',
        'partial' => 'badge-partial',
        'unfulfilled' => 'badge-unfulfilled',
        'restocked' => 'badge-cancelled'
    ];
    
    $icons = [
        'fulfilled' => '✅',
        'partial' => '⚠️',
        'unfulfilled' => '📦',
        'restocked' => '🔄'
    ];
    
    $class = $badges[$status] ?? 'badge-unfulfilled';
    $icon = $icons[$status] ?? '📦';
    $label = $status ? ucfirst(str_replace('_', ' ', $status)) : 'Unfulfilled';
    return "<span class='badge {$class}'><span class='badge-icon'>{$icon}</span> {$label}</span>";
}

// Generate order timeline based on order data
function getOrderTimeline($order) {
    $timeline = [];
    
    // Order Created (always exists)
    $timeline[] = [
        'status' => 'completed',
        'title' => 'Order Created',
        'date' => $order['created_at'],
        'icon' => '🛒',
        'description' => 'Order placed by customer'
    ];
    
    // Payment Completed
    $financial_status = $order['financial_status'] ?? 'pending';
    if ($financial_status === 'paid') {
        $timeline[] = [
            'status' => 'completed',
            'title' => 'Payment Completed',
            'date' => $order['processed_at'] ?? $order['created_at'],
            'icon' => '💳',
            'description' => 'Payment received via ' . ($order['gateway'] ?? 'unknown method')
        ];
    } elseif ($financial_status === 'pending' || $financial_status === 'authorized') {
        $timeline[] = [
            'status' => 'current',
            'title' => 'Payment Processing',
            'date' => $order['created_at'],
            'icon' => '⏳',
            'description' => 'Awaiting payment confirmation'
        ];
    } else {
        $timeline[] = [
            'status' => 'pending',
            'title' => 'Payment Completed',
            'date' => null,
            'icon' => '💳',
            'description' => 'Payment not yet completed'
        ];
    }
    
    // Confirmed (order confirmation)
    if ($order['confirmed'] ?? false) {
        $timeline[] = [
            'status' => 'completed',
            'title' => 'Order Confirmed',
            'date' => $order['confirmed_at'] ?? $order['created_at'],
            'icon' => '✅',
            'description' => 'Order confirmed by store'
        ];
    } else {
        $timeline[] = [
            'status' => $financial_status === 'paid' ? 'current' : 'pending',
            'title' => 'Order Confirmed',
            'date' => null,
            'icon' => '✅',
            'description' => 'Awaiting order confirmation'
        ];
    }
    
    // Shipped (fulfillment)
    $fulfillment_status = $order['fulfillment_status'] ?? 'unfulfilled';
    if ($fulfillment_status === 'fulfilled') {
        $fulfillments = $order['fulfillments'] ?? [];
        $ship_date = !empty($fulfillments) ? ($fulfillments[0]['created_at'] ?? $order['updated_at']) : $order['updated_at'];
        $timeline[] = [
            'status' => 'completed',
            'title' => 'Order Shipped',
            'date' => $ship_date,
            'icon' => '🚚',
            'description' => 'Order has been shipped'
        ];
    } elseif ($fulfillment_status === 'partial') {
        $timeline[] = [
            'status' => 'current',
            'title' => 'Partial Shipment',
            'date' => null,
            'icon' => '📦',
            'description' => 'Some items have been shipped'
        ];
    } else {
        $timeline[] = [
            'status' => 'pending',
            'title' => 'Order Shipped',
            'date' => null,
            'icon' => '🚚',
            'description' => 'Awaiting shipment'
        ];
    }
    
    // Check if order is cancelled
    if (!empty($order['cancelled_at'])) {
        $timeline = array_slice($timeline, 0, 2); // Keep order created and payment
        $timeline[] = [
            'status' => 'cancelled',
            'title' => 'Order Cancelled',
            'date' => $order['cancelled_at'],
            'icon' => '❌',
            'description' => 'Reason: ' . ($order['cancel_reason'] ?? 'Not specified')
        ];
    }
    
    return $timeline;
}

// Function to make Shopify API calls
function shopifyCall($shop, $accessToken, $endpoint, $method = 'GET', $data = null) {
    $url = "https://{$shop}/admin/api/2024-01/{$endpoint}";
    
    $ch = curl_init($url);
    $curlOptions = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'X-Shopify-Access-Token: ' . $accessToken,
            'Content-Type: application/json'
        ],
        CURLOPT_TIMEOUT => 30
    ];
    
    if ($method === 'POST') {
        $curlOptions[CURLOPT_POST] = true;
        if ($data) {
            $curlOptions[CURLOPT_POSTFIELDS] = json_encode($data);
        }
    } elseif ($method !== 'GET') {
        $curlOptions[CURLOPT_CUSTOMREQUEST] = $method;
        if ($data) {
            $curlOptions[CURLOPT_POSTFIELDS] = json_encode($data);
        }
    }
    
    curl_setopt_array($ch, $curlOptions);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    
    if ($error) {
        error_log("Shopify API Error: " . $error);
        return ['error' => $error, 'http_code' => $httpCode];
    }
    
    if ($httpCode == 200 || $httpCode == 201) {
        return json_decode($response, true);
    } else {
        error_log("Shopify API HTTP Error {$httpCode}: " . $response);
        return ['error' => "HTTP {$httpCode}", 'http_code' => $httpCode, 'response' => $response];
    }
}

// Handle fulfillment AJAX request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
    header('Content-Type: application/json');
    
    $input = json_decode(file_get_contents('php://input'), true);
    $order_id = $input['order_id'] ?? null;
    $tracking_number = $input['tracking_number'] ?? 'TRK' . rand(10000, 99999);
    $tracking_company = $input['tracking_company'] ?? 'Standard Courier';
    $notify_customer = $input['notify_customer'] ?? true;
    
    if (!$order_id) {
        echo json_encode(['success' => false, 'message' => 'Order ID is required']);
        exit;
    }
    
    try {
        // STEP 1: Get fulfillment orders
        $fulfillmentOrders = shopifyCall($shop, $accessToken, "orders/{$order_id}/fulfillment_orders.json");
        
        if (isset($fulfillmentOrders['error']) || empty($fulfillmentOrders['fulfillment_orders'])) {
            echo json_encode(['success' => false, 'message' => 'No fulfillment orders found']);
            exit;
        }
        
        $results = [];
        $anyFulfilled = false;
        
        // STEP 2: Loop through all fulfillment orders
        foreach ($fulfillmentOrders['fulfillment_orders'] as $fo) {
            // Skip already fulfilled
            if ($fo['status'] == 'closed') {
                $results[] = [
                    'fulfillment_order_id' => $fo['id'],
                    'status' => 'skipped',
                    'message' => 'Already fulfilled'
                ];
                continue;
            }
            
            // Check if items can be fulfilled
            $hasFulfillable = false;
            foreach ($fo['line_items'] as $item) {
                if ($item['fulfillable_quantity'] > 0) {
                    $hasFulfillable = true;
                    break;
                }
            }
            
            if (!$hasFulfillable) {
                $results[] = [
                    'fulfillment_order_id' => $fo['id'],
                    'status' => 'skipped',
                    'message' => 'No fulfillable quantity'
                ];
                continue;
            }
            
            // STEP 3: Create fulfillment
            $payload = [
                "fulfillment" => [
                    "message" => "Order fulfilled via ShopFlow App",
                    "notify_customer" => $notify_customer,
                    "tracking_info" => [
                        "number" => $tracking_number,
                        "company" => $tracking_company
                    ],
                    "line_items_by_fulfillment_order" => [
                        [
                            "fulfillment_order_id" => $fo['id']
                        ]
                    ]
                ]
            ];
            
            $fulfillResponse = shopifyCall($shop, $accessToken, 'fulfillments.json', 'POST', $payload);
            
            if (isset($fulfillResponse['fulfillment'])) {
                $anyFulfilled = true;
                $results[] = [
                    'fulfillment_order_id' => $fo['id'],
                    'status' => 'fulfilled',
                    'message' => 'Successfully fulfilled',
                    'fulfillment_id' => $fulfillResponse['fulfillment']['id']
                ];
            } else {
                $results[] = [
                    'fulfillment_order_id' => $fo['id'],
                    'status' => 'failed',
                    'message' => $fulfillResponse['error'] ?? 'Unknown error',
                    'details' => $fulfillResponse
                ];
            }
        }
        
        echo json_encode([
            'success' => $anyFulfilled,
            'message' => $anyFulfilled ? 'Order fulfilled successfully' : 'No items were fulfilled',
            'results' => $results
        ]);
        
    } catch(Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// Get shop info and currency
$shopInfo = [];
$store_currency = 'INR';

try {
    $shopData = shopifyCall($shop, $accessToken, 'shop.json');
    if ($shopData && isset($shopData['shop'])) {
        $shopInfo = $shopData['shop'];
        $store_currency = $shopInfo['currency'] ?? 'INR';
    }
} catch(Exception $e) {
    error_log("Shop info error: " . $e->getMessage());
}

// Initialize variables
$orders = [];
$orderStats = [
    'total' => 0,
    'today' => 0,
    'unfulfilled' => 0,
    'fulfilled' => 0,
    'paid' => 0,
    'pending_payment' => 0,
    'cancelled' => 0
];
$total_pages = 1;
$total_orders = 0;

try {
    // Get TOTAL order count
    $countData = shopifyCall($shop, $accessToken, 'orders/count.json');
    if ($countData && isset($countData['count'])) {
        $total_orders = $countData['count'];
        $orderStats['total'] = $total_orders;
        $total_pages = ceil($total_orders / $limit);
    }
    
    // Get unfulfilled count
    $unfulfilledCount = shopifyCall($shop, $accessToken, 'orders/count.json?status=any&fulfillment_status=unfulfilled');
    if ($unfulfilledCount && isset($unfulfilledCount['count'])) {
        $orderStats['unfulfilled'] = $unfulfilledCount['count'];
    }
    
    $paidCount = shopifyCall($shop, $accessToken, 'orders/count.json?status=any&financial_status=paid');
    if ($paidCount && isset($paidCount['count'])) {
        $orderStats['paid'] = $paidCount['count'];
    }
    
    // Get orders using proper pagination with since_id
    $all_orders = [];
    $since_id = 0;
    $page_to_fetch = $page;
    
    // We need to fetch orders up to the requested page
    for ($i = 1; $i <= $page_to_fetch; $i++) {
        $endpoint = "orders.json?limit={$limit}&status=any";
        if ($since_id > 0) {
            $endpoint .= "&since_id={$since_id}";
        }
        
        $ordersData = shopifyCall($shop, $accessToken, $endpoint);
        
        if ($ordersData && isset($ordersData['orders']) && !empty($ordersData['orders'])) {
            $fetched_orders = $ordersData['orders'];
            
            // If this is the page we want, store these orders
            if ($i == $page_to_fetch) {
                $orders = $fetched_orders;
            }
            
            // Get the last order ID for next page
            if (!empty($fetched_orders)) {
                $last_order = end($fetched_orders);
                $since_id = $last_order['id'];
            }
        } else {
            break; // No more orders
        }
    }
    
    // If we couldn't get orders with since_id, fallback to simple fetch
    if (empty($orders)) {
        $simpleOrders = shopifyCall($shop, $accessToken, "orders.json?limit={$limit}&status=any");
        if ($simpleOrders && isset($simpleOrders['orders'])) {
            $orders = $simpleOrders['orders'];
        }
    }
    
    // Calculate order status counts from all orders
    $all_orders_stats = [];
    $stats_page = 1;
    $stats_since_id = 0;
    $has_more_orders = true;
    $max_pages = 20;
    
    while ($has_more_orders && $stats_page <= $max_pages) {
        $endpoint = "orders.json?limit=250&status=any";
        if ($stats_since_id > 0) {
            $endpoint .= "&since_id={$stats_since_id}";
        }
        
        $statsData = shopifyCall($shop, $accessToken, $endpoint);
        
        if ($statsData && isset($statsData['orders']) && !empty($statsData['orders'])) {
            $fetched = $statsData['orders'];
            $all_orders_stats = array_merge($all_orders_stats, $fetched);
            
            $last_order = end($fetched);
            $stats_since_id = $last_order['id'];
            $stats_page++;
            
            if (count($fetched) < 250) {
                $has_more_orders = false;
            }
        } else {
            $has_more_orders = false;
        }
    }
    
    // Reset counts
    $orderStats['today'] = 0;
    $orderStats['fulfilled'] = 0;
    $orderStats['pending_payment'] = 0;
    $orderStats['cancelled'] = 0;
    
    // Calculate counts from ALL fetched orders
    $today = date('Y-m-d');
    $order_count = 0;
    $test_count = 0;
    $draft_count = 0;
    
    foreach ($all_orders_stats as $order) {
        $is_cancelled = !empty($order['cancelled_at']);
        $is_test = $order['test'] ?? false;
        $is_draft = ($order['financial_status'] ?? '') === 'pending' && empty($order['processed_at']);
        
        if ($is_cancelled) {
            $orderStats['cancelled']++;
            continue;
        }
        
        if ($is_test || $is_draft) {
            if ($is_test) $test_count++;
            if ($is_draft) $draft_count++;
            continue;
        }
        
        $orderDate = date('Y-m-d', strtotime($order['created_at']));
        if ($orderDate === $today) {
            $orderStats['today']++;
        }
        
        if ($order['fulfillment_status'] === 'fulfilled') {
            $orderStats['fulfilled']++;
        }
        
        if (in_array($order['financial_status'] ?? '', ['pending', 'authorized', 'partially_paid'])) {
            $orderStats['pending_payment']++;
        }
        
        $order_count++;
    }
    
} catch(Exception $e) {
    error_log("Orders error: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Orders - <?php echo htmlspecialchars($shop); ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    
    <script src="https://unpkg.com/@shopify/app-bridge@3"></script>
    <script src="https://unpkg.com/@shopify/app-bridge-utils@3"></script>
    <meta name="shopify-session-token" id="shopify-session-token" content="">
    
    <script>
        if (window.top === window.self) {
            const shop = "<?= htmlspecialchars($shop) ?>";
            window.location.href =
                "https://admin.shopify.com/store/" +
                shop.replace('.myshopify.com','') +
                "/apps/<?= SHOPIFY_API_KEY ?>";
        }
    </script>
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
        
        /* Sidebar Styles */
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
            color: #f59e0b;
        }
        
        .logo-icon {
            background: linear-gradient(135deg, #f59e0b, #fbbf24);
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
            color: #f59e0b;
        }
        
        .nav-item.active {
            background: #f8fafc;
            color: #f59e0b;
            border-left-color: #f59e0b;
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
        
        /* Main Content Styles */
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
        
        .content-wrapper {
            padding: 30px;
            flex: 1;
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 40px;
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
            color: #f59e0b;
            margin-bottom: 4px;
        }
        
        .stat-value.fulfilled {
            color: #2563eb;
        }
        
        .stat-value.paid {
            color: #16a34a;
        }
        
        .stat-value.pending {
            color: #d97706;
        }
        
        .stat-value.cancelled {
            color: #ef4444;
        }
        
        .stat-label {
            font-size: 14px;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 600;
        }
        
        .stat-sub {
            font-size: 11px;
            color: #94a3b8;
            margin-top: 2px;
        }
        
        /* Pagination Styles */
        .pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 20px;
            padding: 15px 20px;
            background: white;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
        }
        
        .pagination-info {
            color: #64748b;
            font-size: 14px;
        }
        
        .pagination-controls {
            display: flex;
            gap: 8px;
        }
        
        .pagination-btn {
            padding: 8px 16px;
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            color: #1e293b;
            text-decoration: none;
            transition: all 0.2s;
            font-size: 14px;
        }
        
        .pagination-btn:hover {
            background: #f8fafc;
            border-color: #f59e0b;
            color: #f59e0b;
        }
        
        .pagination-btn.active {
            background: #f59e0b;
            color: white;
            border-color: #f59e0b;
        }
        
        .pagination-btn.disabled {
            opacity: 0.5;
            pointer-events: none;
            cursor: not-allowed;
        }
        
        /* Order Cards Styles */
        .orders-container {
            display: flex;
            flex-direction: column;
            gap: 15px;
        }
        
        .order-card {
            background: white;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            overflow: hidden;
            transition: all 0.2s;
        }
        
        .order-card:hover {
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
        }
        
        .order-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 16px 20px;
            cursor: pointer;
            background: white;
            transition: background 0.2s;
        }
        
        .order-header:hover {
            background: #f8fafc;
        }
        
        .order-header-left {
            display: flex;
            align-items: center;
            gap: 20px;
            flex: 1;
            flex-wrap: wrap;
        }
        
        .order-number-badge {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 120px;
        }
        
        .order-number-link {
            color: #3b82f6;
            font-weight: 600;
            text-decoration: none;
            font-size: 15px;
        }
        
        .order-number-link:hover {
            text-decoration: underline;
        }
        
        .customer-info {
            display: flex;
            flex-direction: column;
            min-width: 180px;
        }
        
        .customer-name {
            font-weight: 500;
            color: #1e293b;
        }
        
        .customer-email {
            font-size: 12px;
            color: #64748b;
        }
        
        .order-date {
            color: #64748b;
            font-size: 14px;
            min-width: 140px;
        }
        
        .order-total {
            font-weight: 600;
            color: #1e293b;
            min-width: 100px;
        }
        
        .order-badges {
            display: flex;
            gap: 8px;
            min-width: 160px;
        }
        
        .fulfill-btn {
            background: linear-gradient(135deg, #10b981, #059669);
            color: white;
            border: none;
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 500;
            cursor: pointer;
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        
        .fulfill-btn:hover:not(:disabled) {
            background: linear-gradient(135deg, #059669, #047857);
            transform: scale(1.02);
        }
        
        .fulfill-btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }
        
        .fulfill-btn.loading {
            opacity: 0.7;
            cursor: wait;
        }
        
        .expand-icon {
            color: #94a3b8;
            font-size: 20px;
            transition: transform 0.3s;
            margin-left: 10px;
        }
        
        .order-header.expanded .expand-icon {
            transform: rotate(180deg);
        }
        
        .order-details {
            display: none;
            padding: 20px;
            border-top: 1px solid #e2e8f0;
            background: #f8fafc;
        }
        
        .order-details.expanded {
            display: block;
        }
        
        /* Timeline Styles */
        .timeline-container {
            background: white;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 20px;
            border: 1px solid #e2e8f0;
        }
        
        .timeline-title {
            font-size: 16px;
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        
        .timeline {
            position: relative;
            padding-left: 30px;
        }
        
        .timeline::before {
            content: '';
            position: absolute;
            left: 15px;
            top: 10px;
            bottom: 10px;
            width: 2px;
            background: #e2e8f0;
        }
        
        .timeline-item {
            position: relative;
            padding-bottom: 25px;
            padding-left: 25px;
        }
        
        .timeline-item:last-child {
            padding-bottom: 0;
        }
        
        .timeline-dot {
            position: absolute;
            left: -19px;
            top: 0;
            width: 12px;
            height: 12px;
            border-radius: 50%;
            background: #cbd5e1;
            border: 2px solid white;
            box-shadow: 0 0 0 2px #cbd5e1;
        }
        
        .timeline-item.completed .timeline-dot {
            background: #10b981;
            box-shadow: 0 0 0 2px #10b981;
        }
        
        .timeline-item.current .timeline-dot {
            background: #3b82f6;
            box-shadow: 0 0 0 2px #3b82f6;
            animation: pulse 2s infinite;
        }
        
        .timeline-item.cancelled .timeline-dot {
            background: #ef4444;
            box-shadow: 0 0 0 2px #ef4444;
        }
        
        @keyframes pulse {
            0% {
                box-shadow: 0 0 0 0 rgba(59, 130, 246, 0.7);
            }
            70% {
                box-shadow: 0 0 0 6px rgba(59, 130, 246, 0);
            }
            100% {
                box-shadow: 0 0 0 0 rgba(59, 130, 246, 0);
            }
        }
        
        .timeline-content {
            background: #f8fafc;
            padding: 12px;
            border-radius: 8px;
        }
        
        .timeline-header {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 6px;
        }
        
        .timeline-icon {
            font-size: 18px;
        }
        
        .timeline-item-title {
            font-weight: 600;
            color: #1e293b;
            font-size: 14px;
        }
        
        .timeline-date {
            font-size: 11px;
            color: #64748b;
            margin-top: 4px;
        }
        
        .timeline-description {
            font-size: 12px;
            color: #64748b;
            margin-top: 4px;
        }
        
        /* Section Styles */
        .details-section {
            background: white;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 20px;
            border: 1px solid #e2e8f0;
        }
        
        .section-title {
            font-size: 16px;
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            gap: 8px;
            padding-bottom: 12px;
            border-bottom: 2px solid #f1f5f9;
        }
        
        .section-icon {
            font-size: 20px;
        }
        
        /* Label-Value pairs */
        .info-grid {
            display: grid;
            grid-template-columns: 180px 1fr;
            gap: 12px;
        }
        
        .info-row {
            display: flex;
            align-items: baseline;
        }
        
        .info-label {
            font-weight: 500;
            color: #64748b;
            width: 160px;
            font-size: 14px;
        }
        
        .info-value {
            color: #1e293b;
            font-size: 14px;
            flex: 1;
        }
        
        /* Order Items Card Style */
        .order-items-list {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        
        .order-item-card {
            background: #f8fafc;
            border-radius: 10px;
            padding: 14px;
            border: 1px solid #e2e8f0;
            transition: all 0.2s;
        }
        
        .order-item-card:hover {
            background: #f1f5f9;
            border-color: #cbd5e1;
        }
        
        .item-name {
            font-weight: 600;
            color: #1e293b;
            font-size: 14px;
            margin-bottom: 6px;
        }
        
        .item-variant {
            font-size: 12px;
            color: #64748b;
            margin-bottom: 8px;
        }
        
        .item-details {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 8px;
        }
        
        .item-price {
            color: #f59e0b;
            font-weight: 500;
            font-size: 14px;
        }
        
        .item-quantity {
            color: #64748b;
            font-size: 13px;
        }
        
        .item-total {
            font-weight: 600;
            color: #1e293b;
            font-size: 14px;
        }
        
        .item-sku {
            font-size: 11px;
            color: #94a3b8;
            margin-top: 6px;
        }
        
        .item-fulfillment {
            margin-top: 8px;
            padding-top: 8px;
            border-top: 1px solid #e2e8f0;
        }
        
        /* Badge Styles */
        .badge {
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 500;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        
        .badge-icon {
            font-size: 12px;
        }
        
        .badge-paid {
            background: #dcfce7;
            color: #16a34a;
        }
        
        .badge-pending {
            background: #fef3c7;
            color: #d97706;
        }
        
        .badge-fulfilled {
            background: #dbeafe;
            color: #2563eb;
        }
        
        .badge-unfulfilled {
            background: #ffedd5;
            color: #ea580c;
        }
        
        .badge-partial {
            background: #fef3c7;
            color: #d97706;
        }
        
        .badge-cancelled {
            background: #fee2e2;
            color: #ef4444;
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
        
        .filters {
            display: flex;
            gap: 10px;
            margin-bottom: 20px;
            flex-wrap: wrap;
        }
        
        .filter-btn {
            padding: 8px 16px;
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            color: #64748b;
            cursor: pointer;
            transition: all 0.2s;
            font-size: 13px;
        }
        
        .filter-btn:hover, .filter-btn.active {
            background: #f59e0b;
            color: white;
            border-color: #f59e0b;
        }
        
        /* Address Box */
        .address-box {
            background: #f8fafc;
            padding: 14px;
            border-radius: 8px;
            margin-top: 10px;
        }
        
        .address-box p {
            margin: 4px 0;
            font-size: 13px;
            color: #475569;
        }
        
        .same-address-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background: #dcfce7;
            color: #16a34a;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 500;
            margin-top: 8px;
        }
        
        /* Toast Notification */
        .toast {
            position: fixed;
            bottom: 20px;
            right: 20px;
            background: white;
            border-radius: 8px;
            padding: 16px 20px;
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
            border-left: 4px solid #10b981;
            z-index: 1000;
            animation: slideIn 0.3s ease;
            max-width: 400px;
        }
        
        .toast.error {
            border-left-color: #ef4444;
        }
        
        .toast-title {
            font-weight: 600;
            margin-bottom: 4px;
        }
        
        .toast-message {
            font-size: 14px;
            color: #64748b;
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
        
        /* Modal Styles */
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.5);
            z-index: 2000;
            justify-content: center;
            align-items: center;
        }
        
        .modal.active {
            display: flex;
        }
        
        .modal-content {
            background: white;
            border-radius: 16px;
            padding: 24px;
            max-width: 500px;
            width: 90%;
            max-height: 80vh;
            overflow-y: auto;
        }
        
        .modal-header {
            font-size: 20px;
            font-weight: 600;
            margin-bottom: 20px;
        }
        
        .modal-body {
            margin-bottom: 20px;
        }
        
        .form-group {
            margin-bottom: 16px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 6px;
            font-weight: 500;
            color: #1e293b;
        }
        
        .form-group input, .form-group select {
            width: 100%;
            padding: 10px;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            font-size: 14px;
        }
        
        .checkbox-group {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .checkbox-group input {
            width: auto;
        }
        
        .modal-buttons {
            display: flex;
            gap: 10px;
            justify-content: flex-end;
        }
        
        .modal-btn {
            padding: 10px 20px;
            border-radius: 8px;
            border: none;
            cursor: pointer;
            font-weight: 500;
        }
        
        .modal-btn.cancel {
            background: #e2e8f0;
            color: #1e293b;
        }
        
        .modal-btn.confirm {
            background: #10b981;
            color: white;
        }
        
        .modal-btn.confirm:hover {
            background: #059669;
        }
        
        /* Mobile Responsive */
        @media (max-width: 1024px) {
            .order-header-left {
                flex-wrap: wrap;
                gap: 10px;
            }
            
            .order-date, .order-total {
                min-width: auto;
            }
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
            }
            
            .content-wrapper {
                padding: 15px;
            }
            
            .stats-grid {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }
            
            .info-grid {
                grid-template-columns: 1fr;
                gap: 8px;
            }
            
            .info-row {
                flex-direction: column;
            }
            
            .info-label {
                width: auto;
                margin-bottom: 4px;
            }
            
            .order-header {
                flex-direction: column;
                align-items: flex-start;
                gap: 10px;
            }
            
            .order-header-left {
                width: 100%;
                flex-direction: column;
                align-items: flex-start;
            }
            
            .order-badges {
                width: 100%;
            }
            
            .expand-icon {
                align-self: flex-end;
            }
            
            .timeline {
                padding-left: 20px;
            }
            
            .timeline::before {
                left: 10px;
            }
            
            .timeline-item {
                padding-left: 20px;
            }
            
            .timeline-dot {
                left: -14px;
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
            
            .stat-value {
                font-size: 24px;
            }
            
            .pagination {
                flex-direction: column;
                gap: 15px;
                align-items: flex-start;
            }
            
            .order-item-card {
                padding: 10px;
            }
            
            .item-details {
                flex-direction: column;
                align-items: flex-start;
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
                <?php 
                    $clean_shop = str_replace('.myshopify.com', '', $shop);
                    echo htmlspecialchars($clean_shop); 
                ?>
            </div>
        </div>
        
        <div class="nav-menu">
            <a href="dashboard.php?shop=<?php echo urlencode($shop); ?>&host=<?php echo urlencode($host); ?>" class="nav-item">
                <div class="nav-icon">📊</div>
                <div class="nav-text">Dashboard</div>
            </a>
            <a href="checkout_flow.php?shop=<?php echo urlencode($shop); ?>&host=<?php echo urlencode($host); ?>" class="nav-item">
                <div class="nav-icon">🛒</div>
                <div class="nav-text">Checkout Flow</div>
            </a>
            <a href="orders.php?shop=<?php echo urlencode($shop); ?>&host=<?php echo urlencode($host); ?>" class="nav-item active">
                <div class="nav-icon">📦</div>
                <div class="nav-text">Orders</div>
            </a>
            <a href="products.php?shop=<?php echo urlencode($shop); ?>&host=<?php echo urlencode($host); ?>" class="nav-item">
                <div class="nav-icon">📚</div>
                <div class="nav-text">Products</div>
            </a>
            <a href="customers.php?shop=<?php echo urlencode($shop); ?>&host=<?php echo urlencode($host); ?>" class="nav-item">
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
            <h1 class="page-title">Order Management</h1>
            <div class="connection-status">
                ✓ Connected
            </div>
        </div>
        
        <div class="content-wrapper">
            
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($orderStats['total']); ?></div>
                    <div class="stat-label">Total Orders</div>
                    <div class="stat-sub">All time</div>
                </div>
                
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($orderStats['today']); ?></div>
                    <div class="stat-label">Today's Orders</div>
                    <div class="stat-sub">All orders</div>
                </div>
                
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($orderStats['unfulfilled']); ?></div>
                    <div class="stat-label">Unfulfilled</div>
                    <div class="stat-sub">All time</div>
                </div>
                
                <div class="stat-card">
                    <div class="stat-value fulfilled"><?php echo number_format($orderStats['fulfilled']); ?></div>
                    <div class="stat-label">Fulfilled</div>
                    <div class="stat-sub">All orders</div>
                </div>
                
                <div class="stat-card">
                    <div class="stat-value paid"><?php echo number_format($orderStats['paid']); ?></div>
                    <div class="stat-label">Paid</div>
                    <div class="stat-sub">All orders</div>
                </div>
            </div>

            <!-- Filters -->
            <div class="filters">
                <button class="filter-btn active" data-filter="all">All Orders</button>
                <button class="filter-btn" data-filter="unfulfilled">Unfulfilled</button>
                <button class="filter-btn" data-filter="fulfilled">Fulfilled</button>
                <button class="filter-btn" data-filter="paid">Paid</button>
                <button class="filter-btn" data-filter="pending">Pending</button>
                <button class="filter-btn" data-filter="cancelled">Cancelled</button>
            </div>
            
            <!-- Orders Container with Expandable Cards -->
            <div class="orders-container">
                <?php if (!empty($orders)): ?>
                    <?php foreach($orders as $order): ?>
                        <?php 
                            $is_cancelled = !empty($order['cancelled_at']);
                            $is_fulfilled = ($order['fulfillment_status'] ?? '') === 'fulfilled';
                            $customer_name = trim(($order['customer']['first_name'] ?? 'Guest') . ' ' . ($order['customer']['last_name'] ?? ''));
                            $order_id = $order['id'];
                            $subtotal = $order['subtotal_price'] ?? $order['total_price'];
                            $total_discounts = $order['total_discounts'] ?? 0;
                            $total_tax = $order['total_tax'] ?? 0;
                            $total_shipping = $order['total_shipping_price_set']['shop_money']['amount'] ?? 0;
                            $total_price = $order['total_price'];
                            
                            // Get shipping address
                            $shipping_address = $order['shipping_address'] ?? [];
                            
                            // Get payment details
                            $gateway = $order['gateway'] ?? 'Not specified';
                            $financial_status = $order['financial_status'] ?? 'pending';
                            
                            // Get fulfillment status
                            $fulfillment_status = $order['fulfillment_status'] ?? 'unfulfilled';
                            
                            // Calculate items count
                            $itemCount = 0;
                            foreach ($order['line_items'] as $item) {
                                $itemCount += $item['quantity'];
                            }
                            
                            // Get order timeline
                            $timeline = getOrderTimeline($order);
                        ?>
                        <div class="order-card" data-order-id="<?php echo $order_id; ?>" 
                             data-financial="<?php echo $financial_status; ?>"
                             data-fulfillment="<?php echo $fulfillment_status; ?>"
                             data-cancelled="<?php echo $is_cancelled ? 'true' : 'false'; ?>">
                            
                            <!-- Order Header (Always Visible) -->
                            <div class="order-header" onclick="toggleOrderDetails(this)">
                                <div class="order-header-left">
                                    <div class="order-number-badge">
                                        <a href="https://<?php echo $shop; ?>/admin/orders/<?php echo $order_id; ?>" 
                                           target="_blank" class="order-number-link" onclick="event.stopPropagation();">
                                            #<?php echo $order['order_number']; ?>
                                        </a>
                                        <?php if ($is_cancelled): ?>
                                            <span style="color: #ef4444; font-size: 11px;">(Cancelled)</span>
                                        <?php endif; ?>
                                    </div>
                                    
                                    <div class="customer-info">
                                        <span class="customer-name"><?php echo htmlspecialchars($customer_name ?: 'Guest'); ?></span>
                                        <span class="customer-email"><?php echo htmlspecialchars($order['customer']['email'] ?? 'No email'); ?></span>
                                    </div>
                                    
                                    <div class="order-date">
                                        <?php echo formatDate($order['created_at']); ?>
                                    </div>
                                    
                                    <div class="order-total">
                                        <?php echo formatPrice($total_price, $store_currency); ?>
                                    </div>
                                    
                                    <div class="order-badges">
                                        <?php 
                                            if ($is_cancelled) {
                                                echo "<span class='badge badge-cancelled'><span class='badge-icon'>❌</span> Cancelled</span>";
                                            } else {
                                                echo getPaymentBadge($financial_status);
                                                echo getFulfillmentBadge($fulfillment_status);
                                            }
                                        ?>
                                    </div>
                                </div>
                                <div style="display: flex; align-items: center; gap: 10px;">
                                    <?php if (!$is_cancelled && !$is_fulfilled && $financial_status === 'paid'): ?>
                                        <button class="fulfill-btn" onclick="event.stopPropagation(); showFulfillModal('<?php echo $order_id; ?>', '<?php echo addslashes($order['order_number']); ?>')">
                                            <span>📦</span> Fulfill Order
                                        </button>
                                    <?php endif; ?>
                                    <span class="expand-icon">▼</span>
                                </div>
                            </div>
                            
                            <!-- Order Details (Hidden by Default) -->
                            <div class="order-details">
                                <!-- 1. ORDER TIMELINE SECTION -->
                                <div class="timeline-container">
                                    <div class="timeline-title">
                                        <span>🔄</span> Order Timeline
                                    </div>
                                    <div class="timeline">
                                        <?php foreach ($timeline as $event): ?>
                                            <div class="timeline-item <?php echo $event['status']; ?>">
                                                <div class="timeline-dot"></div>
                                                <div class="timeline-content">
                                                    <div class="timeline-header">
                                                        <span class="timeline-icon"><?php echo $event['icon']; ?></span>
                                                        <span class="timeline-item-title"><?php echo htmlspecialchars($event['title']); ?></span>
                                                    </div>
                                                    <?php if ($event['date']): ?>
                                                        <div class="timeline-date"><?php echo formatDate($event['date']); ?></div>
                                                    <?php endif; ?>
                                                    <div class="timeline-description"><?php echo htmlspecialchars($event['description']); ?></div>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                
                                <!-- 2. CUSTOMER INFORMATION SECTION -->
                                <div class="details-section">
                                    <div class="section-title">
                                        <span class="section-icon">👤</span> Customer Information
                                    </div>
                                    <div class="info-grid">
                                        <div class="info-row">
                                            <div class="info-label">Name:</div>
                                            <div class="info-value"><?php echo htmlspecialchars($customer_name ?: 'Guest'); ?></div>
                                        </div>
                                        <div class="info-row">
                                            <div class="info-label">Email:</div>
                                            <div class="info-value"><?php echo htmlspecialchars($order['customer']['email'] ?? 'N/A'); ?></div>
                                        </div>
                                        <div class="info-row">
                                            <div class="info-label">Phone:</div>
                                            <div class="info-value"><?php echo htmlspecialchars($order['customer']['phone'] ?? $shipping_address['phone'] ?? 'N/A'); ?></div>
                                        </div>
                                        <div class="info-row">
                                            <div class="info-label">Accepts Marketing:</div>
                                            <div class="info-value"><?php echo ($order['customer']['accepts_marketing'] ?? false) ? 'Yes' : 'No'; ?></div>
                                        </div>
                                    </div>
                                    
                                    <?php if (!empty($shipping_address)): ?>
                                        <div style="margin-top: 20px;">
                                            <strong style="display: block; margin-bottom: 8px; color: #1e293b;">Shipping Address</strong>
                                            <div class="address-box">
                                                <p><?php echo htmlspecialchars($shipping_address['name'] ?? $customer_name); ?></p>
                                                <p><?php echo htmlspecialchars($shipping_address['address1'] ?? ''); ?></p>
                                                <?php if (!empty($shipping_address['address2'])): ?>
                                                    <p><?php echo htmlspecialchars($shipping_address['address2']); ?></p>
                                                <?php endif; ?>
                                                <p><?php echo htmlspecialchars($shipping_address['city'] ?? ''); ?>, <?php echo htmlspecialchars($shipping_address['province'] ?? ''); ?> <?php echo htmlspecialchars($shipping_address['zip'] ?? ''); ?></p>
                                                <p><?php echo htmlspecialchars($shipping_address['country'] ?? ''); ?></p>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <?php 
                                    $billing_address = $order['billing_address'] ?? [];
                                    if (!empty($billing_address)): 
                                    ?>
                                        <div style="margin-top: 15px;">
                                            <strong style="display: block; margin-bottom: 8px; color: #1e293b;">Billing Address</strong>
                                            <div class="address-box">
                                                <p><?php echo htmlspecialchars($billing_address['name'] ?? $customer_name); ?></p>
                                                <p><?php echo htmlspecialchars($billing_address['address1'] ?? ''); ?></p>
                                                <?php if (!empty($billing_address['address2'])): ?>
                                                    <p><?php echo htmlspecialchars($billing_address['address2']); ?></p>
                                                <?php endif; ?>
                                                <p><?php echo htmlspecialchars($billing_address['city'] ?? ''); ?>, <?php echo htmlspecialchars($billing_address['province'] ?? ''); ?> <?php echo htmlspecialchars($billing_address['zip'] ?? ''); ?></p>
                                                <p><?php echo htmlspecialchars($billing_address['country'] ?? ''); ?></p>
                                            </div>
                                        </div>
                                        
                                        <?php if (!empty($shipping_address) && !empty($billing_address) && 
                                            $shipping_address['address1'] == $billing_address['address1'] &&
                                            $shipping_address['city'] == $billing_address['city']): 
                                        ?>
                                            <div class="same-address-badge">
                                                <span>✓</span> Same as shipping address
                                            </div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                                
                                <!-- 3. ORDER ITEMS SECTION (Card Style) -->
                                <div class="details-section">
                                    <div class="section-title">
                                        <span class="section-icon">📦</span> Order Items (<?php echo $itemCount; ?> items)
                                    </div>
                                    <div class="order-items-list">
                                        <?php foreach ($order['line_items'] as $item): ?>
                                            <div class="order-item-card">
                                                <div class="item-name"><?php echo htmlspecialchars($item['title']); ?></div>
                                                <?php if (!empty($item['variant_title'])): ?>
                                                    <div class="item-variant"><?php echo htmlspecialchars($item['variant_title']); ?></div>
                                                <?php endif; ?>
                                                <div class="item-details">
                                                    <div class="item-price"><?php echo formatPrice($item['price'], $store_currency); ?></div>
                                                    <div class="item-quantity">× <?php echo $item['quantity']; ?></div>
                                                    <div class="item-total">= <?php echo formatPrice($item['price'] * $item['quantity'], $store_currency); ?></div>
                                                </div>
                                                <?php if (!empty($item['sku'])): ?>
                                                    <div class="item-sku">SKU: <?php echo htmlspecialchars($item['sku']); ?></div>
                                                <?php endif; ?>
                                                <div class="item-fulfillment">
                                                    <?php 
                                                        if ($item['fulfillment_status'] === 'fulfilled') {
                                                            echo "<span class='badge badge-fulfilled'><span class='badge-icon'>✅</span> Fulfilled</span>";
                                                        } elseif ($item['fulfillment_status'] === 'partial') {
                                                            echo "<span class='badge badge-partial'><span class='badge-icon'>⚠️</span> Partially Fulfilled</span>";
                                                        } else {
                                                            echo "<span class='badge badge-unfulfilled'><span class='badge-icon'>📦</span> Unfulfilled</span>";
                                                        }
                                                    ?>
                                                </div>
                                                <?php if (!empty($item['discount_allocations'])): ?>
                                                    <div style="margin-top: 8px; color: #10b981; font-size: 12px;">
                                                        <?php foreach ($item['discount_allocations'] as $discount): ?>
                                                            Discount: <?php echo formatPrice($discount['amount'], $store_currency); ?>
                                                            (<?php echo htmlspecialchars($discount['discount_application']['title'] ?? 'Discount'); ?>)
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                
                                <!-- 4. ORDER SUMMARY SECTION -->
                                <div class="details-section">
                                    <div class="section-title">
                                        <span class="section-icon">🧾</span> Order Summary
                                    </div>
                                    <div class="info-grid">
                                        <div class="info-row">
                                            <div class="info-label">Order Date:</div>
                                            <div class="info-value"><?php echo formatDate($order['created_at']); ?></div>
                                        </div>
                                        <div class="info-row">
                                            <div class="info-label">Payment Status:</div>
                                            <div class="info-value"><?php echo getPaymentBadge($financial_status); ?></div>
                                        </div>
                                        <div class="info-row">
                                            <div class="info-label">Fulfillment Status:</div>
                                            <div class="info-value"><?php echo getFulfillmentBadge($fulfillment_status); ?></div>
                                        </div>
                                        <div class="info-row">
                                            <div class="info-label">Payment Method:</div>
                                            <div class="info-value"><?php echo ucfirst(str_replace('_', ' ', htmlspecialchars($gateway))); ?></div>
                                        </div>
                                        <?php if (!empty($order['cancel_reason'])): ?>
                                            <div class="info-row">
                                                <div class="info-label">Cancel Reason:</div>
                                                <div class="info-value"><?php echo htmlspecialchars($order['cancel_reason']); ?></div>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($order['closed_at'])): ?>
                                            <div class="info-row">
                                                <div class="info-label">Closed At:</div>
                                                <div class="info-value"><?php echo formatDate($order['closed_at']); ?></div>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($order['tags'])): ?>
                                            <div class="info-row">
                                                <div class="info-label">Tags:</div>
                                                <div class="info-value">
                                                    <?php 
                                                        $tags = explode(',', $order['tags']);
                                                        foreach ($tags as $tag): 
                                                            $tag = trim($tag);
                                                            if (!empty($tag)):
                                                    ?>
                                                        <span style="display: inline-block; background: #f1f5f9; padding: 2px 8px; border-radius: 12px; font-size: 11px; margin: 2px; color: #475569;"><?php echo htmlspecialchars($tag); ?></span>
                                                    <?php 
                                                            endif;
                                                        endforeach; 
                                                    ?>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                
                                <!-- 5. FINANCIAL DETAILS SECTION -->
                                <div class="details-section">
                                    <div class="section-title">
                                        <span class="section-icon">💰</span> Financial Details
                                    </div>
                                    <div class="info-grid">
                                        <div class="info-row">
                                            <div class="info-label">Subtotal:</div>
                                            <div class="info-value"><?php echo formatPrice($subtotal, $store_currency); ?></div>
                                        </div>
                                        <?php if ($total_discounts > 0): ?>
                                            <div class="info-row">
                                                <div class="info-label">Discounts:</div>
                                                <div class="info-value">-<?php echo formatPrice($total_discounts, $store_currency); ?></div>
                                            </div>
                                        <?php endif; ?>
                                        <div class="info-row">
                                            <div class="info-label">Shipping:</div>
                                            <div class="info-value"><?php echo formatPrice($total_shipping, $store_currency); ?></div>
                                        </div>
                                        <div class="info-row">
                                            <div class="info-label">Tax:</div>
                                            <div class="info-value"><?php echo formatPrice($total_tax, $store_currency); ?></div>
                                        </div>
                                        <?php if (!empty($order['total_duties'])): ?>
                                            <div class="info-row">
                                                <div class="info-label">Duties:</div>
                                                <div class="info-value"><?php echo formatPrice($order['total_duties'], $store_currency); ?></div>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($order['discount_codes'])): ?>
                                            <div class="info-row">
                                                <div class="info-label">Discount Codes:</div>
                                                <div class="info-value">
                                                    <?php foreach ($order['discount_codes'] as $discount): ?>
                                                        <div><?php echo htmlspecialchars($discount['code']); ?>: <?php echo formatPrice($discount['amount'], $store_currency); ?></div>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                        <div class="info-row" style="margin-top: 12px; padding-top: 12px; border-top: 1px solid #e2e8f0;">
                                            <div class="info-label"><strong>Total:</strong></div>
                                            <div class="info-value"><strong><?php echo formatPrice($total_price, $store_currency); ?></strong></div>
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- Order Notes (if any) -->
                                <?php if (!empty($order['note'])): ?>
                                    <div class="details-section">
                                        <div class="section-title">
                                            <span class="section-icon">📝</span> Order Notes
                                        </div>
                                        <p style="font-size: 14px; color: #475569; line-height: 1.5;"><?php echo nl2br(htmlspecialchars($order['note'])); ?></p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    
                    <!-- Pagination Section -->
                    <?php if ($total_pages > 1): ?>
                    <div class="pagination">
                        <div class="pagination-info">
                            Showing page <?php echo $page; ?> of <?php echo $total_pages; ?> 
                            (<?php echo number_format($total_orders); ?> total orders)
                        </div>
                        
                        <div class="pagination-controls">
                            <?php if ($page > 1): ?>
                                <a href="?shop=<?php echo urlencode($shop); ?>&host=<?php echo urlencode($host); ?>&page=1" class="pagination-btn">First</a>
                                <a href="?shop=<?php echo urlencode($shop); ?>&host=<?php echo urlencode($host); ?>&page=<?php echo $page-1; ?>" class="pagination-btn">Previous</a>
                            <?php else: ?>
                                <span class="pagination-btn disabled">First</span>
                                <span class="pagination-btn disabled">Previous</span>
                            <?php endif; ?>
                            
                            <?php
                            $start_page = max(1, $page - 2);
                            $end_page = min($total_pages, $page + 2);
                            
                            for ($i = $start_page; $i <= $end_page; $i++):
                            ?>
                                <a href="?shop=<?php echo urlencode($shop); ?>&host=<?php echo urlencode($host); ?>&page=<?php echo $i; ?>" 
                                   class="pagination-btn <?php echo $i == $page ? 'active' : ''; ?>">
                                    <?php echo $i; ?>
                                </a>
                            <?php endfor; ?>
                            
                            <?php if ($page < $total_pages): ?>
                                <a href="?shop=<?php echo urlencode($shop); ?>&host=<?php echo urlencode($host); ?>&page=<?php echo $page+1; ?>" class="pagination-btn">Next</a>
                                <a href="?shop=<?php echo urlencode($shop); ?>&host=<?php echo urlencode($host); ?>&page=<?php echo $total_pages; ?>" class="pagination-btn">Last</a>
                            <?php else: ?>
                                <span class="pagination-btn disabled">Next</span>
                                <span class="pagination-btn disabled">Last</span>
                            <?php endif; ?>
                        </div>
                        
                        <div>
                            <span class="showing-text">Showing <?php echo count($orders); ?> orders</span>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                <?php else: ?>
                    <div class="empty-state">
                        <div class="empty-icon">📦</div>
                        <h3>No Orders Found</h3>
                        <p>Unable to load orders from Shopify.</p>
                        <p style="color: #f59e0b; margin-top: 10px; font-size: 14px;">
                            Total orders in store: <?php echo $total_orders; ?>
                        </p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <!-- Fulfillment Modal -->
    <div id="fulfillModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">📦 Fulfill Order #<span id="modalOrderNumber"></span></div>
            <div class="modal-body">
                <div class="form-group">
                    <label>Tracking Number</label>
                    <input type="text" id="trackingNumber" placeholder="e.g., TRK123456789" value="TRK<?php echo rand(10000, 99999); ?>">
                </div>
                <div class="form-group">
                    <label>Shipping Carrier</label>
                    <select id="trackingCompany">
                        <option value="Standard Courier">Standard Courier</option>
                        <option value="DHL">DHL</option>
                        <option value="FedEx">FedEx</option>
                        <option value="UPS">UPS</option>
                        <option value="USPS">USPS</option>
                        <option value="Blue Dart">Blue Dart</option>
                        <option value="DTDC">DTDC</option>
                        <option value="Delhivery">Delhivery</option>
                        <option value="India Post">India Post</option>
                    </select>
                </div>
                <div class="form-group checkbox-group">
                    <input type="checkbox" id="notifyCustomer" checked>
                    <label>Notify customer via email</label>
                </div>
            </div>
            <div class="modal-buttons">
                <button class="modal-btn cancel" onclick="closeFulfillModal()">Cancel</button>
                <button class="modal-btn confirm" onclick="processFulfillment()">Confirm Fulfillment</button>
            </div>
        </div>
    </div>
    
    <!-- Shopify App Bridge Script -->
    <script>
        var AppBridge = window['app-bridge'];
        var actions = AppBridge.actions;
        var AppBridgeUtils = window['app-bridge-utils'];
        var getSessionToken = AppBridgeUtils.getSessionToken;
        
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
            title: 'Orders - <?php echo APP_NAME; ?>'
        });
        
        async function initializeShopifyApp() {
            try {
                const token = await getSessionToken(app);
                const tokenMeta = document.getElementById('shopify-session-token');
                if (tokenMeta) {
                    tokenMeta.content = token;
                }
                localStorage.setItem('shopify_session_token', token);
                
                document.querySelectorAll('form').forEach(form => {
                    let tokenInput = form.querySelector('input[name="shopify_session_token"]');
                    if (!tokenInput) {
                        tokenInput = document.createElement('input');
                        tokenInput.type = 'hidden';
                        tokenInput.name = 'shopify_session_token';
                        form.appendChild(tokenInput);
                    }
                    tokenInput.value = token;
                });
                
                console.log('<?php echo APP_NAME; ?> v<?php echo APP_VERSION; ?> initialized');
                
            } catch (error) {
                console.error('Shopify App Bridge initialization error:', error);
            }
        }
        
        document.addEventListener('DOMContentLoaded', initializeShopifyApp);
    </script>
    
    <script>
        let currentOrderId = null;
        
        // Toggle order details
        function toggleOrderDetails(header) {
            header.classList.toggle('expanded');
            const details = header.nextElementSibling;
            details.classList.toggle('expanded');
        }
        
        // Show toast notification
        function showToast(message, isError = false) {
            const toast = document.createElement('div');
            toast.className = 'toast' + (isError ? ' error' : '');
            toast.innerHTML = `
                <div class="toast-title">${isError ? '❌ Error' : '✅ Success'}</div>
                <div class="toast-message">${message}</div>
            `;
            document.body.appendChild(toast);
            setTimeout(() => toast.remove(), 5000);
        }
        
        // Show fulfillment modal
        function showFulfillModal(orderId, orderNumber) {
            currentOrderId = orderId;
            document.getElementById('modalOrderNumber').textContent = orderNumber;
            document.getElementById('trackingNumber').value = 'TRK' + Math.floor(Math.random() * 90000) + 10000;
            document.getElementById('fulfillModal').classList.add('active');
        }
        
        // Close fulfillment modal
        function closeFulfillModal() {
            document.getElementById('fulfillModal').classList.remove('active');
            currentOrderId = null;
        }
        
        // Process fulfillment
        async function processFulfillment() {
            if (!currentOrderId) return;
            
            const trackingNumber = document.getElementById('trackingNumber').value.trim();
            const trackingCompany = document.getElementById('trackingCompany').value;
            const notifyCustomer = document.getElementById('notifyCustomer').checked;
            
            if (!trackingNumber) {
                showToast('Please enter a tracking number', true);
                return;
            }
            
            // Disable button and show loading
            const confirmBtn = document.querySelector('.modal-btn.confirm');
            const originalText = confirmBtn.textContent;
            confirmBtn.textContent = 'Processing...';
            confirmBtn.disabled = true;
            
            try {
                const response = await fetch(window.location.href, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: JSON.stringify({
                        order_id: currentOrderId,
                        tracking_number: trackingNumber,
                        tracking_company: trackingCompany,
                        notify_customer: notifyCustomer
                    })
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showToast(result.message);
                    // Refresh the page after 2 seconds to show updated status
                    setTimeout(() => {
                        window.location.reload();
                    }, 2000);
                } else {
                    showToast(result.message, true);
                }
                
                closeFulfillModal();
                
            } catch (error) {
                console.error('Fulfillment error:', error);
                showToast('Failed to fulfill order: ' + error.message, true);
            } finally {
                confirmBtn.textContent = originalText;
                confirmBtn.disabled = false;
            }
        }
        
        // Filter orders
        document.addEventListener('DOMContentLoaded', function() {
            const filterButtons = document.querySelectorAll('.filter-btn');
            const orderCards = document.querySelectorAll('.order-card');
            
            filterButtons.forEach(button => {
                button.addEventListener('click', function() {
                    filterButtons.forEach(btn => btn.classList.remove('active'));
                    this.classList.add('active');
                    
                    const filter = this.dataset.filter;
                    
                    orderCards.forEach(card => {
                        const financial = card.dataset.financial;
                        const fulfillment = card.dataset.fulfillment;
                        const cancelled = card.dataset.cancelled === 'true';
                        
                        let showCard = true;
                        
                        switch(filter) {
                            case 'all':
                                showCard = true;
                                break;
                            case 'unfulfilled':
                                showCard = !cancelled && fulfillment === 'unfulfilled';
                                break;
                            case 'fulfilled':
                                showCard = !cancelled && fulfillment === 'fulfilled';
                                break;
                            case 'paid':
                                showCard = !cancelled && financial === 'paid';
                                break;
                            case 'pending':
                                showCard = !cancelled && ['pending', 'authorized', 'partially_paid'].includes(financial);
                                break;
                            case 'cancelled':
                                showCard = cancelled;
                                break;
                            default:
                                showCard = true;
                        }
                        
                        card.style.display = showCard ? '' : 'none';
                    });
                });
            });
            
            // Close modal when clicking outside
            window.onclick = function(event) {
                const modal = document.getElementById('fulfillModal');
                if (event.target === modal) {
                    closeFulfillModal();
                }
            }
            
            // Open details if URL has hash
            if (window.location.hash) {
                const orderId = window.location.hash.replace('#order-', '');
                const orderCard = document.querySelector(`.order-card[data-order-id="${orderId}"]`);
                if (orderCard) {
                    const header = orderCard.querySelector('.order-header');
                    toggleOrderDetails(header);
                }
            }
        });
    </script>
</body>
</html>
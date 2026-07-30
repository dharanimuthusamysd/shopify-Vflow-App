<?php
// checkout_flow.php - IMPROVED Checkout Flow Analytics with Expandable Details
session_start();

// Function to format price with currency symbol
function formatPrice($price, $currency = 'INR') {
    $symbols = [
        'INR' => '₹', 'USD' => '$', 'EUR' => '€', 'GBP' => '£',
        'CAD' => 'C$', 'AUD' => 'A$', 'JPY' => '¥', 'CNY' => '¥'
    ];
    
    $symbol = $symbols[$currency] ?? '₹';
    return $symbol . number_format($price, 2);
}

// Function to format time ago
function timeAgo($datetime) {
    $time = strtotime($datetime);
    $now = time();
    $diff = $now - $time;
    
    if ($diff < 60) return $diff . ' seconds ago';
    if ($diff < 3600) return floor($diff / 60) . ' minutes ago';
    if ($diff < 86400) return floor($diff / 3600) . ' hours ago';
    if ($diff < 604800) return floor($diff / 86400) . ' days ago';
    return date('M d, Y', $time);
}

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

// Get shop data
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

// Get shop info for currency
$shopInfo = [];
$store_currency = 'INR';
try {
    $ch = curl_init("https://{$shop}/admin/api/2024-01/shop.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $shopInfo = json_decode($response, true)['shop'] ?? [];
        $store_currency = $shopInfo['currency'] ?? 'INR';
    }
    curl_close($ch);
} catch(Exception $e) {
    error_log("Shop info error: " . $e->getMessage());
}

// ============ FETCH LIVE DATA FROM SHOPIFY API ============
$abandoned_checkouts = [];
$recovered_checkouts = [];
$checkoutStats = [
    'abandoned_carts' => 0,
    'total_potential_revenue' => 0,
    'recovered_carts' => 0,
    'recovered_revenue' => 0,
    'checkout_conversion' => 0,
    'avg_checkout_value' => 0
];

try {
    // Get ALL checkouts from Shopify API (both abandoned and completed)
    $ch = curl_init("https://{$shop}/admin/api/2024-01/checkouts.json?limit=250");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    
    if ($response) {
        $data = json_decode($response, true);
        $all_checkouts = $data['checkouts'] ?? [];
        
        // Separate abandoned vs recovered
        foreach ($all_checkouts as $checkout) {
            if (empty($checkout['completed_at'])) {
                // Abandoned checkout
                $abandoned_checkouts[] = $checkout;
                $checkoutStats['abandoned_carts']++;
                $checkoutStats['total_potential_revenue'] += floatval($checkout['total_price'] ?? 0);
            } else {
                // Recovered checkout (converted to order)
                $recovered_checkouts[] = $checkout;
                $checkoutStats['recovered_carts']++;
                $checkoutStats['recovered_revenue'] += floatval($checkout['total_price'] ?? 0);
            }
        }
    }
    curl_close($ch);
    
    // Calculate conversion rate
    $total_carts = $checkoutStats['abandoned_carts'] + $checkoutStats['recovered_carts'];
    if ($total_carts > 0) {
        $checkoutStats['checkout_conversion'] = round(($checkoutStats['recovered_carts'] / $total_carts) * 100, 1);
    }
    
    if ($checkoutStats['abandoned_carts'] > 0) {
        $checkoutStats['avg_checkout_value'] = $checkoutStats['total_potential_revenue'] / $checkoutStats['abandoned_carts'];
    }
    
} catch(Exception $e) {
    error_log("Checkout flow API error: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Abandoned Checkouts - <?php echo htmlspecialchars(str_replace('.myshopify.com', '', $shop)); ?></title>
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
            color: #8b5cf6;
        }
        
        .logo-icon {
            background: linear-gradient(135deg, #8b5cf6, #a78bfa);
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
            color: #8b5cf6;
        }
        
        .nav-item.active {
            background: #f8fafc;
            color: #8b5cf6;
            border-left-color: #8b5cf6;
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
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            margin-bottom: 40px;
        }
        
        .stat-card {
            background: white;
            border-radius: 12px;
            padding: 25px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            border: 1px solid #e2e8f0;
        }
        
        .stat-value {
            font-size: 36px;
            font-weight: 700;
            color: #8b5cf6;
            margin-bottom: 8px;
        }
        
        .stat-label {
            font-size: 14px;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 600;
        }
        
        .stat-sub {
            font-size: 13px;
            color: #10b981;
            margin-top: 8px;
        }
        
        .section-title {
            font-size: 20px;
            font-weight: 600;
            color: #1e293b;
            margin: 30px 0 20px 0;
            padding-bottom: 10px;
            border-bottom: 2px solid #e2e8f0;
        }
        
        .search-box {
            width: 100%;
            padding: 12px 16px;
            margin-bottom: 20px;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            font-size: 14px;
            transition: all 0.2s;
        }
        
        .search-box:focus {
            outline: none;
            border-color: #8b5cf6;
            box-shadow: 0 0 0 3px rgba(139, 92, 246, 0.1);
        }
        
        .table-container {
            background: white;
            border-radius: 12px;
            overflow-x: auto;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            margin-bottom: 30px;
        }
        
        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 800px;
        }
        
        th {
            background: #f8fafc;
            padding: 16px 20px;
            text-align: left;
            font-weight: 600;
            color: #475569;
            border-bottom: 1px solid #e2e8f0;
            font-size: 13px;
        }
        
        td {
            padding: 16px 20px;
            border-bottom: 1px solid #f1f5f9;
            font-size: 14px;
        }
        
        tr {
            cursor: pointer;
            transition: background 0.2s;
        }
        
        tr:hover {
            background: #f8fafc;
        }
        
        /* Expandable Row Styles */
        .details-row {
            background: #f9fafb;
            display: none;
        }
        
        .details-row.show {
            display: table-row;
        }
        
        .details-cell {
            padding: 0 !important;
        }
        
        .checkout-details {
            padding: 25px 30px;
            background: #ffffff;
            border-top: 1px solid #e2e8f0;
            border-bottom: 1px solid #e2e8f0;
        }
        
        .details-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(350px, 1fr));
            gap: 25px;
        }
        
        .details-section {
            background: #f9fafb;
            border-radius: 10px;
            padding: 18px;
            border: 1px solid #e2e8f0;
        }
        
        .details-section h4 {
            font-size: 15px;
            font-weight: 700;
            color: #1e293b;
            margin-bottom: 15px;
            padding-bottom: 8px;
            border-bottom: 2px solid #8b5cf6;
            display: inline-block;
        }
        
        .details-section .section-icon {
            font-size: 18px;
            margin-right: 8px;
        }
        
        .detail-item {
            margin-bottom: 10px;
            display: flex;
            align-items: flex-start;
            gap: 10px;
            font-size: 13px;
        }
        
        .detail-label {
            font-weight: 600;
            color: #64748b;
            min-width: 100px;
        }
        
        .detail-value {
            color: #1e293b;
            flex: 1;
        }
        
        .product-item {
            background: white;
            padding: 10px;
            margin-bottom: 8px;
            border-radius: 6px;
            border: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .product-info {
            flex: 1;
        }
        
        .product-name {
            font-weight: 600;
            color: #1e293b;
            font-size: 13px;
        }
        
        .product-variant {
            font-size: 11px;
            color: #64748b;
            margin-top: 2px;
        }
        
        .product-quantity {
            font-size: 12px;
            color: #475569;
            margin-left: 10px;
        }
        
        .product-price {
            font-weight: 600;
            color: #059669;
            font-size: 13px;
        }
        
        .price-breakdown {
            background: white;
            border-radius: 8px;
            padding: 12px;
        }
        
        .price-line {
            display: flex;
            justify-content: space-between;
            padding: 6px 0;
            font-size: 13px;
        }
        
        .price-line.total {
            font-weight: 700;
            color: #1e293b;
            border-top: 1px solid #e2e8f0;
            margin-top: 6px;
            padding-top: 10px;
            font-size: 15px;
        }
        
        .discount-badge {
            background: #fef3c7;
            color: #d97706;
            padding: 4px 8px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
        }
        
        .location-summary {
            display: flex;
            gap: 15px;
            flex-wrap: wrap;
            margin-top: 10px;
        }
        
        .location-chip {
            background: #e0e7ff;
            color: #4338ca;
            padding: 4px 10px;
            border-radius: 15px;
            font-size: 12px;
            font-weight: 500;
        }
        
        .badge {
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 500;
            display: inline-block;
        }
        
        .badge-abandoned {
            background: #fee2e2;
            color: #dc2626;
        }
        
        .badge-abandoned::before {
            content: "⚠️ ";
        }
        
        .badge-recovered {
            background: #dcfce7;
            color: #16a34a;
        }
        
        .badge-recovered::before {
            content: "✅ ";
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
        
        .revenue-badge {
            font-weight: 700;
            color: #059669;
            background: #ecfdf5;
            padding: 4px 10px;
            border-radius: 6px;
            display: inline-block;
            font-size: 14px;
        }
        
        .checkout-link {
            color: #3b82f6;
            text-decoration: none;
            font-weight: 500;
        }
        
        .checkout-link:hover {
            text-decoration: underline;
        }
        
        .customer-email {
            font-size: 12px;
            color: #64748b;
        }
        
        .item-names {
            font-size: 13px;
            line-height: 1.4;
            max-width: 300px;
        }
        
        .item-summary {
            color: #64748b;
            font-size: 11px;
            margin-top: 4px;
        }
        
        .expand-icon {
            font-size: 12px;
            color: #8b5cf6;
            transition: transform 0.2s;
        }
        
        tr.expanded .expand-icon {
            transform: rotate(180deg);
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
            
            .main-content {
                margin-left: 70px;
            }
            
            .details-grid {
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
                <div class="logo-icon">📊</div>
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
            <a href="dashboard.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item">
                <div class="nav-icon">📊</div>
                <div class="nav-text">Dashboard</div>
            </a>
            <a href="checkout_flow.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item active">
                <div class="nav-icon">🛒</div>
                <div class="nav-text">Checkout Flow</div>
            </a>
            <a href="orders.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item">
                <div class="nav-icon">📦</div>
                <div class="nav-text">Orders</div>
            </a>
            <a href="products.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item">
                <div class="nav-icon">📚</div>
                <div class="nav-text">Products</div>
            </a>
            <a href="customers.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item">
                <div class="nav-icon">👤</div>
                <div class="nav-text">Customers</div>
            </a>
        </div>
        
        <div class="sidebar-footer">
            ShopFlow v1.0
        </div>
    </div>
    
    <!-- Main Content -->
    <div class="main-content">
        <div class="top-header">
            <h1 class="page-title">🛒 Abandoned Checkouts</h1>
            <div class="connection-status">✓ Connected</div>
        </div>
        
        <div class="content-wrapper">
            <!-- Stats Cards -->
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($checkoutStats['abandoned_carts']); ?></div>
                    <div class="stat-label">Abandoned Carts</div>
                    <div class="stat-sub"><?php echo formatPrice($checkoutStats['total_potential_revenue'], $store_currency); ?> potential revenue</div>
                </div>
                
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($checkoutStats['recovered_carts']); ?></div>
                    <div class="stat-label">Recovered Carts</div>
                    <div class="stat-sub"><?php echo formatPrice($checkoutStats['recovered_revenue'], $store_currency); ?> recovered revenue</div>
                </div>
                
                <div class="stat-card">
                    <div class="stat-value"><?php echo $checkoutStats['checkout_conversion']; ?>%</div>
                    <div class="stat-label">Recovery Rate</div>
                    <div class="stat-sub"><?php echo $checkoutStats['recovered_carts']; ?> of <?php echo $checkoutStats['abandoned_carts'] + $checkoutStats['recovered_carts']; ?> total</div>
                </div>
                
                <div class="stat-card">
                    <div class="stat-value"><?php echo formatPrice($checkoutStats['avg_checkout_value'], $store_currency); ?></div>
                    <div class="stat-label">Avg. Cart Value</div>
                    <div class="stat-sub">Per checkout attempt</div>
                </div>
            </div>
            
            <!-- Search Bar -->
            <input type="text" id="searchCheckouts" class="search-box" 
                   placeholder="🔍 Search by customer name or email..." 
                   onkeyup="filterCheckouts()">
            
            <!-- Abandoned Carts Section with Expandable Details -->
            <h2 class="section-title">Recent Abandoned Carts (<?php echo count($abandoned_checkouts); ?>)</h2>
            <div class="table-container">
                <?php if (!empty($abandoned_checkouts)): ?>
                    <table id="checkoutsTable">
                        <thead>
                            <tr>
                                <th style="width: 30px"></th>
                                <th>Checkout ID</th>
                                <th>Customer / Location</th>
                                <th>Items Summary</th>
                                <th>Total</th>
                                <th>Date</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($abandoned_checkouts as $index => $checkout): 
                                // Extract customer data
                                $customerName = trim(($checkout['customer']['first_name'] ?? '') . ' ' . ($checkout['customer']['last_name'] ?? ''));
                                $customerEmail = $checkout['email'] ?? $checkout['customer']['email'] ?? '';
                                $customerPhone = $checkout['phone'] ?? $checkout['customer']['phone'] ?? '';
                                
                                // Extract address
                                $shippingAddress = $checkout['shipping_address'] ?? [];
                                $fullAddress = '';
                                if ($shippingAddress) {
                                    $addressParts = [
                                        $shippingAddress['address1'] ?? '',
                                        $shippingAddress['address2'] ?? '',
                                        $shippingAddress['city'] ?? '',
                                        $shippingAddress['province'] ?? '',
                                        $shippingAddress['zip'] ?? '',
                                        $shippingAddress['country'] ?? ''
                                    ];
                                    $fullAddress = implode(', ', array_filter($addressParts));
                                }
                                
                                // Extract discount info
                                $discountCode = '';
                                $discountAmount = 0;
                                if (!empty($checkout['discount_codes'])) {
                                    $discountCode = $checkout['discount_codes'][0]['code'] ?? '';
                                    $discountAmount = floatval($checkout['discount_codes'][0]['amount'] ?? 0);
                                }
                                
                                // Extract payment info
                                $paymentMethod = $checkout['payment_gateway_names'][0] ?? 'Not selected';
                                $paymentStatus = $checkout['payment_processing_error_message'] ?? 'Pending';
                                
                                // Calculate time ago
                                $timeAgo = timeAgo($checkout['created_at'] ?? date('Y-m-d H:i:s'));
                                
                                // Get location summary
                                $city = $shippingAddress['city'] ?? $checkout['billing_address']['city'] ?? 'Unknown';
                                $country = $shippingAddress['country'] ?? $checkout['billing_address']['country'] ?? 'Unknown';
                                
                                // Calculate total items
                                $totalItems = 0;
                                foreach ($checkout['line_items'] as $item) {
                                    $totalItems += $item['quantity'];
                                }
                            ?>
                                <tr class="checkout-row" 
                                    data-checkout-id="<?php echo $index; ?>"
                                    data-customer="<?php echo strtolower(htmlspecialchars($customerName)); ?>"
                                    data-email="<?php echo strtolower(htmlspecialchars($customerEmail)); ?>"
                                    onclick="toggleDetails(<?php echo $index; ?>)">
                                    <td class="expand-icon">▼</td>
                                    <td>
                                        <a href="https://<?php echo $shop; ?>/admin/checkouts/<?php echo $checkout['id']; ?>" 
                                           target="_blank" class="checkout-link" onclick="event.stopPropagation()">
                                            #<?php echo substr($checkout['id'] ?? '', -8); ?>
                                        </a>
                                    </td>
                                    <td>
                                        <div style="font-weight: 500;">
                                            <?php echo htmlspecialchars($customerName ?: 'Guest'); ?>
                                        </div>
                                        <div class="customer-email">
                                            <?php echo htmlspecialchars($customerEmail ?: 'No email'); ?>
                                        </div>
                                        <div class="location-summary" style="margin-top: 5px;">
                                            <span class="location-chip">📍 <?php echo htmlspecialchars($city); ?></span>
                                            <span class="location-chip">🌍 <?php echo htmlspecialchars($country); ?></span>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="item-names">
                                            <?php 
                                                $items = [];
                                                foreach ($checkout['line_items'] as $item) {
                                                    $items[] = $item['title'] . ' x' . $item['quantity'];
                                                }
                                                echo implode(', ', array_slice($items, 0, 2));
                                                if (count($items) > 2) {
                                                    echo ' +' . (count($items) - 2) . ' more';
                                                }
                                            ?>
                                        </div>
                                        <div class="item-summary">
                                            🛍️ <?php echo $totalItems; ?> item<?php echo $totalItems != 1 ? 's' : ''; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="revenue-badge">
                                            <?php echo formatPrice($checkout['total_price'] ?? 0, $store_currency); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div><?php echo date('M d, Y', strtotime($checkout['created_at'] ?? 'now')); ?></div>
                                        <small style="color: #64748b;"><?php echo $timeAgo; ?></small>
                                    </td>
                                    <td>
                                        <span class="badge badge-abandoned">Abandoned</span>
                                    </td>
                                </tr>
                                <tr class="details-row" id="details-<?php echo $index; ?>">
                                    <td colspan="7" class="details-cell">
                                        <div class="checkout-details">
                                            <div class="details-grid">
                                                <!-- 1. Customer Details Section -->
                                                <div class="details-section">
                                                    <h4>
                                                        <span class="section-icon">👤</span>
                                                        Customer Details
                                                    </h4>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Name:</span>
                                                        <span class="detail-value"><?php echo htmlspecialchars($customerName ?: 'Guest'); ?></span>
                                                    </div>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Email:</span>
                                                        <span class="detail-value"><?php echo htmlspecialchars($customerEmail ?: 'Not provided'); ?></span>
                                                    </div>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Phone:</span>
                                                        <span class="detail-value"><?php echo htmlspecialchars($customerPhone ?: 'Not provided'); ?></span>
                                                    </div>
                                                </div>
                                                
                                                <!-- 2. Address Section -->
                                                <div class="details-section">
                                                    <h4>
                                                        <span class="section-icon">📍</span>
                                                        Shipping Address
                                                    </h4>
                                                    <?php if ($fullAddress): ?>
                                                        <div class="detail-item">
                                                            <span class="detail-label">Address:</span>
                                                            <span class="detail-value"><?php echo nl2br(htmlspecialchars($fullAddress)); ?></span>
                                                        </div>
                                                    <?php else: ?>
                                                        <div class="detail-item">
                                                            <span class="detail-value" style="color: #94a3b8;">No address provided</span>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                                
                                                <!-- 3. Product Details Section (VERY IMPORTANT) -->
                                                <div class="details-section">
                                                    <h4>
                                                        <span class="section-icon">🛒</span>
                                                        Products (<?php echo count($checkout['line_items']); ?> items)
                                                    </h4>
                                                    <?php foreach($checkout['line_items'] as $item): ?>
                                                        <div class="product-item">
                                                            <div class="product-info">
                                                                <div class="product-name">
                                                                    <?php echo htmlspecialchars($item['title']); ?>
                                                                </div>
                                                                <?php if (!empty($item['variant_title'])): ?>
                                                                    <div class="product-variant">
                                                                        📏 <?php echo htmlspecialchars($item['variant_title']); ?>
                                                                    </div>
                                                                <?php endif; ?>
                                                                <div class="product-quantity">
                                                                    Quantity: <?php echo $item['quantity']; ?>
                                                                </div>
                                                            </div>
                                                            <div class="product-price">
                                                                <?php echo formatPrice($item['price'] ?? 0, $store_currency); ?> each
                                                                <br>
                                                                <small style="font-size: 11px; color: #059669;">
                                                                    Total: <?php echo formatPrice(($item['price'] ?? 0) * $item['quantity'], $store_currency); ?>
                                                                </small>
                                                            </div>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                                
                                                <!-- 4. Price Breakdown Section -->
                                                <div class="details-section">
                                                    <h4>
                                                        <span class="section-icon">💰</span>
                                                        Price Breakdown
                                                    </h4>
                                                    <div class="price-breakdown">
                                                        <div class="price-line">
                                                            <span>Subtotal:</span>
                                                            <strong><?php echo formatPrice($checkout['subtotal_price'] ?? 0, $store_currency); ?></strong>
                                                        </div>
                                                        <div class="price-line">
                                                            <span>Shipping:</span>
                                                            <strong><?php echo formatPrice($checkout['shipping_line']['price'] ?? 0, $store_currency); ?></strong>
                                                        </div>
                                                        <div class="price-line">
                                                            <span>Taxes:</span>
                                                            <strong><?php echo formatPrice($checkout['total_tax'] ?? 0, $store_currency); ?></strong>
                                                        </div>
                                                        <?php if ($discountAmount > 0): ?>
                                                        <div class="price-line" style="color: #d97706;">
                                                            <span>Discount:</span>
                                                            <strong>- <?php echo formatPrice($discountAmount, $store_currency); ?></strong>
                                                        </div>
                                                        <?php endif; ?>
                                                        <div class="price-line total">
                                                            <span>Total:</span>
                                                            <strong><?php echo formatPrice($checkout['total_price'] ?? 0, $store_currency); ?></strong>
                                                        </div>
                                                    </div>
                                                </div>
                                                
                                                <!-- 5. Discount Info -->
                                                <div class="details-section">
                                                    <h4>
                                                        <span class="section-icon">🎟️</span>
                                                        Discount Information
                                                    </h4>
                                                    <?php if ($discountCode): ?>
                                                        <div class="detail-item">
                                                            <span class="detail-label">Coupon Code:</span>
                                                            <span class="detail-value">
                                                                <span class="discount-badge"><?php echo htmlspecialchars($discountCode); ?></span>
                                                            </span>
                                                        </div>
                                                        <div class="detail-item">
                                                            <span class="detail-label">Discount Amount:</span>
                                                            <span class="detail-value">- <?php echo formatPrice($discountAmount, $store_currency); ?></span>
                                                        </div>
                                                    <?php else: ?>
                                                        <div class="detail-item">
                                                            <span class="detail-value" style="color: #94a3b8;">No discount applied</span>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                                
                                                <!-- 6. Payment Info -->
                                                <div class="details-section">
                                                    <h4>
                                                        <span class="section-icon">💳</span>
                                                        Payment Information
                                                    </h4>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Method:</span>
                                                        <span class="detail-value"><?php echo htmlspecialchars($paymentMethod); ?></span>
                                                    </div>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Status:</span>
                                                        <span class="detail-value" style="color: #dc2626;">
                                                            ⚠️ <?php echo htmlspecialchars($paymentStatus); ?>
                                                        </span>
                                                    </div>
                                                </div>
                                                
                                                <!-- 7. Checkout Status -->
                                                <div class="details-section">
                                                    <h4>
                                                        <span class="section-icon">🚚</span>
                                                        Checkout Status
                                                    </h4>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Status:</span>
                                                        <span class="detail-value">
                                                            <span class="badge badge-abandoned">Abandoned</span>
                                                        </span>
                                                    </div>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Time:</span>
                                                        <span class="detail-value">⏰ <?php echo $timeAgo; ?></span>
                                                    </div>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Created:</span>
                                                        <span class="detail-value"><?php echo date('F d, Y h:i A', strtotime($checkout['created_at'] ?? 'now')); ?></span>
                                                    </div>
                                                </div>
                                                
                                                <!-- 8. Cart Summary -->
                                                <div class="details-section">
                                                    <h4>
                                                        <span class="section-icon">🧠</span>
                                                        Cart Summary
                                                    </h4>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Total Items:</span>
                                                        <span class="detail-value">🛍️ <?php echo $totalItems; ?> item<?php echo $totalItems != 1 ? 's' : ''; ?></span>
                                                    </div>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Total Value:</span>
                                                        <span class="detail-value">💰 <?php echo formatPrice($checkout['total_price'] ?? 0, $store_currency); ?></span>
                                                    </div>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Unique Products:</span>
                                                        <span class="detail-value">📦 <?php echo count($checkout['line_items']); ?> product type(s)</span>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div class="empty-state">
                        <div class="empty-icon">🎉</div>
                        <h3>No Abandoned Carts!</h3>
                        <p>Great job! No abandoned checkouts found in your store</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <script>
        // Toggle expandable details
        function toggleDetails(index) {
            const detailsRow = document.getElementById('details-' + index);
            const parentRow = detailsRow.previousElementSibling;
            
            if (detailsRow.classList.contains('show')) {
                detailsRow.classList.remove('show');
                parentRow.classList.remove('expanded');
            } else {
                // Close all other open details
                document.querySelectorAll('.details-row.show').forEach(row => {
                    row.classList.remove('show');
                    if (row.previousElementSibling) {
                        row.previousElementSibling.classList.remove('expanded');
                    }
                });
                
                detailsRow.classList.add('show');
                parentRow.classList.add('expanded');
                
                // Scroll to make details visible
                detailsRow.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        }
        
        // Search functionality
        function filterCheckouts() {
            const input = document.getElementById('searchCheckouts');
            const filter = input.value.toLowerCase();
            const rows = document.querySelectorAll('.checkout-row');
            
            rows.forEach(row => {
                const customer = row.getAttribute('data-customer') || '';
                const email = row.getAttribute('data-email') || '';
                const index = row.getAttribute('data-checkout-id');
                const detailsRow = document.getElementById('details-' + index);
                
                if (customer.includes(filter) || email.includes(filter)) {
                    row.style.display = '';
                    if (detailsRow) detailsRow.style.display = '';
                } else {
                    row.style.display = 'none';
                    if (detailsRow) {
                        detailsRow.classList.remove('show');
                        detailsRow.style.display = 'none';
                    }
                }
            });
        }
        
        // Prevent row click when clicking on links inside
        document.querySelectorAll('.checkout-link').forEach(link => {
            link.addEventListener('click', (e) => {
                e.stopPropagation();
            });
        });
    </script>
    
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
            title: 'Abandoned Checkouts - <?php echo APP_NAME; ?>'
        });
        
        async function initializeShopifyApp() {
            try {
                const token = await getSessionToken(app);
                const tokenMeta = document.getElementById('shopify-session-token');
                if (tokenMeta) {
                    tokenMeta.content = token;
                }
                localStorage.setItem('shopify_session_token', token);
                console.log('<?php echo APP_NAME; ?> checkout flow initialized');
            } catch (error) {
                console.error('Shopify App Bridge initialization error:', error);
            }
        }
        
        document.addEventListener('DOMContentLoaded', initializeShopifyApp);
    </script>
</body>
</html>
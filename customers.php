<?php
// customers.php - Advanced Customer Management with Expandable Details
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

// Function to format price with currency
function formatPrice($price, $currency = 'INR') {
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
    return $symbol . number_format($price, 2);
}

// Function to get customer orders
function getCustomerOrders($customerId, $accessToken, $shop) {
    $orders = [];
    try {
        $ch = curl_init("https://{$shop}/admin/api/2024-01/orders.json?customer_id={$customerId}&limit=5&status=any");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
        ]);
        $response = curl_exec($ch);
        if ($response) {
            $data = json_decode($response, true);
            $orders = $data['orders'] ?? [];
        }
        curl_close($ch);
    } catch(Exception $e) {
        error_log("Error fetching customer orders: " . $e->getMessage());
    }
    return $orders;
}

// Get customers from Shopify API
$customers = [];
$customerStats = [
    'total' => 0,
    'new_today' => 0,
    'total_spent' => 0
];

try {
    // Get customer count
    $ch = curl_init("https://{$shop}/admin/api/2024-01/customers/count.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $data = json_decode($response, true);
        $customerStats['total'] = $data['count'] ?? 0;
    }
    curl_close($ch);
    
    // Get customers with more details
    $ch = curl_init("https://{$shop}/admin/api/2024-01/customers.json?limit=50");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $data = json_decode($response, true);
        $customers = $data['customers'] ?? [];
        
        // Calculate stats
        $today = date('Y-m-d');
        
        foreach ($customers as $customer) {
            $customerStats['total_spent'] += $customer['total_spent'] ?? 0;
            
            $createdDate = date('Y-m-d', strtotime($customer['created_at']));
            if ($createdDate === $today) {
                $customerStats['new_today']++;
            }
        }
    }
    curl_close($ch);
    
} catch(Exception $e) {
    error_log("Customers error: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Customers - <?php echo htmlspecialchars($shopInfo['name'] ?? $shop); ?></title>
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
            color: #8b5cf6;
            margin-bottom: 4px;
        }
        
        .stat-value.spent {
            color: #10b981;
        }
        
        .stat-label {
            font-size: 14px;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 600;
        }
        
        .table-container {
            background: white;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }
        
        table {
            width: 100%;
            border-collapse: collapse;
        }
        
        th {
            background: #f8fafc;
            padding: 16px 20px;
            text-align: left;
            font-weight: 600;
            color: #475569;
            border-bottom: 1px solid #e2e8f0;
            cursor: pointer;
            user-select: none;
        }
        
        th:hover {
            background: #f1f5f9;
        }
        
        td {
            padding: 16px 20px;
            border-bottom: 1px solid #f1f5f9;
        }
        
        .customer-row {
            cursor: pointer;
            transition: background 0.2s;
        }
        
        .customer-row:hover {
            background: #f8fafc;
        }
        
        .customer-row.expanded {
            background: #f8fafc;
        }
        
        /* Expandable Details Panel */
        .details-panel {
            display: none;
            background: #f8fafc;
            padding: 0;
        }
        
        .details-panel.show {
            display: table-row;
        }
        
        .details-content {
            padding: 24px;
            background: white;
            margin: 0;
            border-top: 2px solid #e2e8f0;
        }
        
        .details-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 24px;
        }
        
        .detail-section {
            background: white;
            border-radius: 8px;
            padding: 16px;
            border: 1px solid #e2e8f0;
        }
        
        .detail-section h4 {
            font-size: 14px;
            font-weight: 600;
            color: #8b5cf6;
            margin-bottom: 12px;
            padding-bottom: 8px;
            border-bottom: 2px solid #e2e8f0;
        }
        
        .detail-row {
            display: flex;
            justify-content: space-between;
            padding: 8px 0;
            font-size: 14px;
            border-bottom: 1px solid #f1f5f9;
        }
        
        .detail-label {
            font-weight: 500;
            color: #64748b;
        }
        
        .detail-value {
            color: #1e293b;
            font-weight: 500;
        }
        
        .order-item {
            padding: 10px;
            margin-bottom: 8px;
            background: #f8fafc;
            border-radius: 6px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .order-link {
            color: #3b82f6;
            text-decoration: none;
            font-weight: 500;
        }
        
        .tag {
            display: inline-block;
            padding: 4px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 600;
            margin-right: 6px;
        }
        
        .tag-repeat {
            background: #dbeafe;
            color: #1e40af;
        }
        
        .tag-onetime {
            background: #f3f4f6;
            color: #6b7280;
        }
        
        .tag-highvalue {
            background: #fef3c7;
            color: #92400e;
        }
        
        .tag-new {
            background: #dcfce7;
            color: #166534;
        }
        
        .customer-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: linear-gradient(135deg, #8b5cf6, #a78bfa);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 600;
            font-size: 16px;
        }
        
        .customer-info {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        
        .customer-name {
            font-weight: 600;
            color: #1e293b;
        }
        
        .customer-email {
            font-size: 14px;
            color: #64748b;
        }
        
        .badge {
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 500;
            display: inline-block;
        }
        
        .badge-verified {
            background: #dcfce7;
            color: #16a34a;
        }
        
        .badge-unverified {
            background: #f3f4f6;
            color: #6b7280;
        }
        
        .spent-amount {
            font-weight: 700;
            color: #10b981;
        }
        
        .orders-count {
            font-weight: 600;
            color: #8b5cf6;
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
        
        .search-bar {
            margin-bottom: 30px;
        }
        
        .search-input {
            width: 100%;
            padding: 14px 20px;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            font-size: 16px;
            background: white;
        }
        
        .search-input:focus {
            outline: none;
            border-color: #8b5cf6;
            box-shadow: 0 0 0 3px rgba(139, 92, 246, 0.1);
        }
        
        .expand-icon {
            font-size: 12px;
            color: #94a3b8;
            margin-left: 8px;
        }
        
        /* Mobile Responsive */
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
                padding: 20px;
            }
            
            .stats-grid {
                grid-template-columns: 1fr 1fr;
            }
            
            .table-container {
                overflow-x: auto;
            }
            
            table {
                min-width: 800px;
            }
            
            .details-grid {
                grid-template-columns: 1fr;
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

        <a href="products.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item">
            <div class="nav-icon">📚</div>
            <div class="nav-text">Products</div>
        </a>

        <a href="customers.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item active">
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
        <h1 class="page-title">Customer Management</h1>
        <div class="connection-status">✓ Connected</div>
    </div>
    
    <div class="content-wrapper">
        <!-- Stats -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($customerStats['total']); ?></div>
                <div class="stat-label">Total Customers</div>
            </div>
            
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($customerStats['new_today']); ?></div>
                <div class="stat-label">New Today</div>
            </div>
            
            <div class="stat-card">
                <div class="stat-value spent"><?php echo formatPrice($customerStats['total_spent'], $store_currency); ?></div>
                <div class="stat-label">Total Lifetime Value</div>
            </div>
        </div>
        
        <!-- Search -->
        <div class="search-bar">
            <input type="text" class="search-input" id="customerSearch" placeholder="Search customers by name, email, or location..." onkeyup="searchCustomers()">
        </div>
        
        <!-- Customers Table -->
        <div class="table-container">
            <?php if (!empty($customers)): ?>
                <table id="customersTable">
                    <thead>
                        <tr>
                            <th onclick="sortTable(0)">Customer ⬍</th>
                            <th onclick="sortTable(1)">Location ⬍</th>
                            <th onclick="sortTable(2)">Orders ⬍</th>
                            <th onclick="sortTable(3)">Total Spent ⬍</th>
                            <th onclick="sortTable(4)">Joined ⬍</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($customers as $index => $customer): 
                            $customerId = $customer['id'];
                            $orders = getCustomerOrders($customerId, $accessToken, $shop);
                            $totalOrders = $customer['orders_count'] ?? 0;
                            $totalSpent = $customer['total_spent'] ?? 0;
                            $avgOrderValue = $totalOrders > 0 ? $totalSpent / $totalOrders : 0;
                            
                            // Determine customer type
                            $customerType = [];
                            if ($totalOrders > 1) {
                                $customerType[] = '<span class="tag tag-repeat">🟢 Repeat Customer</span>';
                            } else if ($totalOrders == 1) {
                                $customerType[] = '<span class="tag tag-onetime">🔴 One-time Buyer</span>';
                            }
                            
                            if ($totalSpent > 10000) {
                                $customerType[] = '<span class="tag tag-highvalue">💎 High Value Customer</span>';
                            }
                            
                            $daysSinceCreated = (time() - strtotime($customer['created_at'])) / 86400;
                            if ($daysSinceCreated <= 30) {
                                $customerType[] = '<span class="tag tag-new">🆕 New Customer</span>';
                            }
                        ?>
                            <tr class="customer-row" data-customer-id="<?php echo $customerId; ?>" onclick="toggleDetails(this, <?php echo $index; ?>)">
                                <td>
                                    <div class="customer-info">
                                        <div class="customer-avatar">
                                            <?php 
                                                $initials = '';
                                                if (!empty($customer['first_name'])) {
                                                    $initials .= strtoupper(substr($customer['first_name'], 0, 1));
                                                }
                                                if (!empty($customer['last_name'])) {
                                                    $initials .= strtoupper(substr($customer['last_name'], 0, 1));
                                                }
                                                echo $initials ?: '👤';
                                            ?>
                                        </div>
                                        <div>
                                            <div class="customer-name">
                                                <?php echo htmlspecialchars(trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? ''))); ?>
                                                <span class="expand-icon">▼</span>
                                            </div>
                                            <div class="customer-email">
                                                <?php echo htmlspecialchars($customer['email'] ?? 'No email'); ?>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <?php 
                                        $city = $customer['default_address']['city'] ?? '';
                                        $country = $customer['default_address']['country'] ?? '';
                                        echo htmlspecialchars(($city ? $city . ', ' : '') . $country) ?: '—';
                                    ?>
                                </td>
                                <td><span class="orders-count"><?php echo $totalOrders; ?></span> orders</td>
                                <td><span class="spent-amount"><?php echo formatPrice($totalSpent, $store_currency); ?></span></td>
                                <td><?php echo date('M d, Y', strtotime($customer['created_at'] ?? 'now')); ?></td>
                                <td>
                                    <?php if (!empty($customer['verified_email']) && $customer['verified_email']): ?>
                                        <span class="badge badge-verified">Verified</span>
                                    <?php else: ?>
                                        <span class="badge badge-unverified">Unverified</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <tr class="details-panel" id="details-<?php echo $index; ?>">
                                <td colspan="6">
                                    <div class="details-content">
                                        <div class="details-grid">
                                            <!-- Customer Profile Section -->
                                            <div class="detail-section">
                                                <h4>👤 Customer Profile</h4>
                                                <div class="detail-row">
                                                    <span class="detail-label">Full Name:</span>
                                                    <span class="detail-value"><?php echo htmlspecialchars(trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? ''))) ?: '—'; ?></span>
                                                </div>
                                                <div class="detail-row">
                                                    <span class="detail-label">Email:</span>
                                                    <span class="detail-value"><?php echo htmlspecialchars($customer['email'] ?? '—'); ?></span>
                                                </div>
                                                <div class="detail-row">
                                                    <span class="detail-label">Phone:</span>
                                                    <span class="detail-value"><?php echo htmlspecialchars($customer['phone'] ?? '—'); ?></span>
                                                </div>
                                                <div class="detail-row">
                                                    <span class="detail-label">Customer ID:</span>
                                                    <span class="detail-value">#<?php echo $customerId; ?></span>
                                                </div>
                                                <div class="detail-row">
                                                    <span class="detail-label">Accepts Marketing:</span>
                                                    <span class="detail-value"><?php echo (!empty($customer['accepts_marketing']) && $customer['accepts_marketing']) ? '✅ Yes' : '❌ No'; ?></span>
                                                </div>
                                            </div>
                                            
                                            <!-- Address Section -->
                                            <div class="detail-section">
                                                <h4>📍 Address</h4>
                                                <?php 
                                                    $address = $customer['default_address'] ?? [];
                                                    if (!empty($address)):
                                                ?>
                                                    <div class="detail-row">
                                                        <span class="detail-label">Address Line 1:</span>
                                                        <span class="detail-value"><?php echo htmlspecialchars($address['address1'] ?? '—'); ?></span>
                                                    </div>
                                                    <div class="detail-row">
                                                        <span class="detail-label">Address Line 2:</span>
                                                        <span class="detail-value"><?php echo htmlspecialchars($address['address2'] ?? '—'); ?></span>
                                                    </div>
                                                    <div class="detail-row">
                                                        <span class="detail-label">City:</span>
                                                        <span class="detail-value"><?php echo htmlspecialchars($address['city'] ?? '—'); ?></span>
                                                    </div>
                                                    <div class="detail-row">
                                                        <span class="detail-label">State:</span>
                                                        <span class="detail-value"><?php echo htmlspecialchars($address['province'] ?? '—'); ?></span>
                                                    </div>
                                                    <div class="detail-row">
                                                        <span class="detail-label">Pincode:</span>
                                                        <span class="detail-value"><?php echo htmlspecialchars($address['zip'] ?? '—'); ?></span>
                                                    </div>
                                                    <div class="detail-row">
                                                        <span class="detail-label">Country:</span>
                                                        <span class="detail-value"><?php echo htmlspecialchars($address['country'] ?? '—'); ?></span>
                                                    </div>
                                                <?php else: ?>
                                                    <div class="detail-row">
                                                        <span class="detail-value">No address available</span>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                            
                                            <!-- Order Summary Section -->
                                            <div class="detail-section">
                                                <h4>🛒 Order Summary</h4>
                                                <div class="detail-row">
                                                    <span class="detail-label">Total Orders:</span>
                                                    <span class="detail-value"><?php echo $totalOrders; ?></span>
                                                </div>
                                                <div class="detail-row">
                                                    <span class="detail-label">Total Spent:</span>
                                                    <span class="detail-value"><?php echo formatPrice($totalSpent, $store_currency); ?></span>
                                                </div>
                                                <div class="detail-row">
                                                    <span class="detail-label">Average Order Value:</span>
                                                    <span class="detail-value"><?php echo formatPrice($avgOrderValue, $store_currency); ?></span>
                                                </div>
                                            </div>
                                            
                                            <!-- Recent Orders Section -->
                                            <div class="detail-section">
                                                <h4>📦 Recent Orders</h4>
                                                <?php if (!empty($orders)): ?>
                                                    <?php foreach(array_slice($orders, 0, 3) as $order): ?>
                                                        <div class="order-item">
                                                            <div>
                                                                <a href="https://<?php echo $shop; ?>/admin/orders/<?php echo $order['id']; ?>" target="_blank" class="order-link">
                                                                    #<?php echo substr($order['name'] ?? $order['id'], -6); ?>
                                                                </a>
                                                                <div style="font-size: 11px; color: #64748b; margin-top: 2px;">
                                                                    <?php echo date('M d, Y', strtotime($order['created_at'])); ?>
                                                                </div>
                                                            </div>
                                                            <div style="text-align: right;">
                                                                <div><strong><?php echo formatPrice($order['total_price'] ?? 0, $store_currency); ?></strong></div>
                                                                <div style="font-size: 11px;">
                                                                    <?php 
                                                                        $status = $order['financial_status'] ?? 'pending';
                                                                        $statusColor = $status == 'paid' ? '#10b981' : ($status == 'pending' ? '#f59e0b' : '#6b7280');
                                                                        echo '<span style="color: ' . $statusColor . ';">' . ucfirst($status) . '</span>';
                                                                    ?>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    <?php endforeach; ?>
                                                <?php else: ?>
                                                    <div class="detail-row">
                                                        <span class="detail-value">No orders yet</span>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                            
                                            <!-- Activity & Insights Section -->
                                            <div class="detail-section">
                                                <h4>🕒 Activity & Insights</h4>
                                                <div class="detail-row">
                                                    <span class="detail-label">Account Created:</span>
                                                    <span class="detail-value"><?php echo date('M d, Y', strtotime($customer['created_at'] ?? 'now')); ?></span>
                                                </div>
                                                <div class="detail-row">
                                                    <span class="detail-label">Last Updated:</span>
                                                    <span class="detail-value"><?php echo date('M d, Y', strtotime($customer['updated_at'] ?? 'now')); ?></span>
                                                </div>
                                                <div class="detail-row">
                                                    <span class="detail-label">Last Order Date:</span>
                                                    <span class="detail-value">
                                                        <?php 
                                                            if (!empty($orders)) {
                                                                echo date('M d, Y', strtotime($orders[0]['created_at']));
                                                            } else {
                                                                echo '—';
                                                            }
                                                        ?>
                                                    </span>
                                                </div>
                                                <div class="detail-row">
                                                    <span class="detail-label">Customer Tags:</span>
                                                    <span class="detail-value">
                                                        <?php echo !empty($customerType) ? implode(' ', $customerType) : '—'; ?>
                                                    </span>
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
                    <div class="empty-icon">👥</div>
                    <h3>No Customers Found</h3>
                    <p>No customers have registered in this store yet</p>
                </div>
            <?php endif; ?>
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
        title: 'Customers - <?php echo APP_NAME; ?>'
    });
    
    async function initializeShopifyApp() {
        try {
            const token = await getSessionToken(app);
            const tokenMeta = document.getElementById('shopify-session-token');
            if (tokenMeta) {
                tokenMeta.content = token;
            }
            localStorage.setItem('shopify_session_token', token);
            console.log('<?php echo APP_NAME; ?> customers page initialized');
        } catch (error) {
            console.error('Shopify App Bridge initialization error:', error);
        }
    }
    
    document.addEventListener('DOMContentLoaded', initializeShopifyApp);
    
    // Toggle customer details panel
    let currentlyOpen = null;
    
    function toggleDetails(row, index) {
        const detailsPanel = document.getElementById(`details-${index}`);
        
        if (currentlyOpen === detailsPanel) {
            detailsPanel.classList.remove('show');
            row.classList.remove('expanded');
            currentlyOpen = null;
        } else {
            if (currentlyOpen) {
                currentlyOpen.classList.remove('show');
                const prevRow = currentlyOpen.previousElementSibling;
                if (prevRow) prevRow.classList.remove('expanded');
            }
            detailsPanel.classList.add('show');
            row.classList.add('expanded');
            currentlyOpen = detailsPanel;
        }
    }
    
    // Search functionality
    function searchCustomers() {
        const input = document.getElementById('customerSearch');
        const filter = input.value.toLowerCase();
        const rows = document.querySelectorAll('.customer-row');
        
        rows.forEach(row => {
            const text = row.textContent.toLowerCase();
            if (text.includes(filter)) {
                row.style.display = '';
                // Also show details panel if it was hidden
                const nextRow = row.nextElementSibling;
                if (nextRow && nextRow.classList.contains('details-panel') && !nextRow.classList.contains('show')) {
                    // Keep hidden, don't auto-show
                }
            } else {
                row.style.display = 'none';
                // Hide details panel if parent is hidden
                const nextRow = row.nextElementSibling;
                if (nextRow && nextRow.classList.contains('details-panel')) {
                    nextRow.classList.remove('show');
                }
            }
        });
    }
    
    // Sort table
    let sortDirection = {};
    
    function sortTable(columnIndex) {
        const table = document.getElementById('customersTable');
        const tbody = table.querySelector('tbody');
        const rows = Array.from(tbody.querySelectorAll('.customer-row'));
        
        // Toggle sort direction
        sortDirection[columnIndex] = !sortDirection[columnIndex];
        const direction = sortDirection[columnIndex] ? 1 : -1;
        
        rows.sort((a, b) => {
            let aVal, bVal;
            
            switch(columnIndex) {
                case 0: // Customer name
                    aVal = a.querySelector('.customer-name').textContent.replace('▼', '').trim();
                    bVal = b.querySelector('.customer-name').textContent.replace('▼', '').trim();
                    break;
                case 1: // Location
                    aVal = a.cells[1].textContent.trim();
                    bVal = b.cells[1].textContent.trim();
                    break;
                case 2: // Orders count
                    aVal = parseInt(a.cells[2].textContent) || 0;
                    bVal = parseInt(b.cells[2].textContent) || 0;
                    break;
                case 3: // Total spent
                    aVal = parseFloat(a.cells[3].textContent.replace(/[^0-9.-]/g, '')) || 0;
                    bVal = parseFloat(b.cells[3].textContent.replace(/[^0-9.-]/g, '')) || 0;
                    break;
                case 4: // Joined date
                    aVal = new Date(a.cells[4].textContent);
                    bVal = new Date(b.cells[4].textContent);
                    break;
                default:
                    return 0;
            }
            
            if (aVal < bVal) return direction * -1;
            if (aVal > bVal) return direction * 1;
            return 0;
        });
        
        // Reorder rows
        rows.forEach(row => {
            tbody.appendChild(row);
            // Also move the details panel
            const detailsPanel = document.getElementById(`details-${row.getAttribute('data-customer-id')}`);
            if (detailsPanel) {
                tbody.appendChild(detailsPanel);
            }
        });
    }
</script>

</body>
</html>
<?php
// dashboard.php - DASHBOARD WITH CORRECT ABANDONED CART COUNT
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

// Function to format price with currency
function formatPrice($price, $currency = 'INR') {
    $symbols = [
        'INR' => '₹', 'USD' => '$', 'EUR' => '€', 'GBP' => '£',
        'CAD' => 'C$', 'AUD' => 'A$', 'JPY' => '¥', 'CNY' => '¥'
    ];
    
    $symbol = $symbols[$currency] ?? '₹';
    return $symbol . number_format($price, 2);
}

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
    $_SESSION['shopify_session_token'] = '';
    
    if (empty($host)) {
        $host = base64_encode($shop . "/admin");
        $_SESSION['host'] = $host;
    }
    
    $api_key = SHOPIFY_API_KEY;
    
} catch(Exception $e) {
    die("Database error: " . $e->getMessage());
}

// Get shop info via API
$shopInfo = [];
$stats = [
    'orders' => 0,
    'abandoned_carts' => 0,
    'products' => 0,
    'customers' => 0,
    'total_revenue' => 0,
    'abandoned_revenue' => 0,
    'recovered_revenue' => 0,
    'vbook_connected' => false
];

// Check vBook connection status from database
try {
    // First, check if columns exist
    $checkColumns = $pdo->query("SHOW COLUMNS FROM shops LIKE 'vbook_connected'");
    if ($checkColumns->rowCount() > 0) {
        $stmt = $pdo->prepare("SELECT vbook_connected, vbook_tenant_id, vbook_email FROM shops WHERE shop_domain = ?");
        $stmt->execute([$shop]);
        $vbookData = $stmt->fetch();
        if ($vbookData) {
            $stats['vbook_connected'] = $vbookData['vbook_connected'] ?? false;
            $stats['vbook_tenant_id'] = $vbookData['vbook_tenant_id'] ?? null;
            $stats['vbook_email'] = $vbookData['vbook_email'] ?? null;
        }
    }
} catch(Exception $e) {
    $stats['vbook_connected'] = false;
}

try {
    // Get shop info
    $ch = curl_init("https://{$shop}/admin/api/2024-01/shop.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $shopInfo = json_decode($response, true)['shop'] ?? [];
    }
    curl_close($ch);
    
    // ===== FIXED: Get abandoned carts count from Shopify API =====
    $ch = curl_init("https://{$shop}/admin/api/2024-01/checkouts/count.json?status=open");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $data = json_decode($response, true);
        $stats['abandoned_carts'] = $data['count'] ?? 0;
    }
    curl_close($ch);
    
    // Get abandoned carts revenue
    $ch = curl_init("https://{$shop}/admin/api/2024-01/checkouts.json?limit=250&status=open");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $data = json_decode($response, true);
        $abandoned_checkouts = $data['checkouts'] ?? [];
        
        foreach ($abandoned_checkouts as $checkout) {
            $stats['abandoned_revenue'] += floatval($checkout['total_price'] ?? 0);
        }
    }
    curl_close($ch);
    
    // ===== FIXED: Get TOTAL orders count (ALL orders, not just unfulfilled) =====
    $ch = curl_init("https://{$shop}/admin/api/2024-01/orders/count.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $data = json_decode($response, true);
        $stats['orders'] = $data['count'] ?? 0;
    }
    curl_close($ch);

    // Also get unfulfilled count separately for reference (optional)
    $ch = curl_init("https://{$shop}/admin/api/2024-01/orders/count.json?fulfillment_status=unfulfilled");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $data = json_decode($response, true);
        $stats['unfulfilled_orders'] = $data['count'] ?? 0;
    }
    curl_close($ch);    
    
    // Get products count
    $ch = curl_init("https://{$shop}/admin/api/2024-01/products/count.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $data = json_decode($response, true);
        $stats['products'] = $data['count'] ?? 0;
    }
    curl_close($ch);
    
    // Get customers count
    $ch = curl_init("https://{$shop}/admin/api/2024-01/customers/count.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-Shopify-Access-Token: ' . $accessToken]
    ]);
    $response = curl_exec($ch);
    if ($response) {
        $data = json_decode($response, true);
        $stats['customers'] = $data['count'] ?? 0;
    }
    curl_close($ch);
    
    // Get recovered revenue from database (keep this for recovery tracking)
    try {
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(total_price), 0) as recovered_total
            FROM cart_references 
            WHERE shop_id = ? AND recovered_at IS NOT NULL
        ");
        $stmt->execute([$shopId]);
        $recoveredData = $stmt->fetch();
        $stats['recovered_revenue'] = $recoveredData['recovered_total'] ?? 0;
        
    } catch(Exception $e) {
        $stats['recovered_revenue'] = 0;
    }
    
} catch(Exception $e) {
    error_log("Dashboard stats error: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Dashboard - <?php echo htmlspecialchars($shopInfo['name'] ?? $shop); ?></title>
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
            flex-wrap: wrap;
            gap: 15px;
        }
        
        .page-title {
            font-size: 24px;
            font-weight: 600;
            color: #1e293b;
        }
        
        .header-actions {
            display: flex;
            gap: 12px;
            align-items: center;
        }
        
        .connection-status {
            background: #10b981;
            color: white;
            padding: 8px 16px;
            border-radius: 20px;
            font-size: 14px;
            font-weight: 500;
        }
        
        .vbook-btn {
            background: linear-gradient(135deg, #8b5cf6, #a78bfa);
            color: white;
            border: none;
            padding: 8px 20px;
            border-radius: 20px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        
        .vbook-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(139, 92, 246, 0.4);
        }
        
        .vbook-btn.connected {
            background: #10b981;
        }
        
        .vbook-btn.connected:hover {
            background: #059669;
        }
        
        .vbook-btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
            transform: none;
        }
        
        .content-wrapper {
            padding: 30px;
            flex: 1;
        }
        
        .welcome-section {
            background: linear-gradient(135deg, #8b5cf6 0%, #a78bfa 100%);
            color: white;
            padding: 30px;
            border-radius: 16px;
            margin-bottom: 30px;
            box-shadow: 0 10px 25px rgba(139, 92, 246, 0.3);
        }
        
        .welcome-title {
            font-size: 28px;
            margin-bottom: 8px;
            font-weight: 700;
        }
        
        .welcome-subtitle {
            opacity: 0.9;
            font-size: 16px;
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 20px;
            margin-bottom: 40px;
        }
        
        .stat-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            border: 1px solid #e2e8f0;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        
        .stat-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 10px 25px rgba(0,0,0,0.1);
        }
        
        .stat-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 15px;
        }
        
        .stat-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
            color: white;
        }
        
        .stat-title {
            font-size: 14px;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 600;
            margin-bottom: 8px;
        }
        
        .stat-value {
            font-size: 32px;
            font-weight: 700;
            color: #1e293b;
            margin-bottom: 8px;
        }
        
        .stat-change {
            font-size: 13px;
            color: #10b981;
            font-weight: 500;
        }
        
        .stat-sub {
            font-size: 13px;
            color: #64748b;
            margin-top: 5px;
        }
        
        .revenue-badge {
            font-size: 12px;
            padding: 4px 8px;
            background: #dcfce7;
            color: #059669;
            border-radius: 20px;
            display: inline-block;
            margin-top: 5px;
        }
        
        .abandoned-badge {
            font-size: 12px;
            padding: 4px 8px;
            background: #fee2e2;
            color: #dc2626;
            border-radius: 20px;
            display: inline-block;
            margin-top: 5px;
        }
        
        .features-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 20px;
        }
        
        .feature-card {
            background: white;
            border-radius: 12px;
            padding: 25px;
            text-decoration: none;
            color: inherit;
            border: 1px solid #e2e8f0;
            transition: all 0.3s;
            display: block;
            position: relative;
            overflow: hidden;
        }
        
        .feature-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 15px 35px rgba(0,0,0,0.1);
            border-color: #8b5cf6;
        }
        
        .feature-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, #8b5cf6, #a78bfa);
        }
        
        .feature-icon {
            width: 56px;
            height: 56px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 28px;
            margin-bottom: 20px;
        }
        
        .feature-title {
            font-size: 20px;
            font-weight: 600;
            margin-bottom: 12px;
            color: #1e293b;
        }
        
        .feature-desc {
            font-size: 14px;
            color: #64748b;
            line-height: 1.6;
            margin-bottom: 20px;
        }
        
        .feature-link {
            color: #8b5cf6;
            font-weight: 500;
            font-size: 14px;
            display: flex;
            align-items: center;
            gap: 8px;
            transition: gap 0.2s;
        }
        
        .feature-card:hover .feature-link {
            gap: 12px;
        }
        
        /* Modal Styles for vBook Connection */
        .modal-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.5);
            z-index: 1000;
            align-items: center;
            justify-content: center;
        }
        
        .modal-overlay.active {
            display: flex;
        }
        
        .vbook-modal {
            background: white;
            border-radius: 16px;
            width: 90%;
            max-width: 450px;
            padding: 30px;
            box-shadow: 0 25px 50px rgba(0,0,0,0.3);
        }
        
        .vbook-modal h3 {
            font-size: 24px;
            margin-bottom: 10px;
            color: #1e293b;
        }
        
        .vbook-modal p {
            color: #64748b;
            margin-bottom: 20px;
        }
        
        .vbook-modal input {
            width: 100%;
            padding: 12px 16px;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            font-size: 14px;
            margin-bottom: 15px;
        }
        
        .vbook-modal input:focus {
            outline: none;
            border-color: #8b5cf6;
            box-shadow: 0 0 0 3px rgba(139,92,246,0.1);
        }
        
        .modal-buttons {
            display: flex;
            gap: 12px;
            justify-content: flex-end;
            margin-top: 20px;
        }
        
        .modal-buttons button {
            padding: 10px 20px;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 500;
            cursor: pointer;
        }
        
        .modal-cancel {
            background: #f1f5f9;
            border: none;
            color: #64748b;
        }
        
        .modal-confirm {
            background: linear-gradient(135deg, #8b5cf6, #a78bfa);
            border: none;
            color: white;
        }
        
        .password-hint {
            font-size: 12px;
            color: #94a3b8;
            margin-top: -10px;
            margin-bottom: 15px;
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
                flex-direction: column;
                align-items: flex-start;
            }
            
            .header-actions {
                width: 100%;
                justify-content: space-between;
            }
            
            .content-wrapper {
                padding: 20px;
            }
            
            .stats-grid {
                grid-template-columns: 1fr;
            }
            
            .features-grid {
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
            
            .stat-value {
                font-size: 28px;
            }
            
            .welcome-title {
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
        <a href="dashboard.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="nav-item active">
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
        <h1 class="page-title">Dashboard Overview</h1>
        <div class="header-actions">
            <button id="vbookConnectBtn" class="vbook-btn <?= $stats['vbook_connected'] ? 'connected' : '' ?>" 
                    <?= $stats['vbook_connected'] ? 'disabled' : '' ?>>
                <?php if ($stats['vbook_connected']): ?>
                    🔗 vBook Connected
                <?php else: ?>
                    🔌 Connect vBook
                <?php endif; ?>
            </button>
            <div class="connection-status">
                ✓ Shopify Connected
            </div>
        </div>
    </div>
    
    <div class="content-wrapper">
        <!-- Welcome Section -->
        <div class="welcome-section">
            <h1 class="welcome-title">Welcome to ShopFlow Dashboard</h1>
            <p class="welcome-subtitle">Managing <?php echo htmlspecialchars($shopInfo['name'] ?? $shop); ?> with complete store insights</p>
        </div>
        
        <!-- Quick Stats -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-header">
                    <div>
                        <div class="stat-title">Total Orders</div>
                        <div class="stat-value"><?php echo number_format($stats['orders']); ?></div>
                        <div class="stat-change">Unfulfilled orders</div>
                    </div>
                    <div class="stat-icon" style="background: linear-gradient(135deg, #f59e0b, #fbbf24);">
                        📦
                    </div>
                </div>
            </div>
            
            <div class="stat-card">
                <div class="stat-header">
                    <div>
                        <div class="stat-title">Abandoned Carts</div>
                        <div class="stat-value"><?php echo number_format($stats['abandoned_carts']); ?></div>
                        <div class="stat-change"><?php echo formatPrice($stats['abandoned_revenue'], 'INR'); ?> potential revenue</div>
                        <?php if ($stats['recovered_revenue'] > 0): ?>
                            <div class="revenue-badge">✓ <?php echo formatPrice($stats['recovered_revenue'], 'INR'); ?> recovered</div>
                        <?php endif; ?>
                        <div class="abandoned-badge">⚠️ Needs attention</div>
                    </div>
                    <div class="stat-icon" style="background: linear-gradient(135deg, #8b5cf6, #a78bfa);">
                        🛒
                    </div>
                </div>
            </div>
            
            <div class="stat-card">
                <div class="stat-header">
                    <div>
                        <div class="stat-title">Products</div>
                        <div class="stat-value"><?php echo number_format($stats['products']); ?></div>
                        <div class="stat-change">Active in store</div>
                    </div>
                    <div class="stat-icon" style="background: linear-gradient(135deg, #10b981, #34d399);">
                        📚
                    </div>
                </div>
            </div>
            
            <div class="stat-card">
                <div class="stat-header">
                    <div>
                        <div class="stat-title">Customers</div>
                        <div class="stat-value"><?php echo number_format($stats['customers']); ?></div>
                        <div class="stat-change">Total registered</div>
                    </div>
                    <div class="stat-icon" style="background: linear-gradient(135deg, #3b82f6, #60a5fa);">
                        👤
                    </div>
                </div>
            </div>
        </div>
        
        <!-- Features Grid -->
        <div class="features-grid">
            <a href="checkout_flow.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="feature-card">
                <div class="feature-icon" style="background: linear-gradient(135deg, #8b5cf6, #a78bfa);">
                    🛒
                </div>
                <h3 class="feature-title">Checkout Flow Tracking</h3>
                <p class="feature-desc">
                    Track <?php echo $stats['abandoned_carts']; ?> abandoned carts worth <?php echo formatPrice($stats['abandoned_revenue'], 'INR'); ?>. 
                    Monitor customer journey from email entry to payment.
                </p>
                <div class="feature-link">
                    View Checkout Analytics →
                </div>
            </a>
            
            <a href="orders.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="feature-card">
                <div class="feature-icon" style="background: linear-gradient(135deg, #f59e0b, #fbbf24);">
                    📦
                </div>
                <h3 class="feature-title">Order Management</h3>
                <p class="feature-desc">
                    Manage <?php echo number_format($stats['orders']); ?> unfulfilled orders. 
                    Process fulfillments, handle cancellations, and manage refunds.
                </p>
                <div class="feature-link">
                    Manage Orders →
                </div>
            </a>
            
            <a href="products.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="feature-card">
                <div class="feature-icon" style="background: linear-gradient(135deg, #10b981, #34d399);">
                    📚
                </div>
                <h3 class="feature-title">Product Management</h3>
                <p class="feature-desc">
                    Full product catalog management with <?php echo number_format($stats['products']); ?> products. 
                    Manage inventory and track performance.
                </p>
                <div class="feature-link">
                    View Products →
                </div>
            </a>
            
            <a href="customers.php?shop=<?= urlencode($shop) ?>&host=<?= urlencode($host) ?>" class="feature-card">
                <div class="feature-icon" style="background: linear-gradient(135deg, #3b82f6, #60a5fa);">
                    👤
                </div>
                <h3 class="feature-title">Customer Management</h3>
                <p class="feature-desc">
                    Complete customer insights with <?php echo number_format($stats['customers']); ?> customers. 
                    View profiles, order history, and behavior.
                </p>
                <div class="feature-link">
                    View Customers →
                </div>
            </a>
        </div>
    </div>
</div>

<!-- vBook Connection Modal with Tenant ID, Email, and Password -->
<div id="vbookModal" class="modal-overlay">
    <div class="vbook-modal">
        <h3>🔌 Connect to vBook</h3>
        <p>Enter your vBook credentials to sync your account. This will enable real-time data synchronization.</p>
        
        <input type="text" id="tenantId" placeholder="Tenant ID (e.g., c716148d-a3fd-4225-8d30-15bd83d15d77)">
        
        <input type="email" id="vbookEmail" placeholder="vBook Email (e.g., test@gmail.com)">
        
        <input type="password" id="vbookPassword" placeholder="vBook Password">
        <div class="password-hint">Your vBook account credentials for authentication</div>
        
        <div class="modal-buttons">
            <button class="modal-cancel" onclick="closeVbookModal()">Cancel</button>
            <button class="modal-confirm" onclick="connectVbook()">Connect & Sync</button>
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
        title: 'Dashboard - <?php echo APP_NAME; ?>'
    });
    
    async function initializeShopifyApp() {
        try {
            const token = await getSessionToken(app);
            const tokenMeta = document.getElementById('shopify-session-token');
            if (tokenMeta) {
                tokenMeta.content = token;
            }
            localStorage.setItem('shopify_session_token', token);
            console.log('<?php echo APP_NAME; ?> dashboard initialized');
        } catch (error) {
            console.error('Shopify App Bridge initialization error:', error);
        }
    }
    
    document.addEventListener('DOMContentLoaded', initializeShopifyApp);
    
    // vBook Connection Functions
    const modal = document.getElementById('vbookModal');
    const vbookBtn = document.getElementById('vbookConnectBtn');
    
    function openVbookModal() {
        modal.classList.add('active');
    }
    
    function closeVbookModal() {
        modal.classList.remove('active');
        // Clear inputs
        document.getElementById('tenantId').value = '';
        document.getElementById('vbookEmail').value = '';
        document.getElementById('vbookPassword').value = '';
    }
    
    function connectVbook() {
        const tenantId = document.getElementById('tenantId').value.trim();
        const email = document.getElementById('vbookEmail').value.trim();
        const password = document.getElementById('vbookPassword').value;
        
        if (!tenantId) {
            showShopifyToast('Please enter your Tenant ID', true);
            return;
        }
        
        if (!email) {
            showShopifyToast('Please enter your vBook email', true);
            return;
        }
        
        if (!password) {
            showShopifyToast('Please enter your vBook password', true);
            return;
        }
        
        // Disable button and show loading
        const confirmBtn = document.querySelector('.modal-confirm');
        confirmBtn.textContent = 'Connecting & Syncing...';
        confirmBtn.disabled = true;
        
        // Make API call to connect vBook
        fetch('connect_vbook.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({
                shop: '<?php echo $shop; ?>',
                tenant_id: tenantId,
                email: email,
                password: password
            })
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                showShopifyToast('✅ vBook connected successfully! Data sync started.');
                closeVbookModal();
                // Update button state
                vbookBtn.innerHTML = '🔗 vBook Connected';
                vbookBtn.classList.add('connected');
                vbookBtn.disabled = true;
                // Refresh page after 2 seconds to show updated status
                setTimeout(() => {
                    location.reload();
                }, 2000);
            } else {
                showShopifyToast(data.message || 'Failed to connect vBook', true);
            }
        })
        .catch(error => {
            console.error('Error:', error);
            showShopifyToast('Network error. Please try again.', true);
        })
        .finally(() => {
            confirmBtn.textContent = 'Connect & Sync';
            confirmBtn.disabled = false;
        });
    }
    
    // Show Shopify-style toast notification
    function showShopifyToast(message, isError = false) {
        const Toast = actions.Toast;
        const toast = Toast.create(app, {
            message: message,
            duration: 4000,
            isError: isError
        });
        toast.dispatch(Toast.Action.SHOW);
    }
    
    // Attach click event to vBook button
    if (vbookBtn) {
        vbookBtn.addEventListener('click', function() {
            if (!this.disabled) {
                openVbookModal();
            }
        });
    }
    
    // Close modal when clicking outside
    modal.addEventListener('click', function(e) {
        if (e.target === modal) {
            closeVbookModal();
        }
    });
    
    window.openShopifyPicker = function(resourceType, options = {}) {
        const ResourcePicker = actions.ResourcePicker;
        const picker = ResourcePicker.create(app, {
            resourceType: resourceType,
            actionVerb: 'select',
            options: {
                selectMultiple: options.multiple || false,
                showVariants: options.showVariants || false,
            }
        });
        return picker;
    };
    
    window.showShopifyToast = showShopifyToast;
    
    window.openShopifyModal = function(options = {}) {
        const Modal = actions.Modal;
        const modal = Modal.create(app, {
            title: options.title || 'Modal',
            message: options.message || '',
            footer: options.footer || null,
            size: options.size || 'small'
        });
        return modal;
    };
</script>

</body>
</html>
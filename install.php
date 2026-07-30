<?php
declare(strict_types=1);

/**
 * Shopify App Installation - With Already Installed Check
 */

session_start();

// Error reporting for debugging (turn off in production)
ini_set('display_errors', 1);
ini_set('log_errors', 1);
error_reporting(E_ALL);

require_once 'config.php';
require_once 'db_config.php';

/* ================= CHECK IF ALREADY INSTALLED ================= */

if (isset($_GET['shop'])) {
    $shop = $_GET['shop'];
    $shop = preg_replace('/https?:\/\//', '', $shop);
    $shop = preg_replace('/\.myshopify\.com.*/', '', $shop);
    $shop .= '.myshopify.com';
    
    // Check if shop already exists in database
    try {
        $stmt = $pdo->prepare("SELECT id, access_token FROM shops WHERE shop_domain = ?");
        $stmt->execute([$shop]);
        $existingShop = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($existingShop && !empty($existingShop['access_token'])) {
            // Validate token before redirecting
            $ch = curl_init("https://{$shop}/admin/api/2024-01/shop.json");
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-Shopify-Access-Token: ' . $existingShop['access_token']]);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            
            if ($httpCode === 200) {
                // Token is valid - redirect to dashboard
                error_log("Install.php: Shop $shop already installed with valid token - redirecting to dashboard");
                
                $_SESSION['shop'] = $shop;
                $_SESSION['access_token'] = $existingShop['access_token'];
                $_SESSION['shop_id'] = $existingShop['id'];
                $_SESSION['business_id'] = $_GET['business_id'] ?? '';
                
                $host = base64_encode($shop . "/admin");
                if (!empty($_GET['business_id'])) {
                    header("Location: https://whatsapp.vflow.pro/integrations?shopify=connected");
                } else {
                    header("Location: " . APP_URL . "/dashboard.php?shop=" . urlencode($shop) . "&host=" . urlencode($host));
                }
                exit;
            } else {
                // Token is invalid - continue to OAuth to get new token
                error_log("Install.php: Shop $shop has invalid token (HTTP $httpCode) - Will get new token");
                // Don't exit, continue to OAuth below
            }
        }
    } catch (PDOException $e) {
        error_log("Install.php database error: " . $e->getMessage());
    }
}
/* ================= OAuth PARAMETERS ================= */

$api_key = SHOPIFY_API_KEY;
$scopes = SHOPIFY_APP_SCOPES;
$redirect_uri = APP_URL . "/shopify_callback.php";

$shop = $_GET['shop'] ?? '';

if ($shop) {
    $shop = preg_replace('/https?:\/\//', '', $shop);
    $shop = preg_replace('/\.myshopify\.com.*/', '', $shop);
    $shop .= '.myshopify.com';

    // Create CSRF state token
    $state = bin2hex(random_bytes(16));
    
    // Store in session
    $_SESSION['shopify_oauth_state'] = $state;
    $_SESSION['shopify_shop'] = $shop;
    $_SESSION['business_id'] = $_GET['business_id'] ?? '';
    
    error_log("Install.php: Generated new OAuth state for $shop");
    
    // Build installation URL
    $install_url = "https://{$shop}/admin/oauth/authorize" .
        "?client_id={$api_key}" .
        "&scope=" . urlencode($scopes) .
        "&redirect_uri=" . urlencode($redirect_uri) .
        "&state={$state}";

    header("Location: $install_url");
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Install Shoppilot App</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Inter', sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
        }
        
        .container {
            background: white;
            border-radius: 20px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.15);
            width: 100%;
            max-width: 480px;
            overflow: hidden;
        }
        
        .header {
            background: linear-gradient(135deg, #4f46e5, #7c3aed);
            color: white;
            padding: 40px 30px;
            text-align: center;
        }
        
        .logo {
            font-size: 36px;
            font-weight: 700;
            margin-bottom: 10px;
            letter-spacing: -0.5px;
        }
        
        .tagline {
            font-size: 16px;
            opacity: 0.9;
            font-weight: 400;
        }
        
        .content {
            padding: 40px;
        }
        
        h1 {
            color: #1f2937;
            font-size: 28px;
            font-weight: 700;
            margin-bottom: 8px;
        }
        
        .subtitle {
            color: #6b7280;
            font-size: 15px;
            margin-bottom: 32px;
            line-height: 1.5;
        }
        
        .form-group {
            margin-bottom: 24px;
        }
        
        label {
            display: block;
            color: #374151;
            font-size: 14px;
            font-weight: 500;
            margin-bottom: 8px;
        }
        
        .input-wrapper {
            position: relative;
        }
        
        .shop-input {
            width: 100%;
            padding: 14px 16px;
            padding-left: 48px;
            border: 2px solid #e5e7eb;
            border-radius: 12px;
            font-size: 16px;
            font-family: 'Inter', sans-serif;
            color: #1f2937;
            transition: all 0.2s;
            background: #f9fafb;
        }
        
        .shop-input:focus {
            outline: none;
            border-color: #4f46e5;
            background: white;
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
        }
        
        .input-icon {
            position: absolute;
            left: 16px;
            top: 50%;
            transform: translateY(-50%);
            color: #9ca3af;
            font-size: 20px;
        }
        
        .install-btn {
            width: 100%;
            padding: 16px;
            background: linear-gradient(135deg, #4f46e5, #7c3aed);
            color: white;
            border: none;
            border-radius: 12px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
        }
        
        .install-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(79, 70, 229, 0.3);
        }
        
        .install-btn:active {
            transform: translateY(0);
        }
        
        .btn-icon {
            font-size: 20px;
        }
        
        .features {
            background: #f9fafb;
            border-radius: 12px;
            padding: 24px;
            margin-top: 32px;
        }
        
        .features h3 {
            color: #1f2937;
            font-size: 18px;
            font-weight: 600;
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        
        .features-list {
            list-style: none;
        }
        
        .features-list li {
            color: #4b5563;
            font-size: 14px;
            padding: 8px 0;
            padding-left: 24px;
            position: relative;
        }
        
        .features-list li:before {
            content: "✓";
            position: absolute;
            left: 0;
            color: #10b981;
            font-weight: bold;
        }
        
        .note {
            text-align: center;
            color: #6b7280;
            font-size: 13px;
            margin-top: 24px;
            padding-top: 24px;
            border-top: 1px solid #e5e7eb;
        }
        
        @media (max-width: 640px) {
            .container {
                max-width: 100%;
            }
            
            .header {
                padding: 30px 20px;
            }
            
            .content {
                padding: 30px;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <div class="logo">🚀 Shoppilot</div>
            <div class="tagline">Complete Shopify Store Management</div>
        </div>
        
        <div class="content">
            <h1>Install Shoppilot</h1>
            <p class="subtitle">Enter your Shopify store domain to install the app and start managing your store efficiently.</p>
            
            <form method="GET" action="">
                <div class="form-group">
                    <label for="shop">Your Shopify Store</label>
                    <div class="input-wrapper">
                        <span class="input-icon">🏪</span>
                        <input 
                            type="text" 
                            id="shop" 
                            name="shop" 
                            class="shop-input" 
                            placeholder="your-store.myshopify.com" 
                            required
                            pattern=".*\.myshopify\.com$"
                            title="Please enter a valid Shopify domain ending with .myshopify.com"
                        >
                    </div>
                </div>
                
                <button type="submit" class="install-btn">
                    <span class="btn-icon">🔧</span>
                    Install Shoppilot
                </button>
            </form>
            
            <div class="features">
                <h3><span>✨</span> What you'll get:</h3>
                <ul class="features-list">
                    <li>Real-time order tracking & notifications</li>
                    <li>Complete product management system</li>
                    <li>Customer insights & analytics</li>
                    <li>Inventory monitoring & alerts</li>
                    <li>Marketing automation tools</li>
                    <li>Advanced reporting dashboard</li>
                    <li>Webhook monitoring for 50+ events</li>
                </ul>
            </div>
            
            <div class="note">
                After installation, you'll be redirected to Shopify for authorization.
            </div>
        </div>
    </div>
    
    <script>
        // Auto-format shop input
        document.getElementById('shop').addEventListener('blur', function(e) {
            let value = e.target.value.trim();
            if (value && !value.includes('.myshopify.com')) {
                value = value.replace(/https?:\/\//, '').replace(/\/.*/, '');
                if (!value.endsWith('.myshopify.com')) {
                    value += '.myshopify.com';
                }
                e.target.value = value;
            }
        });
        
        // Form validation
        document.querySelector('form').addEventListener('submit', function(e) {
            const shopInput = document.getElementById('shop');
            const value = shopInput.value.trim();
            
            if (!value.endsWith('.myshopify.com')) {
                e.preventDefault();
                shopInput.focus();
                shopInput.style.borderColor = '#ef4444';
                return false;
            }
            
            return true;
        });
    </script>
</body>
</html>
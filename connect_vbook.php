<?php
// connect_vbook.php - FINAL (Two DB Connections)

session_start();

require_once('db.php');        // vBook DB → $pdo_vbook
require_once('db_config.php'); // Shopify DB → $pdo

header('Content-Type: application/json');

// Get input
$input = json_decode(file_get_contents('php://input'), true);

if (!$input) {
    echo json_encode(['success' => false, 'message' => 'Invalid input']);
    exit;
}

$shop = $input['shop'] ?? '';
$tenantId = $input['tenant_id'] ?? '';
$email = $input['email'] ?? '';
$password = $input['password'] ?? '';

// Validate input
if (empty($shop) || empty($tenantId) || empty($email) || empty($password)) {
    echo json_encode([
        'success' => false,
        'message' => 'All fields are required'
    ]);
    exit;
}

try {

    // ✅ STEP 1: Validate user from vBook DB
    $stmt = $pdo_vbook->prepare("
        SELECT id, password_hash 
        FROM users 
        WHERE tenant_id = ? AND email = ? AND is_active = 1
        LIMIT 1
    ");

    $stmt->execute([$tenantId, $email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        echo json_encode([
            'success' => false,
            'message' => 'Invalid vBook credentials'
        ]);
        exit;
    }

    // ✅ STEP 2: Update Shopify DB (shops table)
    $stmt = $pdo->prepare("
        UPDATE shops 
        SET vbook_connected = 1, 
            vbook_tenant_id = ?, 
            vbook_email = ?,
            vbook_connected_at = NOW() 
        WHERE shop_domain = ?
    ");

    $stmt->execute([$tenantId, $email, $shop]);

    if ($stmt->rowCount() > 0) {
        echo json_encode([
            'success' => true,
            'message' => 'vBook connected successfully!'
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'message' => 'Shop not found in Shopify DB'
        ]);
    }

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Error: ' . $e->getMessage()
    ]);
}
?>
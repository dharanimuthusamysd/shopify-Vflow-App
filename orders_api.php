<?php

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once(__DIR__ . '/db_config.php');

// =====================================
// GET INPUTS
// =====================================

$shop =
    $_GET['shop'] ??
    $_POST['shop'] ??
    '';

$action =
    $_GET['action'] ??
    $_POST['action'] ??
    '';

if (empty($shop)) {

    echo json_encode([
        'success' => false,
        'error' => 'Shop domain required'
    ]);

    exit();
}

// =====================================
// CLEAN SHOP DOMAIN
// =====================================

$shop = preg_replace(
    '/https?:\/\//',
    '',
    $shop
);

$shop = preg_replace(
    '/\.myshopify\.com.*/',
    '',
    $shop
);

$shop .= '.myshopify.com';

// =====================================
// GET ACCESS TOKEN
// =====================================

$stmt = $pdo->prepare("
    SELECT access_token
    FROM shops
    WHERE shop_domain = ?
");

$stmt->execute([$shop]);

$data = $stmt->fetch();

if (!$data) {

    echo json_encode([

        'success' => false,

        'error' => 'App not installed'

    ]);

    exit();
}

$token = $data['access_token'];

// =====================================
// ROUTER
// =====================================

switch ($action) {

    case 'get_orders':
        getOrders($shop, $token);
        break;

    case 'fulfill_order':
        fulfillOrder($shop, $token);
        break;

    default:

        echo json_encode([

            'success' => false,

            'error' => 'Invalid action'

        ]);
}

// =====================================
// GET ORDERS
// =====================================

function getOrders($shop, $token)
{
    $url =
        "https://{$shop}/admin/api/2024-01/orders.json?status=any&limit=250";

    $ch = curl_init($url);

    curl_setopt_array($ch, [

        CURLOPT_RETURNTRANSFER => true,

        CURLOPT_HTTPHEADER => [

            'X-Shopify-Access-Token: ' . $token

        ]

    ]);

    $response = curl_exec($ch);

    curl_close($ch);

    $data = json_decode($response, true);

    echo json_encode([

        'success' => true,

        'orders' => $data['orders'] ?? []

    ]);
}

// =====================================
// FULFILL ORDER
// =====================================

function fulfillOrder($shop, $token)
{
    $input = json_decode(
        file_get_contents('php://input'),
        true
    );

    if (empty($input['order_id'])) {

        echo json_encode([

            'success' => false,

            'error' => 'Order ID required'

        ]);

        return;
    }

    $orderId =
        $input['order_id'];

    $trackingNumber =
        $input['tracking_number'] ?? '';

    $company =
        $input['company'] ?? '';

    // =================================
    // STEP 1
    // GET FULFILLMENT ORDER
    // =================================

    $url =
        "https://{$shop}/admin/api/2024-01/orders/{$orderId}/fulfillment_orders.json";

    $ch = curl_init($url);

    curl_setopt_array($ch, [

        CURLOPT_RETURNTRANSFER => true,

        CURLOPT_HTTPHEADER => [

            'X-Shopify-Access-Token: ' . $token

        ]

    ]);

    $response = curl_exec($ch);

    curl_close($ch);

    $data = json_decode($response, true);

    if (empty($data['fulfillment_orders'][0]['id'])) {

        echo json_encode([

            'success' => false,

            'error' => 'No fulfillment order found'

        ]);

        return;
    }

    $fulfillmentOrderId =
        $data['fulfillment_orders'][0]['id'];

    // =================================
    // STEP 2
    // CREATE FULFILLMENT
    // =================================

    $payload = [

        "fulfillment" => [

            "message" => "Order shipped",

            "notify_customer" => true,

            "tracking_info" => [

                "number" => $trackingNumber,

                "company" => $company

            ],

            "line_items_by_fulfillment_order" => [

                [

                    "fulfillment_order_id" =>
                        $fulfillmentOrderId

                ]

            ]
        ]
    ];

    $url =
        "https://{$shop}/admin/api/2024-01/fulfillments.json";

    $ch = curl_init($url);

    curl_setopt_array($ch, [

        CURLOPT_RETURNTRANSFER => true,

        CURLOPT_POST => true,

        CURLOPT_POSTFIELDS =>
            json_encode($payload),

        CURLOPT_HTTPHEADER => [

            'X-Shopify-Access-Token: ' . $token,

            'Content-Type: application/json'

        ]

    ]);

    $response = curl_exec($ch);

    $http =
        curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    $result = json_decode($response, true);

    if ($http == 201) {

        echo json_encode([

            'success' => true,

            'message' =>
                'Order fulfilled successfully',

            'data' => $result

        ]);

    } else {

        echo json_encode([

            'success' => false,

            'error' => $result

        ]);
    }
}

?>
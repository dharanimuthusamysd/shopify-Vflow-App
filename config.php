<?php
// config.php - APP CONFIGURATION
define('SHOPIFY_API_KEY', 'your_api_key_here');
define('SHOPIFY_API_SECRET', 'your_api_secret_here');
define('APP_URL', 'your_app_url_here');
define('APP_NAME', 'Shoppilot');
define('APP_VERSION', '1.0.0');

// Define all required scopes
define('SHOPIFY_APP_SCOPES', implode(',', [
    'read_products',
    'write_products',
    'read_orders',
    'write_orders',
    'read_customers',
    'write_customers',
    'read_inventory',
    'write_inventory',
    'read_fulfillments',
    'write_fulfillments',
    'read_draft_orders',
    'write_draft_orders',
    'read_discounts',
    'write_discounts',
    'read_content',
    'write_content',
    'read_themes',
    'write_themes',
    'read_script_tags',
    'write_script_tags',
    'read_shipping',
    'write_shipping',
    'read_analytics',
    'read_files',
    'write_files',
    'read_marketplaces',
    'write_marketplaces',
    'read_locations'
]));

// Billing Configuration
define('APP_SUBSCRIPTION_NAME', 'Shoppilot Pro Plan');
define('APP_SUBSCRIPTION_PRICE', 9.99);
define('APP_TRIAL_DAYS', 14);
define('APP_TEST_MODE', true); // Set to false for production

// Webhook Configuration
define('WEBHOOK_BATCH_SIZE', 20); // Install webhooks in batches
?>
<?php
// Copy this file to api/config.local.php and fill in your own values.
// config.local.php is ignored by git: every team member keeps their own settings (and the API key stays private).
// Environment variables (DB_HOST, DB_PORT, DB_PASSWORD, CF_MOCKGATEWAY_KEY, ...) still take priority.
return [
    // Database - XAMPP default: port 3306, password ''  |  MAMP default: port 8889, password 'root'
    'host'     => '127.0.0.1',
    'port'     => '3306',
    'name'     => 'courierflow',
    'user'     => 'root',
    'password' => '',

    // WP1 payments - MockGateway (mockgateway.com, "Stripe" template). Ask Noah for the slug and test key.
    'mockgateway_slug' => '',
    'mockgateway_key'  => '',

    // 'mockgateway' (normal) or 'simulation' (offline fallback for the demo: no internet needed)
    'payment_mode'     => 'mockgateway',
];

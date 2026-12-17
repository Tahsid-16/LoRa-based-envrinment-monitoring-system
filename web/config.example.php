<?php
// Copy this file to config.php and fill in your own values.
// config.php is git-ignored and blocked from the web by .htaccess.
return [
    // MySQL on XAMPP. Use the least-privilege user created in database/schema.sql.
    'db_dsn'  => 'mysql:host=localhost;dbname=env_monitor_db;charset=utf8mb4',
    'db_user' => 'lora_app',
    'db_pass' => 'change-this-password',

    // Gateways must send one of these keys in the X-API-Key header.
    // Generate a long random key with XAMPP's PHP:
    //   C:\xampp\php\php.exe -r "echo bin2hex(random_bytes(24));"
    // Put the same key in firmware/lora_receiver/config.h.
    'api_keys' => [
        'GW1' => 'replace-with-a-long-random-key',
    ],

    // Time zone used for timestamps shown by the API (should match the PC / MySQL clock).
    'timezone' => 'Asia/Dhaka',

    // Largest request body accepted by api/ingest.php (bytes).
    'max_body_bytes' => 2048,
];

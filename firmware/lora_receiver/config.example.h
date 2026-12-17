// Copy this file to config.h (same folder) and fill in your values.
// config.h is git-ignored so your Wi-Fi password and API key stay private.
#pragma once

#define WIFI_SSID   "your-wifi-name"
#define WIFI_PASS   "your-wifi-password"

// PC running XAMPP: use its LAN IP address (run `ipconfig` on the PC), not "localhost".
#define SERVER_URL  "http://192.168.0.100/lora-monitor/api/ingest.php"

// Must match an entry in web/config.php  'api_keys' => ['GW1' => '...']
#define GATEWAY_ID  "GW1"
#define API_KEY     "replace-with-a-long-random-key"

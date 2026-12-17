<?php
/*
 * POST /api/ingest.php — the gateway sends one reading here as JSON.
 *
 * Security and validation:
 *   - POST only (405), JSON only (415), body size limit (413)
 *   - X-API-Key header checked against config with a constant-time compare (401);
 *     the key also fixes which gateway_id the sender may claim (403)
 *   - strict schema: required fields, exact JSON types, value ranges, no unknown fields (400)
 *   - prepared statement insert; repeated packet (node_id, boot_id, seq) -> 409, so gateway retries are safe
 *   - every rejection is written to the ingest_log table; DB error details never reach the client
 *   - after saving, the reading is checked against the alert rules (lib/alerts.php)
 */
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/alerts.php';

$rawBody = '';

function reject(int $code, string $reason): never
{
    global $rawBody;
    try {
        $st = db()->prepare('INSERT INTO ingest_log (ip, http_status, reason, payload) VALUES (?, ?, ?, ?)');
        $st->execute([
            $_SERVER['REMOTE_ADDR'] ?? null,
            $code,
            substr($reason, 0, 200),
            $rawBody === '' ? null : substr($rawBody, 0, 1000),
        ]);
    } catch (Throwable $e) {
        error_log('LoRa monitor: could not write ingest_log: ' . $e->getMessage());
    }
    json_out($code, ['status' => 'error', 'error' => $reason]);
}

$cfg = app_config();

// 1. Method
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    reject(405, 'Method not allowed, use POST');
}

// 2. Authentication (before reading the body, so unauthenticated clients get nothing more)
$givenKey = (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
$gateway = null;
foreach (($cfg['api_keys'] ?? []) as $gwId => $key) {
    if ($givenKey !== '' && hash_equals((string)$key, $givenKey)) {
        $gateway = (string)$gwId;
    }
}
if ($gateway === null) {
    reject(401, $givenKey === '' ? 'Missing X-API-Key header' : 'Invalid API key');
}

// 3. Content type and size
$maxBytes = (int)($cfg['max_body_bytes'] ?? 2048);
$rawBody = (string)file_get_contents('php://input', false, null, 0, $maxBytes + 1);
if (strlen($rawBody) > $maxBytes) {
    $rawBody = substr($rawBody, 0, 200);
    reject(413, "Body larger than $maxBytes bytes");
}
if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) {
    reject(415, 'Content-Type must be application/json');
}

// 4. Parse
try {
    $data = json_decode($rawBody, false, 4, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    reject(400, 'Malformed JSON');
}
if (!is_object($data)) {
    reject(400, 'JSON body must be an object');
}
$data = get_object_vars($data);

// 5. Schema: field => [type, required, min, max]   (strings use a pattern instead of min/max)
$schema = [
    'node_id'    => ['str', true,  NODE_ID_PATTERN],
    'gateway_id' => ['str', false, NODE_ID_PATTERN],
    'boot_id'    => ['int', true,  0, 65535],
    'seq'        => ['int', true,  0, 4294967295],
    't_bmp'      => ['num', false, -40, 85],
    't_dht'      => ['num', false, -40, 85],
    'humidity'   => ['num', false, 0, 100],
    'pressure'   => ['num', false, 300, 1100],
    'vbat_mv'    => ['int', false, 0, 6000],
    'rssi'       => ['int', false, -164, 0],
    'snr'        => ['num', false, -32, 32],
    'freq_error' => ['int', false, -500000, 500000],
    'sf'         => ['int', false, 6, 12],
    'bw'         => ['int', false, 7800, 500000],
];

foreach (array_keys($data) as $field) {
    if (!array_key_exists($field, $schema)) {
        reject(400, 'Unknown field: ' . substr((string)$field, 0, 40));
    }
}

$clean = [];
foreach ($schema as $field => $rule) {
    $v = $data[$field] ?? null;
    [$type, $required] = $rule;
    if ($v === null) {
        if ($required) reject(400, "Missing required field: $field");
        $clean[$field] = null;
        continue;
    }
    switch ($type) {
        case 'str':
            if (!is_string($v) || !preg_match($rule[2], $v)) reject(400, "Invalid $field");
            break;
        case 'int':
            if (!is_int($v)) reject(400, "$field must be an integer");
            if ($v < $rule[2] || $v > $rule[3]) reject(400, "$field out of range ({$rule[2]} to {$rule[3]})");
            break;
        case 'num':
            if (!is_int($v) && !is_float($v)) reject(400, "$field must be a number");
            if (!is_finite((float)$v) || $v < $rule[2] || $v > $rule[3]) reject(400, "$field out of range ({$rule[2]} to {$rule[3]})");
            $v = (float)$v;
            break;
    }
    $clean[$field] = $v;
}

if ($clean['t_bmp'] === null && $clean['t_dht'] === null && $clean['humidity'] === null && $clean['pressure'] === null) {
    reject(400, 'Reading contains no sensor values');
}
if ($clean['gateway_id'] === null) {
    $clean['gateway_id'] = $gateway;
} elseif ($clean['gateway_id'] !== $gateway) {
    reject(403, 'gateway_id does not match the API key');
}

// 6. Store
$cols = array_keys($schema);
$sql = 'INSERT INTO readings (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
try {
    $st = db()->prepare($sql);
    $st->execute(array_map(fn($c) => $clean[$c], $cols));
} catch (PDOException $e) {
    if ($e->getCode() === '23000') {
        // Same packet already stored (gateway retry after a lost reply). Not an error for the gateway.
        json_out(409, ['status' => 'duplicate', 'error' => 'Reading already stored']);
    }
    error_log('LoRa monitor insert failed: ' . $e->getMessage());
    reject(500, 'Database error');
}

$id = (int)db()->lastInsertId();

// 7. Check alert rules. A problem here must never make the gateway resend the reading.
try {
    evaluate_reading($clean);
} catch (Throwable $e) {
    error_log('LoRa monitor alert check failed: ' . $e->getMessage());
}

json_out(201, ['status' => 'ok', 'id' => $id]);

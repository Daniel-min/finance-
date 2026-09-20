<?php
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';
require_login();
require_once APP_ROOT . '/includes/db.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method not allowed']);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data) || empty($data['date'])) {
    http_response_code(400);
    echo json_encode(['error' => 'bad payload']);
    exit;
}

$date = $data['date'];
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    http_response_code(400);
    echo json_encode(['error' => 'bad date format']);
    exit;
}

function clean_map($arr): array
{
    $out = [];
    if (!is_array($arr)) return $out;
    foreach ($arr as $name => $value) {
        $name = trim((string)$name);
        if ($name === '') continue;
        $out[$name] = (float)$value;
    }
    return $out;
}

$financial = clean_map($data['financial'] ?? []);
$property = clean_map($data['property'] ?? []);
$investments = clean_map($data['investments'] ?? []);
$usdRate = isset($data['usd_rate']) && $data['usd_rate'] !== null ? (float)$data['usd_rate'] : null;

$sumOf = fn($arr) => array_sum($arr);
$totalRub = $sumOf($financial) + $sumOf($property) + $sumOf($investments);
if ($totalRub <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'total is zero']);
    exit;
}
$totalUsd = ($usdRate && $usdRate > 0) ? $totalRub / $usdRate : null;

$pdo = db();
$pdo->exec("CREATE TABLE IF NOT EXISTS capital_snapshots (
    id INT AUTO_INCREMENT PRIMARY KEY,
    snapshot_date DATE NOT NULL,
    usd_rate DECIMAL(10,4) NULL,
    financial_json TEXT NOT NULL,
    property_json TEXT NOT NULL,
    investments_json TEXT NOT NULL,
    total_rub DECIMAL(16,2) NOT NULL,
    total_usd DECIMAL(16,2) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_date (snapshot_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$stmt = $pdo->prepare('INSERT INTO capital_snapshots
    (snapshot_date, usd_rate, financial_json, property_json, investments_json, total_rub, total_usd)
    VALUES (?,?,?,?,?,?,?)
    ON DUPLICATE KEY UPDATE
        usd_rate = VALUES(usd_rate),
        financial_json = VALUES(financial_json),
        property_json = VALUES(property_json),
        investments_json = VALUES(investments_json),
        total_rub = VALUES(total_rub),
        total_usd = VALUES(total_usd)');
$stmt->execute([
    $date,
    $usdRate,
    json_encode($financial, JSON_UNESCAPED_UNICODE),
    json_encode($property, JSON_UNESCAPED_UNICODE),
    json_encode($investments, JSON_UNESCAPED_UNICODE),
    $totalRub,
    $totalUsd,
]);

echo json_encode(['ok' => true, 'total_rub' => $totalRub, 'total_usd' => $totalUsd]);

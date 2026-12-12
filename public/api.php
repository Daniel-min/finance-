<?php
/**
 * API дашборда портфеля для внешних клиентов (Игорь, CLI на сервере).
 * Авторизация — токен в заголовке X-Fund-Token (или ?token=).
 *
 * GET  api.php[?account=X]   — данные портфеля, только чтение
 * POST api.php action=parse  — разобрать PDF отчёта, ничего не сохраняя (предпросмотр)
 * POST api.php action=save   — разобрать и сохранить в базу; нужен заголовок X-Fund-Confirm: yes
 */
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/api_token.php';

header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: application/json; charset=utf-8');

$token = $_SERVER['HTTP_X_FUND_TOKEN'] ?? ($_GET['token'] ?? '');
if (!is_string($token) || $token === '' || !hash_equals(FUND_API_TOKEN, $token)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

function out(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action !== 'parse' && $action !== 'save') {
        out(['ok' => false, 'error' => 'unknown action: parse | save'], 400);
    }
    if ($action === 'save' && (($_SERVER['HTTP_X_FUND_CONFIRM'] ?? '') !== 'yes')) {
        out(['ok' => false, 'error' => 'save needs header X-Fund-Confirm: yes'], 428);
    }

    require_once APP_ROOT . '/includes/parser_bridge.php';

    $file = $_FILES['report'] ?? null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        out(['ok' => false, 'error' => 'нет файла report (multipart) или ошибка загрузки'], 400);
    }
    if ($file['size'] > MAX_UPLOAD_BYTES) {
        out(['ok' => false, 'error' => 'файл слишком большой'], 413);
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if ($mime !== 'application/pdf') {
        out(['ok' => false, 'error' => 'ожидается PDF, получено ' . $mime], 415);
    }

    try {
        $parsed = parse_report_pdf($file['tmp_name']);
    } catch (Throwable $e) {
        out(['ok' => false, 'error' => 'разбор не удался: ' . $e->getMessage()], 422);
    }

    $meta = $parsed['meta'] ?? [];
    $preview = [
        'account' => $meta['account_number'] ?? null,
        'report_date' => $meta['report_date'] ?? null,
        'period_from' => $meta['period_from'] ?? null,
        'period_to' => $meta['period_to'] ?? null,
        'total_value' => $meta['total_value'] ?? null,
        'total_profit' => $meta['total_profit'] ?? null,
        'total_profit_pct' => $meta['total_profit_pct'] ?? null,
        'positions' => count($parsed['holdings'] ?? []),
        'unparsed' => count($parsed['unparsed'] ?? []),
        'filename' => $file['name'],
    ];

    if ($action === 'parse') {
        out(['ok' => true, 'mode' => 'parse', 'preview' => $preview]);
    }

    require_once APP_ROOT . '/includes/report_store.php';
    try {
        $id = save_report($parsed, $file['name']);
    } catch (Throwable $e) {
        out(['ok' => false, 'error' => 'не сохранено: ' . $e->getMessage()], 422);
    }
    out(['ok' => true, 'mode' => 'save', 'report_id' => $id, 'preview' => $preview]);
}

// Рейтинг фондов на весь рынок (страница funds.php): тот же набор, что видит страница.
if (($_GET['action'] ?? '') === 'market_ratings') {
    require_once APP_ROOT . '/includes/page_data.php';
    require_once APP_ROOT . '/includes/market_data.php';
    try {
        $force = isset($_GET['refresh']) && $_GET['refresh'] !== '';
        $mk = market_rows($force);
        echo json_encode([
            'ok' => true,
            'generated_at' => date('c'),
            'data' => $mk,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        out(['ok' => false, 'error' => 'internal'], 500);
    }
    exit;
}

// Рейтинг акций на весь ликвидный рынок (страница stocks.php): список + поля.
if (($_GET['action'] ?? '') === 'stock_ratings') {
    require_once APP_ROOT . '/includes/stock_data.php';
    try {
        $force = isset($_GET['refresh']) && $_GET['refresh'] !== '';
        $mk = stock_rows($force);
        echo json_encode([
            'ok' => true,
            'generated_at' => date('c'),
            'data' => $mk,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        out(['ok' => false, 'error' => 'internal'], 500);
    }
    exit;
}

require_once APP_ROOT . '/includes/page_data.php';

$account = isset($_GET['account']) && $_GET['account'] !== '' ? (string)$_GET['account'] : null;

try {
    $ctx = build_page_data($account);
    echo json_encode([
        'ok' => true,
        'generated_at' => date('c'),
        'data' => $ctx['data'],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    out(['ok' => false, 'error' => 'internal'], 500);
}

<?php
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';
require_login();
require_once APP_ROOT . '/includes/parser_bridge.php';
require_once APP_ROOT . '/includes/report_store.php';

$error = null;
$notice = null;

function fmt($n, $suffix = '')
{
    if ($n === null) return '—';
    return number_format((float)$n, 2, ',', ' ') . $suffix;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'parse') {
        $files = $_FILES['report'] ?? null;
        if (!$files || empty($files['name'][0])) {
            $error = 'Файлы не выбраны';
        } else {
            if (!is_dir(UPLOAD_DIR)) {
                mkdir(UPLOAD_DIR, 0755, true);
            }
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $pending = [];
            $errors = [];
            $count = count($files['name']);
            for ($i = 0; $i < $count; $i++) {
                $originalName = $files['name'][$i];
                if ($files['error'][$i] !== UPLOAD_ERR_OK) {
                    $errors[] = "$originalName: ошибка загрузки";
                    continue;
                }
                if ($files['size'][$i] > MAX_UPLOAD_BYTES) {
                    $errors[] = "$originalName: файл слишком большой";
                    continue;
                }
                $tmpName = $files['tmp_name'][$i];
                $mime = finfo_file($finfo, $tmpName);
                if ($mime !== 'application/pdf') {
                    $errors[] = "$originalName: ожидается PDF";
                    continue;
                }
                $storedPath = UPLOAD_DIR . '/' . uniqid('rep_', true) . '.pdf';
                if (!move_uploaded_file($tmpName, $storedPath)) {
                    $errors[] = "$originalName: не удалось сохранить файл";
                    continue;
                }
                try {
                    $parsed = parse_report_pdf($storedPath);
                    $pending[] = [
                        'data' => $parsed,
                        'original_filename' => $originalName,
                        'stored_path' => $storedPath,
                    ];
                } catch (ParserError $e) {
                    @unlink($storedPath);
                    $errors[] = "$originalName: " . $e->getMessage();
                }
            }
            finfo_close($finfo);
            if ($pending) {
                $_SESSION['pending_reports'] = $pending;
            }
            if ($errors) {
                $error = implode('; ', $errors);
            }
        }
    } elseif ($action === 'confirm') {
        if (empty($_SESSION['pending_reports'])) {
            $error = 'Нет данных для сохранения — загрузите файлы заново';
        } else {
            $savedCount = 0;
            $errors = [];
            foreach ($_SESSION['pending_reports'] as $pending) {
                try {
                    save_report($pending['data'], $pending['original_filename']);
                    $savedCount++;
                } catch (Throwable $e) {
                    $errors[] = $pending['original_filename'] . ': ' . $e->getMessage();
                }
            }
            unset($_SESSION['pending_reports']);
            if ($errors) {
                $error = 'Сохранено ' . $savedCount . ', с ошибками: ' . implode('; ', $errors);
            } else {
                header('Location: index.php?saved=' . $savedCount);
                exit;
            }
        }
    } elseif ($action === 'cancel') {
        foreach ($_SESSION['pending_reports'] ?? [] as $pending) {
            @unlink($pending['stored_path']);
        }
        unset($_SESSION['pending_reports']);
        $notice = 'Загрузка отменена';
    }
}

$pendingList = $_SESSION['pending_reports'] ?? [];
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<title>Загрузка отчёта — Портфель</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=PT+Serif:wght@400;700&family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=5">
</head>
<body>
<nav><a href="index.php">← Дашборд</a> <a href="calculator.php">Калькулятор</a> <a href="capital.php">Капитал</a> <a href="flows.php">Доходы/Расходы</a> <a href="logout.php" class="right">Выйти</a></nav>
<main>
<h1>Загрузка отчёта ВТБ</h1>

<?php if ($error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endif; ?>
<?php if ($notice): ?><p class="notice"><?= htmlspecialchars($notice) ?></p><?php endif; ?>

<?php if (!$pendingList): ?>
    <form method="post" enctype="multipart/form-data" class="card">
        <input type="hidden" name="action" value="parse">
        <input type="file" name="report[]" accept="application/pdf" multiple required>
        <button type="submit">Разобрать</button>
    </form>
<?php else: ?>
    <form method="post" class="inline-form">
        <input type="hidden" name="action" value="confirm">
        <button type="submit" class="primary">Сохранить всё в базу (<?= count($pendingList) ?>)</button>
    </form>
    <form method="post" class="inline-form">
        <input type="hidden" name="action" value="cancel">
        <button type="submit" class="secondary">Отменить всё</button>
    </form>
<?php foreach ($pendingList as $pending):
    $d = $pending['data'];
    $meta = $d['meta'];
?>
    <div class="card">
        <h2>Превью — проверьте перед сохранением</h2>
        <p><strong>Счёт:</strong> <?= htmlspecialchars($meta['account_number'] ?? '—') ?> &nbsp;
           <strong>Дата отчёта:</strong> <?= htmlspecialchars($meta['report_date'] ?? '—') ?>
           (период <?= htmlspecialchars($meta['period_from'] ?? '—') ?> — <?= htmlspecialchars($meta['period_to'] ?? '—') ?>)</p>
        <p><strong>Стоимость портфеля:</strong> <?= fmt($meta['total_value'], ' ₽') ?>,
           прибыль <?= fmt($meta['total_profit'], ' ₽') ?> (<?= fmt($meta['total_profit_pct'], '%') ?>)</p>

        <h3>Категории</h3>
        <table>
        <tr><th>Категория</th><th>Стоимость</th><th>Прибыль</th><th>%</th></tr>
        <?php foreach ($d['categories'] as $c): ?>
            <tr>
                <td><?= htmlspecialchars($c['category'] ?? '—') ?></td>
                <td><?= fmt($c['total_value'], ' ₽') ?></td>
                <td><?= fmt($c['total_profit'] ?? null, ' ₽') ?></td>
                <td><?= fmt($c['total_profit_pct'] ?? null, '%') ?></td>
            </tr>
        <?php endforeach; ?>
        </table>

        <h3>Состав портфеля (<?= count($d['holdings']) ?> позиций уверенно<?= $d['unparsed'] ? ', ' . count($d['unparsed']) . ' требуют проверки' : '' ?>)</h3>
        <table>
        <tr><th>Бумага</th><th>Кол-во</th><th>Стоимость</th><th>Прибыль</th><th>Доля</th></tr>
        <?php foreach ($d['holdings'] as $h): ?>
            <tr>
                <td><?= htmlspecialchars($h['name']) ?> <span class="muted"><?= htmlspecialchars($h['category'] ?? '') ?></span></td>
                <td><?= fmt($h['quantity']) ?></td>
                <td><?= fmt($h['current_value'], ' ₽') ?></td>
                <td><?= fmt($h['profit'], ' ₽') ?></td>
                <td><?= fmt($h['share_pct'], '%') ?></td>
            </tr>
        <?php endforeach; ?>
        <?php foreach ($d['unparsed'] as $u): ?>
            <tr class="low-confidence">
                <td colspan="5">⚠ не разобрано (<?= htmlspecialchars($u['category'] ?? '?') ?>): <?= htmlspecialchars($u['raw']) ?></td>
            </tr>
        <?php endforeach; ?>
        </table>

        <h3>Выплаты (<?= count($d['dividends']) ?>)</h3>
        <p>
            <?php foreach ($d['dividends_totals_rub'] as $kind => $total): ?>
                <?= $kind === 'coupon' ? 'Купоны' : 'Дивиденды' ?>: <?= fmt($total, ' ₽') ?>&nbsp;&nbsp;
            <?php endforeach; ?>
        </p>

        <h3>Комиссии и налоги</h3>
        <?php if ($d['fees']): $f = $d['fees']; ?>
        <p>Брокерская: <?= fmt($f['brokerage_fee'], ' ₽') ?>,
           биржевая: <?= fmt($f['exchange_fee'], ' ₽') ?>,
           налоги: <?= fmt($f['taxes'], ' ₽') ?>,
           итого: <?= fmt($f['total'], ' ₽') ?></p>
        <?php else: ?><p class="muted">Не найдено</p><?php endif; ?>

        <?php if ($d['cash_flows']): $cf = $d['cash_flows']; ?>
        <h3>Пополнения/выводы</h3>
        <p>Пополнение: <?= fmt($cf['deposit'], ' ₽') ?>, вывод: <?= fmt($cf['withdrawal'], ' ₽') ?>,
           итого: <?= fmt($cf['total'], ' ₽') ?></p>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
<?php endif; ?>
</main>
</body>
</html>

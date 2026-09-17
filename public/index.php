<?php
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';
require_login();
require_once APP_ROOT . '/includes/db.php';

function fmt($n, $suffix = '')
{
    if ($n === null) return '—';
    return number_format((float)$n, 2, ',', ' ') . $suffix;
}

$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_report') {
    $id = (int)($_POST['id'] ?? 0);
    $pdo->prepare('DELETE FROM reports WHERE id = ?')->execute([$id]);
    header('Location: index.php');
    exit;
}

$reports = $pdo->query('SELECT * FROM reports ORDER BY report_date ASC')->fetchAll();
$latestReport = end($reports) ?: null;

$holdings = [];
if ($latestReport) {
    $stmt = $pdo->prepare(
        "SELECT * FROM holdings WHERE report_id = ? AND confidence = 'high' ORDER BY current_value DESC"
    );
    $stmt->execute([$latestReport['id']]);
    $holdings = $stmt->fetchAll();
}

$dividendsByYear = $pdo->query(
    "SELECT YEAR(payment_date) y, kind, SUM(amount_rub) total, COUNT(*) cnt
     FROM dividends GROUP BY y, kind ORDER BY y DESC"
)->fetchAll();

$recentDividends = $pdo->query(
    'SELECT d.*, r.report_date FROM dividends d JOIN reports r ON r.id = d.report_id
     ORDER BY payment_date DESC LIMIT 30'
)->fetchAll();

$chartLabels = array_map(fn($r) => $r['report_date'], $reports);
$chartValues = array_map(fn($r) => $r['total_value'], $reports);
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<title>Портфель — дашборд</title>
<link rel="stylesheet" href="assets/style.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>
</head>
<body>
<nav><span>Портфель</span> <a href="upload.php">Загрузить отчёт</a> <a href="logout.php" class="right">Выйти</a></nav>
<main>

<?php if (isset($_GET['saved'])): ?>
    <p class="notice">Сохранено отчётов: <?= (int)$_GET['saved'] ?>.</p>
<?php endif; ?>

<?php if (!$reports): ?>
    <p>Пока нет ни одного загруженного отчёта. <a href="upload.php">Загрузить первый</a>.</p>
<?php else: ?>

<div class="card">
    <h2>Капитал во времени</h2>
    <canvas id="capitalChart" height="90"></canvas>
</div>

<?php if ($latestReport): ?>
<div class="card">
    <h2>На <?= htmlspecialchars($latestReport['report_date']) ?></h2>
    <p><strong><?= fmt($latestReport['total_value'], ' ₽') ?></strong>,
       прибыль <?= fmt($latestReport['total_profit'], ' ₽') ?> (<?= fmt($latestReport['total_profit_pct'], '%') ?>)</p>

    <h3>Состав портфеля</h3>
    <table>
    <tr><th>Бумага</th><th>Категория</th><th>Кол-во</th><th>Стоимость</th><th>Доля</th></tr>
    <?php foreach ($holdings as $h): ?>
        <tr>
            <td><?= htmlspecialchars($h['name']) ?></td>
            <td class="muted"><?= htmlspecialchars($h['category'] ?? '') ?></td>
            <td><?= fmt($h['quantity']) ?></td>
            <td><?= fmt($h['current_value'], ' ₽') ?></td>
            <td><?= fmt($h['share_pct'], '%') ?></td>
        </tr>
    <?php endforeach; ?>
    </table>
</div>
<?php endif; ?>

<div class="card">
    <h2>Дивиденды и купоны по годам</h2>
    <table>
    <tr><th>Год</th><th>Тип</th><th>Сумма</th><th>Выплат</th></tr>
    <?php foreach ($dividendsByYear as $row): ?>
        <tr>
            <td><?= htmlspecialchars($row['y']) ?></td>
            <td><?= $row['kind'] === 'coupon' ? 'Купоны' : 'Дивиденды' ?></td>
            <td><?= fmt($row['total'], ' ₽') ?></td>
            <td><?= (int)$row['cnt'] ?></td>
        </tr>
    <?php endforeach; ?>
    </table>

    <h3>Последние выплаты</h3>
    <table>
    <tr><th>Дата</th><th>Бумага</th><th>Тип</th><th>Сумма</th></tr>
    <?php foreach ($recentDividends as $r): ?>
        <tr>
            <td><?= htmlspecialchars($r['payment_date']) ?></td>
            <td><?= htmlspecialchars($r['asset_name']) ?></td>
            <td><?= $r['kind'] === 'coupon' ? 'Купон' : 'Дивиденд' ?></td>
            <td><?= fmt($r['amount_rub'], ' ₽') ?></td>
        </tr>
    <?php endforeach; ?>
    </table>
</div>

<div class="card">
    <h2>Загруженные отчёты</h2>
    <table>
    <tr><th>Дата</th><th>Стоимость</th><th>Файл</th><th>Загружен</th><th></th></tr>
    <?php foreach (array_reverse($reports) as $r): ?>
        <tr>
            <td><?= htmlspecialchars($r['report_date']) ?></td>
            <td><?= fmt($r['total_value'], ' ₽') ?></td>
            <td><?= htmlspecialchars($r['original_filename']) ?></td>
            <td><?= htmlspecialchars($r['uploaded_at']) ?></td>
            <td>
                <form method="post" onsubmit="return confirm('Удалить отчёт за <?= htmlspecialchars($r['report_date']) ?>?');">
                    <input type="hidden" name="action" value="delete_report">
                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                    <button type="submit" class="danger">Удалить</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </table>
</div>

<script>
new Chart(document.getElementById('capitalChart'), {
    type: 'line',
    data: {
        labels: <?= json_encode($chartLabels) ?>,
        datasets: [{
            label: 'Стоимость портфеля, ₽',
            data: <?= json_encode($chartValues) ?>,
            borderColor: '#2563eb',
            backgroundColor: 'rgba(37,99,235,0.1)',
            fill: true,
            tension: 0.2,
        }]
    },
    options: { plugins: { legend: { display: false } } }
});
</script>

<?php endif; ?>
</main>
</body>
</html>

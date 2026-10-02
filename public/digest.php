<?php
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';
require_login();
require_once APP_ROOT . '/includes/nav.php';
require_once APP_ROOT . '/includes/db.php';
$notes = require APP_ROOT . '/includes/digest_notes.php';

$pdo = db();
$allReports = $pdo->query('SELECT * FROM reports ORDER BY report_date DESC')->fetchAll();

// Свежие данные: последние отчёты по каждому отдельному счёту, если они все новее сводного; иначе сводный.
$latestAggregate = null;
$latestByAccount = [];
foreach ($allReports as $r) {
    if (mb_stripos($r['account_number'], 'всем') !== false) {
        $latestAggregate = $latestAggregate ?? $r;
    } elseif (!isset($latestByAccount[$r['account_number']])) {
        $latestByAccount[$r['account_number']] = $r;
    }
}
$useIndividual = $latestByAccount
    && (!$latestAggregate || min(array_column($latestByAccount, 'report_date')) > $latestAggregate['report_date']);
$sourceReports = $useIndividual ? array_values($latestByAccount) : ($latestAggregate ? [$latestAggregate] : []);
$reportIds = array_column($sourceReports, 'id');
$portfolioTotal = array_sum(array_map(fn($r) => (float)$r['total_value'], $sourceReports));
$asOf = $sourceReports ? max(array_column($sourceReports, 'report_date')) : null;

$holdings = [];
$payouts = [];
if ($reportIds) {
    $in = implode(',', array_fill(0, count($reportIds), '?'));
    $stmt = $pdo->prepare("SELECT * FROM holdings WHERE report_id IN ($in) AND confidence = 'high' AND current_value > 0");
    $stmt->execute($reportIds);
    $holdings = $stmt->fetchAll();
    $stmt = $pdo->prepare("SELECT asset_name, SUM(amount_rub) total FROM dividends WHERE report_id IN ($in) GROUP BY asset_name");
    $stmt->execute($reportIds);
    foreach ($stmt->fetchAll() as $row) {
        $payouts[norm_name($row['asset_name'])] = ($payouts[norm_name($row['asset_name'])] ?? 0) + (float)$row['total'];
    }
}

function norm_name(string $s): string
{
    return mb_strtolower(preg_replace('/[\s\-«»"()]+/u', '', $s));
}

$groupMap = ['Акции' => 'stocks', 'Облигации' => 'bonds', 'Еврооблигации' => 'bonds'];
$groupOf = fn($cat) => $groupMap[$cat] ?? 'funds';

// Одна бумага на нескольких счетах — складываем.
$byKey = [];
foreach ($holdings as $h) {
    $g = $groupOf($h['category']);
    $k = $g . '|' . $h['name'];
    if (!isset($byKey[$k])) {
        $byKey[$k] = ['group' => $g, 'name' => $h['name'], 'value' => 0, 'profit' => 0, 'qty' => 0, 'cost' => 0,
                      'price' => $h['current_price'] !== null ? (float)$h['current_price'] : null, 'industry' => $h['industry']];
    }
    $e = &$byKey[$k];
    $e['value'] += (float)$h['current_value'];
    $e['qty'] += (float)$h['quantity'];
    if ($h['avg_price'] !== null && $h['quantity'] !== null) {
        $e['cost'] += (float)$h['avg_price'] * (float)$h['quantity'];
    }
    unset($e);
}

$groups = ['stocks' => [], 'funds' => [], 'bonds' => []];
foreach ($byKey as $e) {
    $e['avg'] = $e['qty'] > 0 && $e['cost'] > 0 ? $e['cost'] / $e['qty'] : null;
    $e['vs_avg'] = $e['avg'] && $e['price'] ? $e['price'] / $e['avg'] - 1 : null;
    $e['share'] = $portfolioTotal > 0 ? $e['value'] / $portfolioTotal : null;
    $note = $notes[$e['group']][$e['name']] ?? null;
    $aliases = array_merge([$e['name']], $note['aliases'] ?? []);
    $e['payouts'] = array_sum(array_map(fn($a) => $payouts[norm_name($a)] ?? 0, $aliases));
    $e['note'] = $note;
    $groups[$e['group']][] = $e;
}
foreach ($groups as &$list) {
    usort($list, fn($a, $b) => $b['value'] <=> $a['value']);
}
unset($list);

$sections = [
    'stocks' => [
        'title' => 'Акции',
        'intro' => 'Доля в бизнесе. Доход — рост цены и дивиденды; цену двигают прибыль компании, дивидендная политика, сырьё и регуляторы. Самый волатильный класс: −50% по одной бумаге здесь обычное дело.',
        'fields' => ['drivers' => 'Что движет', 'dividends' => 'Дивиденды', 'risk' => 'Риск'],
        'payoutLabel' => 'дивиденды в этом году',
    ],
    'funds' => [
        'title' => 'Фонды',
        'intro' => 'В основном ЗПИФ недвижимости: фонд владеет зданием (склад, ТЦ, офис) и сдаёт его в аренду. Доход — регулярные выплаты из аренды и переоценка объекта. Риски — один крупный арендатор, простой площадей, индексация аренды ниже инфляции, дисконт цены пая к стоимости активов и слабая ликвидность на бирже.',
        'fields' => ['asset' => 'Что внутри', 'payouts' => 'Выплаты', 'risk' => 'Риск'],
        'payoutLabel' => 'выплаты в этом году',
    ],
    'bonds' => [
        'title' => 'Облигации',
        'intro' => 'Долг компании: она платит купоны и в конце возвращает номинал. Здесь в основном валютные (юань, доллар) выпуски — рублёвая стоимость меняется вместе с курсом. Риски — курс, кредитное качество эмитента, досрочное погашение и инфраструктура выплат.',
        'fields' => ['issuer' => 'Эмитент', 'terms' => 'Условия', 'risk' => 'Риск'],
        'payoutLabel' => 'купоны в этом году',
    ],
];

function rub($n, $dec = 0) { return number_format((float)$n, $dec, ',', ' ') . ' ₽'; }
function rub_short($n) {
    $a = abs($n);
    if ($a >= 1e6) return number_format($n / 1e6, 1, ',', ' ') . ' млн ₽';
    if ($a >= 1e3) return number_format($n / 1e3, 0, ',', ' ') . ' тыс ₽';
    return rub($n);
}
function pct($x, $dec = 0) { return ($x >= 0 ? '+' : '') . number_format($x * 100, $dec, ',', ' ') . '%'; }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Дайджест портфеля</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=PT+Serif:wght@400;700&family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=7">
</head>
<body>
<?php render_nav('digest.php'); ?>
<main>

<div class="dash-header">
    <div>
        <p class="eyebrow">Личные финансы · дайджест</p>
        <h1>Что происходит с каждой бумагой</h1>
        <p class="sub">Цифры — из последних отчётов ВТБ<?= $asOf ? ' на ' . h($asOf) : '' ?>. Справки — по новостям на <?= h($notes['updated']) ?>; % — текущая цена к вашей средней цене покупки</p>
    </div>
</div>

<?php if (!$reportIds): ?>
    <div class="card"><p>Пока нет загруженных отчётов.</p></div>
<?php endif; ?>

<div class="digest-tabs">
<?php foreach ($sections as $key => $s): if (!$groups[$key]) continue; ?>
    <a href="#<?= $key ?>"><?= h($s['title']) ?> <span class="muted"><?= count($groups[$key]) ?></span></a>
<?php endforeach; ?>
</div>

<?php foreach ($sections as $key => $s):
    $list = $groups[$key];
    if (!$list) continue;
    $total = array_sum(array_column($list, 'value'));
    $totalPayouts = array_sum(array_column($list, 'payouts'));
    $withAvg = array_filter($list, fn($e) => $e['vs_avg'] !== null);
    $up = count(array_filter($withAvg, fn($e) => $e['vs_avg'] >= 0));
?>
<section class="card" id="<?= $key ?>">
    <div class="digest-head">
        <h2><?= h($s['title']) ?></h2>
        <div class="digest-stats">
            <span><b><?= rub_short($total) ?></b> · <?= $portfolioTotal > 0 ? number_format($total / $portfolioTotal * 100, 0) : '—' ?>% портфеля</span>
            <?php if ($withAvg): ?><span><b class="up"><?= $up ?></b> в плюсе · <b class="down"><?= count($withAvg) - $up ?></b> в минусе</span><?php endif; ?>
            <?php if ($totalPayouts > 0): ?><span><?= h($s['payoutLabel']) ?>: <b><?= rub_short($totalPayouts) ?></b></span><?php endif; ?>
        </div>
    </div>
    <p class="hint"><?= h($s['intro']) ?></p>

    <div class="digest-grid">
    <?php foreach ($list as $e): ?>
        <div class="mover-note">
            <div class="mover-note-head">
                <b><?= h($e['name']) ?></b>
                <?php if ($e['vs_avg'] !== null): ?><span class="<?= $e['vs_avg'] >= 0 ? 'up' : 'down' ?>"><?= pct($e['vs_avg']) ?></span><?php endif; ?>
            </div>
            <div class="muted">
                позиция <?= rub_short($e['value']) ?><?= $e['share'] !== null ? ' (' . number_format($e['share'] * 100, 1, ',', '') . '%)' : '' ?>
                <?php if ($e['avg'] && $e['price']): ?> · покупка <?= rub($e['avg'], $e['avg'] < 100 ? 2 : 0) ?> → сейчас <?= rub($e['price'], $e['price'] < 100 ? 2 : 0) ?><?php endif; ?>
                <?php if ($e['payouts'] > 0): ?> · <?= h($s['payoutLabel']) ?> <?= rub_short($e['payouts']) ?><?php endif; ?>
            </div>
            <?php if ($e['note']): ?>
                <dl class="digest-note">
                <?php foreach ($s['fields'] as $f => $label): if (empty($e['note'][$f])) continue; ?>
                    <dt><?= h($label) ?></dt><dd><?= h($e['note'][$f]) ?></dd>
                <?php endforeach; ?>
                </dl>
                <?php if (!empty($e['note']['sources'])): ?>
                    <div class="digest-sources">
                    <?php foreach (array_slice($e['note']['sources'], 0, 3) as $i => $url): ?>
                        <a href="<?= h($url) ?>" target="_blank" rel="noopener noreferrer"><?= h(parse_url($url, PHP_URL_HOST) ?: 'источник') ?></a>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <p class="muted">Справки пока нет — новая позиция. Попросите обновить дайджест.</p>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>
</section>
<?php endforeach; ?>

</main>
</body>
</html>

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
function num($x, $dec = 1) { return number_format((float)$x, $dec, ',', ' '); }
function ru_date($iso) {
    if (!$iso) return null;
    $p = explode('-', $iso);
    return count($p) === 3 ? "$p[2].$p[1].$p[0]" : (count($p) === 2 ? "$p[1].$p[0]" : $iso);
}

// Плашки ключевых показателей: [подпись, значение, пояснение, класс(up|down|warn|'')]
function metric_chips(string $group, array $e, ?array $m): array
{
    if (!$m) return [];
    $c = [];
    $price = $e['price'];
    if ($group === 'funds') {
        $prem = !empty($m['nav_per_unit']) && $price ? $price / $m['nav_per_unit'] - 1 : null;
        if ($prem !== null && abs($prem) > 1) {
            $c[] = ['Цена / СЧА', 'не сравнить', 'СЧА ' . rub($m['nav_per_unit']) . ' на пай не сходится с ценой в отчёте — проверьте вручную', 'warn'];
        } elseif ($prem !== null) {
            $c[] = [$prem >= 0 ? 'Премия к СЧА' : 'Дисконт к СЧА', pct($prem), 'СЧА ' . rub($m['nav_per_unit']) . ' на пай' . (!empty($m['nav_date']) ? ', ' . ru_date($m['nav_date']) : ''),
                    $prem > 0.15 ? 'down' : ($prem < -0.05 ? 'up' : '')];
        }
        $p12 = $m['payout_12m'] ?? null;
        if ($p12 && $price) {
            $sub = $e['avg'] ? num($p12 / $e['avg'] * 100) . '% к вашей цене' : '';
            $c[] = ['Выплаты за 12 мес', num($p12 / $price * 100) . '%', trim('к текущей цене · ' . $sub, ' ·'), ''];
        } elseif (!empty($m['last_payout'])) {
            $c[] = ['Последняя выплата', rub($m['last_payout'], 2), $m['payout_frequency'] ?? '', ''];
        }
        if (isset($m['ltv_pct']) && $m['ltv_pct'] !== null) $c[] = ['Долг (LTV)', num($m['ltv_pct'], 0) . '%', 'доля долга в активах', $m['ltv_pct'] > 40 ? 'warn' : ''];
        if (!empty($m['wault_years'])) $c[] = ['Срок аренды', num($m['wault_years']) . ' г.', 'оценка по срокам договоров', $m['wault_years'] < 3 ? 'warn' : ''];
        if (!empty($m['occupancy_pct'])) $c[] = ['Заполняемость', num($m['occupancy_pct'], 0) . '%', '', $m['occupancy_pct'] < 90 ? 'warn' : ''];
        if (!empty($m['fee_pct'])) $c[] = ['Комиссии', num($m['fee_pct'], 2) . '%', 'в год от СЧА', ''];
    } elseif ($group === 'stocks') {
        if (!empty($m['pe'])) $c[] = ['P/E', num($m['pe']), $m['pe_basis'] ?? '', ''];
        if (isset($m['div_yield_pct']) && $m['div_yield_pct'] !== null) $c[] = ['Дивдоходность', num($m['div_yield_pct']) . '%', 'прогноз на 12 мес', $m['div_yield_pct'] >= 10 ? 'up' : ''];
        $cost = $e['avg'] && $e['qty'] ? $e['avg'] * $e['qty'] : 0;
        if ($cost > 0 && $e['payouts'] > 0) $c[] = ['Ваша дивдоходность', num($e['payouts'] / $cost * 100) . '%', 'выплаты в 2026 к цене покупки', ''];
        if (isset($m['net_debt_ebitda']) && $m['net_debt_ebitda'] !== null) $c[] = ['Долг/EBITDA', num($m['net_debt_ebitda']), $m['net_debt_ebitda'] < 0 ? 'чистые деньги' : 'чистый долг', $m['net_debt_ebitda'] > 2.5 ? 'warn' : ''];
        elseif (!empty($m['roe_pct'])) $c[] = ['ROE', num($m['roe_pct'], 0) . '%', 'рентабельность капитала', ''];
        $nd = $m['next_dividend'] ?? null;
        if ($nd && ($nd['status'] ?? 'нет') !== 'нет' && !empty($nd['amount'])) {
            $c[] = ['Ближайший дивиденд', rub($nd['amount'], 2), trim(($nd['status'] ?? '') . (!empty($nd['record_date']) ? ', отсечка ' . ru_date($nd['record_date']) : '')), 'up'];
        }
    } else {
        if (!empty($m['ytm_pct'])) $c[] = ['Доходность к погашению', num($m['ytm_pct']) . '%', !empty($m['ytm_date']) ? 'на ' . ru_date($m['ytm_date']) : '', ''];
        if (!empty($m['coupon_pct'])) $c[] = ['Купон', num($m['coupon_pct'], 2) . '%', !empty($m['coupon_freq_per_year']) ? (int)$m['coupon_freq_per_year'] . ' раз в год' : '', ''];
        if (!empty($m['maturity'])) {
            $days = (int)floor((strtotime($m['maturity']) - time()) / 86400);
            $c[] = ['Погашение', ru_date($m['maturity']), $days >= 0 ? "через $days дн." : 'погашена', $days >= 0 && $days <= 120 ? 'warn' : ''];
        }
        if (!empty($m['offer_date'])) $c[] = ['Оферта', ru_date($m['offer_date']), '', 'warn'];
    }
    return $c;
}
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Дайджест портфеля</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=PT+Serif:wght@400;700&family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=9">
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

    <div class="dg-list">
    <?php foreach ($list as $e):
        $m = $e['note']['metrics'] ?? null;
        $stats = metric_chips($key, $e, $m);
        $textRows = [];
        if ($e['note']) {
            foreach ($s['fields'] as $f => $label) {
                if (!empty($e['note'][$f])) $textRows[] = [$label, $e['note'][$f]];
            }
        }
        if ($key === 'funds' && !empty($m['indexation'])) array_splice($textRows, 1, 0, [['Индексация', $m['indexation']]]);
        if ($key === 'bonds' && !empty($m['rating'])) array_splice($textRows, 1, 0, [['Рейтинг', $m['rating']]]);
    ?>
        <article class="dg-item">
            <div class="dg-side">
                <div class="dg-title">
                    <h3><?= h($e['name']) ?></h3>
                    <?php if ($key === 'bonds' && !empty($m['currency'])): ?><span class="dg-tag"><?= h($m['currency']) ?></span><?php endif; ?>
                    <?php if ($e['vs_avg'] !== null): ?><span class="dg-pct <?= $e['vs_avg'] >= 0 ? 'up' : 'down' ?>"><?= pct($e['vs_avg']) ?></span><?php endif; ?>
                </div>
                <div class="dg-meta">
                    <span><b><?= rub_short($e['value']) ?></b><?= $e['share'] !== null ? ' · ' . number_format($e['share'] * 100, 1, ',', '') . '% портфеля' : '' ?></span>
                    <?php if ($e['avg'] && $e['price']): ?><span>покупка <?= rub($e['avg'], $e['avg'] < 100 ? 2 : 0) ?> → <?= rub($e['price'], $e['price'] < 100 ? 2 : 0) ?></span><?php endif; ?>
                    <?php if ($e['payouts'] > 0): ?><span><?= h($s['payoutLabel']) ?> <?= rub_short($e['payouts']) ?></span><?php endif; ?>
                </div>
                <?php if ($stats): ?>
                <div class="dg-stats">
                    <?php foreach ($stats as [$label, $val, $sub, $cls]): ?>
                    <div class="dg-stat <?= $cls ?>" title="<?= h($sub) ?>">
                        <span><?= h($label) ?></span>
                        <b><?= h($val) ?></b>
                        <?php if ($sub): ?><small><?= h($sub) ?></small><?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="dg-body">
                <?php if ($textRows): ?>
                <dl>
                    <?php foreach ($textRows as [$label, $text]): ?>
                    <dt><?= h($label) ?></dt><dd><?= h($text) ?></dd>
                    <?php endforeach; ?>
                </dl>
                <?php else: ?>
                <p class="muted">Справки пока нет — новая позиция. Попросите обновить дайджест.</p>
                <?php endif; ?>
                <?php $srcs = array_slice(array_unique(array_merge($e['note']['sources'] ?? [], $m['sources'] ?? [])), 0, 4);
                      if ($srcs || !empty($m['as_of_note'])): ?>
                <footer class="dg-foot">
                    <?php if (!empty($m['as_of_note'])): ?><span><?= h($m['as_of_note']) ?></span><?php endif; ?>
                    <?php foreach ($srcs as $url): ?><a href="<?= h($url) ?>" target="_blank" rel="noopener noreferrer"><?= h(preg_replace('/^www\./', '', parse_url($url, PHP_URL_HOST) ?: 'источник')) ?></a><?php endforeach; ?>
                </footer>
                <?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>
    </div>
</section>
<?php endforeach; ?>

</main>
</body>
</html>

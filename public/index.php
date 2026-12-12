<?php
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';
require_login();
require_once APP_ROOT . '/includes/nav.php';
require_once APP_ROOT . '/includes/db.php';
require_once APP_ROOT . '/includes/page_data.php';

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

$ctx = build_page_data($_GET['account'] ?? null);
$pageData = $ctx['data'];
$allReports = $ctx['allReports'];
$accounts = $ctx['accounts'];
$selectedAccount = $ctx['selectedAccount'];
$recentDividends = $ctx['recentDividends'];

/**
 * Рейтинг позиций: буква, балл и разбор берутся из книг теми же данными, что
 * на страницах «Акции» (includes/stock_ratings.php) и «Фонды» (market_rows()).
 * page_data.php отдаёт рейтинг только фондам из RATING_MARKET_MAP, поэтому акции
 * и остальные позиции получают его здесь. Если книга недоступна — карта пустая,
 * в таблице честный прочерк, страница работает как раньше.
 *
 * stock_rows() здесь не вызывается: он через stock_portfolio() вызывает
 * build_page_data() второй раз за запрос, а в page_data.php функция payout_yield()
 * объявлена внутри build_page_data — повторный вызов падает с «Cannot redeclare».
 * Книга акций уже содержит посчитанные букву, балл, книгу, множитель и потенциал,
 * так что читаем её напрямую (это те же числа, что отдаёт stock_rows()).
 */
$ratingMap = [];
$ratingCriteria = ['stock' => [], 'fund' => []];
$ratingSummary = [
    'total' => count($pageData['holdings']),
    'live' => 0,
    'rated' => 0,
    'by_grade' => ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0],
    'classes' => [],
];
try {
    require_once APP_ROOT . '/includes/stock_data.php';
    require_once APP_ROOT . '/includes/market_data.php';
    require_once APP_ROOT . '/includes/price_notes.php';
    $stockUni = require APP_ROOT . '/includes/stock_universe.php';
    $fundRows = market_rows();
    $ratingCriteria['fund'] = $fundRows['criteria'] ?? [];
    $ratingCriteria['stock'] = array_map(
        fn($name, $weight) => ['name' => $name, 'weight' => $weight],
        STOCK_CRITERIA,
        STOCK_WEIGHTS
    );
    $stockBook = require APP_ROOT . '/includes/stock_ratings.php';
    unset($stockBook['__meta']);

    $fundByIsin = [];
    foreach (array_merge($fundRows['exchange'] ?? [], $fundRows['closed'] ?? []) as $f) {
        $id = (string)($f['id'] ?? $f['isin'] ?? '');
        if ($id !== '') {
            $fundByIsin[$id] = $f;
        }
    }

    foreach ($pageData['holdings'] as $h) {
        $name = (string)$h['name'];
        $key = (string)$h['category'] . '|' . $name;
        $ticker = STOCK_PORTFOLIO_NAMES[$name] ?? null;
        $isin = $ticker === null ? (RATING_MARKET_MAP[$name] ?? null) : null;
        $entry = null;
        if ($ticker !== null && isset($stockBook[$ticker])) {
            $b = $stockBook[$ticker];
            $per = is_array($b['per_share'] ?? null) ? $b['per_share'] : [];
            $marksEff = (!empty($b['normalized']) && !empty($b['marks_norm'])) ? $b['marks_norm'] : ($b['marks'] ?? []);
            if (($b['score_quality'] ?? null) !== null && ($b['grade'] ?? null) !== null) {
                $entry = [
                    'src' => 'stock',
                    'grade' => (string)$b['grade'],
                    'grade_composite' => (string)($b['grade_composite'] ?? ''),
                    'score' => round((float)$b['score_quality'], 2),
                    'score_composite' => isset($b['score']) ? round((float)$b['score'], 2) : null,
                    'price' => isset($b['price_score']) ? round((float)$b['price_score'], 2) : null,
                    'price_label' => (string)($b['price_label'] ?? ''),
                    'score_raw' => isset($b['score_raw']) ? round((float)$b['score_raw'], 2) : null,
                    'book' => (int)($b['book_n'] ?? 0),
                    'marks' => !empty($b['normalized']) && !empty($b['marks_norm']) ? $b['marks_norm'] : ($b['marks'] ?? []),
                    'marks_cur' => $b['marks'] ?? [],
                    'notes' => (static function (array $n): array { if (array_key_exists(0, $n)) { $n[0] = ''; } if (array_key_exists(4, $n)) { $n[4] = ''; } return $n; })(is_array($b['notes'] ?? null) ? array_values($b['notes']) : []),
                    'durability' => $b['durability'] ?? null,
                    'durability_note' => (string)($b['durability_note'] ?? ''),
                    'stability' => $b['stability'] ?? null,
                    'stability_note' => (string)($b['stability_note'] ?? ''),
                    'mult30' => $b['mult30'] ?? null,
                    'mult30_note' => (string)($b['mult30_note'] ?? ''),
                    'grade_note' => (string)($b['grade_note'] ?? ''),
                    'what' => (string)($b['what'] ?? ''),
                    'normalized' => !empty($b['normalized']),
                    'norm_note' => (string)($b['normalized_note'] ?? ''),
                    'score_cur' => $b['score_cur'] ?? null,
                    'grade_cur' => (string)($b['grade_cur'] ?? ''),
                    'chronic' => !empty($per['chronic']),
                    'c5_capped' => $per['c5_capped'] ?? null,
                    'ptip' => price_tip_parts([
                        'price_score' => $b['price_score'] ?? null,
                        'price_label' => (string)($b['price_label'] ?? ''),
                        'c1' => $marksEff[0] ?? null,
                        'c5' => $marksEff[4] ?? null,
                        'per_share' => $per,
                        'notes' => $b['notes'] ?? [],
                        'sector' => $stockUni[$ticker]['sector'] ?? '',
                        'is_bank' => !empty($stockUni[$ticker]['is_bank']),
                        'turnover' => $stockUni[$ticker]['turnover'] ?? null,
                        'c5_capped' => $per['c5_capped'] ?? null,
                        'data_flag' => $b['data_flag'] ?? null,
                    ]),
                ];
            }
        } elseif ($isin !== null && isset($fundByIsin[$isin])) {
            $f = $fundByIsin[$isin];
            if ($f['score'] !== null && $f['grade'] !== null) {
                $entry = [
                    'src' => 'fund',
                    'grade' => (string)$f['grade'],
                    'score' => round((float)$f['score'], 2),
                    'book' => (int)($f['filled'] ?? 0),
                    'marks' => $f['marks'] ?? [],
                    'marks_cur' => $f['marks'] ?? [],
                    'notes' => is_array($f['notes'] ?? null) ? array_values($f['notes']) : [],
                    'closed' => ($f['type'] ?? '') === 'closed',
                ];
            }
        }
        if ($entry !== null) {
            $ratingMap[$key] = $entry;
        }
    }
} catch (Throwable $e) {
    $ratingMap = [];
}

/**
 * Сводка по портфелю: сколько позиций с рейтингом, распределение букв и средний
 * балл по классам — взвешенный по стоимости позиции. Нулевые остатки (0 ₽) в
 * сводку не входят: вес нулевой, а «позицией» они уже не являются. Облигации
 * книгой не оцениваются, поэтому в средние не попадают и видны как прочерк.
 */
$ratingClass = static function (string $category): ?string {
    if ($category === 'Акции') return 'stock';
    if ($category === 'Фонды') return 'fund';
    return null;
};
$sumByClass = [];
foreach ($pageData['holdings'] as $h) {
    $value = $h['value'] !== null ? (float)$h['value'] : 0.0;
    if ($value <= 0) {
        continue;
    }
    $ratingSummary['live']++;
    $cls = $ratingClass((string)$h['category']);
    if ($cls !== null) {
        $sumByClass[$cls]['live'] = ($sumByClass[$cls]['live'] ?? 0) + 1;
    }
    $entry = $ratingMap[(string)$h['category'] . '|' . $h['name']] ?? null;
    if ($entry === null) {
        continue;
    }
    $ratingSummary['rated']++;
    if (isset($ratingSummary['by_grade'][$entry['grade']])) {
        $ratingSummary['by_grade'][$entry['grade']]++;
    }
    if ($cls !== null) {
        $sumByClass[$cls]['rated'] = ($sumByClass[$cls]['rated'] ?? 0) + 1;
        $sumByClass[$cls]['weight'] = ($sumByClass[$cls]['weight'] ?? 0.0) + $entry['score'] * $value;
        $sumByClass[$cls]['value'] = ($sumByClass[$cls]['value'] ?? 0.0) + $value;
        if (($entry['price'] ?? null) !== null) {
            $sumByClass[$cls]['price_weight'] = ($sumByClass[$cls]['price_weight'] ?? 0.0) + (float)$entry['price'] * $value;
            $sumByClass[$cls]['price_value'] = ($sumByClass[$cls]['price_value'] ?? 0.0) + $value;
        }
    }
}
foreach (['stock' => 'Акции', 'fund' => 'Фонды'] as $cls => $label) {
    $weight = $sumByClass[$cls]['value'] ?? 0.0;
    $pweight = $sumByClass[$cls]['price_value'] ?? 0.0;
    $ratingSummary['classes'][$cls] = [
        'label' => $label,
        'live' => $sumByClass[$cls]['live'] ?? 0,
        'rated' => $sumByClass[$cls]['rated'] ?? 0,
        'avg' => $weight > 0 ? round(($sumByClass[$cls]['weight'] ?? 0.0) / $weight, 2) : null,
        'avg_price' => $pweight > 0 ? round(($sumByClass[$cls]['price_weight'] ?? 0.0) / $pweight, 2) : null,
    ];
}

$pageData['ratings'] = $ratingMap;
$pageData['rtCriteria'] = $ratingCriteria;
$pageData['ratingSummary'] = $ratingSummary;

/** Балл 0–10 в русской записи: 8,43. */
function rt_num(?float $n, int $dec = 2): string
{
    return $n === null ? '—' : number_format($n, $dec, ',', ' ');
}
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Портфель — дашборд</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=PT+Serif:wght@400;700&family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=9">
<style>
  /* Портфель: 13 колонок должны влезать в экран без горизонтальной прокрутки */
  main{ max-width:1680px; }
  .table-scroll{ overflow-x:visible; }
  .table-scroll table thead th{ padding:8px 6px; font-size:10.5px; letter-spacing:.02em; }
  .table-scroll table tbody td{ padding:8px 6px; }
  .table-scroll table tbody td div{ font-size:10.5px; }

  /* Подсказка к рейтингу: разбивка по критериям (как в скринере) */
  .rating-tip{
    position:fixed; z-index:80; min-width:380px; max-width:560px; padding:12px 14px;
    background:var(--surface); border:1px solid var(--border); border-radius:12px;
    box-shadow:0 12px 32px rgba(0,0,0,.45); font-size:12.5px; line-height:1.45;
    pointer-events:none; max-height:82vh; overflow:hidden;
  }
  .rating-tip .rt-head{ font-weight:700; margin-bottom:4px; }
  .rating-tip .rt-sub{ color:var(--muted); font-size:11px; line-height:1.3; margin:0 0 8px; }
  .rating-tip .rt-row{ display:flex; align-items:flex-start; gap:8px; margin:4px 0; }
  .rating-tip .rt-body{ flex:1; min-width:0; }
  .rating-tip .rt-line{ display:flex; align-items:baseline; gap:8px; }
  .rating-tip .rt-dot{ width:9px; height:9px; border-radius:50%; flex:none; margin-top:4px; }
  .rating-tip .rt-name{ flex:1; color:var(--text-secondary); }
  .rating-tip .rt-w{ color:var(--muted); font-size:11px; }
  .rating-tip .rt-note{ color:var(--muted); font-size:11px; line-height:1.3; margin-top:0; }
  .rating-tip .rt-val{ font-weight:700; white-space:nowrap; }
  .rating-tip .rt-sum{ margin-top:7px; padding-top:6px; border-top:1px solid var(--border); }
  .rating-tip .rt-off{ color:var(--muted); font-size:11.5px; }
  .rating-tip .rt-man{ margin-top:8px; padding-top:7px; border-top:1px dashed var(--border); font-size:11.5px; }
  .rating-tip .rt-man b{ color:var(--text-primary); }
  .rating-tip .rt-was{ color:var(--muted); text-decoration:line-through; }

  /* Рейтинг в таблице позиций */
  .rt-cell{ white-space:nowrap; cursor:help; }
  .rt-cell b{ font-size:13px; }
  .rt-cell .rt-cell-score{ color:var(--text-secondary); font-variant-numeric:tabular-nums; }

  /* Сводка по портфелю над таблицей */
  .rt-sum{
    display:flex; flex-wrap:wrap; align-items:center; gap:4px 18px;
    margin:8px 0 10px; padding:8px 12px;
    background:var(--surface-2); border:1px solid var(--border); border-radius:10px;
    font-size:12.5px; color:var(--text-secondary);
  }
  .rt-sum b{ color:var(--text-primary); }
  .rt-sum .rt-sum-item{ display:inline-flex; align-items:baseline; gap:5px; }
  .rt-sum .rt-sum-lbl{ color:var(--muted); }
  .rt-sum .rt-g{ font-weight:700; }
  .rt-sum .rt-gA{ color:var(--good); }
  .rt-sum .rt-gB{ color:var(--text-primary); }
  .rt-sum .rt-gC{ color:var(--muted); }
  .rt-sum .rt-gD{ color:var(--bad); }
  .rt-sum .rt-hint{ color:var(--muted); font-size:11px; }

/* значок «можно наводить» у заголовков колонок с подсказкой */
th .hint-q{display:inline-block;width:12px;height:12px;line-height:11px;margin-left:4px;
  border:1px solid currentColor;border-radius:50%;font-size:9px;font-weight:700;text-align:center;
  opacity:.55;cursor:help;vertical-align:1px;user-select:none}
th:hover .hint-q{opacity:.9}
</style>
</head>
<body>
<?php render_nav('index.php'); ?>
<main>

<?php if (isset($_GET['saved'])): ?>
    <p class="notice">Сохранено отчётов: <?= (int)$_GET['saved'] ?>.</p>
<?php endif; ?>

<?php if (!$allReports): ?>
    <p>Пока нет ни одного загруженного отчёта. <a href="upload.php">Загрузить первый</a>.</p>
<?php else: ?>

<div class="dash-header">
    <div>
        <p class="eyebrow">Личные финансы · портфель ВТБ</p>
        <h1>Портфель ценных бумаг</h1>
        <p class="sub">Разбор официальных отчётов брокера «Аналитика портфеля»</p>
    </div>
    <form method="get" class="asof">
        Счёт:
        <select name="account" onchange="this.form.submit()" style="display:inline-block;width:auto;margin:0 0 0 6px;">
            <?php foreach ($accounts as $a): ?>
                <option value="<?= htmlspecialchars($a) ?>" <?= $a === $selectedAccount ? 'selected' : '' ?>><?= htmlspecialchars($a) ?></option>
            <?php endforeach; ?>
        </select>
    </form>
</div>

<div class="kpis" id="kpis"></div>

<div class="card">
    <h2>Капитал во времени</h2>
    <p class="hint">Стоимость портфеля на каждый загруженный отчёт по этому счёту</p>
    <div class="chart-wrap"><svg id="capChart" viewBox="0 0 1080 320"></svg><div class="tooltip" id="capTip"></div></div>
</div>

<div class="card">
    <h2>Количество бумаг</h2>
    <p class="hint">Сколько бумаг на счету в каждом отчёте — независимо от цены. Рост здесь означает покупки, а не рост рынка.</p>
    <div id="qtyContent">
        <div class="chart-wrap"><svg id="qtyChart" viewBox="0 0 1080 300"></svg><div class="tooltip" id="qtyTip"></div></div>
        <div class="legend" id="qtyLegend"></div>
        <table id="qtyTable">
            <thead><tr><th>Категория</th><th class="num">Штук</th><th class="num">Изменение</th><th class="num">Позиций</th></tr></thead>
            <tbody></tbody>
        </table>
    </div>
</div>

<div class="card">
    <h2>Ежемесячный денежный поток по счетам</h2>
    <p class="hint">Дивиденды и купоны, поступившие на каждый счёт помесячно (без сводного «по всем счетам», чтобы не задваивать)</p>
    <div class="chart-wrap"><svg id="accFlowsChart" viewBox="0 0 1080 260"></svg><div class="tooltip" id="accFlowsTip"></div></div>
    <div class="legend" id="accFlowsLegend"></div>
</div>

<div class="row2">
    <div class="card">
        <h2>Портфель по типам активов</h2>
        <p class="hint">Официальная классификация брокера</p>
        <div class="chart-wrap"><svg id="donutChart" viewBox="0 0 340 260"></svg><div class="tooltip" id="donutTip"></div></div>
        <div class="legend" id="donutLegend"></div>
    </div>
    <div class="card">
        <h2>Лидеры и аутсайдеры</h2>
        <p class="hint">Текущая цена к вашей средней цене покупки, топ‑6 в каждую сторону</p>
        <div class="chart-wrap"><svg id="moversChart" viewBox="0 0 640 300"></svg><div class="tooltip" id="moversTip"></div></div>
    </div>
</div>

<div class="card">
    <h2>Почему они лидеры и аутсайдеры</h2>
    <p class="hint">Процент из отчёта ВТБ — это не изменение за месяц, а насколько текущая цена отличается от вашей средней цены покупки. Контекст — по новостям на октябрь 2026</p>
    <div class="movers-notes">
        <div><h3 class="up">Лидеры</h3><div id="moversNotesUp"></div></div>
        <div><h3 class="down">Аутсайдеры</h3><div id="moversNotesDown"></div></div>
    </div>
</div>

<div class="card">
    <h2>Портфель по отраслям</h2>
    <p class="hint">Доля отрасли в стоимости портфеля; «Прочее» — фонды недвижимости, ПИФы и позиции без указанной отрасли</p>
    <div class="chart-wrap"><svg id="sectorChart" viewBox="0 0 1080 340"></svg><div class="tooltip" id="sectorTip"></div></div>
</div>

<div class="card">
    <div class="card-head">
        <div>
            <h2>Все позиции портфеля</h2>
            <p class="hint">классификация брокера · нажмите на заголовок для сортировки</p>
        </div>
        <div class="chips" id="catChips"></div>
    </div>
    <?php $rs = $ratingSummary; ?>
    <?php if ($rs['live'] > 0): ?>
    <div class="rt-sum">
        <span class="rt-sum-item"><span class="rt-sum-lbl">С рейтингом</span>
            <span><b><?= (int)$rs['rated'] ?></b> из <?= (int)$rs['live'] ?> позиций</span></span>
        <span class="rt-sum-item"><span class="rt-sum-lbl">Буквы</span>
            <?php foreach ($rs['by_grade'] as $g => $n): ?>
                <span class="rt-g rt-g<?= $g ?>"><?= $g ?> <b><?= (int)$n ?></b></span>
            <?php endforeach; ?>
        </span>
        <?php foreach ($rs['classes'] as $c): ?>
            <?php if ((int)$c['live'] === 0) continue; ?>
            <span class="rt-sum-item"><span class="rt-sum-lbl"><?= htmlspecialchars($c['label']) ?></span>
                <?php if ((int)$c['rated'] > 0): ?>
                    <b><?= rt_num($c['avg']) ?></b> <span class="rt-hint">качество</span>
                    <?php if ($c['avg_price'] !== null): ?>
                        · <b><?= rt_num($c['avg_price']) ?></b> <span class="rt-hint">цена</span>
                    <?php endif; ?>
                    <span class="rt-hint">· взвешено по стоимости, учтено <?= (int)$c['rated'] ?> из <?= (int)$c['live'] ?></span>
                <?php else: ?>
                    <b>нет оценённых</b> <span class="rt-hint">учтено 0 из <?= (int)$c['live'] ?></span>
                <?php endif; ?>
            </span>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="table-scroll">
        <table>
            <thead>
                <tr>
                    <th class="sortable" data-k="name">Бумага</th>
                    <th class="sortable" data-k="category">Категория</th>
                    <th class="sortable num" data-k="rating_score" title="Буква и балл качества 0–10 из книги рейтинга: у акций — шесть критериев качества (защита от инфляции, рост прибыли, качество эмитента, отдача акционерам, прозрачность, риски; A только при качестве ≥8,0, книге 7/7 и устойчивости ≥8 из 10), у фондов — своя книга. Рядом — цена словом (дивиденды и оценка компании): дёшево, нормально, дорого, очень дорого. «—» — бумаги нет в книге">Рейтинг<span class="hint-q" title="Можно наводить — покажет пояснение" aria-label="Можно наводить — покажет пояснение">?</span></th>
                    <th class="sortable num" data-k="qty">Кол-во</th>
                    <th class="sortable num" data-k="qty_delta" title="Изменение количества с прошлого отчёта">Кол-во Δ</th>
                    <th class="sortable num" data-k="price">Цена<span class="hint-q" title="Можно наводить — покажет пояснение" aria-label="Можно наводить — покажет пояснение">?</span></th>
                    <th class="sortable num" data-k="avg_price">Ср. цена</th>
                    <th class="sortable num" data-k="change_pct">Изм., %</th>
                    <th class="sortable num" data-k="yield" title="Выплаты за последние 12 мес к текущей цене; ниже — к вашей средней цене покупки. Облигации — купон к цене">Доходн., %</th>
                    <th class="sortable num" data-k="net_income" title="Верхняя цифра — выплаты за 12 мес после НДФЛ 13%. Нижняя — переоценка к средней цене покупки. В подсказке — итого и реальная">Поток / переоц., %</th>
                    <th class="sortable num" data-k="net_yield" title="Поток после НДФЛ плюс переоценка к средней цене покупки">Итого, %</th>
                    <th class="sortable num" data-k="real_net" title="Итого за вычетом инфляции (ИПЦ за 12 мес)">Реально, %</th>
                    <th class="sortable num" data-k="value">Стоимость</th>
                    <th class="sortable num" data-k="share_pct">Доля</th>
                </tr>
            </thead>
            <tbody id="holdingsBody"></tbody>
        </table>
        <p class="muted" style="font-size:12px; margin-top:10px;">
            «Поток» — выплаты за 12 месяцев после НДФЛ 13%: то, что реально приходит на счёт.
            «Переоценка» — отклонение текущей цены от средней цены покупки, то есть с момента входа. У акций и облигаций это стоимость актива,
            а у ЗПИФ — биржевая цена пая: её падение при неизменной СЧА означает не убыток, а рост дисконта.
            «Итого» = поток + переоценка. «Реально» = итого минус ИПЦ <span id="ipcNote"></span>.
            В колонке «Рейтинг» — буква и балл качества из книги рейтинга: у акций книга 128 ликвидных бумаг TQBR
            (качество — защита от инфляции, рост прибыли, качество эмитента, прозрачность и риски; устойчивость — только ограничивает букву), рядом цена словом из дивидендов и оценки компании.
            У фондов — книга рынка. Прочерк «—» значит, что бумаги в книге нет; еврооблигации книгами
            не оцениваются. В сводке взвешенный средний считается по стоимости позиции, нулевые
            остатки и позиции без рейтинга в него не входят; качество и цена усредняются отдельно.
        </p>
    </div>
</div>

<div class="card">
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
    <h2>Загруженные отчёты (все счета)</h2>
    <table>
    <tr><th>Дата</th><th>Счёт</th><th>Стоимость</th><th>Файл</th><th>Загружен</th><th></th></tr>
    <?php foreach ($allReports as $r): ?>
        <tr>
            <td><?= htmlspecialchars($r['report_date']) ?></td>
            <td class="muted"><?= htmlspecialchars($r['account_number']) ?></td>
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

<div class="rating-tip" id="ratingTip" hidden></div>
<script>
const DATA = <?= json_encode($pageData, JSON_UNESCAPED_UNICODE) ?>;

const fmtRub = n => new Intl.NumberFormat('ru-RU',{maximumFractionDigits:0}).format(Math.round(n)) + ' ₽';
const fmtRubShort = n => {
  const a = Math.abs(n);
  if(a>=1e6) return (n/1e6).toLocaleString('ru-RU',{maximumFractionDigits:1}) + ' млн ₽';
  if(a>=1e3) return (n/1e3).toLocaleString('ru-RU',{maximumFractionDigits:0}) + ' тыс ₽';
  return fmtRub(n);
};
const fmtPct = (n,digits=1) => (n>=0?'+':'') + (n*100).toFixed(digits) + '%';
const fmtInt = n => n.toLocaleString('ru-RU',{maximumFractionDigits:6});
const fmtQtyDelta = n => n==null ? '—' : n>0 ? '+'+fmtInt(n) : n<0 ? '−'+fmtInt(Math.abs(n)) : '0';
const escHtml = s => String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
const monthsShort = ['Янв','Фев','Мар','Апр','Май','Июн','Июл','Авг','Сен','Окт','Ноя','Дек'];
const fmtDateShort = iso => { const d=new Date(iso); return monthsShort[d.getMonth()] + ' ' + String(d.getFullYear()).slice(2); };
const fmtDateFull = iso => { const d=new Date(iso);
  const names=['января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];
  return d.getDate() + ' ' + names[d.getMonth()] + ' ' + d.getFullYear();
};

function svgEl(tag, attrs){
  const el = document.createElementNS('http://www.w3.org/2000/svg', tag);
  for(const k in attrs) el.setAttribute(k, attrs[k]);
  return el;
}
function niceMax(v){
  if(v<=0) return 1;
  const p = Math.pow(10, Math.floor(Math.log10(v)));
  const n = v/p;
  let m; if(n<=1) m=1; else if(n<=2) m=2; else if(n<=5) m=5; else m=10;
  return m*p;
}
function catColor(name){ return DATA.categoryColors[name] || '#898781'; }

/* ---------------- KPI strip ---------------- */
function drawKpis(){
  const qty = DATA.qtyTotal;
  const qtyDelta = qty.delta==null ? 'нет прошлого отчёта' : qty.delta===0 ? 'без изменений'
    : `${fmtQtyDelta(qty.delta)} шт к ${qty.prevDate.slice(8,10)}.${qty.prevDate.slice(5,7)}`;
  const kpis = [
    {lbl:'Стоимость портфеля', val: DATA.totalValue!=null?fmtRubShort(DATA.totalValue):'—',
     delta: DATA.totalProfitPct!=null? fmtPct(DATA.totalProfitPct)+' с начала периода' : '', dcls: (DATA.totalProfitPct||0)>=0?'up':'down'},
    {lbl:'Прибыль за период', val: DATA.totalProfit!=null?fmtRubShort(DATA.totalProfit):'—', delta:'на '+(DATA.reportDate||'—'), dcls:(DATA.totalProfit||0)>=0?'up':'down'},
    {lbl:'Дивиденды и купоны', val: fmtRubShort(DATA.dividendsYtd||0), delta:'с начала периода отчёта', dcls:'up'},
    {lbl:'Комиссии и налоги', val: DATA.feesTotal!=null?fmtRubShort(DATA.feesTotal):'—', delta:'за период', dcls:'down'},
    {lbl:'Бумаг в портфеле', val: qty.qty!=null?fmtInt(qty.qty):'—', delta:qtyDelta, dcls:qty.delta>0?'up':qty.delta<0?'down':''},
  ];
  document.getElementById('kpis').innerHTML = kpis.map(k=>`
    <div class="kpi">
      <div class="lbl">${k.lbl}</div>
      <div class="val">${k.val}</div>
      <div class="delta ${k.dcls}">${k.delta}</div>
    </div>`).join('');
}

/* ---------------- Quantity by category ---------------- */
function drawQtyChart(){
  const content = document.getElementById('qtyContent');
  const rows = DATA.qtySeries;
  if(rows.length===0){ content.innerHTML = '<p class="muted">Нет данных о количестве.</p>'; return; }
  const svg = document.getElementById('qtyChart');
  svg.innerHTML='';
  const cats = DATA.qtyByCat;
  const W=1080,H=300, M={l:78,r:20,t:16,b:36};
  const iw=W-M.l-M.r, ih=H-M.t-M.b, n=rows.length;
  const vmax = niceMax(Math.max(...rows.flatMap(r=>cats.map(c=>r.byCat[c.name]||0)))*1.08);
  const x = i => n>1 ? M.l+iw*i/(n-1) : M.l+iw/2;
  const y = v => M.t+ih-(v/vmax)*ih;
  const axisQty = v => Math.abs(v)>=10000 ? fmtInt(v/1000)+' тыс' : fmtInt(v);
  for(let t=0;t<=5;t++){
    const v=vmax*t/5, yy=y(v);
    svg.appendChild(svgEl('line',{x1:M.l,x2:W-M.r,y1:yy,y2:yy,class:'grid-line'}));
    const lbl=svgEl('text',{x:M.l-10,y:yy+4,class:'axis-text','text-anchor':'end'});
    lbl.textContent=axisQty(v); svg.appendChild(lbl);
  }
  rows.forEach((r,i)=>{
    const lbl=svgEl('text',{x:x(i),y:H-10,class:'axis-text','text-anchor':'middle'});
    lbl.textContent=fmtDateShort(r.date); svg.appendChild(lbl);
  });
  const tip=document.getElementById('qtyTip');
  cats.forEach(c=>{
    const color=catColor(c.name);
    const path=rows.map((r,i)=>`${i?'L':'M'} ${x(i)} ${y(r.byCat[c.name]||0)}`).join(' ');
    svg.appendChild(svgEl('path',{d:path,fill:'none',stroke:color,'stroke-width':2.5,'stroke-linejoin':'round','stroke-linecap':'round'}));
    rows.forEach((r,i)=>{
      const v=r.byCat[c.name]||0, cx=x(i), cy=y(v);
      svg.appendChild(svgEl('circle',{cx,cy,r:3.5,fill:'var(--surface)',stroke:color,'stroke-width':2}));
      const hit=svgEl('circle',{cx,cy,r:9,fill:'transparent'});
      hit.addEventListener('mousemove',()=>{
        const box=svg.getBoundingClientRect();
        tip.style.left=((cx/W)*box.width)+'px'; tip.style.top=((cy/H)*box.height)+'px'; tip.style.opacity=1;
        tip.innerHTML=`<b>${escHtml(c.name)}</b> · ${escHtml(r.date)} · ${fmtInt(v)} шт`;
      });
      hit.addEventListener('mouseleave',()=>tip.style.opacity=0);
      svg.appendChild(hit);
    });
  });
  document.getElementById('qtyLegend').innerHTML=cats.map(c=>
    `<div class="legend-item"><span class="swatch" style="background:${catColor(c.name)}"></span>${escHtml(c.name)} · ${fmtInt(c.qty)} шт · ${c.delta==null?'—':fmtQtyDelta(c.delta)+' шт'}</div>`
  ).join('');
  document.querySelector('#qtyTable tbody').innerHTML=cats.map(c=>`
    <tr><td>${escHtml(c.name)}</td><td class="num">${fmtInt(c.qty)}</td>
    <td class="num" style="color:${c.delta==null?'var(--muted)':c.delta>0?'var(--good)':c.delta<0?'var(--bad)':'inherit'}">${c.delta==null?'—':fmtQtyDelta(c.delta)}</td>
    <td class="num">${fmtInt(c.positions)}</td></tr>`).join('');
}

/* ---------------- Capital line chart ---------------- */
function drawCapChart(){
  const svg = document.getElementById('capChart');
  svg.innerHTML='';
  const cap = DATA.capital;
  if(cap.length===0) return;
  const W=1080,H=320, M={l:70,r:20,t:16,b:36};
  const iw=W-M.l-M.r, ih=H-M.t-M.b;
  const n = cap.length;
  const vmax = niceMax(Math.max(...cap.map(d=>d.value))*1.08);
  const x = i => n>1 ? M.l + (iw*i/(n-1)) : M.l+iw/2;
  const y = v => M.t + ih - (v/vmax)*ih;
  for(let t=0;t<=5;t++){
    const v=vmax*t/5, yy=y(v);
    svg.appendChild(svgEl('line',{x1:M.l,x2:W-M.r,y1:yy,y2:yy,class:'grid-line'}));
    const lbl=svgEl('text',{x:M.l-10,y:yy+4,class:'axis-text','text-anchor':'end'}); lbl.textContent=fmtRubShort(v); svg.appendChild(lbl);
  }
  const accent = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim();
  let path = `M ${x(0)} ${y(cap[0].value)}`;
  cap.forEach((d,i)=>{ if(i>0) path += ` L ${x(i)} ${y(d.value)}`; });
  const areaPath = path + ` L ${x(n-1)} ${y(0)} L ${x(0)} ${y(0)} Z`;
  const defs = svgEl('defs',{});
  defs.innerHTML = `<linearGradient id="capGrad" x1="0" y1="0" x2="0" y2="1">
    <stop offset="0%" stop-color="${accent}" stop-opacity="0.28"/><stop offset="100%" stop-color="${accent}" stop-opacity="0"/>
  </linearGradient>`;
  svg.appendChild(defs);
  svg.appendChild(svgEl('path',{d:areaPath, fill:'url(#capGrad)', stroke:'none'}));
  svg.appendChild(svgEl('path',{d:path, fill:'none', stroke:accent, 'stroke-width':2.5,'stroke-linejoin':'round','stroke-linecap':'round'}));
  cap.forEach((d,i)=>{
    const lbl=svgEl('text',{x:x(i),y:H-10,class:'axis-text','text-anchor':'middle'}); lbl.textContent=fmtDateShort(d.date); svg.appendChild(lbl);
  });
  const tip = document.getElementById('capTip');
  cap.forEach((d,i)=>{
    const cx=x(i), cy=y(d.value);
    svg.appendChild(svgEl('circle',{cx,cy,r:3.5, fill:'var(--surface)', stroke:accent,'stroke-width':2}));
    const hit = svgEl('rect',{x:cx-Math.max(iw/n/2,8), y:M.t, width:Math.max(iw/n,16), height:ih, fill:'transparent'});
    hit.addEventListener('mousemove', ()=>{
      const box = svg.getBoundingClientRect();
      tip.style.left = ((cx/W)*box.width)+'px'; tip.style.top = ((cy/H)*box.height)+'px'; tip.style.opacity=1;
      tip.innerHTML = `<b>${fmtDateFull(d.date)}</b><br>${fmtRub(d.value)}`;
    });
    hit.addEventListener('mouseleave', ()=> tip.style.opacity=0);
    svg.appendChild(hit);
  });
}

/* ---------------- Donut: category allocation ---------------- */
function drawDonut(){
  const svg = document.getElementById('donutChart');
  svg.innerHTML='';
  const alloc = DATA.categoryAlloc.filter(a=>a.pct>0);
  const cx=130, cy=130, r=100, r0=62;
  let ang=-Math.PI/2;
  const tip = document.getElementById('donutTip');
  alloc.forEach(a=>{
    const a0=ang, a1=ang+a.pct*Math.PI*2; ang=a1;
    const large = (a1-a0)>Math.PI?1:0;
    const p0=[cx+r*Math.cos(a0), cy+r*Math.sin(a0)], p1=[cx+r*Math.cos(a1), cy+r*Math.sin(a1)];
    const p2=[cx+r0*Math.cos(a1), cy+r0*Math.sin(a1)], p3=[cx+r0*Math.cos(a0), cy+r0*Math.sin(a0)];
    const d = `M ${p0[0]} ${p0[1]} A ${r} ${r} 0 ${large} 1 ${p1[0]} ${p1[1]} L ${p2[0]} ${p2[1]} A ${r0} ${r0} 0 ${large} 0 ${p3[0]} ${p3[1]} Z`;
    const path = svgEl('path',{d, fill:catColor(a.name), stroke:'var(--surface)','stroke-width':2});
    path.addEventListener('mousemove', ()=>{
      const box=svg.getBoundingClientRect(); const mid=(a0+a1)/2;
      tip.style.left = ((cx+((r+r0)/2)*Math.cos(mid))/340*box.width)+'px';
      tip.style.top = ((cy+((r+r0)/2)*Math.sin(mid))/260*box.height)+'px'; tip.style.opacity=1;
      tip.innerHTML = `<b>${a.name}</b><br>${fmtRubShort(a.value)} · ${(a.pct*100).toFixed(1)}%`;
    });
    path.addEventListener('mouseleave', ()=> tip.style.opacity=0);
    svg.appendChild(path);
  });
  const t1=svgEl('text',{x:cx,y:cy-4,'text-anchor':'middle',style:'font-weight:800;font-size:15px;fill:var(--text-primary)'});
  t1.textContent = DATA.totalValue!=null?fmtRubShort(DATA.totalValue):'';
  svg.appendChild(t1);
  const t2=svgEl('text',{x:cx,y:cy+14,'text-anchor':'middle',class:'axis-text'}); t2.textContent='портфель'; svg.appendChild(t2);
  document.getElementById('donutLegend').innerHTML = alloc.map(a=>`
    <div class="legend-item"><span class="swatch" style="background:${catColor(a.name)}"></span>${a.name} · ${(a.pct*100).toFixed(0)}%</div>`).join('');
}

/* ---------------- Sector bars ---------------- */
function drawSectors(){
  const svg = document.getElementById('sectorChart');
  svg.innerHTML='';
  const items = DATA.sectorAlloc;
  if(items.length===0) return;
  const W=1080,H=Math.max(items.length*32, 120), M={l:200,r:60,t:6,b:6};
  svg.setAttribute('viewBox', `0 0 ${W} ${H}`);
  const iw=W-M.l-M.r;
  const rowH = (H-M.t-M.b)/items.length;
  const vmax = Math.max(...items.map(s=>s.pct))*1.08;
  const accent = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim();
  const mutedFill = getComputedStyle(document.documentElement).getPropertyValue('--muted').trim();
  const tip = document.getElementById('sectorTip');
  items.forEach((s,i)=>{
    const yc = M.t + rowH*i + rowH/2;
    const bw = (s.pct/vmax) * iw;
    const bh = Math.min(rowH*0.55, 18);
    const isOther = s.name==='Прочее';
    svg.appendChild(svgEl('rect',{x:M.l,y:yc-bh/2,width:bw,height:bh, fill: isOther? mutedFill : accent, rx:3, opacity: isOther?0.6:1}));
    const nameLbl = svgEl('text',{x:M.l-10,y:yc+4,'text-anchor':'end',class:'axis-text'}); nameLbl.textContent = s.name; svg.appendChild(nameLbl);
    const valLbl = svgEl('text',{x:M.l+bw+8,y:yc+4,class:'value-text',style:'font-weight:700'}); valLbl.textContent = (s.pct*100).toFixed(1)+'%'; svg.appendChild(valLbl);
    const hit = svgEl('rect',{x:0,y:yc-rowH/2,width:W,height:rowH,fill:'transparent'});
    hit.addEventListener('mousemove', ()=>{
      const box=svg.getBoundingClientRect();
      tip.style.left=((M.l+bw/2)/W*box.width)+'px'; tip.style.top=((yc-14)/H*box.height)+'px'; tip.style.opacity=1;
      tip.innerHTML = `<b>${s.name}</b><br>${(s.pct*100).toFixed(2)}% портфеля`;
    });
    hit.addEventListener('mouseleave', ()=> tip.style.opacity=0);
    svg.appendChild(hit);
  });
}

/* ---------------- Movers ---------------- */
function drawMovers(){
  const svg = document.getElementById('moversChart');
  svg.innerHTML='';
  const withChange = DATA.holdings.filter(h=>h.change_pct!=null);
  const sorted = withChange.slice().sort((a,b)=>b.change_pct-a.change_pct);
  const items = sorted.slice(0,6).concat(sorted.slice(-6).reverse());
  if(items.length===0) return;
  const W=640,H=300, M={l:190,r:50,t:6,b:6};
  const iw=W-M.l-M.r;
  const rowH = (H-M.t-M.b)/items.length;
  const vmax = Math.max(...items.map(h=>Math.abs(h.change_pct))) || 1;
  const labelRoom = 52;
  const xScale = v => (v/vmax) * (iw/2 - labelRoom);
  const midX = M.l + iw/2;
  svg.appendChild(svgEl('line',{x1:midX,x2:midX,y1:M.t,y2:H-M.b,class:'grid-line'}));
  const tip = document.getElementById('moversTip');
  items.forEach((h,i)=>{
    const yc = M.t + rowH*i + rowH/2;
    const w = xScale(h.change_pct);
    const good = h.change_pct>=0;
    const bx = good ? midX : midX+w;
    const bw = Math.abs(w);
    const bh = Math.min(rowH*0.55, 16);
    svg.appendChild(svgEl('rect',{x:bx,y:yc-bh/2,width:bw,height:bh, fill: good?'var(--good)':'var(--bad)', rx:3}));
    const nameLbl = svgEl('text',{x:M.l-10,y:yc+4,'text-anchor':'end',class:'axis-text'});
    nameLbl.textContent = h.name.length>22? h.name.slice(0,21)+'…' : h.name; svg.appendChild(nameLbl);
    const valLbl = svgEl('text',{x: good? midX+bw+6 : midX-bw-6, y:yc+4, 'text-anchor': good?'start':'end', class:'value-text', style:`font-weight:700;fill:${good?'var(--good)':'var(--bad)'}`});
    valLbl.textContent = fmtPct(h.change_pct,0); svg.appendChild(valLbl);
    const hit = svgEl('rect',{x:M.l-180,y:yc-rowH/2,width:iw+230,height:rowH,fill:'transparent'});
    hit.addEventListener('mousemove', ()=>{
      const box=svg.getBoundingClientRect();
      tip.style.left=((midX)/W*box.width)+'px'; tip.style.top=((yc-14)/H*box.height)+'px'; tip.style.opacity=1;
      tip.innerHTML = `<b>${h.name}</b><br>${fmtPct(h.change_pct)} · ${fmtRubShort(h.value||0)}`;
    });
    hit.addEventListener('mouseleave', ()=> tip.style.opacity=0);
    svg.appendChild(hit);
  });
}

/* ---------------- Monthly cash flow by account ---------------- */
function drawAccountFlows(){
  const svg = document.getElementById('accFlowsChart');
  svg.innerHTML='';
  const rows = DATA.accountFlowSeries;
  const series = DATA.accountList;
  if(rows.length===0 || series.length===0) return;
  const W=1080,H=260, M={l:70,r:20,t:14,b:34};
  const iw=W-M.l-M.r, ih=H-M.t-M.b;
  const n = rows.length;
  const withTotals = rows.map(r=>({...r, total: series.reduce((s,a)=>s+(r[a]||0),0)}));
  const vmax = niceMax(Math.max(...withTotals.map(r=>r.total))*1.15);
  const groupW = iw/n;
  const barW = Math.min((groupW*0.82)/(series.length+1), 19);
  const muted = getComputedStyle(document.documentElement).getPropertyValue('--muted').trim();
  const y = v => M.t + ih - (v/vmax)*ih;
  for(let t=0;t<=3;t++){ const v=vmax*t/3, yy=y(v);
    svg.appendChild(svgEl('line',{x1:M.l,x2:W-M.r,y1:yy,y2:yy,class:'grid-line'}));
    const lbl=svgEl('text',{x:M.l-10,y:yy+4,class:'axis-text','text-anchor':'end'}); lbl.textContent=fmtRubShort(v); svg.appendChild(lbl);
  }
  const tip = document.getElementById('accFlowsTip');
  withTotals.forEach((r,i)=>{
    const gx = M.l + groupW*i + (groupW-barW*(series.length+1))/2;
    series.forEach((acc,si)=>{
      const v = r[acc]||0;
      const bx = gx + barW*si;
      const yy = y(v);
      const rect = svgEl('rect',{x:bx,y:yy,width:barW-2,height:Math.max(ih-(yy-M.t),0), fill:DATA.accountColors[acc], rx:2});
      svg.appendChild(rect);
      const hit = svgEl('rect',{x:bx,y:M.t,width:barW,height:ih,fill:'transparent'});
      hit.addEventListener('mousemove', ()=>{
        const box=svg.getBoundingClientRect();
        tip.style.left=((bx+barW/2)/W*box.width)+'px'; tip.style.top=((yy-14)/H*box.height)+'px'; tip.style.opacity=1;
        tip.innerHTML=`<b>${r.month} · ${acc}</b><br>${fmtRubShort(v)}`;
      });
      hit.addEventListener('mouseleave', ()=> tip.style.opacity=0);
      svg.appendChild(hit);
    });
    const totBx = gx + barW*series.length;
    const totYy = y(r.total);
    const totRect = svgEl('rect',{x:totBx,y:totYy,width:barW-2,height:Math.max(ih-(totYy-M.t),0), fill:'transparent', stroke:muted,'stroke-width':1.5,'stroke-dasharray':'3 2', rx:2});
    svg.appendChild(totRect);
    const hit = svgEl('rect',{x:totBx,y:M.t,width:barW,height:ih,fill:'transparent'});
    hit.addEventListener('mousemove', ()=>{
      const box=svg.getBoundingClientRect();
      tip.style.left=((totBx+barW/2)/W*box.width)+'px'; tip.style.top=((totYy-14)/H*box.height)+'px'; tip.style.opacity=1;
      tip.innerHTML=`<b>${r.month} · Итого</b><br>${fmtRubShort(r.total)}`;
    });
    hit.addEventListener('mouseleave', ()=> tip.style.opacity=0);
    svg.appendChild(hit);
    const lbl=svgEl('text',{x:M.l+groupW*i+groupW/2,y:H-10,class:'axis-text','text-anchor':'middle'}); lbl.textContent=r.month; svg.appendChild(lbl);
  });
  document.getElementById('accFlowsLegend').innerHTML = series.map(acc=>
    `<div class="legend-item"><span class="swatch" style="background:${DATA.accountColors[acc]}"></span>${acc}</div>`
  ).join('') + `<div class="legend-item"><span class="swatch" style="border:1.5px dashed ${muted}; background:transparent;"></span>Итого за месяц</div>`;
}

/* ---------------- Holdings table ---------------- */
let activeCat = 'Все';
let sortKey = 'value', sortDir = -1;
/* Рейтинг приходит из книг (DATA.ratings): ключ — «категория|название». */
const RT = DATA.ratings || {};
const rtOf = h => RT[(h.category||'') + '|' + h.name] || null;
const rtNum = (v, dec=2) => v==null ? '—' : Number(v).toFixed(dec).replace('.', ',');
const rtGradeColor = g => g==='A' ? 'var(--good)' : g==='B' ? 'var(--text-primary)' : g==='C' ? 'var(--muted)' : 'var(--bad)';
const rtPriceColor = l => l==='дёшево' ? 'var(--good)' : l==='нормально' ? 'var(--text-primary)' : l==='дорого' ? 'var(--muted)' : l==='очень дорого' ? 'var(--bad)' : 'var(--muted)';
function rtCell(h){
  const r = rtOf(h);
  if (!r){
    const why = h.category === 'Еврооблигации'
      ? 'Облигации книгой рейтинга не оцениваются'
      : 'Бумаги нет в книге рейтинга';
    return `<td class="num"><span style="color:var(--muted)" title="${why}">—</span></td>`;
  }
  return `<td class="num rt-cell" data-rtkey="${escHtml((h.category||'') + '|' + h.name)}" data-name="${escHtml(h.name)}">`
    + `<b style="color:${rtGradeColor(r.grade)}">${escHtml(r.grade)}</b> `
    + `<span class="rt-cell-score">${rtNum(r.score)}</span>`
    + (r.src === 'stock' && r.price_label
        ? ` · <span class="price-word"${r.ptip ? ` data-ptip="${escHtml(JSON.stringify(r.ptip))}"` : ''}`
          + ` style="color:${rtPriceColor(r.price_label)};cursor:help">${escHtml(r.price_label)}</span>`
        : '')
    + `</td>`;
}
function sortValue(h){
  if (sortKey === 'rating_score'){ const r = rtOf(h); return r ? r.score : null; }
  return h[sortKey];
}
function renderTable(){
  const cats = ['Все', ...new Set(DATA.holdings.map(h=>h.category))];
  document.getElementById('catChips').innerHTML = cats.map(c=>`<button class="chip ${c===activeCat?'active':''}" data-c="${escHtml(c)}">${escHtml(c)}</button>`).join('');
  let rows = DATA.holdings.filter(h=> activeCat==='Все' || h.category===activeCat);
  rows = rows.slice().sort((a,b)=>{
    const av=sortValue(a), bv=sortValue(b);
    if(av==null && bv==null) return 0;
    if(av==null) return 1; if(bv==null) return -1;
    return (av>bv?1:av<bv?-1:0)*sortDir;
  });
  document.getElementById('holdingsBody').innerHTML = rows.map(h=>`
    <tr>
      <td>${escHtml(h.name)}</td>
      <td><span class="layer-tag" style="background:${catColor(h.category)}">${escHtml(h.category)}</span></td>
      ${rtCell(h)}
      <td class="num">${h.qty!=null? h.qty.toLocaleString('ru-RU',{maximumFractionDigits:2}) : '—'}</td>
      <td class="num" style="color:${h.qty_delta==null?'var(--muted)':h.qty_delta>0?'var(--good)':h.qty_delta<0?'var(--bad)':'inherit'}">${fmtQtyDelta(h.qty_delta)}</td>
      <td class="num">${h.price!=null? h.price.toLocaleString('ru-RU',{maximumFractionDigits:2}) : '—'}</td>
      <td class="num" style="color:var(--text-secondary);">${h.avg_price!=null? h.avg_price.toLocaleString('ru-RU',{maximumFractionDigits:2}) : '—'}</td>
      <td class="num" style="color:${h.change_pct==null?'var(--muted)':(h.change_pct>=0?'var(--good)':'var(--bad)')}; font-weight:700;">${h.change_pct!=null? fmtPct(h.change_pct,1) : '—'}</td>
      <td class="num" title="${h.yield_est?'оценка по последней выплате × частоту':''}">${h.yield!=null
        ? `<b>${h.yield_est?'≈':''}${(h.yield*100).toFixed(1)}%</b>${h.yield_cost!=null?`<div class="muted" style="font-size:11px;">${(h.yield_cost*100).toFixed(1)}% к покупке</div>`:''}`
        : '<span style="color:var(--muted)">—</span>'}</td>
      <td class="num" title="итого ${h.net_yield!=null?(h.net_yield*100).toFixed(1)+'%':''}${h.real_net!=null?', реально '+(h.real_net*100).toFixed(1)+'% (минус ИПЦ '+(DATA.ipc*100).toFixed(2)+'%)':''}">${h.net_income!=null
        ? `<b>${(h.net_income*100).toFixed(1)}%</b><div style="font-size:11px;color:${h.revaluation==null?'var(--muted)':(h.revaluation>=0?'var(--good)':'var(--bad)')};">${h.revaluation!=null? (h.revaluation>=0?'+':'')+(h.revaluation*100).toFixed(1)+'%' : '—'}</div>`
        : '<span style="color:var(--muted)">—</span>'}</td>
      <td class="num" style="font-weight:700; color:${h.net_yield==null?'var(--muted)':(h.net_yield>=0?'var(--good)':'var(--bad)')};">${h.net_yield!=null? ((h.net_yield>=0?'+':'')+(h.net_yield*100).toFixed(1)+'%') : '—'}</td>
      <td class="num" style="color:${h.real_net==null?'var(--muted)':(h.real_net>=0?'var(--good)':'var(--bad)')};">${h.real_net!=null? ((h.real_net>=0?'+':'')+(h.real_net*100).toFixed(1)+'%') : '—'}</td>
      <td class="num">${h.value!=null? fmtRub(h.value) : '—'}</td>
      <td class="num">${h.share_pct!=null? (h.share_pct*100).toFixed(2)+'%' : '—'}</td>
    </tr>`).join('');
}
const ipcNote = document.getElementById('ipcNote');
if (ipcNote && DATA.ipc != null) ipcNote.textContent = `(${(DATA.ipc*100).toFixed(2)}% на ${DATA.ipcAsOf || '—'})`;

/* ---------- подсказка к рейтингу: 7 критериев, устойчивость, потенциал, книга ---------- */
const rtTipEl = () => document.getElementById('ratingTip');
const rtCriteria = DATA.rtCriteria || { stock: [], fund: [] };
function rtColor(mark){
  if (mark == null) return 'var(--muted)';
  if (mark >= 7) return 'var(--good)';
  if (mark >= 5) return '#d29a1a';
  return 'var(--bad)';
}
function placeTip(tip, x, y){
  const pad = 14;
  const w = tip.offsetWidth, h = tip.offsetHeight;
  let left = x + pad, top = y + pad;
  if (left + w > window.innerWidth - 8) left = x - w - pad;
  if (top + h > window.innerHeight - 8) top = Math.max(8, y - h - pad);
  tip.style.left = left + 'px';
  tip.style.top = top + 'px';
}
function joinRu(a){
  if (!a.length) return '';
  if (a.length === 1) return a[0];
  if (a.length === 2) return a[0] + ' и ' + a[1];
  return a.slice(0, -1).join(', ') + ' и ' + a[a.length - 1];
}
function timesWord(f){
  f = Number(f);
  if (f === 2) return 'вдвое';
  if (f === 3) return 'втрое';
  return 'в ' + f.toFixed(1).replace('.', ',') + ' раза';
}
function rtShow(cell, x, y){
  const tip = rtTipEl();
  if (!tip) return;
  const r = RT[cell.dataset.rtkey] || null;
  const name = cell.dataset.name || '';
  if (!r){ tip.hidden = true; return; }
  const isStock = r.src === 'stock';
  const marks = (r.marks || []).map(v => v == null ? null : Number(v));
  const marksCur = (r.marks_cur || []).map(v => v == null ? null : Number(v));
  const notes = r.notes || [];
  const crit = rtCriteria[r.src] || [];
  const qualityWeight = isStock
    ? (crit.reduce((s, c) => s + ((c.name === 'Доходность потока' || c.name === 'Оценка и ликвидность') ? 0 : (c.weight || 0)), 0) || 0.65)
    : 0;
  const book = Number(r.book || 0);
  let head = isStock
    ? `${escHtml(name)} — рейтинг ${escHtml(r.grade)}, ${rtNum(r.score)} из 10 · данные: ${book} из 7 критериев`
    : `${escHtml(name)} — ${escHtml(r.grade)} (${rtNum(r.score)} из 10) · книга ${book}/7`;
  let body = `<div class="rt-head">${head}</div>`;
  if (r.what) body += `<div class="rt-sub">${escHtml(r.what)}</div>`;
  let order = crit.map((c, i) => i).filter(i => !(isStock && (crit[i].name === 'Доходность потока' || crit[i].name === 'Оценка и ликвидность')));
  if (isStock) {
    const c8i = crit.findIndex(c => c.name === 'Отдача акционерам');
    const q4i = crit.findIndex(c => c.name === 'Качество эмитента');
    if (c8i >= 0 && q4i >= 0) { order.splice(order.indexOf(c8i), 1); order.splice(order.indexOf(q4i) + 1, 0, c8i); }
  }
  order.forEach(i => {
    const c = crit[i];
    const m = marks[i];
    const mc = marksCur[i];
    if (m == null && !isStock) return;              // у фондов незаполненный критерий не показываем
    const note = notes[i] || '';
    const changed = mc != null && m != null && mc !== m;
    const val = changed ? `<span class="rt-was">${rtNum(mc, 1)}</span> → ${rtNum(m, 1)}/10`
      : (m == null ? '—' : rtNum(m, 1) + '/10');
    body += `<div class="rt-row"><span class="rt-dot" style="background:${rtColor(m)}"></span>`
      + `<div class="rt-body"><div class="rt-line">`
      + `<span class="rt-name">${escHtml(c.name)}</span>`
      + (!isStock ? `<span class="rt-w">· ${Math.round((c.weight || 0) * 100)}%</span>` : '')
      + `<span class="rt-val">${val}</span></div>`
      + (note ? `<div class="rt-note">${escHtml(note)}</div>` : '')
      + `</div></div>`;
  });
  const rawScore = r.score_raw != null ? r.score_raw : r.score;
  if (isStock) {
    body += `<div class="rt-row rt-sum"><span class="rt-dot" style="background:var(--accent)"></span>`
      + `<span class="rt-name">Итоговый балл:</span>`
      + `<span class="rt-val">${rtNum(r.score)}</span></div>`;
    const q = Number(r.score);
    const bookCap = (book < 5 && q >= 6.5) ? 'C' : ((book < 7 && q >= 8.0) ? 'B' : null);
    if (bookCap) {
      body += `<div class="rt-off" style="margin:6px 0 0">Данных хватает не по всем критериям — поэтому буква не выше ${bookCap}</div>`;
    }
    if (r.stability != null){
      const snum = Number(r.stability);
      const cap = snum >= 8 ? 'A' : (snum >= 5 ? 'B' : 'C');
      const num = Number.isInteger(snum) ? String(snum) : snum.toFixed(1).replace('.', ',');
      let txt = r.stability_note ? r.stability_note.charAt(0).toUpperCase() + r.stability_note.slice(1) : '';
      if (cap !== 'A') { txt = (txt ? txt + ' ' : '') + 'Поэтому выше ' + cap + ' не поднимаем.'; }
      body += `<div class="rt-row"><span class="rt-dot" style="background:#7c8da6"></span>`
        + `<div class="rt-body"><div class="rt-line"><span class="rt-name"><b>Устойчивость ${escHtml(num)} из 10.</b></span></div>`
        + `<div class="rt-note">${escHtml(txt)}</div></div></div>`;
    }
  } else {
    body += `<div class="rt-row rt-sum"><span class="rt-dot" style="background:var(--accent)"></span>`
      + `<span class="rt-name">Итог по весам${book < 7 ? ' · неполная книга' : ''}${r.closed ? ' · без биржи, не выше B' : ''}</span>`
      + `<span class="rt-val">${rtNum(rawScore)}</span></div>`;
  }
  if (isStock){
    if (r.mult30 != null){
      const f = Number(r.mult30);
      const title = `Потенциал ×${f.toFixed(1).replace('.', ',')} за 30 лет.`;
      const src = r.mult30_note || '';
      const gm = src.match(/Прибыль (растёт|снижается) на ([\d,]+)% в год/);
      const growth = gm ? `при прибыли, ${gm[1] === 'растёт' ? 'растущей' : 'снижающейся'} на ${gm[2]}% в год${gm[1] === 'растёт' ? ' сверх инфляции' : ''}` : '';
      let price = 'и текущей цене';
      if (/дешевле своей обычной оценки/.test(src)) price = 'и цене дешевле обычной';
      else if (/дороже своей обычной оценки/.test(src)) price = 'и цене дороже обычной';
      const move = f >= 1.05 ? `может подорожать ${timesWord(f)}` : (f <= 0.5 ? `может стоить ${timesWord(1 / f)} меньше` : (f <= 0.95 ? 'может стоить меньше' : 'может остаться примерно на том же уровне'));
      const where = growth ? `${growth}, ${price}` : price.replace(/^и /, 'при ');
      body += `<div class="rt-row"><span class="rt-dot" style="background:#2e7d32"></span>`
        + `<div class="rt-body"><div class="rt-line"><span class="rt-name"><b>${escHtml(title)}</b></span></div>`
        + `<div class="rt-note">${escHtml(where.charAt(0).toUpperCase() + where.slice(1))} бизнес через 30 лет ${move}.</div></div></div>`;
    } else {
      body += `<div class="rt-row rt-off"><span class="rt-dot" style="background:var(--muted)"></span>`
        + `<div class="rt-body"><div class="rt-line"><span class="rt-name"><b>Потенциал за 30 лет не посчитан.</b></span></div>`
        + `<div class="rt-note">Не хватает данных для расчёта.</div></div></div>`;
    }
  }
  if (isStock && r.normalized){
    const cur = r.score_cur != null ? rtNum(r.score_cur) : '';
    body += `<div class="rt-row"><span class="rt-dot" style="background:#7c8da6"></span>`
      + `<div class="rt-body"><div class="rt-line"><span class="rt-name"><b>Нормализация данных.</b></span></div>`
      + `<div class="rt-note">Мы взяли 2012–2021, без кризисных 2022–2025 — иначе война, санкции и обвал рынка искажают картину.${cur ? ` По текущим годам балл был бы ${cur}.` : ''}</div></div></div>`;
  }
  tip.innerHTML = body;
  tip.hidden = false;
  placeTip(tip, x, y);
}
document.getElementById('holdingsBody').addEventListener('mouseover', e=>{
  if (e.target.closest('.price-word')) return;   // слово цены показывает свою подсказку
  const cell = e.target.closest('td.rt-cell');
  if (!cell) return;
  rtShow(cell, e.clientX, e.clientY);
});
document.getElementById('holdingsBody').addEventListener('mousemove', e=>{
  if (e.target.closest('.price-word')) return;   // слово цены показывает свою подсказку
  const cell = e.target.closest('td.rt-cell');
  const tip = rtTipEl();
  if (!tip) return;
  if (!cell){ tip.hidden = true; return; }     // на прочерке подсказку убираем
  if (!tip.hidden) rtShow(cell, e.clientX, e.clientY);
});
document.getElementById('holdingsBody').addEventListener('mouseleave', ()=>{ const tip = rtTipEl(); if (tip) tip.hidden = true; });

/* ---------- подсказка к слову цены: из чего сложилось «дёшево / дорого» ---------- */
function priceTipShow(el, x, y){
  const tip = rtTipEl();
  if (!tip) return;
  let d = null;
  try { d = JSON.parse(el.dataset.ptip || ''); } catch (e) {}
  if (!d){ tip.hidden = true; return; }
  let body = `<div class="rt-head">${escHtml(d.head)}</div>`;
  (d.rows || []).forEach(r => {
    body += `<div class="rt-row"><span class="rt-dot" style="background:${r.color || 'var(--muted)'}"></span>`
      + `<div class="rt-body"><div class="rt-line">`
      + `<span class="rt-name">${escHtml(r.label)}</span></div>`
      + `<div class="rt-note">${escHtml(r.text)}</div></div></div>`;
  });
  if (d.note) body += `<div class="rt-off" style="margin:6px 0 0">${escHtml(d.note)}</div>`;
  if (d.verdict) {
    body += `<div class="rt-row rt-sum" style="margin-top:8px"><span class="rt-dot" style="background:${d.color || 'var(--accent)'}"></span>`
      + `<span class="rt-name">${escHtml(d.verdict)}</span></div>`;
  }
  tip.innerHTML = body;
  tip.hidden = false;
  placeTip(tip, x, y);
}
document.getElementById('holdingsBody').addEventListener('mouseover', e=>{
  const w = e.target.closest('.price-word');
  if (w && w.dataset.ptip) priceTipShow(w, e.clientX, e.clientY);
});
document.getElementById('holdingsBody').addEventListener('mousemove', e=>{
  const w = e.target.closest('.price-word');
  const tip = rtTipEl();
  if (!tip) return;
  if (w && w.dataset.ptip){
    if (!tip.hidden) priceTipShow(w, e.clientX, e.clientY);
    return;
  }
  if (!e.target.closest('td.rt-cell')) tip.hidden = true;
});

document.getElementById('catChips').addEventListener('click', e=>{
  const b=e.target.closest('.chip'); if(!b) return;
  activeCat=b.dataset.c; renderTable();
});
document.querySelectorAll('thead th.sortable').forEach(th=>{
  th.addEventListener('click', ()=>{
    const k = th.dataset.k;
    if(sortKey===k) sortDir*=-1; else { sortKey=k; sortDir=-1; }
    renderTable();
  });
});

/* ---------------- Movers explanations ---------------- */
const ZPIF_NOTE = 'ЗПИФ недвижимости: ключевая ставка снижалась с 21% (июнь 2025) до 14% (сентябрь 2026) — арендный доход стал выгоднее депозитов и облигаций, деньги пошли в фонды, паи подорожали.';
const MOVER_NOTES = [
  {match: n => n.includes('Алроса'), text: 'Цены на алмазы падают пятый год подряд (−60% от пика 2022), плюс экспортная пошлина. За 1-е полугодие 2026 — убыток ~10 млрд ₽ вместо прибыли 40 млрд годом ранее, свободный денежный поток отрицательный. Летом 2026 акции обновили исторический минимум.'},
  {match: n => n.includes('Русагро'), text: 'Корпоративный риск: уголовное дело основателя Вадима Мошковича, в мае 2026 суд конфисковал его пакет (~65%) в доход государства. Бизнес и дивиденды продолжаются, но рынок закладывает неопределённость с управлением.'},
  {match: n => n.includes('НоваБев'), text: 'Чистая прибыль снижается, вместе с ней урезаны дивиденды: 10 ₽ за 2025 год и 8 ₽ рекомендовано за 1-е полугодие 2026.'},
  {match: n => n === 'Газпром', text: 'Не платит дивиденды за 2023 и 2024 годы, в бюджете на 2026-й их тоже нет. Европейский экспорт газа потерян, а капзатраты остаются огромными — акционерам ничего не достаётся.'},
  {match: n => n.includes('Полюс'), text: 'В июле 2026 акции упали ~25% за день: менеджмент предложил приостановить дивиденды до 2030 года. Рынок списал примерно тысячу рублей ожидаемых выплат на акцию.'},
  {match: n => n.includes('Башнефть'), text: 'С мая 2026 префы потеряли ~21% на снижении цен на нефть: меньше выручка — меньше ожидаемые дивиденды, на которых и держится цена префов.'},
  {match: n => n.includes('Рентный доход'), text: ZPIF_NOTE + ' По самому фонду: выплата на пай +9%, доход от недвижимости +14%.'},
  {match: n => n.includes('Атриум') || n.includes('ПАРУС'), text: ZPIF_NOTE},
  {match: n => n.includes('Мать и Дитя'), text: 'Растущий бизнес частной медицины: выручка за 1-е полугодие 2026 +29% (до 24,8 млрд ₽).'},
  {match: n => n.includes('Золото'), text: 'Фонд повторяет цену золота в рублях: пай растёт, когда дорожает золото или слабеет рубль. Классическая защитная позиция.'},
];

function drawMoversNotes(){
  const withChange = DATA.holdings.filter(h=>h.change_pct!=null);
  const sorted = withChange.slice().sort((a,b)=>b.change_pct-a.change_pct);
  const up = sorted.slice(0,6).filter(h=>h.change_pct>=0);
  const down = sorted.slice(-6).reverse().filter(h=>h.change_pct<0);
  const fmtPrice = n => n==null ? '—' : n.toLocaleString('ru-RU',{maximumFractionDigits:2}) + ' ₽';
  const esc = s => String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;');
  const render = list => list.map(h=>{
    const note = MOVER_NOTES.find(m=>m.match(h.name));
    return `<div class="mover-note">
      <div class="mover-note-head"><b>${esc(h.name)}</b><span class="${h.change_pct>=0?'up':'down'}">${fmtPct(h.change_pct,0)}</span></div>
      <div class="muted">средняя цена покупки ${fmtPrice(h.avg_price)} → сейчас ${fmtPrice(h.price)} · позиция ${fmtRubShort(h.value||0)}</div>
      <p>${note ? note.text : 'Отдельного объяснения нет — движение в рамках рынка.'}</p>
    </div>`;
  }).join('') || '<p class="muted">Нет позиций</p>';
  document.getElementById('moversNotesUp').innerHTML = render(up);
  document.getElementById('moversNotesDown').innerHTML = render(down);
}

function drawAll(){ drawKpis(); drawCapChart(); drawQtyChart(); drawDonut(); drawSectors(); drawMovers(); drawMoversNotes(); drawAccountFlows(); renderTable(); }
drawAll();
if(window.matchMedia){ window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', drawAll); }
</script>

<?php endif; ?>
</main>
</body>
</html>

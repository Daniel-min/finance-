<?php
/**
 * Страница «Скринер» — единый рейтинг бумаг по публичным данным.
 *
 * Переключатель «Акции | Фонды» сверху (состояние в ?type=stocks|funds, по умолчанию
 * Акции). Под каждой вкладкой — та же таблица, фильтры, сортировка, тултип по 7
 * критериям и сводка, что были на отдельных stocks.php и funds.php. Старые страницы
 * не переписаны и по-прежнему живы по прямым ссылкам.
 *
 * Данные — те же книги через существующие функции: акции включает/stock_data.php
 * (stock_rows), фонды includes/market_data.php (market_rows) + includes/page_data.php.
 */
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';
require_login();
require_once APP_ROOT . '/includes/nav.php';
require_once APP_ROOT . '/includes/page_data.php';
require_once APP_ROOT . '/includes/price_notes.php';

$type = (($_GET['type'] ?? 'stocks') === 'funds') ? 'funds' : 'stocks';

if ($type === 'funds') {
    require_once APP_ROOT . '/includes/market_data.php';
    $mk = market_rows(isset($_GET['refresh']));
} else {
    require_once APP_ROOT . '/includes/stock_data.php';
    $mk = stock_rows(isset($_GET['refresh']) && $_GET['refresh'] !== '');
}
$sum = $mk['summary'];

/* ---------- общие помощники (в stocks.php/funds.php были продублированы) ---------- */
function sc_num(?float $n, int $dec = 0): string
{
    return $n === null ? '—' : number_format($n, $dec, ',', ' ');
}

function sc_money(?float $n): string
{
    if ($n === null) {
        return '—';
    }
    $a = abs($n);
    if ($a >= 1e9) {
        return number_format($n / 1e9, 1, ',', ' ') . ' млрд ₽';
    }
    if ($a >= 1e6) {
        return number_format($n / 1e6, 1, ',', ' ') . ' млн ₽';
    }
    if ($a >= 1e3) {
        return number_format($n / 1e3, 0, ',', ' ') . ' тыс ₽';
    }
    return number_format($n, 0, ',', ' ') . ' ₽';
}

/** «3 года», «12 лет» — для подписи окна размытия. */
function sc_years_ru(int $n): string
{
    $m10 = $n % 10; $m100 = $n % 100;
    if ($m10 === 1 && $m100 !== 11) return $n . ' год';
    if ($m10 >= 2 && $m10 <= 4 && ($m100 < 12 || $m100 > 14)) return $n . ' года';
    return $n . ' лет';
}

function sc_pct(?float $v, int $dec = 1): string
{
    return $v === null ? '—' : number_format($v * 100, $dec, ',', ' ') . '%';
}

function sc_grade_color(?string $g): string
{
    return $g === 'A' ? 'var(--good)' : ($g === 'B' ? 'var(--text-primary)' : ($g === 'C' ? 'var(--muted)' : 'var(--bad)'));
}

function sc_price_color(?string $l): string
{
    return ['дёшево' => 'var(--good)', 'нормально' => 'var(--text-primary)',
        'дорого' => 'var(--muted)', 'очень дорого' => 'var(--bad)'][$l] ?? 'var(--muted)';
}

function sc_price_cell(array $r): string
{
    $p = $r['price_score'] ?? null;
    $l = $r['price_label'] ?? null;
    $tip = json_encode(price_tip_parts([
        'price_score' => $p,
        'price_label' => $l,
        'c1' => $r['marks_eff'][0] ?? null,
        'c5' => $r['marks_eff'][4] ?? null,
        'per_share' => $r['per_share'] ?? [],
        'notes' => $r['notes'] ?? [],
        'sector' => $r['sector'] ?? '',
        'is_bank' => !empty($r['is_bank']),
        'turnover' => $r['turnover'] ?? null,
        'c5_capped' => $r['c5_capped'] ?? null,
        'data_flag' => $r['data_flag'] ?? null,
    ]), JSON_UNESCAPED_UNICODE);
    $attr = ' data-price-tip="' . htmlspecialchars((string)$tip, ENT_QUOTES) . '"';
    if (!empty($r['data_flag'])) {
        return '<td class="num price-cell" data-k="price" data-v="-1" data-null="1"' . $attr . '>'
            . '<span class="muted">—</span><div class="why">данные не сходятся</div></td>';
    }
    if ($p === null || $l === null) {
        return '<td class="num price-cell" data-k="price" data-v="-1" data-null="1"' . $attr . '>'
            . '<span class="muted">—</span><div class="why">нет данных</div></td>';
    }
    return '<td class="num price-cell" data-k="price" data-v="' . number_format((float)$p, 4, '.', '') . '"' . $attr . '>'
        . '<b style="color:' . sc_price_color($l) . '">' . htmlspecialchars($l, ENT_QUOTES) . '</b>'
        . '<div class="why">' . number_format((float)$p, 2, ',', ' ') . '</div></td>';
}

function sc_stock_rating_cell(array $r): string
{
    $color = sc_grade_color($r['grade']);
    $manual = $r['manual'] ? json_encode($r['manual'], JSON_UNESCAPED_UNICODE) : '';
    $notes_arr = $r['notes'];
    $notes_arr[0] = '';
    $notes_arr[4] = '';   // C1 и C5 в карточке не показываются
    $notes = json_encode($notes_arr, JSON_UNESCAPED_UNICODE);
    $marks = implode(',', array_map(fn($v) => $v === null ? '' : (string)$v, $r['marks_eff'] ?? $r['marks']));
    $marks_cur = implode(',', array_map(fn($v) => $v === null ? '' : (string)$v, $r['marks']));
    $flags = json_encode($r['flags'] ?? [], JSON_UNESCAPED_UNICODE);
    $per_json = json_encode([
        'eps' => $r['eps'] ?? null, 'bvps' => $r['bvps'] ?? null,
        'div' => $r['dps_ltm'] ?? null, 'cagr' => $r['shares_cagr'] ?? null,
        'cagr5' => $r['shares_cagr5'] ?? null,
        'p10' => $r['shares_pct10'] ?? null, 'p5' => $r['shares_pct5'] ?? null,
        'status' => $r['shares_status'] ?? null, 'verified' => !empty($r['shares_verified']),
        'dil' => !empty($r['dilution']), 'events' => $r['shares_events'] ?? [],
        'chronic' => !empty($r['chronic']), 'rate' => $r['shares_rate'] ?? null,
        'cls' => $r['dilution_class'] ?? null,
        'planned' => $r['shares_planned'] ?? null, 'note' => $r['shares_note'] ?? '',
        'spread' => $r['spread'] ?? null, 'dsec' => $r['d_sec'] ?? null,
        'capped' => $r['c5_capped'] ?? null,
        'down' => $r['d_own'] ?? null, 'ev' => $r['ev_ebitda'] ?? null,
        'ey' => $r['ey'] ?? null, 'keyrate' => $r['per_share']['key_rate'] ?? null,
        'expdiv' => $r['per_share']['exp_div'] ?? null,
        'factdiv' => $r['per_share']['fact_div'] ?? null,
    ], JSON_UNESCAPED_UNICODE);
    return '<td class="num rt-cell" data-k="score" data-v="' . ($r['score_quality'] !== null ? (float)$r['score_quality'] : -1) . '"'
        . ' data-name="' . htmlspecialchars($r['name'], ENT_QUOTES) . '"'
        . ' data-per="' . htmlspecialchars($per_json, ENT_QUOTES) . '"'
        . ' data-marks="' . htmlspecialchars($marks, ENT_QUOTES) . '"'
        . ' data-marks-cur="' . htmlspecialchars($marks_cur, ENT_QUOTES) . '"'
        . ' data-notes="' . htmlspecialchars($notes, ENT_QUOTES) . '"'
        . ' data-manual="' . htmlspecialchars($manual, ENT_QUOTES) . '"'
        . ' data-flags="' . htmlspecialchars($flags, ENT_QUOTES) . '"'
        . ' data-grade="' . htmlspecialchars((string)$r['grade'], ENT_QUOTES) . '"'
        . ' data-grade-composite="' . htmlspecialchars((string)($r['grade_composite'] ?? ''), ENT_QUOTES) . '"'
        . ' data-grade-note="' . htmlspecialchars((string)($r['grade_note'] ?? ''), ENT_QUOTES) . '"'
        . ' data-score="' . number_format((float)$r['score_quality'], 2, '.', '') . '"'
        . ' data-score-composite="' . number_format((float)$r['score'], 2, '.', '') . '"'
        . ' data-price-score="' . ($r['price_score'] !== null ? number_format((float)$r['price_score'], 2, '.', '') : '') . '"'
        . ' data-price-label="' . htmlspecialchars((string)($r['price_label'] ?? ''), ENT_QUOTES) . '"'
        . ' data-score-raw="' . ($r['score_raw'] !== null ? number_format((float)$r['score_raw'], 2, '.', '') : '') . '"'
        . ' data-stability="' . ($r['stability'] !== null ? number_format((float)$r['stability'], 1, '.', '') : '') . '"'
        . ' data-stability-note="' . htmlspecialchars((string)($r['stability_note'] ?? ''), ENT_QUOTES) . '"'
        . ' data-normalized="' . (!empty($r['normalized']) ? '1' : '0') . '"'
        . ' data-norm-note="' . htmlspecialchars((string)($r['normalized_note'] ?? ''), ENT_QUOTES) . '"'
        . ' data-score-cur="' . ($r['score_cur'] !== null ? number_format((float)$r['score_cur'], 2, '.', '') : '') . '"'
        . ' data-grade-cur="' . htmlspecialchars((string)($r['grade_cur'] ?? ''), ENT_QUOTES) . '"'
        . ' data-mult30="' . ($r['mult30'] !== null ? number_format((float)$r['mult30'], 2, '.', '') : '') . '"'
        . ' data-mult30-note="' . htmlspecialchars((string)($r['mult30_note'] ?? ''), ENT_QUOTES) . '"'
        . ' data-what="' . htmlspecialchars((string)($r['what'] ?? ''), ENT_QUOTES) . '"'
        . ' data-book="' . (int)$r['book_n'] . '">'
        . '<b style="color:' . $color . '">' . $r['grade'] . '</b>'
        . '<div class="why">' . number_format((float)$r['score_quality'], 2, ',', ' ') . '</div></td>';
}

function sc_stock_mult_cell(array $r): string
{
    $n = $r['mult30'] ?? null;
    if ($n === null) {
        return '<td class="num" data-k="m30" data-v="-1" data-null="1">'
            . '<span class="muted">—</span>'
            . '<div class="why" title="' . htmlspecialchars((string)($r['mult30_note'] ?? ''), ENT_QUOTES) . '">нет данных</div></td>';
    }
    $color = $n >= 5 ? 'var(--good)' : ($n >= 2.5 ? 'var(--text-primary)' : ($n >= 1.5 ? 'var(--muted)' : 'var(--bad)'));
    return '<td class="num" data-k="m30" data-v="' . number_format((float)$n, 4, '.', '') . '"'
        . ' title="' . htmlspecialchars((string)($r['mult30_note'] ?? ''), ENT_QUOTES) . '">'
        . '<b style="color:' . $color . '">×' . number_format((float)$n, 1, ',', ' ') . '</b>'
        . '</td>';
}

function sc_fund_seg_class(string $seg): string
{
    $map = [
        'Склад' => 'seg-sklad',
        'ТЦ и стрит-ритейл' => 'seg-tc',
        'Жильё' => 'seg-zhile',
        'Офис' => 'seg-office',
        'Туризм' => 'seg-tourism',
        'Комбинированный' => 'seg-combo',
        'Недвижимость' => 'seg-combo',
    ];
    return $map[$seg] ?? 'seg-unknown';
}

function sc_fund_rating_cell(array $f): string
{
    $cls = 'rt-cell';
    if ($f['score'] === null) {
        return '<td class="num ' . $cls . '" data-k="score" data-v="-1" data-null="1"'
            . ' data-name="' . htmlspecialchars($f['name'], ENT_QUOTES) . '"'
            . ' data-filled="' . (int)$f['filled'] . '"'
            . ' data-crit5="' . htmlspecialchars((string)($f['crit5_auto'] ?? ''), ENT_QUOTES) . '">'
            . '<span class="muted">—</span><div class="muted">нет данных</div></td>';
    }
    $color = $f['grade'] === 'A' ? 'var(--good)' : ($f['grade'] === 'B' ? 'var(--text-primary)' : ($f['grade'] === 'C' ? 'var(--muted)' : 'var(--bad)'));
    $notes = $f['notes'] ? json_encode($f['notes'], JSON_UNESCAPED_UNICODE) : '';
    return '<td class="num ' . $cls . '" data-k="score" data-v="' . (float)$f['score'] . '"'
        . ' data-name="' . htmlspecialchars($f['name'], ENT_QUOTES) . '"'
        . ' data-marks="' . ($f['marks'] ? implode(',', $f['marks']) : '') . '"'
        . ' data-grade="' . htmlspecialchars((string)$f['grade'], ENT_QUOTES) . '"'
        . ' data-score="' . number_format((float)$f['score'], 2, '.', '') . '"'
        . ' data-filled="' . (int)$f['filled'] . '"'
        . ' data-closed="' . ($f['type'] === 'closed' ? '1' : '0') . '"'
        . ' data-crit5="' . htmlspecialchars((string)($f['crit5_auto'] ?? ''), ENT_QUOTES) . '"'
        . ' data-notes="' . htmlspecialchars($notes, ENT_QUOTES) . '">'
        . '<b style="color:' . $color . '">' . $f['grade'] . '</b>'
        . '<div class="muted">' . number_format((float)$f['score'], 2, ',', ' ') . '</div></td>';
}

$sectors = $type === 'stocks' ? ($sum['sectors'] ?? []) : [];
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Скринер — рейтинг по публичным данным</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=PT+Serif:wght@400;700&family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=9">
<style>
  main{ max-width:1680px; }
  .type-toggle{ display:inline-flex; gap:4px; background:var(--surface-2,#1b2028); border:1px solid var(--border); border-radius:10px; padding:4px; margin:2px 0 10px; }
  .type-toggle a{ padding:6px 18px; border-radius:7px; font-weight:700; font-size:13.5px; color:var(--text-secondary); text-decoration:none; }
  .type-toggle a.active{ background:var(--accent); color:#fff; }
  .rating-tip{
    position:fixed; z-index:80; min-width:380px; max-width:560px; padding:12px 14px;
    background:var(--surface); border:1px solid var(--border); border-radius:12px;
    box-shadow:0 12px 32px rgba(0,0,0,.45); font-size:12.5px; line-height:1.45;
    pointer-events:none; max-height:82vh; overflow:hidden;
  }
  .rating-tip .rt-head{ font-weight:700; margin-bottom:4px; }
  .rating-tip .rt-sub{ color:var(--muted); font-size:11px; line-height:1.3; margin:0 0 8px; }
  td.price-cell{ cursor:help; }
  @media (max-width:600px){ .rating-tip{ min-width:0; max-width:calc(100vw - 16px); } }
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
  .rating-tip .rt-man div{ margin:2px 0; color:var(--text-secondary); }
  .rating-tip .rt-ok{ color:var(--good); font-weight:700; }
  .rating-tip .rt-bad{ color:var(--bad); font-weight:700; }
  .rating-tip .rt-flag{ color:#d29a1a; }
  .rating-tip .rt-was{ color:var(--muted); text-decoration:line-through; }

  .ssum{ display:flex; gap:18px; flex-wrap:wrap; margin:6px 0 14px; font-size:13.5px; color:var(--text-secondary); }
  .ssum b{ color:var(--text-primary); font-size:15px; }
  .fsum{ display:flex; gap:18px; flex-wrap:wrap; margin:6px 0 14px; font-size:13.5px; color:var(--text-secondary); }
  .fsum b{ color:var(--text-primary); font-size:15px; }
  .gradebar{ display:flex; gap:8px; flex-wrap:wrap; margin:0 0 10px; }
  .gradebar .g{ font-size:12px; font-weight:700; padding:3px 10px; border-radius:999px; background:var(--surface-2,#1b2028); border:1px solid var(--border); }
  .gradebar .gA{ color:var(--good); }
  .gradebar .gD{ color:var(--bad); }
  .seg{ display:inline-block; font-size:11px; font-weight:700; padding:2px 8px; border-radius:999px; white-space:nowrap; }
  .seg-oil{ background:#e0f2fe; color:#075985; }
  .seg-fin{ background:#ede9fe; color:#5b21b6; }
  .seg-met{ background:#e5e7eb; color:#374151; }
  .seg-it{ background:#dbeafe; color:#1e40af; }
  .seg-cons{ background:#fef3c7; color:#92400e; }
  .seg-energy{ background:#dcfce7; color:#166534; }
  .seg-trans{ background:#ffe4e6; color:#9f1239; }
  .seg-chem{ background:#fce7f3; color:#9d174d; }
  .seg-build{ background:#fef9c3; color:#854d0e; }
  .seg-mach{ background:#f3e8ff; color:#6b21a8; }
  .seg-tele{ background:#cffafe; color:#155e75; }
  .seg-other{ background:#f3f4f6; color:#6b7280; }
  .seg-sklad{ background:#e0f2fe; color:#075985; }
  .seg-tc{ background:#fef3c7; color:#92400e; }
  .seg-zhile{ background:#dcfce7; color:#166534; }
  .seg-office{ background:#ede9fe; color:#5b21b6; }
  .seg-tourism{ background:#ffe4e6; color:#9f1239; }
  .seg-combo{ background:#e5e7eb; color:#374151; }
  .seg-unknown{ background:#f3f4f6; color:#6b7280; }
  .liq{ display:inline-block; font-size:11px; font-weight:700; padding:2px 8px; border-radius:999px; white-space:nowrap; }
  .liq-high{ background:#dcfce7; color:#166534; }
  .liq-mid{ background:#fef9c3; color:#854d0e; }
  .liq-low{ background:#fee2e2; color:#991b1b; }
  .liq-thin{ background:#fee2e2; color:#991b1b; }
  .liq-dead{ background:#e5e7eb; color:#4b5563; }
  .liq-none{ background:#e0e7ff; color:#3730a3; }
  .filters{ display:flex; gap:14px; align-items:center; flex-wrap:wrap; margin:10px 0 2px; }
  .filters label{ font-size:12.5px; color:var(--text-secondary); font-weight:600; display:flex; gap:6px; align-items:center; }
  .filters select{ background:var(--surface); color:var(--text-primary); border:1px solid var(--border); border-radius:8px; padding:5px 8px; font:inherit; min-width:190px; }
  .ticker{ font-weight:800; letter-spacing:.02em; }
  .issuer{ color:var(--text-secondary); font-size:11.5px; }
  .fund-name{ font-weight:700; }
  .fund-sub{ color:var(--muted); font-size:11px; }
  .rt-cell{ cursor:help; }
  .why{ color:var(--muted); font-size:11px; }
  thead th.sortable[data-dir="asc"]::after{ content:" \2191"; color:var(--accent); }
  thead th.sortable[data-dir="desc"]::after{ content:" \2193"; color:var(--accent); }
  .seg-cap{ margin:0 0 8px; font-size:12.5px; color:var(--muted); }
  .pos{ color:var(--good); font-weight:700; }
  .srcs{ font-size:12px; line-height:1.7; color:var(--text-secondary); }
  .srcs b{ color:var(--text-primary); }
  table td, table th{ white-space:nowrap; }
  table td:nth-child(2){ white-space:normal; min-width:170px; }

/* значок «можно наводить» у заголовков колонок с подсказкой */
th .hint-q{display:inline-block;width:12px;height:12px;line-height:11px;margin-left:4px;
  border:1px solid currentColor;border-radius:50%;font-size:9px;font-weight:700;text-align:center;
  opacity:.55;cursor:help;vertical-align:1px;user-select:none}
th:hover .hint-q{opacity:.9}

/* плашки букв — кликабельный фильтр */
.gradebar .g{cursor:pointer;user-select:none;transition:box-shadow .12s}
.gradebar .g:hover{box-shadow:0 0 0 1px currentColor}
.gradebar .g.active{box-shadow:inset 0 0 0 2px currentColor}

/* крестик у активной буквы и ссылка сброса */
.gradebar .g .g-x{display:inline-block;margin-left:5px;font-size:13px;line-height:1;opacity:.75}
.gradebar .g .g-x:hover{opacity:1}
.g-reset{display:inline-block;margin:0 0 10px;font-size:12px;color:var(--muted);text-decoration:underline}
.g-reset:hover{color:var(--text)}
.g-reset[hidden]{display:none}

/* колонка названия фиксированной ширины; длинное название — одна строка с многоточием и title */
th[data-k="name"], td[data-k="name"]{ width:220px; min-width:220px; max-width:220px; }
td[data-k="name"]{ white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
td[data-k="name"] .em,
td[data-k="name"] .fund-name,
td[data-k="name"] .fund-sub{ display:block; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
@media (max-width: 700px){ th[data-k="name"], td[data-k="name"]{ width:190px; min-width:190px; max-width:190px; } }

/* Ширины колонок заданы явно, таблица — фиксированной раскладки:
   при фильтре и сортировке меняется набор строк, а не ширина колонок и высота строк */
#tblStocks, #tblExchange, #tblClosed{ table-layout:fixed; width:100%; }
#tblStocks td, #tblExchange td, #tblClosed td{ overflow:hidden; text-overflow:ellipsis; }
#tblStocks tbody td, #tblExchange tbody td, #tblClosed tbody td{
  height:48px; padding:6px 10px; vertical-align:middle; line-height:1.25; }
#tblStocks thead th[data-k="ticker"]{ width:132px; }
#tblStocks thead th[data-k="name"]{ width:220px; }
#tblStocks thead th[data-k="sector"]{ width:145px; }
#tblStocks thead th[data-k="score"]{ width:96px; }
#tblStocks thead th[data-k="price"]{ width:112px; }
#tblStocks thead th[data-k="disc"]{ width:102px; }
#tblStocks thead th[data-k="m30"]{ width:130px; }
#tblStocks thead th[data-k="div"]{ width:132px; }
#tblStocks thead th[data-k="pe"]{ width:114px; }
#tblStocks thead th[data-k="pb"]{ width:124px; }
#tblStocks thead th[data-k="sh"]{ width:108px; }
#tblStocks thead th[data-k="de"]{ width:130px; }
#tblStocks thead th[data-k="turn"]{ width:110px; }
#tblStocks thead th[data-k="cap"]{ width:130px; }
#tblStocks thead th[data-k="port"]{ width:96px; }
#tblExchange thead th[data-k="name"]{ width:220px; }
#tblExchange thead th[data-k="seg"]{ width:196px; }
#tblExchange thead th[data-k="score"]{ width:108px; }
#tblExchange thead th[data-k="disc"]{ width:154px; }
#tblExchange thead th[data-k="yield"]{ width:140px; }
#tblExchange thead th[data-k="turn"]{ width:124px; }
#tblExchange thead th[data-k="nav"]{ width:118px; }
#tblExchange thead th[data-k="liq"]{ width:170px; }
#tblClosed thead th[data-k="name"]{ width:220px; }
#tblClosed thead th[data-k="seg"]{ width:174px; }
#tblClosed thead th[data-k="score"]{ width:80px; }
#tblClosed thead th[data-k="yield"]{ width:146px; }
#tblClosed thead th[data-k="pay"]{ width:240px; }
#tblClosed thead th[data-k="nav"]{ width:106px; }
#tblClosed thead th[data-k="fee"]{ width:144px; }
#tblClosed thead th[data-k="exit"]{ width:190px; }
</style>
</head>
<body>
<?php render_nav('screener.php'); ?>
<main>

<div class="type-toggle">
    <a href="screener.php?type=stocks" data-type="stocks" class="type-tab<?= $type === 'stocks' ? ' active' : '' ?>">Акции</a>
    <a href="screener.php?type=funds" data-type="funds" class="type-tab<?= $type === 'funds' ? ' active' : '' ?>">Фонды</a>
</div>

<?php if ($type === 'stocks'): ?>

<div class="card">
    <div class="card-head">
        <div>
            <h2>Акции: рейтинг по публичным данным</h2>
        </div>
    </div>
    <div class="ssum">
        <span><b><?= (int)$sum['total'] ?></b> бумаг</span>
        <span><b><?= (int)$sum['full_book'] ?></b> с полной книгой</span>
        <span><b><?= (int)$sum['partial'] ?></b> с неполной</span>
        <span><b><?= (int)$sum['in_portfolio'] ?></b> в портфеле</span>
        <span>средний балл качества <b><?= sc_num((float)($sum['avg_quality'] ?? 0), 2) ?></b></span>
        <span>средняя цена <b><?= sc_num((float)($sum['avg_price'] ?? 0), 2) ?></b></span>
    </div>
    <div class="gradebar">
        <?php foreach (['A', 'B', 'C', 'D'] as $g): ?>
            <span class="g g<?= $g ?>" data-grade="<?= $g ?>" role="button" tabindex="0" title="Показать только <?= $g ?>"><?= $g ?>: <b><?= (int)($sum['by_grade'][$g] ?? 0) ?></b></span>
        <?php endforeach; ?>
    </div>
    <div class="filters">
        <label>Сектор
            <select id="sectorSel">
                <option value="">Все сектора</option>
                <?php foreach ($sectors as $sec => $n): ?>
                    <option value="<?= htmlspecialchars($sec, ENT_QUOTES) ?>"><?= htmlspecialchars($sec, ENT_QUOTES) ?> (<?= (int)$n ?>)</option>
                <?php endforeach; ?>
            </select>
        </label>
        <span class="muted" id="rowCount"></span>
    </div>
    <?php if (!empty($mk['snapshot']['error'])): ?>
        <p class="error"><?= htmlspecialchars($mk['snapshot']['error'], ENT_QUOTES) ?></p>
    <?php endif; ?>
</div>

<div class="card">
    <div class="table-scroll">
        <table id="tblStocks">
            <thead>
            <tr>
                <th class="sortable" data-k="ticker">Тикер</th>
                <th class="sortable" data-k="name">Эмитент</th>
                <th class="sortable" data-k="sector">Сектор</th>
                <th class="sortable num" data-k="score" title="Качество бизнеса: защита от инфляции (15) + рост прибыли на акцию (5) + качество эмитента (20) + отдача акционерам (10) + прозрачность (10) + риски (15), всего 75, перенормировано к 100%. Устойчивость бизнеса в балл не входит — она только ограничивает букву. A ≥8,0 + книга 7/7 + устойчивость ≥8 из 10; B ≥6,5; C ≥5,0; D ниже. Устойчивость 5–8 — максимум B, ниже 5 — максимум C; книга &lt;90% — максимум B, &lt;70% — максимум C">Рейтинг<span class="hint-q" title="Можно наводить — покажет пояснение" aria-label="Можно наводить — покажет пояснение">?</span></th>
                <th class="sortable num" data-k="price" title="Цена и поток: дивидендная доходность (20) + оценка компании и ликвидность (15), перенормировано к 100%. Оценка и дивдоходность в букву не входят — это отдельный вопрос «дёшево или дорого». ≥7,5 — дёшево; 6,0–7,4 — нормально; 4,5–5,9 — дорого; &lt;4,5 — очень дорого">Цена<span class="hint-q" title="Можно наводить — покажет пояснение" aria-label="Можно наводить — покажет пояснение">?</span></th>
                <th class="sortable num" data-k="disc" title="Дисконт (−) или премия (+) к обычной оценке сектора: у банков — по P/B (сравнивать P/E банков нельзя), у остальных — по P/E. Обычные оценки секторов чистятся от выбросов (P/E &lt;1 и &gt;50, отрицательные, верхний и нижний квартиль). Ниже — к своей обычной оценке 10 лет и P/B (цена к капиталу)">Дисконт<span class="hint-q" title="Можно наводить — покажет пояснение" aria-label="Можно наводить — покажет пояснение">?</span></th>
                <th class="sortable num" data-k="m30" title="Потенциал 30 л: во сколько раз бизнес способен приумножить капитал за 30 лет в сегодняшних деньгах. Считается по росту собственного капитала и текущей цене; дивиденды сюда не входят. Это расчётная оценка, а не прогноз — на букву она не влияет">Потенциал 30 л</th>
                <th class="sortable num" data-k="div" title="Дивиденды за 12 мес после НДФЛ к текущей цене">Дивдоходность</th>
                <th class="sortable num" data-k="pe" title="Окупаемость: за 1 ₽ годовой прибыли платят столько рублей. Чем меньше, тем дешевле">Окупаемость</th>
                <th class="sortable num" data-k="pb" title="Цена капитала: сколько платят за 1 ₽ собственного капитала компании. Чем меньше, тем дешевле">Цена капитала</th>
                <th class="sortable num" data-k="sh" title="Размытие: на сколько процентов в год растёт число акций. Чем больше, тем меньше доля каждого акционера">Размытие</th>
                <th class="sortable num" data-k="de" title="Долг к прибыли: сколько годовых операционных прибылей стоит компания вместе с долгами. У банков — достаточность капитала и стоимость риска">Долг к прибыли</th>
                <th class="sortable num" data-k="turn" title="Средний дневной оборот за 50 сессий">Оборот/день</th>
                <th class="sortable num" data-k="cap" title="Цена × число бумаг">Капитализация</th>
                <th class="sortable num" data-k="port">В портфеле</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($mk['rows'] as $r): ?>
                <?php
                $segClass = ['Нефть и газ' => 'seg-oil', 'Финансы' => 'seg-fin', 'Металлы' => 'seg-met',
                    'ИТ' => 'seg-it', 'Потреб. сектор' => 'seg-cons', 'Энергетика' => 'seg-energy',
                    'Транспорт' => 'seg-trans', 'Химия' => 'seg-chem', 'Строительство' => 'seg-build',
                    'Машиностроение' => 'seg-mach', 'Телеком' => 'seg-tele'][$r['sector']] ?? 'seg-other';
                ?>
                <tr data-sector="<?= htmlspecialchars($r['sector'], ENT_QUOTES) ?>"
                    data-grade="<?= htmlspecialchars((string)$r['grade'], ENT_QUOTES) ?>"
                    data-book="<?= (int)$r['book_n'] ?>"
                    data-port="<?= $r['in_portfolio'] ? 1 : 0 ?>">
                    <td data-k="ticker" data-v="<?= htmlspecialchars($r['ticker'], ENT_QUOTES) ?>">
                        <span class="ticker"><?= htmlspecialchars($r['ticker'], ENT_QUOTES) ?></span>
                        <?php if ($r['type'] === 'ап'): ?><div class="issuer">привилегированные</div><?php endif; ?>
                    </td>
                    <td data-k="name" data-v="<?= htmlspecialchars($r['name'], ENT_QUOTES) ?>">
                        <span class="em" title="<?= htmlspecialchars($r['name'], ENT_QUOTES) ?>"><?= htmlspecialchars($r['name'], ENT_QUOTES) ?></span>
                    </td>
                    <td data-k="sector" data-v="<?= htmlspecialchars($r['sector'], ENT_QUOTES) ?>">
                        <span class="seg <?= $segClass ?>"><?= htmlspecialchars($r['sector'], ENT_QUOTES) ?></span>
                    </td>
                    <?= sc_stock_rating_cell($r) ?>
                    <?= sc_price_cell($r) ?>
                    <?php
                    $dsec = $r['d_sec'];
                    if ($dsec !== null && abs((float)$dsec) < 1e-9) { $dsec = null; }   // ровный ноль — в секторе не с кем сравнить
                    $own = $r['d_own'];
                    $pbv = ($r['pb'] !== null) ? (float)$r['pb'] : null;
                    $byCap = $r['is_bank'] || $r['pe'] === null || (float)$r['pe'] <= 0;
                    $noPe = !$r['is_bank'] && ($r['pe'] === null || (float)$r['pe'] <= 0);
                    if ($noPe) { $dsec = null; $own = null; }
                    $tcol = static function ($d) { return $d === null ? 'var(--muted)' : ($d <= -0.15 ? 'var(--good)' : ($d >= 0.15 ? 'var(--bad)' : 'var(--text-primary)')); };
                    $tpc = static function ($d, $cap) {
                        $a = abs($d) * 100;
                        if ($d > 5) return 'более чем на 500%';
                        if ($d < -0.9) return 'более чем на 90%';
                        return 'на ' . number_format($a, 0, ',', ' ') . '%';
                    };
                    $tipRows = [];
                    if ($dsec === null) {
                        $tipRows[] = ['label' => 'К сектору', 'text' => $noPe ? 'Сравнение не считается — прибыль отрицательная.' : 'Сравнения нет: в секторе нет других сопоставимых компаний.', 'color' => 'var(--muted)'];
                    } else {
                        $tipRows[] = ['label' => 'К сектору', 'color' => $tcol($dsec),
                            'text' => (abs($dsec) < 0.01 ? 'Как в среднем по сектору' : (($dsec < 0 ? 'Дешевле' : 'Дороже') . ' сектора ' . $tpc($dsec, 0)))
                                . ($byCap ? ' — по цене к капиталу.' : ' — по цене к прибыли.')];
                    }
                    if ($r['is_bank'] || $own === null) {
                        $tipRows[] = ['label' => 'К своей средней цене', 'text' => $noPe ? 'Сравнение не считается — прибыль отрицательная.' : ($r['is_bank'] ? 'Для банков такого сравнения нет.' : 'Для этой компании такого сравнения нет.'), 'color' => 'var(--muted)'];
                    } else {
                        $tipRows[] = ['label' => 'К своей средней цене', 'color' => $tcol($own),
                            'text' => (abs($own) < 0.01 ? 'Как своя средняя цена за 10 лет' : (($own < 0 ? 'Дешевле' : 'Дороже') . ' своей средней цены за 10 лет ' . $tpc($own, 0)))
                                . '. Цена к прибыли сравнивается с её же средним значением за 10 лет.'];
                    }
                    if ($pbv !== null && $pbv > 0) {
                        $tipRows[] = ['label' => 'К капиталу', 'color' => 'var(--muted)',
                            'text' => 'Стоит ' . number_format($pbv, $pbv < 1 ? 2 : 1, ',', ' ') . ' капитала компании — '
                                . ($pbv < 1 ? 'меньше, чем стоит её имущество за вычетом долгов.' : 'больше, чем стоит её имущество за вычетом долгов.')];
                    } elseif ($pbv !== null) {
                        $tipRows[] = ['label' => 'К капиталу', 'text' => 'Капитал компании отрицательный — долгов больше, чем имущества.', 'color' => 'var(--bad)'];
                    }
                    $discTip = json_encode(['head' => 'Дисконт: дёшево или дорого относительно', 'rows' => $tipRows], JSON_UNESCAPED_UNICODE);
                    ?>
                    <td class="num price-cell" data-k="disc" data-v="<?= $dsec === null ? '-9999' : number_format((float)$dsec, 4, '.', '') ?>"<?= $dsec === null ? ' data-null="1"' : '' ?> data-price-tip="<?= htmlspecialchars((string)$discTip, ENT_QUOTES) ?>">
                        <?php if ($dsec === null): ?>
                            <span class="muted">—</span><div class="why"><?= $noPe ? 'не считается' : 'нет сравнения' ?></div>
                        <?php else: ?>
                            <span style="color:<?= $tcol($dsec) ?>"><?= $dsec > 5 ? '>+500%' : ($dsec < -0.9 ? '&lt;−90%' : ($dsec > 0 ? '+' : '') . number_format($dsec * 100, 0, ',', ' ') . '%') ?></span>
                            <div class="why">к сектору</div>
                        <?php endif; ?>
                    </td>
                    <?= sc_stock_mult_cell($r) ?>
                    <td class="num" data-k="div" data-v="<?= $r['div_yield'] === null ? '-9999' : number_format($r['div_yield'], 4, '.', '') ?>"<?= $r['div_yield'] === null ? ' data-null="1"' : '' ?>>
                        <?= $r['div_yield'] === null ? '<span class="muted">—</span><div class="why">' . (!empty($r['data_flag']) ? 'данные не сходятся' : 'нет данных') . '</div>' : sc_pct($r['div_yield']) ?>
                        <?php if ($r['dps_ltm'] !== null && $r['dps_ltm'] > 0 && empty($r['data_flag'])): ?><div class="why"><?= sc_num((float)$r['dps_ltm'], 2) ?> ₽</div><?php endif; ?>
                    </td>
                    <td class="num" data-k="pe" data-v="<?= $r['pe'] === null ? '-9999' : number_format((float)$r['pe'], 2, '.', '') ?>"<?= $r['pe'] === null ? ' data-null="1"' : '' ?>>
                        <?= $r['pe'] === null ? (!empty($r['data_flag']) ? '<span class="muted">—</span><div class="why">данные не сходятся</div>' : '—') : number_format((float)$r['pe'], 1, ',', ' ') ?>
                        <?php if ($r['is_bank']): ?><div class="why">банк</div><?php endif; ?>
                    </td>
                    <td class="num" data-k="pb" data-v="<?= $r['pb'] === null ? '-9999' : number_format((float)$r['pb'], 2, '.', '') ?>"<?= $r['pb'] === null ? ' data-null="1"' : '' ?>>
                        <?= $r['pb'] === null ? '—' : number_format((float)$r['pb'], 2, ',', ' ') ?>
                    </td>
                    <td class="num" data-k="sh" data-v="<?= ($r['shares_cagr'] === null && $r['shares_cagr5'] === null) ? '-9999' : number_format((float)($r['shares_cagr'] ?? $r['shares_cagr5']), 4, '.', '') ?>"<?= ($r['shares_cagr'] === null && $r['shares_cagr5'] === null) ? ' data-null="1"' : '' ?>>
                        <?php
                        $sc = $r['shares_cagr'] ?? $r['shares_cagr5'];
                        $sflat = ($r['shares_status'] === 'плоский' && $r['shares_verified']);
                        ?>
                        <?php if ($sc === null): ?>
                            <span class="muted"><?= $sflat ? '0,0%' : '—' ?></span>
                            <div class="why"><?= $r['shares_status'] === 'плоский' ? ($r['shares_verified'] ? 'не менялись' : 'не проверено') : 'нет данных' ?></div>
                        <?php else: ?>
                            <span style="color:<?= $r['dilution'] ? 'var(--bad)' : 'var(--text-primary)' ?>"><?= ($sc > 0 ? '+' : '') . number_format((float)$sc, 1, ',', ' ') ?>%</span>
                            <?php $pct = $r['shares_pct10'] ?? $r['shares_pct5']; $yy = (int)($r['shares_years'] ?? 0); ?>
                            <div class="why"><?= $yy > 0 ? 'за ' . sc_years_ru($yy) : 'за 10 лет' ?><?= $pct === null ? '' : ': ' . ($pct > 0 ? '+' : '') . number_format((float)$pct, 0, ',', ' ') . '%' ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="num" data-k="de" data-v="<?= $r['debt_ebitda'] === null ? '-9999' : number_format((float)$r['debt_ebitda'], 2, '.', '') ?>"<?= $r['debt_ebitda'] === null ? ' data-null="1"' : '' ?>>
                        <?= $r['debt_ebitda'] === null ? '—' : number_format((float)$r['debt_ebitda'], 2, ',', ' ') ?>
                    </td>
                    <td class="num" data-k="turn" data-v="<?= $r['turnover'] === null ? '-1' : number_format((float)$r['turnover'], 0, '.', '') ?>"<?= $r['turnover'] === null ? ' data-null="1"' : '' ?>>
                        <?= $r['turnover'] ? sc_money((float)$r['turnover']) : '—' ?>
                    </td>
                    <td class="num" data-k="cap" data-v="<?= $r['cap'] === null ? '-1' : number_format((float)$r['cap'], 0, '.', '') ?>"<?= $r['cap'] === null ? ' data-null="1"' : '' ?>>
                        <?= $r['cap'] ? sc_money((float)$r['cap']) : '—' ?>
                    </td>
                    <td class="num" data-k="port" data-v="<?= $r['in_portfolio'] ? number_format(max(1.0, (float)($r['portfolio_value'] ?? 0)), 0, '.', '') : 0 ?>"<?= $r['in_portfolio'] ? '' : ' data-null="1"' ?>>
                        <?php if ($r['in_portfolio']): ?>
                            <span class="pos">✓</span>
                            <?php if ($r['portfolio_value']): ?><div class="why"><?= sc_money((float)$r['portfolio_value']) ?></div><?php endif; ?>
                        <?php else: ?>
                            <span class="muted">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <p class="muted" style="margin:0;font-size:12px">
        Оценка по публичным данным, не инвестиционная рекомендация · данные на 11.12.2026 ·
        <a href="#" id="howCounted" style="color:var(--accent);text-decoration:none;border-bottom:1px dashed currentColor;cursor:help">Как считается</a>
    </p>
</div>

<?php else: ?>

<?php
$fTs = strtotime((string)($mk['snapshot']['fetched_at'] ?? ''));
$fDate = date('d.m.Y', $fTs ?: time());
$fTotal = (int)$sum['exchange'] + (int)$sum['closed'];
$fWord = (($fTotal % 10 === 1 && $fTotal % 100 !== 11) ? 'фонд' : ((in_array($fTotal % 10, [2, 3, 4], true) && !in_array($fTotal % 100, [12, 13, 14], true)) ? 'фонда' : 'фондов'));
?>
<div class="card">
    <div class="card-head">
        <div>
            <h2>Фонды: рейтинг по публичным данным</h2>
        </div>
    </div>
    <?php
    $fSegs = [];
    foreach (array_merge($mk['exchange'] ?? [], $mk['closed'] ?? []) as $fr) {
        $sg = (string)($fr['segment'] ?? '');
        if ($sg === '') { continue; }
        $fSegs[$sg] = ($fSegs[$sg] ?? 0) + 1;
    }
    ksort($fSegs);
    $fGrades = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
    foreach (array_merge($mk['exchange'] ?? [], $mk['closed'] ?? []) as $fr) {
        $fg = (string)($fr['grade'] ?? '');
        if (isset($fGrades[$fg])) { $fGrades[$fg]++; }
    }
    ?>
    <div class="gradebar">
        <?php foreach (['A', 'B', 'C', 'D'] as $g): ?>
            <span class="g g<?= $g ?>" data-grade="<?= $g ?>" role="button" tabindex="0" title="Показать только <?= $g ?>"><?= $g ?>: <b><?= (int)$fGrades[$g] ?></b></span>
        <?php endforeach; ?>
    </div>
    <div class="filters">
        <label>Сегмент
            <select id="segSel">
                <option value="">Все сегменты</option>
                <?php foreach ($fSegs as $segName => $segN): ?>
                    <option value="<?= htmlspecialchars($segName, ENT_QUOTES) ?>"><?= htmlspecialchars($segName, ENT_QUOTES) ?> (<?= (int)$segN ?>)</option>
                <?php endforeach; ?>
            </select>
        </label>
        <span class="muted" id="rowCount"></span>
    </div>
    <?php if (!empty($mk['snapshot']['error'])): ?>
        <p class="error"><?= htmlspecialchars($mk['snapshot']['error'], ENT_QUOTES) ?></p>
    <?php endif; ?>
</div>

<div class="card">
    <div class="table-scroll">
        <table id="tblExchange">
            <thead>
            <tr>
                <th class="sortable" data-k="name">Фонд</th>
                <th class="sortable" data-k="seg">Сегмент</th>
                <th class="sortable num" data-k="score" title="Шкала владельца: 7 критериев, 0–10. A от 8, B от 6,5, C от 5, D ниже. Буква — только если заполнено 5+ критериев">Рейтинг<span class="hint-q" title="Можно наводить — покажет пояснение" aria-label="Можно наводить — покажет пояснение">?</span></th>
                <th class="sortable num" data-k="disc" title="Цена пая к СЧА на пай: минус — дисконт (дешевле СЧА), плюс — премия">Дисконт<span class="hint-q" title="Можно наводить — покажет пояснение" aria-label="Можно наводить — покажет пояснение">?</span></th>
                <th class="sortable num" data-k="yield" title="Выплаты за 12 мес к текущей цене пая">Доходность</th>
                <th class="sortable num" data-k="turn" title="Средний дневной оборот за 48 сессий 01.10–08.12.2026">Оборот/день</th>
                <th class="sortable num" data-k="nav" title="Стоимость чистых активов фонда и дата отчёта УК">СЧА</th>
                <th class="sortable" data-k="liq">Ликвидность</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($mk['exchange'] as $f): ?>
                <?php
                $disc = $f['discount'];
                $yield = market_yield_pct($f);
                $turn = $f['turn48'];
                $liq = $f['liq'];
                $nav = $f['nav'];
                ?>
                <tr data-seg="<?= htmlspecialchars($f['segment'], ENT_QUOTES) ?>"
                    data-grade="<?= htmlspecialchars((string)($f['grade'] ?? ''), ENT_QUOTES) ?>"
                    data-rated="<?= $f['score'] !== null ? '1' : '0' ?>"
                    data-liq="<?= $liq['code'] ?>">
                    <td data-k="name" data-v="<?= htmlspecialchars($f['name'], ENT_QUOTES) ?>">
                        <div class="fund-name" title="<?= htmlspecialchars($f['name'], ENT_QUOTES) ?>"><?= htmlspecialchars($f['short'] ?: $f['name'], ENT_QUOTES) ?></div>
                        <div class="fund-sub" title="<?= htmlspecialchars($f['uk'], ENT_QUOTES) ?><?= $f['qual'] ? ' · только квалы' : '' ?>"><?= htmlspecialchars($f['uk'], ENT_QUOTES) ?><?= $f['qual'] ? ' · только квалы' : '' ?></div>
                    </td>
                    <td data-k="seg" data-v="<?= htmlspecialchars($f['segment'], ENT_QUOTES) ?>">
                        <span class="seg <?= sc_fund_seg_class($f['segment']) ?>"><?= htmlspecialchars($f['segment'], ENT_QUOTES) ?></span>
                    </td>
                    <?= sc_fund_rating_cell($f) ?>
                    <td class="num" data-k="disc" data-v="<?= $disc === null ? '-9999' : number_format($disc, 4, '.', '') ?>"<?= $disc === null ? ' data-null="1"' : '' ?>>
                        <?php if ($disc === null): ?>—
                        <?php else: ?>
                            <?= ($disc > 0 ? '+' : '') . number_format($disc, 1, ',', ' ') . '%' ?>
                            <?php if (!empty($f['price_anomaly'])): ?>
                                <span title="Цена пая расходится с СЧА больше чем втрое — скорее всего, битые данные источника, а не реальная премия">⚠</span>
                            <?php endif; ?>
                            <div class="why"><?= $disc < 0 ? 'к СЧА дешевле' : 'к СЧА дороже' ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="num" data-k="yield" data-v="<?= $yield === null ? '-9999' : number_format($yield, 4, '.', '') ?>"<?= $yield === null ? ' data-null="1"' : '' ?>>
                        <?= $yield === null ? '—' : number_format($yield * 100, 1, ',', ' ') . '%' ?>
                        <?php if ($yield !== null): ?><div class="why"><?= $f['yield_src'] === 'portfolio' ? '12 мес' : 'оценка по выплате' ?></div><?php endif; ?>
                    </td>
                    <td class="num" data-k="turn" data-v="<?= $turn === null ? '-1' : number_format($turn, 0, '.', '') ?>"<?= $turn === null ? ' data-null="1"' : '' ?>>
                        <?= $turn ? sc_money($turn) : '—' ?><div class="why"><?= $f['sess'] !== null ? (int)$f['sess'] . ' из ' . (int)$f['sess_total'] . ' сессий' : '' ?></div>
                    </td>
                    <td class="num" data-k="nav" data-v="<?= $nav === null ? '-1' : number_format($nav, 0, '.', '') ?>"<?= $nav === null ? ' data-null="1"' : '' ?>>
                        <?= $nav ? sc_money($nav) : '—' ?><div class="why"><?= $nav ? htmlspecialchars((string)$f['nav_date'], ENT_QUOTES) : 'нет данных' ?></div>
                    </td>
                    <td data-k="liq" data-v="<?= $liq['adj'] ?>">
                        <span class="muted"><?= htmlspecialchars($liq['label'], ENT_QUOTES) ?></span>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <p class="seg-cap">Без биржи: вход и выход — по стоимости пая через управляющую компанию</p>
    <div class="table-scroll">
        <table id="tblClosed">
            <thead>
            <tr>
                <th class="sortable" data-k="name">Фонд</th>
                <th class="sortable" data-k="seg">Сегмент</th>
                <th class="sortable num" data-k="score">Рейтинг</th>
                <th class="sortable num" data-k="yield" title="Регулярные выплаты (без разовых) к СЧА на пай. Если выплаты — распределение капитала или их меньше трёх, стоит «нет данных»">Доходность к СЧА</th>
                <th class="sortable num" data-k="pay" title="Регулярная выплата на пай, приведённая к году (медиана × выплат в год), и фактическое число выплат">Выплаты/год</th>
                <th class="sortable num" data-k="nav">СЧА</th>
                <th class="sortable num" data-k="fee" title="Надбавка при выдаче и скидка при погашении из ПДУ — публично не раскрываются">Надбавка/скидка</th>
                <th data-k="exit">Ликвидность / выход</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($mk['closed'] as $f): ?>
                <?php $yield = market_yield_pct($f); ?>
                <tr data-seg="<?= htmlspecialchars($f['segment'], ENT_QUOTES) ?>"
                    data-rated="<?= $f['score'] !== null ? '1' : '0' ?>"
                    data-liq="none">
                    <td data-k="name" data-v="<?= htmlspecialchars($f['name'], ENT_QUOTES) ?>">
                        <div class="fund-name" title="<?= htmlspecialchars($f['name'], ENT_QUOTES) ?>"><?= htmlspecialchars($f['name'], ENT_QUOTES) ?></div>
                        <div class="fund-sub" title="<?= htmlspecialchars($f['uk'], ENT_QUOTES) ?><?= $f['reg'] ? ' · ПДУ ' . htmlspecialchars($f['reg'], ENT_QUOTES) : '' ?>"><?= htmlspecialchars($f['uk'], ENT_QUOTES) ?><?= $f['reg'] ? ' · ПДУ ' . htmlspecialchars($f['reg'], ENT_QUOTES) : '' ?></div>
                    </td>
                    <td data-k="seg" data-v="<?= htmlspecialchars($f['segment'], ENT_QUOTES) ?>">
                        <span class="seg <?= sc_fund_seg_class($f['segment']) ?>"><?= htmlspecialchars($f['segment'], ENT_QUOTES) ?></span>
                    </td>
                    <?= sc_fund_rating_cell($f) ?>
                    <td class="num" data-k="yield" data-v="<?= $yield === null ? '-9999' : number_format($yield, 4, '.', '') ?>"<?= $yield === null ? ' data-null="1"' : '' ?>>
                        <?php if ($yield === null): ?>
                            —<div class="why"><?= htmlspecialchars(market_yield_reason($f['yield_reason'] ?? ''), ENT_QUOTES) ?></div>
                        <?php else: ?>
                            <?= number_format($yield * 100, 1, ',', ' ') . '%' ?>
                            <?php if ($yield >= 0.25): ?><div class="why">высокая</div><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td class="num" data-k="pay" data-v="<?= $f['payout_year'] === null ? '-1' : number_format((float)$f['payout_year'], 2, '.', '') ?>"<?= $f['payout_year'] === null ? ' data-null="1"' : '' ?>>
                        <?= $f['payout_year'] === null ? '—' : sc_num((float)$f['payout_year'], 2) . ' ₽' ?>
                        <div class="why"><?php
                            $bits = [];
                            if ($f['npay']) { $bits[] = (int)$f['npay'] . ' выпл.'; }
                            if (!empty($f['cadence'])) { $bits[] = 'шаг ' . (int)$f['cadence'] . ' мес'; }
                            if (!empty($f['oneoff_sum'])) { $bits[] = 'без разовой ' . sc_num((float)$f['oneoff_sum'], 0) . ' ₽'; }
                            echo $bits ? htmlspecialchars(implode(', ', $bits), ENT_QUOTES) : 'нет данных';
                        ?></div>
                    </td>
                    <td class="num" data-k="nav" data-v="<?= $f['nav'] === null ? '-1' : number_format((float)$f['nav'], 0, '.', '') ?>"<?= $f['nav'] === null ? ' data-null="1"' : '' ?>>
                        <?= $f['nav'] ? sc_money($f['nav']) : '—' ?><div class="why"><?= htmlspecialchars((string)$f['nav_date'], ENT_QUOTES) ?></div>
                    </td>
                    <td class="num" data-k="fee" data-v="-1" data-null="1">—<div class="why">не раскрыто</div></td>
                    <td data-k="exit" data-v="0">
                        <span class="muted">без ликвидности</span>
                        <div class="why">погашение через УК, окон мало</div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <h3>Источники, даты и оговорки</h3>
    <div class="srcs">
        <div><b>Цена пая и оборот</b> — Московская биржа (ISS, режим TQBR), снимок от <?= htmlspecialchars((string)($mk['snapshot']['fetched_at'] ?? '—'), ENT_QUOTES) ?><?= !empty($mk['snapshot']['from_cache']) ? ' (из кэша)' : '' ?>.</div>
        <div><b>СЧА и СЧА на пай</b> — отчёты управляющих компаний; по торгуемым — MOEX ISS на дату в каждой строке, по закрытым — карточка фонда на дату в строке.</div>
        <div><b>Ликвидность</b> — средний дневной оборот и число сессий со сделками за <?= htmlspecialchars((string)$mk['liquidity_window'], ENT_QUOTES) ?>.</div>
        <div><b>Выплаты</b> — за последние 12 месяцев на пай; периодичность и суммы раскрывает УК.</div>
        <div><b>Рейтинг</b> — семь критериев владельца (25/20/15/15/15/5/5 процентов). Оценки проставлены по <?= (int)$sum['with_rating'] ?> фондам (14 портфельных + склады партиями); у остальных — «нет данных».</div>
        <div style="margin-top:8px"><b>Это не инвестиционная рекомендация.</b> Оценка построена на публичных данных, часть из них раскрывается с задержкой до месяца, а по закрытым фондам рыночной проверки стоимости нет вовсе. Решение принимайте по ПДУ и отчётности УК.</div>
    </div>
</div>

<?php endif; ?>

</main>

<div class="rating-tip" id="ratingTip" hidden></div>
<script>
const SCREENER_TYPE = <?= json_encode($type) ?>;
const DATA = {
  criteria: <?= json_encode($mk['criteria'], JSON_UNESCAPED_UNICODE) ?>,
  updated: <?= json_encode($mk['updated'], JSON_UNESCAPED_UNICODE) ?>
};

/* ---------- общая часть: подсказка к рейтингу ---------- */
const rtTipEl = () => document.getElementById('ratingTip');
const rtCriteria = DATA.criteria || [];
function escHtml(s){
  return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
function rtColor(mark){
  if (mark >= 7) return 'var(--good)';
  if (mark >= 5) return '#d29a1a';
  return 'var(--bad)';
}
function priceColor(l){
  return l === 'дёшево' ? 'var(--good)' : l === 'нормально' ? 'var(--text-primary)'
    : l === 'дорого' ? 'var(--muted)' : l === 'очень дорого' ? 'var(--bad)' : 'var(--muted)';
}
function placeTip(tip, x, y){
  const pad = 14;
  const w = tip.offsetWidth, h = tip.offsetHeight;
  let left = x + pad, top = y + pad;
  if (left + w > window.innerWidth - 8) left = x - w - pad;
  left = Math.max(8, Math.min(left, window.innerWidth - w - 8));
  if (top + h > window.innerHeight - 8) top = Math.max(8, y - h - pad);
  tip.style.left = left + 'px';
  tip.style.top = top + 'px';
}

/* ---------- подсказка: акции (книга N/7, ручной слой, стресс-тест) ---------- */
function joinRu(a){
  if (!a.length) return '';
  if (a.length === 1) return a[0];
  if (a.length === 2) return a[0] + ' и ' + a[1];
  return a.slice(0, -1).join(', ') + ' и ' + a[a.length - 1];
}
function lowerFirst(s){
  s = String(s == null ? '' : s);
  if (!s) return '—';
  const m = s.match(/^([A-Za-zА-Яа-яЁё]+)/);
  if (m && m[1] === m[1].toUpperCase() && m[1].length > 1) return s;
  return s.charAt(0).toLowerCase() + s.slice(1);
}
function withDot(s){
  s = String(s == null ? '' : s);
  return (s && !/[.!?]$/.test(s)) ? s + '.' : s;
}
function crisisText(m){
  const st = m.stress || {};
  const names = {inflation:'инфляцию', fx:'девальвацию', recession:'рецессию', world:'мировой спад'};
  const ok = [], bad = [];
  Object.keys(names).forEach(k => (st[k] == 1 ? ok : bad).push(names[k]));
  let s = '';
  if (ok.length) s += 'выдерживает ' + joinRu(ok);
  if (bad.length) s += (s ? ', но не выдерживает ' : 'не выдерживает ') + joinRu(bad);
  const passed = (m.stress_passed != null) ? m.stress_passed : ok.length;
  return s + ' — ' + passed + ' из 4';
}
function timesWord(f){
  f = Number(f);
  if (f === 2) return 'вдвое';
  if (f === 3) return 'втрое';
  return 'в ' + f.toFixed(1).replace('.', ',') + ' раза';
}
function rtShowStocks(cell, x, y){
  const tip = rtTipEl();
  if (!tip) return;
  const raw = cell.dataset.marks || '';
  const name = cell.dataset.name || '';
  const grade = cell.dataset.grade || '—';
  const score = cell.dataset.score || '—';
  const scoreRu = escHtml(String(score).replace('.', ','));
  const scoreRaw = cell.dataset.scoreRaw || '';
  const stability = cell.dataset.stability || '';
  const stabilityNote = cell.dataset.stabilityNote || '';
  const what = cell.dataset.what || '';
  const book = parseInt(cell.dataset.book || '0', 10);
  const marks = raw.split(',').map(v => (v === '' ? null : Number(v)));
  const marksCur = (cell.dataset.marksCur || '').split(',').map(v => (v === '' ? null : Number(v)));
  const notes = cell.dataset.notes ? JSON.parse(cell.dataset.notes) : [];
  const flags = cell.dataset.flags ? JSON.parse(cell.dataset.flags) : [];
  const normalized = cell.dataset.normalized === '1';
  const normNote = cell.dataset.normNote || '';
  const scoreCur = cell.dataset.scoreCur || '';
  const gradeCur = cell.dataset.gradeCur || '';
  const mult30 = cell.dataset.mult30 || '';
  const mult30Note = cell.dataset.mult30Note || '';
  const gradeNote = cell.dataset.gradeNote || '';
  const priceScore = cell.dataset.priceScore || '';
  const priceLabel = cell.dataset.priceLabel || '';
  const scoreComposite = cell.dataset.scoreComposite || '';
  const gradeComposite = cell.dataset.gradeComposite || '';
  let man = null;
  try { man = cell.dataset.manual ? JSON.parse(cell.dataset.manual) : null; } catch(e) {}
  let body = `<div class="rt-head">${escHtml(name)} — рейтинг ${escHtml(grade)}, ${scoreRu} из 10 · данные: ${book} из 7 критериев</div>`;
  if (what) body += `<div class="rt-sub">${escHtml(what)}</div>`;
  const rtOrder = rtCriteria.map((c, i) => i).filter(i => !['Доходность потока', 'Оценка и ликвидность'].includes(rtCriteria[i].name));
  const c8i = rtCriteria.findIndex(c => c.name === 'Отдача акционерам');
  if (c8i >= 0) {
    const q4i = rtCriteria.findIndex(c => c.name === 'Качество эмитента');
    rtOrder.splice(rtOrder.indexOf(c8i), 1);
    rtOrder.splice(rtOrder.indexOf(q4i) + 1, 0, c8i);
  }
  rtOrder.forEach(i => {
    const c = rtCriteria[i];
    const m = marks[i];
    const mc = marksCur[i];
    const note = notes[i] || '';
    const changed = mc != null && m != null && mc !== m;
    const val = changed
      ? `<span class="rt-was">${mc}</span> → ${m}/10`
      : (m == null ? '—' : m + '/10');
    body += `<div class="rt-row"><span class="rt-dot" style="background:${m == null ? 'var(--muted)' : rtColor(m)}"></span>`
      + `<div class="rt-body"><div class="rt-line">`
      + `<span class="rt-name">${escHtml(c.name)}</span>`
      + `<span class="rt-val">${val}</span></div>`
      + (note ? `<div class="rt-note">${escHtml(note)}</div>` : '')
      + `</div></div>`;
  });
  body += `<div class="rt-row rt-sum"><span class="rt-dot" style="background:var(--accent)"></span>`
    + `<span class="rt-name">Итоговый балл:</span>`
    + `<span class="rt-val">${scoreRu}</span></div>`;
  const q = Number(score);
  const bookCap = (book < 5 && q >= 6.5) ? 'C' : ((book < 7 && q >= 8.0) ? 'B' : null);
  if (bookCap) {
    body += `<div class="rt-off" style="margin:6px 0 0">Данных хватает не по всем критериям — поэтому буква не выше ${bookCap}</div>`;
  }
  if (stability !== '') {
    const snum = Number(stability);
    const cap = snum >= 8 ? 'A' : (snum >= 5 ? 'B' : 'C');
    const num = Number.isInteger(snum) ? String(snum) : snum.toFixed(1).replace('.', ',');
    let txt = stabilityNote ? stabilityNote.charAt(0).toUpperCase() + stabilityNote.slice(1) : '';
    if (cap !== 'A') { txt = (txt ? txt + ' ' : '') + 'Поэтому выше ' + cap + ' не поднимаем.'; }
    body += `<div class="rt-row"><span class="rt-dot" style="background:#7c8da6"></span>`
      + `<div class="rt-body"><div class="rt-line"><span class="rt-name"><b>Устойчивость ${escHtml(num)} из 10.</b></span></div>`
      + `<div class="rt-note">${escHtml(txt)}</div></div></div>`;
  }
  if (mult30) {
    const f = Number(mult30);
    const title = `Потенциал ×${f.toFixed(1).replace('.', ',')} за 30 лет.`;
    const gm = mult30Note.match(/Прибыль (растёт|снижается) на ([\d,]+)% в год/);
    const growth = gm ? `при прибыли, ${gm[1] === 'растёт' ? 'растущей' : 'снижающейся'} на ${gm[2]}% в год${gm[1] === 'растёт' ? ' сверх инфляции' : ''}` : '';
    let price = 'и текущей цене';
    if (/дешевле своей обычной оценки/.test(mult30Note)) price = 'и цене дешевле обычной';
    else if (/дороже своей обычной оценки/.test(mult30Note)) price = 'и цене дороже обычной';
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
  if (normalized) {
    const cur = scoreCur ? scoreCur.replace('.', ',') : '';
    body += `<div class="rt-row"><span class="rt-dot" style="background:#7c8da6"></span>`
      + `<div class="rt-body"><div class="rt-line"><span class="rt-name"><b>Нормализация данных.</b></span></div>`
      + `<div class="rt-note">Мы взяли 2012–2021, без кризисных 2022–2025 — иначе война, санкции и обвал рынка искажают картину.${cur ? ` По текущим годам балл был бы ${cur}.` : ''}</div></div></div>`;
  }
  if (man){
    body += `<div class="rt-man">`
      + `<div><b>Кто владеет:</b> ${escHtml(withDot(lowerFirst(man.owner || '—')))}</div>`
      + `<div><b>Команда:</b> ${escHtml(withDot(lowerFirst(man.management || '—')))}</div>`
      + `<div><b>Поддержка и санкции:</b> ${escHtml(withDot(lowerFirst(man.political || '—')))}</div>`
      + `<div><b>Проверка на кризисы:</b> ${escHtml(crisisText(man))}.</div>`
      + `</div>`;
  } else {
    body += `<div class="rt-man rt-off">Мы не проводили ручной разбор — данных мало.</div>`;
  }
  tip.innerHTML = body;
  tip.hidden = false;
  placeTip(tip, x, y);
}

/* ---------- подсказка: фонды (заполнено N/7, критерий 5, «не выше B») ---------- */
function rtShowFunds(cell, x, y){
  const tip = rtTipEl();
  if (!tip) return;
  const raw = cell.dataset.marks || '';
  const name = cell.dataset.name || '';
  const filled = parseInt(cell.dataset.filled || '0', 10);
  const crit5 = cell.dataset.crit5 || '';
  const closed = cell.dataset.closed === '1';
  if (!raw){
    tip.innerHTML = `<div class="rt-head">${escHtml(name)} — рейтинга нет</div>`
      + `<div class="rt-off">Заполнено критериев: ${filled} из 7. Буква ставится, когда заполнено хотя бы 5.</div>`
      + (crit5 ? `<div class="rt-off">Критерий «цена к СЧА и ликвидность» посчитан автоматически: ${escHtml(crit5)}/10.</div>` : '');
    tip.hidden = false;
    placeTip(tip, x, y);
    return;
  }
  const marks = raw.split(',').map(v => (v === '' ? null : Number(v)));
  const notes = cell.dataset.notes ? JSON.parse(cell.dataset.notes) : [];
  const grade = cell.dataset.grade || '—';
  const score = cell.dataset.score || '—';
  const ofSeven = marks.filter(m => m != null).length;
  let body = `<div class="rt-head">${escHtml(name)} — рейтинг ${escHtml(grade)} (${escHtml(score)} из 10)`
    + (ofSeven < 7 ? `, по ${ofSeven} из 7 критериев` : '') + `</div>`;
  rtCriteria.forEach((c, i) => {
    const m = marks[i];
    if (m == null) return;
    const note = notes[i] || '';
    body += `<div class="rt-row"><span class="rt-dot" style="background:${rtColor(m)}"></span>`
      + `<div class="rt-body"><div class="rt-line">`
      + `<span class="rt-name">${escHtml(c.name)}</span>`
      + `<span class="rt-w">· ${Math.round((c.weight || 0) * 100)}%</span>`
      + `<span class="rt-val">${m}/10</span></div>`
      + (note ? `<div class="rt-note">${escHtml(note)}</div>` : '')
      + `</div></div>`;
  });
  body += `<div class="rt-row rt-sum"><span class="rt-dot" style="background:var(--accent)"></span>`
    + `<span class="rt-name">Итог по весам${closed ? ' · без биржи, не выше B' : ''}${ofSeven < 7 ? ' · вес перенормирован' : ''}</span>`
    + `<span class="rt-val">${escHtml(score)}</span></div>`;
  tip.innerHTML = body;
  tip.hidden = false;
  placeTip(tip, x, y);
}

function rtShow(cell, x, y){
  if (SCREENER_TYPE === 'funds') rtShowFunds(cell, x, y);
  else rtShowStocks(cell, x, y);
}
document.querySelectorAll('table').forEach(tbl => {
  tbl.addEventListener('mouseover', e => {
    const cell = e.target.closest('td.rt-cell');
    if (!cell) return;
    rtShow(cell, e.clientX, e.clientY);
  });
  tbl.addEventListener('mousemove', e => {
    const cell = e.target.closest('td.rt-cell');
    const tip = rtTipEl();
    if (cell && tip && !tip.hidden) rtShow(cell, e.clientX, e.clientY);
  });
  tbl.addEventListener('mouseleave', () => { const tip = rtTipEl(); if (tip) tip.hidden = true; });
});

/* ---------- подсказка к слову цены: из чего сложилось «дёшево / дорого» ---------- */
function priceTipShow(cell, x, y){
  const tip = rtTipEl();
  if (!tip) return;
  let d = null;
  try { d = JSON.parse(cell.dataset.priceTip || ''); } catch (e) {}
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
document.querySelectorAll('table').forEach(tbl => {
  tbl.addEventListener('mouseover', e => {
    const pc = e.target.closest('td.price-cell');
    if (pc) priceTipShow(pc, e.clientX, e.clientY);
  });
  tbl.addEventListener('mousemove', e => {
    const pc = e.target.closest('td.price-cell');
    const tip = rtTipEl();
    if (!tip) return;
    if (!pc){
      if (!e.target.closest('td.rt-cell')) tip.hidden = true;   // ушли с ячейки цены — убрать
      return;
    }
    if (!tip.hidden) priceTipShow(pc, e.clientX, e.clientY);
  });
});

/* ---------- телефон: окно по касанию (на мыши работает по наведению) ---------- */
document.addEventListener('click', e => {
  if (!window.matchMedia('(hover: none)').matches) return;
  const tip = rtTipEl();
  if (!tip) return;
  const pc = e.target.closest('td.price-cell');
  const rc = e.target.closest('td.rt-cell');
  if (pc) priceTipShow(pc, e.clientX, e.clientY);
  else if (rc) rtShow(rc, e.clientX, e.clientY);
  else tip.hidden = true;
});

/* ---------- сортировка ---------- */
let lastSort = { key: null, dir: null };
function sortTable(tbl, key, dir){
  const tb = tbl.querySelector('tbody');
  const rows = Array.from(tb.querySelectorAll('tr'));
  rows.sort((a, b) => {
    const ca = a.querySelector(`td[data-k="${key}"]`), cb = b.querySelector(`td[data-k="${key}"]`);
    if (!ca || !cb) return 0;
    const an = ca.dataset.null === '1', bn = cb.dataset.null === '1';
    if (an && bn) return 0;
    if (an) return 1;
    if (bn) return -1;
    const va = ca.dataset.v, vb = cb.dataset.v;
    const na = parseFloat(va), nb = parseFloat(vb);
    if (!isNaN(na) && !isNaN(nb)) return (na - nb) * dir;
    return String(va || '').localeCompare(String(vb || ''), 'ru') * dir;
  });
  rows.forEach(r => tb.appendChild(r));
}

/* порядок строк по умолчанию — третий клик по заголовку его возвращает */
document.querySelectorAll('table').forEach(tbl => {
  const tb = tbl.querySelector('tbody');
  if (tb) Array.from(tb.querySelectorAll('tr')).forEach((r, i) => { r.dataset.ord = i; });
});
function restoreOrder(tbl){
  const tb = tbl.querySelector('tbody');
  Array.from(tb.querySelectorAll('tr'))
    .sort((a, b) => Number(a.dataset.ord || 0) - Number(b.dataset.ord || 0))
    .forEach(r => tb.appendChild(r));
}
document.querySelectorAll('th.sortable').forEach(th => {
  th.addEventListener('click', () => {
    const tbl = th.closest('table');
    const key = th.dataset.k;
    const cur = th.dataset.dir || '';
    const next = cur === 'desc' ? 'asc' : (cur === 'asc' ? '' : 'desc');
    tbl.querySelectorAll('th.sortable').forEach(x => { x.dataset.dir = ''; });
    if (next === '') { restoreOrder(tbl); }
    else { th.dataset.dir = next; sortTable(tbl, key, next === 'desc' ? -1 : 1); }
    lastSort = { key, dir: next };
    syncUrl();
  });
});

/* ---------- URL: фильтры и сортировка сохраняются ---------- */
const urlParams = new URLSearchParams(location.search);
function syncUrl(){
  const p = new URLSearchParams();
  p.set('type', SCREENER_TYPE);
  if (SCREENER_TYPE === 'stocks') {
    if (state.sector) p.set('sector', state.sector);
    if (state.grades.size) p.set('grade', Array.from(state.grades).sort().join(','));
  } else {
    if (state.seg) p.set('seg', state.seg);
  }
  if (lastSort.key && lastSort.dir) {
    p.set('sort', lastSort.key);
    p.set('dir', lastSort.dir);
  }
  const qs = p.toString();
  history.replaceState(null, '', 'screener.php' + (qs ? '?' + qs : ''));
  updateToggleHrefs();
}
function updateToggleHrefs(){
  document.querySelectorAll('.type-tab').forEach(a => {
    const p = new URLSearchParams(location.search);
    p.set('type', a.dataset.type);
    a.href = 'screener.php?' + p.toString();
  });
}


/* ---------- фильтр по буквам A/B/C/D ---------- */
function gradeChips(){ return Array.from(document.querySelectorAll('.gradebar .g[data-grade]')); }
function filterActive(){
  return state.grades.size > 0 || !!state.sector || !!state.seg;
}
function filterLabel(){
  const parts = [];
  if (state.grades.size) parts.push(Array.from(state.grades).sort().join(', '));
  if (state.sector) parts.push('сектор: ' + state.sector);
  return parts.join(' · ');
}
function paintGradeChips(){
  gradeChips().forEach(el => {
    const on = state.grades.has(el.dataset.grade);
    el.classList.toggle('active', on);
    let x = el.querySelector('.g-x');
    if (on && !x) {
      x = document.createElement('span');
      x.className = 'g-x';
      x.textContent = '×';
      x.title = 'Снять букву ' + el.dataset.grade;
      x.setAttribute('role', 'button');
      x.addEventListener('click', ev => {
        ev.stopPropagation();
        state.grades.delete(el.dataset.grade);
        paintGradeChips();
        applyFilters();
        syncUrl();
      });
      el.appendChild(x);
    } else if (!on && x) {
      x.remove();
    }
  });
  const a = document.getElementById('filterReset');
  if (a) a.hidden = !filterActive();
}
function resetFilters(){
  state.grades.clear();
  state.sector = '';
  state.seg = '';
  const s = document.getElementById('sectorSel'); if (s) s.value = '';
  const sg = document.getElementById('segSel'); if (sg) sg.value = '';
  paintGradeChips();
  applyFilters();
  syncUrl();
}
function initGrades(){
  const fromUrl = (new URLSearchParams(location.search).get('grade') || '')
    .split(',').map(x => x.trim().toUpperCase()).filter(x => x.length === 1 && 'ABCD'.includes(x));
  if (fromUrl.length) { state.grades = new Set(fromUrl); }
  const bar = document.querySelector('.gradebar');
  if (bar && !document.getElementById('filterReset')) {
    const a = document.createElement('a');
    a.id = 'filterReset';
    a.href = '#';
    a.className = 'g-reset';
    a.textContent = 'Сбросить фильтр';
    a.hidden = true;
    a.addEventListener('click', e => { e.preventDefault(); resetFilters(); });
    bar.insertAdjacentElement('afterend', a);
  }
  paintGradeChips();
  gradeChips().forEach(el => {
    const toggle = () => {
      const g = el.dataset.grade;
      if (state.grades.has(g)) state.grades.delete(g); else state.grades.add(g);
      paintGradeChips();
      applyFilters();
      syncUrl();
    };
    el.addEventListener('click', toggle);
    el.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); } });
  });
}
/* ---------- фильтры ---------- */
const state = { sector: '', seg: '', grades: new Set() };

if (SCREENER_TYPE === 'stocks') {
  state.sector = urlParams.get('sector') || '';
  if (state.sector) document.getElementById('sectorSel').value = state.sector;
} else {
  state.seg = urlParams.get('seg') || '';
  if (state.seg) document.getElementById('segSel').value = state.seg;
}

function applyFiltersStocks(){
  let shown = 0;
  document.querySelectorAll('#tblStocks tbody tr').forEach(tr => {
    const secOk = !state.sector || tr.dataset.sector === state.sector;
    const gradeOk = state.grades.size === 0 || state.grades.has(tr.dataset.grade);
    const ok = secOk && gradeOk;
    tr.style.display = ok ? '' : 'none';
    if (ok) shown++;
  });
  const el = document.getElementById('rowCount');
  if (el) el.textContent = (state.grades.size || state.sector) ? 'показано ' + shown + ' из ' + document.querySelectorAll('#tblStocks tbody tr').length + ' · фильтр: ' + filterLabel() : '';
}
function applyFiltersFunds(){
  let shown = 0;
  document.querySelectorAll('table tbody tr').forEach(tr => {
    const segOk = !state.seg || tr.dataset.seg === state.seg;
    const gradeOk = state.grades.size === 0 || state.grades.has(tr.dataset.grade);
    const ok = segOk && gradeOk;
    tr.style.display = ok ? '' : 'none';
    if (ok) shown++;
  });
  const el = document.getElementById('rowCount');
  if (el) {
    const active = state.seg || state.grades.size;
    const parts = [];
    if (state.seg) parts.push('сегмент: ' + state.seg);
    if (state.grades.size) parts.push(Array.from(state.grades).sort().join(', '));
    el.textContent = active ? 'показано ' + shown + ' из ' + document.querySelectorAll('table tbody tr').length + ' · фильтр: ' + parts.join(' · ') : '';
  }
}
function applyFilters(){
  if (SCREENER_TYPE === 'funds') applyFiltersFunds();
  else applyFiltersStocks();
}

if (SCREENER_TYPE === 'stocks') {
  document.getElementById('sectorSel').addEventListener('change', e => { state.sector = e.target.value; paintGradeChips(); applyFilters(); syncUrl(); });
} else {
  document.getElementById('segSel').addEventListener('change', e => {
    state.seg = e.target.value;
    paintGradeChips();
    applyFilters();
    syncUrl();
  });
}

/* сортировка из URL */
const sortKey = urlParams.get('sort');
const sortDir = urlParams.get('dir');
if (sortKey && (sortDir === 'asc' || sortDir === 'desc')) {
  document.querySelectorAll(`th.sortable[data-k="${sortKey}"]`).forEach(th => {
    th.dataset.dir = sortDir;
    sortTable(th.closest('table'), sortKey, sortDir === 'desc' ? -1 : 1);
  });
  lastSort = { key: sortKey, dir: sortDir };
}

initGrades();
applyFilters();
updateToggleHrefs();

/* ---------- «Как считается»: краткая методика в том же тултипе ---------- */
const HOW_COUNTED = `<div class="rt-head">Как считается рейтинг</div>`
  + `<div class="rt-row"><span class="rt-dot" style="background:var(--accent)"></span><div class="rt-body">`
  + `<div class="rt-line"><span class="rt-name">Буква A–D</span></div>`
  + `<div class="rt-note">Качество бизнеса по шести критериям: защита от инфляции, рост прибыли на акцию, качество эмитента, отдача акционерам, прозрачность, риски. A — от 8,0 балла и только при полной книге и устойчивости ≥8 из 10; B — от 6,5; C — от 5,0; D — ниже. Устойчивость и полнота книги ограничивают букву сверху.</div>`
  + `</div></div>`
  + `<div class="rt-row"><span class="rt-dot" style="background:var(--good)"></span><div class="rt-body">`
  + `<div class="rt-line"><span class="rt-name">Цена</span></div>`
  + `<div class="rt-note">Отдельная шкала «дёшево / нормально / дорого / очень дорого»: дивидендная доходность и оценка компании — цена к прибыли (P/E), цена к капиталу (P/B), долг к прибыли (EV/EBITDA). В букву не входит — буква отвечает за качество бизнеса, цена — за то, дорого ли он стоит сейчас.</div>`
  + `</div></div>`
  + `<div class="rt-row"><span class="rt-dot" style="background:#2e7d32"></span><div class="rt-body">`
  + `<div class="rt-line"><span class="rt-name">Потенциал ×30</span></div>`
  + `<div class="rt-note">Во сколько раз бизнес способен приумножить капитал за 30 лет в реальных рублях 2026 — без инфляции и без дивидендов. Это расчётная оценка, а не прогноз; на букву она не влияет.</div>`
  + `</div></div>`
  + `<div class="rt-row"><span class="rt-dot" style="background:#7c8da6"></span><div class="rt-body">`
  + `<div class="rt-line"><span class="rt-name">Книга 7/7</span></div>`
  + `<div class="rt-note">Заполнены все семь критериев книги. Если книга неполная, буква ограничена: меньше 90% — максимум B, меньше 70% — максимум C.</div>`
  + `</div></div>`
  + `<div class="rt-row"><span class="rt-dot" style="background:var(--muted)"></span><div class="rt-body">`
  + `<div class="rt-line"><span class="rt-name">Откуда данные</span></div>`
  + `<div class="rt-note">Цена и оборот — Московская биржа (ISS, TQBR). Отчётность и дивиденды — МСФО, smart-lab и dohod.ru. Ключевая ставка — ЦБ. Качественные пункты и ручной слой — книга оценок от 10.12.2026. Снимок страницы — 11.12.2026.</div>`
  + `</div></div>`;

(function () {
  const link = document.getElementById('howCounted');
  const tip = rtTipEl();
  if (!link || !tip) return;
  function show(x, y) {
    tip.innerHTML = HOW_COUNTED;
    tip.hidden = false;
    placeTip(tip, x, y);
  }
  link.addEventListener('mouseenter', e => show(e.clientX, e.clientY));
  link.addEventListener('mousemove', e => { if (!tip.hidden) show(e.clientX, e.clientY); });
  link.addEventListener('mouseleave', () => { tip.hidden = true; });
  link.addEventListener('click', e => {
    e.preventDefault();
    const r = link.getBoundingClientRect();
    show(r.left, r.bottom);
  });
  document.addEventListener('click', e => {
    if (!e.target.closest('#howCounted, td.price-cell, td.rt-cell')) tip.hidden = true;
  });
})();

</script>
</body>
</html>

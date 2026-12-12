<?php
/**
 * Страница «Фонды» — рейтинг фондов на весь рынок по публичным данным.
 *
 * Этап 1 (каркас): справочник фондов + автосчёт данных + книга оценок.
 * Книга пока заполнена только по 14 фондам портфеля; у остальных в колонке
 * «Рейтинг» стоит «нет данных» — это нормально, заполнение идёт отдельными заходами.
 *
 * Данные берутся из includes/market_universe.php (справочник), снимка ISS
 * (includes/market_data.php, кэш на сутки) и книги includes/market_ratings.php.
 * index.php и page_data.php эта страница не меняет — только читает константы.
 */
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';
require_login();
require_once APP_ROOT . '/includes/nav.php';
require_once APP_ROOT . '/includes/page_data.php';
require_once APP_ROOT . '/includes/market_data.php';

$mk = market_rows(isset($_GET['refresh']));
$sum = $mk['summary'];

function f_num(?float $n, int $dec = 0): string
{
    if ($n === null) {
        return '—';
    }
    return number_format($n, $dec, ',', ' ');
}

function f_pct(?float $v, int $dec = 1): string
{
    if ($v === null) {
        return '—';
    }
    return ($v > 0 ? '+' : '') . number_format($v * 100, $dec, ',', ' ') . '%';
}

function f_money(?float $n): string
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

function f_seg_class(string $seg): string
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

function rating_cell(array $f): string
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
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Фонды — рейтинг по публичным данным</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=PT+Serif:wght@400;700&family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=9">
<style>
  main{ max-width:1680px; }
  /* Подсказка к рейтингу — копия стилей из index.php (осознанно продублирована,
     чтобы не трогать index.php и не выносить общий include). */
  .rating-tip{
    position:fixed; z-index:80; min-width:340px; max-width:480px; padding:12px 14px;
    background:var(--surface); border:1px solid var(--border); border-radius:12px;
    box-shadow:0 12px 32px rgba(0,0,0,.45); font-size:12.5px; line-height:1.45;
    pointer-events:none;
  }
  .rating-tip .rt-head{ font-weight:700; margin-bottom:8px; }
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

  .fsum{ display:flex; gap:18px; flex-wrap:wrap; margin:6px 0 14px; font-size:13.5px; color:var(--text-secondary); }
  .fsum b{ color:var(--text-primary); font-size:15px; }
  .seg{ display:inline-block; font-size:11px; font-weight:700; padding:2px 8px; border-radius:999px; white-space:nowrap; }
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
  .fund-name{ font-weight:700; }
  .fund-sub{ color:var(--muted); font-size:11px; }
  .rt-cell{ cursor:help; }
  .why{ color:var(--muted); font-size:11px; }
  .filters{ display:flex; gap:14px; align-items:center; flex-wrap:wrap; margin:10px 0 2px; }
  .filters label{ font-size:12.5px; color:var(--text-secondary); font-weight:600; display:flex; gap:6px; align-items:center; }
  .srcs{ font-size:12px; line-height:1.7; color:var(--text-secondary); }
  .srcs b{ color:var(--text-primary); }
</style>
</head>
<body>
<?php render_nav('funds.php'); ?>
<main>

<div class="card">
    <div class="card-head">
        <div>
            <h2>Фонды: рейтинг по публичным данным</h2>
            <p class="hint">Закрытые и биржевые ЗПИФ недвижимости: цена, СЧА, выплаты и рейтинг по семи критериям владельца.
                Данные обновляются автоматически; оценки ставятся отдельно и заполнены пока не по всем фондам.</p>
        </div>
    </div>
    <div class="fsum">
        <span><b><?= (int)$sum['exchange'] ?></b> на бирже</span>
        <span><b><?= (int)$sum['closed'] ?></b> без биржи с данными</span>
        <span><b>~<?= (int)$sum['closed_dark'] ?></b> без данных</span>
        <span><b><?= (int)$sum['with_rating'] ?></b> с рейтингом</span>
    </div>
    <div class="chips" id="segChips">
        <button class="chip active" data-seg="">Все сегменты</button>
        <button class="chip" data-seg="Склад">Склад</button>
        <button class="chip" data-seg="ТЦ и стрит-ритейл">ТЦ и стрит-ритейл</button>
        <button class="chip" data-seg="Жильё">Жильё</button>
        <button class="chip" data-seg="Офис">Офис</button>
        <button class="chip" data-seg="Туризм">Туризм</button>
        <button class="chip" data-seg="Комбинированный">Комбинированный</button>
    </div>
    <div class="filters">
        <label><input type="checkbox" id="onlyRated"> только с рейтингом</label>
        <label><input type="checkbox" id="onlyLiquid"> только ликвидные</label>
        <span class="muted" id="rowCount"></span>
    </div>
    <?php if (!empty($mk['snapshot']['error'])): ?>
        <p class="error"><?= htmlspecialchars($mk['snapshot']['error'], ENT_QUOTES) ?></p>
    <?php endif; ?>
</div>

<div class="card">
    <h3>На бирже <span class="muted">(<?= (int)$sum['exchange'] ?> фондов, TQBR)</span></h3>
    <p class="hint">Дисконт и доходность — к текущей цене пая; СЧА — отчёт УК, дата в подсказке. Ликвидность — средний оборот за 48 сессий.</p>
    <div class="table-scroll">
        <table id="tblExchange">
            <thead>
            <tr>
                <th class="sortable" data-k="name">Фонд</th>
                <th class="sortable" data-k="seg">Сегмент</th>
                <th class="sortable num" data-k="score" title="Шкала владельца: 7 критериев, 0–10. A от 8, B от 6,5, C от 5, D ниже. Буква — только если заполнено 5+ критериев">Рейтинг</th>
                <th class="sortable num" data-k="disc" title="Цена пая к СЧА на пай: минус — дисконт (дешевле СЧА), плюс — премия">Дисконт</th>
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
                    data-rated="<?= $f['score'] !== null ? '1' : '0' ?>"
                    data-liq="<?= $liq['code'] ?>">
                    <td data-k="name" data-v="<?= htmlspecialchars($f['name'], ENT_QUOTES) ?>">
                        <div class="fund-name"><?= htmlspecialchars($f['short'] ?: $f['name'], ENT_QUOTES) ?></div>
                        <div class="fund-sub"><?= htmlspecialchars($f['uk'], ENT_QUOTES) ?><?= $f['qual'] ? ' · только квалы' : '' ?></div>
                    </td>
                    <td data-k="seg" data-v="<?= htmlspecialchars($f['segment'], ENT_QUOTES) ?>">
                        <span class="seg <?= f_seg_class($f['segment']) ?>"><?= htmlspecialchars($f['segment'], ENT_QUOTES) ?></span>
                    </td>
                    <?= rating_cell($f) ?>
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
                        <?= $turn ? f_money($turn) : '—' ?><div class="why"><?= $f['sess'] !== null ? (int)$f['sess'] . ' из ' . (int)$f['sess_total'] . ' сессий' : '' ?></div>
                    </td>
                    <td class="num" data-k="nav" data-v="<?= $nav === null ? '-1' : number_format($nav, 0, '.', '') ?>"<?= $nav === null ? ' data-null="1"' : '' ?>>
                        <?= $nav ? f_money($nav) : '—' ?><div class="why"><?= $nav ? htmlspecialchars((string)$f['nav_date'], ENT_QUOTES) : 'нет данных' ?></div>
                    </td>
                    <td data-k="liq" data-v="<?= $liq['adj'] ?>">
                        <span class="liq liq-<?= $liq['code'] ?>"><?= htmlspecialchars($liq['label'], ENT_QUOTES) ?></span>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <h3>Без биржи <span class="muted">(<?= (int)$sum['closed'] ?> фондов с публичной СЧА)</span></h3>
    <p class="hint">Рыночной цены нет: вход и выход — по СЧА через УК. Доходность считается к СЧА на пай. Критерий «цена к СЧА и ликвидность» для них фиксируется в 3 (нейтральные 5 минус 2 за отсутствие выхода), буква не выше B.
        Считаются только регулярные выплаты: разовые (продажа объекта, больше 2,5 медианы) исключены, а если выплат меньше трёх или годовая доходность выходит за 40%, стоит «нет данных» — значит по публичным данным доход от капитала не отделить.</p>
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
                        <div class="fund-name"><?= htmlspecialchars($f['name'], ENT_QUOTES) ?></div>
                        <div class="fund-sub"><?= htmlspecialchars($f['uk'], ENT_QUOTES) ?><?= $f['reg'] ? ' · ПДУ ' . htmlspecialchars($f['reg'], ENT_QUOTES) : '' ?></div>
                    </td>
                    <td data-k="seg" data-v="<?= htmlspecialchars($f['segment'], ENT_QUOTES) ?>">
                        <span class="seg <?= f_seg_class($f['segment']) ?>"><?= htmlspecialchars($f['segment'], ENT_QUOTES) ?></span>
                    </td>
                    <?= rating_cell($f) ?>
                    <td class="num" data-k="yield" data-v="<?= $yield === null ? '-9999' : number_format($yield, 4, '.', '') ?>"<?= $yield === null ? ' data-null="1"' : '' ?>>
                        <?php if ($yield === null): ?>
                            —<div class="why"><?= htmlspecialchars(market_yield_reason($f['yield_reason'] ?? ''), ENT_QUOTES) ?></div>
                        <?php else: ?>
                            <?= number_format($yield * 100, 1, ',', ' ') . '%' ?>
                            <?php if ($yield >= 0.25): ?><div class="why">высокая</div><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td class="num" data-k="pay" data-v="<?= $f['payout_year'] === null ? '-1' : number_format((float)$f['payout_year'], 2, '.', '') ?>"<?= $f['payout_year'] === null ? ' data-null="1"' : '' ?>>
                        <?= $f['payout_year'] === null ? '—' : f_num((float)$f['payout_year'], 2) . ' ₽' ?>
                        <div class="why"><?php
                            $bits = [];
                            if ($f['npay']) { $bits[] = (int)$f['npay'] . ' выпл.'; }
                            if (!empty($f['cadence'])) { $bits[] = 'шаг ' . (int)$f['cadence'] . ' мес'; }
                            if (!empty($f['oneoff_sum'])) { $bits[] = 'без разовой ' . f_num((float)$f['oneoff_sum'], 0) . ' ₽'; }
                            echo $bits ? htmlspecialchars(implode(', ', $bits), ENT_QUOTES) : 'нет данных';
                        ?></div>
                    </td>
                    <td class="num" data-k="nav" data-v="<?= $f['nav'] === null ? '-1' : number_format((float)$f['nav'], 0, '.', '') ?>"<?= $f['nav'] === null ? ' data-null="1"' : '' ?>>
                        <?= $f['nav'] ? f_money($f['nav']) : '—' ?><div class="why"><?= htmlspecialchars((string)$f['nav_date'], ENT_QUOTES) ?></div>
                    </td>
                    <td class="num" data-k="fee" data-v="-1" data-null="1">—<div class="why">не раскрыто</div></td>
                    <td data-k="exit" data-v="0">
                        <span class="liq liq-none">без ликвидности</span>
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

</main>

<div class="rating-tip" id="ratingTip" hidden></div>
<script>
const DATA = {
  criteria: <?= json_encode($mk['criteria'], JSON_UNESCAPED_UNICODE) ?>,
  updated: <?= json_encode($mk['updated'], JSON_UNESCAPED_UNICODE) ?>
};

/* ---------- подсказка к рейтингу (копия логики index.php) ---------- */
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
function rtShow(cell, x, y){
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
function placeTip(tip, x, y){
  const pad = 14;
  const w = tip.offsetWidth, h = tip.offsetHeight;
  let left = x + pad, top = y + pad;
  if (left + w > window.innerWidth - 8) left = x - w - pad;
  if (top + h > window.innerHeight - 8) top = Math.max(8, y - h - pad);
  tip.style.left = left + 'px';
  tip.style.top = top + 'px';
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

/* ---------- сортировка и фильтры внутри блока ---------- */
const state = { seg: '', onlyRated: false, onlyLiquid: false };
function sortTable(tbl, key, dir){
  const tb = tbl.querySelector('tbody');
  const rows = Array.from(tb.querySelectorAll('tr'));
  rows.sort((a, b) => {
    const ca = a.querySelector(`td[data-k="${key}"]`), cb = b.querySelector(`td[data-k="${key}"]`);
    if (!ca || !cb) return 0;
    // «нет данных» всегда в конце, независимо от направления сортировки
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
document.querySelectorAll('th.sortable').forEach(th => {
  th.addEventListener('click', () => {
    const tbl = th.closest('table');
    const key = th.dataset.k;
    const cur = th.dataset.dir === 'asc' ? 'asc' : (th.dataset.dir === 'desc' ? 'desc' : '');
    const next = cur === 'desc' ? 'asc' : 'desc';
    tbl.querySelectorAll('th.sortable').forEach(x => { x.dataset.dir = ''; });
    th.dataset.dir = next;
    sortTable(tbl, key, next === 'desc' ? -1 : 1);
  });
});
function applyFilters(){
  let shown = 0;
  document.querySelectorAll('table tbody tr').forEach(tr => {
    const segOk = !state.seg || tr.dataset.seg === state.seg;
    const ratedOk = !state.onlyRated || tr.dataset.rated === '1';
    const liqOk = !state.onlyLiquid || tr.dataset.liq === 'high' || tr.dataset.liq === 'mid';
    const ok = segOk && ratedOk && liqOk;
    tr.style.display = ok ? '' : 'none';
    if (ok) shown++;
  });
  const el = document.getElementById('rowCount');
  if (el) el.textContent = 'показано ' + shown + ' из ' + document.querySelectorAll('table tbody tr').length;
}
document.getElementById('segChips').addEventListener('click', e => {
  const b = e.target.closest('.chip');
  if (!b) return;
  document.querySelectorAll('#segChips .chip').forEach(x => x.classList.remove('active'));
  b.classList.add('active');
  state.seg = b.dataset.seg;
  applyFilters();
});
document.getElementById('onlyRated').addEventListener('change', e => { state.onlyRated = e.target.checked; applyFilters(); });
document.getElementById('onlyLiquid').addEventListener('change', e => { state.onlyLiquid = e.target.checked; applyFilters(); });
applyFilters();
</script>
</body>
</html>

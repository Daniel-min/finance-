<?php
require_once __DIR__ . '/db.php';

/**
 * Собирает все данные страницы портфеля — общая точка для index.php и api.php,
 * чтобы цифры в дашборде и в API не расходились.
 * $selectedAccount — номер счёта; null или неизвестный — сводный «по всем счетам».
 */
/**
 * ИПЦ год к году — база для реальной доходности. Обновлять вместе с новым отчётом:
 * значение взято из данных Банка России (ИПЦ за 12 месяцев).
 */
const ASSET_IPC = 0.0687;
const ASSET_IPC_ASOF = '2026-11';

/**
 * Веса критериев рейтинга (сумма = 1). Порядок: поток, защита от инфляции,
 * рост стоимости, контрагент, цена к СЧА и ликвидность, прозрачность, долг и риски.
 *
 * 09.12.2026: «Цена к СЧА и ликвидность» 10% → 15%, «Прозрачность и комиссии»
 * 10% → 5%. При весе 10% дисконт/премия к СЧА двигали итог максимум на 0,5 балла,
 * и буква почти не зависела от цены. Прозрачность урезана, потому что она у
 * большинства фондов одинакова и в букве почти не разделяет; сам балл по
 * критерию остаётся, меняется только его вес.
 */
const RATING_WEIGHTS = [0.25, 0.20, 0.15, 0.15, 0.15, 0.05, 0.05];

/** Названия критериев в том же порядке — для подсказки к колонке «Рейтинг». */
const RATING_CRITERIA = [
    'Доходность потока',
    'Защита от инфляции',
    'Рост стоимости актива',
    'Качество контрагента',
    'Цена к СЧА и ликвидность',
    'Прозрачность и комиссии',
    'Долг и риски',
];

/** Балл 0–10 -> буква. Порог D ниже 5, C 5–6,5, B 6,5–8, A от 8. */
function rating_grade(float $score): string
{
    if ($score >= 8.0) return 'A';
    if ($score >= 6.5) return 'B';
    if ($score >= 5.0) return 'C';
    return 'D';
}

/** Книга оценок из ratings.php (читается один раз за запрос). */
function rating_marks(): array
{
    static $book = null;
    if ($book === null) {
        $book = require __DIR__ . '/ratings.php';
    }
    return $book;
}

/** Пояснения к оценкам (rating_notes.php): 7 строк на фонд, читаются один раз за запрос. */
function rating_notes(): array
{
    static $book = null;
    if ($book === null) {
        $path = __DIR__ . '/rating_notes.php';
        $book = is_file($path) ? require $path : [];
    }
    return $book;
}

/**
 * Одна правда: названия бумаг в отчёте ВТБ -> коды публичной книги
 * (market_ratings.php / market_notes.php, страница «Фонды» и action=market_ratings).
 * Если бумаги в публичной книге нет, rating_book() берёт ручную ratings.php.
 */
const RATING_MARKET_MAP = [
    'ПАРУС-ЛОГ' => 'RU000A105328',
    'ПАРУС-КРАС' => 'RU000A108UH0',
    'ПАРУС-НОРД' => 'RU000A104KU3',
    'ПАРУС-СБЛ' => 'RU000A104172',
    'ПАРУС-Двинцев' => 'RU000A1068X9',
    'ПАРУС-ОЗН' => 'RU000A1022Z1',
    'ОЗН Новгород' => 'RU000A10BBS6',
    'Рентал ПРО' => 'RU000A108157',
    'ПАРУС-ЗОЛЯ' => 'RU000A10CFM8',
    'Парус Триумф' => 'RU000A108BZ2',
    'Место встречи' => 'RU000A10EVE8',
    'Рентный доход ПРО (РД ПРО)' => 'RU000A103B62',
    'ЗПИФ рентный «Атриум»' => 'RU000A0JRHC0',
    'ЗПИФ недвижимости «Дом.рф»' => 'RU000A0JXP78',
];

/**
 * Оценки и пояснения бумаги: [marks, notes, closed].
 * Публичная книга — основной источник, ручная ratings.php — резерв для бумаг,
 * которых в ней нет (сейчас таких нет).
 */
function rating_book(string $name): array
{
    static $market = null, $marketNotes = null;
    if ($market === null) {
        $p = __DIR__ . '/market_ratings.php';
        $market = is_file($p) ? require $p : [];
        $p = __DIR__ . '/market_notes.php';
        $marketNotes = is_file($p) ? require $p : [];
    }
    $id = RATING_MARKET_MAP[$name] ?? null;
    if ($id !== null && isset($market[$id]) && is_array($market[$id])
        && count($market[$id]) === count(RATING_WEIGHTS)) {
        return [$market[$id], $marketNotes[$id] ?? null, strpos($id, 'cl-') === 0];
    }
    $marks = rating_marks()[$name] ?? null;
    if (!is_array($marks) || count($marks) !== count(RATING_WEIGHTS)) {
        return [null, null, false];
    }
    return [$marks, rating_notes()[$name] ?? null, false];
}

/** Балл и буква для бумаги: [score, grade] или [null, null], если бумага не оценена. */
function rating_of(string $name): array
{
    [$marks, , $closed] = rating_book($name);
    if ($marks === null) {
        return [null, null];
    }
    // Считаем той же функцией, что и скринер (market_data.php), чтобы балл, буква
    // и правило «A только при 7 из 7» совпадали до сотых.
    if (!function_exists('market_score')) {
        require_once __DIR__ . '/market_data.php';
    }
    [$score, $grade] = market_score($marks, $closed);
    return [$score, $grade];
}


function build_page_data(?string $selectedAccount = null): array
{
    $pdo = db();

$allReports = $pdo->query('SELECT * FROM reports ORDER BY report_date DESC')->fetchAll();
$accounts = array_values(array_unique(array_map(fn($r) => $r['account_number'], $allReports)));
sort($accounts);

// $selectedAccount приходит параметром
if ($selectedAccount === null || !in_array($selectedAccount, $accounts, true)) {
    $preferred = array_filter($accounts, fn($a) => mb_stripos($a, 'всем') !== false);
    $selectedAccount = $preferred ? reset($preferred) : ($accounts[0] ?? null);
}

$reports = array_values(array_filter($allReports, fn($r) => $r['account_number'] === $selectedAccount));
usort($reports, fn($a, $b) => $a['report_date'] <=> $b['report_date']);
$latestReport = end($reports) ?: null;

$ruMonths = ['01' => 'Янв', '02' => 'Фев', '03' => 'Мар', '04' => 'Апр', '05' => 'Май', '06' => 'Июн',
             '07' => 'Июл', '08' => 'Авг', '09' => 'Сен', '10' => 'Окт', '11' => 'Ноя', '12' => 'Дек'];

// Ежемесячный денежный поток по всем счетам сразу (без сводного "по всем счетам", чтобы не задваивать)
$individualAccounts = array_values(array_filter($accounts, fn($a) => mb_stripos($a, 'всем') === false));
$latestReportIdByAccount = [];
$latestDateByAccount = [];
foreach ($individualAccounts as $acc) {
    $accReports = array_values(array_filter($allReports, fn($r) => $r['account_number'] === $acc));
    usort($accReports, fn($a, $b) => $b['report_date'] <=> $a['report_date']);
    if ($accReports) {
        $latestReportIdByAccount[$acc] = $accReports[0]['id'];
        $latestDateByAccount[$acc] = $accReports[0]['report_date'];
    }
}
$accountMonthly = [];
if ($latestReportIdByAccount) {
    $ids = array_values($latestReportIdByAccount);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT report_id, DATE_FORMAT(payment_date, '%Y-%m') ym, SUM(amount_rub) total
         FROM dividends WHERE report_id IN ($placeholders) GROUP BY report_id, ym"
    );
    $stmt->execute($ids);
    $reportIdToAccount = array_flip($latestReportIdByAccount);
    foreach ($stmt->fetchAll() as $row) {
        $acc = $reportIdToAccount[$row['report_id']];
        $accountMonthly[$row['ym']][$acc] = (float)$row['total'];
    }
}
ksort($accountMonthly);
$accountFlowSeries = [];
foreach ($accountMonthly as $ym => $vals) {
    [$y, $m] = explode('-', $ym);
    $row = ['month' => $ruMonths[$m] . ' ' . substr($y, 2)];
    foreach ($individualAccounts as $acc) {
        $row[$acc] = $vals[$acc] ?? 0;
    }
    $accountFlowSeries[] = $row;
}
$accountColors = [];
$palette = ['#2a78d6', '#eb6834', '#1baf7a', '#4a3aa7', '#c9962f', '#d03b3b', '#0e9aa7', '#8e44ad'];
foreach ($individualAccounts as $i => $acc) {
    $accountColors[$acc] = $palette[$i % count($palette)];
}

$holdings = [];
$categoryAlloc = [];
$sectorAlloc = [];
$fees = null;
$divTotals = ['dividend' => 0, 'coupon' => 0];
$isAggregate = $selectedAccount !== null && mb_stripos($selectedAccount, 'всем') !== false;
$displayReportDate = $latestReport['report_date'] ?? null;
$totalValue = $latestReport ? (float)$latestReport['total_value'] : null;
$totalProfit = $latestReport ? (float)$latestReport['total_profit'] : null;
$totalProfitPct = $latestReport ? (float)$latestReport['total_profit_pct'] / 100 : null;

if ($latestReport && !$isAggregate) {
    $reportId = $latestReport['id'];

    $stmt = $pdo->prepare("SELECT * FROM holdings WHERE report_id = ? AND confidence = 'high' ORDER BY current_value DESC");
    $stmt->execute([$reportId]);
    $holdings = $stmt->fetchAll();

    $stmt = $pdo->prepare('SELECT * FROM category_totals WHERE report_id = ?');
    $stmt->execute([$reportId]);
    $cats = $stmt->fetchAll();
    $catSum = array_sum(array_map(fn($c) => max(0, (float)$c['total_value']), $cats));
    foreach ($cats as $c) {
        $v = max(0, (float)$c['total_value']);
        $categoryAlloc[] = [
            'name' => $c['category'] ?: 'Прочее',
            'value' => $v,
            'pct' => $catSum > 0 ? $v / $catSum : 0,
        ];
    }

    $sectorSums = [];
    $sectorTotal = 0;
    foreach ($holdings as $h) {
        if ($h['current_value'] === null) continue;
        $sector = $h['industry'] ?: 'Прочее';
        $sectorSums[$sector] = ($sectorSums[$sector] ?? 0) + (float)$h['current_value'];
        $sectorTotal += (float)$h['current_value'];
    }
    arsort($sectorSums);
    foreach ($sectorSums as $name => $v) {
        $sectorAlloc[] = ['name' => $name, 'pct' => $sectorTotal > 0 ? $v / $sectorTotal : 0];
    }

    $stmt = $pdo->prepare('SELECT * FROM fees WHERE report_id = ?');
    $stmt->execute([$reportId]);
    $fees = $stmt->fetch() ?: null;

}

if ($isAggregate && $latestReportIdByAccount) {
    $aggReportIds = array_values($latestReportIdByAccount);
    $aggReportIdSet = array_fill_keys($aggReportIds, true);
    $totalValue = 0.0;
    $totalProfit = 0.0;
    $displayReportDate = null;
    foreach ($allReports as $report) {
        if (!isset($aggReportIdSet[$report['id']])) continue;
        $totalValue += (float)$report['total_value'];
        $totalProfit += (float)$report['total_profit'];
        if ($displayReportDate === null || $report['report_date'] > $displayReportDate) {
            $displayReportDate = $report['report_date'];
        }
    }
    $totalProfitPct = $totalValue != 0 ? $totalProfit / $totalValue : null;

    $placeholders = implode(',', array_fill(0, count($aggReportIds), '?'));
    $stmt = $pdo->prepare("SELECT * FROM holdings WHERE report_id IN ($placeholders) AND confidence = 'high' ORDER BY current_value DESC");
    $stmt->execute($aggReportIds);
    $holdingsByName = [];
    foreach ($stmt->fetchAll() as $h) {
        $name = $h['name'];
        if (!isset($holdingsByName[$name])) {
            $holdingsByName[$name] = $h;
            $holdingsByName[$name]['quantity'] = null;
            $holdingsByName[$name]['current_value'] = 0.0;
            $holdingsByName[$name]['profit'] = 0.0;
            $holdingsByName[$name]['value_change_abs'] = 0.0;
            $holdingsByName[$name]['avg_weighted_sum'] = 0.0;
            $holdingsByName[$name]['avg_weighted_qty'] = 0.0;
        }
        $group =& $holdingsByName[$name];
        if ($h['quantity'] !== null) {
            $group['quantity'] = ($group['quantity'] ?? 0.0) + (float)$h['quantity'];
            if ($h['avg_price'] !== null && (float)$h['quantity'] > 0) {
                $group['avg_weighted_sum'] += (float)$h['avg_price'] * (float)$h['quantity'];
                $group['avg_weighted_qty'] += (float)$h['quantity'];
            }
        }
        $group['current_value'] += (float)$h['current_value'];
        $group['profit'] += (float)$h['profit'];
        $group['value_change_abs'] += (float)$h['value_change_abs'];
        if ($group['current_price'] === null && $h['current_price'] !== null) $group['current_price'] = $h['current_price'];
        if ($group['avg_price'] === null && $h['avg_price'] !== null) $group['avg_price'] = $h['avg_price'];
        unset($group);
    }
    foreach ($holdingsByName as &$h) {
        $qty = $h['quantity'];
        $h['current_price'] = $qty !== null && $qty > 0 ? $h['current_value'] / $qty
            : ($h['current_price'] !== null ? (float)$h['current_price'] : null);
        $h['avg_price'] = $h['avg_weighted_qty'] > 0 ? $h['avg_weighted_sum'] / $h['avg_weighted_qty']
            : ($h['avg_price'] !== null ? (float)$h['avg_price'] : null);
        $h['value_change_pct'] = $h['current_price'] !== null && $h['avg_price'] !== null && $h['avg_price'] > 0
            ? ($h['current_price'] / $h['avg_price'] - 1) * 100 : null;
        $h['profit_pct'] = $h['avg_price'] !== null && $h['avg_price'] > 0 && $qty !== null && $qty > 0
            ? $h['profit'] / ($h['avg_price'] * $qty) * 100 : null;
        $h['share_pct'] = $totalValue != 0 ? $h['current_value'] / $totalValue * 100 : null;
        unset($h['avg_weighted_sum'], $h['avg_weighted_qty']);
    }
    unset($h);
    $holdings = array_values($holdingsByName);
    usort($holdings, fn($a, $b) => $b['current_value'] <=> $a['current_value']);

    $categorySums = [];
    $sectorSums = [];
    $holdingsTotal = 0.0;
    foreach ($holdings as $h) {
        $value = (float)$h['current_value'];
        $category = $h['category'] ?: 'Прочее';
        $sector = $h['industry'] ?: 'Прочее';
        $categorySums[$category] = ($categorySums[$category] ?? 0.0) + $value;
        $sectorSums[$sector] = ($sectorSums[$sector] ?? 0.0) + $value;
        $holdingsTotal += $value;
    }
    arsort($categorySums);
    foreach ($categorySums as $name => $value) {
        $categoryAlloc[] = ['name' => $name, 'value' => $value, 'pct' => $holdingsTotal > 0 ? $value / $holdingsTotal : 0];
    }
    arsort($sectorSums);
    foreach ($sectorSums as $name => $value) {
        $sectorAlloc[] = ['name' => $name, 'pct' => $holdingsTotal > 0 ? $value / $holdingsTotal : 0];
    }

    $stmt = $pdo->prepare("SELECT SUM(brokerage_fee) brokerage_fee, SUM(exchange_fee) exchange_fee,
        SUM(margin_fee) margin_fee, SUM(other_fee) other_fee, SUM(taxes) taxes, SUM(total) total
        FROM fees WHERE report_id IN ($placeholders)");
    $stmt->execute($aggReportIds);
    $fees = $stmt->fetch() ?: null;
}

// Выплаты для сводного счёта: если по всем отдельным счетам есть отчёты свежее сводного — берём их.
$divReportIds = $latestReport ? [$latestReport['id']] : [];
if ($isAggregate && $individualAccounts && count($latestDateByAccount) === count($individualAccounts)
    && (!$latestReport || min($latestDateByAccount) > $latestReport['report_date'])) {
    $divReportIds = array_values($latestReportIdByAccount);
}

$recentDividends = [];
if ($divReportIds) {
    $placeholders = implode(',', array_fill(0, count($divReportIds), '?'));
    $stmt = $pdo->prepare("SELECT kind, SUM(amount_rub) total FROM dividends WHERE report_id IN ($placeholders) GROUP BY kind");
    $stmt->execute($divReportIds);
    foreach ($stmt->fetchAll() as $row) {
        $divTotals[$row['kind']] = (float)$row['total'];
    }
    $stmt = $pdo->prepare("SELECT * FROM dividends WHERE report_id IN ($placeholders) ORDER BY payment_date DESC LIMIT 30");
    $stmt->execute($divReportIds);
    $recentDividends = $stmt->fetchAll();
}

$capital = array_map(fn($r) => ['date' => $r['report_date'], 'value' => (float)$r['total_value']], $reports);

// Для сводного счёта: на даты, где загружены только отчёты по отдельным счетам, точка = сумма
// последних известных значений каждого счёта (если к этой дате известны все счета).
if ($selectedAccount !== null && mb_stripos($selectedAccount, 'всем') !== false && $individualAccounts) {
    $byDate = [];
    foreach ($capital as $c) $byDate[$c['date']] = $c['value'];
    $individualReports = array_values(array_filter($allReports, fn($r) => in_array($r['account_number'], $individualAccounts, true)));
    usort($individualReports, fn($a, $b) => $a['report_date'] <=> $b['report_date']);
    $lastByAccount = [];
    foreach ($individualReports as $i => $r) {
        $lastByAccount[$r['account_number']] = (float)$r['total_value'];
        $nextDate = $individualReports[$i + 1]['report_date'] ?? null;
        if ($nextDate === $r['report_date']) continue;
        if (isset($byDate[$r['report_date']]) || count($lastByAccount) < count($individualAccounts)) continue;
        $byDate[$r['report_date']] = array_sum($lastByAccount);
    }
    ksort($byDate);
    $capital = [];
    foreach ($byDate as $d => $v) $capital[] = ['date' => $d, 'value' => $v];
}

$categoryColors = [
    'Акции' => '#2a78d6', 'Фонды' => '#eb6834', 'Облигации' => '#1baf7a',
    'Еврооблигации' => '#4a3aa7', 'ПАИ' => '#c9962f', 'Денежные средства' => '#898781', 'Прочее' => '#898781',
];

// Текущая доходность выплат: выплаты за 12 мес на бумагу (из справок дайджеста) к цене из отчёта.
$digestNotes = require APP_ROOT . '/includes/digest_notes.php';
$yieldGroups = ['Акции' => 'stocks', 'Облигации' => 'bonds', 'Еврооблигации' => 'bonds'];
$freqPerYear = ['ежемесячно' => 12, 'ежеквартально' => 4, 'раз в полгода' => 2, 'дважды в год' => 2, 'раз в год' => 1, 'ежегодно' => 1];
function payout_yield(array $h, array $notes, array $groups, array $freqs): array
{
    $m = $notes[$groups[$h['category']] ?? 'funds'][$h['name']]['metrics'] ?? null;
    $price = $h['current_price'] !== null ? (float)$h['current_price'] : 0;
    $avg = $h['avg_price'] !== null ? (float)$h['avg_price'] : 0;
    if (!$m || $price <= 0) return [null, null, false];
    $group = $groups[$h['category']] ?? 'funds';
    if ($group === 'bonds') {
        if (empty($m['coupon_pct'])) return [null, null, false];
        $cur = !empty($m['price_pct']) ? $m['coupon_pct'] / $m['price_pct'] : $m['coupon_pct'] / 100;
        return [$cur, $avg > 0 ? $m['coupon_pct'] / 100 * $price / $avg : null, false];
    }
    $annual = $group === 'stocks' ? ($m['dividends_12m'] ?? null) : ($m['payout_12m'] ?? null);
    $estimated = false;
    if ($annual === null && !empty($m['last_payout'])) {
        $f = mb_strtolower($m['payout_frequency'] ?? '');
        foreach ($freqs as $word => $n) {
            if (mb_strpos($f, $word) !== false) { $annual = $m['last_payout'] * $n; $estimated = true; break; }
        }
    }
    if ($annual === null) return [null, null, false];
    return [$annual / $price, $avg > 0 ? $annual / $avg : null, $estimated];
}

$qtySeries = [];
$qtyByCat = [];
$qtyTotal = ['qty' => null, 'delta' => null, 'prevDate' => null, 'positions' => 0];
$qtyByDate = [];
$aggregateQtyByName = [];
$prevQtyByName = [];
if ($isAggregate && $individualAccounts) {
    $individualReports = array_values(array_filter($allReports, fn($r) => in_array($r['account_number'], $individualAccounts, true)));
    usort($individualReports, fn($a, $b) => ($a['report_date'] <=> $b['report_date']) ?: ($a['id'] <=> $b['id']));
    $reportIds = array_column($individualReports, 'id');
    $qtyByReport = [];
    foreach ($reportIds as $id) {
        $qtyByReport[$id] = ['total' => 0.0, 'byCat' => [], 'positions' => 0, 'catPositions' => [], 'byName' => []];
    }
    if ($reportIds) {
        $placeholders = implode(',', array_fill(0, count($reportIds), '?'));
        $stmt = $pdo->prepare("SELECT report_id, name, category, quantity FROM holdings
            WHERE report_id IN ($placeholders) AND confidence = 'high' AND quantity IS NOT NULL");
        $stmt->execute($reportIds);
        foreach ($stmt->fetchAll() as $row) {
            $snapshot =& $qtyByReport[$row['report_id']];
            $qty = (float)$row['quantity'];
            $cat = $row['category'];
            $snapshot['total'] += $qty;
            $snapshot['byCat'][$cat] = ($snapshot['byCat'][$cat] ?? 0.0) + $qty;
            $snapshot['positions']++;
            $snapshot['catPositions'][$cat] = ($snapshot['catPositions'][$cat] ?? 0) + 1;
            $snapshot['byName'][$row['name']] = ($snapshot['byName'][$row['name']] ?? 0.0) + $qty;
            unset($snapshot);
        }
    }
    $lastReportByAccount = [];
    foreach ($individualReports as $i => $report) {
        $lastReportByAccount[$report['account_number']] = $report;
        if (($individualReports[$i + 1]['report_date'] ?? null) === $report['report_date']) continue;
        if (count($lastReportByAccount) !== count($individualAccounts)) continue;
        $date = $report['report_date'];
        $dateRow = ['date' => $date, 'total' => 0.0, 'byCat' => [], 'positions' => 0, 'catPositions' => []];
        foreach ($lastReportByAccount as $accountReport) {
            $snapshot = $qtyByReport[$accountReport['id']];
            $dateRow['total'] += $snapshot['total'];
            $dateRow['positions'] += $snapshot['positions'];
            foreach ($snapshot['byCat'] as $cat => $qty) {
                $dateRow['byCat'][$cat] = ($dateRow['byCat'][$cat] ?? 0.0) + $qty;
                $dateRow['catPositions'][$cat] = ($dateRow['catPositions'][$cat] ?? 0) + $snapshot['catPositions'][$cat];
            }
        }
        $qtyByDate[$date] = $dateRow;
    }
    foreach ($lastReportByAccount as $acc => $report) {
        foreach ($qtyByReport[$report['id']]['byName'] as $name => $qty) {
            $aggregateQtyByName[$name] = ($aggregateQtyByName[$name] ?? 0.0) + $qty;
        }
        for ($i = count($individualReports) - 1; $i >= 0; $i--) {
            $previous = $individualReports[$i];
            if ($previous['account_number'] !== $acc || $previous['report_date'] >= $report['report_date']) continue;
            foreach ($qtyByReport[$previous['id']]['byName'] as $name => $qty) {
                $prevQtyByName[$name] = ($prevQtyByName[$name] ?? 0.0) + $qty;
            }
            break;
        }
    }
} elseif ($selectedAccount !== null) {
    $stmt = $pdo->prepare("SELECT r.report_date, h.category, COUNT(*) AS positions, SUM(h.quantity) AS qty
        FROM holdings h JOIN reports r ON r.id = h.report_id
        WHERE r.account_number = ? AND h.confidence = 'high' AND h.quantity IS NOT NULL
        GROUP BY r.report_date, h.category
        ORDER BY r.report_date ASC");
    $stmt->execute([$selectedAccount]);
    foreach ($stmt->fetchAll() as $row) {
        $date = $row['report_date'];
        $cat = $row['category'];
        if (!isset($qtyByDate[$date])) {
            $qtyByDate[$date] = ['date' => $date, 'total' => 0.0, 'byCat' => [], 'positions' => 0, 'catPositions' => []];
        }
        $qty = (float)$row['qty'];
        $positions = (int)$row['positions'];
        $qtyByDate[$date]['total'] += $qty;
        $qtyByDate[$date]['byCat'][$cat] = $qty;
        $qtyByDate[$date]['positions'] += $positions;
        $qtyByDate[$date]['catPositions'][$cat] = $positions;
    }
}
foreach ($qtyByDate as $dateRow) {
    $qtySeries[] = ['date' => $dateRow['date'], 'total' => $dateRow['total'], 'byCat' => $dateRow['byCat']];
}
if ($qtyByDate) {
    $dates = array_keys($qtyByDate);
    $last = $qtyByDate[end($dates)];
    $prevDate = count($dates) > 1 ? $dates[count($dates) - 2] : null;
    $prev = $prevDate !== null ? $qtyByDate[$prevDate] : null;
    $qtyTotal = [
        'qty' => $last['total'],
        'delta' => $prev !== null ? $last['total'] - $prev['total'] : null,
        'prevDate' => $prevDate,
        'positions' => $last['positions'],
    ];
    foreach ($last['byCat'] as $cat => $qty) {
        $qtyByCat[] = [
            'name' => $cat,
            'qty' => $qty,
            'delta' => $prev !== null ? $qty - ($prev['byCat'][$cat] ?? 0.0) : null,
            'positions' => $last['catPositions'][$cat],
        ];
    }
    usort($qtyByCat, fn($a, $b) => $b['qty'] <=> $a['qty']);
}

$prevReport = null;
if (!$isAggregate && $latestReport) {
    foreach (array_reverse($reports) as $report) {
        if ($report['report_date'] < $latestReport['report_date']) {
            $prevReport = $report;
            break;
        }
    }
}
if ($prevReport) {
    $stmt = $pdo->prepare("SELECT name, quantity FROM holdings WHERE report_id = ? AND confidence = 'high' AND quantity IS NOT NULL");
    $stmt->execute([$prevReport['id']]);
    foreach ($stmt->fetchAll() as $row) {
        $prevQtyByName[$row['name']] = ($prevQtyByName[$row['name']] ?? 0.0) + (float)$row['quantity'];
    }
}

$tableHoldings = array_map(function ($h) use ($digestNotes, $yieldGroups, $freqPerYear, $prevReport, $prevQtyByName, $isAggregate, $aggregateQtyByName) {
    [$yield, $yieldCost, $yieldEst] = payout_yield($h, $digestNotes, $yieldGroups, $freqPerYear);
    $qty = $isAggregate ? ($h['quantity'] !== null ? ($aggregateQtyByName[$h['name']] ?? (float)$h['quantity']) : null)
        : ($h['quantity'] !== null ? (float)$h['quantity'] : null);
    $qtyPrev = $isAggregate ? ($prevQtyByName[$h['name']] ?? 0.0)
        : ($prevReport !== null && array_key_exists($h['name'], $prevQtyByName) ? $prevQtyByName[$h['name']] : null);
    $change = $h['value_change_pct'] !== null
        ? ($isAggregate ? (float)$h['value_change_pct']
            : ((float)$h['value_change_abs'] < 0 ? -abs((float)$h['value_change_pct']) : (float)$h['value_change_pct'])) / 100
        : null;
    // Поток — только выплаты после НДФЛ; переоценка — отдельным числом, чтобы не смешивать
    // деньги на счёте с бумажным плюсом-минусом. Итого = поток + переоценка, реальная — минус ИПЦ.
    $netIncome = $yield !== null ? $yield * 0.87 : null;
    $netYield = $netIncome !== null ? $netIncome + ($change ?? 0.0) : null;
    $realNet = $netYield !== null ? (1 + $netYield) / (1 + ASSET_IPC) - 1 : null;
    [$ratingMarks, $ratingNotes, $ratingClosed] = rating_book($h['name']);
    [$ratingScore, $ratingGrade] = rating_of($h['name']);

    return [
    'yield' => $yield,
    'yield_cost' => $yieldCost,
    'yield_est' => $yieldEst,
    'rating_score' => $ratingScore,
    'rating_grade' => $ratingGrade,
    'rating_marks' => $ratingMarks,
    'rating_notes' => $ratingNotes,
    'net_income' => $netIncome,
    'revaluation' => $change,
    'net_yield' => $netYield,
    'real_net' => $realNet,
    'name' => $h['name'],
    'category' => $h['category'] ?: '—',
    'qty' => $qty,
    'qty_prev' => $qtyPrev,
    'qty_delta' => $qty !== null && $qtyPrev !== null ? $qty - $qtyPrev : null,
    'price' => $h['current_price'] !== null ? (float)$h['current_price'] : null,
    'avg_price' => $h['avg_price'] !== null ? (float)$h['avg_price'] : null,
    'change_pct' => $change,
    'value' => $h['current_value'] !== null ? (float)$h['current_value'] : null,
    'share_pct' => $h['share_pct'] !== null ? (float)$h['share_pct'] / 100 : null,
    ];
}, $holdings);

$pageData = [
    'account' => $selectedAccount,
    'reportDate' => $displayReportDate,
    'totalValue' => $totalValue,
    'totalProfit' => $totalProfit,
    'totalProfitPct' => $totalProfitPct,
    'capital' => $capital,
    'qtySeries' => $qtySeries,
    'qtyByCat' => $qtyByCat,
    'qtyTotal' => $qtyTotal,
    'categoryAlloc' => $categoryAlloc,
    'sectorAlloc' => $sectorAlloc,
    'accountFlowSeries' => $accountFlowSeries,
    'accountList' => $individualAccounts,
    'accountColors' => $accountColors,
    'dividendsYtd' => $divTotals['dividend'] + $divTotals['coupon'],
    'feesTotal' => $fees ? (float)$fees['total'] : null,
    'holdings' => $tableHoldings,
    'categoryColors' => $categoryColors,
    'ipc' => ASSET_IPC,
    'ipcAsOf' => ASSET_IPC_ASOF,
    'ratingCriteria' => array_map(
        fn($name, $w) => ['name' => $name, 'weight' => $w],
        RATING_CRITERIA,
        RATING_WEIGHTS
    ),
];

    // Шаблону index.php нужны не только данные графиков, но и сырые списки.
    return [
        'data' => $pageData,
        'allReports' => $allReports,
        'accounts' => $accounts,
        'selectedAccount' => $selectedAccount,
        'recentDividends' => $recentDividends,
    ];
}

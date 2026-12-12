<?php
/**
 * Данные страницы «Акции» (stocks.php) и API action=stock_ratings.
 *
 * Источники:
 *   - includes/stock_universe.php — справочник 128 ликвидных бумаг TQBR;
 *   - includes/stock_ratings.php — книга оценок (7 критериев, пояснения, ручной слой);
 *   - MOEX ISS TQBR — цена и оборот дня, кэш на сутки в includes/cache/stocks.json;
 *   - портфель владельца — через page_data.php (категория «Акции»), с запасным
 *     снимком на случай недоступности БД.
 *
 * Сетевых запросов на показ страницы нет: ISS дёргается только при истёкшем кэше
 * или по ?refresh=1.
 */

const STOCK_WEIGHTS = [0.20, 0.15, 0.05, 0.20, 0.15, 0.10, 0.15, 0.10];
/** Качество бизнеса: C2 (15) + C3 (5) + C4 (20) + C6 (10) + C7 (15) + C8 (10) = 75 → 100. */
const STOCK_QUALITY_WEIGHTS = ['c2' => 15, 'c3' => 5, 'c4' => 20, 'c6' => 10, 'c7' => 15, 'c8' => 10];
/** Цена и поток: C1 (20) + C5 (15) = 35 → 100. */
const STOCK_PRICE_WEIGHTS = ['c1' => 20, 'c5' => 15];
const STOCK_CRITERIA = [
    'Доходность потока',
    'Защита от инфляции',
    'Рост прибыли на акцию',
    'Качество эмитента',
    'Оценка и ликвидность',
    'Прозрачность и КУ',
    'Риски',
    'Отдача акционерам',
];
const STOCK_BOOK_ASOF = '2026-12-10';
const STOCK_CACHE_TTL = 86400;
const STOCK_ISS_TQBR = 'https://iss.moex.com/iss/engines/stock/markets/shares/boards/TQBR/securities.json?iss.meta=off&iss.only=securities,marketdata';

/** Запасной снимок портфеля (отчёт 07.11.2026) — только если БД недоступна. */
const STOCK_PORTFOLIO_FALLBACK = [
    'PHOR' => 656586.0, 'MDMG' => 651700.8, 'SBERP' => 592065.0, 'ZAYM' => 488994.0,
    'SIBN' => 488724.5, 'MTSS' => 449694.0, 'ROSN' => 343114.2, 'PLZL' => 309114.4,
    'BELU' => 283424.0, 'RAGR' => 204719.6, 'UGLD' => 198172.8, 'ALRS' => 190947.4,
    'TRNFP' => 189072.0, 'LKOH' => 188340.5, 'TATNP' => 159248.0, 'NVTK' => 156728.0,
    'FLOT' => 143718.0, 'MOEX' => 142401.6, 'GCHE' => 139680.0, 'SNGSP' => 130385.6,
    'DOMRF' => 123366.0, 'BANEP' => 98084.0, 'GMKN' => 92256.2, 'GAZP' => 13694.4,
];

const STOCK_PORTFOLIO_NAMES = [
    'Фосагро' => 'PHOR', 'Мать и Дитя' => 'MDMG', 'Сбербанк ап' => 'SBERP',
    'Займер' => 'ZAYM', 'Газпром нефть' => 'SIBN', 'МТС' => 'MTSS',
    'Роснефть' => 'ROSN', 'Полюс' => 'PLZL', 'НоваБев' => 'BELU', 'Русагро' => 'RAGR',
    'Южуралзолото' => 'UGLD', 'Алроса' => 'ALRS', 'Транснефть ап' => 'TRNFP',
    'Лукойл' => 'LKOH', 'Татнефть ап' => 'TATNP', 'Новатэк' => 'NVTK',
    'Совкомфлот' => 'FLOT', 'Московская биржа' => 'MOEX', 'Черкизово' => 'GCHE',
    'Сургутнефтегаз ап' => 'SNGSP', 'ДОМ.РФ' => 'DOMRF', 'Башнефть ап' => 'BANEP',
    'Норникель' => 'GMKN', 'Газпром' => 'GAZP', 'Интер РАО ЕЭС' => 'IRAO',
    'ОГК-2' => 'OGKB', 'НОВАТЭК-ао' => 'NVTK', 'Россети Ленэнерго ап' => 'LSNGP',
    'Россети Московский регион' => 'MSRS',
];

function stock_cache_file(): string
{
    return __DIR__ . '/cache/stocks.json';
}

/** GET JSON с таймаутом; на shared-хостинге сертификат может не проверяться. */
function stock_http_json(string $url, int $timeout = 15): ?array
{
    $try = function (bool $verify) use ($url, $timeout): ?string {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                CURLOPT_USERAGENT => 'finance.mishin-group.ru stocks page',
            ]);
            $raw = curl_exec($ch);
            curl_close($ch);
            return is_string($raw) ? $raw : null;
        }
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => 'finance.mishin-group.ru']]);
        $raw = @file_get_contents($url, false, $ctx);
        return is_string($raw) ? $raw : null;
    };
    foreach ([true, false] as $verify) {
        $raw = $try($verify);
        if ($raw !== null) {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                return $json;
            }
        }
    }
    return null;
}

/** Свежий снимок ISS: цена, оборот дня, число сделок. */
function stock_fetch(): array
{
    $snap = ['prices' => [], 'ok' => false];
    $tq = stock_http_json(STOCK_ISS_TQBR);
    if ($tq && isset($tq['securities']['columns'], $tq['marketdata']['columns'])) {
        $sc = $tq['securities']['columns'];
        $md = $tq['marketdata']['columns'];
        $iSec = array_search('SECID', $sc, true);
        $iPrev = array_search('PREVPRICE', $sc, true);
        $iLast = array_search('LAST', $md, true);
        $iMkt = array_search('MARKETPRICE', $md, true);
        $iVal = array_search('VALTODAY', $md, true);
        $iNum = array_search('NUMTRADES', $md, true);
        $bySec = [];
        foreach ($tq['marketdata']['data'] as $row) {
            if ($iSec !== false && isset($row[$iSec])) {
                $bySec[(string)$row[$iSec]] = $row;
            }
        }
        foreach ($tq['securities']['data'] as $row) {
            $sec = (string)($row[$iSec] ?? '');
            if ($sec === '') {
                continue;
            }
            $m = $bySec[$sec] ?? [];
            $last = $iLast !== false ? ($m[$iLast] ?? null) : null;
            if ($last === null && $iMkt !== false) {
                $last = $m[$iMkt] ?? null;
            }
            if ($last === null) {
                $last = $row[$iPrev] ?? null;
            }
            $snap['prices'][$sec] = [
                'last' => $last !== null ? (float)$last : null,
                'valtoday' => $iVal !== false && isset($m[$iVal]) ? (float)$m[$iVal] : null,
                'trades' => $iNum !== false && isset($m[$iNum]) ? (int)$m[$iNum] : null,
            ];
        }
        $snap['ok'] = count($snap['prices']) > 0;
    }
    $snap['fetched_at'] = date('Y-m-d H:i:s');
    return $snap;
}

/** Снимок с кэшем на сутки. */
function stock_snapshot(bool $force = false): array
{
    $file = stock_cache_file();
    $cached = null;
    if (is_file($file)) {
        $raw = @file_get_contents($file);
        $json = $raw ? json_decode($raw, true) : null;
        if (is_array($json) && isset($json['prices'])) {
            $cached = $json;
        }
    }
    $fresh = $cached !== null && (time() - (int)($cached['fetched_ts'] ?? 0)) < STOCK_CACHE_TTL;
    if (!$force && $fresh) {
        $cached['from_cache'] = true;
        $cached['stale'] = false;
        return $cached;
    }

    $snap = stock_fetch();
    if ($snap['ok']) {
        $snap['fetched_ts'] = time();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            @file_put_contents($file, json_encode($snap, JSON_UNESCAPED_UNICODE), LOCK_EX);
        }
        $snap['from_cache'] = false;
        $snap['stale'] = false;
        return $snap;
    }
    if ($cached !== null) {
        $cached['from_cache'] = true;
        $cached['stale'] = true;
        $cached['error'] = 'ISS недоступен, отдан кэш от ' . ($cached['fetched_at'] ?? '—');
        return $cached;
    }
    $snap['fetched_ts'] = 0;
    $snap['from_cache'] = false;
    $snap['stale'] = true;
    $snap['error'] = 'ISS недоступен, кэша нет — цены не показаны';
    return $snap;
}

/** Портфель владельца: тикер => стоимость. Основной путь — page_data, запасной — снимок. */
function stock_portfolio(): array
{
    static $port = null;
    if ($port !== null) {
        return $port;
    }
    $port = [];
    try {
        $pd = __DIR__ . '/page_data.php';
        if (is_file($pd)) {
            require_once $pd;
            if (function_exists('build_page_data')) {
                $ctx = build_page_data(null);
                foreach (($ctx['data']['holdings'] ?? []) as $h) {
                    if (($h['category'] ?? '') !== 'Акции') {
                        continue;
                    }
                    $qty = $h['qty'] ?? null;
                    if ($qty === null || (float)$qty <= 0) {
                        continue;
                    }
                    $name = (string)($h['name'] ?? '');
                    $t = STOCK_PORTFOLIO_NAMES[$name] ?? null;
                    if ($t) {
                        $port[$t] = (float)($h['value'] ?? 0);
                    }
                }
            }
        }
    } catch (Throwable $e) {
        $port = [];
    }
    if (!$port) {
        foreach (STOCK_PORTFOLIO_FALLBACK as $t => $v) {
            $port[$t] = $v;
        }
        $port['__fallback'] = 0;
    }
    return $port;
}

function stock_num(?float $n, int $dec = 2): string
{
    if ($n === null) {
        return '—';
    }
    return number_format($n, $dec, ',', ' ');
}

function stock_cap(?float $n): ?float
{
    return $n;
}

function stock_grade_rank(?string $g): int
{
    return ['A' => 0, 'B' => 1, 'C' => 2, 'D' => 3][$g] ?? 4;
}

/**
 * Полный набор строк для страницы и API.
 */
function stock_rows(bool $force = false): array
{
    $uni = require __DIR__ . '/stock_universe.php';
    $book = require __DIR__ . '/stock_ratings.php';
    $meta = $book['__meta'] ?? [];
    unset($book['__meta']);
    $snap = stock_snapshot($force);
    $port = stock_portfolio();
    $fallbackPortfolio = isset($port['__fallback']);
    unset($port['__fallback']);

    $criteria = [];
    foreach (STOCK_CRITERIA as $i => $name) {
        $criteria[] = ['name' => $name, 'weight' => STOCK_WEIGHTS[$i]];
    }

    $rows = [];
    $byGrade = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
    foreach ($uni as $t => $u) {
        $b = $book[$t] ?? null;
        if (!$b) {
            continue;
        }
        $price = $snap['prices'][$t]['last'] ?? null;
        if ($price === null || $price <= 0) {
            $price = $u['price_ref'] ?? null;
        }
        $dps = $u['dps_ltm'] ?? null;
        $flag = $b['data_flag'] ?? null;          // цена/дивиденд/прибыль не согласуются
        $dy = (!$flag && $dps !== null && $price) ? $dps * 0.87 / $price : null;
        $per = $b['per_share'] ?? [];
        $eps = $per['eps'] ?? ($u['eps_ltm'] ?? null);
        $pe = (!$flag && $eps !== null && $eps > 0 && $price) ? $price / $eps : ($flag ? null : ($u['pe_ref'] ?? null));
        $bvps = $per['bvps'] ?? ($u['bvps'] ?? null);
        $pb = ($bvps !== null && $bvps > 0 && $price) ? $price / $bvps : ($u['pb_ref'] ?? null);
        $cap = ($u['issuesize'] && $price) ? $price * $u['issuesize'] : null;
        $turn = $u['turnover'] ?? null;
        $inPort = isset($port[$t]);
        $row = [
            'ticker' => $t,
            'name' => $u['name'],
            'isin' => $u['isin'],
            'type' => $u['type'],
            'sector' => $u['sector'],
            'list' => $u['list'],
            'price' => $price,
            'valtoday' => $snap['prices'][$t]['valtoday'] ?? null,
            'trades' => $snap['prices'][$t]['trades'] ?? null,
            'turnover' => $turn,
            'sessions' => $u['sessions'] ?? null,
            'cap' => $cap,
            'dps_ltm' => $dps,
            'div_yield' => $dy,
            'pe' => $pe,
            'data_flag' => $flag,
            'pb' => $pb,
            'eps' => $eps,
            'bvps' => $bvps,
            'ev_ebitda' => $per['ev_ebitda'] ?? null,
            'ey' => $per['ey'] ?? null,
            'spread' => $per['spread'] ?? null,
            'd_sec' => $per['d_sec'] ?? null,
            'd_own' => $per['d_own'] ?? null,
            'dilution' => !empty($b['dilution']),
            'c5_capped' => $per['c5_capped'] ?? null,
            'chronic' => !empty($per['chronic']),
            'dilution_class' => $per['dilution_class'] ?? null,
            'shares_rate' => $per['shares_rate'] ?? null,
            'key_rate_date' => $per['key_rate_date'] ?? null,
            'shares_cagr' => $per['shares_cagr'] ?? null,
            'shares_pct10' => $per['shares_pct10'] ?? null,
            'shares_pct5' => $per['shares_pct5'] ?? null,
            'shares_years' => $per['shares_years'] ?? null,
            'shares_cagr5' => $per['shares_cagr5'] ?? null,
            'shares_status' => $per['shares_status'] ?? null,
            'shares_verified' => !empty($per['shares_verified']),
            'shares_note' => $per['shares_note'] ?? '',
            'shares_events' => $per['shares_events'] ?? [],
            'shares_planned' => $per['shares_planned'] ?? null,
            'per_share' => $per,
            'debt_ebitda' => $u['debt_ebitda'],
            'is_bank' => $u['is_bank'],
            'div_years' => $u['div_years'],
            'years_n' => $u['years_n'],
            'grade' => $b['grade'],
            'what' => $b['what'] ?? '',
            'what_src' => $b['what_src'] ?? '',
            'grade_composite' => $b['grade_composite'] ?? null,
            'score' => $b['score'],
            'score_quality' => $b['score_quality'] ?? null,
            'price_score' => $b['price_score'] ?? null,
            'price_label' => $b['price_label'] ?? null,
            'score_raw' => $b['score_raw'] ?? null,
            'durability' => $b['durability'] ?? null,
            'durability_note' => $b['durability_note'] ?? '',
            'durability_class' => $b['durability_class'] ?? null,
            'stability' => $b['stability'] ?? null,
            'stability_note' => (string)($b['stability_note'] ?? ''),
            'stability_signals' => $b['stability_signals'] ?? null,
            'book_n' => $b['book_n'],
            'book_pct' => $b['book_pct'],
            'marks' => $b['marks'],
            'marks_norm' => $b['marks_norm'] ?? null,
            'marks_eff' => (!empty($b['normalized']) && !empty($b['marks_norm'])) ? $b['marks_norm'] : $b['marks'],
            'notes' => $b['notes'],
            'normalized' => $b['normalized'] ?? false,
            'normalized_note' => $b['normalized_note'] ?? '',
            'score_cur' => $b['score_cur'] ?? null,
            'grade_cur' => $b['grade_cur'] ?? null,
            'grade_note' => $b['grade_note'] ?? '',
            'mult30' => $b['mult30'] ?? null,
            'mult30_note' => $b['mult30_note'] ?? '',
            'mult30_basis' => $b['mult30_basis'] ?? null,
            'manual' => $b['manual'],
            'flags' => $b['flags'] ?? [],
            'in_portfolio' => $inPort,
            'portfolio_value' => $inPort ? ($port[$t] ?: null) : null,
            'subsector' => $b['subsector'] ?? null,
            'sector_norm' => $b['sector_norm'] ?? null,
            'subsector_norm' => $b['subsector_norm'] ?? null,
            'effective_norm' => $b['effective_norm'] ?? null,
            'c4_info' => $b['c4_info'] ?? null,
        ];
        if (isset($byGrade[$row['grade']])) {
            $byGrade[$row['grade']]++;
        }
        $rows[] = $row;
    }

    usort($rows, function ($a, $b) {
        $ga = stock_grade_rank($a['grade']);
        $gb = stock_grade_rank($b['grade']);
        if ($ga !== $gb) {
            return $ga <=> $gb;
        }
        $qa = $a['score_quality'] ?? null;
        $qb = $b['score_quality'] ?? null;
        if ($qa !== $qb) {
            return ($qb ?? 0) <=> ($qa ?? 0);
        }
        return ($b['turnover'] ?? 0) <=> ($a['turnover'] ?? 0);
    });

    $sectors = [];
    foreach ($rows as $r) {
        $sectors[$r['sector']] = ($sectors[$r['sector']] ?? 0) + 1;
    }
    arsort($sectors);

    $byPrice = [];
    foreach ($rows as $r) {
        if ($r['price_label'] !== null) {
            $byPrice[$r['price_label']] = ($byPrice[$r['price_label']] ?? 0) + 1;
        }
    }
    $sumQ = 0.0;
    $nQ = 0;
    $sumP = 0.0;
    $nP = 0;
    foreach ($rows as $r) {
        if ($r['score_quality'] !== null) {
            $sumQ += (float)$r['score_quality'];
            $nQ++;
        }
        if ($r['price_score'] !== null) {
            $sumP += (float)$r['price_score'];
            $nP++;
        }
    }

    return [
        'updated' => STOCK_BOOK_ASOF,
        'book_asof' => STOCK_BOOK_ASOF,
        'liquidity_window' => '30.09–09.12.2026',
        'snapshot' => [
            'fetched_at' => $snap['fetched_at'] ?? null,
            'from_cache' => $snap['from_cache'] ?? false,
            'stale' => $snap['stale'] ?? false,
            'error' => $snap['error'] ?? null,
            'quotes_ok' => $snap['ok'] ?? false,
            'portfolio_fallback' => $fallbackPortfolio,
        ],
        'criteria' => $criteria,
        'weights' => STOCK_WEIGHTS,
        'quality_weights' => STOCK_QUALITY_WEIGHTS,
        'price_weights' => STOCK_PRICE_WEIGHTS,
        'grade_rule' => $meta['grade_rule'] ?? '',
        'score_split' => $meta['score_split'] ?? null,
        'key_rate' => $meta['key_rate'] ?? null,
        'key_rate_date' => $meta['key_rate_date'] ?? null,
        'key_rate_fetched_at' => $meta['key_rate_fetched_at'] ?? null,
        'key_rate_stale' => !empty($meta['key_rate_stale']),
        'c5_dilution_cap' => $meta['c5_dilution_cap'] ?? null,
        'sector_norms' => $meta['sector_norms'] ?? [],
        'subsector_norms' => $meta['subsector_norms'] ?? [],
        'c4_stats' => $meta['c4_stats'] ?? null,
        'c4_method' => $meta['c4_method'] ?? null,
        'summary' => [
            'total' => count($rows),
            'full_book' => count(array_filter($rows, fn($r) => $r['book_n'] === 7)),
            'partial' => count(array_filter($rows, fn($r) => $r['book_n'] < 7)),
            'in_portfolio' => count(array_filter($rows, fn($r) => $r['in_portfolio'])),
            'normalized' => count(array_filter($rows, fn($r) => !empty($r['normalized']))),
            'with_mult30' => count(array_filter($rows, fn($r) => $r['mult30'] !== null)),
            'bond_profile' => count(array_filter($rows, fn($r) => $r['mult30'] !== null && $r['mult30'] <= 1.5)),
            'by_grade' => $byGrade,
            'by_price' => $byPrice,
            'avg_quality' => $nQ ? round($sumQ / $nQ, 2) : null,
            'avg_price' => $nP ? round($sumP / $nP, 2) : null,
            'sectors' => $sectors,
        ],
        'rows' => $rows,
    ];
}

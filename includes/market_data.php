<?php
/**
 * Рыночные данные для страницы «Фонды» (funds.php) и API action=market_ratings.
 *
 * Источники:
 *   - MOEX ISS, доска TQBR: цена, оборот и число сделок за день;
 *   - MOEX ISS /iss/apps/infogrid/ppif/rates.json: СЧА (NAV) и дата СЧА по ЗПИФ;
 *   - справочник includes/market_universe.php: УК, сегмент, средний оборот 48 сессий,
 *     СЧА на пай (РСП) и снимок по закрытым фондам.
 *
 * Снимок кэшируется на сутки в includes/cache/market.json. Если ISS недоступен,
 * отдаётся прошлый кэш с пометкой stale — страница при этом работает.
 */

const MARKET_CACHE_TTL = 86400;      // сутки
const MARKET_ISS_TQBR = 'https://iss.moex.com/iss/engines/stock/markets/shares/boards/TQBR/securities.json?iss.meta=off&iss.only=securities,marketdata';
const MARKET_ISS_NAV = 'https://iss.moex.com/iss/apps/infogrid/ppif/rates.json?lang=ru&limit=400&sec_type=stock_private_ppif&rates.columns=SECID,ISIN,NAV,NAV_DATE';

/** Путь к файлу кэша (вне веб-корня: portfolio-app/includes/cache). */
function market_cache_file(): string
{
    return __DIR__ . '/cache/market.json';
}

/** GET JSON с таймаутом. Сначала с проверкой сертификата, при сбое — без (shared-хостинг). */
function market_http_json(string $url, int $timeout = 15): ?array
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
                CURLOPT_USERAGENT => 'finance.mishin-group.ru funds page',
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

/** Свежий снимок из ISS. Возвращает массив даже частично заполненным. */
function market_fetch(): array
{
    $snap = ['prices' => [], 'navs' => [], 'ok' => ['quotes' => false, 'nav' => false]];

    $tq = market_http_json(MARKET_ISS_TQBR);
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
        $snap['ok']['quotes'] = count($snap['prices']) > 0;
    }

    $nav = market_http_json(MARKET_ISS_NAV);
    if ($nav && isset($nav['rates']['columns'], $nav['rates']['data'])) {
        $rc = $nav['rates']['columns'];
        $iI = array_search('ISIN', $rc, true);
        $iN = array_search('NAV', $rc, true);
        $iD = array_search('NAV_DATE', $rc, true);
        $iS = array_search('SECID', $rc, true);
        foreach ($nav['rates']['data'] as $row) {
            $isin = $iI !== false ? (string)($row[$iI] ?? '') : '';
            $value = $iN !== false ? ($row[$iN] ?? null) : null;
            if ($isin === '' || $value === null) {
                continue;
            }
            $d = $iD !== false ? (string)($row[$iD] ?? '') : '';
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
                $d = $m[3] . '.' . $m[2] . '.' . $m[1];
            }
            $snap['navs'][$isin] = ['nav' => (float)$value, 'date' => $d, 'secid' => $iS !== false ? (string)($row[$iS] ?? '') : ''];
        }
        $snap['ok']['nav'] = count($snap['navs']) > 0;
    }

    $snap['fetched_at'] = date('Y-m-d H:i:s');
    return $snap;
}

/**
 * Снимок с кэшем на сутки.
 * @param bool $force перезапросить ISS, даже если кэш свежий
 */
function market_snapshot(bool $force = false): array
{
    $file = market_cache_file();
    $cached = null;
    if (is_file($file)) {
        $raw = @file_get_contents($file);
        $json = $raw ? json_decode($raw, true) : null;
        if (is_array($json) && isset($json['prices'])) {
            $cached = $json;
        }
    }

    $fresh = $cached !== null && (time() - (int)($cached['fetched_ts'] ?? 0)) < MARKET_CACHE_TTL;
    if (!$force && $fresh) {
        $cached['from_cache'] = true;
        $cached['stale'] = false;
        return $cached;
    }

    $snap = market_fetch();
    $usable = $snap['ok']['quotes'] || $snap['ok']['nav'];

    if ($usable) {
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
    $snap['error'] = 'ISS недоступен, кэша нет — цены и обороты не показаны';
    return $snap;
}

/** СЧА на пай: у торгуемых — РСП, у закрытых — стоимость пая из карточки. */
function market_unit_nav(array $f): ?float
{
    if (($f['type'] ?? '') === 'closed') {
        return $f['unit'] ?? null;
    }
    return $f['rsp'] ?? null;
}

/** Отклонение цены от СЧА, %: минус — дисконт, плюс — премия. */
function market_discount(array $f, array $snap): ?float
{
    if (($f['type'] ?? '') !== 'exchange') {
        return null;
    }
    $price = $snap['prices'][$f['ticker']]['last'] ?? $f['price'] ?? null;
    $unit = market_unit_nav($f);
    if (!$price || !$unit) {
        return null;
    }
    return ($price / $unit - 1) * 100;
}

/**
 * Критерий «цена к СЧА и ликвидность», 1–10, как в ratings.php:
 * база 5; дисконт +1 за каждые 5% (потолок +3); премия −1 за каждые 10% (пол 1);
 * ликвидность 0/−1/−2 по обороту TQBR. Для фондов без биржи — 3 (5 − 2 за выход).
 */
function market_crit5(array $f, ?float $disc): ?float
{
    if (($f['type'] ?? '') === 'closed') {
        return 3.0;
    }
    $mark = 5.0;
    if ($disc !== null) {
        if ($disc < 0) {
            $mark += min(-$disc / 5, 3);
        } else {
            $mark = max(1, 5 - $disc / 10);
        }
    }
    $turn = $f['turn48'] ?? null;
    $sess = $f['sess'] ?? null;
    $sessTotal = $f['sess_total'] ?: 48;
    if ($turn === null || $sess === null || $sess === 0) {
        $mark -= 2;
    } elseif ($sess < $sessTotal * 0.5 || $turn < 1e6) {
        $mark -= 2;
    } elseif ($turn < 5e6) {
        $mark -= 1;
    }
    $mark = max(1, min(10, $mark));
    return round($mark * 2) / 2;
}

/** Ликвидность: код, подпись и поправка к критерию 5. */
function market_liquidity(array $f): array
{
    if (($f['type'] ?? '') === 'closed') {
        return ['code' => 'none', 'label' => 'нет биржи', 'adj' => -2];
    }
    $turn = $f['turn48'] ?? null;
    $sess = $f['sess'] ?? null;
    $sessTotal = $f['sess_total'] ?: 48;
    if (!$turn || !$sess) {
        return ['code' => 'dead', 'label' => 'нет сделок', 'adj' => -2];
    }
    if ($sess < $sessTotal * 0.5) {
        return ['code' => 'thin', 'label' => 'редкие сделки', 'adj' => -2];
    }
    if ($turn >= 5e6) {
        return ['code' => 'high', 'label' => 'ежедневно, от 5 млн ₽', 'adj' => 0];
    }
    if ($turn >= 1e6) {
        return ['code' => 'mid', 'label' => '1–5 млн ₽/день', 'adj' => -1];
    }
    return ['code' => 'low', 'label' => 'до 1 млн ₽/день', 'adj' => -2];
}

/** Подпись причины, по которой у закрытого фонда нет доходности. */
function market_yield_reason(string $code): string
{
    $map = [
        'capital' => 'выплаты — капитал',
        'no_pay' => 'выплат нет',
        'few_payments' => 'мало выплат',
        'no_nav' => 'нет СЧА',
        'zero' => 'нет дохода',
    ];
    return $map[$code] ?? 'нет данных';
}

/** Доходность потока, доли: выплаты за 12 мес / цена (для закрытых — / СЧА на пай). */
function market_yield_pct(array $f): ?float
{
    return $f['yield_pct'] ?? null;
}

/**
 * Балл и буква по книге. Считаются только заполненные критерии, вес перенормируется.
 * Буква — только если заполнено ≥5 из 7. Буква A — только при 7 из 7 (иначе
 * перенос веса завышает балл). Для фондов без биржи потолок B.
 * @return array{0: ?float, 1: ?string, 2: int}
 */
function market_score(array $marks, bool $closed): array
{
    $weights = defined('RATING_WEIGHTS') ? RATING_WEIGHTS : [0.25, 0.20, 0.15, 0.15, 0.15, 0.05, 0.05];
    $filled = 0;
    $sum = 0.0;
    $wsum = 0.0;
    foreach ($weights as $i => $w) {
        $m = $marks[$i] ?? null;
        if ($m === null) {
            continue;
        }
        $filled++;
        $sum += $m * $w;
        $wsum += $w;
    }
    if ($filled < 5 || $wsum <= 0) {
        return [null, null, $filled];
    }
    $score = round($sum / $wsum, 2);
    if (function_exists('rating_grade')) {
        $grade = rating_grade($score);
    } else {
        $grade = $score >= 8 ? 'A' : ($score >= 6.5 ? 'B' : ($score >= 5 ? 'C' : 'D'));
    }
    if ($filled < 7 && $grade === 'A') {
        $grade = 'B'; // A — только при полной книге 7 из 7: иначе вес переносится и балл завышен
    }
    if ($closed && $grade === 'A') {
        $grade = 'B'; // без биржи нет выхода по fair value — A не даём
    }
    return [$score, $grade, $filled];
}

/**
 * Полный набор строк для страницы и API: справочник + снимок + книга + пояснения.
 */
function market_rows(bool $force = false): array
{
    $uni = require __DIR__ . '/market_universe.php';
    $book = require __DIR__ . '/market_ratings.php';
    $notes = require __DIR__ . '/market_notes.php';
    $snap = market_snapshot($force);

    $criteria = [];
    if (defined('RATING_CRITERIA')) {
        $weights = defined('RATING_WEIGHTS') ? RATING_WEIGHTS : [];
        foreach (RATING_CRITERIA as $i => $name) {
            $criteria[] = ['name' => $name, 'weight' => $weights[$i] ?? 0];
        }
    }

    $rows = ['exchange' => [], 'closed' => []];
    foreach ($uni['exchange'] as $f) {
        $f['type'] = 'exchange';
        $f['id'] = $f['isin'];
        $f['price'] = $snap['prices'][$f['ticker']]['last'] ?? $f['price'] ?? null;
        $f['valtoday'] = $snap['prices'][$f['ticker']]['valtoday'] ?? null;
        $f['trades'] = $snap['prices'][$f['ticker']]['trades'] ?? null;
        if (!empty($snap['navs'][$f['isin']]['nav'])) {
            $f['nav'] = $snap['navs'][$f['isin']]['nav'];
            $f['nav_date'] = $snap['navs'][$f['isin']]['date'] ?: $f['nav_date'];
        }
        $f['discount'] = market_discount($f, $snap);
        $f['liq'] = market_liquidity($f);
        $f['crit5_auto'] = market_crit5($f, $f['discount']);
        $marks = $book[$f['isin']] ?? null;
        $f['marks'] = $marks;
        $f['notes'] = $notes[$f['isin']] ?? null;
        [$score, $grade, $filled] = market_score($marks ?: [null, null, null, null, null, null, null], false);
        $f['score'] = $score;
        $f['grade'] = $grade;
        $f['filled'] = $filled;
        // цена, расходящаяся с СЧА больше чем втрое, — почти всегда битые данные источника
        $f['price_anomaly'] = $f['discount'] !== null && abs($f['discount']) > 200;
        $rows['exchange'][] = $f;
    }

    foreach ($uni['closed'] as $f) {
        $f['type'] = 'closed';
        $f['ticker'] = null;
        $f['price'] = null;
        $f['valtoday'] = null;
        $f['trades'] = null;
        $f['discount'] = null;
        $f['liq'] = market_liquidity($f);
        $f['crit5_auto'] = market_crit5($f, null);
        $marks = $book[$f['id']] ?? null;
        // правило для закрытых: критерий 5 фиксирован в 3
        if (is_array($marks) && count($marks) === 7) {
            $marks[4] = 3;
        }
        $f['marks'] = $marks;
        $f['notes'] = $notes[$f['id']] ?? null;
        [$score, $grade, $filled] = market_score($marks ?: [null, null, null, null, null, null, null], true);
        $f['score'] = $score;
        $f['grade'] = $grade;
        $f['filled'] = $filled;
        $rows['closed'][] = $f;
    }

    // по умолчанию: сначала с рейтингом (по баллу), затем по обороту
    usort($rows['exchange'], function ($a, $b) {
        $ra = $a['score'] !== null ? 1 : 0;
        $rb = $b['score'] !== null ? 1 : 0;
        if ($ra !== $rb) {
            return $rb <=> $ra;
        }
        if ($ra === 1 && $a['score'] !== $b['score']) {
            return $b['score'] <=> $a['score'];
        }
        return ($b['turn48'] ?? 0) <=> ($a['turn48'] ?? 0);
    });

    $closedTotal = (int)($uni['closed_total_estimate'] ?? 140);
    return [
        'updated' => $uni['updated'] ?? null,
        'liquidity_window' => $uni['liquidity_window'] ?? null,
        'snapshot' => [
            'fetched_at' => $snap['fetched_at'] ?? null,
            'from_cache' => $snap['from_cache'] ?? false,
            'stale' => $snap['stale'] ?? false,
            'error' => $snap['error'] ?? null,
            'quotes_ok' => $snap['ok']['quotes'] ?? false,
            'nav_ok' => $snap['ok']['nav'] ?? false,
        ],
        'criteria' => $criteria,
        'weights' => defined('RATING_WEIGHTS') ? RATING_WEIGHTS : null,
        'summary' => [
            'exchange' => count($rows['exchange']),
            'closed' => count($rows['closed']),
            'closed_total' => $closedTotal,
            'closed_dark' => max(0, $closedTotal - count($rows['closed'])),
            'with_rating' => count(array_filter(array_merge($rows['exchange'], $rows['closed']), fn($r) => $r['score'] !== null)),
        ],
        'exchange' => $rows['exchange'],
        'closed' => $rows['closed'],
    ];
}

<?php
/**
 * Пояснение к слову цены: «Цена 8,19 из 10 — дёшево» и разбор по пунктам.
 *
 * Ничего не пересчитывает: берёт уже посчитанные баллы потока и оценки,
 * числа per_share из книги акций (дивиденды, DSI, P/E, P/B, EV/EBITDA, ROE,
 * дисконты к медианам, оборот) и складывает их в текст по-русски.
 * Формулы, веса, буквы, гейты не трогает.
 *
 * Подключение: require_once APP_ROOT . '/includes/price_notes.php';
 * Вызов: price_tip_parts([...]) →
 *   ['head' => 'Цена 8,19 из 10 — дёшево',
 *    'rows' => [['label' => 'Дивиденды', 'text' => '…', 'color' => 'var(--good)'], …],
 *    'verdict' => 'дёшево потому, что компания платит 12,1% дивидендами и компания оценена в пятую часть своего капитала',
 *    'note' => '']
 */

/** Доли балансовой стоимости: «в пятую часть». */
const PRICE_PB_ORDINAL = [
    2 => 'вторую', 3 => 'третью', 4 => 'четвёртую', 5 => 'пятую',
    6 => 'шестую', 7 => 'седьмую', 8 => 'восьмую', 9 => 'девятую', 10 => 'десятую',
];

/** Куда смотреть при сравнении с другими: «у других в химии». */
const PRICE_SECTOR_IN = [
    'Энергетика' => 'энергетике',
    'Финансы' => 'банках',
    'ИТ' => 'ИТ',
    'Потреб. сектор' => 'потребсекторе',
    'Металлы' => 'металлургии',
    'Нефть и газ' => 'нефтегазе',
    'Транспорт' => 'транспорте',
    'Телеком' => 'телекоме',
    'Машиностроение' => 'машиностроении',
    'Строительство' => 'строительстве',
    'Химия' => 'химии',
    'Недвижимость' => 'недвижимости',
    'Прочее' => 'других отраслях',
];

function price_tip_num(?float $v, int $dec = 2): string
{
    return $v === null ? '—' : number_format($v, $dec, ',', ' ');
}

function price_tip_pct(?float $v, int $dec = 1): string
{
    return $v === null ? '—' : number_format($v * 100, $dec, ',', ' ') . '%';
}

/** Оборот в день: 828 млн ₽, 1,2 млрд ₽. */
function price_tip_money(?float $v): string
{
    if ($v === null) {
        return '—';
    }
    if (abs($v) >= 1e9) {
        return number_format($v / 1e9, 1, ',', ' ') . ' млрд ₽';
    }
    if (abs($v) >= 1e6) {
        return number_format($v / 1e6, 0, ',', ' ') . ' млн ₽';
    }
    return number_format($v / 1e3, 0, ',', ' ') . ' тыс ₽';
}

/** «у других в химии» / «у других банков». */
function price_tip_sector_where(string $sector): string
{
    if ($sector === '') {
        return 'у других компаний';
    }
    if ($sector === 'Финансы') {
        return 'у других банков';
    }
    $in = PRICE_SECTOR_IN[$sector] ?? '';
    return $in !== '' ? 'у других в ' . $in : 'у других в секторе «' . $sector . '»';
}

/** Русское число раз: 3 → «раза», 5 → «раз», 11 → «раз», 22 → «раза», 4,6 → «раза». */
function price_tip_times(float $n): string
{
    if (abs($n - round($n)) > 0.05) {
        return 'раза';
    }
    $i = (int)round($n);
    $r100 = $i % 100;
    if ($r100 >= 11 && $r100 <= 14) {
        return 'раз';
    }
    $r10 = $i % 10;
    return ($r10 >= 2 && $r10 <= 4) ? 'раза' : 'раз';
}

/** Округлённое «во сколько раз»: 5,02 → «5», 4,6 → «4,6» — чтобы число и слово согласовались. */
function price_tip_ratio_text(float $n): string
{
    $r = $n >= 10 ? round($n) : round($n, 1);
    $dec = (abs($r - round($r)) < 0.05) ? 0 : 1;
    return price_tip_num($r, $dec) . ' ' . price_tip_times($r);
}

/** Отношение к медиане: «на 45% дешевле», «в 4,3 раза дороже». */
function price_tip_rel(?float $d): string
{
    if ($d === null || abs($d) < 0.01) {
        return '';
    }
    if ($d > 4.0 || $d <= -0.8) {
        return 'значительно ' . ($d < 0 ? 'дешевле' : 'дороже');
    }
    if ($d >= 2.0 || $d <= -0.5) {
        return 'в ' . price_tip_ratio_text(1 + abs($d)) . ' ' . ($d < 0 ? 'дешевле' : 'дороже');
    }
    return 'на ' . price_tip_pct(abs($d), 0) . ' ' . ($d < 0 ? 'дешевле' : 'дороже');
}

/** Сравнение с другими: «на 8% дороже, чем у других в химии». */
function price_tip_sector_cmp(?float $d, string $sector): string
{
    if ($d === null || abs($d) < 0.01) {
        return 'примерно как ' . price_tip_sector_where($sector);
    }
    return price_tip_rel($d) . ', чем ' . price_tip_sector_where($sector);
}

/** P/B словами: «за пятую часть того, что у неё на балансе». */
function price_tip_pb_share(?float $pb): string
{
    if ($pb === null || $pb <= 0) {
        return '';
    }
    if ($pb < 0.7) {
        $n = max(2, min(10, (int)round(1 / $pb)));
        return $n === 2
            ? 'за половину того, что у неё на балансе'
            : 'за ' . PRICE_PB_ORDINAL[$n] . ' часть того, что у неё на балансе';
    }
    if ($pb < 0.97) {
        return 'чуть меньше того, что у неё на балансе';
    }
    if ($pb <= 1.5) {
        return 'примерно столько же, сколько у неё на балансе';
    }
    return $pb > 5
        ? 'значительно дороже того, что у неё на балансе'
        : 'в ' . price_tip_ratio_text($pb) . ' дороже того, что у неё на балансе';
}

/** P/B для вывода: «в пятую часть своего капитала». */
function price_tip_pb_verdict(?float $pb): string
{
    if ($pb === null || $pb <= 0) {
        return '';
    }
    if ($pb < 0.7) {
        $n = max(2, min(10, (int)round(1 / $pb)));
        return $n === 2
            ? 'в половину своего капитала'
            : 'в ' . PRICE_PB_ORDINAL[$n] . ' часть своего капитала';
    }
    if ($pb < 0.97) {
        return 'чуть ниже своего капитала';
    }
    if ($pb <= 1.5) {
        return 'примерно в свой капитал';
    }
    return $pb > 5
        ? 'значительно дороже своего капитала'
        : 'в ' . price_tip_ratio_text($pb) . ' дороже своего капитала';
}

/** Стабильность выплат: DSI → «9 лет из 10». */
function price_tip_stability(?float $dsi): string
{
    if ($dsi === null) {
        return '';
    }
    $years = max(0, min(10, (int)floor($dsi * 10)));
    if ($dsi >= 0.8) {
        return 'Компания платит дивиденды стабильно — ' . $years . ' лет из 10.';
    }
    if ($dsi >= 0.5) {
        return 'Компания платит дивиденды почти каждый год — ' . $years . ' лет из 10.';
    }
    if ($years > 0) {
        return 'Компания платит дивиденды нерегулярно — ' . $years . ' лет из 10.';
    }
    return 'Компания почти не платит дивиденды.';
}

function price_tip_mark_color(?float $m): string
{
    if ($m === null) {
        return 'var(--muted)';
    }
    return $m >= 7 ? 'var(--good)' : ($m >= 5 ? '#d29a1a' : 'var(--bad)');
}

/** Цвет слова цены — тот же, что у слова в таблице. */
function price_tip_label_color(?string $label): string
{
    return [
        'дёшево' => 'var(--good)',
        'нормально' => 'var(--text-primary)',
        'дорого' => 'var(--muted)',
        'очень дорого' => 'var(--bad)',
    ][(string)$label] ?? 'var(--muted)';
}

/** Цвет строки по смыслу числа: зелёный — в пользу покупателя, жёлтый — середина, красный — против. */
function price_tip_flow_color(?float $fact): string
{
    if ($fact === null || $fact <= 0) {
        return 'var(--muted)';
    }
    return $fact >= 0.08 ? 'var(--good)' : ($fact >= 0.04 ? '#d29a1a' : 'var(--bad)');
}

function price_tip_pe_color(?float $own, ?float $sector): string
{
    $d = $own !== null ? $own : $sector;
    if ($d === null || abs($d) < 0.01) {
        return '#d29a1a';
    }
    if ($d <= -0.10) {
        return 'var(--good)';
    }
    return $d >= 0.10 ? 'var(--bad)' : '#d29a1a';
}

function price_tip_pb_color(?float $pb): string
{
    if ($pb === null || $pb <= 0) {
        return 'var(--muted)';
    }
    return $pb < 0.97 ? 'var(--good)' : ($pb <= 1.5 ? '#d29a1a' : 'var(--bad)');
}

function price_tip_debt_color(?float $ev): string
{
    if ($ev === null || $ev <= 0) {
        return 'var(--muted)';
    }
    return $ev <= 3 ? 'var(--good)' : ($ev <= 6 ? '#d29a1a' : 'var(--bad)');
}

function price_tip_turn_color(?float $turn): string
{
    if ($turn === null || $turn <= 0) {
        return 'var(--muted)';
    }
    return $turn >= 1e9 ? 'var(--good)' : ($turn >= 3e8 ? '#d29a1a' : 'var(--bad)');
}

/** Сколько годовых операционных прибылей стоит компания — с согласованием слова. */
function price_tip_ev_phrase(float $ev): string
{
    $text = price_tip_num($ev, 1);
    $whole = abs($ev - round($ev)) < 0.05;
    if ($whole) {
        $i = (int)round($ev);
        $r100 = $i % 100;
        $r10 = $i % 10;
        if ($r100 >= 11 && $r100 <= 14) {
            return $text . ' годовых операционных прибылей';
        }
        if ($r10 === 1) {
            return $text . ' годовой операционной прибыли';
        }
        if ($r10 >= 2 && $r10 <= 4) {
            return $text . ' годовых операционных прибыли';
        }
        return $text . ' годовых операционных прибылей';
    }
    return $text . ' годовых операционных прибылей';
}

/**
 * @param array $r name, price_score, price_label, c1, c5, per_share, notes,
 *                 sector, is_bank, turnover, c5_capped
 * @return array head/rows/verdict/note
 */
function price_tip_parts(array $r): array
{
    $score = $r['price_score'] ?? null;
    $label = (string)($r['price_label'] ?? '');
    $c1 = $r['c1'] ?? null;
    $c5 = $r['c5'] ?? null;
    $per = is_array($r['per_share'] ?? null) ? $r['per_share'] : [];
    $notes = is_array($r['notes'] ?? null) ? array_values($r['notes']) : [];
    $sector = (string)($r['sector'] ?? '');
    $bank = !empty($r['is_bank']);
    $turnover = $r['turnover'] ?? null;
    $capped = $r['c5_capped'] ?? null;

    $dataFlag = (string)($r['data_flag'] ?? '');
    if ($dataFlag !== '') {
        return [
            'head' => 'Цена не показывается: данные не сходятся',
            'label' => '',
            'color' => 'var(--muted)',
            'rows' => [[
                'label' => 'Данные не сходятся',
                'text' => 'Цена, дивиденд и прибыль на акцию не согласуются между собой — пока не разберёмся с масштабом, доходность и оценку по этой бумаге не показываем.',
                'color' => 'var(--muted)',
            ]],
            'verdict' => '',
            'note' => 'Смотрите отчётность компании.',
        ];
    }

    if ($score === null || $label === '') {
        return [
            'head' => 'Цена не считается: нет дивидендов и (или) данных по оценке',
            'label' => '',
            'color' => 'var(--muted)',
            'rows' => [],
            'verdict' => '',
            'note' => 'Данных о выплатах и оценке компании не хватает — слово «дёшево / дорого» по этой бумаге не ставится.',
        ];
    }

    $g = static function (string $k) use ($per): ?float {
        return (isset($per[$k]) && $per[$k] !== null) ? (float)$per[$k] : null;
    };

    $fact = $g('fact_div');
    $exp = $g('exp_div');
    $dsi = $g('dsi');
    $pe = $g('pe');
    $pb = $g('pb');
    $ev = $g('ev_ebitda');
    $roe = $g('roe');
    $dsec = $g('d_sec');
    $down = $g('d_own');
    $rate = $g('key_rate');
    $divPerShare = $per['div'] ?? null;

    $rows = [];
    /* Из чего сложилось слово: поток / капитал / прибыль. good — «за дёшево». */
    $cl = ['flow' => null, 'pe' => null, 'capital' => null];

    /* ---------- дивиденды: сколько компания платит к цене и как стабильно ---------- */
    if ($c1 !== null) {
        $hasDiv = ($fact !== null && $fact > 0) || ($exp !== null && $exp > 0);
        $text = '';
        $flowUsed = null;
        if ($fact !== null && $fact > 0) {
            $text = price_tip_pct($fact) . ' в год от цены акции.';
            $flowUsed = $fact;
        } elseif ($exp !== null && $exp > 0) {
            $text = 'Прямых выплат за 12 месяцев не было, но по силе бизнеса компания может платить '
                . price_tip_pct($exp) . ' в год от цены акции.';
            $flowUsed = $exp;
        } elseif ($divPerShare !== null && (float)$divPerShare == 0.0) {
            $text = 'Дивидендов за 12 месяцев не было — 0,0% к цене.';
        } else {
            $text = 'Данных о дивидендах за 12 месяцев нет.';
        }
        if ($exp !== null && $exp > 0 && $fact !== null && $fact > 0 && $exp > $fact + 0.005) {
            $text .= ' По силе бизнеса компания может платить ' . price_tip_pct($exp) . ' — считаем по большей цифре.';
        }
        $stability = price_tip_stability($dsi);
        if ($stability !== '' && $hasDiv) {
            $text .= ' ' . $stability;
        }
        $rows[] = [
            'label' => 'Дивиденды',
            'text' => $text,
            'color' => price_tip_flow_color(($fact !== null && $fact > 0) ? $fact : $exp),
        ];
        if ($hasDiv && $flowUsed !== null) {
            $cl['flow'] = [
                'good' => ((float)$c1 >= 6.5),
                'good_text' => 'компания платит ' . price_tip_pct($flowUsed) . ' дивидендами',
                'bad_text' => 'дивиденды всего ' . price_tip_pct($flowUsed),
            ];
        } else {
            $cl['flow'] = ['good' => false, 'good_text' => '', 'bad_text' => 'дивидендов за 12 месяцев нет'];
        }
    }

    /* ---------- норма P/B для банка ---------- */
    $bankRel = null;
    if ($bank && isset($notes[4]) && preg_match('/норма для ставки [\d.,]+% — P\/B ([\d.,]+)/u', (string)$notes[4], $m)) {
        $bankRel = (float)str_replace(',', '.', $m[1]);
    }

    /* ---------- цена к прибыли: сколько покупатель платит за 1 ₽ годовой прибыли ---------- */
    if (!$bank && $c5 !== null) {
        $peBad = ($pe !== null && ($pe > 50 || ($dsec !== null && $dsec > 9.0)));
        if ($peBad) {
            $rows[] = [
                'label' => 'Цена к прибыли не показательна',
                'text' => 'Прибыль этого года очень низкая, поэтому отношение цены к ней ничего не говорит. '
                    . 'Судить по нему нельзя — смотрите дивиденды и цену к капиталу.',
                'color' => 'var(--muted)',
            ];
        } elseif ($pe !== null && $pe > 0) {
            $text = 'Покупатель платит ' . price_tip_num($pe, 1) . ' ₽ за 1 ₽ годовой прибыли.';
            if ($down !== null && abs($down) >= 0.01) {
                $text .= $down < 0
                    ? ' Обычно за последние 10 лет компания платила больше — сейчас ' . price_tip_rel($down) . '.'
                    : ' Обычно за последние 10 лет компания платила меньше — сейчас ' . price_tip_rel($down) . '.';
            } elseif ($down !== null) {
                $text .= ' Это примерно как обычно за последние 10 лет.';
            }
            if ($dsec !== null && abs($dsec) >= 0.03) {
                $text .= ' Для сравнения: ' . price_tip_sector_cmp($dsec, $sector) . '.';
            }
            $rows[] = [
                'label' => 'Цена к прибыли',
                'text' => $text,
                'color' => price_tip_pe_color($down, $dsec),
            ];
            if ($down !== null && abs($down) >= 0.01) {
                $cl['pe'] = [
                    'good' => ($down < 0),
                    'good_text' => 'покупатель платит ' . price_tip_num($pe, 1) . ' ₽ за 1 ₽ прибыли',
                    'bad_text' => 'покупатель платит ' . price_tip_num($pe, 1) . ' ₽ за 1 ₽ прибыли',
                ];
            }
        } elseif ($pe !== null) {
            $rows[] = [
                'label' => 'Цена к прибыли не показательна',
                'text' => 'Компания в убытке, поэтому отношение цены к прибыли ничего не говорит. '
                    . 'Смотрите дивиденды и цену к капиталу.',
                'color' => 'var(--muted)',
            ];
        }
    }

    /* ---------- цена к капиталу: сколько стоит компания на 1 ₽ её капитала ---------- */
    if ($c5 !== null) {
        if ($bank) {
            $text = '';
            if ($pb !== null && $pb > 0) {
                $text = 'Компания стоит ' . price_tip_num($pb, 2) . ' ₽ на каждый 1 ₽ собственного капитала';
                if ($roe !== null) {
                    $text .= ' при прибыли на капитал (ROE) ' . price_tip_num($roe, 1) . '%';
                }
                if ($bankRel !== null) {
                    $diff = 1 - $bankRel;
                    $text .= '. Это ' . price_tip_num($bankRel, 2) . ' от справедливой цены капитала для ставки '
                        . ($rate !== null ? price_tip_pct($rate, 0) : 'ЦБ') . ' — '
                        . ($diff > 0.02
                            ? 'на ' . price_tip_pct($diff, 0) . ' дешевле нормы'
                            : ($diff < -0.02
                                ? 'на ' . price_tip_pct(abs($diff), 0) . ' дороже нормы'
                                : 'примерно норма'));
                } elseif ($dsec !== null && abs($dsec) >= 0.03) {
                    $text .= '. Для сравнения: ' . price_tip_sector_cmp($dsec, $sector) . '.';
                }
                $text .= '.';
            }
            if ($text !== '') {
                $rows[] = ['label' => 'Цена к капиталу', 'text' => $text, 'color' => price_tip_pb_color($pb)];
            }
            if ($bankRel !== null && ($bankRel < 0.9 || $bankRel > 1.1)) {
                $good = $bankRel < 0.9;
                $cl['capital'] = [
                    'good' => $good,
                    'good_text' => $good ? 'капитал компании дешевле нормы' : '',
                    'bad_text' => $good ? '' : 'капитал компании дороже нормы',
                ];
            }
        } elseif ($pb !== null && $pb > 0) {
            $rows[] = [
                'label' => 'Цена к капиталу',
                'text' => 'Компания стоит ' . price_tip_num($pb, 2) . ' ₽ на каждый 1 ₽ собственного капитала — '
                    . 'то есть ' . price_tip_pb_share($pb) . '.',
                'color' => price_tip_pb_color($pb),
            ];
            if ($pb < 0.97 || $pb > 1.5) {
                $good = $pb < 0.97;
                $cl['capital'] = [
                    'good' => $good,
                    'good_text' => $good ? 'компания оценена ' . price_tip_pb_verdict($pb) : '',
                    'bad_text' => $good ? '' : ('компания стоит ' . ($pb > 5 ? 'значительно' : price_tip_ratio_text($pb)) . ' дороже своего капитала'),
                ];
            }
        } elseif ($pb !== null) {
            $rows[] = [
                'label' => 'Цена к капиталу не показательна',
                'text' => 'Собственный капитал отрицательный, поэтому сравнение цены с капиталом ничего не говорит. '
                    . 'Смотрите дивиденды и цену к прибыли.',
                'color' => 'var(--muted)',
            ];
        }
    }

    /* ---------- долг к прибыли ---------- */
    if (!$bank && $ev !== null) {
        if ($ev <= 0 || $ev > 50) {
            $rows[] = [
                'label' => 'Долг к прибыли не показателен',
                'text' => 'Операционная прибыль около нуля или отрицательная, поэтому долг к ней сравнивать нельзя.',
                'color' => 'var(--muted)',
            ];
        } else {
            $load = $ev <= 3 ? 'долгов немного' : ($ev <= 6 ? 'долговая нагрузка умеренная' : 'долговая нагрузка высокая');
            $rows[] = [
                'label' => 'Долг к прибыли',
                'text' => 'Вся компания вместе с долгами стоит ' . price_tip_ev_phrase($ev) . ' — ' . $load . '.',
                'color' => price_tip_debt_color($ev),
            ];
        }
    }

    /* ---------- оборот: как легко купить и продать ---------- */
    if ($turnover !== null && $turnover > 0) {
        $liq = $turnover >= 1e9
            ? 'Акции торгуются активно — купить и продать можно без заметного влияния на цену.'
            : ($turnover >= 3e8
                ? 'Акции торгуются средне — по ликвидности балл не максимальный.'
                : 'Акции торгуются вяло — крупную позицию быстро не купить и не продать.');
        $rows[] = [
            'label' => 'Оборот',
            'text' => 'Оборот ' . price_tip_money((float)$turnover) . ' в день. ' . $liq,
            'color' => price_tip_turn_color((float)$turnover),
        ];
    }

    /* ---------- вывод одной строкой ---------- */
    $expensive = ($label === 'дорого' || $label === 'очень дорого');
    $order = $expensive ? ['flow', 'pe', 'capital'] : ['flow', 'capital', 'pe'];
    $goods = [];
    $bads = [];
    foreach ($order as $k) {
        $c = $cl[$k];
        if ($c === null) {
            continue;
        }
        if ($c['good'] && $c['good_text'] !== '') {
            $goods[] = $c['good_text'];
        } elseif (!$c['good'] && $c['bad_text'] !== '') {
            $bads[] = $c['bad_text'];
        }
    }
    $verdict = '';
    if ($expensive) {
        $why = $bads ?: $goods;
        $same = false;
    } elseif ($label === 'нормально') {
        if ($goods && $bads) {
            $why = [$goods[0], $bads[0]];
            $same = false;
        } else {
            $why = $goods ?: $bads;
            $same = (bool)$goods;
        }
    } else {
        $why = $goods ?: $bads;
        $same = (bool)$goods;
    }
    if (count($why) >= 2) {
        $verdict = $label . ' потому, что ' . $why[0] . ($same ? ' и ' : ', а ') . $why[1];
    } elseif (count($why) === 1) {
        $verdict = $label . ' потому, что ' . $why[0];
    } else {
        $fb = [];
        if ($c1 === null) {
            $fb[] = 'дивидендов нет';
        }
        if ($pe !== null && $pe <= 0) {
            $fb[] = 'компания в убытке';
        }
        if ($pb !== null && $pb > 0) {
            $fb[] = 'компания стоит ' . price_tip_num($pb, 2) . ' ₽ за 1 ₽ собственного капитала';
        }
        if ($fb) {
            $verdict = $label . ' — ' . implode(', ', $fb);
        }
    }

    /* ---------- сноски: чего не хватает и что ограничило ---------- */
    $noteBits = [];
    if ($c1 === null) {
        $noteBits[] = 'данных о дивидендах нет — цена посчитана только по оценке компании';
    }
    if ($c5 === null) {
        $noteBits[] = 'данных по оценке компании нет — цена посчитана только по дивидендам';
    }
    if ($capped !== null && $c5 !== null && (float)$c5 <= 5.0 && (float)$capped > (float)$c5) {
        $noteBits[] = 'оценка ограничена потолком 5,0 из-за размытия акций (по мультипликаторам было '
            . price_tip_num((float)$capped, 1) . ')';
    }

    return [
        'head' => 'Цена ' . price_tip_num((float)$score, 2) . ' из 10 — ' . $label,
        'label' => $label,
        'color' => price_tip_label_color($label),
        'rows' => $rows,
        'verdict' => $verdict,
        'note' => implode('; ', $noteBits),
    ];
}

#!/usr/bin/env python3
"""
Парсер PDF-отчётов ВТБ «Аналитика портфеля».
Вызывается как CLI: python3 vtb_report_parser.py report.pdf
Печатает в stdout JSON с извлечёнными данными. Ничего не пишет в БД —
этим занимается PHP-часть после того, как пользователь подтвердит превью.

Разбор построчных таблиц (дивиденды, комиссии, итоги по категориям) —
надёжный. Разбор отдельных позиций в "Доход по активам" — best-effort:
там, где формат строки не удаётся уверенно разобрать, элемент помечается
confidence="low" и в нём сохраняется исходный текст (raw), чтобы ничего
не терять и не додумывать за брокера.
"""
import sys
import re
import json
import decimal

import pdfplumber

CATEGORY_NAMES = ["Акции", "Облигации", "Еврооблигации", "Фонды", "ПАИ", "Денежные средства"]

NUM = r"[-+]?[\d\s ]+(?:,\d+)?"
# строгая форма с корректной группировкой по 3 цифры — нужна там, где перед суммой
# может стоять текст (название актива), чтобы случайно не утащить его "хвост" в число
MONEY = r"[-+]?\d{1,3}(?:[\s ]\d{3})*(?:,\d+)?"


def parse_number(s):
    if s is None:
        return None
    s = s.strip().replace(" ", " ")
    if s in ("-", "", "—"):
        return None
    s = s.replace(" ", "").replace(",", ".")
    s = s.replace("₽", "").replace("$", "").replace("€", "").replace("¥", "").replace("%", "")
    m = re.match(r"^[-+]?\d+(\.\d+)?$", s)
    if not m:
        return None
    try:
        return float(decimal.Decimal(s))
    except decimal.InvalidOperation:
        return None


def parse_date(s):
    m = re.search(r"(\d{2})\.(\d{2})\.(\d{4})", s)
    if not m:
        return None
    d, mo, y = m.groups()
    return f"{y}-{mo}-{d}"


def full_text(pdf):
    return [p.extract_text() or "" for p in pdf.pages]


def parse_meta(pages_text):
    all_text = "\n".join(pages_text)
    meta = {"report_date": None, "period_from": None, "period_to": None,
            "total_value": None, "total_profit": None, "total_profit_pct": None,
            "account_number": None}
    m = re.search(r"Дата отчёта\s+(\d{2}\.\d{2}\.\d{4})", all_text)
    if m:
        meta["report_date"] = parse_date(m.group(1))
    m = re.search(r"Номер счета\s*\n?\s*(.+)", all_text)
    if m:
        meta["account_number"] = m.group(1).strip()
    m = re.search(r"За период\s+(\d{2}\.\d{2}\.\d{4})\s*-\s*(\d{2}\.\d{2}\.\d{4})", all_text)
    if m:
        meta["period_from"] = parse_date(m.group(1))
        meta["period_to"] = parse_date(m.group(2))
    m = re.search(r"(" + NUM + r")\s*₽\s*(" + NUM + r")\s*₽?\s*\|\s*(" + NUM + r")\s*%", pages_text[0])
    if m:
        meta["total_value"] = parse_number(m.group(1))
        meta["total_profit"] = parse_number(m.group(2))
        meta["total_profit_pct"] = parse_number(m.group(3))
    return meta


def detect_category(cell_text):
    for line in cell_text.splitlines()[:3]:
        line = line.strip()
        for cat in CATEGORY_NAMES:
            if line.startswith(cat):
                return cat
    return None


ITOGO_RE = re.compile(
    r"Итого\s+(" + NUM + r")\s*₽\s+(" + NUM + r")\s*₽\s*\n?\s*(" + NUM + r")\s*₽\s*\|\s*(" + NUM + r")\s*%",
    re.MULTILINE,
)
ITOGO_SIMPLE_RE = re.compile(r"Итого\s+(" + NUM + r")\s*₽\s*-?\s*-?", re.MULTILINE)


def parse_holdings_row(cells, category):
    """cells: non-empty cells of one table row (already filtered of None/''). Returns dict or None."""
    if len(cells) != 6:
        return None
    name_qty, value_cell, profit_cell, price_cell, share_cell, industry_cell = cells

    name_lines = [l.strip() for l in name_qty.splitlines() if l.strip()]
    if not name_lines:
        return None
    qty = None
    if name_lines and re.match(r"^[\d\s ]+\s*шт\.?$", name_lines[-1]):
        qty = parse_number(name_lines[-1].replace("шт.", "").replace("шт", ""))
        name_lines = name_lines[:-1]
    elif name_lines and name_lines[-1] in ("-", "—"):
        name_lines = name_lines[:-1]
    name = " ".join(name_lines).strip()
    if not name or name == "-":
        return None

    value_lines = value_cell.splitlines()
    current_value = parse_number(value_lines[0]) if value_lines else None
    currency = "RUB"
    for sym, code in CURRENCY_SYMBOLS.items():
        if value_lines and sym in value_lines[0]:
            currency = code
    value_change_abs, value_change_pct = None, None
    if len(value_lines) > 1:
        m = re.match(r"\s*(" + NUM + r")\s*[₽$¥€]?\s*\|\s*(" + NUM + r")\s*%", value_lines[1])
        if m:
            value_change_abs = parse_number(m.group(1))
            value_change_pct = parse_number(m.group(2))
            # в PDF процент печатается без знака — знак есть только у суммы изменения
            if value_change_pct is not None and value_change_abs is not None and value_change_abs < 0:
                value_change_pct = -abs(value_change_pct)

    profit_lines = profit_cell.splitlines()
    profit = parse_number(profit_lines[0]) if profit_lines else None
    profit_pct = parse_number(profit_lines[1]) if len(profit_lines) > 1 else None

    price_lines = price_cell.splitlines()
    current_price = parse_number(price_lines[0]) if price_lines else None
    avg_price = parse_number(price_lines[1]) if len(price_lines) > 1 else None

    share_pct = parse_number(share_cell)

    industry_lines = [l.strip() for l in industry_cell.splitlines() if l.strip()]
    industry = industry_lines[0] if industry_lines else None
    country = industry_lines[1] if len(industry_lines) > 1 else None

    return {
        "category": category,
        "name": name,
        "quantity": qty,
        "current_value": current_value,
        "value_change_abs": value_change_abs,
        "value_change_pct": value_change_pct,
        "profit": profit,
        "profit_pct": profit_pct,
        "current_price": current_price,
        "avg_price": avg_price,
        "share_pct": share_pct,
        "industry": industry,
        "country": country,
        "currency": currency,
        "confidence": "high",
    }


CURRENCY_SYMBOLS = {"$": "USD", "¥": "CNY", "€": "EUR"}
CURRENCY_NAMES = {"USD": "Доллар США", "CNY": "Китайский юань", "EUR": "Евро"}
HEADER_TAIL = "в портфеле и страна"
VAL = r"(?:" + MONEY + r"\s*[₽$¥€]|-)"
PCT = r"(?:[-+]?\d+(?:,\d+)?\s*%|-)"
MERGED_LINE1 = re.compile(r"^(?P<name>.+?)\s+(?P<value>" + VAL + r")\s+(?P<profit>" + VAL + r")\s+(?P<price>" + VAL + r")\s+(?P<share>" + PCT + r")\s+(?P<ind>.+)$")
MERGED_LINE2 = re.compile(r"^(?P<name>.*?)\s*(?P<chg>" + MONEY + r"\s*[₽$¥€]\s*\|\s*" + NUM + r"\s*%|-)\s+(?P<ppct>" + PCT + r")\s+(?P<avg>" + VAL + r")\s+(?P<country>.+)$")


def parse_merged_first_row(blob, category):
    """Первая позиция категории, которую pdfplumber склеил с заголовком таблицы в одну ячейку."""
    lines = blob.splitlines()
    idx = next((i for i, l in enumerate(lines) if HEADER_TAIL in l), None)
    if idx is not None and idx + 1 >= len(lines):
        return "empty"
    if idx is None or idx + 2 >= len(lines):
        return None
    m1 = MERGED_LINE1.match(lines[idx + 1].strip())
    m2 = MERGED_LINE2.match(lines[idx + 2].strip())
    if m1 and m1.group("value") == "-":
        return "sold"
    if not m1 or not m2:
        return None
    rest = [l.strip() for l in lines[idx + 3:] if l.strip()]
    qty_line = next((l for l in rest if re.match(r"^[\d\s ]+\s*шт\.?$", l)), None)
    name_tail = [l for l in rest if l != qty_line]
    name = " ".join([m1.group("name"), m2.group("name")] + name_tail).strip()
    chg_abs = chg_pct = None
    if m2.group("chg") != "-":
        a, p = m2.group("chg").split("|")
        chg_abs, chg_pct = parse_number(a), parse_number(p)
        if chg_pct is not None and chg_abs is not None and chg_abs < 0:
            chg_pct = -abs(chg_pct)
    currency = next((code for sym, code in CURRENCY_SYMBOLS.items() if sym in m1.group("value")), "RUB")
    return {
        "category": category, "name": name,
        "quantity": parse_number(qty_line.replace("шт.", "").replace("шт", "")) if qty_line else None,
        "current_value": parse_number(m1.group("value")),
        "value_change_abs": chg_abs, "value_change_pct": chg_pct,
        "profit": parse_number(m1.group("profit")),
        "profit_pct": parse_number(m2.group("ppct")),
        "current_price": parse_number(m1.group("price")),
        "avg_price": parse_number(m2.group("avg")),
        "share_pct": parse_number(m1.group("share")),
        "industry": None if m1.group("ind").strip() == "-" else m1.group("ind").strip(),
        "country": m2.group("country").strip(),
        "currency": currency,
        "confidence": "high",
    }


def convert_to_rub(holdings, first_page_text, total_value):
    """Валютные позиции (еврооблигации в $/¥) пересчитываются в рубли по курсу, выведенному
    из доли валюты в портфеле на первой странице отчёта; запасной вариант — доля самой позиции."""
    foreign = [h for h in holdings if h.get("currency", "RUB") != "RUB" and h["current_value"]]
    if not foreign or not total_value:
        return
    rates = {}
    for code, title in CURRENCY_NAMES.items():
        m = re.search(re.escape(title) + r"\s*\((" + NUM + r")\s*%\)", first_page_text)
        if not m:
            continue
        cash = re.search(re.escape(title) + r"\s+(" + MONEY + r")\s*[$¥€]", first_page_text)
        sum_cur = sum(h["current_value"] for h in foreign if h["currency"] == code)
        sum_cur += parse_number(cash.group(1)) if cash else 0
        if sum_cur > 0:
            rates[code] = parse_number(m.group(1)) / 100 * total_value / sum_cur
    for h in foreign:
        rate = rates.get(h["currency"])
        if rate is None and h.get("share_pct"):
            rate = h["share_pct"] / 100 * total_value / h["current_value"]
        if rate is None:
            continue
        h["value_original"] = h["current_value"]
        h["fx_rate"] = round(rate, 4)
        for k in ("current_value", "value_change_abs", "profit", "current_price", "avg_price"):
            if h.get(k) is not None:
                h[k] = round(h[k] * rate, 2)


def parse_holdings_section(pdf, start_page, end_page):
    """Разбирает страницы 'Доход по активам' (индексы 0-based, [start_page, end_page])."""
    holdings = []
    categories = []
    current_category = None
    unparsed = []

    for pi in range(start_page, end_page + 1):
        page = pdf.pages[pi]
        tables = page.extract_tables()
        if not tables:
            continue
        for row in tables[0]:
            cells = [c for c in row if c not in (None, "")]
            if not cells:
                continue

            blob = cells[0] if len(cells) == 1 else None
            if blob and ("Наименование" in blob or "Доход по активам" in blob):
                cat = detect_category(blob)
                if cat:
                    current_category = cat
                m = ITOGO_RE.search(blob)
                if not m:
                    # первая позиция в категории иногда влеплена в этот же блок текстом
                    merged = parse_merged_first_row(blob, current_category)
                    if isinstance(merged, dict):
                        holdings.append(merged)
                    elif merged is None:
                        unparsed.append({"category": current_category, "raw": blob, "confidence": "low"})
                continue

            if len(cells) == 1 and "Итого" in cells[0]:
                m = ITOGO_RE.search(cells[0])
                if m:
                    categories.append({
                        "category": current_category,
                        "total_value": parse_number(m.group(1)),
                        "amount_2": parse_number(m.group(2)),
                        "total_profit": parse_number(m.group(3)),
                        "total_profit_pct": parse_number(m.group(4)),
                        "raw": cells[0],
                    })
                else:
                    m2 = ITOGO_SIMPLE_RE.search(cells[0])
                    categories.append({
                        "category": current_category,
                        "total_value": parse_number(m2.group(1)) if m2 else None,
                        "raw": cells[0],
                    })
                continue

            row_data = parse_holdings_row(cells, current_category)
            if row_data:
                holdings.append(row_data)
            else:
                unparsed.append({"category": current_category, "raw": " | ".join(cells), "confidence": "low"})

    return holdings, categories, unparsed


DIV_HEADER_RE = re.compile(r"^Наименование\s+Рубль РФ\s+Доллар США\s+Евро\s+Дата выплаты")
DATE_RE = re.compile(r"^\d{2}\.\d{2}\.\d{4}$")
INLINE_ROW_RE = re.compile(
    r"^(?P<name>.+?)\s+(?P<rub>" + MONEY + r")\s*₽\s+(?P<usd>" + MONEY + r"|-)\s+(?P<eur>" + MONEY + r"|-)\s+"
    r"(?P<date>\d{2}\.\d{2}\.\d{4})$"
)


def normalize_name(name):
    return re.sub(r"\s+", " ", name.replace("\n", " ")).strip()


def parse_dividends_section(pdf, start_page, end_page):
    dividends = []
    totals = {}  # kind -> total_rub
    current_kind = "dividend"
    pending_amounts = None  # amounts held over from a name-less row at the bottom of a page

    for pi in range(start_page, end_page + 1):
        page = pdf.pages[pi]
        tables = page.extract_tables()
        if not tables:
            continue
        rows = tables[0]

        stop = False
        for row in rows:
            cells = [c for c in row if c is not None and c.strip() != ""]

            if len(cells) == 1:
                blob = cells[0]
                lines = [l.strip() for l in blob.splitlines() if l.strip()]
                if not lines:
                    continue
                first_line = lines[0]

                if "Купоны" in lines[:2]:
                    current_kind = "coupon"

                if first_line.startswith("Пополнения") or first_line.startswith("Комиссии"):
                    stop = True
                    break

                if first_line.startswith("Итого"):
                    m = re.search(r"Итого\s+(" + NUM + r")\s*₽", first_line)
                    if m:
                        totals[current_kind] = parse_number(m.group(1))
                    pending_amounts = None
                    continue

                is_header_line = lambda l: (
                    l.startswith("Наименование") or DIV_HEADER_RE.match(l)
                    or l in ("Купоны", "Дивиденды", "Полученные выплаты")
                )
                if any(is_header_line(l) for l in lines):
                    # первая строка данных может быть влеплена в этот же блок текста (разрыв страницы)
                    trailing = lines[-1]
                    m = INLINE_ROW_RE.match(trailing)
                    if m and not is_header_line(trailing):
                        dividends.append({
                            "kind": current_kind,
                            "asset_name": normalize_name(m.group("name")),
                            "amount_rub": parse_number(m.group("rub")),
                            "amount_usd": parse_number(m.group("usd")),
                            "amount_eur": parse_number(m.group("eur")),
                            "payment_date": parse_date(m.group("date")),
                        })
                    elif pending_amounts is not None:
                        extra_lines = [l for l in lines if not is_header_line(l)]
                        if extra_lines:
                            dividends.append({
                                "kind": current_kind,
                                "asset_name": normalize_name(" ".join(extra_lines)),
                                "amount_rub": pending_amounts.get("rub"),
                                "amount_usd": pending_amounts.get("usd"),
                                "amount_eur": pending_amounts.get("eur"),
                                "payment_date": pending_amounts.get("date"),
                            })
                    pending_amounts = None
                    continue

                continue

            if len(cells) == 4:
                rub, usd, eur, date = cells
                if DATE_RE.match(date.strip()):
                    pending_amounts = {
                        "rub": parse_number(rub), "usd": parse_number(usd),
                        "eur": parse_number(eur), "date": parse_date(date),
                    }
                continue

            if len(cells) == 5:
                name, rub, usd, eur, date = cells
                if DATE_RE.match(date.strip()):
                    dividends.append({
                        "kind": current_kind,
                        "asset_name": normalize_name(name),
                        "amount_rub": parse_number(rub),
                        "amount_usd": parse_number(usd),
                        "amount_eur": parse_number(eur),
                        "payment_date": parse_date(date),
                    })
                continue

        if stop:
            break

    return dividends, totals


FEES_RE = re.compile(
    r"Брокерская\s+Биржевая\s+Маржинальное\s+Прочие\s+.*?Налоги\s+Итого\s*\n?"
    r"(" + NUM + r"|-)\s*₽?\s*(" + NUM + r"|-)\s*₽?\s*(" + NUM + r"|-)\s*₽?\s*"
    r"(" + NUM + r"|-)\s*₽?\s*(" + NUM + r"|-)\s*₽?\s*(" + NUM + r"|-)\s*₽?",
    re.DOTALL,
)


def parse_fees(pages_text):
    all_text = "\n".join(pages_text)
    m = FEES_RE.search(all_text.replace("услуги Налоги", "услуги\nНалоги"))
    if not m:
        m = FEES_RE.search(all_text)
    if not m:
        return None
    return {
        "brokerage_fee": parse_number(m.group(1)),
        "exchange_fee": parse_number(m.group(2)),
        "margin_fee": parse_number(m.group(3)),
        "other_fee": parse_number(m.group(4)),
        "taxes": parse_number(m.group(5)),
        "total": parse_number(m.group(6)),
    }


def parse_cash_flows(pages_text):
    all_text = "\n".join(pages_text)
    m = re.search(
        r"Пополнения и выводы.*?Рубль РФ\s+(" + NUM + r"|-)\s*₽?\s+(" + NUM + r"|-)\s*₽?\s+(" + NUM + r"|-)\s*₽?\s+(" + NUM + r"|-)\s*₽?",
        all_text, re.DOTALL,
    )
    if not m:
        return None
    return {
        "deposit": parse_number(m.group(1)),
        "withdrawal": parse_number(m.group(2)),
        "bank_payout": parse_number(m.group(3)),
        "total": parse_number(m.group(4)),
    }


def find_section_pages(pages_text):
    idx = {"holdings_start": None, "holdings_end": None, "dividends_start": None, "dividends_end": None}
    for i, t in enumerate(pages_text):
        if t.startswith("Доход по активам") and idx["holdings_start"] is None:
            idx["holdings_start"] = i
        if t.startswith("Полученные выплаты") and idx["dividends_start"] is None:
            idx["dividends_start"] = i
            if idx["holdings_start"] is not None and idx["holdings_end"] is None:
                idx["holdings_end"] = i - 1
    if idx["dividends_start"] is not None:
        idx["dividends_end"] = len(pages_text) - 1
    if idx["holdings_start"] is not None and idx["holdings_end"] is None:
        idx["holdings_end"] = len(pages_text) - 1
    return idx


def parse_report(path):
    with pdfplumber.open(path) as pdf:
        pages_text = full_text(pdf)
        meta = parse_meta(pages_text)
        sec = find_section_pages(pages_text)

        holdings, categories, unparsed = [], [], []
        if sec["holdings_start"] is not None:
            holdings, categories, unparsed = parse_holdings_section(pdf, sec["holdings_start"], sec["holdings_end"])

        dividends, dividends_totals = [], {}
        if sec["dividends_start"] is not None:
            dividends, dividends_totals = parse_dividends_section(pdf, sec["dividends_start"], sec["dividends_end"])

        fees = parse_fees(pages_text)
        cash_flows = parse_cash_flows(pages_text)
        convert_to_rub(holdings, pages_text[0], meta["total_value"])

    return {
        "meta": meta,
        "categories": categories,
        "holdings": holdings,
        "unparsed": unparsed,
        "dividends": dividends,
        "dividends_totals_rub": dividends_totals,
        "cash_flows": cash_flows,
        "fees": fees,
    }


if __name__ == "__main__":
    if len(sys.argv) != 2:
        print(json.dumps({"error": "usage: vtb_report_parser.py <file.pdf>"}))
        sys.exit(1)
    try:
        result = parse_report(sys.argv[1])
        print(json.dumps(result, ensure_ascii=False, indent=2))
    except Exception as e:
        print(json.dumps({"error": str(e)}, ensure_ascii=False))
        sys.exit(1)

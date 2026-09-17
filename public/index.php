<?php
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';
require_login();
require_once APP_ROOT . '/includes/db.php';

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

$allReports = $pdo->query('SELECT * FROM reports ORDER BY report_date DESC')->fetchAll();
$accounts = array_values(array_unique(array_map(fn($r) => $r['account_number'], $allReports)));
sort($accounts);

$selectedAccount = $_GET['account'] ?? null;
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
foreach ($individualAccounts as $acc) {
    $accReports = array_values(array_filter($allReports, fn($r) => $r['account_number'] === $acc));
    usort($accReports, fn($a, $b) => $b['report_date'] <=> $a['report_date']);
    if ($accReports) {
        $latestReportIdByAccount[$acc] = $accReports[0]['id'];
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
$monthlyFlows = [];

if ($latestReport) {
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

    $stmt = $pdo->prepare('SELECT kind, SUM(amount_rub) total FROM dividends WHERE report_id = ? GROUP BY kind');
    $stmt->execute([$reportId]);
    foreach ($stmt->fetchAll() as $row) {
        $divTotals[$row['kind']] = (float)$row['total'];
    }

    $stmt = $pdo->prepare(
        "SELECT DATE_FORMAT(payment_date, '%Y-%m') ym, kind, SUM(amount_rub) total
         FROM dividends WHERE report_id = ? GROUP BY ym, kind ORDER BY ym"
    );
    $stmt->execute([$reportId]);
    $monthMap = [];
    foreach ($stmt->fetchAll() as $row) {
        $monthMap[$row['ym']][$row['kind']] = (float)$row['total'];
    }
    foreach ($monthMap as $ym => $vals) {
        [$y, $m] = explode('-', $ym);
        $monthlyFlows[] = [
            'month' => $ruMonths[$m] . ' ' . substr($y, 2),
            'dividends' => $vals['dividend'] ?? 0,
            'coupons' => $vals['coupon'] ?? 0,
        ];
    }
}

$recentDividends = [];
if ($latestReport) {
    $stmt = $pdo->prepare('SELECT * FROM dividends WHERE report_id = ? ORDER BY payment_date DESC LIMIT 30');
    $stmt->execute([$latestReport['id']]);
    $recentDividends = $stmt->fetchAll();
}

$capital = array_map(fn($r) => ['date' => $r['report_date'], 'value' => (float)$r['total_value']], $reports);

$categoryColors = [
    'Акции' => '#2a78d6', 'Фонды' => '#eb6834', 'Облигации' => '#1baf7a',
    'Еврооблигации' => '#4a3aa7', 'ПАИ' => '#c9962f', 'Денежные средства' => '#898781', 'Прочее' => '#898781',
];

$tableHoldings = array_map(fn($h) => [
    'name' => $h['name'],
    'category' => $h['category'] ?: '—',
    'qty' => $h['quantity'] !== null ? (float)$h['quantity'] : null,
    'price' => $h['current_price'] !== null ? (float)$h['current_price'] : null,
    'avg_price' => $h['avg_price'] !== null ? (float)$h['avg_price'] : null,
    'change_pct' => $h['value_change_pct'] !== null ? (float)$h['value_change_pct'] / 100 : null,
    'value' => $h['current_value'] !== null ? (float)$h['current_value'] : null,
    'share_pct' => $h['share_pct'] !== null ? (float)$h['share_pct'] / 100 : null,
], $holdings);

$pageData = [
    'account' => $selectedAccount,
    'reportDate' => $latestReport['report_date'] ?? null,
    'totalValue' => $latestReport ? (float)$latestReport['total_value'] : null,
    'totalProfit' => $latestReport ? (float)$latestReport['total_profit'] : null,
    'totalProfitPct' => $latestReport ? (float)$latestReport['total_profit_pct'] / 100 : null,
    'capital' => $capital,
    'categoryAlloc' => $categoryAlloc,
    'sectorAlloc' => $sectorAlloc,
    'monthlyFlows' => $monthlyFlows,
    'accountFlowSeries' => $accountFlowSeries,
    'accountList' => $individualAccounts,
    'accountColors' => $accountColors,
    'dividendsYtd' => $divTotals['dividend'] + $divTotals['coupon'],
    'feesTotal' => $fees ? (float)$fees['total'] : null,
    'holdings' => $tableHoldings,
    'categoryColors' => $categoryColors,
];
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Портфель — дашборд</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=PT+Serif:wght@400;700&family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=2">
</head>
<body>
<nav><span>Портфель</span> <a href="upload.php">Загрузить отчёт</a> <a href="logout.php" class="right">Выйти</a></nav>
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

<div class="row2">
    <div class="card">
        <h2>Портфель по типам активов</h2>
        <p class="hint">Официальная классификация брокера</p>
        <div class="chart-wrap"><svg id="donutChart" viewBox="0 0 340 260"></svg><div class="tooltip" id="donutTip"></div></div>
        <div class="legend" id="donutLegend"></div>
    </div>
    <div class="card">
        <h2>Лидеры и аутсайдеры</h2>
        <p class="hint">Изменение стоимости позиции за период, топ‑6 в каждую сторону</p>
        <div class="chart-wrap"><svg id="moversChart" viewBox="0 0 640 300"></svg><div class="tooltip" id="moversTip"></div></div>
    </div>
</div>

<div class="card">
    <h2>Портфель по отраслям</h2>
    <p class="hint">Доля отрасли в стоимости портфеля; «Прочее» — фонды недвижимости, ПИФы и позиции без указанной отрасли</p>
    <div class="chart-wrap"><svg id="sectorChart" viewBox="0 0 1080 340"></svg><div class="tooltip" id="sectorTip"></div></div>
</div>

<div class="card">
    <h2>Ежемесячный денежный поток по счетам</h2>
    <p class="hint">Дивиденды и купоны, поступившие на каждый счёт помесячно (без сводного «по всем счетам», чтобы не задваивать)</p>
    <div class="chart-wrap"><svg id="accFlowsChart" viewBox="0 0 1080 260"></svg><div class="tooltip" id="accFlowsTip"></div></div>
    <div class="legend" id="accFlowsLegend"></div>
</div>

<div class="card">
    <h2>Дивиденды и купоны по месяцам (выбранный счёт)</h2>
    <p class="hint" id="flowsHint">Фактические выплаты, полученные на счёт</p>
    <div class="chart-wrap"><svg id="flowsChart" viewBox="0 0 1080 260"></svg><div class="tooltip" id="flowsTip"></div></div>
    <div class="legend" id="flowsLegend"></div>
</div>

<div class="card">
    <div class="card-head">
        <div>
            <h2>Все позиции портфеля</h2>
            <p class="hint">классификация брокера · нажмите на заголовок для сортировки</p>
        </div>
        <div class="chips" id="catChips"></div>
    </div>
    <div class="table-scroll">
        <table>
            <thead>
                <tr>
                    <th class="sortable" data-k="name">Бумага</th>
                    <th class="sortable" data-k="category">Категория</th>
                    <th class="sortable num" data-k="qty">Кол-во</th>
                    <th class="sortable num" data-k="price">Цена</th>
                    <th class="sortable num" data-k="avg_price">Ср. цена</th>
                    <th class="sortable num" data-k="change_pct">Изм., %</th>
                    <th class="sortable num" data-k="value">Стоимость</th>
                    <th class="sortable num" data-k="share_pct">Доля</th>
                </tr>
            </thead>
            <tbody id="holdingsBody"></tbody>
        </table>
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
  const kpis = [
    {lbl:'Стоимость портфеля', val: DATA.totalValue!=null?fmtRubShort(DATA.totalValue):'—',
     delta: DATA.totalProfitPct!=null? fmtPct(DATA.totalProfitPct)+' с начала периода' : '', dcls: (DATA.totalProfitPct||0)>=0?'up':'down'},
    {lbl:'Прибыль за период', val: DATA.totalProfit!=null?fmtRubShort(DATA.totalProfit):'—', delta:'на '+(DATA.reportDate||'—'), dcls:(DATA.totalProfit||0)>=0?'up':'down'},
    {lbl:'Дивиденды и купоны', val: fmtRubShort(DATA.dividendsYtd||0), delta:'с начала периода отчёта', dcls:'up'},
    {lbl:'Комиссии и налоги', val: DATA.feesTotal!=null?fmtRubShort(DATA.feesTotal):'—', delta:'за период', dcls:'down'},
  ];
  document.getElementById('kpis').innerHTML = kpis.map(k=>`
    <div class="kpi">
      <div class="lbl">${k.lbl}</div>
      <div class="val">${k.val}</div>
      <div class="delta ${k.dcls}">${k.delta}</div>
    </div>`).join('');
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
  const vmax = Math.max(...items.map(h=>Math.abs(h.change_pct)))*1.1 || 1;
  const xScale = v => (v/vmax) * (iw/2);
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

/* ---------------- Monthly dividends/coupons ---------------- */
function drawFlows(){
  const svg = document.getElementById('flowsChart');
  svg.innerHTML='';
  const rows = DATA.monthlyFlows;
  if(rows.length===0) return;
  const W=1080,H=260, M={l:70,r:20,t:14,b:34};
  const iw=W-M.l-M.r, ih=H-M.t-M.b;
  const n = rows.length;
  const vmax = niceMax(Math.max(...rows.map(r=>r.dividends+r.coupons))*1.15);
  const bw=(iw/n)*0.55;
  const x = i => M.l + (iw*i/n) + (iw/n-bw)/2;
  const y = v => M.t + ih - (v/vmax)*ih;
  for(let t=0;t<=3;t++){ const v=vmax*t/3, yy=y(v);
    svg.appendChild(svgEl('line',{x1:M.l,x2:W-M.r,y1:yy,y2:yy,class:'grid-line'}));
    const lbl=svgEl('text',{x:M.l-10,y:yy+4,class:'axis-text','text-anchor':'end'}); lbl.textContent=fmtRubShort(v); svg.appendChild(lbl);
  }
  const accent = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim();
  const accent2 = getComputedStyle(document.documentElement).getPropertyValue('--accent-2').trim();
  const tip = document.getElementById('flowsTip');
  rows.forEach((r,i)=>{
    const bx=x(i);
    const yDiv0 = y(0), yDiv1 = y(r.dividends);
    svg.appendChild(svgEl('rect',{x:bx,y:yDiv1,width:bw,height:Math.max(yDiv0-yDiv1,0),fill:accent,rx:2}));
    const yCop1 = y(r.dividends+r.coupons);
    svg.appendChild(svgEl('rect',{x:bx,y:yCop1,width:bw,height:Math.max(yDiv1-yCop1-1,0),fill:accent2,rx:2}));
    const hit=svgEl('rect',{x:bx-2,y:M.t,width:bw+4,height:ih,fill:'transparent'});
    hit.addEventListener('mousemove', ()=>{
      const box=svg.getBoundingClientRect();
      tip.style.left=((bx+bw/2)/W*box.width)+'px'; tip.style.top=((yCop1-14)/H*box.height)+'px'; tip.style.opacity=1;
      tip.innerHTML=`<b>${r.month}</b><br>Дивиденды: ${fmtRubShort(r.dividends)}<br>Купоны: ${fmtRubShort(r.coupons)}`;
    });
    hit.addEventListener('mouseleave', ()=> tip.style.opacity=0);
    svg.appendChild(hit);
    const lbl=svgEl('text',{x:bx+bw/2,y:H-10,class:'axis-text','text-anchor':'middle'}); lbl.textContent=r.month; svg.appendChild(lbl);
  });
  document.getElementById('flowsLegend').innerHTML = `
    <div class="legend-item"><span class="swatch" style="background:${accent}"></span>Дивиденды</div>
    <div class="legend-item"><span class="swatch" style="background:${accent2}"></span>Купоны</div>`;
}

/* ---------------- Holdings table ---------------- */
let activeCat = 'Все';
let sortKey = 'value', sortDir = -1;
function renderTable(){
  const cats = ['Все', ...new Set(DATA.holdings.map(h=>h.category))];
  document.getElementById('catChips').innerHTML = cats.map(c=>`<button class="chip ${c===activeCat?'active':''}" data-c="${c}">${c}</button>`).join('');
  let rows = DATA.holdings.filter(h=> activeCat==='Все' || h.category===activeCat);
  rows = rows.slice().sort((a,b)=>{
    const av=a[sortKey], bv=b[sortKey];
    if(av==null && bv==null) return 0;
    if(av==null) return 1; if(bv==null) return -1;
    return (av>bv?1:av<bv?-1:0)*sortDir;
  });
  document.getElementById('holdingsBody').innerHTML = rows.map(h=>`
    <tr>
      <td>${h.name}</td>
      <td><span class="layer-tag" style="background:${catColor(h.category)}">${h.category}</span></td>
      <td class="num">${h.qty!=null? h.qty.toLocaleString('ru-RU',{maximumFractionDigits:2}) : '—'}</td>
      <td class="num">${h.price!=null? h.price.toLocaleString('ru-RU',{maximumFractionDigits:2}) : '—'}</td>
      <td class="num" style="color:var(--text-secondary);">${h.avg_price!=null? h.avg_price.toLocaleString('ru-RU',{maximumFractionDigits:2}) : '—'}</td>
      <td class="num" style="color:${h.change_pct==null?'var(--muted)':(h.change_pct>=0?'var(--good)':'var(--bad)')}; font-weight:700;">${h.change_pct!=null? fmtPct(h.change_pct,1) : '—'}</td>
      <td class="num">${h.value!=null? fmtRub(h.value) : '—'}</td>
      <td class="num">${h.share_pct!=null? (h.share_pct*100).toFixed(2)+'%' : '—'}</td>
    </tr>`).join('');
}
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

function drawAll(){ drawKpis(); drawCapChart(); drawDonut(); drawSectors(); drawMovers(); drawAccountFlows(); drawFlows(); renderTable(); }
drawAll();
if(window.matchMedia){ window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', drawAll); }
</script>

<?php endif; ?>
</main>
</body>
</html>

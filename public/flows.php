<?php
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';
require_login();
require_once APP_ROOT . '/includes/nav.php';
require_once APP_ROOT . '/includes/db.php';

$pdo = db();

$pdo->exec("CREATE TABLE IF NOT EXISTS monthly_flows (
    id INT AUTO_INCREMENT PRIMARY KEY,
    flow_month DATE NOT NULL,
    income DECIMAL(16,2) NULL,
    expense DECIMAL(16,2) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_month (flow_month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Первый заход: наполняем помесячную историю доходов/расходов из «Мои финансы.xlsx» (2024-2026). Дальше — из БД.
$count = (int)$pdo->query('SELECT COUNT(*) c FROM monthly_flows')->fetch()['c'];
if ($count === 0) {
    require APP_ROOT . '/includes/flows_seed.php';
    $stmt = $pdo->prepare('INSERT INTO monthly_flows (flow_month, income, expense) VALUES (?,?,?)');
    foreach ($seedFlows as $s) {
        $stmt->execute([$s['date'], $s['income'], $s['expense']]);
    }
}

// Уточнения по свежим месяцам (с августа 2026 итог расходов в таблице не включает
// «Рабочие вопросы» и «Внеплановые траты» — здесь сумма по всем категориям).
$updates = [
    ['2026-08-01', 1031270.81, 224282],
    ['2026-09-01', 530503.64, 285589],
];
$stmt = $pdo->prepare('INSERT INTO monthly_flows (flow_month, income, expense) VALUES (?,?,?)
    ON DUPLICATE KEY UPDATE income = VALUES(income), expense = VALUES(expense)');
foreach ($updates as $u) {
    $stmt->execute($u);
}

$rows = $pdo->query('SELECT * FROM monthly_flows ORDER BY flow_month ASC')->fetchAll();
$flows = array_map(function ($r) {
    return [
        'month' => $r['flow_month'],
        'income' => $r['income'] !== null ? (float)$r['income'] : null,
        'expense' => $r['expense'] !== null ? (float)$r['expense'] : null,
    ];
}, $rows);

$pageData = ['flows' => $flows];
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Доходы и расходы — дашборд</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=PT+Serif:wght@400;700&family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=6">
</head>
<body>
<?php render_nav('flows.php'); ?>
<main>

<div class="dash-header">
    <div>
        <p class="eyebrow">Личные финансы · денежный поток</p>
        <h1>Доходы и расходы по месяцам</h1>
        <p class="sub">По данным «Мои финансы.xlsx». Часть месяцев не заполнена в исходной таблице — на графике это просто пропуск</p>
    </div>
    <div class="asof" id="asOf"></div>
</div>

<div class="kpis" id="kpis"></div>

<div class="card">
    <h2>Доход и расход по месяцам</h2>
    <p class="hint">Зелёным — доход, красным — расход</p>
    <div class="chart-wrap"><svg id="flowChart" viewBox="0 0 1080 360"></svg><div class="tooltip" id="flowTip"></div></div>
    <div class="legend" id="flowLegend"></div>
</div>

<div class="card">
    <h2>Норма сбережений</h2>
    <p class="hint">(доход − расход) / доход, по месяцам, где известны обе величины</p>
    <div class="chart-wrap"><svg id="rateChart" viewBox="0 0 1080 220"></svg><div class="tooltip" id="rateTip"></div></div>
</div>

<div class="card">
    <h2>Таблица по месяцам</h2>
    <table id="flowTable">
        <thead><tr><th>Месяц</th><th>Доход</th><th>Расход</th><th>Экономия</th><th>% сбережений</th></tr></thead>
        <tbody></tbody>
    </table>
</div>

<script>
const DATA = <?= json_encode($pageData, JSON_UNESCAPED_UNICODE) ?>;

const fmtRub = n => n===null ? '—' : new Intl.NumberFormat('ru-RU',{maximumFractionDigits:0}).format(Math.round(n)) + ' ₽';
const fmtRubShort = n => {
  if(n===null) return '—';
  const a = Math.abs(n);
  if(a>=1e6) return (n/1e6).toLocaleString('ru-RU',{maximumFractionDigits:1}) + ' млн ₽';
  if(a>=1e3) return (n/1e3).toLocaleString('ru-RU',{maximumFractionDigits:0}) + ' тыс ₽';
  return fmtRub(n);
};
const fmtPct = (n,digits=0) => n===null ? '—' : (n>=0?'+':'') + (n*100).toFixed(digits) + '%';
const monthsShort = ['Янв','Фев','Мар','Апр','Май','Июн','Июл','Авг','Сен','Окт','Ноя','Дек'];
const monthsFull = ['января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];
const fmtMonthShort = iso => { const d=new Date(iso); return monthsShort[d.getMonth()] + ' ' + String(d.getFullYear()).slice(2); };
const fmtMonthFull = iso => { const d=new Date(iso); return monthsShort[d.getMonth()] + ' ' + d.getFullYear(); };

let flows = DATA.flows.slice().sort((a,b)=> new Date(a.month)-new Date(b.month));
flows.forEach(f=>{ f.savings = (f.income!==null && f.expense!==null) ? f.income - f.expense : null; });
flows.forEach(f=>{ f.rate = (f.income!==null && f.expense!==null && f.income>0) ? f.savings/f.income : null; });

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

function drawKpis(){
  const withBoth = flows.filter(f=>f.income!==null && f.expense!==null);
  if(withBoth.length===0){ document.getElementById('kpis').innerHTML=''; return; }
  const avgIncome = withBoth.reduce((s,f)=>s+f.income,0)/withBoth.length;
  const avgExpense = withBoth.reduce((s,f)=>s+f.expense,0)/withBoth.length;
  const totalSaved = withBoth.reduce((s,f)=>s+f.savings,0);
  const avgRate = withBoth.reduce((s,f)=>s+f.rate,0)/withBoth.length;
  const last = flows[flows.length-1];

  const kpis = [
    {lbl:'Средний доход в месяц', val: fmtRubShort(avgIncome), delta: withBoth.length+' мес. с данными', dcls:''},
    {lbl:'Средний расход в месяц', val: fmtRubShort(avgExpense), delta: '', dcls:''},
    {lbl:'Средняя норма сбережений', val: fmtPct(avgRate), delta: 'накоплено за период: ' + fmtRubShort(totalSaved), dcls: avgRate>=0?'up':'down'},
  ];
  document.getElementById('kpis').innerHTML = kpis.map(k=>`
    <div class="kpi">
      <div class="lbl">${k.lbl}</div>
      <div class="val">${k.val}</div>
      <div class="delta ${k.dcls}">${k.delta}</div>
    </div>`).join('');
  document.getElementById('asOf').innerHTML = `Обновлено<br><b>${fmtMonthFull(last.month)}</b>`;
}

function drawFlowChart(){
  const svg = document.getElementById('flowChart');
  svg.innerHTML='';
  if(flows.length===0) return;
  const W=1080,H=360, M={l:70,r:20,t:16,b:36};
  const iw=W-M.l-M.r, ih=H-M.t-M.b;
  const n = flows.length;
  const vmax = niceMax(Math.max(...flows.map(f=>Math.max(f.income||0, f.expense||0)))*1.08);
  const y = v => M.t + ih - (v/vmax)*ih;
  const good = getComputedStyle(document.documentElement).getPropertyValue('--good').trim();
  const bad = getComputedStyle(document.documentElement).getPropertyValue('--bad').trim();
  for(let t=0;t<=5;t++){
    const v = vmax*t/5, yy=y(v);
    svg.appendChild(svgEl('line',{x1:M.l,x2:W-M.r,y1:yy,y2:yy,class:'grid-line'}));
    const lbl=svgEl('text',{x:M.l-10,y:yy+4,class:'axis-text','text-anchor':'end'}); lbl.textContent=fmtRubShort(v); svg.appendChild(lbl);
  }
  const slot = iw/n;
  const bw = Math.min(slot*0.36, 20);
  const tip = document.getElementById('flowTip');
  flows.forEach((f,i)=>{
    const cx = M.l + slot*i + slot/2;
    if(f.income!==null){
      const bx = cx - bw - 2, y0=y(0), y1=y(f.income);
      svg.appendChild(svgEl('rect',{x:bx,y:y1,width:bw,height:Math.max(y0-y1,0),fill:good,rx:2}));
    }
    if(f.expense!==null){
      const bx = cx + 2, y0=y(0), y1=y(f.expense);
      svg.appendChild(svgEl('rect',{x:bx,y:y1,width:bw,height:Math.max(y0-y1,0),fill:bad,rx:2}));
    }
    const hit = svgEl('rect',{x:cx-slot/2,y:M.t,width:slot,height:ih,fill:'transparent'});
    hit.addEventListener('mousemove', ()=>{
      const box = svg.getBoundingClientRect();
      tip.style.left = ((cx/W)*box.width)+'px'; tip.style.top = ((y(vmax*0.6)/H)*box.height)+'px'; tip.style.opacity=1;
      tip.innerHTML = `<b>${fmtMonthFull(f.month)}</b><br>Доход: ${fmtRub(f.income)}<br>Расход: ${fmtRub(f.expense)}<br>Экономия: ${fmtRub(f.savings)}`;
    });
    hit.addEventListener('mouseleave', ()=> tip.style.opacity=0);
    svg.appendChild(hit);
    if(i%2===0 || i===n-1){
      const lbl = svgEl('text',{x:cx, y:H-10, class:'axis-text','text-anchor':'middle'});
      lbl.textContent = fmtMonthShort(f.month); svg.appendChild(lbl);
    }
  });
  document.getElementById('flowLegend').innerHTML = `
    <div class="legend-item"><span class="swatch" style="background:${good}"></span>Доход</div>
    <div class="legend-item"><span class="swatch" style="background:${bad}"></span>Расход</div>`;
}

function drawRateChart(){
  const svg = document.getElementById('rateChart');
  svg.innerHTML='';
  const pts = flows.map((f,i)=>({f,i})).filter(p=>p.f.rate!==null);
  if(pts.length===0) return;
  const W=1080,H=220, M={l:70,r:20,t:16,b:34};
  const iw=W-M.l-M.r, ih=H-M.t-M.b;
  const n = flows.length;
  const x = i => n>1 ? M.l + (iw*i/(n-1)) : M.l+iw/2;
  const vmin = Math.min(0, ...pts.map(p=>p.f.rate));
  const vmax = Math.max(0.1, ...pts.map(p=>p.f.rate));
  const y = v => M.t + ih - ((v-vmin)/(vmax-vmin))*ih;
  const accent = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim();
  for(let t=0;t<=4;t++){
    const v = vmin + (vmax-vmin)*t/4, yy=y(v);
    svg.appendChild(svgEl('line',{x1:M.l,x2:W-M.r,y1:yy,y2:yy,class:'grid-line'}));
    const lbl=svgEl('text',{x:M.l-10,y:yy+4,class:'axis-text','text-anchor':'end'}); lbl.textContent=fmtPct(v); svg.appendChild(lbl);
  }
  svg.appendChild(svgEl('line',{x1:M.l,x2:W-M.r,y1:y(0),y2:y(0),stroke:'var(--muted)','stroke-width':1}));
  let path = '';
  pts.forEach((p,idx)=>{ path += (idx===0?'M':' L') + ` ${x(p.i)} ${y(p.f.rate)}`; });
  svg.appendChild(svgEl('path',{d:path, fill:'none', stroke:accent, 'stroke-width':2.5,'stroke-linejoin':'round','stroke-linecap':'round'}));
  const tip = document.getElementById('rateTip');
  pts.forEach(p=>{
    const cx=x(p.i), cy=y(p.f.rate);
    const dot = svgEl('circle',{cx,cy,r:3.5, fill:'var(--surface)', stroke:accent,'stroke-width':2});
    svg.appendChild(dot);
    const hit = svgEl('rect',{x:cx-Math.max(iw/n/2,8), y:M.t, width:Math.max(iw/n,16), height:ih, fill:'transparent'});
    hit.addEventListener('mousemove', ()=>{
      const box = svg.getBoundingClientRect();
      tip.style.left = ((cx/W)*box.width)+'px'; tip.style.top = ((cy/H)*box.height)+'px'; tip.style.opacity=1;
      tip.innerHTML = `<b>${fmtMonthFull(p.f.month)}</b><br>${fmtPct(p.f.rate,1)}`;
      dot.setAttribute('r',5.5);
    });
    hit.addEventListener('mouseleave', ()=>{ tip.style.opacity=0; dot.setAttribute('r',3.5); });
    svg.appendChild(hit);
  });
  flows.forEach((f,i)=>{
    if(i%2===0 || i===n-1){
      const lbl = svgEl('text',{x:x(i), y:H-10, class:'axis-text','text-anchor':'middle'});
      lbl.textContent = fmtMonthShort(f.month); svg.appendChild(lbl);
    }
  });
}

function drawTable(){
  const tbody = document.querySelector('#flowTable tbody');
  tbody.innerHTML = flows.slice().reverse().map(f=>`
    <tr>
      <td>${fmtMonthFull(f.month)}</td>
      <td>${fmtRub(f.income)}</td>
      <td>${fmtRub(f.expense)}</td>
      <td class="${f.savings!==null ? (f.savings>=0?'up':'down') : ''}">${fmtRub(f.savings)}</td>
      <td class="${f.rate!==null ? (f.rate>=0?'up':'down') : ''}">${fmtPct(f.rate,1)}</td>
    </tr>`).join('');
}

function drawAll(){ drawKpis(); drawFlowChart(); drawRateChart(); drawTable(); }
drawAll();
if(window.matchMedia){ window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', drawAll); }
</script>
</main>
</body>
</html>

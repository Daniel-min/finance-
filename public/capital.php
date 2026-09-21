<?php
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';
require_login();
require_once APP_ROOT . '/includes/db.php';

$pdo = db();

$pdo->exec("CREATE TABLE IF NOT EXISTS capital_snapshots (
    id INT AUTO_INCREMENT PRIMARY KEY,
    snapshot_date DATE NOT NULL,
    usd_rate DECIMAL(10,4) NULL,
    financial_json TEXT NOT NULL,
    property_json TEXT NOT NULL,
    investments_json TEXT NOT NULL,
    total_rub DECIMAL(16,2) NOT NULL,
    total_usd DECIMAL(16,2) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_date (snapshot_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Первый заход на страницу: наполняем историю снимками из «Мои финансы.xlsx» (2019-2026), дальше всё живёт в БД.
$count = (int)$pdo->query('SELECT COUNT(*) c FROM capital_snapshots')->fetch()['c'];
if ($count === 0) {
    require APP_ROOT . '/includes/capital_seed.php';
    $stmt = $pdo->prepare('INSERT INTO capital_snapshots
        (snapshot_date, usd_rate, financial_json, property_json, investments_json, total_rub, total_usd)
        VALUES (?,?,?,?,?,?,?)');
    foreach ($seed as $s) {
        $stmt->execute([
            $s['date'],
            $s['usd_rate'],
            json_encode($s['financial'], JSON_UNESCAPED_UNICODE),
            json_encode($s['property'], JSON_UNESCAPED_UNICODE),
            json_encode($s['investments'], JSON_UNESCAPED_UNICODE),
            $s['total_rub'],
            $s['total_usd'],
        ]);
    }
}

// Разовая догрузка более ранней истории (2016-2024) из другого, старого приложения учёта финансов.
// Не трогает уже сохранённые снимки — вставляет только те даты, которых ещё нет (INSERT IGNORE по уникальному snapshot_date).
$hasLegacy = (int)$pdo->query("SELECT COUNT(*) c FROM capital_snapshots WHERE snapshot_date = '2016-12-31'")->fetch()['c'];
if ($hasLegacy === 0) {
    require APP_ROOT . '/includes/capital_seed_legacy.php';
    $stmt = $pdo->prepare('INSERT IGNORE INTO capital_snapshots
        (snapshot_date, usd_rate, financial_json, property_json, investments_json, total_rub, total_usd)
        VALUES (?,NULL,?,?,?,?,NULL)');
    foreach ($seedLegacy as $s) {
        $stmt->execute([
            $s['date'],
            json_encode($s['financial'], JSON_UNESCAPED_UNICODE),
            json_encode($s['property'], JSON_UNESCAPED_UNICODE),
            json_encode($s['investments'], JSON_UNESCAPED_UNICODE),
            $s['total_rub'],
        ]);
    }
}

$rows = $pdo->query('SELECT * FROM capital_snapshots ORDER BY snapshot_date ASC')->fetchAll();
$capital = array_map(function ($r) {
    return [
        'date' => $r['snapshot_date'],
        'usd_rate' => $r['usd_rate'] !== null ? (float)$r['usd_rate'] : null,
        'total_rub' => (float)$r['total_rub'],
        'total_usd' => $r['total_usd'] !== null ? (float)$r['total_usd'] : null,
        'financial' => json_decode($r['financial_json'], true) ?: [],
        'property' => json_decode($r['property_json'], true) ?: [],
        'investments' => json_decode($r['investments_json'], true) ?: [],
    ];
}, $rows);

$pageData = ['capital' => $capital];
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Капитал — дашборд</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=PT+Serif:wght@400;700&family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=5">
</head>
<body>
<nav><a href="index.php">← Дашборд</a> <a href="upload.php">Загрузить отчёт</a> <a href="calculator.php">Калькулятор</a> <span>Капитал</span> <a href="flows.php">Доходы/Расходы</a> <a href="logout.php" class="right">Выйти</a></nav>
<main>

<div class="dash-header">
    <div>
        <p class="eyebrow">Личные финансы · капитал</p>
        <h1>Капитал: наличные, недвижимость, вложения</h1>
        <p class="sub">Всё, что не в брокерском портфеле — счета, недвижимость, доли в проектах. По данным «Мои финансы.xlsx» и вашим снимкам</p>
    </div>
    <div class="asof" id="asOf"></div>
</div>

<div class="kpis" id="kpis"></div>

<div class="card">
    <h2>Рост капитала</h2>
    <p class="hint">Итоговая стоимость активов на каждый снимок</p>
    <div class="chart-wrap"><svg id="capChart" viewBox="0 0 1080 380"></svg><div class="tooltip" id="capTip"></div></div>
    <div class="legend" id="capLegend"></div>
</div>

<div class="card">
    <h2>Из чего складывается капитал</h2>
    <p class="hint">Финансы (счета, брокер, крипта) · Имущество (недвижимость, авто) · Вложения — по тем же снимкам</p>
    <div class="chart-wrap"><svg id="compChart" viewBox="0 0 1080 220"></svg><div class="tooltip" id="compTip"></div></div>
    <div class="legend" id="compLegend"></div>
</div>

<div class="card" id="snapCard">
    <div class="card-head">
        <div>
            <h2>Добавить снимок капитала</h2>
            <p class="hint">Обновите суммы по счетам, имуществу и вложениям — новая точка сохранится в базе и ляжет на графики выше</p>
        </div>
        <div class="snap-controls">
            <label class="snap-field">Дата снимка<input id="snapDate" type="date"></label>
            <label class="snap-field">Курс USD, ₽<input id="snapUsdRate" type="number" step="0.01"></label>
        </div>
    </div>
    <div class="snap-notice" id="snapNotice" hidden></div>
    <div class="snap-sections">
        <div class="snap-section">
            <div class="snap-section-head"><h3>Финансы</h3><button type="button" class="btn-add" data-add="financial">+ строка</button></div>
            <div class="snap-rows" id="snapRowsFinancial"></div>
        </div>
        <div class="snap-section">
            <div class="snap-section-head"><h3>Имущество</h3><button type="button" class="btn-add" data-add="property">+ строка</button></div>
            <div class="snap-rows" id="snapRowsProperty"></div>
        </div>
        <div class="snap-section">
            <div class="snap-section-head"><h3>Вложения</h3><button type="button" class="btn-add" data-add="investments">+ строка</button></div>
            <div class="snap-rows" id="snapRowsInvestments"></div>
        </div>
    </div>
    <div class="snap-footer">
        <div class="snap-total" id="snapTotal">Итого: —</div>
        <button type="button" id="snapSaveBtn">Сохранить снимок</button>
    </div>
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
const fmtUsd = n => '$' + new Intl.NumberFormat('en-US',{maximumFractionDigits:0}).format(Math.round(n));
const fmtPct = (n,digits=1) => (n>=0?'+':'') + (n*100).toFixed(digits) + '%';
const monthsShort = ['Янв','Фев','Мар','Апр','Май','Июн','Июл','Авг','Сен','Окт','Ноя','Дек'];
const fmtDateShort = iso => { const d=new Date(iso); return monthsShort[d.getMonth()] + ' ' + String(d.getFullYear()).slice(2); };
const fmtDateFull = iso => { const d=new Date(iso);
  const names=['января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];
  return d.getDate() + ' ' + names[d.getMonth()] + ' ' + d.getFullYear();
};

let cap = DATA.capital.slice().sort((a,b)=> new Date(a.date)-new Date(b.date));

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

/* ---------------- KPI strip ---------------- */
function drawKpis(){
  if(cap.length===0){ document.getElementById('kpis').innerHTML=''; return; }
  const first = cap[0], last = cap[cap.length-1];
  const years = Math.max((new Date(last.date)-new Date(first.date))/(365.25*24*3600*1000), 0.1);
  const mult = last.total_rub/first.total_rub;
  const cagr = Math.pow(mult, 1/years)-1;

  const kpis = [
    {lbl:'Капитал вне портфеля', val: fmtRubShort(last.total_rub), delta: (last.total_usd?fmtUsd(last.total_usd)+' по курсу '+(last.usd_rate||0).toFixed(0)+' ₽':''), dcls:''},
    {lbl:'Рост с ' + fmtDateShort(first.date), val: '×' + mult.toFixed(1), delta: 'CAGR ' + fmtPct(cagr) + ' в год', dcls:'up'},
    {lbl:'Снимков в истории', val: String(cap.length), delta: 'последний — ' + fmtDateFull(last.date), dcls:''},
  ];
  document.getElementById('kpis').innerHTML = kpis.map(k=>`
    <div class="kpi">
      <div class="lbl">${k.lbl}</div>
      <div class="val">${k.val}</div>
      <div class="delta ${k.dcls}">${k.delta}</div>
    </div>`).join('');
  document.getElementById('asOf').innerHTML = `Обновлено<br><b>${fmtDateFull(last.date)}</b>`;
}

/* ---------------- Net worth chart ---------------- */
function drawCapChart(){
  const svg = document.getElementById('capChart');
  svg.innerHTML='';
  if(cap.length===0) return;
  const W=1080,H=380, M={l:70,r:20,t:16,b:36};
  const iw=W-M.l-M.r, ih=H-M.t-M.b;
  const n = cap.length;
  const x = i => n>1 ? M.l + (iw*i/(n-1)) : M.l+iw/2;
  const vmax = niceMax(Math.max(...cap.map(d=>d.total_rub))*1.08);
  const y = v => M.t + ih - (v/vmax)*ih;
  for(let t=0;t<=5;t++){
    const v = vmax*t/5, yy=y(v);
    svg.appendChild(svgEl('line',{x1:M.l,x2:W-M.r,y1:yy,y2:yy,class:'grid-line'}));
    const lbl=svgEl('text',{x:M.l-10,y:yy+4,class:'axis-text','text-anchor':'end'}); lbl.textContent=fmtRubShort(v); svg.appendChild(lbl);
  }
  const accent = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim();
  let path = `M ${x(0)} ${y(cap[0].total_rub)}`;
  cap.forEach((d,i)=>{ if(i>0) path += ` L ${x(i)} ${y(d.total_rub)}`; });
  const areaPath = path + ` L ${x(n-1)} ${y(0)} L ${x(0)} ${y(0)} Z`;
  const defs = svgEl('defs',{});
  defs.innerHTML = `<linearGradient id="capGrad" x1="0" y1="0" x2="0" y2="1">
    <stop offset="0%" stop-color="${accent}" stop-opacity="0.28"/><stop offset="100%" stop-color="${accent}" stop-opacity="0"/>
  </linearGradient>`;
  svg.appendChild(defs);
  svg.appendChild(svgEl('path',{d:areaPath, fill:'url(#capGrad)', stroke:'none'}));
  svg.appendChild(svgEl('path',{d:path, fill:'none', stroke:accent, 'stroke-width':2.5,'stroke-linejoin':'round','stroke-linecap':'round'}));
  cap.forEach((d,i)=>{
    if(i%2===0 || i===n-1){
      const lbl = svgEl('text',{x:x(i), y:H-10, class:'axis-text','text-anchor':'middle'});
      lbl.textContent = fmtDateShort(d.date); svg.appendChild(lbl);
    }
  });
  const tip = document.getElementById('capTip');
  cap.forEach((d,i)=>{
    const cx=x(i), cy=y(d.total_rub);
    const dot = svgEl('circle',{cx,cy,r:3.5, fill:'var(--surface)', stroke:accent,'stroke-width':2});
    svg.appendChild(dot);
    const hit = svgEl('rect',{x:cx-Math.max(iw/n/2,8), y:M.t, width:Math.max(iw/n,16), height:ih, fill:'transparent'});
    hit.addEventListener('mousemove', ()=>{
      const box = svg.getBoundingClientRect();
      tip.style.left = ((cx/W)*box.width)+'px'; tip.style.top = ((cy/H)*box.height)+'px'; tip.style.opacity=1;
      tip.innerHTML = `<b>${fmtDateFull(d.date)}</b><br>${fmtRub(d.total_rub)}`;
      dot.setAttribute('r',5.5);
    });
    hit.addEventListener('mouseleave', ()=>{ tip.style.opacity=0; dot.setAttribute('r',3.5); });
    svg.appendChild(hit);
  });
  document.getElementById('capLegend').innerHTML = `<div class="legend-item"><span class="swatch" style="background:${accent}"></span>Итоговая стоимость</div>`;
}

/* ---------------- Composition stacked bars ---------------- */
function drawCompChart(){
  const svg = document.getElementById('compChart');
  svg.innerHTML='';
  if(cap.length===0) return;
  const W=1080,H=220, M={l:70,r:20,t:10,b:34};
  const iw=W-M.l-M.r, ih=H-M.t-M.b;
  const n = cap.length;
  const rows = cap.map(d=>({
    date:d.date,
    fin: Object.values(d.financial).reduce((s,v)=>s+v,0),
    prop: Object.values(d.property).reduce((s,v)=>s+v,0),
    inv: Object.values(d.investments).reduce((s,v)=>s+v,0),
  }));
  const totals = rows.map(r=>r.fin+r.prop+r.inv);
  const vmax = niceMax(Math.max(...totals)*1.05);
  const bw = (iw/n)*0.62;
  const x = i => M.l + (iw*i/n) + (iw/n - bw)/2;
  const y = v => M.t + ih - (v/vmax)*ih;
  const accent = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim();
  const accent2 = getComputedStyle(document.documentElement).getPropertyValue('--accent-2').trim();
  const accent3 = getComputedStyle(document.documentElement).getPropertyValue('--accent-3').trim();
  for(let t=0;t<=3;t++){
    const v = vmax*t/3, yy=y(v);
    svg.appendChild(svgEl('line',{x1:M.l,x2:W-M.r,y1:yy,y2:yy,class:'grid-line'}));
    const lbl=svgEl('text',{x:M.l-10,y:yy+4,class:'axis-text','text-anchor':'end'}); lbl.textContent=fmtRubShort(v); svg.appendChild(lbl);
  }
  const tip = document.getElementById('compTip');
  rows.forEach((r,i)=>{
    let acc=0; const bx=x(i);
    [['fin',r.fin,accent],['prop',r.prop,accent2],['inv',r.inv,accent3]].forEach(([k,v,color])=>{
      if(v<=0) return;
      const y0=y(acc), y1=y(acc+v);
      svg.appendChild(svgEl('rect',{x:bx,y:y1,width:bw,height:Math.max(y0-y1-1,0),fill:color,rx:2}));
      acc+=v;
    });
    const hit = svgEl('rect',{x:bx-2,y:M.t,width:bw+4,height:ih,fill:'transparent'});
    hit.addEventListener('mousemove', ()=>{
      const box=svg.getBoundingClientRect();
      tip.style.left=((bx+bw/2)/W*box.width)+'px'; tip.style.top=((y(acc)-14)/H*box.height)+'px'; tip.style.opacity=1;
      tip.innerHTML = `<b>${fmtDateFull(r.date)}</b><br>Финансы: ${fmtRubShort(r.fin)}<br>Имущество: ${fmtRubShort(r.prop)}<br>Вложения: ${fmtRubShort(r.inv)}`;
    });
    hit.addEventListener('mouseleave', ()=> tip.style.opacity=0);
    svg.appendChild(hit);
    if(i%2===0 || i===n-1){
      const lbl=svgEl('text',{x:bx+bw/2,y:H-10,class:'axis-text','text-anchor':'middle'}); lbl.textContent=fmtDateShort(r.date); svg.appendChild(lbl);
    }
  });
  document.getElementById('compLegend').innerHTML = `
    <div class="legend-item"><span class="swatch" style="background:${accent}"></span>Финансы (счета, брокер, крипта)</div>
    <div class="legend-item"><span class="swatch" style="background:${accent2}"></span>Имущество</div>
    <div class="legend-item"><span class="swatch" style="background:${accent3}"></span>Вложения</div>`;
}

/* ---------------- Add capital snapshot ---------------- */
let snapSections = { financial: [], property: [], investments: [] };
const SNAP_CONTAINER = { financial: 'snapRowsFinancial', property: 'snapRowsProperty', investments: 'snapRowsInvestments' };

function escapeAttr(s){ return String(s).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;'); }
function parseMoneySnap(s){ return Number(String(s).replace(/\s/g,'').replace(',', '.')) || 0; }
function formatMoneySnap(n){ return Number(n).toLocaleString('ru-RU', {maximumFractionDigits:2}); }

function seedSnapFromLatest(){
  if(cap.length===0){
    snapSections = { financial: [], property: [], investments: [] };
    document.getElementById('snapUsdRate').value = '';
  } else {
    const last = cap[cap.length-1];
    snapSections.financial = Object.entries(last.financial).map(([name,value])=>({name,value}));
    snapSections.property = Object.entries(last.property).map(([name,value])=>({name,value}));
    snapSections.investments = Object.entries(last.investments).map(([name,value])=>({name,value}));
    document.getElementById('snapUsdRate').value = last.usd_rate || '';
  }
  document.getElementById('snapDate').value = new Date().toISOString().slice(0,10);
}

function syncSnapFromDom(section){
  const rows = document.querySelectorAll('#'+SNAP_CONTAINER[section]+' .snap-row');
  snapSections[section] = Array.from(rows).map(r=>({
    name: r.querySelector('.snap-name').value,
    value: parseMoneySnap(r.querySelector('.snap-value').value),
  }));
}

function computeSnapTotalFromDom(){
  let total = 0;
  Object.values(SNAP_CONTAINER).forEach(id=>{
    document.querySelectorAll('#'+id+' .snap-value').forEach(inp=> total += parseMoneySnap(inp.value));
  });
  return total;
}
function updateSnapTotal(){
  document.getElementById('snapTotal').textContent = 'Итого: ' + fmtRubShort(computeSnapTotalFromDom());
}

function renderSnapSection(section){
  const el = document.getElementById(SNAP_CONTAINER[section]);
  el.innerHTML = snapSections[section].map((row,i)=>`
    <div class="snap-row" data-i="${i}">
      <input type="text" class="snap-name" value="${escapeAttr(row.name)}" placeholder="Название">
      <input type="text" inputmode="decimal" class="snap-value" value="${escapeAttr(formatMoneySnap(row.value))}">
      <button type="button" class="btn-remove" data-remove="${section}:${i}" title="Удалить строку">×</button>
    </div>`).join('');
}
function renderAllSnapRows(){
  renderSnapSection('financial');
  renderSnapSection('property');
  renderSnapSection('investments');
  updateSnapTotal();
}

function showSnapNotice(text, isError){
  const el = document.getElementById('snapNotice');
  el.textContent = text;
  el.hidden = false;
  el.classList.toggle('error', !!isError);
}

async function saveSnapshot(){
  syncSnapFromDom('financial');
  syncSnapFromDom('property');
  syncSnapFromDom('investments');

  const dateStr = document.getElementById('snapDate').value;
  if(!dateStr){ showSnapNotice('Укажите дату снимка', true); return; }
  const usdRateInput = Number(document.getElementById('snapUsdRate').value);
  const usdRate = usdRateInput > 0 ? usdRateInput : null;

  const toObj = arr => { const o={}; arr.forEach(r=>{ const name=r.name.trim(); if(name) o[name]=r.value; }); return o; };
  const financial = toObj(snapSections.financial);
  const property = toObj(snapSections.property);
  const investments = toObj(snapSections.investments);
  const totalRub = [financial,property,investments].reduce((s,o)=> s+Object.values(o).reduce((a,b)=>a+b,0), 0);
  if(totalRub<=0){ showSnapNotice('Сумма снимка получилась нулевой — проверьте значения', true); return; }

  const btn = document.getElementById('snapSaveBtn');
  btn.disabled = true;
  showSnapNotice('Сохраняю…', false);
  try{
    const resp = await fetch('capital_save.php', {
      method: 'POST',
      headers: {'Content-Type':'application/json'},
      body: JSON.stringify({ date: dateStr, usd_rate: usdRate, financial, property, investments }),
    });
    const data = await resp.json();
    if(!resp.ok || data.error){
      showSnapNotice('Не удалось сохранить: ' + (data.error || resp.status), true);
      btn.disabled = false;
      return;
    }
    showSnapNotice('Снимок сохранён, обновляю графики…', false);
    setTimeout(()=> window.location.reload(), 500);
  }catch(err){
    showSnapNotice('Ошибка сети — снимок не сохранён', true);
    btn.disabled = false;
  }
}

document.getElementById('snapCard').addEventListener('click', e=>{
  const addBtn = e.target.closest('[data-add]');
  if(addBtn){
    const section = addBtn.dataset.add;
    syncSnapFromDom(section);
    snapSections[section].push({name:'', value:0});
    renderAllSnapRows();
    return;
  }
  const rmBtn = e.target.closest('[data-remove]');
  if(rmBtn){
    const [section, idxStr] = rmBtn.dataset.remove.split(':');
    syncSnapFromDom(section);
    snapSections[section].splice(Number(idxStr),1);
    renderAllSnapRows();
    return;
  }
  if(e.target.id==='snapSaveBtn'){ saveSnapshot(); }
});
document.getElementById('snapCard').addEventListener('input', e=>{
  if(e.target.classList.contains('snap-value') || e.target.classList.contains('snap-name')) updateSnapTotal();
});
document.getElementById('snapCard').addEventListener('blur', e=>{
  if(e.target.classList.contains('snap-value')) e.target.value = formatMoneySnap(parseMoneySnap(e.target.value));
}, true);

function drawAll(){ drawKpis(); drawCapChart(); drawCompChart(); }
drawAll();
seedSnapFromLatest();
renderAllSnapRows();
if(window.matchMedia){ window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', drawAll); }
</script>
</main>
</body>
</html>

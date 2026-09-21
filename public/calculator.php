<?php
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';
require_login();
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Калькулятор сложных процентов — Портфель</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=PT+Serif:wght@400;700&family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=5">
</head>
<body>
<nav><a href="index.php">← Дашборд</a> <a href="upload.php">Загрузить отчёт</a> <span>Калькулятор</span> <a href="capital.php">Капитал</a> <a href="flows.php">Доходы/Расходы</a> <a href="logout.php" class="right">Выйти</a></nav>
<main>

<div class="dash-header">
    <div>
        <p class="eyebrow">Личные финансы · планирование</p>
        <h1>Калькулятор сложных процентов</h1>
        <p class="sub">Рост капитала с учётом ежемесячного пополнения, инфляции и контр-инфляционного роста стоимости актива</p>
    </div>
</div>

<div class="card">
    <h2>Параметры расчёта</h2>
    <div class="calc-grid">
        <div class="field">
            <label for="f_capital"><span class="dot" style="background:var(--accent)"></span>Текущий капитал</label>
            <div class="unit-input"><input type="text" inputmode="numeric" id="f_capital" value="1 000 000"><span>₽</span></div>
        </div>
        <div class="field">
            <label for="f_growth"><span class="dot" style="background:var(--accent-2)"></span>Проценты роста (годовых)</label>
            <div class="unit-input"><input type="number" id="f_growth" value="10" step="0.1"><span>%</span></div>
        </div>
        <div class="field">
            <label for="f_years"><span class="dot" style="background:var(--accent-4)"></span>Количество лет</label>
            <div class="unit-input"><input type="number" id="f_years" value="10" min="1" max="60" step="1"><span>лет</span></div>
        </div>
        <div class="field">
            <label for="f_inflation"><span class="dot" style="background:var(--bad)"></span>Уровень инфляции (годовых)</label>
            <div class="unit-input"><input type="number" id="f_inflation" value="6" step="0.1"><span>%</span></div>
        </div>
        <div class="field">
            <label for="f_counter"><span class="dot" style="background:var(--accent-3)"></span>Контр-инфляция — рост стоимости актива (годовых)</label>
            <div class="unit-input"><input type="number" id="f_counter" value="0" step="0.1"><span>%</span></div>
        </div>
        <div class="field">
            <label for="f_monthly"><span class="dot" style="background:var(--accent-5)"></span>Пополнение капитала ежемесячно</label>
            <div class="unit-input"><input type="text" inputmode="numeric" id="f_monthly" value="0"><span>₽</span></div>
        </div>
    </div>
    <div class="calc-note">
        <span>ℹ️</span>
        <span><b>Номинальная доходность</b> = проценты роста + контр-инфляция, начисляется ежемесячно вместе с пополнением. <b>Реальная стоимость</b> — номинал, пересчитанный в сегодняшние деньги делением на (1 + инфляция)<sup>лет</sup>.</span>
    </div>
</div>

<div class="kpis" id="calcKpis"></div>

<div class="card">
    <h2>Капитал во времени</h2>
    <p class="hint">Сплошная линия — номинальная стоимость, пунктир — в сегодняшних деньгах (с поправкой на инфляцию)</p>
    <div class="chart-wrap"><svg id="calcChart" viewBox="0 0 1080 320"></svg><div class="tooltip" id="calcTip"></div></div>
</div>

<div class="card">
    <h2>Расчёт по годам</h2>
    <div class="table-scroll">
        <table>
            <thead>
                <tr>
                    <th>Год</th>
                    <th class="num">Внесено с начала</th>
                    <th class="num">Номинальная стоимость</th>
                    <th class="num">В сегодняшних деньгах</th>
                    <th class="num">Реальная прибыль</th>
                </tr>
            </thead>
            <tbody id="calcBody"></tbody>
        </table>
    </div>
</div>

<script>
const fmtRub = n => new Intl.NumberFormat('ru-RU',{maximumFractionDigits:0}).format(Math.round(n)) + ' ₽';
const fmtRubShort = n => {
  const a = Math.abs(n);
  if(a>=1e6) return (n/1e6).toLocaleString('ru-RU',{maximumFractionDigits:1}) + ' млн ₽';
  if(a>=1e3) return (n/1e3).toLocaleString('ru-RU',{maximumFractionDigits:0}) + ' тыс ₽';
  return fmtRub(n);
};
const fmtPct = (n,digits=1) => (n>=0?'+':'') + (n*100).toFixed(digits) + '%';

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

function numVal(id){
  return parseFloat(String(document.getElementById(id).value).replace(/\s/g,'').replace(',', '.'));
}

function computeSeries(){
  const capital0 = Math.max(0, numVal('f_capital') || 0);
  const growth = numVal('f_growth') || 0;
  const years = Math.max(1, Math.round(numVal('f_years') || 0));
  const inflation = numVal('f_inflation') || 0;
  const counter = numVal('f_counter') || 0;
  const monthly = Math.max(0, numVal('f_monthly') || 0);

  const monthlyRate = (growth + counter) / 100 / 12;
  let nominal = capital0;
  let contributed = capital0;
  const rows = [{ year: 0, nominal, contributed, real: nominal }];
  for(let y=1; y<=years; y++){
    for(let m=0; m<12; m++){
      nominal = nominal * (1 + monthlyRate) + monthly;
      contributed += monthly;
    }
    const real = nominal / Math.pow(1 + inflation/100, y);
    rows.push({ year: y, nominal, contributed, real });
  }
  return rows;
}

function drawKpis(rows){
  const last = rows[rows.length-1];
  const profitReal = last.real - last.contributed;
  const kpis = [
    { lbl:'Итоговый капитал (номинал)', val: fmtRubShort(last.nominal), delta: 'через ' + (rows.length-1) + ' лет', dcls:'up' },
    { lbl:'В сегодняшних деньгах', val: fmtRubShort(last.real), delta: 'с поправкой на инфляцию', dcls:'up' },
    { lbl:'Всего внесено', val: fmtRubShort(last.contributed), delta: 'капитал + пополнения', dcls:'' },
    { lbl:'Реальная прибыль', val: fmtRubShort(profitReal), delta: fmtPct(last.contributed>0? profitReal/last.contributed : 0) + ' к внесённому', dcls: profitReal>=0?'up':'down' },
  ];
  document.getElementById('calcKpis').innerHTML = kpis.map(k=>`
    <div class="kpi">
      <div class="lbl">${k.lbl}</div>
      <div class="val">${k.val}</div>
      <div class="delta ${k.dcls}">${k.delta}</div>
    </div>`).join('');
}

function drawChart(rows){
  const svg = document.getElementById('calcChart');
  svg.innerHTML='';
  const W=1080,H=320, M={l:80,r:20,t:16,b:36};
  const iw=W-M.l-M.r, ih=H-M.t-M.b;
  const n = rows.length;
  const vmax = niceMax(Math.max(...rows.map(d=>d.nominal))*1.08);
  const x = i => n>1 ? M.l + (iw*i/(n-1)) : M.l+iw/2;
  const y = v => M.t + ih - (v/vmax)*ih;
  for(let t=0;t<=5;t++){
    const v=vmax*t/5, yy=y(v);
    svg.appendChild(svgEl('line',{x1:M.l,x2:W-M.r,y1:yy,y2:yy,class:'grid-line'}));
    const lbl=svgEl('text',{x:M.l-10,y:yy+4,class:'axis-text','text-anchor':'end'}); lbl.textContent=fmtRubShort(v); svg.appendChild(lbl);
  }
  const accent = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim();
  const muted = getComputedStyle(document.documentElement).getPropertyValue('--muted').trim();

  let nomPath = `M ${x(0)} ${y(rows[0].nominal)}`;
  rows.forEach((d,i)=>{ if(i>0) nomPath += ` L ${x(i)} ${y(d.nominal)}`; });
  const areaPath = nomPath + ` L ${x(n-1)} ${y(0)} L ${x(0)} ${y(0)} Z`;
  const defs = svgEl('defs',{});
  defs.innerHTML = `<linearGradient id="calcGrad" x1="0" y1="0" x2="0" y2="1">
    <stop offset="0%" stop-color="${accent}" stop-opacity="0.28"/><stop offset="100%" stop-color="${accent}" stop-opacity="0"/>
  </linearGradient>`;
  svg.appendChild(defs);
  svg.appendChild(svgEl('path',{d:areaPath, fill:'url(#calcGrad)', stroke:'none'}));
  svg.appendChild(svgEl('path',{d:nomPath, fill:'none', stroke:accent, 'stroke-width':2.5,'stroke-linejoin':'round','stroke-linecap':'round'}));

  let realPath = `M ${x(0)} ${y(rows[0].real)}`;
  rows.forEach((d,i)=>{ if(i>0) realPath += ` L ${x(i)} ${y(d.real)}`; });
  svg.appendChild(svgEl('path',{d:realPath, fill:'none', stroke:muted, 'stroke-width':2,'stroke-dasharray':'5 4','stroke-linejoin':'round','stroke-linecap':'round'}));

  rows.forEach((d,i)=>{
    const lbl=svgEl('text',{x:x(i),y:H-10,class:'axis-text','text-anchor':'middle'}); lbl.textContent=d.year; svg.appendChild(lbl);
  });

  const tip = document.getElementById('calcTip');
  rows.forEach((d,i)=>{
    const cx=x(i);
    const hit = svgEl('rect',{x:cx-Math.max(iw/n/2,8), y:M.t, width:Math.max(iw/n,16), height:ih, fill:'transparent'});
    hit.addEventListener('mousemove', ()=>{
      const box = svg.getBoundingClientRect();
      const cy = y(d.nominal);
      tip.style.left = ((cx/W)*box.width)+'px'; tip.style.top = ((cy/H)*box.height)+'px'; tip.style.opacity=1;
      tip.innerHTML = `<b>Год ${d.year}</b><br>Номинал: ${fmtRub(d.nominal)}<br>Сегодняшние деньги: ${fmtRub(d.real)}`;
    });
    hit.addEventListener('mouseleave', ()=> tip.style.opacity=0);
    svg.appendChild(svgEl('circle',{cx,cy:y(d.nominal),r:3.5, fill:'var(--surface)', stroke:accent,'stroke-width':2}));
    svg.appendChild(hit);
  });
}

function drawTable(rows){
  document.getElementById('calcBody').innerHTML = rows.map(d=>{
    const profitReal = d.real - d.contributed;
    return `<tr>
      <td>${d.year}</td>
      <td class="num">${fmtRub(d.contributed)}</td>
      <td class="num">${fmtRub(d.nominal)}</td>
      <td class="num">${fmtRub(d.real)}</td>
      <td class="num" style="color:${profitReal>=0?'var(--good)':'var(--bad)'}; font-weight:700;">${fmtRub(profitReal)}</td>
    </tr>`;
  }).join('');
}

function recalc(){
  const rows = computeSeries();
  drawKpis(rows);
  drawChart(rows);
  drawTable(rows);
}

function formatThousands(digits){
  return digits.replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
}
document.querySelectorAll('#f_capital,#f_monthly').forEach(el=>{
  el.addEventListener('input', ()=>{
    const cursorFromEnd = el.value.length - el.selectionStart;
    const digits = el.value.replace(/\D/g,'');
    el.value = formatThousands(digits);
    const pos = Math.max(0, el.value.length - cursorFromEnd);
    el.setSelectionRange(pos, pos);
    recalc();
  });
});
document.querySelectorAll('#f_growth,#f_years,#f_inflation,#f_counter').forEach(el=>{
  el.addEventListener('input', recalc);
});
recalc();
if(window.matchMedia){ window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', recalc); }
</script>

</main>
</body>
</html>

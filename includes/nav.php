<?php
function render_nav(string $current): void
{
    static $assetsDone = false;

    $main = [
        'index.php' => 'Портфель',
        'screener.php' => 'Скринер',
        'digest.php' => 'Дайджест',
        'capital.php' => 'Капитал',
    ];
    $more = [
        'upload.php' => 'Загрузить отчёт',
        'calculator.php' => 'Калькулятор',
        'flows.php' => 'Доходы/Расходы',
    ];
    // старые адреса скринера подсвечивают его же
    if ($current === 'stocks.php' || $current === 'funds.php') {
        $current = 'screener.php';
    }
    $moreActive = isset($more[$current]);

    if (!$assetsDone) {
        $assetsDone = true;
        echo <<<'HTML'
<style>
nav.topnav{ position:relative; flex-wrap:wrap; gap:4px; padding:8px 24px; }
nav.topnav a, nav.topnav .nav-more-btn{
  color:var(--accent); text-decoration:none; font-weight:600; font:inherit; font-weight:600;
  padding:7px 12px; border-radius:8px; border:0; background:none; cursor:pointer; line-height:1.2; display:inline-block;
}
nav.topnav a:hover, nav.topnav .nav-more-btn:hover{ background:var(--surface-2); }
nav.topnav a.active, nav.topnav .nav-more-btn.active{ background:var(--accent); color:#fff; }
nav.topnav .nav-links{ display:flex; align-items:center; gap:4px; flex:1; flex-wrap:wrap; }
nav.topnav .nav-more{ position:relative; }
nav.topnav .nav-more-menu{
  display:none; position:absolute; top:calc(100% + 4px); left:0; z-index:60; min-width:190px; padding:6px;
  background:var(--surface); border:1px solid var(--border); border-radius:10px; box-shadow:0 10px 28px rgba(0,0,0,.18);
}
nav.topnav .nav-more.open .nav-more-menu{ display:block; }
nav.topnav .nav-more-menu a{ display:block; white-space:nowrap; }
nav.topnav .nav-exit{ margin-left:auto; font-size:13px; color:var(--muted); font-weight:500; }
nav.topnav .nav-burger{ display:none; margin-left:auto; padding:7px 10px; font-size:20px; line-height:1; }
@media (max-width:760px){
  nav.topnav{ padding:8px 12px; }
  nav.topnav .nav-burger{ display:inline-block; }
  nav.topnav .nav-links{ display:none; flex:none; width:100%; flex-direction:column; align-items:stretch; order:3; padding-top:6px; }
  nav.topnav.open .nav-links{ display:flex; }
  nav.topnav .nav-links a, nav.topnav .nav-more-btn{ display:block; text-align:left; width:100%; padding:10px 12px; }
  nav.topnav .nav-more{ display:contents; }
  nav.topnav .nav-more-btn{ display:none; }
  nav.topnav .nav-more-menu{ display:block; position:static; border:0; box-shadow:none; padding:0; background:none; }
  nav.topnav .nav-exit{ margin-left:0; font-size:15px; }
}
</style>
<script>
document.addEventListener('DOMContentLoaded', function(){
  document.querySelectorAll('nav.topnav').forEach(function(nav){
    var more = nav.querySelector('.nav-more'), btn = nav.querySelector('.nav-more-btn'), bg = nav.querySelector('.nav-burger');
    if (btn) btn.addEventListener('click', function(e){ e.stopPropagation(); var o = more.classList.toggle('open'); btn.setAttribute('aria-expanded', o ? 'true' : 'false'); });
    if (bg) bg.addEventListener('click', function(e){ e.stopPropagation(); var o = nav.classList.toggle('open'); bg.setAttribute('aria-expanded', o ? 'true' : 'false'); });
    document.addEventListener('click', function(e){ if (more && !more.contains(e.target)) more.classList.remove('open'); });
    document.addEventListener('keydown', function(e){ if (e.key === 'Escape' && more) more.classList.remove('open'); });
  });
});
</script>

HTML;
    }

    echo '<nav class="topnav"><button type="button" class="nav-burger" aria-label="Меню" aria-expanded="false">☰</button><div class="nav-links">';
    foreach ($main as $href => $label) {
        echo '<a href="' . $href . '"' . ($href === $current ? ' class="active" aria-current="page"' : '') . '>' . $label . '</a>';
    }
    echo '<div class="nav-more"><button type="button" class="nav-more-btn' . ($moreActive ? ' active' : '') . '" aria-expanded="false">Ещё ▾</button><div class="nav-more-menu">';
    foreach ($more as $href => $label) {
        echo '<a href="' . $href . '"' . ($href === $current ? ' class="active" aria-current="page"' : '') . '>' . $label . '</a>';
    }
    echo '</div></div>';
    echo '<a href="logout.php" class="nav-exit">Выйти</a></div></nav>';
}

<?php
function render_nav(string $current): void
{
    $items = [
        'index.php' => 'Портфель',
        'digest.php' => 'Дайджест',
        'upload.php' => 'Загрузить отчёт',
        'calculator.php' => 'Калькулятор',
        'capital.php' => 'Капитал',
        'flows.php' => 'Доходы/Расходы',
    ];
    echo '<nav>';
    foreach ($items as $href => $label) {
        echo $href === $current
            ? '<span>' . $label . '</span> '
            : '<a href="' . $href . '">' . $label . '</a> ';
    }
    echo '<a href="logout.php" class="right">Выйти</a></nav>';
}

<?php
// Скопируйте этот файл в config.php на сервере и заполните реальными значениями.
// config.php никогда не коммитится в git (см. .gitignore).

// --- MySQL ---
define('DB_HOST', 'localhost');
define('DB_NAME', '');
define('DB_USER', '');
define('DB_PASS', '');

// --- Вход на сайт ---
// Хэш пароля: php -r "echo password_hash('ВАШ_ПАРОЛЬ', PASSWORD_DEFAULT), PHP_EOL;"
define('SITE_PASSWORD_HASH', '');

// --- Python-парсер PDF ---
// Пути подобраны под окружение REG.RU (ISPmanager), см. README для проверки командой в Shell-клиенте.
define('PYTHON_BIN', '/opt/python/python-3.8.8/bin/python3');
define('PYTHON_HOME', '/var/www/u3551689/data');
define('PYTHON_USER_SITE_PACKAGES', '/var/www/u3551689/data/.local/lib/python3.8/site-packages');
define('PARSER_SCRIPT', __DIR__ . '/parser/vtb_report_parser.py');

// --- Хранилище загруженных PDF (вне public/, чтобы не отдавались напрямую по URL) ---
define('UPLOAD_DIR', __DIR__ . '/storage/uploads');
define('MAX_UPLOAD_BYTES', 15 * 1024 * 1024);

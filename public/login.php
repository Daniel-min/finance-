<?php
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = (string)($_POST['password'] ?? '');
    if (SITE_PASSWORD_HASH !== '' && password_verify($password, SITE_PASSWORD_HASH)) {
        session_regenerate_id(true);
        $_SESSION['authed'] = true;
        header('Location: index.php');
        exit;
    }
    $error = 'Неверный пароль';
}
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<title>Вход — Портфель</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=PT+Serif:wght@400;700&family=Manrope:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/style.css?v=4">
</head>
<body class="centered">
<form method="post" class="card login-form">
    <h1>Вход</h1>
    <?php if ($error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <input type="password" name="password" placeholder="Пароль" autofocus required>
    <button type="submit">Войти</button>
</form>
</body>
</html>

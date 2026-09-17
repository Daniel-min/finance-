<?php
define('APP_ROOT', '/var/www/u3551689/data/portfolio-app');
require_once APP_ROOT . '/includes/auth.php';
$_SESSION = [];
session_destroy();
header('Location: login.php');

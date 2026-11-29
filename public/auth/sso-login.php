<?php
declare(strict_types=1);
$app = require dirname(__DIR__, 2) . '/bootstrap.php';
if (!SsoBridge::on()) redirect('/auth/login.php');
header('Location: ' . SsoBridge::loginUrl('/'), true, 302);

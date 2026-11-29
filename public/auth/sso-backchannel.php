<?php
declare(strict_types=1);
// The SSO calls this (server to server) when an SSO session ends. No session or CSRF here.
define('SSO_BRIDGE_CONFIG', '/home/arbk/shared/arbk-sso.php');
require dirname(__DIR__, 2) . '/lib/sso/SsoClient.php';
require dirname(__DIR__, 2) . '/lib/sso/SsoBridge.php';
SsoBridge::backchannel();

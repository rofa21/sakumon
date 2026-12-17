<?php
declare(strict_types=1);

function start_sakumon_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function sakumon_auth_credentials(): array
{
    $configPath = __DIR__ . DIRECTORY_SEPARATOR . 'auth.config.php';
    if (!is_file($configPath)) {
        error_log('SakuMon auth configuration file is missing.');
        http_response_code(500);
        exit('Konfigurasi login belum tersedia. Siapkan auth.config.php terlebih dahulu.');
    }

    $config = require $configPath;
    if (
        !is_array($config)
        || !isset($config['username'], $config['password_hash'])
        || !is_string($config['username'])
        || !is_string($config['password_hash'])
        || $config['username'] === ''
        || $config['password_hash'] === ''
    ) {
        error_log('SakuMon auth configuration is invalid.');
        http_response_code(500);
        exit('Konfigurasi login tidak valid. Periksa auth.config.php.');
    }

    return $config;
}

function sakumon_csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function require_sakumon_login(): void
{
    if (($_SESSION['sakumon_authenticated'] ?? false) !== true) {
        header('Location: login.php');
        exit;
    }

    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

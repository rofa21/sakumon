<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'auth.php';
start_sakumon_session();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Metode tidak diizinkan.');
}

$postedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if (
    !is_string($postedToken)
    || !is_string($sessionToken)
    || $sessionToken === ''
    || !hash_equals($sessionToken, $postedToken)
) {
    http_response_code(400);
    exit('Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.');
}

$_SESSION = [];
session_regenerate_id(true);
$_SESSION['auth_notice'] = 'Kamu berhasil keluar dari SakuMon.';
header('Location: login.php');
exit;

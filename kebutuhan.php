<?php
declare(strict_types=1);

if (!isset($_GET['kategori']) || !is_string($_GET['kategori'])) {
    header('Location: contoh.php#anggaran');
    exit;
}

require __DIR__ . DIRECTORY_SEPARATOR . 'contoh.php';

<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'auth.php';
start_sakumon_session();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if (($_SESSION['sakumon_authenticated'] ?? false) === true) {
    header('Location: contoh.php');
    exit;
}

$credentials = sakumon_auth_credentials();
$csrfToken = sakumon_csrf_token();
$assetVersion = (string) filemtime(__DIR__ . DIRECTORY_SEPARATOR . 'app.css');
$errorMessage = null;
$username = '';
$notice = $_SESSION['auth_notice'] ?? null;
unset($_SESSION['auth_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    $postedUsername = $_POST['username'] ?? '';
    $postedPassword = $_POST['password'] ?? '';

    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Sesi login berakhir. Muat ulang halaman lalu coba lagi.';
    } elseif (!is_string($postedUsername) || !is_string($postedPassword)) {
        $errorMessage = 'Username atau password salah.';
    } else {
        $username = $postedUsername;
        if (
            hash_equals($credentials['username'], $postedUsername)
            && password_verify($postedPassword, $credentials['password_hash'])
        ) {
            session_regenerate_id(true);
            $_SESSION['sakumon_authenticated'] = true;
            $_SESSION['sakumon_username'] = $credentials['username'];
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            header('Location: contoh.php');
            exit;
        }

        $errorMessage = 'Username atau password salah.';
    }
}
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Masuk · SakuMon</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="app.css?v=<?= htmlspecialchars($assetVersion, ENT_QUOTES, 'UTF-8') ?>" rel="stylesheet">
</head>
<body class="login-page">
  <main class="login-layout">
    <section class="login-showcase" aria-label="Tentang SakuMon">
      <a class="login-brand" href="login.php" aria-label="SakuMon">
        <span class="login-brand-mark">S</span>
        <span>SakuMon</span>
      </a>
      <div class="login-showcase-copy">
        <span class="login-eyebrow">KEUANGAN LEBIH TERATUR</span>
        <h1>Uang saku terjaga, pikiran lebih lega.</h1>
        <p>Catat pemasukan, pantau pengeluaran, dan atur batas bulananmu dalam satu tempat.</p>
        <div class="login-preview" aria-hidden="true">
          <div class="login-preview-top">
            <span>Ringkasan bulan ini</span>
            <span class="login-preview-dot"></span>
          </div>
          <div class="login-preview-total">Rp 1.250.000</div>
          <div class="login-preview-caption">Sisa uang saku</div>
          <div class="login-preview-track"><span></span></div>
          <div class="login-preview-bottom"><span>Terpakai 42%</span><span>Anggaran aman</span></div>
        </div>
      </div>
      <p class="login-showcase-footer">Catat dengan rutin, kelola dengan bijak.</p>
    </section>

    <section class="login-panel" aria-labelledby="loginTitle">
      <div class="login-mobile-hero">
        <a class="login-mobile-brand" href="login.php" aria-label="SakuMon">
          <span class="login-brand-mark">S</span>
          <span>SakuMon</span>
        </a>
        <div class="login-mobile-copy">
          <span class="login-eyebrow">UANG SAKU LEBIH TERARAH</span>
          <h1>Kelola uang dengan lebih tenang.</h1>
          <p>Semua catatan keuanganmu, dalam satu tempat.</p>
        </div>
      </div>
      <div class="login-card">
        <span class="login-card-kicker">SELAMAT DATANG KEMBALI</span>
        <h2 id="loginTitle">Masuk ke akunmu</h2>
        <p class="login-card-description">Gunakan username dan password untuk melanjutkan.</p>

        <?php if (is_string($notice) && $notice !== ''): ?>
          <div class="alert alert-success py-2" role="status"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <?php if (is_string($errorMessage)): ?>
          <div class="alert alert-danger py-2" role="alert"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <form method="post" action="login.php" class="login-form">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
          <div class="mb-3">
            <label class="form-label" for="username">Username</label>
            <input class="form-control login-input" type="text" id="username" name="username"
              value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>" autocomplete="username"
              autocapitalize="none" spellcheck="false" maxlength="150" required autofocus>
          </div>
          <div class="mb-4">
            <label class="form-label" for="password">Password</label>
            <div class="login-password-wrap">
              <input class="form-control login-input" type="password" id="password" name="password"
                autocomplete="current-password" required>
              <button class="login-password-toggle" type="button" aria-controls="password" aria-label="Tampilkan password">Tampilkan</button>
            </div>
          </div>
          <button class="btn login-submit w-100" type="submit">Masuk <span aria-hidden="true">→</span></button>
        </form>

        <div class="login-security-note">
          <span aria-hidden="true">🔒</span>
          <span>Sesi masukmu dilindungi dan hanya berlaku di perangkat ini.</span>
        </div>
      </div>
      <p class="login-footer">© <?= date('Y') ?> SakuMon</p>
    </section>
  </main>
  <script>
    const passwordInput = document.getElementById('password');
    const passwordToggle = document.querySelector('.login-password-toggle');
    passwordToggle.addEventListener('click', () => {
      const showing = passwordInput.type === 'text';
      passwordInput.type = showing ? 'password' : 'text';
      passwordToggle.textContent = showing ? 'Tampilkan' : 'Sembunyikan';
      passwordToggle.setAttribute('aria-label', showing ? 'Tampilkan password' : 'Sembunyikan password');
    });
  </script>
</body>
</html>

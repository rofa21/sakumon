<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'auth.php';
start_sakumon_session();
require_sakumon_login();
date_default_timezone_set('Asia/Jakarta');

$csrfToken = sakumon_csrf_token();
$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$assetVersion = (string) filemtime(__DIR__ . DIRECTORY_SEPARATOR . 'app.css');
$scriptVersion = (string) filemtime(__DIR__ . DIRECTORY_SEPARATOR . 'app.js');
$gameScriptVersion = (string) filemtime(__DIR__ . DIRECTORY_SEPARATOR . 'game.js');
$gameCategories = [
    ['icon' => '🍜', 'label' => 'Uang Makan', 'slug' => 'makan'],
    ['icon' => '🛵', 'label' => 'Uang Kendaraan', 'slug' => 'kendaraan'],
    ['icon' => '🧴', 'label' => 'Uang Sabun & Mandi', 'slug' => 'mandi'],
    ['icon' => '🧾', 'label' => 'Uang Hutang / Cicilan', 'slug' => 'hutang'],
    ['icon' => '🏠', 'label' => 'Uang Domisili', 'slug' => 'domisili'],
    ['icon' => '💛', 'label' => 'Uang Nafkah', 'slug' => 'nafkah'],
    ['icon' => '🛡️', 'label' => 'Uang Darurat', 'slug' => 'darurat'],
];
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="description" content="Buat bagan turnamen dan tentukan pemenang setiap pertandingan.">
  <meta name="csrf-token" content="<?= $escape($csrfToken) ?>">
  <title>GAME — SakuMon</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="app.css?v=<?= $escape($assetVersion) ?>" rel="stylesheet">
</head>
<body>
<div class="app-shell d-flex">
  <aside class="sidebar d-none d-lg-flex flex-column">
    <a class="brand text-decoration-none" href="contoh.php#dashboard">
      <span class="brand-mark">S</span>
      <span><span class="brand-name d-block">SakuMon</span><span class="brand-caption">Kelola uang dengan tenang</span></span>
    </a>
    <div class="side-label">Menu utama</div>
    <nav aria-label="Navigasi utama">
      <a class="side-link" href="contoh.php#dashboard"><span>🏠</span> Dashboard</a>
      <a class="side-link" href="contoh.php#anggaran"><span>🎯</span> Anggaran</a>
      <a class="side-link" href="transaksi.php"><span>📋</span> Transaksi</a>
      <a class="side-link active" href="game.php" aria-current="page"><span>⚔️</span> GAME</a>
    </nav>
    <div class="side-label">Kebutuhanku</div>
    <nav aria-label="Menu kebutuhan">
      <?php foreach ($gameCategories as $category): ?>
        <a class="side-link" href="kebutuhan.php?kategori=<?= $escape($category['slug']) ?>"><span><?= $escape($category['icon']) ?></span> <?= $escape($category['label']) ?></a>
      <?php endforeach; ?>
    </nav>
    <div class="profile">
      <span class="avatar">S</span>
      <span class="profile-identity">
        <span class="profile-name d-block"><?= $escape($_SESSION['sakumon_username'] ?? 'Pengguna Saku') ?></span>
        <span class="profile-caption">Ringkasan pribadi</span>
      </span>
      <form method="post" action="logout.php" class="logout-form">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <button class="btn btn-sm btn-outline-light profile-logout" type="submit">Keluar</button>
      </form>
    </div>
  </aside>

  <div class="main-area">
    <header class="topbar d-flex align-items-center justify-content-between px-3 px-md-4">
      <div class="d-flex align-items-center gap-2">
        <button class="btn btn-outline-secondary btn-sm d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#mobileMenu" aria-controls="mobileMenu" aria-label="Buka menu">☰</button>
        <a class="mobile-brand d-lg-none" href="contoh.php#dashboard">SakuMon</a>
        <span class="text-muted-small d-none d-lg-inline">Buat bagan dan jalankan pertandingan</span>
      </div>
      <span class="text-muted-small">📅 <?= $escape(date('j M Y')) ?></span>
    </header>

    <main class="content-wrap game-content-wrap">
      <section class="game-page-heading mb-4">
        <div>
          <p class="section-caption mb-1">SakuMon / Menu utama</p>
          <h1 class="page-title">⚔️ GAME · Turnamen</h1>
          <p class="page-subtitle">Simpan kartu karakter anime dalam koleksi, pilih peserta, lalu jalankan turnamennya.</p>
        </div>
      </section>

      <section class="card-soft game-setup-card mb-4" aria-labelledby="collectionHeading">
        <div class="game-section-heading">
          <div>
            <h2 class="section-heading" id="collectionHeading">Koleksi karakter anime</h2>
            <p class="section-caption mb-0">Simpan kartu karakter di koleksi, lalu daftarkan ke bagan saat diperlukan.</p>
          </div>
          <span class="game-count-badge" id="characterCount">0 karakter</span>
        </div>

        <form class="game-search-form" id="characterForm" autocomplete="off">
          <div class="game-name-row">
            <label class="visually-hidden" for="characterName">Nama karakter</label>
            <input class="form-control" id="characterName" name="character_name" type="text" maxlength="50" placeholder="Nama karakter, contoh: Goku" required>
            <button class="btn btn-success" id="saveCharacterButton" type="submit">Simpan kartu karakter</button>
            <button class="btn btn-outline-secondary" id="cancelCharacterEditButton" type="button" hidden>Batal</button>
          </div>
          <div class="game-category-row">
            <label class="form-label mb-0" for="characterCategory">Kategori anime</label>
            <input class="form-control" id="characterCategory" name="anime_category" type="text" list="animeCategorySuggestions" maxlength="50" placeholder="Contoh: Dragon Ball atau Naruto" required>
            <datalist id="animeCategorySuggestions">
              <option value="Dragon Ball">
              <option value="Naruto">
              <option value="One Piece">
              <option value="Bleach">
              <option value="Jujutsu Kaisen">
              <option value="Demon Slayer">
              <option value="Lainnya">
            </datalist>
          </div>
          <div class="character-media-fields">
            <label class="game-upload-field" for="participantAvatar">
              <span class="game-upload-title">Foto profil karakter <small>Opsional</small></span>
              <input id="participantAvatar" type="file" accept="image/jpeg,image/png,image/webp,image/gif" aria-describedby="participantAvatarHelp">
              <span class="game-upload-help" id="participantAvatarHelp">JPG, PNG, WebP, atau GIF · maks. 8 MB</span>
              <span class="character-image-preview character-avatar-preview" id="avatarPreview">
                <img alt="" hidden>
                <span>Pratinjau foto profil</span>
              </span>
            </label>
            <label class="game-upload-field" for="participantBackground">
              <span class="game-upload-title">Background kartu <small>Opsional</small></span>
              <input id="participantBackground" type="file" accept="image/jpeg,image/png,image/webp,image/gif" aria-describedby="participantBackgroundHelp">
              <span class="game-upload-help" id="participantBackgroundHelp">Gambar kartun untuk latar kartu · maks. 8 MB</span>
              <span class="character-image-preview character-background-preview" id="backgroundPreview">
                <img alt="" hidden>
                <span>Pratinjau background</span>
              </span>
            </label>
          </div>
        </form>
        <p class="section-caption mt-2 mb-0">Nama dan kategori wajib diisi. Pilih Edit pada kartu untuk mengganti nama, kategori, foto profil, atau background. Jika gambar tidak dipilih, gambar tersimpan tetap digunakan. Maksimal 500 kartu tersimpan.</p>
        <p class="game-feedback" id="gameFeedback" role="status" aria-live="polite"></p>
        <p class="game-storage-warning mb-0" id="storageWarning" role="alert" hidden></p>

        <div class="character-library-toolbar">
          <div>
            <h3 class="section-heading">Cari kartu tersimpan</h3>
            <p class="section-caption mb-0">Buka kategori untuk melihat kartu. Bintang menunjukkan jumlah gelar; kartu juara mendapat tampilan premium.</p>
          </div>
          <div class="character-library-filters">
            <label class="visually-hidden" for="characterSearch">Cari nama karakter atau kategori anime</label>
            <input class="form-control" id="characterSearch" type="search" placeholder="Cari nama atau kategori anime">
            <label class="visually-hidden" for="characterCategoryFilter">Filter kategori anime</label>
            <select class="form-select" id="characterCategoryFilter">
              <option value="">Semua kategori</option>
            </select>
          </div>
        </div>
        <div class="character-library-list" id="characterLibrary"></div>
        <p class="character-library-empty mb-0" id="characterLibraryEmpty" role="status">Belum ada kartu tersimpan. Buat kartu karakter di atas terlebih dahulu.</p>
        <p class="game-storage-note mb-0">Koleksi karakter, foto, dan bagan tersimpan aman di database akun ini. Data tetap tersedia setelah logout atau berpindah perangkat.</p>
      </section>

      <section class="card-soft game-setup-card mb-4" aria-labelledby="participantsHeading">
        <div class="game-section-heading">
          <div>
            <h2 class="section-heading" id="participantsHeading">Peserta bagan turnamen</h2>
            <p class="section-caption mb-0">Daftarkan kartu dari koleksi di atas. Maksimal 64 peserta per bagan.</p>
          </div>
          <span class="game-count-badge" id="participantCount">0 peserta</span>
        </div>
        <div class="participant-list-heading">
          <h3 class="section-heading">Daftar peserta</h3>
          <span class="section-caption" id="bracketSizeLabel">Bagan akan dibuat otomatis</span>
        </div>
        <div class="participant-roster" id="participantRoster"></div>
        <div class="game-setup-actions">
          <button class="btn btn-success" id="startTournamentButton" type="button" disabled>Buat bagan turnamen</button>
          <button class="btn btn-outline-secondary" id="editParticipantsButton" type="button" hidden>Ubah daftar peserta</button>
          <button class="btn btn-outline-danger" id="clearTournamentButton" type="button" hidden>Kosongkan peserta bagan</button>
        </div>
      </section>

      <section class="game-bracket-section" aria-labelledby="bracketHeading">
        <div class="game-bracket-toolbar">
          <div>
            <h2 class="section-heading" id="bracketHeading">Bagan pertandingan</h2>
            <p class="section-caption mb-0" id="bracketInstructions">Daftarkan minimal dua kartu dari koleksi untuk membuat bagan.</p>
          </div>
          <div class="btn-group game-view-switch" role="group" aria-label="Tampilan pertandingan">
            <button class="btn btn-sm btn-outline-success active" id="focusViewButton" type="button" aria-pressed="true">Fokus duel</button>
            <button class="btn btn-sm btn-outline-success" id="overviewViewButton" type="button" aria-pressed="false">Bagan lengkap</button>
          </div>
        </div>
        <div class="duel-stage" id="duelStage" aria-live="polite"></div>
        <div class="game-setup-actions tournament-action-controls">
          <button class="btn btn-outline-secondary" id="previousMatchButton" type="button" hidden disabled>← Kembali ke match sebelumnya</button>
          <button class="btn btn-outline-danger" id="resetTournamentButton" type="button" hidden>Reset turnamen dari awal</button>
        </div>
        <div class="bracket-viewport" id="bracketViewport" tabindex="0" aria-label="Bagan turnamen, geser ke samping untuk melihat semua babak">
          <div class="bracket-empty-state" id="bracketEmptyState">
            <span class="bracket-empty-icon" aria-hidden="true">🏆</span>
            <strong>Bagan belum dibuat</strong>
            <span>Karakter terpilih akan muncul di sini setelah bagan dibuat.</span>
          </div>
          <div class="bracket-board" id="tournamentBracket" hidden></div>
        </div>
      </section>
      <footer class="text-center text-muted-small py-4">SakuMon · Selamat bertanding!</footer>
    </main>
  </div>
</div>

<div class="offcanvas offcanvas-start" tabindex="-1" id="mobileMenu" aria-labelledby="mobileMenuLabel">
  <div class="offcanvas-header">
    <h2 class="offcanvas-title fs-5" id="mobileMenuLabel">Menu SakuMon</h2>
    <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Tutup"></button>
  </div>
  <div class="offcanvas-body p-2">
    <a class="side-link" href="contoh.php#dashboard">🏠 Dashboard</a>
    <a class="side-link" href="contoh.php#anggaran">🎯 Anggaran</a>
    <a class="side-link" href="transaksi.php">📋 Transaksi</a>
    <a class="side-link active" href="game.php" aria-current="page">⚔️ GAME</a>
    <div class="side-label">Kebutuhanku</div>
    <?php foreach ($gameCategories as $category): ?>
      <a class="side-link" href="kebutuhan.php?kategori=<?= $escape($category['slug']) ?>"><?= $escape($category['icon']) ?> <?= $escape($category['label']) ?></a>
    <?php endforeach; ?>
    <form method="post" action="logout.php" class="mt-3">
      <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
      <button class="btn btn-outline-light w-100" type="submit">Keluar</button>
    </form>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="app.js?v=<?= $escape($scriptVersion) ?>"></script>
<script src="game.js?v=<?= $escape($gameScriptVersion) ?>"></script>
</body>
</html>

<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'auth.php';
start_sakumon_session();
require_sakumon_login();
date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . DIRECTORY_SEPARATOR . 'db.php';

const EXPENSE_CATEGORIES = [
    'makan' => ['label' => 'Uang Makan', 'icon' => '🍜', 'budget' => 300000],
    'kendaraan' => ['label' => 'Uang Kendaraan', 'icon' => '🛵', 'budget' => 200000],
    'mandi' => ['label' => 'Uang Sabun & Mandi', 'icon' => '🧴', 'budget' => 100000],
    'hutang' => ['label' => 'Uang Hutang / Cicilan', 'icon' => '🧾', 'budget' => 500000],
    'domisili' => ['label' => 'Uang Domisili', 'icon' => '🏠', 'budget' => 0],
    'nafkah' => ['label' => 'Uang Nafkah', 'icon' => '💛', 'budget' => 1000000],
    'darurat' => ['label' => 'Uang Darurat', 'icon' => '🛡️', 'budget' => 0],
];
const MEAL_HOLIDAY_TARGET = 16000;

try {
    $database = db_connection();
    ensure_transaction_payment_method_schema($database);
    ensure_account_opening_balances_schema($database);
    ensure_meal_budget_rules_schema($database);
    ensure_meal_holidays_schema($database);
    ensure_expense_category(
        $database,
        'domisili',
        EXPENSE_CATEGORIES['domisili']['label'],
        EXPENSE_CATEGORIES['domisili']['icon'],
        EXPENSE_CATEGORIES['domisili']['budget']
    );
    if (migrate_legacy_data($database)) {
        $_SESSION['flash'] = [
            'type' => 'info',
            'message' => 'Data transaksi dan anggaran dari penyimpanan lama berhasil dipindahkan ke MySQL.',
        ];
    }
    ensure_current_month_budgets($database);
} catch (PDOException $exception) {
    error_log('SakuMon database setup error: ' . $exception->getMessage());
    http_response_code(500);
    exit('Database SakuMon belum siap. Periksa db.config.php di /htdocs dan pastikan database.sql sudah diimpor ke database InfinityFree yang sesuai.');
}

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function render_logout_form(string $csrfToken, string $buttonClass = 'btn btn-sm btn-outline-light'): void
{
    ?>
    <form method="post" action="logout.php" class="logout-form">
      <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
      <button class="<?= h($buttonClass) ?>" type="submit">Keluar</button>
    </form>
    <?php
}

function render_profile(string $csrfToken): void
{
    ?>
    <div class="profile">
      <span class="avatar">Rp</span>
      <span class="profile-identity">
        <span class="profile-name d-block"><?= h($_SESSION['sakumon_username'] ?? 'Pengguna Saku') ?></span>
        <span class="profile-caption">Ringkasan pribadi</span>
      </span>
      <?php render_logout_form($csrfToken, 'btn btn-sm btn-outline-light profile-logout'); ?>
    </div>
    <?php
}

function render_table_filters(string $csrfToken): void
{
    ?>
    <section class="card-soft table-filter-panel mb-2" data-table-filters aria-labelledby="tableFiltersTitle">
      <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
        <div>
          <h2 class="section-heading" id="tableFiltersTitle">Filter & hapus transaksi</h2>
          <p class="section-caption mb-0">Atur rentang tanggal, lalu pilih transaksi di tabel untuk menghapus satu atau sekaligus.</p>
        </div>
        <button class="btn btn-sm btn-light border" type="button" data-filter-reset>Reset filter</button>
      </div>
      <div class="row g-3">
        <div class="col-6 col-md-4">
          <label class="form-label" for="filterDateFrom">Dari tanggal</label>
          <input class="form-control" type="date" id="filterDateFrom" data-filter-date-from>
        </div>
        <div class="col-6 col-md-4">
          <label class="form-label" for="filterDateTo">Sampai tanggal</label>
          <input class="form-control" type="date" id="filterDateTo" data-filter-date-to>
        </div>
        <div class="col-12 col-md-4 d-flex align-items-end">
          <label class="filter-select-all">
            <input class="form-check-input" type="checkbox" data-select-filtered>
            <span class="form-check-label">Pilih semua hasil sesuai rentang tanggal</span>
          </label>
        </div>
      </div>
      <p class="filter-error small mb-0 mt-3" data-filter-error role="alert" hidden></p>
      <p class="filter-status text-muted-small mb-2 mt-3" data-filter-status aria-live="polite">Semua tanggal ditampilkan.</p>
      <form method="post" class="bulk-delete-bar mt-3" data-bulk-delete-form>
        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
        <input type="hidden" name="action" value="delete_transactions">
        <input type="hidden" name="transaction_ids" value="[]" data-bulk-transaction-ids>
        <span class="text-muted-small" data-selection-status>Belum ada transaksi dipilih.</span>
        <button class="btn btn-sm btn-outline-danger" type="submit" data-bulk-delete-button disabled>
          Hapus pilihan (<span data-selected-count>0</span>)
        </button>
      </form>
    </section>
    <?php
}

function post_string(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? $value : '';
}

function transaction_fields_from_post(): array
{
    $type = post_string('type');
    $paymentMethod = post_string('payment_method');
    $category = trim(post_string('category'));
    $description = trim(post_string('description'));
    $rawAmount = $_POST['amount'] ?? null;
    $amount = is_string($rawAmount) || is_int($rawAmount)
        ? filter_var($rawAmount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999999999]])
        : false;
    $date = post_string('date');
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $dateErrors = DateTimeImmutable::getLastErrors();
    $validDate = $parsedDate !== false
        && $parsedDate->format('Y-m-d') === $date
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0));
    $time = post_string('time');
    $parsedTime = DateTimeImmutable::createFromFormat('!H:i', $time);
    $timeErrors = DateTimeImmutable::getLastErrors();
    $validTime = $parsedTime !== false
        && $parsedTime->format('H:i') === $time
        && ($timeErrors === false || ($timeErrors['warning_count'] === 0 && $timeErrors['error_count'] === 0));
    $descriptionLength = preg_match_all('/./us', $description);

    $validExpenseCategories = array_column(EXPENSE_CATEGORIES, 'label');
    $validCategories = $type === 'income'
        ? ['Uang Saku']
        : array_merge($validExpenseCategories, ['Lainnya']);

    if (!in_array($type, ['income', 'expense'], true)
        || !in_array($paymentMethod, ['cash', 'bank'], true)
        || !in_array($category, $validCategories, true)
        || $amount === false
        || $description === ''
        || $descriptionLength === false
        || $descriptionLength > 120
        || !$validDate
        || !$validTime) {
        throw new InvalidArgumentException('Periksa kembali jenis, sumber dana, kategori, tanggal, waktu, jumlah, dan keterangan transaksi.');
    }

    return [
        'type' => $type,
        'payment_method' => $paymentMethod,
        'category' => $category,
        'description' => $description,
        'amount' => (int) $amount,
        'date' => $date,
        'time' => $time,
    ];
}

function rupiah(int $amount): string
{
    return 'Rp ' . number_format($amount, 0, ',', '.');
}

function indonesian_date(string $date): string
{
    $months = [
        1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun',
        'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des',
    ];
    $timestamp = strtotime($date);
    return date('j', $timestamp) . ' ' . $months[(int) date('n', $timestamp)] . ' ' . date('Y', $timestamp);
}

function meal_target_for_date(
    string $date,
    int $weekdayTarget,
    int $weekendTarget,
    array $holidayDates = []
): int
{
    $dayOfWeek = (int) (new DateTimeImmutable($date))->format('N');
    if ($dayOfWeek <= 5 && in_array($date, $holidayDates, true)) {
        return MEAL_HOLIDAY_TARGET;
    }
    return $dayOfWeek <= 5 ? $weekdayTarget : $weekendTarget;
}

function validate_meal_holiday_date(string $date): void
{
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if ($parsedDate === false
        || $parsedDate->format('Y-m-d') !== $date
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
        throw new InvalidArgumentException('Tanggal hari libur tidak valid.');
    }
    if ($parsedDate->format('Y-m') !== date('Y-m')) {
        throw new InvalidArgumentException('Tanggal hari libur harus berada di bulan ini.');
    }
    if ((int) $parsedDate->format('N') > 5) {
        throw new InvalidArgumentException('Tanggal hari libur tambahan hanya untuk hari kerja; Sabtu dan Minggu sudah dihitung sebagai akhir pekan.');
    }
}

function redirect_back(): void
{
    $target = $_SERVER['REQUEST_URI'] ?? '/contoh.php';
    header('Location: ' . $target);
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = post_string('csrf_token');
    if (!hash_equals($csrfToken, $postedToken)) {
        $_SESSION['flash'] = ['type' => 'danger', 'message' => 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.'];
        redirect_back();
    }

    $action = post_string('action');
    $deletedTransactionCount = 0;
    $requestFailed = false;
    try {
        $data = with_data_lock(function (&$data) use ($action, &$deletedTransactionCount): void {
            if ($action === 'add_transaction') {
                $transaction = transaction_fields_from_post();
                $transaction['id'] = bin2hex(random_bytes(8));
                $data['transactions'][] = $transaction;
                return;
            }

            if ($action === 'update_transaction') {
                $transactionId = post_string('transaction_id');
                if (!preg_match('/^[0-9]+$/D', $transactionId)) {
                    throw new InvalidArgumentException('ID transaksi tidak valid.');
                }

                $updatedTransaction = transaction_fields_from_post();
                $found = false;
                foreach ($data['transactions'] as $index => $transaction) {
                    if ((string) ($transaction['id'] ?? '') !== $transactionId) {
                        continue;
                    }

                    $updatedTransaction['id'] = (string) $transaction['id'];
                    $data['transactions'][$index] = $updatedTransaction;
                    $found = true;
                    break;
                }
                if (!$found) {
                    throw new InvalidArgumentException('Transaksi tidak ditemukan atau sudah dihapus.');
                }
                return;
            }

            if ($action === 'delete_transaction') {
                $id = post_string('transaction_id');
                $before = count($data['transactions']);
                $data['transactions'] = array_values(array_filter(
                    $data['transactions'],
                    static function ($transaction) use ($id): bool {
                        return ($transaction['id'] ?? '') !== $id;
                    }
                ));
                if (count($data['transactions']) === $before) {
                    throw new InvalidArgumentException('Transaksi tidak ditemukan atau sudah dihapus.');
                }
                return;
            }

            if ($action === 'delete_transactions') {
                $postedIds = json_decode(post_string('transaction_ids'), true);
                if (!is_array($postedIds) || $postedIds === []) {
                    throw new InvalidArgumentException('Pilih setidaknya satu transaksi untuk dihapus.');
                }

                $selectedIds = [];
                foreach ($postedIds as $postedId) {
                    if (!is_string($postedId) && !is_int($postedId)) {
                        throw new InvalidArgumentException('Daftar transaksi yang dipilih tidak valid.');
                    }
                    $id = (string) $postedId;
                    if (!preg_match('/^[0-9]+$/D', $id)) {
                        throw new InvalidArgumentException('Daftar transaksi yang dipilih tidak valid.');
                    }
                    $selectedIds[$id] = true;
                }

                $foundIds = [];
                foreach ($data['transactions'] as $transaction) {
                    $id = (string) ($transaction['id'] ?? '');
                    if (isset($selectedIds[$id])) {
                        $foundIds[$id] = true;
                    }
                }
                if (count($foundIds) !== count($selectedIds)) {
                    throw new InvalidArgumentException('Sebagian transaksi tidak ditemukan atau sudah dihapus. Muat ulang halaman lalu pilih kembali.');
                }

                $data['transactions'] = array_values(array_filter(
                    $data['transactions'],
                    static function ($transaction) use ($selectedIds): bool {
                        return !isset($selectedIds[(string) ($transaction['id'] ?? '')]);
                    }
                ));
                $deletedTransactionCount = count($selectedIds);
                return;
            }

            if ($action === 'update_budget') {
                $category = post_string('budget_category');
                $rawAmount = $_POST['budget_amount'] ?? null;
                $amount = is_string($rawAmount) || is_int($rawAmount)
                    ? filter_var($rawAmount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 999999999999]])
                    : false;
                if ($category === 'darurat') {
                    throw new InvalidArgumentException('Dana Uang Darurat dihitung otomatis dari sisa pemasukan Uang Saku.');
                }
                if (!array_key_exists($category, EXPENSE_CATEGORIES) || $amount === false) {
                    throw new InvalidArgumentException('Kategori atau jumlah anggaran tidak valid.');
                }
                $data['budgets'][$category] = (int) $amount;
                return;
            }

            if ($action === 'update_opening_balances') {
                foreach ([
                    'bank' => 'bank_opening_balance',
                    'cash' => 'cash_opening_balance',
                ] as $account => $field) {
                    $rawAmount = $_POST[$field] ?? null;
                    $amount = is_string($rawAmount) || is_int($rawAmount)
                        ? filter_var($rawAmount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 999999999999]])
                        : false;
                    if ($amount === false) {
                        throw new InvalidArgumentException('Saldo awal bank dan cash harus berupa angka yang valid.');
                    }
                    $data['opening_balances'][$account] = (int) $amount;
                }
                return;
            }

            if ($action === 'update_meal_rules') {
                $fields = [
                    'meal_limit' => 'limit bulanan',
                    'meal_weekday_target' => 'target hari kerja',
                    'meal_weekend_target' => 'target akhir pekan',
                ];
                $amounts = [];
                foreach ($fields as $field => $label) {
                    $rawAmount = $_POST[$field] ?? null;
                    $amount = is_string($rawAmount) || is_int($rawAmount)
                        ? filter_var($rawAmount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 999999999999]])
                        : false;
                    if ($amount === false) {
                        throw new InvalidArgumentException('Nominal ' . $label . ' tidak valid.');
                    }
                    $amounts[$field] = (int) $amount;
                }

                $data['budgets']['makan'] = $amounts['meal_limit'];
                $data['meal_targets'] = [
                    'weekday' => $amounts['meal_weekday_target'],
                    'weekend' => $amounts['meal_weekend_target'],
                ];
                return;
            }

            if ($action === 'add_meal_holiday') {
                $holidayDate = post_string('meal_holiday_date');
                validate_meal_holiday_date($holidayDate);
                if (in_array($holidayDate, $data['meal_holidays'], true)) {
                    throw new InvalidArgumentException('Tanggal hari libur tersebut sudah ditambahkan.');
                }
                $data['meal_holidays'][] = $holidayDate;
                sort($data['meal_holidays']);
                return;
            }

            if ($action === 'update_meal_holiday') {
                $originalDate = post_string('original_meal_holiday_date');
                $updatedDate = post_string('updated_meal_holiday_date');
                validate_meal_holiday_date($updatedDate);
                $holidayIndex = array_search($originalDate, $data['meal_holidays'], true);
                if ($holidayIndex === false) {
                    throw new InvalidArgumentException('Tanggal hari libur tidak ditemukan atau sudah dihapus.');
                }
                if ($updatedDate !== $originalDate && in_array($updatedDate, $data['meal_holidays'], true)) {
                    throw new InvalidArgumentException('Tanggal hari libur tersebut sudah ditambahkan.');
                }
                $data['meal_holidays'][$holidayIndex] = $updatedDate;
                sort($data['meal_holidays']);
                return;
            }

            if ($action === 'delete_meal_holiday') {
                $holidayDate = post_string('meal_holiday_date');
                $holidayIndex = array_search($holidayDate, $data['meal_holidays'], true);
                if ($holidayIndex === false) {
                    throw new InvalidArgumentException('Tanggal hari libur tidak ditemukan atau sudah dihapus.');
                }
                unset($data['meal_holidays'][$holidayIndex]);
                $data['meal_holidays'] = array_values($data['meal_holidays']);
                return;
            }

            throw new InvalidArgumentException('Aksi yang diminta tidak dikenali.');
        });

        if ($action === 'delete_transactions') {
            $successMessage = $deletedTransactionCount . ' transaksi berhasil dihapus.';
        } elseif ($action === 'update_transaction') {
            $successMessage = 'Transaksi berhasil diperbarui.';
        } elseif ($action === 'update_opening_balances') {
            $successMessage = 'Saldo awal bank dan cash berhasil diperbarui.';
        } elseif ($action === 'add_meal_holiday') {
            $successMessage = 'Tanggal hari libur berhasil ditambahkan.';
        } elseif ($action === 'update_meal_holiday') {
            $successMessage = 'Tanggal hari libur berhasil diperbarui.';
        } elseif ($action === 'delete_meal_holiday') {
            $successMessage = 'Tanggal hari libur berhasil dihapus.';
        } else {
            $successMessage = 'Perubahan berhasil disimpan.';
        }
        $_SESSION['flash'] = ['type' => 'success', 'message' => $successMessage];
    } catch (InvalidArgumentException $exception) {
        $requestFailed = true;
        $_SESSION['flash'] = ['type' => 'danger', 'message' => $exception->getMessage()];
    }

    if ($action === 'update_transaction' && !$requestFailed) {
        header('Location: transaksi.php');
        exit;
    }
    redirect_back();
}

$data = with_data_lock(static function (&$data): void {
});
$transactions = $data['transactions'];
$budgets = $data['budgets'];
$monthKey = date('Y-m');
$today = date('Y-m-d');
$editingTransaction = null;
$editTransactionId = isset($_GET['edit']) && is_string($_GET['edit']) ? $_GET['edit'] : '';
if ($editTransactionId !== '') {
    foreach ($transactions as $transaction) {
        if ((string) ($transaction['id'] ?? '') === $editTransactionId) {
            $editingTransaction = $transaction;
            break;
        }
    }

    if ($editingTransaction === null) {
        $_SESSION['flash'] = ['type' => 'danger', 'message' => 'Transaksi tidak ditemukan atau sudah dihapus.'];
        header('Location: transaksi.php');
        exit;
    }
}
$transactionFormData = $editingTransaction ?? [
    'type' => 'expense',
    'payment_method' => 'cash',
    'category' => EXPENSE_CATEGORIES['makan']['label'],
    'amount' => '',
    'description' => '',
    'date' => $today,
    'time' => date('H:i'),
];
$monthTransactions = array_values(array_filter($transactions, static function ($transaction) use ($monthKey): bool {
    return substr((string) ($transaction['date'] ?? ''), 0, 7) === $monthKey;
}));
$todayTransactions = array_values(array_filter($monthTransactions, static function ($transaction) use ($today): bool {
    return ($transaction['date'] ?? '') === $today;
}));

$incomeThisMonth = 0;
$expenseThisMonth = 0;
$expenseToday = 0;
$balance = 0;
$bankBalance = (int) ($data['opening_balances']['bank'] ?? 0);
$cashBalance = (int) ($data['opening_balances']['cash'] ?? 0);
$spendingByCategory = [];
foreach ($transactions as $transaction) {
    if (($transaction['date'] ?? '') > $today) {
        continue;
    }

    $amount = (int) ($transaction['amount'] ?? 0);
    if (($transaction['type'] ?? '') === 'income') {
        if (($transaction['payment_method'] ?? 'cash') === 'bank') {
            $balance += $amount;
            $bankBalance += $amount;
            if (substr((string) ($transaction['date'] ?? ''), 0, 7) === $monthKey) {
                $incomeThisMonth += $amount;
            }
        } else {
            $bankBalance -= $amount;
            $cashBalance += $amount;
        }
    } else {
        $balance -= $amount;
        if (($transaction['payment_method'] ?? 'cash') === 'bank') {
            $bankBalance -= $amount;
        } else {
            $cashBalance -= $amount;
        }
        if (($transaction['date'] ?? '') === $today) {
            $expenseToday += $amount;
        }
        if (substr((string) ($transaction['date'] ?? ''), 0, 7) === $monthKey) {
            $expenseThisMonth += $amount;
            $category = (string) ($transaction['category'] ?? 'Lainnya');
            $spendingByCategory[$category] = ($spendingByCategory[$category] ?? 0) + $amount;
        }
    }
}
$balance = $bankBalance + $cashBalance;

$weekStart = (new DateTimeImmutable($today))->modify('monday this week')->format('Y-m-d');
$weeklySpendingByCategory = [];
foreach ($transactions as $transaction) {
    $transactionDate = (string) ($transaction['date'] ?? '');
    if (($transaction['type'] ?? '') === 'expense'
        && $transactionDate >= $weekStart
        && $transactionDate <= $today) {
        $category = (string) ($transaction['category'] ?? 'Lainnya');
        $weeklySpendingByCategory[$category] = ($weeklySpendingByCategory[$category] ?? 0) + (int) $transaction['amount'];
    }
}

$daysElapsed = (int) date('j');
$daysInMonth = (int) date('t');
$otherNeedsLimitTotal = 0;
foreach ($budgets as $categoryKey => $categoryLimit) {
    if ($categoryKey !== 'darurat') {
        $otherNeedsLimitTotal += (int) $categoryLimit;
    }
}
$emergencyBudget = max(0, $incomeThisMonth - $otherNeedsLimitTotal);
$budgets['darurat'] = $emergencyBudget;
$emergencySpent = $spendingByCategory['Uang Darurat'] ?? 0;
$emergencyReserve = max(0, $emergencyBudget - $emergencySpent);
$savings = max(0, $balance - $emergencyReserve);

usort($monthTransactions, static function ($a, $b): int {
    return strcmp(($b['date'] ?? '') . ' ' . ($b['time'] ?? ''), ($a['date'] ?? '') . ' ' . ($a['time'] ?? ''));
});
usort($todayTransactions, static function ($a, $b): int {
    return strcmp((string) ($b['time'] ?? ''), (string) ($a['time'] ?? ''));
});

$mealWeekdayTarget = (int) $data['meal_targets']['weekday'];
$mealWeekendTarget = (int) $data['meal_targets']['weekend'];
$mealHolidayDates = $data['meal_holidays'];
$mealLimit = (int) ($budgets['makan'] ?? 0);
$mealWeekdayCount = 0;
$mealWeekendCount = 0;
$mealHolidayCount = 0;
$mealNormalMonthly = 0;
for ($day = 1; $day <= $daysInMonth; $day++) {
    $mealDate = sprintf('%s-%02d', $monthKey, $day);
    if ((int) (new DateTimeImmutable($mealDate))->format('N') <= 5) {
        $mealWeekdayCount++;
    } else {
        $mealWeekendCount++;
    }

    $dayTarget = meal_target_for_date($mealDate, $mealWeekdayTarget, $mealWeekendTarget, $mealHolidayDates);
    if ((int) (new DateTimeImmutable($mealDate))->format('N') <= 5
        && in_array($mealDate, $mealHolidayDates, true)) {
        $mealHolidayCount++;
    }
    $mealNormalMonthly += $dayTarget;
}

$mealSpent = (int) ($spendingByCategory['Uang Makan'] ?? 0);
$mealSpentByDay = [];
$mealTransactionIdsByDay = [];
foreach ($monthTransactions as $transaction) {
    if ($transaction['type'] !== 'expense'
        || $transaction['category'] !== EXPENSE_CATEGORIES['makan']['label']
        || $transaction['date'] > $today) {
        continue;
    }
    $mealSpentByDay[$transaction['date']] = ($mealSpentByDay[$transaction['date']] ?? 0) + (int) $transaction['amount'];
    $mealTransactionIdsByDay[$transaction['date']][] = (string) $transaction['id'];
}

krsort($mealSpentByDay);
$mealSpentToday = (int) ($mealSpentByDay[$today] ?? 0);
$mealTodayTarget = meal_target_for_date($today, $mealWeekdayTarget, $mealWeekendTarget, $mealHolidayDates);
$mealTodayOverTarget = max(0, $mealSpentToday - $mealTodayTarget);
$mealBaselineDifference = $mealLimit - $mealNormalMonthly;
$mealBonusInitial = max(0, $mealBaselineDifference);
$mealBonusDeduction = 0;
$mealOverTargetDays = 0;
$mealOverTargetAmount = 0;
$mealDailyBreakdown = [];
foreach ($mealSpentByDay as $mealDate => $mealDaySpent) {
    $mealDayTarget = meal_target_for_date($mealDate, $mealWeekdayTarget, $mealWeekendTarget, $mealHolidayDates);
    $mealDayOverTarget = max(0, $mealDaySpent - $mealDayTarget);
    if ($mealDayOverTarget > 0) {
        $mealOverTargetDays++;
        $mealOverTargetAmount += $mealDayOverTarget;
        $mealBonusDeduction += $mealDayOverTarget;
    }
    $mealDailyBreakdown[] = [
        'date' => $mealDate,
        'spent' => $mealDaySpent,
        'target' => $mealDayTarget,
        'over' => $mealDayOverTarget,
    ];
}
$mealBonusConsumed = min($mealBonusInitial, $mealBonusDeduction);
$mealBonusRemaining = max(0, $mealBonusInitial - $mealBonusDeduction);
$mealBonusRemainingPercent = $mealBonusInitial > 0
    ? round(($mealBonusRemaining / $mealBonusInitial) * 100, 1)
    : 0;
$mealBonusOverrun = max(0, $mealBonusDeduction - $mealBonusInitial);
if ($mealBonusInitial === 0) {
    $mealBonusTone = $mealBaselineDifference < 0 ? 'danger' : 'secondary';
    $mealBonusStatus = $mealBaselineDifference < 0 ? 'Limit kurang' : 'Belum ada bonus';
} elseif ($mealBonusRemaining === 0) {
    $mealBonusTone = 'danger';
    $mealBonusStatus = 'Bonus habis';
} elseif ($mealBonusRemainingPercent <= 20) {
    $mealBonusTone = 'danger';
    $mealBonusStatus = 'Hampir habis';
} elseif ($mealBonusRemainingPercent <= 50) {
    $mealBonusTone = 'warning';
    $mealBonusStatus = 'Sedang';
} else {
    $mealBonusTone = 'success';
    $mealBonusStatus = 'Aman';
}

$categorySummary = [];
foreach (EXPENSE_CATEGORIES as $key => $category) {
    $spent = $spendingByCategory[$category['label']] ?? 0;
    $limit = (int) ($budgets[$key] ?? 0);
    $usagePercent = $limit > 0 ? ($spent / $limit) * 100 : ($spent > 0 ? 100 : 0);
    $remaining = $limit - $spent;
    $percent = (int) round($usagePercent);
    if ($remaining > 0 && $percent >= 100) {
        $percent = 99;
    }
    $tone = $spent > 0 && $remaining <= 0
        ? 'danger'
        : ($percent >= 60 ? 'warning' : 'success');
    $status = $remaining < 0
        ? 'Melebihi anggaran'
        : ($spent > 0 && $remaining === 0
            ? 'Limit habis'
            : ($percent >= 85 ? 'Hampir habis' : ($percent >= 60 ? 'Waspada' : 'Aman')));
    $weeklySpent = $weeklySpendingByCategory[$category['label']] ?? 0;
    $forecast = (int) round(($spent / max(1, $daysElapsed)) * $daysInMonth);

    $categorySummary[] = [
        'key' => $key,
        'label' => $category['label'],
        'icon' => $category['icon'],
        'spent' => $spent,
        'limit' => $limit,
        'remaining' => $remaining,
        'percent' => $percent,
        'barPercent' => min(100, max(0, round($usagePercent, 1))),
        'tone' => $tone,
        'status' => $status,
        'weeklySpent' => $weeklySpent,
        'forecast' => $forecast,
    ];
}

$largestCategories = [];
foreach ($spendingByCategory as $category => $amount) {
    $largestCategories[] = ['label' => $category, 'amount' => $amount];
}
usort($largestCategories, static function ($a, $b): int {
    return $b['amount'] <=> $a['amount'];
});
$expenseChartData = [
    'labels' => array_column($largestCategories, 'label'),
    'values' => array_map('intval', array_column($largestCategories, 'amount')),
];

$alertCategory = null;
foreach ($categorySummary as $summary) {
    if ($summary['limit'] > 0 && $summary['percent'] >= 85
        && ($alertCategory === null || $summary['percent'] > $alertCategory['percent'])) {
        $alertCategory = $summary;
    }
}

$monthNames = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
$dateTitle = date('j') . ' ' . $monthNames[(int) date('n') - 1] . ' ' . date('Y');
$monthTitle = $monthNames[(int) date('n') - 1] . ' ' . date('Y');
$assetVersion = (string) filemtime(__DIR__ . DIRECTORY_SEPARATOR . 'app.css');
$scriptVersion = (string) filemtime(__DIR__ . DIRECTORY_SEPARATOR . 'app.js');
$selectedCategorySlug = isset($_GET['kategori']) && is_string($_GET['kategori']) ? $_GET['kategori'] : '';

if ($selectedCategorySlug !== ''):
    $selectedCategory = null;
    foreach ($categorySummary as $summary) {
        if ($summary['key'] === $selectedCategorySlug) {
            $selectedCategory = $summary;
            break;
        }
    }

    if ($selectedCategory === null) {
        http_response_code(404);
        exit('Kategori kebutuhan tidak ditemukan.');
    }

    $selectedTransactions = array_values(array_filter($monthTransactions, static function ($transaction) use ($selectedCategory): bool {
        return $transaction['type'] === 'expense' && $transaction['category'] === $selectedCategory['label'];
    }));
    $selectedChartUsedPercent = min(100, max(0, $selectedCategory['percent']));
    $selectedChartRemainingPercent = 100 - $selectedChartUsedPercent;
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= h($selectedCategory['label']) ?> — SakuMon</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="app.css?v=<?= h($assetVersion) ?>" rel="stylesheet">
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
      <a class="side-link" href="game.php"><span>⚔️</span> GAME</a>
    </nav>
    <div class="side-label">Kebutuhanku</div>
    <nav aria-label="Menu kebutuhan">
      <?php foreach (EXPENSE_CATEGORIES as $key => $category): ?>
        <a class="side-link <?= $key === $selectedCategorySlug ? 'active' : '' ?>" href="kebutuhan.php?kategori=<?= h($key) ?>">
          <span><?= h($category['icon']) ?></span> <?= h($category['label']) ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <?php render_profile($csrfToken); ?>
  </aside>

  <div class="main-area">
    <header class="topbar d-flex align-items-center justify-content-between px-3 px-md-4">
      <div class="d-flex align-items-center gap-2">
        <button class="btn btn-outline-secondary btn-sm d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#mobileMenu" aria-controls="mobileMenu" aria-label="Buka menu">☰</button>
        <a class="mobile-brand d-lg-none" href="contoh.php#dashboard">SakuMon</a>
        <a class="text-muted-small d-none d-lg-inline text-decoration-none" href="contoh.php#dashboard">← Kembali ke dashboard</a>
      </div>
      <span class="text-muted-small">📅 <?= h($dateTitle) ?></span>
    </header>

    <main class="content-wrap">
      <?php if (is_array($flash)): ?>
        <div class="alert alert-<?= h($flash['type'] ?? 'info') ?> notification alert-dismissible fade show" role="alert">
          <?= h($flash['message'] ?? '') ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
        </div>
      <?php endif; ?>

      <section class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div class="d-flex align-items-center gap-3">
          <span class="category-icon"><?= h($selectedCategory['icon']) ?></span>
          <div>
            <p class="section-caption mb-1"><a href="contoh.php#dashboard">Dashboard</a> / Kebutuhanku</p>
            <h1 class="page-title"><?= h($selectedCategory['label']) ?></h1>
            <p class="page-subtitle"><?= $selectedCategory['key'] === 'darurat'
              ? 'Dana darurat berasal dari sisa pemasukan Uang Saku setelah limit kebutuhan lain dikurangi.'
              : 'Rincian limit dan transaksi bulan ' . h($monthTitle) . '.' ?></p>
          </div>
        </div>
        <?php if ($selectedCategory['key'] === 'darurat'): ?>
          <span class="badge rounded-pill text-bg-success align-self-center">Dana sisa otomatis</span>
        <?php elseif ($selectedCategory['key'] !== 'makan'): ?>
          <button class="btn btn-success" type="button"
            data-bs-toggle="modal" data-bs-target="#budgetModal"
            data-category="<?= h($selectedCategory['key']) ?>"
            data-name="<?= h($selectedCategory['label']) ?>"
            data-amount="<?= h((string) $selectedCategory['limit']) ?>">Atur limit bulanan</button>
        <?php endif; ?>
      </section>

      <section class="card-soft table-card mb-4">
        <div class="mb-2">
          <h2 class="section-heading"><?= $selectedCategory['key'] === 'darurat' ? 'Pemakaian uang darurat' : 'Ringkasan kebutuhan' ?></h2>
          <p class="section-caption"><?= $selectedCategory['key'] === 'darurat'
            ? 'Garis bergerak dari kiri ke kanan sesuai dana darurat yang sudah digunakan.'
            : 'Persentase limit yang sudah terpakai bulan ini.' ?></p>
        </div>
        <div class="budget-usage-chart-wrap">
          <?php if ($selectedCategory['key'] === 'darurat'): ?>
            <div class="emergency-usage-summary">
              <strong><?= h((string) $selectedCategory['percent']) ?>%</strong>
              <span>uang darurat terpakai</span>
              <div class="progress" role="progressbar" aria-label="Pemakaian dana darurat" aria-valuenow="<?= h((string) $selectedCategory['barPercent']) ?>" aria-valuemin="0" aria-valuemax="100">
                <div class="progress-bar bg-<?= h($selectedCategory['tone']) ?>" style="width: <?= h((string) $selectedCategory['barPercent']) ?>%"></div>
              </div>
              <span><?= h(rupiah($selectedCategory['spent'])) ?> dari <?= h(rupiah($selectedCategory['limit'])) ?></span>
            </div>
          <?php else: ?>
            <canvas id="budgetUsageChart"
              data-used-percent="<?= h((string) $selectedChartUsedPercent) ?>"
              data-remaining-percent="<?= h((string) $selectedChartRemainingPercent) ?>"
              data-actual-percent="<?= h((string) $selectedCategory['percent']) ?>"
              data-color="<?= $selectedCategory['tone'] === 'danger' ? '#ef4444' : ($selectedCategory['tone'] === 'warning' ? '#f59e0b' : '#15966a') ?>"
              role="img"
              aria-label="Grafik persentase limit <?= h($selectedCategory['label']) ?> yang terpakai"></canvas>
            <div class="budget-usage-center" aria-hidden="true">
              <strong><?= h((string) $selectedCategory['percent']) ?>%</strong>
              <span>terpakai</span>
            </div>
          <?php endif; ?>
        </div>
        <div class="budget-amount-summary">
          <div><span><?= $selectedCategory['key'] === 'darurat' ? 'Dana darurat tersedia' : 'Limit bulan ini' ?></span><strong><?= h(rupiah($selectedCategory['limit'])) ?></strong></div>
          <div><span>Terpakai</span><strong><?= h(rupiah($selectedCategory['spent'])) ?></strong></div>
          <div><span><?= $selectedCategory['key'] === 'darurat'
            ? ($selectedCategory['remaining'] >= 0 ? 'Dana darurat tersisa' : 'Melebihi dana darurat')
            : ($selectedCategory['remaining'] >= 0 ? 'Sisa limit' : 'Melebihi limit') ?></span><strong class="<?= $selectedCategory['remaining'] < 0 ? 'text-danger' : '' ?>"><?= h(rupiah(abs($selectedCategory['remaining']))) ?></strong></div>
        </div>
        <?php if ($selectedCategory['key'] === 'makan'): ?>
          <div class="forecast-note text-center mt-3">
            <span>Pengeluaran minggu ini: <strong><?= h(rupiah($selectedCategory['weeklySpent'])) ?></strong></span>
          </div>
        <?php elseif ($selectedCategory['key'] === 'kendaraan'): ?>
          <div class="forecast-note text-center mt-3">
            <span>Pengeluaran minggu ini: <strong><?= h(rupiah($selectedCategory['weeklySpent'])) ?></strong></span>
            <span>Proyeksi akhir bulan: <strong class="<?= $selectedCategory['forecast'] > $selectedCategory['limit'] ? 'text-danger' : 'text-success' ?>"><?= h(rupiah($selectedCategory['forecast'])) ?></strong></span>
          </div>
        <?php endif; ?>
      </section>

      <?php if ($selectedCategory['key'] === 'makan'): ?>
        <section class="card-soft table-card mb-4" aria-labelledby="mealRulesHeading">
          <div class="mb-3">
            <h2 class="section-heading" id="mealRulesHeading">Target harian & simulasi uang makan</h2>
            <p class="section-caption">Selisih limit di atas biaya normal menjadi bonus. Hanya pengeluaran yang melebihi target harian yang mengurangi bonus.</p>
          </div>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="action" value="update_meal_rules">
            <div class="row g-3">
              <div class="col-12 col-md-4">
                <label class="form-label" for="mealLimit">Limit bulanan (Rp)</label>
                <input class="form-control" type="number" id="mealLimit" name="meal_limit" min="0" max="999999999999" step="1" value="<?= h((string) $mealLimit) ?>" required>
              </div>
              <div class="col-12 col-md-4">
                <label class="form-label" for="mealWeekdayTarget">Target Senin–Jumat (Rp/hari)</label>
                <input class="form-control" type="number" id="mealWeekdayTarget" name="meal_weekday_target" min="0" max="999999999999" step="1" value="<?= h((string) $mealWeekdayTarget) ?>" required>
              </div>
              <div class="col-12 col-md-4">
                <label class="form-label" for="mealWeekendTarget">Target Sabtu–Minggu (Rp/hari)</label>
                <input class="form-control" type="number" id="mealWeekendTarget" name="meal_weekend_target" min="0" max="999999999999" step="1" value="<?= h((string) $mealWeekendTarget) ?>" required>
              </div>
            </div>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
              <span class="text-muted-small">Periode otomatis: <?= h((string) $daysInMonth) ?> hari · <?= h((string) $mealWeekdayCount) ?> hari kerja · <?= h((string) $mealWeekendCount) ?> hari akhir pekan · <?= h((string) $mealHolidayCount) ?> hari libur tambahan</span>
              <button class="btn btn-success" type="submit">Simpan target</button>
            </div>
          </form>

          <div class="mt-4">
            <div class="mb-3">
              <h3 class="section-heading">Hari libur bulan ini</h3>
              <p class="section-caption">Tambahkan tanggal libur di hari kerja; target hari tersebut otomatis menjadi <?= h(rupiah(MEAL_HOLIDAY_TARGET)) ?>. Sabtu dan Minggu sudah dihitung sebagai akhir pekan.</p>
            </div>
            <form method="post" class="row g-2 align-items-end">
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
              <input type="hidden" name="action" value="add_meal_holiday">
              <div class="col-12 col-md-6">
                <label class="form-label" for="mealHolidayDate">Tanggal libur</label>
                <input class="form-control" type="date" id="mealHolidayDate" name="meal_holiday_date"
                  min="<?= h($monthKey . '-01') ?>" max="<?= h(sprintf('%s-%02d', $monthKey, $daysInMonth)) ?>" required>
              </div>
              <div class="col-12 col-md-auto">
                <button class="btn btn-outline-success" type="submit">Tambah tanggal libur</button>
              </div>
            </form>
            <?php if ($mealHolidayDates): ?>
              <div class="d-grid gap-2 mt-3">
                <?php foreach ($mealHolidayDates as $mealHolidayDate): ?>
                  <?php $mealHolidayInputId = 'mealHolidayEdit' . str_replace('-', '', $mealHolidayDate); ?>
                  <div class="meal-holiday-row">
                    <form method="post" class="meal-holiday-edit-form">
                      <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                      <input type="hidden" name="action" value="update_meal_holiday">
                      <input type="hidden" name="original_meal_holiday_date" value="<?= h($mealHolidayDate) ?>">
                      <div class="flex-grow-1">
                        <label class="visually-hidden" for="<?= h($mealHolidayInputId) ?>">Ubah tanggal libur</label>
                        <input class="form-control" type="date" id="<?= h($mealHolidayInputId) ?>" name="updated_meal_holiday_date"
                          min="<?= h($monthKey . '-01') ?>" max="<?= h(sprintf('%s-%02d', $monthKey, $daysInMonth)) ?>"
                          value="<?= h($mealHolidayDate) ?>" required>
                      </div>
                      <button class="btn btn-outline-success" type="submit">Simpan perubahan</button>
                    </form>
                    <form method="post" data-confirm-delete data-confirm-message="Hapus tanggal hari libur ini?">
                      <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                      <input type="hidden" name="action" value="delete_meal_holiday">
                      <input type="hidden" name="meal_holiday_date" value="<?= h($mealHolidayDate) ?>">
                      <button class="btn btn-outline-danger" type="submit">Hapus</button>
                    </form>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php else: ?>
              <div class="empty-state mt-3">Belum ada tanggal libur tambahan untuk bulan ini.</div>
            <?php endif; ?>
          </div>

          <div class="row g-3 mt-1" aria-label="Hasil simulasi uang makan">
            <div class="col-12 col-md-4">
              <article class="meal-metric h-100">
                <span class="summary-label">Biaya normal satu bulan</span>
                <strong class="meal-metric-value"><?= h(rupiah($mealNormalMonthly)) ?></strong>
                <span class="text-muted-small">
                  <?= h(rupiah($mealWeekdayTarget)) ?> × <?= h((string) ($mealWeekdayCount - $mealHolidayCount)) ?> hari kerja
                  <?php if ($mealHolidayCount > 0): ?>
                    + <?= h(rupiah(MEAL_HOLIDAY_TARGET)) ?> × <?= h((string) $mealHolidayCount) ?> hari libur
                  <?php endif; ?>
                  + <?= h(rupiah($mealWeekendTarget)) ?> × <?= h((string) $mealWeekendCount) ?> hari akhir pekan
                </span>
                <span class="<?= $mealBaselineDifference >= 0 ? 'text-success' : 'text-danger' ?> small fw-semibold">
                  <?= $mealBaselineDifference >= 0
                    ? 'Bonus awal ' . h(rupiah($mealBonusInitial)) . ' dari sisa limit setelah biaya normal'
                    : 'Limit kurang ' . h(rupiah(abs($mealBaselineDifference))) . ' dari biaya normal' ?>
                </span>
              </article>
            </div>
            <div class="col-12 col-md-4">
              <article class="meal-metric h-100">
                <span class="summary-label">Aktual bulan ini</span>
                <strong class="meal-metric-value"><?= h(rupiah($mealSpent)) ?></strong>
                <span class="text-muted-small">Target hari ini <?= h(rupiah($mealTodayTarget)) ?> · aktual hari ini <?= h(rupiah($mealSpentToday)) ?></span>
                <span class="<?= $mealTodayOverTarget > 0 ? 'text-danger' : 'text-success' ?> small fw-semibold">
                  <?= $mealTodayOverTarget > 0
                    ? 'Hari ini lebih target ' . h(rupiah($mealTodayOverTarget))
                    : 'Hari ini masih dalam target' . ($mealTodayTarget > $mealSpentToday ? ' · sisa ' . h(rupiah($mealTodayTarget - $mealSpentToday)) : '') ?>
                </span>
              </article>
            </div>
            <div class="col-12 col-md-4">
              <article class="meal-metric h-100">
                <span class="summary-label">Bonus awal bulan</span>
                <strong class="meal-metric-value"><?= h(rupiah($mealBonusInitial)) ?></strong>
                <span class="text-muted-small">Sisa bonus saat ini: <strong><?= h(rupiah($mealBonusRemaining)) ?></strong></span>
                <div class="progress meal-bonus-progress" role="progressbar"
                  aria-label="Sisa bonus uang makan"
                  aria-valuenow="<?= h((string) $mealBonusRemainingPercent) ?>"
                  aria-valuemin="0" aria-valuemax="100">
                  <div class="progress-bar bg-<?= h($mealBonusTone) ?>"
                    style="width: <?= h((string) $mealBonusRemainingPercent) ?>%"></div>
                </div>
                <span class="badge rounded-pill text-bg-<?= h($mealBonusTone) ?> align-self-start"><?= h($mealBonusStatus) ?></span>
                <span class="text-muted-small">Bonus awal = limit <?= h(rupiah($mealLimit)) ?> − biaya normal <?= h(rupiah($mealNormalMonthly)) ?> = <?= h(rupiah($mealBonusInitial)) ?>.</span>
                <span class="text-muted-small">Akumulasi pengeluaran di atas target harian: <?= h(rupiah($mealBonusDeduction)) ?>; bonus terpakai <?= h(rupiah($mealBonusConsumed)) ?>.</span>
                <span class="text-muted-small">Aman: lebih dari 50% · Sedang: 21–50% · Hampir habis: 20% atau kurang.</span>
                <?php if ($mealBonusOverrun > 0): ?>
                  <span class="text-danger small fw-semibold">Pengeluaran melampaui bonus sebesar <?= h(rupiah($mealBonusOverrun)) ?>.</span>
                <?php endif; ?>
              </article>
            </div>
          </div>

          <div class="mt-4">
            <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2">
              <div>
                <h3 class="section-heading">Selisih aktual per hari</h3>
                <p class="section-caption">Pengeluaran makan dibandingkan dengan target untuk hari tersebut.</p>
              </div>
              <span class="text-muted-small"><?= h((string) $mealOverTargetDays) ?> hari lebih target · total <?= h(rupiah($mealOverTargetAmount)) ?></span>
            </div>
            <?php if ($mealDailyBreakdown): ?>
              <div class="table-responsive meal-daily-breakdown" data-pagination-table data-page-size="5">
                <table class="table">
                  <thead><tr><th class="text-center"><input class="form-check-input m-0" type="checkbox" data-select-table aria-label="Pilih semua tanggal uang makan"></th><th>Tanggal</th><th class="text-end">Target</th><th class="text-end">Aktual</th><th class="text-end">Selisih</th></tr></thead>
                  <tbody>
                    <?php foreach ($mealDailyBreakdown as $mealDay): ?>
                      <tr data-pagination-row data-date="<?= h($mealDay['date']) ?>" data-transaction-ids="<?= h(implode(',', $mealTransactionIdsByDay[$mealDay['date']] ?? [])) ?>">
                        <td class="text-center"><input class="form-check-input m-0" type="checkbox" data-delete-select aria-label="Pilih semua transaksi uang makan tanggal <?= h(indonesian_date($mealDay['date'])) ?>"></td>
                        <td><?= h(indonesian_date($mealDay['date'])) ?></td>
                        <td class="text-end text-nowrap"><?= h(rupiah($mealDay['target'])) ?></td>
                        <td class="text-end text-nowrap"><?= h(rupiah($mealDay['spent'])) ?></td>
                        <td class="text-end text-nowrap <?= $mealDay['over'] > 0 ? 'text-danger fw-semibold' : 'text-success' ?>">
                          <?= $mealDay['over'] > 0
                            ? 'Lebih ' . h(rupiah($mealDay['over']))
                            : ($mealDay['spent'] === $mealDay['target'] ? 'Pas target' : 'Sisa ' . h(rupiah($mealDay['target'] - $mealDay['spent']))) ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
              <nav class="table-pagination" data-pagination-controls aria-label="Halaman rekap selisih harian" hidden>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-page-prev aria-label="Halaman sebelumnya">‹ Sebelumnya</button>
                <span class="table-page-status" data-page-status></span>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-page-next aria-label="Halaman berikutnya">Selanjutnya ›</button>
              </nav>
              <div class="empty-state table-filter-empty" data-filter-empty hidden>Tidak ada baris yang cocok dengan filter.</div>
            <?php else: ?>
              <div class="empty-state">Belum ada transaksi uang makan bulan ini untuk dibandingkan dengan target harian.</div>
            <?php endif; ?>
          </div>
        </section>
      <?php endif; ?>

      <?php render_table_filters($csrfToken); ?>

      <section class="card-soft table-card">
        <div class="mb-3">
          <h2 class="section-heading">Riwayat transaksi <?= h($selectedCategory['label']) ?></h2>
          <p class="section-caption"><?= count($selectedTransactions) ?> transaksi bulan <?= h($monthTitle) ?></p>
        </div>
        <?php if ($selectedTransactions): ?>
          <div class="table-responsive" data-pagination-table data-page-size="5">
            <table class="table">
              <thead><tr><th class="text-center"><input class="form-check-input m-0" type="checkbox" data-select-table aria-label="Pilih semua transaksi kategori"></th><th>Tanggal</th><th>Waktu</th><th>Keterangan</th><th>Sumber dana</th><th class="text-end">Jumlah</th><th class="text-end">Aksi</th></tr></thead>
              <tbody>
                <?php foreach ($selectedTransactions as $transaction): ?>
                  <tr data-pagination-row data-date="<?= h($transaction['date']) ?>" data-transaction-ids="<?= h((string) $transaction['id']) ?>">
                    <td class="text-center"><input class="form-check-input m-0" type="checkbox" data-delete-select aria-label="Pilih transaksi <?= h($transaction['description']) ?>"></td>
                    <td class="text-nowrap"><?= h(indonesian_date((string) $transaction['date'])) ?></td>
                    <td><?= h($transaction['time']) ?></td>
                    <td><?= h($transaction['description']) ?></td>
                    <td><?= ($transaction['payment_method'] ?? 'cash') === 'bank' ? 'Transfer bank' : 'Cash' ?></td>
                    <td class="text-end text-nowrap fw-semibold"><?= h(rupiah((int) $transaction['amount'])) ?></td>
                    <td class="text-end">
                      <a class="btn btn-sm btn-outline-primary me-1" href="transaksi.php?edit=<?= h((string) $transaction['id']) ?>#transactionForm">Ubah</a>
                      <form method="post" data-confirm-delete class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="action" value="delete_transaction">
                        <input type="hidden" name="transaction_id" value="<?= h($transaction['id']) ?>">
                        <button class="btn btn-sm btn-outline-danger" type="submit" aria-label="Hapus transaksi <?= h($transaction['description']) ?>">Hapus</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <nav class="table-pagination" data-pagination-controls aria-label="Halaman riwayat transaksi kategori" hidden>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-page-prev aria-label="Halaman sebelumnya">‹ Sebelumnya</button>
            <span class="table-page-status" data-page-status></span>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-page-next aria-label="Halaman berikutnya">Selanjutnya ›</button>
          </nav>
          <div class="empty-state table-filter-empty" data-filter-empty hidden>Tidak ada baris yang cocok dengan filter.</div>
        <?php else: ?>
          <div class="empty-state">Belum ada transaksi untuk kategori ini bulan ini.</div>
        <?php endif; ?>
      </section>
      <footer class="text-center text-muted-small py-4">SakuMon · Catat dengan rutin, kelola dengan bijak.</footer>
    </main>
  </div>
</div>

<div class="offcanvas offcanvas-start" tabindex="-1" id="mobileMenu" aria-labelledby="mobileMenuLabel">
  <div class="offcanvas-header">
    <h2 class="offcanvas-title fs-5" id="mobileMenuLabel">Kebutuhanku</h2>
    <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Tutup"></button>
  </div>
  <div class="offcanvas-body p-2">
    <a class="side-link" href="contoh.php#dashboard">🏠 Dashboard</a>
    <a class="side-link" href="transaksi.php">📋 Transaksi</a>
    <a class="side-link" href="game.php">⚔️ GAME</a>
    <?php foreach (EXPENSE_CATEGORIES as $key => $category): ?>
      <a class="side-link <?= $key === $selectedCategorySlug ? 'active' : '' ?>" href="kebutuhan.php?kategori=<?= h($key) ?>">
        <?= h($category['icon']) ?> <?= h($category['label']) ?>
      </a>
    <?php endforeach; ?>
    <?php render_logout_form($csrfToken, 'btn btn-outline-light w-100 mt-3'); ?>
  </div>
</div>

<div class="modal fade" id="budgetModal" tabindex="-1" aria-labelledby="budgetModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" method="post">
      <div class="modal-header">
        <h2 class="modal-title fs-5" id="budgetModalLabel">Atur limit bulanan</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
        <input type="hidden" name="action" value="update_budget">
        <input type="hidden" name="budget_category" id="budgetCategory">
        <p class="mb-2">Kategori: <strong id="budgetCategoryName"></strong></p>
        <label class="form-label" for="budgetAmount">Batas anggaran bulan ini (Rp)</label>
        <input class="form-control" type="number" name="budget_amount" id="budgetAmount" min="0" max="999999999999" step="1" required>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
        <button type="submit" class="btn btn-success">Simpan limit</button>
      </div>
    </form>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js"></script>
<script src="app.js?v=<?= h($scriptVersion) ?>"></script>
</body>
</html>
<?php
exit;
endif;
?>
<?php
$isTransactionPage = basename($_SERVER['SCRIPT_NAME'] ?? '') === 'transaksi.php';
if ($isTransactionPage):
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Transaksi — SakuMon</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="app.css?v=<?= h($assetVersion) ?>" rel="stylesheet">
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
      <a class="side-link active" href="transaksi.php"><span>📋</span> Transaksi</a>
      <a class="side-link" href="game.php"><span>⚔️</span> GAME</a>
    </nav>
    <div class="side-label">Kebutuhanku</div>
    <nav aria-label="Menu kebutuhan">
      <?php foreach (EXPENSE_CATEGORIES as $key => $category): ?>
        <a class="side-link" href="kebutuhan.php?kategori=<?= h($key) ?>"><span><?= h($category['icon']) ?></span> <?= h($category['label']) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php render_profile($csrfToken); ?>
  </aside>

  <div class="main-area">
    <header class="topbar d-flex align-items-center justify-content-between px-3 px-md-4">
      <div class="d-flex align-items-center gap-2">
        <button class="btn btn-outline-secondary btn-sm d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#mobileMenu" aria-controls="mobileMenu" aria-label="Buka menu">☰</button>
        <a class="mobile-brand d-lg-none" href="contoh.php#dashboard">SakuMon</a>
        <span class="text-muted-small d-none d-lg-inline">Catat uang masuk dan keluar</span>
      </div>
      <span class="text-muted-small">📅 <?= h($dateTitle) ?></span>
    </header>

    <main class="content-wrap">
      <?php if (is_array($flash)): ?>
        <div class="alert alert-<?= h($flash['type'] ?? 'info') ?> notification alert-dismissible fade show" role="alert">
          <?= h($flash['message'] ?? '') ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
        </div>
      <?php endif; ?>

      <section class="mb-4">
        <h1 class="page-title">Transaksi</h1>
        <p class="page-subtitle">Tambah pemasukan atau pengeluaran dan lihat riwayat bulan <?= h($monthTitle) ?>.</p>
      </section>

      <section class="card-soft table-card opening-balance-card mb-4" aria-labelledby="openingBalancesTitle">
        <div class="mb-3">
          <h2 class="section-heading" id="openingBalancesTitle">Saldo awal</h2>
          <p class="section-caption mb-0">Atur patokan saldo bank dan cash secara terpisah. Nilai ini hanya memengaruhi saldo saat ini, bukan laporan pemasukan atau pengeluaran.</p>
        </div>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
          <input type="hidden" name="action" value="update_opening_balances">
          <div class="row g-3">
            <div class="col-12 col-md-6">
              <div class="opening-balance-field bank-opening-balance">
                <label class="form-label" for="bankOpeningBalance">Saldo awal bank (Rp)</label>
                <input class="form-control" type="number" name="bank_opening_balance" id="bankOpeningBalance" min="0" max="999999999999" step="1" value="<?= h((string) ($data['opening_balances']['bank'] ?? 0)) ?>" required>
              </div>
            </div>
            <div class="col-12 col-md-6">
              <div class="opening-balance-field cash-opening-balance">
                <label class="form-label" for="cashOpeningBalance">Saldo awal cash (Rp)</label>
                <input class="form-control" type="number" name="cash_opening_balance" id="cashOpeningBalance" min="0" max="999999999999" step="1" value="<?= h((string) ($data['opening_balances']['cash'] ?? 0)) ?>" required>
              </div>
            </div>
          </div>
          <div class="mt-3 d-flex justify-content-end">
            <button type="submit" class="btn btn-success px-4">Simpan saldo awal</button>
          </div>
        </form>
      </section>

      <section class="row g-3 mb-4" aria-label="Ringkasan saldo">
        <div class="col-12 col-md-4">
          <article class="card-soft summary-card total-balance-card h-100">
            <div class="summary-label">Saldo saat ini</div>
            <div class="summary-value"><?= h(rupiah($balance)) ?></div>
            <div class="summary-note">Total uang di bank dan cash</div>
          </article>
        </div>
        <div class="col-12 col-md-4">
          <article class="card-soft summary-card h-100 bank-balance-card">
            <div class="summary-label">Saldo bank</div>
            <div class="summary-value"><?= h(rupiah($bankBalance)) ?></div>
            <div class="summary-note">Dana melalui transfer bank</div>
          </article>
        </div>
        <div class="col-12 col-md-4">
          <article class="card-soft summary-card h-100 cash-balance-card">
            <div class="summary-label">Saldo cash</div>
            <div class="summary-value"><?= h(rupiah($cashBalance)) ?></div>
            <div class="summary-note">Dana tunai</div>
          </article>
        </div>
      </section>

      <section class="card-soft table-card mb-4" id="transactionForm">
        <div class="mb-3">
          <h2 class="section-heading"><?= $editingTransaction !== null ? 'Ubah transaksi' : 'Tambah transaksi' ?></h2>
          <p class="section-caption"><?= $editingTransaction !== null
            ? 'Perbaiki data transaksi, lalu simpan perubahan.'
            : 'Transaksi pengeluaran akan otomatis masuk ke ringkasan kategorinya.' ?></p>
        </div>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
          <input type="hidden" name="action" value="<?= $editingTransaction !== null ? 'update_transaction' : 'add_transaction' ?>">
          <?php if ($editingTransaction !== null): ?>
            <input type="hidden" name="transaction_id" value="<?= h((string) $editingTransaction['id']) ?>">
          <?php endif; ?>
          <div class="row g-3">
            <div class="col-12 col-md-6">
              <label class="form-label" for="transactionType">Jenis transaksi</label>
              <select class="form-select" name="type" id="transactionType" required>
                <option value="expense" <?= $transactionFormData['type'] === 'expense' ? 'selected' : '' ?>>Uang keluar</option>
                <option value="income" <?= $transactionFormData['type'] === 'income' ? 'selected' : '' ?>>Uang masuk</option>
              </select>
            </div>
            <div class="col-12 col-md-6">
              <label class="form-label" for="transactionCategory">Kategori</label>
              <select class="form-select" name="category" id="transactionCategory" required>
                <option value="Uang Saku" data-type="income" <?= $transactionFormData['category'] === 'Uang Saku' ? 'selected' : '' ?>>Uang Saku</option>
                <?php foreach (EXPENSE_CATEGORIES as $category): ?>
                  <option value="<?= h($category['label']) ?>" data-type="expense" <?= $transactionFormData['category'] === $category['label'] ? 'selected' : '' ?>><?= h($category['label']) ?></option>
                <?php endforeach; ?>
                <option value="Lainnya" data-type="expense" <?= $transactionFormData['category'] === 'Lainnya' ? 'selected' : '' ?>>Lainnya</option>
              </select>
            </div>
            <div class="col-12 col-md-6">
              <label class="form-label" for="transactionPaymentMethod">Sumber dana</label>
              <select class="form-select" name="payment_method" id="transactionPaymentMethod" required>
                <option value="cash" <?= $transactionFormData['payment_method'] === 'cash' ? 'selected' : '' ?>>Cash</option>
                <option value="bank" <?= $transactionFormData['payment_method'] === 'bank' ? 'selected' : '' ?>>Transfer bank</option>
              </select>
              <div class="form-text" id="cashIncomeTransferHint" hidden>Pemasukan Cash dianggap sebagai tarik tunai: saldo bank berkurang dan saldo Cash bertambah.</div>
            </div>
            <div class="col-12 col-md-6">
              <label class="form-label" for="transactionAmount">Jumlah (Rp)</label>
              <input class="form-control" type="number" name="amount" id="transactionAmount" min="1" max="999999999999" step="1" placeholder="Contoh: 25000" value="<?= h((string) $transactionFormData['amount']) ?>" required>
            </div>
            <div class="col-12 col-md-6">
              <label class="form-label" for="transactionDescription">Keterangan</label>
              <input class="form-control" type="text" name="description" id="transactionDescription" maxlength="120" placeholder="Contoh: Makan siang" value="<?= h((string) $transactionFormData['description']) ?>" required>
            </div>
            <div class="col-12 col-md-6">
              <label class="form-label" for="transactionDate">Tanggal</label>
              <input class="form-control" type="date" name="date" id="transactionDate" value="<?= h((string) $transactionFormData['date']) ?>" required>
            </div>
            <div class="col-12 col-md-6">
              <label class="form-label" for="transactionTime">Waktu</label>
              <input class="form-control" type="time" name="time" id="transactionTime" value="<?= h((string) $transactionFormData['time']) ?>" required>
            </div>
          </div>
          <div class="mt-3 d-flex justify-content-end gap-2">
            <?php if ($editingTransaction !== null): ?>
              <a class="btn btn-light border" href="transaksi.php">Batal</a>
            <?php endif; ?>
            <button type="submit" class="btn btn-success px-4"><?= $editingTransaction !== null ? 'Simpan perubahan' : 'Simpan transaksi' ?></button>
          </div>
        </form>
      </section>

      <?php render_table_filters($csrfToken); ?>

      <section class="card-soft table-card">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-2">
          <div>
            <h2 class="section-heading">Riwayat transaksi</h2>
            <p class="section-caption"><?= count($monthTransactions) ?> transaksi pada <?= h($monthTitle) ?></p>
          </div>
          <label class="visually-hidden" for="transactionSearch">Cari transaksi</label>
          <input id="transactionSearch" class="form-control search-input" type="search" placeholder="Cari keterangan atau kategori...">
        </div>
        <?php if ($monthTransactions): ?>
          <div class="table-responsive" data-pagination-table data-page-size="5">
            <table class="table">
              <thead>
                <tr><th class="text-center"><input class="form-check-input m-0" type="checkbox" data-select-table aria-label="Pilih semua transaksi"></th><th>Tanggal</th><th>Kategori</th><th>Keterangan</th><th>Jenis</th><th>Sumber dana</th><th class="text-end">Jumlah</th><th class="text-end">Aksi</th></tr>
              </thead>
              <tbody>
              <?php foreach ($monthTransactions as $transaction): ?>
                <tr data-transaction-row data-pagination-row data-date="<?= h($transaction['date']) ?>" data-transaction-ids="<?= h((string) $transaction['id']) ?>">
                  <td class="text-center"><input class="form-check-input m-0" type="checkbox" data-delete-select aria-label="Pilih transaksi <?= h($transaction['description']) ?>"></td>
                  <td class="text-nowrap"><?= h(indonesian_date((string) $transaction['date'])) ?><span class="d-block text-muted-small"><?= h($transaction['time']) ?></span></td>
                  <td><?= h($transaction['category']) ?></td>
                  <td><?= h($transaction['description']) ?></td>
                  <td><span class="badge rounded-pill <?= $transaction['type'] === 'income' ? 'text-bg-success' : 'text-bg-light' ?>"><?= $transaction['type'] === 'income' ? 'Masuk' : 'Keluar' ?></span></td>
                  <td><span class="badge rounded-pill text-bg-light"><?= ($transaction['payment_method'] ?? 'cash') === 'bank' ? 'Transfer bank' : 'Cash' ?></span></td>
                  <td class="text-end text-nowrap fw-semibold <?= $transaction['type'] === 'income' ? 'text-success' : '' ?>"><?= $transaction['type'] === 'income' ? '+' : '−' ?><?= h(rupiah((int) $transaction['amount'])) ?></td>
                  <td class="text-end">
                    <a class="btn btn-sm btn-outline-primary me-1" href="transaksi.php?edit=<?= h((string) $transaction['id']) ?>#transactionForm">Ubah</a>
                    <form method="post" data-confirm-delete class="d-inline">
                      <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                      <input type="hidden" name="action" value="delete_transaction">
                      <input type="hidden" name="transaction_id" value="<?= h($transaction['id']) ?>">
                      <button class="btn btn-sm btn-outline-danger" type="submit" aria-label="Hapus transaksi <?= h($transaction['description']) ?>">Hapus</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <nav class="table-pagination" data-pagination-controls aria-label="Halaman riwayat transaksi" hidden>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-page-prev aria-label="Halaman sebelumnya">‹ Sebelumnya</button>
            <span class="table-page-status" data-page-status></span>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-page-next aria-label="Halaman berikutnya">Selanjutnya ›</button>
          </nav>
          <div class="empty-state table-filter-empty" data-filter-empty hidden>Tidak ada transaksi yang cocok dengan filter atau pencarian.</div>
        <?php else: ?>
          <div class="empty-state">Belum ada transaksi bulan ini. Gunakan formulir di atas untuk mulai mencatat.</div>
        <?php endif; ?>
      </section>
      <footer class="text-center text-muted-small py-4">SakuMon · Catat dengan rutin, kelola dengan bijak.</footer>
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
    <a class="side-link active" href="transaksi.php">📋 Transaksi</a>
    <a class="side-link" href="game.php">⚔️ GAME</a>
    <div class="side-label">Kebutuhanku</div>
    <?php foreach (EXPENSE_CATEGORIES as $key => $category): ?>
      <a class="side-link" href="kebutuhan.php?kategori=<?= h($key) ?>"><?= h($category['icon']) ?> <?= h($category['label']) ?></a>
    <?php endforeach; ?>
    <?php render_logout_form($csrfToken, 'btn btn-outline-light w-100 mt-3'); ?>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="app.js?v=<?= h($scriptVersion) ?>"></script>
</body>
</html>
<?php
exit;
endif;
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="description" content="Dashboard untuk mencatat dan memantau uang saku, anggaran, serta transaksi.">
  <title>SakuMon — Dashboard Uang Saku</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="app.css?v=<?= h($assetVersion) ?>" rel="stylesheet">
</head>
<body>
<div class="app-shell d-flex">
  <aside class="sidebar d-none d-lg-flex flex-column">
    <a class="brand text-decoration-none" href="#dashboard">
      <span class="brand-mark">S</span>
      <span>
        <span class="brand-name d-block">SakuMon</span>
        <span class="brand-caption">Kelola uang dengan tenang</span>
      </span>
    </a>
    <div class="side-label">Menu utama</div>
    <nav aria-label="Navigasi utama">
      <a class="side-link active" href="contoh.php#dashboard"><span>🏠</span> Dashboard</a>
      <a class="side-link" href="contoh.php#anggaran"><span>🎯</span> Anggaran</a>
      <a class="side-link" href="transaksi.php"><span>📋</span> Transaksi</a>
      <a class="side-link" href="game.php"><span>⚔️</span> GAME</a>
    </nav>
    <div class="side-label">Kebutuhanku</div>
    <nav aria-label="Menu kebutuhan">
      <?php foreach (EXPENSE_CATEGORIES as $key => $category): ?>
        <a class="side-link" href="kebutuhan.php?kategori=<?= h($key) ?>"><span><?= h($category['icon']) ?></span> <?= h($category['label']) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php render_profile($csrfToken); ?>
  </aside>

  <div class="main-area">
    <header class="topbar d-flex align-items-center justify-content-between px-3 px-md-4">
      <div class="d-flex align-items-center gap-2">
        <button class="btn btn-outline-secondary btn-sm d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#mobileMenu" aria-controls="mobileMenu" aria-label="Buka menu">☰</button>
        <a class="mobile-brand d-lg-none" href="contoh.php#dashboard">SakuMon</a>
        <span class="text-muted-small d-none d-lg-inline">Ringkasan keuangan pribadi</span>
      </div>
      <div class="d-flex align-items-center gap-2 gap-md-3">
        <span class="text-muted-small">📅 <?= h($dateTitle) ?></span>
        <span class="avatar d-none d-sm-grid">Rp</span>
      </div>
    </header>

    <main id="dashboard" class="content-wrap">
      <?php if (is_array($flash)): ?>
        <div class="alert alert-<?= h($flash['type'] ?? 'info') ?> notification alert-dismissible fade show" role="alert">
          <?= h($flash['message'] ?? '') ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
        </div>
      <?php endif; ?>

      <section class="mb-4">
        <div>
          <h1 class="page-title">Dashboard uang saku</h1>
          <p class="page-subtitle">Pantau saldo, anggaran kebutuhan, dan transaksi bulan ini.</p>
        </div>
      </section>

      <section class="row g-3 mb-4" aria-label="Saldo menurut sumber dana">
        <div class="col-12 col-sm-6">
          <article class="card-soft summary-card bank-balance-card">
            <div class="d-flex justify-content-between align-items-start">
              <div>
                <div class="summary-label">Saldo di bank</div>
                <div class="summary-value"><?= h(rupiah($bankBalance)) ?></div>
                <div class="summary-note">Pemasukan dan pengeluaran melalui transfer bank</div>
              </div>
              <span class="summary-icon" aria-hidden="true">🏦</span>
            </div>
          </article>
        </div>
        <div class="col-12 col-sm-6">
          <article class="card-soft summary-card cash-balance-card">
            <div class="d-flex justify-content-between align-items-start">
              <div>
                <div class="summary-label">Saldo cash</div>
                <div class="summary-value"><?= h(rupiah($cashBalance)) ?></div>
                <div class="summary-note">Pemasukan dan pengeluaran secara tunai</div>
              </div>
              <span class="summary-icon" aria-hidden="true">👛</span>
            </div>
          </article>
        </div>
      </section>

      <section class="row g-3 mb-4 dashboard-summary" aria-label="Ringkasan keuangan">
        <div class="col-12 col-sm-6 col-xl-3">
          <article class="card-soft summary-card total-balance-card">
            <div class="d-flex justify-content-between align-items-start">
              <div>
                <div class="summary-label">Saldo saat ini</div>
                <div class="summary-value"><?= h(rupiah($balance)) ?></div>
                <div class="summary-note">Akumulasi seluruh transaksi</div>
              </div>
              <span class="summary-icon">💰</span>
            </div>
          </article>
        </div>
        <div class="col-12 col-sm-6 col-xl-3">
          <article class="card-soft summary-card">
            <div class="d-flex justify-content-between align-items-start">
              <div>
                <div class="summary-label">Pemasukan bulan ini</div>
                <div class="summary-value"><?= h(rupiah($incomeThisMonth)) ?></div>
                <div class="summary-note">Uang saku dan pemasukan lain</div>
              </div>
              <span class="summary-icon">↗️</span>
            </div>
          </article>
        </div>
        <div class="col-12 col-sm-6 col-xl-3">
          <article class="card-soft summary-card">
            <div class="d-flex justify-content-between align-items-start">
              <div>
                <div class="summary-label">Pengeluaran bulan ini</div>
                <div class="summary-value"><?= h(rupiah($expenseThisMonth)) ?></div>
                <div class="summary-note"><?= count($monthTransactions) ?> transaksi tercatat</div>
              </div>
              <span class="summary-icon">↘️</span>
            </div>
          </article>
        </div>
        <div class="col-12 col-sm-6 col-xl-3">
          <article class="card-soft summary-card">
            <div class="d-flex justify-content-between align-items-start">
              <div>
                <div class="summary-label">Dana aman & tabungan</div>
                <div class="summary-value"><?= h(rupiah($balance)) ?></div>
                <div class="summary-note"><?= h(rupiah($emergencyReserve)) ?> darurat · <?= h(rupiah($savings)) ?> tabungan</div>
              </div>
              <span class="summary-icon">🛡️</span>
            </div>
          </article>
        </div>
      </section>

      <section id="anggaran" class="mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
          <div>
            <h2 class="section-heading">Anggaran kebutuhan</h2>
            <p class="section-caption">Dana Uang Darurat otomatis berasal dari pemasukan Uang Saku bulan ini dikurangi total limit kebutuhan lainnya (minimum Rp0). Makan menampilkan sisa bonus harian; Kendaraan menampilkan pengeluaran mingguan serta proyeksi akhir bulan.</p>
          </div>
        </div>
        <div class="row g-3">
          <?php foreach ($categorySummary as $summary): ?>
            <div class="col-12 col-md-6 col-xl-4">
              <article class="card-soft budget-card">
                <div class="d-flex align-items-center gap-3 mb-3">
                  <span class="category-icon"><?= h($summary['icon']) ?></span>
                  <div class="flex-grow-1 min-w-0">
                    <div class="budget-title"><?= h($summary['label']) ?></div>
                    <div class="budget-numbers"><?= h(rupiah($summary['spent'])) ?> / <?= h(rupiah($summary['limit'])) ?></div>
                    <?php if ($summary['key'] === 'darurat'): ?>
                      <div class="text-muted-small">Terpakai / dana sisa Uang Saku</div>
                    <?php endif; ?>
                  </div>
                  <?php if ($summary['key'] === 'darurat'): ?>
                    <span class="badge rounded-pill text-bg-success">Dana sisa</span>
                  <?php else: ?>
                    <button class="btn btn-sm btn-light border" type="button" aria-label="Atur anggaran <?= h($summary['label']) ?>"
                      data-bs-toggle="modal" data-bs-target="#budgetModal"
                      data-category="<?= h($summary['key']) ?>"
                      data-name="<?= h($summary['label']) ?>"
                      data-amount="<?= h((string) $summary['limit']) ?>">✎</button>
                  <?php endif; ?>
                </div>
                <div class="progress" role="progressbar" aria-label="Pemakaian anggaran <?= h($summary['label']) ?>" aria-valuenow="<?= h((string) $summary['barPercent']) ?>" aria-valuemin="0" aria-valuemax="100">
                  <div class="progress-bar bg-<?= h($summary['tone']) ?>" style="width: <?= h((string) $summary['barPercent']) ?>%"></div>
                </div>
                <?php if ($summary['key'] === 'makan'): ?>
                  <div class="forecast-note">
                    <span>Bonus tersisa: <strong class="<?= $mealBonusTone === 'warning' ? 'text-warning-emphasis' : 'text-' . h($mealBonusTone) ?>"><?= h(rupiah($mealBonusRemaining)) ?></strong></span>
                    <span>Dari bonus awal <?= h(rupiah($mealBonusInitial)) ?></span>
                    <span class="badge rounded-pill text-bg-<?= h($mealBonusTone) ?> align-self-start"><?= h($mealBonusStatus) ?></span>
                  </div>
                <?php elseif ($summary['key'] === 'kendaraan'): ?>
                  <div class="forecast-note">
                    <span>Minggu ini: <strong><?= h(rupiah($summary['weeklySpent'])) ?></strong></span>
                    <span>Proyeksi akhir bulan: <strong class="<?= $summary['forecast'] > $summary['limit'] ? 'text-danger' : 'text-success' ?>"><?= h(rupiah($summary['forecast'])) ?></strong></span>
                    <span class="<?= $summary['forecast'] > $summary['limit'] ? 'text-danger' : 'text-muted' ?>">
                      <?= $summary['forecast'] > $summary['limit'] ? 'Perkiraan melewati limit' : 'Perkiraan dalam limit' ?>
                    </span>
                  </div>
                <?php endif; ?>
                <div class="budget-footer">
                  <span><?= $summary['key'] === 'darurat'
                    ? ($summary['remaining'] >= 0 ? 'Dana tersisa ' . h(rupiah($summary['remaining'])) : 'Melebihi dana ' . h(rupiah(abs($summary['remaining']))))
                    : ($summary['remaining'] >= 0 ? 'Sisa ' . h(rupiah($summary['remaining'])) : 'Lebih ' . h(rupiah(abs($summary['remaining'])))) ?></span>
                  <span class="badge rounded-pill text-bg-<?= h($summary['tone']) ?>"><?= h($summary['status']) ?> · <?= h((string) $summary['percent']) ?>%</span>
                </div>
              </article>
            </div>
          <?php endforeach; ?>
        </div>
      </section>

      <section class="row g-3 mb-4">
        <div class="col-12 col-xl-7">
          <article class="card-soft table-card">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
              <div>
                <h2 class="section-heading">Komposisi pengeluaran</h2>
                <p class="section-caption">Pembagian pengeluaran per kategori bulan ini.</p>
              </div>
              <span class="badge rounded-pill text-bg-light"><?= h($monthTitle) ?> · <?= h(rupiah($expenseThisMonth)) ?></span>
            </div>
            <?php if ($largestCategories): ?>
              <div class="expense-chart-wrap">
                <canvas id="expenseChart" role="img" aria-label="Grafik lingkaran pengeluaran per kategori"></canvas>
              </div>
            <?php else: ?>
              <div class="empty-state">Belum ada pengeluaran bulan ini.</div>
            <?php endif; ?>
            <?php if ($alertCategory !== null): ?>
              <div class="alert alert-warning notification mt-3 mb-0 py-2">
                ⚠️ <strong><?= h($alertCategory['label']) ?></strong> sudah memakai <?= h((string) $alertCategory['percent']) ?>% dari anggaran.
              </div>
            <?php endif; ?>
          </article>
        </div>
        <div class="col-12 col-xl-5">
          <article class="card-soft table-card">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
              <div>
                <h2 class="section-heading">Transaksi hari ini</h2>
                <p class="section-caption"><?= h($dateTitle) ?> · <?= count($todayTransactions) ?> transaksi</p>
              </div>
              <div class="text-end">
                <span class="text-muted-small d-block">Total pengeluaran</span>
                <strong class="text-danger text-nowrap"><?= h(rupiah($expenseToday)) ?></strong>
              </div>
            </div>
            <?php if ($todayTransactions): ?>
              <div class="table-responsive today-transactions-list" data-pagination-table data-page-size="5" tabindex="0" aria-label="Daftar transaksi hari ini">
                <table class="table">
                  <thead><tr><th>Waktu & keterangan</th><th class="text-end">Jumlah</th></tr></thead>
                  <tbody>
                  <?php foreach ($todayTransactions as $transaction): ?>
                    <tr data-pagination-row>
                      <td>
                        <span class="d-block fw-semibold"><?= h($transaction['description']) ?></span>
                        <span class="text-muted-small"><?= h($transaction['time']) ?> · <?= h($transaction['category']) ?> · <?= ($transaction['payment_method'] ?? 'cash') === 'bank' ? 'Transfer bank' : 'Cash' ?></span>
                      </td>
                      <td class="text-end fw-semibold <?= $transaction['type'] === 'income' ? 'text-success' : '' ?>">
                        <?= $transaction['type'] === 'income' ? '+' : '−' ?><?= h(rupiah((int) $transaction['amount'])) ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
              <nav class="table-pagination" data-pagination-controls aria-label="Halaman transaksi hari ini" hidden>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-page-prev aria-label="Halaman sebelumnya">‹ Sebelumnya</button>
                <span class="table-page-status" data-page-status></span>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-page-next aria-label="Halaman berikutnya">Selanjutnya ›</button>
              </nav>
            <?php else: ?>
              <div class="empty-state">Belum ada transaksi hari ini. Catat transaksi pertamamu.</div>
            <?php endif; ?>
            <div class="text-end mt-2"><a class="text-decoration-none small" href="transaksi.php">Buka halaman transaksi →</a></div>
          </article>
        </div>
      </section>

      <footer class="text-center text-muted-small py-4">SakuMon · Catat dengan rutin, kelola dengan bijak.</footer>
    </main>
  </div>
</div>

<div class="offcanvas offcanvas-start" tabindex="-1" id="mobileMenu" aria-labelledby="mobileMenuLabel">
  <div class="offcanvas-header">
    <h2 class="offcanvas-title fs-5" id="mobileMenuLabel">SakuMon</h2>
    <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Tutup"></button>
  </div>
  <div class="offcanvas-body p-2">
    <a class="side-link" href="contoh.php#dashboard">🏠 Dashboard</a>
    <a class="side-link" href="contoh.php#anggaran">🎯 Anggaran</a>
    <a class="side-link" href="transaksi.php">📋 Transaksi</a>
    <a class="side-link" href="game.php">⚔️ GAME</a>
    <div class="side-label">Kebutuhanku</div>
    <?php foreach (EXPENSE_CATEGORIES as $key => $category): ?>
      <a class="side-link" href="kebutuhan.php?kategori=<?= h($key) ?>"><?= h($category['icon']) ?> <?= h($category['label']) ?></a>
    <?php endforeach; ?>
    <?php render_logout_form($csrfToken, 'btn btn-outline-light w-100 mt-3'); ?>
  </div>
</div>

<div class="modal fade" id="budgetModal" tabindex="-1" aria-labelledby="budgetModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" method="post">
      <div class="modal-header">
        <h2 class="modal-title fs-5" id="budgetModalLabel">Atur anggaran</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
        <input type="hidden" name="action" value="update_budget">
        <input type="hidden" name="budget_category" id="budgetCategory">
        <p class="mb-2">Kategori: <strong id="budgetCategoryName"></strong></p>
        <label class="form-label" for="budgetAmount">Batas anggaran bulan ini (Rp)</label>
        <input class="form-control" type="number" name="budget_amount" id="budgetAmount" min="0" max="999999999999" step="1" required>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
        <button type="submit" class="btn btn-success">Simpan anggaran</button>
      </div>
    </form>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if ($expenseChartData['values']): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js"></script>
<script>
  const expenseChartData = <?= json_encode($expenseChartData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  const expenseChartCanvas = document.getElementById("expenseChart");
  if (expenseChartCanvas) {
    const idr = new Intl.NumberFormat("id-ID", {
      style: "currency",
      currency: "IDR",
      maximumFractionDigits: 0
    });
    new Chart(expenseChartCanvas, {
      type: "pie",
      data: {
        labels: expenseChartData.labels,
        datasets: [{
          data: expenseChartData.values,
          backgroundColor: ["#f59e0b", "#0ea5e9", "#3b82f6", "#ef4444", "#ec4899", "#14b8a6", "#8b5cf6"],
          borderColor: "#ffffff",
          borderWidth: 2,
          hoverOffset: 6
        }]
      },
      options: {
        maintainAspectRatio: false,
        plugins: {
          legend: {
            position: "bottom",
            labels: { usePointStyle: true, padding: 16 }
          },
          tooltip: {
            callbacks: {
              label(context) {
                const total = context.dataset.data.reduce((sum, value) => sum + value, 0);
                const share = total > 0 ? (context.raw / total * 100).toFixed(1) : "0.0";
                return `${context.label}: ${idr.format(context.raw)} (${share}%)`;
              }
            }
          }
        }
      }
    });
  }
</script>
<?php endif; ?>
<script src="app.js?v=<?= h($scriptVersion) ?>"></script>
</body>
</html>

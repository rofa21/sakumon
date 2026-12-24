<?php
declare(strict_types=1);

function db_connection(): PDO
{
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $configPath = __DIR__ . DIRECTORY_SEPARATOR . 'db.config.php';
    if (is_file($configPath)) {
        $config = require $configPath;
        if (
            !is_array($config)
            || !isset($config['host'], $config['database'], $config['username'], $config['password'])
            || !is_string($config['host'])
            || !is_string($config['database'])
            || !is_string($config['username'])
            || !is_string($config['password'])
            || $config['host'] === ''
            || $config['database'] === ''
            || $config['username'] === ''
        ) {
            error_log('SakuMon database configuration file is invalid.');
            throw new PDOException('Konfigurasi database SakuMon tidak valid. Periksa db.config.php.');
        }

        $host = $config['host'];
        $port = isset($config['port']) && is_string($config['port']) ? $config['port'] : '3306';
        $database = $config['database'];
        $username = $config['username'];
        $password = $config['password'];
    } else {
        $host = getenv('SAKUMON_DB_HOST') ?: '127.0.0.1';
        $port = getenv('SAKUMON_DB_PORT') ?: '3306';
        $database = getenv('SAKUMON_DB_NAME') ?: 'database';
        $username = getenv('SAKUMON_DB_USER') ?: 'root';
        $environmentPassword = getenv('SAKUMON_DB_PASSWORD');
        $password = $environmentPassword === false ? '' : $environmentPassword;
    }

    if (!ctype_digit($port)) {
        error_log('SakuMon database port configuration is invalid.');
        throw new PDOException('Port database SakuMon tidak valid.');
    }

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $database);
    $connection = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $connection;
}

function ensure_transaction_payment_method_schema(PDO $connection): void
{
    $column = $connection->query("SHOW COLUMNS FROM transactions LIKE 'payment_method'")->fetch();
    if ($column === false) {
        $connection->exec(
            "ALTER TABLE transactions
             ADD COLUMN payment_method ENUM('cash', 'bank') NOT NULL DEFAULT 'cash' AFTER amount"
        );
    }
}

function ensure_account_opening_balances_schema(PDO $connection): void
{
    $connection->exec(
        'CREATE TABLE IF NOT EXISTS account_opening_balances (
           account ENUM(\'bank\', \'cash\') NOT NULL,
           amount BIGINT UNSIGNED NOT NULL DEFAULT 0,
           updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
           PRIMARY KEY (account)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $connection->exec(
        "INSERT IGNORE INTO account_opening_balances (account, amount)
         VALUES ('bank', 0), ('cash', 0)"
    );
}

function ensure_meal_budget_rules_schema(PDO $connection): void
{
    $connection->exec(
        'CREATE TABLE IF NOT EXISTS meal_budget_rules (
           id TINYINT UNSIGNED NOT NULL,
           weekday_amount BIGINT UNSIGNED NOT NULL DEFAULT 11000,
           weekend_amount BIGINT UNSIGNED NOT NULL DEFAULT 16000,
           updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
           PRIMARY KEY (id)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $connection->exec(
        'INSERT IGNORE INTO meal_budget_rules (id, weekday_amount, weekend_amount)
         VALUES (1, 11000, 16000)'
    );
}

function ensure_meal_holidays_schema(PDO $connection): void
{
    $connection->exec(
        'CREATE TABLE IF NOT EXISTS meal_holidays (
           holiday_date DATE NOT NULL,
           created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
           PRIMARY KEY (holiday_date)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function ensure_game_schema(PDO $connection): void
{
    $connection->exec(
        'CREATE TABLE IF NOT EXISTS game_state (
           id TINYINT UNSIGNED NOT NULL,
           state_json MEDIUMTEXT NOT NULL,
           updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
           PRIMARY KEY (id)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $connection->exec(
        'CREATE TABLE IF NOT EXISTS game_character_media (
           character_id VARCHAR(100) NOT NULL,
           avatar MEDIUMTEXT NULL,
           background MEDIUMTEXT NULL,
           updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
           PRIMARY KEY (character_id)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function ensure_expense_category(
    PDO $connection,
    string $slug,
    string $name,
    string $icon,
    int $defaultLimit
): void {
    $statement = $connection->prepare(
        "INSERT IGNORE INTO categories (slug, name, type, icon, default_limit_amount)
         VALUES (?, ?, 'expense', ?, ?)"
    );
    $statement->execute([$slug, $name, $icon, $defaultLimit]);
}

function migrate_legacy_data(PDO $connection): bool
{
    $migrationKey = 'legacy_json_to_mysql_v1';
    $exists = $connection->prepare('SELECT 1 FROM app_migrations WHERE migration_key = ?');
    $exists->execute([$migrationKey]);
    if ($exists->fetchColumn()) {
        return false;
    }

    $legacyFile = __DIR__ . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'sakumon.php';
    if (!is_file($legacyFile)) {
        return false;
    }

    $lockName = 'sakumon_legacy_json_to_mysql_v1';
    $lockStatement = $connection->prepare('SELECT GET_LOCK(?, 10)');
    $lockStatement->execute([$lockName]);
    if ((int) $lockStatement->fetchColumn() !== 1) {
        throw new RuntimeException('Migrasi data lama sedang berlangsung atau tidak dapat dikunci.');
    }

    try {
        $exists->execute([$migrationKey]);
        if ($exists->fetchColumn()) {
            return false;
        }

        $contents = file_get_contents($legacyFile);
        $guard = '<?php http_response_code(404); exit; ?>' . PHP_EOL;
        if ($contents === false || strncmp($contents, $guard, strlen($guard)) !== 0) {
            throw new RuntimeException('File data lama tidak memiliki format SakuMon yang diharapkan.');
        }

        $legacy = json_decode(substr($contents, strlen($guard)), true);
        if (!is_array($legacy)
            || !isset($legacy['transactions'], $legacy['budgets'])
            || !is_array($legacy['transactions'])
            || !is_array($legacy['budgets'])) {
            throw new RuntimeException('Isi file data lama tidak valid; data asli tidak diubah.');
        }

        $categoryStatement = $connection->prepare(
            'SELECT id, type FROM categories WHERE name = ? AND is_active = 1'
        );
        $insertTransaction = $connection->prepare(
            'INSERT INTO transactions (category_id, amount, payment_method, occurred_at, description) VALUES (?, ?, ?, ?, ?)'
        );
        $upsertBudget = $connection->prepare(
            'INSERT INTO monthly_budgets (category_id, month_start, limit_amount)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE limit_amount = VALUES(limit_amount)'
        );
        $monthStart = date('Y-m-01');

        $connection->beginTransaction();
        try {
            $importedCount = 0;
            foreach ($legacy['transactions'] as $transaction) {
                if (!is_array($transaction)
                    || !isset($transaction['type'], $transaction['category'], $transaction['amount'], $transaction['date'], $transaction['time'], $transaction['description'])
                    || !in_array($transaction['type'], ['income', 'expense'], true)
                    || !is_numeric($transaction['amount'])
                    || (int) $transaction['amount'] < 1
                    || !is_string($transaction['description'])) {
                    throw new RuntimeException('Ada transaksi lama dengan data tidak valid; migrasi dibatalkan.');
                }
                $descriptionLength = preg_match_all('/./us', $transaction['description']);
                if ($descriptionLength === false || $descriptionLength > 120) {
                    throw new RuntimeException('Keterangan transaksi lama tidak valid; migrasi dibatalkan.');
                }

                $occurredAt = (string) $transaction['date'] . ' ' . (string) $transaction['time'] . ':00';
                $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $occurredAt);
                $dateErrors = DateTimeImmutable::getLastErrors();
                if ($parsedDate === false
                    || $parsedDate->format('Y-m-d H:i:s') !== $occurredAt
                    || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                    throw new RuntimeException('Tanggal transaksi lama tidak valid; migrasi dibatalkan.');
                }

                $categoryStatement->execute([(string) $transaction['category']]);
                $category = $categoryStatement->fetch();
                if (!$category || $category['type'] !== $transaction['type']) {
                    throw new RuntimeException('Kategori transaksi lama tidak ditemukan; migrasi dibatalkan.');
                }

                $insertTransaction->execute([
                    (int) $category['id'],
                    (int) $transaction['amount'],
                    'cash',
                    $occurredAt,
                    $transaction['description'],
                ]);
                $importedCount++;
            }

            $categoryIdBySlug = $connection->query(
                "SELECT slug, id FROM categories WHERE type = 'expense' AND is_active = 1"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($legacy['budgets'] as $slug => $amount) {
                if (!isset($categoryIdBySlug[$slug])
                    || !is_numeric($amount)
                    || (int) $amount < 0) {
                    throw new RuntimeException('Anggaran lama tidak valid; migrasi dibatalkan.');
                }
                $upsertBudget->execute([
                    (int) $categoryIdBySlug[$slug],
                    $monthStart,
                    (int) $amount,
                ]);
            }

            $recordMigration = $connection->prepare(
                'INSERT INTO app_migrations (migration_key, details) VALUES (?, ?)'
            );
            $recordMigration->execute([$migrationKey, $importedCount . ' transaksi diimpor dari penyimpanan lokal.']);
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        return true;
    } finally {
        $releaseLock = $connection->prepare('SELECT RELEASE_LOCK(?)');
        $releaseLock->execute([$lockName]);
    }
}

function ensure_current_month_budgets(PDO $connection): void
{
    $statement = $connection->prepare(
        "INSERT INTO monthly_budgets (category_id, month_start, limit_amount)
         SELECT
           category.id,
           ?,
           COALESCE(
             (SELECT previous.limit_amount
              FROM monthly_budgets AS previous
              WHERE previous.category_id = category.id
                AND previous.month_start < ?
              ORDER BY previous.month_start DESC
              LIMIT 1),
             category.default_limit_amount
           )
         FROM categories AS category
         WHERE category.type = 'expense' AND category.is_active = 1
         ON DUPLICATE KEY UPDATE limit_amount = monthly_budgets.limit_amount"
    );
    $monthStart = date('Y-m-01');
    $statement->execute([$monthStart, $monthStart]);
}

function load_sakumon_data(PDO $connection): array
{
    $transactionRows = $connection->query(
        "SELECT
           transaction_row.id,
           category.type,
           category.name AS category,
           transaction_row.description,
           transaction_row.amount,
           transaction_row.payment_method,
           DATE_FORMAT(transaction_row.occurred_at, '%Y-%m-%d') AS transaction_date,
           TIME_FORMAT(transaction_row.occurred_at, '%H:%i') AS transaction_time
         FROM transactions AS transaction_row
         INNER JOIN categories AS category ON category.id = transaction_row.category_id
         ORDER BY transaction_row.occurred_at DESC, transaction_row.id DESC"
    )->fetchAll();

    $transactions = [];
    foreach ($transactionRows as $row) {
        $transactions[] = [
            'id' => (string) $row['id'],
            'type' => $row['type'],
            'category' => $row['category'],
            'description' => $row['description'],
            'amount' => (int) $row['amount'],
            'payment_method' => $row['payment_method'],
            'date' => $row['transaction_date'],
            'time' => $row['transaction_time'],
        ];
    }

    $budgetRows = $connection->prepare(
        'SELECT category.slug, monthly_budget.limit_amount
         FROM monthly_budgets AS monthly_budget
         INNER JOIN categories AS category ON category.id = monthly_budget.category_id
         WHERE monthly_budget.month_start = ? AND category.type = \'expense\''
    );
    $budgetRows->execute([date('Y-m-01')]);
    $budgets = [];
    foreach ($budgetRows->fetchAll() as $row) {
        $budgets[$row['slug']] = (int) $row['limit_amount'];
    }

    $openingBalances = ['bank' => 0, 'cash' => 0];
    foreach ($connection->query(
        'SELECT account, amount FROM account_opening_balances'
    )->fetchAll() as $row) {
        $openingBalances[$row['account']] = (int) $row['amount'];
    }

    $mealTargets = $connection->query(
        'SELECT weekday_amount, weekend_amount FROM meal_budget_rules WHERE id = 1'
    )->fetch();
    if (!$mealTargets) {
        throw new RuntimeException('Aturan target harian uang makan belum tersedia.');
    }

    $monthStart = date('Y-m-01');
    $nextMonthStart = (new DateTimeImmutable($monthStart))->modify('+1 month')->format('Y-m-01');
    $mealHolidayRows = $connection->prepare(
        'SELECT DATE_FORMAT(holiday_date, \'%Y-%m-%d\') AS holiday_date
         FROM meal_holidays
         WHERE holiday_date >= ? AND holiday_date < ?
         ORDER BY holiday_date'
    );
    $mealHolidayRows->execute([$monthStart, $nextMonthStart]);
    $mealHolidays = array_column($mealHolidayRows->fetchAll(), 'holiday_date');

    return [
        'transactions' => $transactions,
        'budgets' => $budgets,
        'opening_balances' => $openingBalances,
        'meal_targets' => [
            'weekday' => (int) $mealTargets['weekday_amount'],
            'weekend' => (int) $mealTargets['weekend_amount'],
        ],
        'meal_holidays' => $mealHolidays,
    ];
}

function persist_sakumon_changes(PDO $connection, array $original, array $updated): void
{
    $originalTransactions = [];
    foreach ($original['transactions'] as $transaction) {
        $originalTransactions[(string) $transaction['id']] = $transaction;
    }
    $updatedTransactions = [];
    foreach ($updated['transactions'] as $transaction) {
        $updatedTransactions[(string) $transaction['id']] = $transaction;
    }

    $categoryQuery = $connection->prepare(
        'SELECT id FROM categories WHERE name = ? AND type = ? AND is_active = 1'
    );
    $deleteTransaction = $connection->prepare('DELETE FROM transactions WHERE id = ?');
    $insertTransaction = $connection->prepare(
        'INSERT INTO transactions (category_id, amount, payment_method, occurred_at, description) VALUES (?, ?, ?, ?, ?)'
    );
    $updateTransaction = $connection->prepare(
        'UPDATE transactions
         SET category_id = ?, amount = ?, payment_method = ?, occurred_at = ?, description = ?
         WHERE id = ?'
    );
    $upsertBudget = $connection->prepare(
        'INSERT INTO monthly_budgets (category_id, month_start, limit_amount)
         SELECT id, ?, ? FROM categories WHERE slug = ? AND type = \'expense\' AND is_active = 1
         ON DUPLICATE KEY UPDATE limit_amount = VALUES(limit_amount)'
    );
    $updateMealTargets = $connection->prepare(
        'UPDATE meal_budget_rules SET weekday_amount = ?, weekend_amount = ? WHERE id = 1'
    );
    $insertMealHoliday = $connection->prepare(
        'INSERT INTO meal_holidays (holiday_date) VALUES (?)'
    );
    $deleteMealHoliday = $connection->prepare(
        'DELETE FROM meal_holidays WHERE holiday_date = ?'
    );
    $upsertOpeningBalance = $connection->prepare(
        'INSERT INTO account_opening_balances (account, amount) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE amount = VALUES(amount)'
    );

    $connection->beginTransaction();
    try {
        foreach ($originalTransactions as $id => $transaction) {
            if (!isset($updatedTransactions[$id])) {
                $deleteTransaction->execute([$id]);
                if ($deleteTransaction->rowCount() !== 1) {
                    throw new InvalidArgumentException('Transaksi tidak ditemukan atau sudah dihapus.');
                }
            }
        }

        foreach ($updatedTransactions as $id => $transaction) {
            if (isset($originalTransactions[$id])) {
                $originalTransaction = $originalTransactions[$id];
                $fields = ['type', 'payment_method', 'category', 'description', 'amount', 'date', 'time'];
                $changed = false;
                foreach ($fields as $field) {
                    if (($transaction[$field] ?? null) !== ($originalTransaction[$field] ?? null)) {
                        $changed = true;
                        break;
                    }
                }
                if (!$changed) {
                    continue;
                }

                $categoryQuery->execute([$transaction['category'], $transaction['type']]);
                $categoryId = $categoryQuery->fetchColumn();
                if ($categoryId === false) {
                    throw new InvalidArgumentException('Kategori transaksi tidak ditemukan.');
                }

                $updateTransaction->execute([
                    (int) $categoryId,
                    (int) $transaction['amount'],
                    $transaction['payment_method'],
                    $transaction['date'] . ' ' . $transaction['time'] . ':00',
                    $transaction['description'],
                    $id,
                ]);
                if ($updateTransaction->rowCount() !== 1) {
                    throw new InvalidArgumentException('Transaksi tidak ditemukan atau perubahan tidak tersimpan.');
                }
                continue;
            }

            $categoryQuery->execute([$transaction['category'], $transaction['type']]);
            $categoryId = $categoryQuery->fetchColumn();
            if ($categoryId === false) {
                throw new InvalidArgumentException('Kategori transaksi tidak ditemukan.');
            }

            $insertTransaction->execute([
                (int) $categoryId,
                (int) $transaction['amount'],
                $transaction['payment_method'],
                $transaction['date'] . ' ' . $transaction['time'] . ':00',
                $transaction['description'],
            ]);
        }

        foreach ($updated['budgets'] as $slug => $amount) {
            if (($original['budgets'][$slug] ?? null) === $amount) {
                continue;
            }
            $upsertBudget->execute([date('Y-m-01'), (int) $amount, $slug]);
            if ($upsertBudget->rowCount() === 0) {
                throw new InvalidArgumentException('Kategori anggaran tidak ditemukan.');
            }
        }

        if (($original['meal_targets'] ?? null) !== ($updated['meal_targets'] ?? null)) {
            $updateMealTargets->execute([
                (int) $updated['meal_targets']['weekday'],
                (int) $updated['meal_targets']['weekend'],
            ]);
            if ($updateMealTargets->rowCount() !== 1) {
                throw new RuntimeException('Aturan target harian uang makan tidak dapat disimpan.');
            }
        }

        $originalMealHolidays = array_fill_keys($original['meal_holidays'] ?? [], true);
        $updatedMealHolidays = array_fill_keys($updated['meal_holidays'] ?? [], true);
        foreach ($originalMealHolidays as $holidayDate => $_) {
            if (!isset($updatedMealHolidays[$holidayDate])) {
                $deleteMealHoliday->execute([$holidayDate]);
                if ($deleteMealHoliday->rowCount() !== 1) {
                    throw new InvalidArgumentException('Tanggal hari libur tidak ditemukan atau sudah dihapus.');
                }
            }
        }
        foreach ($updatedMealHolidays as $holidayDate => $_) {
            if (!isset($originalMealHolidays[$holidayDate])) {
                $insertMealHoliday->execute([$holidayDate]);
            }
        }

        foreach (['bank', 'cash'] as $account) {
            $openingBalance = (int) ($updated['opening_balances'][$account] ?? 0);
            if (($original['opening_balances'][$account] ?? null) === $openingBalance) {
                continue;
            }
            $upsertOpeningBalance->execute([$account, $openingBalance]);
        }

        $connection->commit();
    } catch (Throwable $exception) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
        throw $exception;
    }
}

function with_data_lock(callable $change): array
{
    $connection = db_connection();
    $original = load_sakumon_data($connection);
    $updated = $original;
    $change($updated);
    persist_sakumon_changes($connection, $original, $updated);

    return load_sakumon_data($connection);
}

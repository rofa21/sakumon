CREATE TABLE IF NOT EXISTS categories (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  slug VARCHAR(40) NOT NULL,
  name VARCHAR(100) NOT NULL,
  type ENUM('income', 'expense') NOT NULL,
  icon VARCHAR(16) NOT NULL DEFAULT '',
  default_limit_amount BIGINT UNSIGNED NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_categories_slug (slug),
  UNIQUE KEY uq_categories_name_type (name, type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS transactions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  category_id INT UNSIGNED NOT NULL,
  amount BIGINT UNSIGNED NOT NULL,
  payment_method ENUM('cash', 'bank') NOT NULL DEFAULT 'cash',
  occurred_at DATETIME NOT NULL,
  description VARCHAR(120) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_transactions_occurred_at (occurred_at),
  KEY idx_transactions_category_date (category_id, occurred_at),
  CONSTRAINT fk_transactions_category
    FOREIGN KEY (category_id) REFERENCES categories (id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS account_opening_balances (
  account ENUM('bank', 'cash') NOT NULL,
  amount BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (account)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS monthly_budgets (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  category_id INT UNSIGNED NOT NULL,
  month_start DATE NOT NULL,
  limit_amount BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_monthly_budget_category_month (category_id, month_start),
  CONSTRAINT fk_monthly_budgets_category
    FOREIGN KEY (category_id) REFERENCES categories (id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meal_budget_rules (
  id TINYINT UNSIGNED NOT NULL,
  weekday_amount BIGINT UNSIGNED NOT NULL DEFAULT 11000,
  weekend_amount BIGINT UNSIGNED NOT NULL DEFAULT 16000,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meal_holidays (
  holiday_date DATE NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (holiday_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_migrations (
  migration_key VARCHAR(100) NOT NULL,
  details VARCHAR(255) NOT NULL DEFAULT '',
  applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (migration_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS game_state (
  id TINYINT UNSIGNED NOT NULL,
  state_json MEDIUMTEXT NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS game_character_media (
  character_id VARCHAR(100) NOT NULL,
  avatar MEDIUMTEXT NULL,
  background MEDIUMTEXT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (character_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO categories (slug, name, type, icon, default_limit_amount) VALUES
  ('uang-saku', 'Uang Saku', 'income', '💰', 0),
  ('makan', 'Uang Makan', 'expense', '🍜', 300000),
  ('kendaraan', 'Uang Kendaraan', 'expense', '🛵', 200000),
  ('mandi', 'Uang Sabun & Mandi', 'expense', '🧴', 100000),
  ('hutang', 'Uang Hutang / Cicilan', 'expense', '🧾', 500000),
  ('domisili', 'Uang Domisili', 'expense', '🏠', 0),
  ('nafkah', 'Uang Nafkah', 'expense', '💛', 1000000),
  ('darurat', 'Uang Darurat', 'expense', '🛡️', 0),
  ('lainnya', 'Lainnya', 'expense', '📦', 0)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  type = VALUES(type),
  icon = VALUES(icon),
  default_limit_amount = VALUES(default_limit_amount),
  is_active = 1;

INSERT INTO monthly_budgets (category_id, month_start, limit_amount)
SELECT
  id,
  CAST(DATE_FORMAT(CURRENT_DATE, '%Y-%m-01') AS DATE),
  default_limit_amount
FROM categories
WHERE type = 'expense' AND is_active = 1
ON DUPLICATE KEY UPDATE
  limit_amount = monthly_budgets.limit_amount;

INSERT IGNORE INTO meal_budget_rules (id, weekday_amount, weekend_amount)
VALUES (1, 11000, 16000);

INSERT IGNORE INTO account_opening_balances (account, amount)
VALUES ('bank', 0), ('cash', 0);

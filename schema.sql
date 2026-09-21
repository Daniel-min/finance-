CREATE TABLE IF NOT EXISTS reports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    account_number VARCHAR(64) NOT NULL,
    report_date DATE NOT NULL,
    period_from DATE NULL,
    period_to DATE NULL,
    total_value DECIMAL(16,2) NULL,
    total_profit DECIMAL(16,2) NULL,
    total_profit_pct DECIMAL(8,2) NULL,
    original_filename VARCHAR(255) NOT NULL,
    uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_account_date (account_number, report_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS category_totals (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_id INT NOT NULL,
    category VARCHAR(64) NULL,
    total_value DECIMAL(16,2) NULL,
    total_profit DECIMAL(16,2) NULL,
    total_profit_pct DECIMAL(8,2) NULL,
    raw_text TEXT NULL,
    FOREIGN KEY (report_id) REFERENCES reports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS holdings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_id INT NOT NULL,
    category VARCHAR(64) NULL,
    name VARCHAR(255) NOT NULL,
    quantity DECIMAL(16,4) NULL,
    current_value DECIMAL(16,2) NULL,
    value_change_abs DECIMAL(16,2) NULL,
    value_change_pct DECIMAL(8,2) NULL,
    profit DECIMAL(16,2) NULL,
    profit_pct DECIMAL(8,2) NULL,
    current_price DECIMAL(16,4) NULL,
    avg_price DECIMAL(16,4) NULL,
    share_pct DECIMAL(8,2) NULL,
    industry VARCHAR(128) NULL,
    country VARCHAR(64) NULL,
    confidence ENUM('high','low') NOT NULL DEFAULT 'high',
    raw_text TEXT NULL,
    FOREIGN KEY (report_id) REFERENCES reports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dividends (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_id INT NOT NULL,
    kind ENUM('dividend','coupon') NOT NULL DEFAULT 'dividend',
    asset_name VARCHAR(255) NOT NULL,
    amount_rub DECIMAL(16,2) NULL,
    amount_usd DECIMAL(16,2) NULL,
    amount_eur DECIMAL(16,2) NULL,
    payment_date DATE NOT NULL,
    FOREIGN KEY (report_id) REFERENCES reports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fees (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_id INT NOT NULL,
    brokerage_fee DECIMAL(16,2) NULL,
    exchange_fee DECIMAL(16,2) NULL,
    margin_fee DECIMAL(16,2) NULL,
    other_fee DECIMAL(16,2) NULL,
    taxes DECIMAL(16,2) NULL,
    total DECIMAL(16,2) NULL,
    FOREIGN KEY (report_id) REFERENCES reports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS cash_flows (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_id INT NOT NULL,
    deposit DECIMAL(16,2) NULL,
    withdrawal DECIMAL(16,2) NULL,
    bank_payout DECIMAL(16,2) NULL,
    total DECIMAL(16,2) NULL,
    FOREIGN KEY (report_id) REFERENCES reports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Капитал вне брокерского портфеля (наличные/счета, недвижимость, вложения) — вкладка «Капитал».
-- Также создаётся автоматически при первом заходе на capital.php / capital_save.php, если таблицы ещё нет.
CREATE TABLE IF NOT EXISTS capital_snapshots (
    id INT AUTO_INCREMENT PRIMARY KEY,
    snapshot_date DATE NOT NULL,
    usd_rate DECIMAL(10,4) NULL,
    financial_json TEXT NOT NULL,
    property_json TEXT NOT NULL,
    investments_json TEXT NOT NULL,
    total_rub DECIMAL(16,2) NOT NULL,
    total_usd DECIMAL(16,2) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_date (snapshot_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Помесячные доходы/расходы — вкладка «Доходы/Расходы».
-- Также создаётся автоматически при первом заходе на flows.php, если таблицы ещё нет.
CREATE TABLE IF NOT EXISTS monthly_flows (
    id INT AUTO_INCREMENT PRIMARY KEY,
    flow_month DATE NOT NULL,
    income DECIMAL(16,2) NULL,
    expense DECIMAL(16,2) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_month (flow_month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

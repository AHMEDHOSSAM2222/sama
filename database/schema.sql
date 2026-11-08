-- Sama HR — MySQL / MariaDB schema
-- Import with:  mysql -u root -p sama_hr < database/schema.sql
-- (or run `php database/install.php`, which also creates the admin user)

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS settings (
  `key`   VARCHAR(64) NOT NULL PRIMARY KEY,
  `value` TEXT        NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS departments (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(120) NOT NULL UNIQUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shifts (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(80)  NOT NULL,
  start_time    TIME         NOT NULL,
  end_time      TIME         NOT NULL,           -- may be earlier than start_time (overnight shift)
  grace_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 15,
  weekend_days  VARCHAR(20)  NOT NULL DEFAULT '5,6', -- 0=Sunday … 6=Saturday
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employees (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code             VARCHAR(30)  NOT NULL UNIQUE,
  first_name       VARCHAR(80)  NOT NULL,
  last_name        VARCHAR(80)  NOT NULL DEFAULT '',
  email            VARCHAR(160) NULL,
  phone            VARCHAR(40)  NULL,
  national_id      VARCHAR(40)  NULL,
  job_title        VARCHAR(120) NULL,
  department_id    INT UNSIGNED NULL,
  shift_id         INT UNSIGNED NULL,
  hire_date        DATE NULL,
  base_salary      DECIMAL(12,2) NOT NULL DEFAULT 0,
  allowances       DECIMAL(12,2) NOT NULL DEFAULT 0,
  device_pin       VARCHAR(24)  NULL UNIQUE,        -- user ID on the fingerprint terminals
  card_number      VARCHAR(40)  NULL,
  webauthn_user_id VARCHAR(64)  NULL UNIQUE,        -- random WebAuthn user handle (base64url)
  status           ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_emp_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_shift      FOREIGN KEY (shift_id)      REFERENCES shifts(id)      ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(60)  NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role          ENUM('admin','hr','employee') NOT NULL DEFAULT 'employee',
  employee_id   INT UNSIGNED NULL UNIQUE,
  active        TINYINT(1) NOT NULL DEFAULT 1,
  last_login_at DATETIME NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_user_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip           VARCHAR(45) NOT NULL,
  username     VARCHAR(60) NOT NULL,
  attempted_at DATETIME    NOT NULL,
  KEY ix_login_attempts (ip, username, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fingerprints registered through the browser (WebAuthn / passkeys):
-- Touch ID, Windows Hello, Android fingerprint, USB fingerprint keys …
CREATE TABLE IF NOT EXISTS webauthn_credentials (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  credential_id VARCHAR(512) NOT NULL,
  employee_id   INT UNSIGNED NOT NULL,
  public_key    TEXT         NOT NULL,              -- PEM
  sign_count    INT UNSIGNED NOT NULL DEFAULT 0,
  transports    VARCHAR(120) NULL,
  label         VARCHAR(120) NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at  DATETIME NULL,
  UNIQUE KEY ux_webauthn_cred (credential_id(255)),
  CONSTRAINT fk_cred_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fingerprint terminals (ZKTeco and compatible devices using the ADMS / iclock push protocol)
CREATE TABLE IF NOT EXISTS devices (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  serial_number VARCHAR(64)  NOT NULL UNIQUE,
  name          VARCHAR(120) NOT NULL,
  location      VARCHAR(120) NULL,
  approved      TINYINT(1)   NOT NULL DEFAULT 0,
  last_seen_at  DATETIME NULL,
  last_ip       VARCHAR(45)  NULL,
  push_version  VARCHAR(20)  NULL,
  firmware      VARCHAR(80)  NULL,
  user_count    INT NULL,
  fp_count      INT NULL,
  log_count     INT NULL,
  attlog_stamp  VARCHAR(30)  NULL,
  operlog_stamp VARCHAR(30)  NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_commands (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id    INT UNSIGNED NOT NULL,
  command      MEDIUMTEXT   NOT NULL,
  status       ENUM('pending','sent','done','failed') NOT NULL DEFAULT 'pending',
  return_code  VARCHAR(20)  NULL,
  created_at   DATETIME     NOT NULL,
  sent_at      DATETIME NULL,
  completed_at DATETIME NULL,
  KEY ix_cmd_device_status (device_id, status),
  CONSTRAINT fk_cmd_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fingerprint templates uploaded by terminals, kept so they can be copied to other terminals.
CREATE TABLE IF NOT EXISTS fingerprint_templates (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id      INT UNSIGNED NOT NULL,
  finger_index     TINYINT UNSIGNED NOT NULL,
  kind             ENUM('FP','BIODATA') NOT NULL DEFAULT 'FP',
  template         MEDIUMTEXT NOT NULL,
  size             INT NULL,
  valid            TINYINT NOT NULL DEFAULT 1,
  meta             VARCHAR(255) NULL,               -- extra BIODATA fields (JSON)
  source_device_id INT UNSIGNED NULL,
  updated_at       DATETIME NOT NULL,
  UNIQUE KEY ux_fp (employee_id, finger_index, kind),
  CONSTRAINT fk_fp_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_fp_device   FOREIGN KEY (source_device_id) REFERENCES devices(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every punch from every source. Times are local wall-clock time in the company time zone.
CREATE TABLE IF NOT EXISTS attendance_logs (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NULL,                    -- NULL until a device PIN is matched to an employee
  device_pin  VARCHAR(24)  NULL,
  punch_time  DATETIME     NOT NULL,
  punch_type  ENUM('auto','in','out','break_out','break_in','ot_in','ot_out') NOT NULL DEFAULT 'auto',
  source      ENUM('device','webauthn','kiosk','manual') NOT NULL,
  verify_mode VARCHAR(20)  NULL,
  device_id   INT UNSIGNED NULL,
  note        VARCHAR(255) NULL,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY ux_device_punch (device_id, device_pin, punch_time),
  KEY ix_att_employee_time (employee_id, punch_time),
  KEY ix_att_time (punch_time),
  KEY ix_att_pin (device_pin),
  CONSTRAINT fk_att_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_att_device   FOREIGN KEY (device_id)   REFERENCES devices(id)   ON DELETE SET NULL,
  CONSTRAINT fk_att_user     FOREIGN KEY (created_by)  REFERENCES users(id)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS holidays (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  holiday_date DATE NOT NULL UNIQUE,
  name         VARCHAR(120) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_types (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(80) NOT NULL UNIQUE,
  days_per_year DECIMAL(5,1) NULL,                  -- NULL = unlimited
  paid          TINYINT(1) NOT NULL DEFAULT 1,
  color         VARCHAR(7) NOT NULL DEFAULT '#2563eb'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_requests (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id   INT UNSIGNED NOT NULL,
  leave_type_id INT UNSIGNED NOT NULL,
  start_date    DATE NOT NULL,
  end_date      DATE NOT NULL,
  days          DECIMAL(5,1) NOT NULL,
  reason        VARCHAR(500) NULL,
  status        ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  reviewed_by   INT UNSIGNED NULL,
  reviewed_at   DATETIME NULL,
  review_note   VARCHAR(255) NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_leave_emp (employee_id, start_date),
  CONSTRAINT fk_leave_employee FOREIGN KEY (employee_id)   REFERENCES employees(id)   ON DELETE CASCADE,
  CONSTRAINT fk_leave_type     FOREIGN KEY (leave_type_id) REFERENCES leave_types(id) ON DELETE RESTRICT,
  CONSTRAINT fk_leave_reviewer FOREIGN KEY (reviewed_by)   REFERENCES users(id)       ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll_runs (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  period       CHAR(7) NOT NULL UNIQUE,             -- YYYY-MM
  status       ENUM('draft','finalized') NOT NULL DEFAULT 'draft',
  created_by   INT UNSIGNED NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finalized_at DATETIME NULL,
  CONSTRAINT fk_run_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payslips (
  id                     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  run_id                 INT UNSIGNED NOT NULL,
  employee_id            INT UNSIGNED NOT NULL,
  base_salary            DECIMAL(12,2) NOT NULL DEFAULT 0,
  earned_base            DECIMAL(12,2) NOT NULL DEFAULT 0,
  allowances             DECIMAL(12,2) NOT NULL DEFAULT 0,
  working_days           SMALLINT NOT NULL DEFAULT 0,
  present_days           SMALLINT NOT NULL DEFAULT 0,
  absent_days            SMALLINT NOT NULL DEFAULT 0,
  paid_leave_days        DECIMAL(5,1) NOT NULL DEFAULT 0,
  unpaid_leave_days      DECIMAL(5,1) NOT NULL DEFAULT 0,
  late_minutes           INT NOT NULL DEFAULT 0,
  early_leave_minutes    INT NOT NULL DEFAULT 0,
  overtime_minutes       INT NOT NULL DEFAULT 0,
  overtime_pay           DECIMAL(12,2) NOT NULL DEFAULT 0,
  absence_deduction      DECIMAL(12,2) NOT NULL DEFAULT 0,
  late_deduction         DECIMAL(12,2) NOT NULL DEFAULT 0,
  unpaid_leave_deduction DECIMAL(12,2) NOT NULL DEFAULT 0,
  bonus                  DECIMAL(12,2) NOT NULL DEFAULT 0,
  other_deductions       DECIMAL(12,2) NOT NULL DEFAULT 0,
  gross_pay              DECIMAL(12,2) NOT NULL DEFAULT 0,
  total_deductions       DECIMAL(12,2) NOT NULL DEFAULT 0,
  net_pay                DECIMAL(12,2) NOT NULL DEFAULT 0,
  note                   VARCHAR(255) NULL,
  UNIQUE KEY ux_payslip (run_id, employee_id),
  CONSTRAINT fk_slip_run      FOREIGN KEY (run_id)      REFERENCES payroll_runs(id) ON DELETE CASCADE,
  CONSTRAINT fk_slip_employee FOREIGN KEY (employee_id) REFERENCES employees(id)    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- Sama HR — MySQL / MariaDB schema
-- Import with:  mysql -u root -p sama_hr < database/schema.sql
-- (or run `php database/install.php`, which also creates the admin user)

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS settings (
  `key`   VARCHAR(64) NOT NULL PRIMARY KEY,
  `value` TEXT        NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Client companies and banks (e.g. a bank with many branches). Each has its own employees.
CREATE TABLE IF NOT EXISTS companies (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name         VARCHAR(120) NOT NULL UNIQUE,
  kind         ENUM('bank','company') NOT NULL DEFAULT 'company',
  contact_name VARCHAR(120) NULL,
  phone        VARCHAR(40)  NULL,
  address      VARCHAR(255) NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS branches (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NULL,                     -- the bank / company the branch belongs to (empty = our own office)
  name       VARCHAR(120) NOT NULL,
  address    VARCHAR(255) NULL,
  phone      VARCHAR(40)  NULL,
  manager_id INT UNSIGNED NULL,                     -- branch manager: sees the attendance of everyone in the branch
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_branch_name (company_id, name),
  CONSTRAINT fk_branch_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
  CONSTRAINT fk_branch_manager FOREIGN KEY (manager_id) REFERENCES employees(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Teams inside a bank or company (e.g. CIB "Active"), each with its own team leader. Empty company = our own team.
CREATE TABLE IF NOT EXISTS teams (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id     INT UNSIGNED NULL,
  parent_id      INT UNSIGNED NULL,                 -- a team inside another team of the same company (one level)
  name           VARCHAR(120) NOT NULL,
  team_leader_id INT UNSIGNED NULL,                 -- first approver of the team's requests; sees the team under My team
  head_id        INT UNSIGNED NULL,                 -- head of collection: approves after the team leader, before HR; sees the team too
  schedule       VARCHAR(400) NULL,                 -- the team's own weekly hours, e.g. {"0":["09:00","17:00"],"5":["10:00","16:00"]} (0 = Sunday); empty = each member's shift
  schedule_grace SMALLINT UNSIGNED NULL,            -- minutes late allowed with those hours (empty = the member's shift)
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_team_name (company_id, name),
  CONSTRAINT fk_team_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
  CONSTRAINT fk_team_parent FOREIGN KEY (parent_id) REFERENCES teams(id) ON DELETE SET NULL,
  CONSTRAINT fk_team_leader FOREIGN KEY (team_leader_id) REFERENCES employees(id) ON DELETE SET NULL,
  CONSTRAINT fk_team_head FOREIGN KEY (head_id) REFERENCES employees(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS departments (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(120) NOT NULL UNIQUE,
  team_leader_id INT UNSIGNED NULL,                 -- team leader of everyone in the department (unless set on the employee)
  manager_id INT UNSIGNED NULL,                     -- administrative manager (approves requests)
  is_collection TINYINT(1) NOT NULL DEFAULT 0,      -- the Collection department: its staff work in teams (HR is told who has none)
  login_role VARCHAR(10) NULL,                      -- the role its staff's logins get: employee | finance | hr (empty = chosen per user)
  login_permissions VARCHAR(255) NULL,              -- and the pages they open (comma list, as users.permissions)
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_dept_team_leader FOREIGN KEY (team_leader_id) REFERENCES employees(id) ON DELETE SET NULL,
  CONSTRAINT fk_dept_manager FOREIGN KEY (manager_id) REFERENCES employees(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shifts (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(80)  NOT NULL,
  start_time    TIME         NOT NULL,
  end_time      TIME         NOT NULL,           -- may be earlier than start_time (overnight shift)
  grace_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 15,
  weekend_days  VARCHAR(20)  NOT NULL DEFAULT '5,6', -- 0=Sunday … 6=Saturday
  late_rules    VARCHAR(500) NULL,               -- lateness in days of pay: [[minutes after the start, days], …, [null, days]]; NULL = the usual table (AttendancePolicy)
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
  birth_date       DATE NULL,                       -- NULL = from the national ID (birth_date() in helpers.php)
  reference_number VARCHAR(60)  NULL,               -- the employee's reference number (e.g. insurance or file number)
  address          VARCHAR(255) NULL,
  job_title        VARCHAR(120) NULL,
  department_id    INT UNSIGNED NULL,
  company_id       INT UNSIGNED NULL,
  team_id          INT UNSIGNED NULL,               -- team inside the company / bank
  branch_id        INT UNSIGNED NULL,
  shift_id         INT UNSIGNED NULL,
  team_leader_id   INT UNSIGNED NULL,               -- first approver of the employee's requests (else the team's, else the department's)
  hire_date        DATE NULL,
  base_salary      DECIMAL(12,2) NOT NULL DEFAULT 0,
  allowances       DECIMAL(12,2) NOT NULL DEFAULT 0,
  device_pin       VARCHAR(24)  NULL UNIQUE,        -- user ID on the fingerprint terminals
  card_number      VARCHAR(40)  NULL,
  webauthn_user_id VARCHAR(64)  NULL UNIQUE,        -- random WebAuthn user handle (base64url)
  status           ENUM('active','inactive') NOT NULL DEFAULT 'active',   -- inactive = left the company
  left_on          DATE NULL,                       -- last day at work (inactive employees); attendance and pay stop after it
  left_reason      VARCHAR(20) NULL,                -- resigned | terminated | contract_ended | other
  left_note        VARCHAR(255) NULL,
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_emp_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_company    FOREIGN KEY (company_id)    REFERENCES companies(id)   ON DELETE SET NULL,
  CONSTRAINT fk_emp_team       FOREIGN KEY (team_id)       REFERENCES teams(id)       ON DELETE SET NULL,
  CONSTRAINT fk_emp_branch     FOREIGN KEY (branch_id)     REFERENCES branches(id)    ON DELETE SET NULL,
  CONSTRAINT fk_emp_shift      FOREIGN KEY (shift_id)      REFERENCES shifts(id)      ON DELETE SET NULL,
  CONSTRAINT fk_emp_team_leader FOREIGN KEY (team_leader_id) REFERENCES employees(id)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(60)  NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role          ENUM('admin','hr','finance','employee','ceo') NOT NULL DEFAULT 'employee', -- ceo: the CEO (also the ceo_id setting)
  permissions   VARCHAR(500) NULL,                  -- pages the user may open, comma separated (NULL = the role's defaults; admin opens everything)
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

-- Fingerprint terminals (ZKTeco and compatible). mode 'push': the terminal sends punches over HTTP (ADMS / iclock);
-- mode 'pull': the server connects to the terminal's IP (port 4370, standalone SDK protocol) and downloads them.
CREATE TABLE IF NOT EXISTS devices (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  serial_number VARCHAR(64)  NOT NULL UNIQUE,
  name          VARCHAR(120) NOT NULL,
  location      VARCHAR(120) NULL,
  branch_id     INT UNSIGNED NULL,
  mode          ENUM('push','pull') NOT NULL DEFAULT 'push',
  ip_address    VARCHAR(255) NULL,
  port          INT UNSIGNED NULL,
  comm_key      INT UNSIGNED NULL,
  transport     ENUM('auto','tcp','udp') NOT NULL DEFAULT 'auto',
  attendance_only TINYINT(1) NOT NULL DEFAULT 0,
  last_pull_at  DATETIME NULL,
  last_error    VARCHAR(255) NULL,
  approved      TINYINT(1)   NOT NULL DEFAULT 0,
  last_seen_at  DATETIME NULL,
  last_contact_at DATETIME NULL,                   -- IP terminals: when it last answered (even if the download then stopped)
  live_at       DATETIME NULL,                     -- IP terminals: when punches were last being received as they happen
  live_info     VARCHAR(255) NULL,                 -- the last one as the terminal sent it (for support)
  last_ip       VARCHAR(45)  NULL,
  push_version  VARCHAR(20)  NULL,
  firmware      VARCHAR(80)  NULL,
  user_count    INT NULL,
  fp_count      INT NULL,
  log_count     INT NULL,
  att_next      INT UNSIGNED NULL,                 -- IP terminals: punches read so far (the next download starts after them)
  att_mark      VARCHAR(80)  NULL,                 -- the last of them as read (hex), to see that the log was not cleared since
  att_gap_from  INT UNSIGNED NULL,                 -- older punches still to read: the latest are read first when there are many
  att_gap_to    INT UNSIGNED NULL,
  att_since     DATE NULL,                         -- punches before this day stay on the terminal unless asked for
  attlog_stamp  VARCHAR(30)  NULL,
  operlog_stamp VARCHAR(30)  NULL,
  users_read_at DATETIME NULL,                     -- when the list of people on the terminal was last read (IP terminals)
  users_try_at  DATETIME NULL,                     -- when it was last asked for
  diagnosis     TEXT NULL,                         -- what the terminal says about its memory (for support)
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_device_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The people stored on each terminal (user ID / PIN and the name typed there), read from IP terminals after each
-- download and from what push terminals upload. Used to link terminal numbers to employees.
CREATE TABLE IF NOT EXISTS device_users (
  device_id  INT UNSIGNED NOT NULL,
  pin        VARCHAR(24)  NOT NULL,
  name       VARCHAR(40)  NULL,
  privilege  TINYINT UNSIGNED NOT NULL DEFAULT 0,  -- > 0: an administrator of the terminal
  updated_at DATETIME     NOT NULL,
  PRIMARY KEY (device_id, pin),
  KEY ix_du_pin (pin),
  CONSTRAINT fk_du_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Terminal numbers HR linked (or unlinked) by hand. The automatic link by employee code never changes these.
CREATE TABLE IF NOT EXISTS pin_choices (
  pin         VARCHAR(24)  NOT NULL PRIMARY KEY,
  employee_id INT UNSIGNED NULL,                    -- NULL: nobody
  chosen_at   DATETIME     NOT NULL,
  CONSTRAINT fk_pc_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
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
  source      ENUM('device','webauthn','kiosk','manual','import') NOT NULL,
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
  first_year_days DECIMAL(5,1) NULL,                -- days in the first year of service, NULL = the same (annual 8 + casual 7 = 15, later 14 + 7 = 21)
  senior_days DECIMAL(5,1) NULL,                    -- days after long service or over an age (settings leave_senior_years / leave_senior_age), NULL = the same (annual 23 + casual 7 = 30)
  counts_from_id INT UNSIGNED NULL,                 -- part of that type's total balance (casual 7 + annual 14 = 21)
  paid          TINYINT(1) NOT NULL DEFAULT 1,
  waiting_months TINYINT UNSIGNED NOT NULL DEFAULT 0, -- months of service before this leave can be used
  requires_attachment TINYINT(1) NOT NULL DEFAULT 0,  -- e.g. sick leave needs a photo of the medical report
  color         VARCHAR(7) NOT NULL DEFAULT '#2563eb'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_requests (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id   INT UNSIGNED NOT NULL,
  leave_type_id INT UNSIGNED NOT NULL,
  start_date    DATE NOT NULL,
  end_date      DATE NOT NULL,
  days          DECIMAL(5,1) NOT NULL,
  days_by_year  TEXT NULL, -- snapshot for requests spanning two leave years: first day of the leave year => days
  reason        VARCHAR(500) NULL,
  attachment    VARCHAR(80)  NULL,                  -- stored file name in storage/leave-attachments/{employee}
  attachment_name VARCHAR(255) NULL,
  attachment_mime VARCHAR(60)  NULL,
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
  status       ENUM('draft','submitted','finalized') NOT NULL DEFAULT 'draft', -- submitted = waiting for Finance
  created_by   INT UNSIGNED NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  submitted_by INT UNSIGNED NULL,
  submitted_at DATETIME NULL,
  approved_by  INT UNSIGNED NULL,                   -- Finance user who approved it
  finance_note VARCHAR(500) NULL,                   -- Finance's note when approving or returning it
  finalized_at DATETIME NULL,
  CONSTRAINT fk_run_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_run_submitter FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_run_approver FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payslips (
  id                     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  run_id                 INT UNSIGNED NOT NULL,
  employee_id            INT UNSIGNED NOT NULL,
  base_salary            DECIMAL(12,2) NOT NULL DEFAULT 0,
  daily_rate             DECIMAL(12,4) NOT NULL DEFAULT 0,  -- a day's pay: (salary + allowances) ÷ day divisor, so deductions can be shown in days
  earned_base            DECIMAL(12,2) NOT NULL DEFAULT 0,
  allowances             DECIMAL(12,2) NOT NULL DEFAULT 0,
  working_days           SMALLINT NOT NULL DEFAULT 0,
  present_days           SMALLINT NOT NULL DEFAULT 0,
  absent_days            DECIMAL(5,1) NOT NULL DEFAULT 0,
  paid_leave_days        DECIMAL(5,1) NOT NULL DEFAULT 0,
  unpaid_leave_days      DECIMAL(5,1) NOT NULL DEFAULT 0,
  late_minutes           INT NOT NULL DEFAULT 0,
  early_leave_minutes    INT NOT NULL DEFAULT 0,
  overtime_minutes       INT NOT NULL DEFAULT 0,             -- overtime counted in hours: after the shift and on days off
  overtime_days          DECIMAL(5,1) NOT NULL DEFAULT 0,    -- overtime counted in days: days off and holidays worked
  overtime_pay           DECIMAL(12,2) NOT NULL DEFAULT 0,
  absence_deduction      DECIMAL(12,2) NOT NULL DEFAULT 0,
  late_deduction         DECIMAL(12,2) NOT NULL DEFAULT 0,   -- lateness, early leave, missing punches and violations
  cuts                   VARCHAR(255) NULL,                  -- days of pay behind the deductions, by reason: {"absent":4.25,"late":0.5}
  unpaid_leave_deduction DECIMAL(12,2) NOT NULL DEFAULT 0,
  bonus                  DECIMAL(12,2) NOT NULL DEFAULT 0,
  other_deductions       DECIMAL(12,2) NOT NULL DEFAULT 0,
  gross_pay              DECIMAL(12,2) NOT NULL DEFAULT 0,
  total_deductions       DECIMAL(12,2) NOT NULL DEFAULT 0,
  net_pay                DECIMAL(12,2) NOT NULL DEFAULT 0,
  branch_id              INT UNSIGNED NULL,          -- the branch when the month was closed (a draft follows the employee's branch)
  branch_name            VARCHAR(150) NULL,          -- its name then, for a branch deleted since
  note                   VARCHAR(255) NULL,
  emailed_at             DATETIME NULL,              -- the employee was told (bell / email) that it is ready
  UNIQUE KEY ux_payslip (run_id, employee_id),
  CONSTRAINT fk_slip_run      FOREIGN KEY (run_id)      REFERENCES payroll_runs(id) ON DELETE CASCADE,
  CONSTRAINT fk_slip_employee FOREIGN KEY (employee_id) REFERENCES employees(id)    ON DELETE RESTRICT,
  CONSTRAINT fk_slip_branch   FOREIGN KEY (branch_id)   REFERENCES branches(id)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Departments that work normally on a public holiday (the holiday does not apply to them).
CREATE TABLE IF NOT EXISTS holiday_departments (
  holiday_id    INT UNSIGNED NOT NULL,
  department_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (holiday_id, department_id),
  CONSTRAINT fk_hd_holiday    FOREIGN KEY (holiday_id)    REFERENCES holidays(id)    ON DELETE CASCADE,
  CONSTRAINT fk_hd_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Teams that work normally on a public holiday (e.g. a bank team that comes in); a team covers the teams inside it.
CREATE TABLE IF NOT EXISTS holiday_teams (
  holiday_id INT UNSIGNED NOT NULL,
  team_id    INT UNSIGNED NOT NULL,
  PRIMARY KEY (holiday_id, team_id),
  CONSTRAINT fk_ht_holiday FOREIGN KEY (holiday_id) REFERENCES holidays(id) ON DELETE CASCADE,
  CONSTRAINT fk_ht_team    FOREIGN KEY (team_id)    REFERENCES teams(id)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A team's hours on one date instead of its usual week (special days): comes in on a Friday, or is off one day.
-- No times = day off. The team's members (and the teams inside it) follow it.
CREATE TABLE IF NOT EXISTS team_days (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  team_id    INT UNSIGNED NOT NULL,
  work_date  DATE NOT NULL,
  start_time TIME NULL,
  end_time   TIME NULL,
  extra      TINYINT(1) NOT NULL DEFAULT 1,       -- the time beyond the team's usual hours is overtime; 0 = an ordinary working day
  note       VARCHAR(160) NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_team_day (team_id, work_date),
  KEY idx_team_day_date (work_date),
  CONSTRAINT fk_td_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
  CONSTRAINT fk_td_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Short permissions (إذن): leave early, come late or go out during the day, on a date between two times.
CREATE TABLE IF NOT EXISTS permission_requests (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id     INT UNSIGNED NOT NULL,
  permission_date DATE NOT NULL,
  from_time       TIME NOT NULL,
  to_time         TIME NOT NULL,
  minutes         SMALLINT UNSIGNED NOT NULL,
  kind            ENUM('late_arrival','early_leave','during_day') NOT NULL DEFAULT 'during_day',
  reason          VARCHAR(500) NULL,
  status          ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  created_by      INT UNSIGNED NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_perm_emp (employee_id, permission_date),
  CONSTRAINT fk_perm_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_perm_user     FOREIGN KEY (created_by)  REFERENCES users(id)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Missions (مأمورية): work outside the office, whole days or between two times.
CREATE TABLE IF NOT EXISTS missions (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  start_date  DATE NOT NULL,
  end_date    DATE NOT NULL,
  from_time   TIME NULL,                            -- NULL = whole day(s)
  to_time     TIME NULL,
  destination VARCHAR(160) NOT NULL,
  purpose     VARCHAR(500) NULL,
  attachment      VARCHAR(80)  NULL,                -- photo / PDF of the mission, stored in storage/mission-attachments/{employee}
  attachment_name VARCHAR(255) NULL,
  attachment_mime VARCHAR(60)  NULL,
  status      ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_mission_emp (employee_id, start_date),
  CONSTRAINT fk_mission_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_mission_user     FOREIGN KEY (created_by)  REFERENCES users(id)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Approval chain of every leave / permission / mission: team leader → administrative manager → HR.
CREATE TABLE IF NOT EXISTS approval_steps (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  request_type ENUM('leave','permission','mission') NOT NULL,
  request_id   INT UNSIGNED NOT NULL,
  employee_id  INT UNSIGNED NOT NULL,               -- who made the request
  step_order   TINYINT UNSIGNED NOT NULL,
  role         ENUM('team_leader','head','manager','hr','ceo') NOT NULL,
  approver_id  INT UNSIGNED NULL,                   -- employee who must approve (team leader / head of collection / manager)
  status       ENUM('waiting','pending','approved','rejected','skipped') NOT NULL DEFAULT 'waiting',
  acted_by     INT UNSIGNED NULL,
  acted_at     DATETIME NULL,
  note         VARCHAR(255) NULL,
  KEY ix_steps_request (request_type, request_id),
  KEY ix_steps_pending (status, role, approver_id),
  CONSTRAINT fk_step_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_step_approver FOREIGN KEY (approver_id) REFERENCES employees(id) ON DELETE SET NULL,
  CONSTRAINT fk_step_user     FOREIGN KEY (acted_by)    REFERENCES users(id)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Employee papers (PDF / images). Files live in storage/documents, outside the web root.
CREATE TABLE IF NOT EXISTS employee_documents (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id   INT UNSIGNED NOT NULL,
  title         VARCHAR(160) NOT NULL,
  category      VARCHAR(80)  NULL,
  original_name VARCHAR(255) NOT NULL,
  stored_name   VARCHAR(80)  NOT NULL UNIQUE,
  mime          VARCHAR(60)  NOT NULL,
  size          INT UNSIGNED NOT NULL,
  expires_on    DATE NULL,
  uploaded_by   INT UNSIGNED NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_doc_emp (employee_id),
  CONSTRAINT fk_doc_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_doc_user     FOREIGN KEY (uploaded_by) REFERENCES users(id)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Outgoing email notifications (sent after the page response, or by scripts/send-emails.php).
CREATE TABLE IF NOT EXISTS email_queue (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  to_email        VARCHAR(190) NOT NULL,
  to_name         VARCHAR(160) NULL,
  subject         VARCHAR(255) NOT NULL,
  body_html       MEDIUMTEXT NOT NULL,
  body_text       MEDIUMTEXT NOT NULL,
  attachments     TEXT NULL,                         -- JSON [{path (under storage), name, type}]
  kind            VARCHAR(20) NULL,                  -- the email's type (EmailTypes::TYPES): payslip, absent, late…
  status          ENUM('pending','sending','sent','failed','held','discarded') NOT NULL DEFAULT 'pending', -- held = waits for HR's approval
  send_after      DATETIME NULL,                     -- waits for its type's time of day
  decided_by      INT UNSIGNED NULL,                 -- who sent or dropped a held email
  decided_at      DATETIME NULL,
  attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_error      VARCHAR(500) NULL,
  created_at      DATETIME NOT NULL,
  last_attempt_at DATETIME NULL,
  sent_at         DATETIME NULL,
  KEY ix_mail_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- In-app notifications (the bell): a request waiting for someone's approval, or a decision for the employee.
CREATE TABLE IF NOT EXISTS notifications (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id      INT UNSIGNED NOT NULL,
  kind         VARCHAR(40)  NOT NULL,               -- approval_needed | request_decided
  request_type ENUM('leave','permission','mission') NULL,
  request_id   INT UNSIGNED NULL,
  data         TEXT NOT NULL,                       -- JSON; the text is built in the reader's language
  url          VARCHAR(255) NOT NULL,
  read_at      DATETIME NULL,
  created_at   DATETIME NOT NULL,
  KEY ix_notif_user (user_id, read_at, id),
  CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- Messages HR writes to employees: shown under "My messages" and the bell, and emailed when email is on.
CREATE TABLE IF NOT EXISTS hr_messages (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  subject         VARCHAR(200) NOT NULL,
  body            TEXT NOT NULL,
  audience        VARCHAR(255) NOT NULL,               -- who it went to, as shown in the list ("Department: Finance")
  attachment_path VARCHAR(255) NULL,                   -- under storage/messages
  attachment_name VARCHAR(190) NULL,
  attachment_type VARCHAR(100) NULL,
  recipients      INT UNSIGNED NOT NULL DEFAULT 0,
  emailed         INT UNSIGNED NOT NULL DEFAULT 0,     -- recipients with an email address
  created_by      INT UNSIGNED NULL,
  created_at      DATETIME NOT NULL,
  KEY ix_msg_created (created_at),
  CONSTRAINT fk_msg_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hr_message_recipients (
  message_id  INT UNSIGNED NOT NULL,
  employee_id INT UNSIGNED NOT NULL,
  email       VARCHAR(190) NULL,                       -- the address it was emailed to (empty: shown in the system only)
  read_at     DATETIME NULL,
  PRIMARY KEY (message_id, employee_id),
  KEY ix_recipient_employee (employee_id, message_id),
  CONSTRAINT fk_mr_message  FOREIGN KEY (message_id)  REFERENCES hr_messages(id) ON DELETE CASCADE,
  CONSTRAINT fk_mr_employee FOREIGN KEY (employee_id) REFERENCES employees(id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Complaints and private requests: a conversation between an employee and HR. Only the employee, the HR people with
-- the Complaints page and the CEO open them (not team leaders, managers or the system admin).
CREATE TABLE IF NOT EXISTS complaints (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id     INT UNSIGNED NOT NULL,
  kind            ENUM('complaint','request') NOT NULL DEFAULT 'complaint',
  subject         VARCHAR(150) NOT NULL,
  status          ENUM('open','closed') NOT NULL DEFAULT 'open',
  handler_id      INT UNSIGNED NULL,                   -- the HR person who answered first
  employee_unread TINYINT(1) NOT NULL DEFAULT 0,       -- HR or the CEO wrote since the employee last looked
  hr_unread       TINYINT(1) NOT NULL DEFAULT 1,       -- the employee wrote since HR last looked
  last_message_at DATETIME NOT NULL,
  closed_at       DATETIME NULL,
  closed_by       INT UNSIGNED NULL,
  created_at      DATETIME NOT NULL,
  KEY ix_complaint_employee (employee_id, last_message_at),
  KEY ix_complaint_status (status, last_message_at),
  CONSTRAINT fk_complaint_employee  FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_complaint_handler   FOREIGN KEY (handler_id)  REFERENCES users(id)     ON DELETE SET NULL,
  CONSTRAINT fk_complaint_closed_by FOREIGN KEY (closed_by)   REFERENCES users(id)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS complaint_messages (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  complaint_id INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NULL,
  side         ENUM('employee','hr','ceo') NOT NULL,
  body         TEXT NOT NULL,
  created_at   DATETIME NOT NULL,
  KEY ix_cm_complaint (complaint_id, id),
  CONSTRAINT fk_cm_complaint FOREIGN KEY (complaint_id) REFERENCES complaints(id) ON DELETE CASCADE,
  CONSTRAINT fk_cm_user      FOREIGN KEY (user_id)      REFERENCES users(id)      ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What HR takes off an employee's month before payroll: absent days or overtime (days or hours) of the month (work_date empty),
-- or the absence, lateness or early leave of one day. The punches stay as they are. A cancelled one is kept for the record.
CREATE TABLE IF NOT EXISTS attendance_adjustments (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id   INT UNSIGNED NOT NULL,
  period        CHAR(7) NOT NULL,                     -- YYYY-MM
  work_date     DATE NULL,
  absent_days   DECIMAL(4,1) NOT NULL DEFAULT 0,
  overtime_days DECIMAL(4,1) NOT NULL DEFAULT 0,
  overtime_off_minutes   INT UNSIGNED NOT NULL DEFAULT 0, -- overtime in hours: on days off
  overtime_after_minutes INT UNSIGNED NOT NULL DEFAULT 0, -- and after the shift
  late_minutes  INT UNSIGNED NOT NULL DEFAULT 0,
  early_minutes INT UNSIGNED NOT NULL DEFAULT 0,
  cut_days      DECIMAL(5,2) NULL,                    -- the deduction HR gave the day instead of what the rules take
  penalty_days  DECIMAL(5,2) NOT NULL DEFAULT 0,      -- a violation HR recorded on the day …
  penalty_kind  VARCHAR(20) NULL,                     -- … AttendancePolicy::VIOLATIONS
  reason        VARCHAR(255) NOT NULL,
  created_by    INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL,
  cancelled_by  INT UNSIGNED NULL,
  cancelled_at  DATETIME NULL,
  KEY ix_adjust_employee (employee_id, period),
  KEY ix_adjust_period (period),
  CONSTRAINT fk_adjust_employee  FOREIGN KEY (employee_id)  REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_adjust_created   FOREIGN KEY (created_by)   REFERENCES users(id)     ON DELETE SET NULL,
  CONSTRAINT fk_adjust_cancelled FOREIGN KEY (cancelled_by) REFERENCES users(id)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Names and sentences of the system that the admin changed (Settings → Names and texts). source is the text's key in lang/ar.php.
CREATE TABLE IF NOT EXISTS custom_texts (
  lang       CHAR(2)  NOT NULL,
  id         CHAR(16) NOT NULL,                        -- of the source (CustomTexts::id)
  source     TEXT     NOT NULL,
  value      TEXT     NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (lang, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

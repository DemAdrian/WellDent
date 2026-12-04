-- WellDent+ database schema (MySQL 5.7+ / MariaDB 10.3+)
-- Import this file in phpMyAdmin, or: mysql -u root < database/schema.sql

CREATE DATABASE IF NOT EXISTS welldent CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE welldent;

CREATE TABLE IF NOT EXISTS users (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(120) NOT NULL,
    username      VARCHAR(60)  NOT NULL UNIQUE,
    email         VARCHAR(190) NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role          ENUM('admin','dentist','staff') NOT NULL DEFAULT 'staff',
    is_active     TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Forgot-password links. Only a hash of each token is stored; rows without a token record
-- requests for unknown accounts, so they still count toward the per-device limit.
CREATE TABLE IF NOT EXISTS password_resets (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NULL,
    token_hash CHAR(64) NULL UNIQUE,
    ip         VARCHAR(45) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NULL,
    used_at    DATETIME NULL,
    INDEX idx_resets_user (user_id, created_at),
    INDEX idx_resets_ip (ip, created_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS patients (
    id                     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    record_no              VARCHAR(20) NULL UNIQUE,
    full_name              VARCHAR(150) NOT NULL, -- first, middle and last name, as shown across the app
    last_name              VARCHAR(80) NULL,
    first_name             VARCHAR(80) NULL,
    middle_name            VARCHAR(80) NULL,
    nickname               VARCHAR(60) NULL,
    religion               VARCHAR(60) NULL,
    nationality            VARCHAR(60) NULL,
    occupation             VARCHAR(100) NULL,
    guardian_name          VARCHAR(150) NULL,
    guardian_occupation    VARCHAR(100) NULL,
    referred_by            VARCHAR(150) NULL,
    consultation_reason    VARCHAR(255) NULL,
    previous_dentist       VARCHAR(150) NULL,
    last_dental_visit      VARCHAR(60) NULL,
    physician_name         VARCHAR(150) NULL,
    physician_specialty    VARCHAR(100) NULL,
    physician_address      VARCHAR(255) NULL,
    physician_phone        VARCHAR(30) NULL,
    -- Medical history questions from the paper record: 1 = yes, 0 = no, NULL = not answered.
    good_health            TINYINT(1) NULL,
    under_treatment        TINYINT(1) NULL,
    treatment_condition    VARCHAR(255) NULL,
    serious_illness        TINYINT(1) NULL,
    illness_details        VARCHAR(255) NULL,
    hospitalized           TINYINT(1) NULL,
    hospitalization_details VARCHAR(255) NULL,
    takes_medication       TINYINT(1) NULL,
    uses_tobacco           TINYINT(1) NULL,
    uses_drugs             TINYINT(1) NULL,
    allergy_list           VARCHAR(255) NULL, -- comma-separated keys; other allergies go in `allergies`
    is_pregnant            TINYINT(1) NULL,
    is_nursing             TINYINT(1) NULL,
    birth_control          TINYINT(1) NULL,
    blood_type             VARCHAR(10) NULL,
    blood_pressure         VARCHAR(20) NULL,
    medical_conditions     TEXT NULL,         -- comma-separated keys; other conditions go in `conditions`
    birth_date             DATE NULL,
    sex                    ENUM('female','male') NULL,
    phone                  VARCHAR(30) NULL,
    email                  VARCHAR(150) NULL,
    address                VARCHAR(255) NULL,
    care_type              ENUM('New patient','Preventive','Orthodontic','Restorative','Recall') NOT NULL DEFAULT 'New patient',
    emergency_name         VARCHAR(150) NULL,
    emergency_relationship VARCHAR(60) NULL,
    emergency_phone        VARCHAR(30) NULL,
    allergies              TEXT NULL,
    conditions             TEXT NULL,
    medications            TEXT NULL,
    dental_history         TEXT NULL,
    notes                  TEXT NULL,
    consent_signed         TINYINT(1) NOT NULL DEFAULT 0,
    consent_date           DATE NULL,
    status                 ENUM('draft','incomplete','active','archived') NOT NULL DEFAULT 'incomplete',
    created_by             INT UNSIGNED NULL,
    created_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_patients_name (full_name),
    INDEX idx_patients_phone (phone),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS appointments (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    patient_id     INT UNSIGNED NOT NULL,
    dentist_id     INT UNSIGNED NULL,
    chair          TINYINT UNSIGNED NOT NULL DEFAULT 1,
    starts_at      DATETIME NOT NULL,
    duration_min   SMALLINT UNSIGNED NOT NULL DEFAULT 60,
    procedure_name VARCHAR(120) NOT NULL,
    status         ENUM('pending','confirmed','arrived','in_treatment','completed','cancelled','no_show') NOT NULL DEFAULT 'pending',
    notes          TEXT NULL,
    created_by     INT UNSIGNED NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_appt_start (starts_at),
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
    FOREIGN KEY (dentist_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Progress notes written on an appointment (Appointments → open an appointment).
CREATE TABLE IF NOT EXISTS appointment_progress (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    appointment_id INT UNSIGNED NOT NULL,
    note           TEXT NOT NULL,
    recorded_by    INT UNSIGNED NULL,
    recorded_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_appt_progress (appointment_id, id),
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS waitlist (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    patient_id     INT UNSIGNED NOT NULL,
    procedure_name VARCHAR(120) NOT NULL,
    notes          VARCHAR(255) NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at    DATETIME NULL,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- One row per charting event; the latest row per tooth is its current state.
CREATE TABLE IF NOT EXISTS tooth_records (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    patient_id     INT UNSIGNED NOT NULL,
    tooth_no       TINYINT UNSIGNED NOT NULL, -- FDI: 11–48 permanent, 51–85 temporary
    status         VARCHAR(10) NULL,          -- condition code: / D M MO Im Sp Rf Un
    treatment      VARCHAR(10) NULL,          -- restoration or surgery code: Am Co JC In Imp S Rm Ab X XO
    surfaces       VARCHAR(20) NULL,          -- marked surfaces, e.g. "M,O"
    procedure_name VARCHAR(120) NULL,
    notes          VARCHAR(255) NULL,
    recorded_by    INT UNSIGNED NULL,
    recorded_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tooth (patient_id, tooth_no),
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
    FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Examination findings under the paper Dental Record Chart; one current row per patient.
-- Checkbox groups are comma-separated keys (see includes/dental_chart.php).
CREATE TABLE IF NOT EXISTS dental_exams (
    patient_id        INT UNSIGNED PRIMARY KEY,
    periodontal       VARCHAR(100) NULL,
    molar_class       VARCHAR(40) NULL,
    canine_class      VARCHAR(40) NULL,
    overjet           VARCHAR(40) NULL,
    overbite          VARCHAR(40) NULL,
    midline_deviation VARCHAR(40) NULL,
    crossbite         VARCHAR(40) NULL,
    appliances        VARCHAR(100) NULL,
    appliance_other   VARCHAR(120) NULL,
    tmd               VARCHAR(100) NULL,
    xrays             VARCHAR(100) NULL,
    xray_periapical_teeth VARCHAR(60) NULL,
    xray_occlusal_arch VARCHAR(20) NULL,
    xray_other        VARCHAR(120) NULL,
    updated_by        INT UNSIGNED NULL,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Billing entries are never deleted: a mistake is voided (voided_at set, with a reason) and left out of
-- every total. Keep the void columns in sync with ensure_void_columns() in includes/db.php.
CREATE TABLE IF NOT EXISTS treatments (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    patient_id     INT UNSIGNED NOT NULL,
    appointment_id INT UNSIGNED NULL,
    tooth_no       TINYINT UNSIGNED NULL,
    procedure_name VARCHAR(120) NOT NULL,
    notes          VARCHAR(255) NULL,
    amount         DECIMAL(10,2) NOT NULL DEFAULT 0,
    performed_on   DATE NOT NULL,
    dentist_id     INT UNSIGNED NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    voided_at      DATETIME NULL,
    voided_by      INT UNSIGNED NULL,
    void_reason    VARCHAR(255) NULL,
    INDEX idx_treat_patient (patient_id),
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL,
    FOREIGN KEY (dentist_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS payments (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    patient_id  INT UNSIGNED NOT NULL,
    amount      DECIMAL(10,2) NOT NULL,
    method      ENUM('metrobank','bpi','cash','gcash','maya','card','bank','other') NOT NULL DEFAULT 'cash',
    reference   VARCHAR(80) NULL,
    notes       VARCHAR(255) NULL,
    paid_on     DATE NOT NULL,
    received_by INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    voided_at   DATETIME NULL,
    voided_by   INT UNSIGNED NULL,
    void_reason VARCHAR(255) NULL,
    INDEX idx_pay_patient (patient_id),
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
    FOREIGN KEY (received_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Price list (Settings → Procedures & fees). Picking one prefills the charge; the amount stays editable.
-- Keep in sync with PROCEDURES_TABLE in includes/helpers.php, which creates it on older databases.
CREATE TABLE IF NOT EXISTS procedures (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(120) NOT NULL UNIQUE,
    fee        DECIMAL(10,2) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS inventory_items (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(120) NOT NULL,
    category     VARCHAR(60) NULL,
    unit         VARCHAR(30) NOT NULL DEFAULT 'pcs',
    quantity     INT NOT NULL DEFAULT 0,
    min_quantity INT NOT NULL DEFAULT 0,
    supplier     VARCHAR(120) NULL,
    is_active    TINYINT(1) NOT NULL DEFAULT 1,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS stock_movements (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    item_id    INT UNSIGNED NOT NULL,
    type       ENUM('in','out') NOT NULL,
    quantity   INT UNSIGNED NOT NULL,
    reason     VARCHAR(160) NULL,
    user_id    INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (item_id) REFERENCES inventory_items(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS reminders (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    patient_id     INT UNSIGNED NOT NULL,
    appointment_id INT UNSIGNED NULL,
    recipient      VARCHAR(150) NOT NULL, -- email address
    message        TEXT NOT NULL,
    send_at        DATETIME NOT NULL,
    status         ENUM('scheduled','sent','failed','cancelled') NOT NULL DEFAULT 'scheduled',
    sent_at        DATETIME NULL,
    error          VARCHAR(255) NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_rem_due (status, send_at),
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Clinic-wide notices (weather, lab delays, maintenance) shown on the dashboard and schedule.
CREATE TABLE IF NOT EXISTS notices (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message    VARCHAR(255) NOT NULL,
    starts_on  DATE NOT NULL,
    ends_on    DATE NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS activity_log (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NULL,
    action     VARCHAR(60) NOT NULL,
    entity     VARCHAR(40) NULL,
    entity_id  INT UNSIGNED NULL,
    details    VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_log_time (created_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Failed sign-ins, for lockouts that survive a new session (see includes/auth.php).
CREATE TABLE IF NOT EXISTS login_attempts (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username     VARCHAR(60) NOT NULL,
    ip           VARCHAR(45) NOT NULL,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_attempts_user (username, attempted_at),
    INDEX idx_attempts_ip (ip, attempted_at)
) ENGINE=InnoDB;

-- Appointment requests from the clinic website (copied from Supabase by includes/web_requests.php).
CREATE TABLE web_requests (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    remote_id       VARCHAR(64)  NOT NULL,
    full_name       VARCHAR(150) NOT NULL,
    phone           VARCHAR(30)  NULL,
    email           VARCHAR(150) NULL,
    service         VARCHAR(120) NULL,
    notes           TEXT         NULL,
    preferred_start DATETIME     NULL,
    submitted_at    DATETIME     NULL,
    received_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    opened_at       DATETIME     NULL,
    status          ENUM('new','approved','dismissed') NOT NULL DEFAULT 'new',
    appointment_id  INT UNSIGNED NULL,
    handled_by      INT UNSIGNED NULL,
    handled_at      DATETIME     NULL,
    UNIQUE KEY uq_web_requests_remote (remote_id),
    KEY idx_web_requests_status (status, received_at)
) ENGINE=InnoDB;

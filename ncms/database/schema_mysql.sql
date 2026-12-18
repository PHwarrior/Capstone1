-- Golden Link College - Non-Compliance Monitoring System (GLC-NCMS)
-- MySQL / MariaDB schema (XAMPP). Import via phpMyAdmin or let install.php run it for you.
-- Dates are stored by the application (PHP) in the Asia/Manila timezone.

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role VARCHAR(20) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  KEY idx_users_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS students (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NULL,
  student_no VARCHAR(30) NOT NULL,
  first_name VARCHAR(80) NOT NULL,
  last_name VARCHAR(80) NOT NULL,
  program VARCHAR(120) NULL,
  year_level TINYINT UNSIGNED NULL,
  section VARCHAR(30) NULL,
  email VARCHAR(190) NOT NULL,
  parent_name VARCHAR(120) NULL,
  parent_email VARCHAR(190) NULL,
  parent_phone VARCHAR(30) NULL,
  is_flagged TINYINT(1) NOT NULL DEFAULT 0,
  clearance_blocked TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_students_no (student_no),
  UNIQUE KEY uq_students_email (email),
  KEY idx_students_user (user_id),
  KEY idx_students_name (last_name, first_name),
  CONSTRAINT fk_students_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS violation_types (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(20) NOT NULL,
  name VARCHAR(150) NOT NULL,
  description TEXT NULL,
  severity VARCHAR(20) NOT NULL,
  sanction_days SMALLINT UNSIGNED NOT NULL DEFAULT 7,
  default_sanction VARCHAR(255) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vtypes_code (code),
  KEY idx_vtypes_severity (severity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS incidents (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  case_no VARCHAR(30) NULL,
  student_id INT UNSIGNED NOT NULL,
  violation_type_id INT UNSIGNED NOT NULL,
  reporter_id INT UNSIGNED NOT NULL,
  severity VARCHAR(20) NOT NULL,
  occurred_at DATETIME NOT NULL,
  notes TEXT NULL,
  evidence_path VARCHAR(255) NULL,
  evidence_name VARCHAR(255) NULL,
  offense_number SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  is_repeat TINYINT(1) NOT NULL DEFAULT 0,
  status VARCHAR(30) NOT NULL,
  acknowledged_at DATETIME NULL,
  resolved_at DATETIME NULL,
  archived_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_incidents_case_no (case_no),
  KEY idx_incidents_student (student_id, occurred_at),
  KEY idx_incidents_status (status),
  KEY idx_incidents_reporter (reporter_id),
  KEY idx_incidents_occurred (occurred_at),
  CONSTRAINT fk_incidents_student FOREIGN KEY (student_id) REFERENCES students (id),
  CONSTRAINT fk_incidents_vtype FOREIGN KEY (violation_type_id) REFERENCES violation_types (id),
  CONSTRAINT fk_incidents_reporter FOREIGN KEY (reporter_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS interventions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  incident_id INT UNSIGNED NOT NULL,
  counselor_id INT UNSIGNED NULL,
  type VARCHAR(20) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'queued',
  scheduled_at DATETIME NULL,
  conducted_at DATETIME NULL,
  outcome_notes TEXT NULL,
  reason VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_interventions_incident (incident_id),
  KEY idx_interventions_status (status),
  CONSTRAINT fk_interventions_incident FOREIGN KEY (incident_id) REFERENCES incidents (id) ON DELETE CASCADE,
  CONSTRAINT fk_interventions_counselor FOREIGN KEY (counselor_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sanctions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  incident_id INT UNSIGNED NOT NULL,
  assigned_by INT UNSIGNED NULL,
  description VARCHAR(500) NOT NULL,
  deadline DATE NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  student_note TEXT NULL,
  submitted_at DATETIME NULL,
  complied_at DATETIME NULL,
  complied_late TINYINT(1) NOT NULL DEFAULT 0,
  counselor_remarks TEXT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_sanctions_incident (incident_id),
  KEY idx_sanctions_due (status, deadline),
  CONSTRAINT fk_sanctions_incident FOREIGN KEY (incident_id) REFERENCES incidents (id) ON DELETE CASCADE,
  CONSTRAINT fk_sanctions_assigned FOREIGN KEY (assigned_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every notification the system sends (student, parent, staff). Doubles as the student's in-app inbox.
CREATE TABLE IF NOT EXISTS notifications (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  incident_id INT UNSIGNED NULL,
  student_id INT UNSIGNED NULL,
  recipient_type VARCHAR(20) NOT NULL,
  recipient_email VARCHAR(190) NULL,
  type VARCHAR(40) NOT NULL,
  subject VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  status VARCHAR(20) NOT NULL,
  error VARCHAR(255) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_notif_student (student_id, recipient_type),
  KEY idx_notif_incident (incident_id),
  CONSTRAINT fk_notif_incident FOREIGN KEY (incident_id) REFERENCES incidents (id) ON DELETE CASCADE,
  CONSTRAINT fk_notif_student FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Data Privacy Act (RA 10173) support: who did or viewed what.
CREATE TABLE IF NOT EXISTS audit_logs (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NULL,
  action VARCHAR(60) NOT NULL,
  subject_type VARCHAR(40) NULL,
  subject_id INT UNSIGNED NULL,
  details VARCHAR(500) NULL,
  ip_address VARCHAR(45) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_audit_user (user_id),
  KEY idx_audit_action (action),
  KEY idx_audit_created (created_at),
  CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Flowchart end step: frozen compliance report (JSON snapshot) of a closed case.
CREATE TABLE IF NOT EXISTS case_archives (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  incident_id INT UNSIGNED NOT NULL,
  summary MEDIUMTEXT NOT NULL,
  generated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_archives_incident (incident_id),
  CONSTRAINT fk_archives_incident FOREIGN KEY (incident_id) REFERENCES incidents (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  email VARCHAR(190) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  attempted_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_attempts_email (email, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

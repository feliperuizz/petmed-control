-- Pet Med Control - estrutura do banco (MariaDB 10.4+ / MySQL 8+)
-- Uso: mysql -u petmed -p petmed < sql/schema.sql

SET NAMES utf8mb4;
SET time_zone = '-03:00';

CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(100) NOT NULL,
  email         VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip           VARCHAR(45) NOT NULL,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_ip_time (ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pets (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(80) NOT NULL,
  species    VARCHAR(40) NOT NULL DEFAULT 'Cachorro',
  breed      VARCHAR(80) NULL,
  birth_date DATE NULL,
  weight_kg  DECIMAL(5,2) NULL,
  photo      VARCHAR(255) NULL,
  notes      TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS medications (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  pet_id         INT UNSIGNED NOT NULL,
  name           VARCHAR(120) NOT NULL,
  description    TEXT NULL,
  dosage         VARCHAR(30) NOT NULL,
  unit           VARCHAR(30) NOT NULL,
  admin_type     ENUM('oral_comprimido','oral_liquido','gotas','topica','pomada','colirio','injecao','outros') NOT NULL DEFAULT 'oral_comprimido',
  instructions   TEXT NULL,
  photo          VARCHAR(255) NULL,
  start_date     DATE NOT NULL,
  end_date       DATE NULL,
  frequency      ENUM('1x','2x','3x','interval','custom') NOT NULL DEFAULT '1x',
  schedule_type  ENUM('times','interval') NOT NULL DEFAULT 'times',
  interval_hours SMALLINT UNSIGNED NULL,
  interval_start TIME NULL,
  weekdays       TINYINT UNSIGNED NOT NULL DEFAULT 127 COMMENT 'bit 0 = domingo ... bit 6 = sabado',
  status         ENUM('active','paused','finished') NOT NULL DEFAULT 'active',
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_med_pet FOREIGN KEY (pet_id) REFERENCES pets(id) ON DELETE CASCADE,
  INDEX idx_med_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS medication_times (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  medication_id INT UNSIGNED NOT NULL,
  time_of_day   TIME NOT NULL,
  CONSTRAINT fk_time_med FOREIGN KEY (medication_id) REFERENCES medications(id) ON DELETE CASCADE,
  UNIQUE KEY uq_med_time (medication_id, time_of_day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cada dose programada (gerada automaticamente a partir do agendamento)
CREATE TABLE IF NOT EXISTS doses (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  medication_id   INT UNSIGNED NOT NULL,
  scheduled_at    DATETIME NOT NULL,
  status          ENUM('pending','administered','postponed','skipped') NOT NULL DEFAULT 'pending',
  snooze_until    DATETIME NULL,
  snooze_count    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  administered_at DATETIME NULL,
  notes           VARCHAR(500) NULL,
  confirmed_by    INT UNSIGNED NULL,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_dose_med  FOREIGN KEY (medication_id) REFERENCES medications(id) ON DELETE CASCADE,
  CONSTRAINT fk_dose_user FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE SET NULL,
  UNIQUE KEY uq_dose (medication_id, scheduled_at),
  INDEX idx_dose_status_time (status, scheduled_at),
  INDEX idx_dose_time (scheduled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_subscriptions (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NULL,
  endpoint        TEXT NOT NULL,
  endpoint_hash   CHAR(64) NOT NULL UNIQUE,
  p256dh          VARCHAR(255) NOT NULL,
  auth            VARCHAR(255) NOT NULL,
  device_name     VARCHAR(80) NULL,
  user_agent      VARCHAR(255) NULL,
  active          TINYINT(1) NOT NULL DEFAULT 1,
  failures        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_success_at DATETIME NULL,
  CONSTRAINT fk_sub_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Um registro por (dose, etapa): garante que nenhuma notificação sai duplicada
CREATE TABLE IF NOT EXISTS notification_events (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  dose_id     INT UNSIGNED NOT NULL,
  stage       VARCHAR(20) NOT NULL COMMENT 'pre, due, r5, r15, late, snooze1...',
  sent        TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0 = etapa pulada (ja havia outra mais recente)',
  push_ok     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  push_failed SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ev_dose FOREIGN KEY (dose_id) REFERENCES doses(id) ON DELETE CASCADE,
  UNIQUE KEY uq_dose_stage (dose_id, stage)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Log de comunicação com o Home Assistant / Alexa
CREATE TABLE IF NOT EXISTS ha_announcements (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id   INT UNSIGNED NULL UNIQUE,
  dose_id    INT UNSIGNED NULL,
  kind       ENUM('dose','test') NOT NULL DEFAULT 'dose',
  message    VARCHAR(500) NOT NULL,
  devices    VARCHAR(500) NOT NULL,
  status     ENUM('sent','failed') NOT NULL,
  http_code  SMALLINT NULL,
  error      VARCHAR(500) NULL,
  attempts   TINYINT UNSIGNED NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_ha_event FOREIGN KEY (event_id) REFERENCES notification_events(id) ON DELETE SET NULL,
  CONSTRAINT fk_ha_dose  FOREIGN KEY (dose_id) REFERENCES doses(id) ON DELETE SET NULL,
  INDEX idx_ha_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  `key`   VARCHAR(60) PRIMARY KEY,
  `value` TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

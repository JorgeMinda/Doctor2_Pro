-- ==========================================================
-- MIGRACIÓN CONTABLE v2 (MySQL / MariaDB) - EJECUTAR UNA SOLA VEZ
-- ==========================================================
-- Objetivos:
--   1. Agregar columnas de pagos/estado a appointments.
--   2. Agregar reference_id (idempotencia) y datos de comprobante a
--      treasury_movements + índice UNIQUE.
--   3. Crear treasury_closures, payment_plans y payment_plan_payments.
--   4. Consolidar acc_mp_1 / acc_pos_1 (y aliases acc-mp / acc-pos)
--      dentro de acc_bank_1, mover sus movimientos y eliminar las cuentas.
--   5. Normalizar acc-cash -> acc_cash_1 y acc-bank -> acc_bank_1.
--   6. Registrar auditoría de la migración.
--
-- ANTES DE APLICAR: ejecutar los SELECT de "VISTA PREVIA" y hacer backup.
-- Para JSON (data_store.json) usar: php sql/migrate_data.php (dry-run)
--                                   php sql/migrate_data.php --apply
-- ==========================================================

-- ==========================================================
-- 0. VISTA PREVIA (no modifica nada)
-- ==========================================================
SELECT 'CUENTAS' AS seccion, id, name, balance FROM treasury_accounts ORDER BY id;
SELECT 'MOVIMIENTOS POR CUENTA' AS seccion, account_id, COUNT(*) AS cantidad, SUM(amount) AS total
FROM treasury_movements
GROUP BY account_id;
SELECT 'USUARIOS / ROLES' AS seccion, id, username, role FROM users ORDER BY id;

-- ==========================================================
-- 1. DDL: columnas y tablas nuevas
-- ==========================================================
ALTER TABLE `users`
  ADD COLUMN `license_code` VARCHAR(50) DEFAULT NULL,
  ADD COLUMN `appearance` LONGTEXT DEFAULT NULL,
  ADD COLUMN `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;

ALTER TABLE `professionals`
  ADD COLUMN `active` TINYINT(1) DEFAULT 1;

ALTER TABLE `appointments`
  ADD COLUMN `patient_phone` VARCHAR(50) DEFAULT NULL,
  ADD COLUMN `patient_email` VARCHAR(150) DEFAULT NULL,
  ADD COLUMN `professional_name` VARCHAR(150) DEFAULT NULL,
  ADD COLUMN `start_time` VARCHAR(10) DEFAULT NULL,
  ADD COLUMN `observation` TEXT DEFAULT NULL,
  ADD COLUMN `payments` LONGTEXT DEFAULT NULL,
  ADD COLUMN `paid_amount` DECIMAL(12,2) DEFAULT 0.00,
  ADD COLUMN `balance_amount` DECIMAL(12,2) DEFAULT 0.00,
  ADD COLUMN `payment_status` VARCHAR(20) DEFAULT 'PENDING',
  ADD COLUMN `cost_adjustments` LONGTEXT DEFAULT NULL,
  ADD COLUMN `emergencia` TINYINT(1) DEFAULT 0;

ALTER TABLE `treasury_movements`
  ADD COLUMN `person_name` VARCHAR(150) DEFAULT NULL,
  ADD COLUMN `identification` VARCHAR(100) DEFAULT NULL,
  ADD COLUMN `reference_id` VARCHAR(191) DEFAULT NULL,
  ADD COLUMN `receipt_number` VARCHAR(100) DEFAULT NULL,
  ADD COLUMN `notes` TEXT DEFAULT NULL,
  ADD COLUMN `meta` LONGTEXT DEFAULT NULL,
  ADD COLUMN `balance_after` DECIMAL(12,2) DEFAULT NULL,
  ADD UNIQUE KEY `uniq_treasury_reference` (`reference_id`);

CREATE TABLE IF NOT EXISTS `treasury_closures` (
  `id` VARCHAR(50) PRIMARY KEY,
  `timestamp` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `date` DATE NOT NULL,
  `time` VARCHAR(10) NOT NULL,
  `account_id` VARCHAR(50) NOT NULL,
  `account_name` VARCHAR(100),
  `expected_balance` DECIMAL(12,2) DEFAULT 0.00,
  `counted_amount` DECIMAL(12,2) DEFAULT 0.00,
  `difference` DECIMAL(12,2) DEFAULT 0.00,
  `status` VARCHAR(20) DEFAULT 'CUADRADO',
  `notes` TEXT,
  `closed_by` VARCHAR(150),
  INDEX (`date`),
  INDEX (`account_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payment_plans` (
  `id` VARCHAR(50) PRIMARY KEY,
  `patient_id` VARCHAR(50) DEFAULT NULL,
  `patient_name` VARCHAR(150) NOT NULL,
  `appointment_id` VARCHAR(50) DEFAULT NULL,
  `professional_id` VARCHAR(50) DEFAULT NULL,
  `total` DECIMAL(12,2) NOT NULL,
  `installments_count` INT NOT NULL,
  `frequency` VARCHAR(20) DEFAULT 'MONTHLY',
  `start_date` DATE NOT NULL,
  `status` VARCHAR(20) DEFAULT 'ACTIVE',
  `paid_amount` DECIMAL(12,2) DEFAULT 0.00,
  `balance_amount` DECIMAL(12,2) DEFAULT 0.00,
  `notes` TEXT,
  `installments` LONGTEXT DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `created_by` VARCHAR(150),
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX (`patient_id`),
  INDEX (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payment_plan_payments` (
  `id` VARCHAR(50) PRIMARY KEY,
  `plan_id` VARCHAR(50) NOT NULL,
  `installment_id` VARCHAR(50) NOT NULL,
  `payment_id` VARCHAR(100) NOT NULL,
  `reference_id` VARCHAR(191) NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `method` VARCHAR(20) NOT NULL,
  `reference` VARCHAR(191) DEFAULT NULL,
  `movement_id` VARCHAR(50) DEFAULT NULL,
  `notes` TEXT,
  `created_by` VARCHAR(150),
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_plan_payment_reference` (`reference_id`),
  UNIQUE KEY `uniq_plan_installment_payment` (`plan_id`, `installment_id`, `payment_id`),
  INDEX (`plan_id`),
  INDEX (`installment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================
-- 2. CONSOLIDACIÓN DE CUENTAS
-- ==========================================================
START TRANSACTION;

-- 2.1 Asegurar las cuentas destino con los IDs que usa el código.
INSERT INTO `treasury_accounts` (`id`, `name`, `type`, `balance`, `currency`)
SELECT 'acc_cash_1', name, type, 0.00, currency
FROM `treasury_accounts`
WHERE id = 'acc-cash'
ON DUPLICATE KEY UPDATE `id` = `id`;

INSERT INTO `treasury_accounts` (`id`, `name`, `type`, `balance`, `currency`)
SELECT 'acc_bank_1', name, type, 0.00, currency
FROM `treasury_accounts`
WHERE id = 'acc-bank'
ON DUPLICATE KEY UPDATE `id` = `id`;

-- 2.2 Mover movimientos de aliases y de MP/POS a las cuentas definitivas.
UPDATE `treasury_movements` SET `account_id` = 'acc_cash_1'
WHERE `account_id` IN ('acc-cash', 'acc_cash', 'cash');

UPDATE `treasury_movements` SET `account_id` = 'acc_bank_1'
WHERE `account_id` IN ('acc-bank', 'acc_bank', 'bank', 'acc_mp_1', 'acc-mp', 'acc_pos_1', 'acc-pos', 'acc_mp', 'acc_pos');

-- 2.3 Trasladar saldos existentes (incluye saldos iniciales sin movimiento).
SET @cash_alias_balance = COALESCE((SELECT SUM(balance) FROM `treasury_accounts` WHERE id IN ('acc-cash')), 0);
SET @bank_alias_balance = COALESCE((SELECT SUM(balance) FROM `treasury_accounts` WHERE id IN ('acc-bank')), 0);
SET @mp_balance   = COALESCE((SELECT SUM(balance) FROM `treasury_accounts` WHERE id IN ('acc_mp_1', 'acc-mp', 'acc_mp')), 0);
SET @pos_balance  = COALESCE((SELECT SUM(balance) FROM `treasury_accounts` WHERE id IN ('acc_pos_1', 'acc-pos', 'acc_pos')), 0);

UPDATE `treasury_accounts`
SET `balance` = `balance` + @cash_alias_balance
WHERE id = 'acc_cash_1';

UPDATE `treasury_accounts`
SET `balance` = `balance` + @bank_alias_balance + @mp_balance + @pos_balance
WHERE id = 'acc_bank_1';

-- 2.4 Eliminar cuentas obsoletas / aliases.
DELETE FROM `treasury_accounts`
WHERE id IN ('acc-cash', 'acc-bank', 'acc_mp_1', 'acc-mp', 'acc_mp', 'acc_pos_1', 'acc-pos', 'acc_pos');

-- 2.5 Auditoría de la migración.
INSERT INTO `audit_logs` (`id`, `timestamp`, `user_id`, `user_name`, `ip`, `entity`, `entity_id`, `action`, `diff`, `meta`)
VALUES (
  CONCAT('aud_', SUBSTRING(REPLACE(UUID(), '-', ''), 1, 16)),
  NOW(),
  'usr-admin-1',
  'Dr. Jorge Valenzuela',
  '127.0.0.1',
  'TREASURY',
  'accounts-migration-v2',
  'MIGRATION',
  JSON_OBJECT(
    'oldAccounts', 'acc_mp_1, acc_pos_1, acc-cash, acc-bank',
    'newAccounts', 'acc_cash_1, acc_bank_1',
    'mpBalance', @mp_balance,
    'posBalance', @pos_balance
  ),
  JSON_OBJECT('appliedBy', 'sql/migrate_accounts.sql')
);

COMMIT;

-- ==========================================================
-- 3. VERIFICACIÓN POST-MIGRACIÓN
-- ==========================================================
SELECT 'CUENTAS FINALES' AS seccion, id, name, balance FROM treasury_accounts ORDER BY id;
SELECT 'CUENTAS OBSOLETAS RESTANTES' AS seccion, id FROM treasury_accounts
WHERE id IN ('acc_mp_1', 'acc_pos_1', 'acc-mp', 'acc-pos', 'acc-cash', 'acc-bank');
SELECT 'MOVIMIENTOS HUÉRFANOS' AS seccion, COUNT(*) AS cantidad
FROM treasury_movements m
LEFT JOIN treasury_accounts a ON a.id = m.account_id
WHERE a.id IS NULL;

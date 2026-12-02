-- ==========================================================
-- DOCTOR2_PRO - BASE DE DATOS COMPLETA (MySQL / MariaDB)
-- Compatible con: Aiven, TiDB Cloud, Clever Cloud, cPanel, InfinityFree
--
-- Este esquema refleja el contrato contable actual:
--  - Un turno puede tener múltiples pagos (columna JSON `payments`).
--  - treasury_movements.reference_id es UNIQUE: clave de idempotencia.
--  - Las cuentas MP/POS fueron consolidadas en acc_bank_1.
-- ==========================================================

SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";

-- 1. TABLA: USUARIOS
CREATE TABLE IF NOT EXISTS `users` (
  `id` VARCHAR(50) PRIMARY KEY,
  `username` VARCHAR(100) NOT NULL UNIQUE,
  `password` VARCHAR(255) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `role` VARCHAR(50) DEFAULT 'admin',
  `email` VARCHAR(150),
  `phone` VARCHAR(50),
  `license_code` VARCHAR(50) DEFAULT NULL,
  `appearance` LONGTEXT DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. TABLA: PROFESIONALES
CREATE TABLE IF NOT EXISTS `professionals` (
  `id` VARCHAR(50) PRIMARY KEY,
  `name` VARCHAR(150) NOT NULL,
  `specialty` VARCHAR(100) DEFAULT 'Odontología General',
  `email` VARCHAR(150),
  `phone` VARCHAR(50),
  `color` VARCHAR(20) DEFAULT '#4f46e5',
  `duration` INT DEFAULT 30,
  `schedule` LONGTEXT,
  `emergency_block` LONGTEXT,
  `license_code` VARCHAR(50) DEFAULT 'MSP-78421',
  `active` TINYINT(1) DEFAULT 1,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. TABLA: PACIENTES
CREATE TABLE IF NOT EXISTS `patients` (
  `id` VARCHAR(50) PRIMARY KEY,
  `name` VARCHAR(150) NOT NULL,
  `dni` VARCHAR(50),
  `phone` VARCHAR(50),
  `email` VARCHAR(150),
  `birthdate` DATE,
  `age` INT,
  `insurance` VARCHAR(100),
  `plan` VARCHAR(100),
  `allergies` TEXT,
  `medical_alerts` TEXT,
  `notes` LONGTEXT,
  `history_entries` LONGTEXT,
  `odontogram_data` LONGTEXT,
  `attachments` LONGTEXT,
  `balance` DECIMAL(12,2) DEFAULT 0.00,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. TABLA: TURNOS Y CITAS
CREATE TABLE IF NOT EXISTS `appointments` (
  `id` VARCHAR(50) PRIMARY KEY,
  `patient_id` VARCHAR(50),
  `patient_name` VARCHAR(150) NOT NULL,
  `patient_phone` VARCHAR(50),
  `patient_email` VARCHAR(150),
  `professional_id` VARCHAR(50),
  `professional_name` VARCHAR(150),
  `date` DATE NOT NULL,
  `time` VARCHAR(10) NOT NULL,
  `start_time` VARCHAR(10) DEFAULT NULL,
  `duration` INT DEFAULT 30,
  `status` VARCHAR(50) DEFAULT 'Reservado',
  `reason` VARCHAR(255),
  `notes` TEXT,
  `observation` TEXT,
  `cost` DECIMAL(12,2) DEFAULT 0.00,
  `payments` LONGTEXT DEFAULT NULL,
  `paid_amount` DECIMAL(12,2) DEFAULT 0.00,
  `balance_amount` DECIMAL(12,2) DEFAULT 0.00,
  `payment_status` VARCHAR(20) DEFAULT 'PENDING',
  `cost_adjustments` LONGTEXT DEFAULT NULL,
  `emergencia` TINYINT(1) DEFAULT 0,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `deleted_at` DATETIME NULL,
  INDEX (`date`),
  INDEX (`patient_id`),
  INDEX (`professional_id`),
  INDEX (`payment_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. TABLA: CUENTAS DE TESORERÍA
CREATE TABLE IF NOT EXISTS `treasury_accounts` (
  `id` VARCHAR(50) PRIMARY KEY,
  `name` VARCHAR(100) NOT NULL,
  `type` VARCHAR(50) DEFAULT 'ASSET',
  `balance` DECIMAL(12,2) DEFAULT 0.00,
  `currency` VARCHAR(10) DEFAULT 'ARS',
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. TABLA: MOVIMIENTOS DE TESORERÍA
-- `reference_id` es la clave de idempotencia (appointment_id:payment_id,
-- plan:planId:inst:installmentId:pay:paymentId, etc.).
CREATE TABLE IF NOT EXISTS `treasury_movements` (
  `id` VARCHAR(50) PRIMARY KEY,
  `account_id` VARCHAR(50),
  `type` VARCHAR(20) NOT NULL, -- INCOME / EXPENSE / REFUND
  `amount` DECIMAL(12,2) NOT NULL,
  `category` VARCHAR(100),
  `description` TEXT,
  `patient_id` VARCHAR(50),
  `payment_method` VARCHAR(50),
  `date` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `created_by` VARCHAR(100),
  `person_name` VARCHAR(150) DEFAULT NULL,
  `identification` VARCHAR(100) DEFAULT NULL,
  `reference_id` VARCHAR(191) DEFAULT NULL,
  `receipt_number` VARCHAR(100) DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `meta` LONGTEXT DEFAULT NULL,
  `balance_after` DECIMAL(12,2) DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_treasury_reference` (`reference_id`),
  INDEX (`date`),
  INDEX (`account_id`),
  INDEX (`patient_id`),
  INDEX (`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. TABLA: CIERRES / ARQUEOS DE CAJA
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

-- 8. TABLA: PLANES DE PAGO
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

-- 9. TABLA: PAGOS DE CUOTAS (IDEMPOTENCIA RELACIONAL)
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

-- 10. TABLA: INVENTARIO / FARMACIA
CREATE TABLE IF NOT EXISTS `inventory` (
  `id` VARCHAR(50) PRIMARY KEY,
  `code` VARCHAR(50),
  `name` VARCHAR(150) NOT NULL,
  `category` VARCHAR(100),
  `stock` INT DEFAULT 0,
  `min_stock` INT DEFAULT 5,
  `unit` VARCHAR(50) DEFAULT 'unidades',
  `cost_price` DECIMAL(12,2) DEFAULT 0.00,
  `sale_price` DECIMAL(12,2) DEFAULT 0.00,
  `expiry_date` DATE,
  `location` VARCHAR(100),
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. TABLA: MOVIMIENTOS DE INVENTARIO
CREATE TABLE IF NOT EXISTS `inventory_movements` (
  `id` VARCHAR(50) PRIMARY KEY,
  `item_id` VARCHAR(50),
  `type` VARCHAR(20) NOT NULL,
  `quantity` INT NOT NULL,
  `reason` VARCHAR(255),
  `date` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `created_by` VARCHAR(100),
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX (`item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. TABLA: DÍAS BLOQUEADOS Y FERIADOS
CREATE TABLE IF NOT EXISTS `blocked_days` (
  `id` VARCHAR(50) PRIMARY KEY,
  `date` DATE NOT NULL,
  `reason` VARCHAR(255),
  `professional_id` VARCHAR(50),
  `type` VARCHAR(50) DEFAULT 'holiday',
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. TABLA: NOTIFICACIONES
CREATE TABLE IF NOT EXISTS `notifications` (
  `id` VARCHAR(50) PRIMARY KEY,
  `title` VARCHAR(150) NOT NULL,
  `message` TEXT,
  `type` VARCHAR(50) DEFAULT 'info',
  `is_read` TINYINT(1) DEFAULT 0,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. TABLA: AUDITORÍA INMUTABLE
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` VARCHAR(50) PRIMARY KEY,
  `timestamp` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `user_id` VARCHAR(50),
  `user_name` VARCHAR(150),
  `ip` VARCHAR(50),
  `entity` VARCHAR(50),
  `entity_id` VARCHAR(100),
  `action` VARCHAR(50),
  `diff` LONGTEXT,
  `meta` LONGTEXT,
  INDEX (`timestamp`),
  INDEX (`entity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================
-- DATOS INICIALES (SEED DATA)
-- Contraseñas por defecto (cambiar en producción):
--   admin / admin123, secretaria / secretaria123,
--   recepcion / recepcion123, medico / medico123,
--   odontologo / odontologo123
-- ==========================================================

INSERT INTO `users` (`id`, `username`, `password`, `name`, `role`, `email`, `phone`, `license_code`) VALUES
('usr-admin-1', 'admin', '$2y$12$N9pU7k3GZMRcZ/7mjBwX4O5QxfN//vQqwhDfDHqtrM3L00k7kDmIu', 'Dr. Jorge Valenzuela', 'admin', 'contacto@consultorios.pro', '+593991234567', 'MSP-10293'),
('usr-secretaria-1', 'secretaria', '$2y$12$E0xa7RVfQDFCQBbZnfxu6u.1OtH4CWk1zsYGWt6uIV6HHC2OSyGRS', 'Ana Secretaria', 'secretaria', 'secretaria@consultorios.pro', '+593991111111', NULL),
('usr-recepcion-1', 'recepcion', '$2y$12$c7ZfAjppWhsNKP6/3hrHs.kStSYrpxNXMJhNP03Y9gapZzo5lPFn2', 'Recepción Consultorio', 'recepcion', 'recepcion@consultorios.pro', '+593992222222', NULL),
('usr-medico-1', 'medico', '$2y$12$fgAcCHTDu7jCQmrivDstW.V/6gL4v9ebkoCm9dA3aA6.0zYZtJvrS', 'Dr. Juan Carlos Gómez', 'medico', 'juancarlos@consultorios.pro', '+593991234567', 'MSP-10293'),
('usr-odontologo-1', 'odontologo', '$2y$12$mSBA90OSKITXiu0PIcOqd.2.ALvQRbFNrpqBk7MQPzzzga6IBVLQq', 'Dr. Odontólogo Test', 'odontologo', 'odontologo@consultorios.pro', NULL, 'OD-12345')
ON DUPLICATE KEY UPDATE `username`=`username`;

INSERT INTO `professionals` (`id`, `name`, `specialty`, `email`, `phone`, `color`, `duration`, `schedule`, `license_code`, `active`) VALUES
('prof-378c0d79a7', 'Dr. Juan Carlos Gómez', 'Odontología General', 'juancarlos@consultorios.pro', '+593991234567', '#3b82f6', 30, '{"mon":{"active":true,"start":"08:00","end":"20:00"},"tue":{"active":true,"start":"08:00","end":"20:00"},"wed":{"active":true,"start":"08:00","end":"20:00"},"thu":{"active":true,"start":"08:00","end":"20:00"},"fri":{"active":true,"start":"08:00","end":"20:00"}}', 'MSP-10293', 1),
('prof-medico-1', 'Dr. Médico Test', 'Medicina General', 'medico.test@consultorios.pro', NULL, '#0ea5e9', 30, '{}', 'MED-12345', 1),
('prof-odontologo-1', 'Dr. Odontólogo Test', 'Odontología Integral', 'odontologo@consultorios.pro', NULL, '#8b5cf6', 30, '{}', 'OD-12345', 1)
ON DUPLICATE KEY UPDATE `name`=`name`;

INSERT INTO `treasury_accounts` (`id`, `name`, `type`, `balance`, `currency`) VALUES
('acc_cash_1', 'Caja General (Efectivo)', 'ASSET', 0.00, 'ARS'),
('acc_bank_1', 'Banco Galicia (CBU / Transferencias)', 'ASSET', 0.00, 'ARS')
ON DUPLICATE KEY UPDATE `name`=`name`;

INSERT INTO `inventory` (`id`, `code`, `name`, `category`, `stock`, `min_stock`, `unit`, `cost_price`, `sale_price`, `expiry_date`, `location`) VALUES
('inv-1', 'INS-001', 'Anestesia Tubo Lidocaína 2% x50', 'Anestésicos', 18, 5, 'cajas', 4500.00, 6000.00, '2027-12-31', 'Gabinete 1 - Cajón 2'),
('inv-2', 'INS-002', 'Guantes de Látex Talle M x100', 'Descartables', 14, 8, 'cajas', 3200.00, 4000.00, '2028-06-30', 'Depósito Central'),
('inv-3', 'INS-003', 'Resina Compuesta A2 Fotocurable', 'Restauración', 12, 3, 'jeringas', 8900.00, 12000.00, '2027-04-15', 'Gabinete 2 - Estante A')
ON DUPLICATE KEY UPDATE `name`=`name`;

INSERT INTO `notifications` (`id`, `title`, `message`, `type`, `is_read`, `created_at`) VALUES
('notif-1', 'Bienvenido a Doctor2_Pro', 'Sistema clínico inicializado correctamente con base de datos permanente.', 'info', 0, NOW())
ON DUPLICATE KEY UPDATE `title`=`title`;

SET FOREIGN_KEY_CHECKS = 1;

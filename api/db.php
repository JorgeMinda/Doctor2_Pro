<?php
/**
 * Conexión y Capa de Persistencia Transaccional ACID Universal para Consultorios.pro
 * Incluye:
 * 1. Motor Transaccional con Lock Exclusivo y Snapshots en Memoria (ACID & Concurrency Safe).
 * 2. Módulo Inmutable de Auditoría (Audit Trail) con registro de Diff (Old/New), IP y Usuario.
 * 3. Módulo de Tesorería Contable con Cuentas y Libro Mayor de Movimientos.
 * 4. Verificación y Recálculo Financiero en Backend para evitar manipulación cliente.
 */

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
}

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

/**
 * ==========================================================
 * HELPERS CONTABLES COMPARTIDOS (JSON y MySQL)
 * ==========================================================
 */

/**
 * Normaliza cualquier medio de pago legado al contrato CASH | TRANSFER_QR.
 * Devuelve null si el medio no es reconocible (el endpoint debe rechazarlo).
 */
function normalizePaymentMethod($method) {
    $raw = trim((string)$method);
    if ($raw === '') return 'CASH';
    $m = strtoupper($raw);

    if (in_array($m, ['CASH', 'EFECTIVO', 'CONTADO'], true)) return 'CASH';
    if (in_array($m, [
        'TRANSFER_QR', 'TRANSFERENCIA', 'TRANSFERENCIA BANCARIA', 'TRANSFER',
        'QR', 'MERCADO PAGO', 'MERCADO PAGO / QR', 'TARJETA',
        'TARJETA DE DEBITO', 'TARJETA DE DÉBITO', 'TARJETA DE CREDITO',
        'TARJETA DE CRÉDITO', 'DEBITO', 'DÉBITO', 'CREDITO', 'CRÉDITO', 'POS',
        'CHEQUE', 'TRANSFERENCIA / QR'
    ], true)) return 'TRANSFER_QR';

    if (str_contains($m, 'EFECTIVO') || str_contains($m, 'CASH')) return 'CASH';
    if (str_contains($m, 'TRANSF') || str_contains($m, 'BANCO') || str_contains($m, 'CBU')
        || str_contains($m, 'QR') || str_contains($m, 'MERCADO') || str_contains($m, 'TARJETA')
        || str_contains($m, 'DEBITO') || str_contains($m, 'DÉBITO')
        || str_contains($m, 'CREDITO') || str_contains($m, 'CRÉDITO') || str_contains($m, 'POS')) {
        return 'TRANSFER_QR';
    }
    return null;
}

function paymentMethodLabel($canonical) {
    return $canonical === 'TRANSFER_QR' ? 'Transferencia / QR' : 'Efectivo';
}

/**
 * Mapea CASH -> acc_cash_1 y TRANSFER_QR -> acc_bank_1.
 * No confía en accountId enviado por el cliente.
 */
function resolveTreasuryAccountId($method) {
    $canonical = normalizePaymentMethod($method);
    if ($canonical === 'CASH') return 'acc_cash_1';
    if ($canonical === 'TRANSFER_QR') return 'acc_bank_1';
    return null;
}

/**
 * Calcula el estado de pago en el servidor con redondeo a 2 decimales.
 * PAID: saldo 0. PARTIAL: pagó algo pero queda saldo. PENDING: no pagó.
 */
function computePaymentState($cost, $paidAmount) {
    $cost = round((float)$cost, 2);
    $paid = round((float)$paidAmount, 2);
    if ($paid < 0) $paid = 0;
    $balance = round(max(0, $cost - $paid), 2);

    if ($cost <= 0 || $paid >= round($cost - 0.005, 2)) {
        $status = 'PAID';
    } elseif ($paid > 0) {
        $status = 'PARTIAL';
    } else {
        $status = 'PENDING';
    }

    return [
        'status' => $status,
        'cost' => $cost,
        'paid' => $paid,
        'balance' => $balance
    ];
}

function treasuryRef($movement) {
    return (string)($movement['referenceId'] ?? $movement['reference_id'] ?? '');
}

function treasuryAccountId($movement) {
    return (string)($movement['accountId'] ?? $movement['account_id'] ?? '');
}

function treasuryAmount($movement) {
    return round((float)($movement['amount'] ?? 0), 2);
}

function treasuryType($movement) {
    return strtoupper((string)($movement['type'] ?? ''));
}

function treasuryMeta($movement) {
    $meta = $movement['meta'] ?? [];
    if (is_string($meta)) {
        $decoded = json_decode($meta, true);
        $meta = is_array($decoded) ? $decoded : [];
    }
    return is_array($meta) ? $meta : [];
}

class TransactSafeDatabase {
    private $lockHeld = false;
    private $filePath;
    private $lockPath;
    private $data = [];
    private $lockHandle = null;
    private $inTransaction = false;
    private $snapshotData = null;

    public function __construct($filePath = null, $lockPath = null) {
        $this->filePath = $filePath ?: (__DIR__ . '/data_store.json');
        $this->lockPath = $lockPath ?: (__DIR__ . '/data_store.lock');
        $this->load();
    }

    public function getFilePath() {
        return $this->filePath;
    }

    private function acquireLock($exclusive = true) {
        if ($this->lockHandle === null) {
            $this->lockHandle = fopen($this->lockPath, 'c+');
            $this->lockHeld = false;
        }
        if ($this->lockHandle && !$this->lockHeld) {
            $mode = $exclusive ? LOCK_EX : LOCK_SH;
            flock($this->lockHandle, $mode);
            $this->lockHeld = true;
        }
    }

    private function releaseLock() {
        if ($this->lockHandle && !$this->inTransaction) {
            flock($this->lockHandle, LOCK_UN);
            fclose($this->lockHandle);
            $this->lockHandle = null;
            $this->lockHeld = false;
        }
    }

    public function beginTransaction() {
        // Re-entrant: no anidar locks ni snapshots
        if ($this->inTransaction) {
            return true;
        }
        $this->acquireLock(true);
        $this->inTransaction = true;
        // Reload fresh data from disk under exclusive lock
        $this->loadFromDisk();
        // Create in-memory snapshot for rollback capability
        $this->snapshotData = unserialize(serialize($this->data));
        return true;
    }

    public function commit() {
        if (!$this->inTransaction) return false;
        $this->saveToDisk();
        $this->inTransaction = false;
        $this->snapshotData = null;
        $this->releaseLock();
        return true;
    }

    public function rollBack() {
        if (!$this->inTransaction) return false;
        if ($this->snapshotData !== null) {
            $this->data = $this->snapshotData;
        }
        $this->inTransaction = false;
        $this->snapshotData = null;
        $this->releaseLock();
        return true;
    }

    private function loadFromDisk() {
        if (!file_exists($this->filePath)) {
            $this->data = $this->getSeedData();
            $this->saveToDisk();
        } else {
            $content = file_get_contents($this->filePath);
            $decoded = json_decode($content, true);
            $this->data = is_array($decoded) ? $decoded : $this->getSeedData();
        }
        $this->ensureCoreCollections();
    }

    private function load() {
        // Dentro de una transacción usamos el snapshot en memoria para no
        // degradar el lock exclusivo ni recargar datos a mitad de la operación.
        if ($this->inTransaction) {
            return;
        }
        $this->acquireLock(false);
        $this->loadFromDisk();
        $this->releaseLock();
    }

    public function save() {
        if ($this->inTransaction) {
            return; // Will save atomically upon commit()
        }
        $this->acquireLock(true);
        $this->saveToDisk();
        $this->releaseLock();
    }

    private function saveToDisk() {
        $json = json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        // El archivo temporal se crea junto al destino para que el rename/copy
        // sea atómico incluso cuando se usa una ruta alternativa (tests).
        $tmpFile = dirname($this->filePath) . '/data_store_' . uniqid('', true) . '.tmp';
        file_put_contents($tmpFile, $json);
        if (file_exists($tmpFile)) {
            // Atomic rename/replace
            if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                copy($tmpFile, $this->filePath);
                @unlink($tmpFile);
            } else {
                rename($tmpFile, $this->filePath);
            }
        }
    }

    private function ensureCoreCollections() {
        $seeds = $this->getSeedData();
        foreach ($seeds as $key => $val) {
            if (!isset($this->data[$key])) {
                $this->data[$key] = $val;
            }
        }
    }

    public function getCollection($name) {
        if ($this->inTransaction) {
            return $this->data[$name] ?? [];
        }
        $this->load();
        return $this->data[$name] ?? [];
    }

    public function getAll($name) {
        return $this->getCollection($name);
    }

    public function insert($collection, $item) {
        $autoTx = !$this->inTransaction;
        if ($autoTx) $this->beginTransaction();

        if (!isset($this->data[$collection])) {
            $this->data[$collection] = [];
        }
        $this->data[$collection][] = $item;

        if ($autoTx) $this->commit();
        return $item;
    }

    public function update($collection, $id, $updates) {
        $autoTx = !$this->inTransaction;
        if ($autoTx) $this->beginTransaction();

        if (!isset($this->data[$collection])) {
            if ($autoTx) $this->rollBack();
            return false;
        }

        foreach ($this->data[$collection] as &$item) {
            if (($item['id'] ?? '') === $id) {
                $item = array_merge($item, $updates);
                if ($autoTx) $this->commit();
                return $item;
            }
        }

        if ($autoTx) $this->rollBack();
        return false;
    }

    public function delete($collection, $id) {
        $autoTx = !$this->inTransaction;
        if ($autoTx) $this->beginTransaction();

        if (!isset($this->data[$collection])) {
            if ($autoTx) $this->rollBack();
            return false;
        }

        $this->data[$collection] = array_values(array_filter($this->data[$collection], function($item) use ($id) {
            return ($item['id'] ?? '') !== $id;
        }));

        if ($autoTx) $this->commit();
        return true;
    }

    public function findById($collection, $id) {
        foreach ($this->getCollection($collection) as $item) {
            if (($item['id'] ?? '') === $id) return $item;
        }
        return null;
    }

    public function findOneBy($collection, $key, $value) {
        foreach ($this->getCollection($collection) as $item) {
            if (($item[$key] ?? '') === $value) return $item;
        }
        return null;
    }

    public function clearCollection($collection) {
        $autoTx = !$this->inTransaction;
        if ($autoTx) $this->beginTransaction();
        $this->data[$collection] = [];
        if ($autoTx) $this->commit();
    }

    public function ensureSoftDeleteColumn() {
        // JSON storage supports dynamic keys; nothing to do
        return true;
    }

    /**
     * ==========================================
     * AUDIT TRAIL ENGINE (INMUTABLE LOGS)
     * ==========================================
     */
    public function logAudit($entity, $entityId, $action, $oldValue = null, $newValue = null, $userId = null, $meta = []) {
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        if (str_contains($ip, ',')) {
            $ip = trim(explode(',', $ip)[0]);
        }

        $user = $userId ? $this->findById('users', $userId) : null;
        if (!$user) {
            $users = $this->data['users'] ?? [];
            $user = $users[0] ?? ['id' => 'usr-admin-1', 'name' => 'Dr. Jorge Valenzuela'];
        }

        $logEntry = [
            'id' => 'aud_' . bin2hex(random_bytes(8)),
            'timestamp' => date('c'),
            'userId' => $user['id'] ?? ($userId ?? 'system'),
            'userName' => $user['name'] ?? 'Usuario del Sistema',
            'ip' => $ip,
            'entity' => strtoupper($entity), // 'PATIENT', 'BUDGET', 'APPOINTMENT', 'PAYMENT', 'INVENTORY', 'AUTH', 'TREASURY'
            'entityId' => (string)$entityId,
            'action' => strtoupper($action), // 'CREATE', 'UPDATE', 'DELETE', 'LOGIN', 'LOGOUT', 'PAYMENT', 'REVERSAL'
            'diff' => [
                'old' => $oldValue,
                'new' => $newValue
            ],
            'meta' => $meta
        ];

        $autoTx = !$this->inTransaction;
        if ($autoTx) $this->beginTransaction();

        if (!isset($this->data['audit_logs'])) {
            $this->data['audit_logs'] = [];
        }
        array_unshift($this->data['audit_logs'], $logEntry);

        // Cap at 2000 records to prevent memory bloating while keeping extensive history
        if (count($this->data['audit_logs']) > 2000) {
            $this->data['audit_logs'] = array_slice($this->data['audit_logs'], 0, 2000);
        }

        if ($autoTx) $this->commit();
        return $logEntry;
    }

    public function getAuditLogs($limit = 100, $entity = null) {
        $logs = $this->getCollection('audit_logs');
        if ($entity) {
            $logs = array_values(array_filter($logs, fn($l) => ($l['entity'] ?? '') === strtoupper($entity)));
        }
        return array_slice($logs, 0, (int)$limit);
    }

    /**
     * ==========================================
     * TREASURY & ACCOUNTING LEDGER ENGINE
     * ==========================================
     */
    public function recordTreasuryMovement($accountId, $amount, $type, $concept, $referenceId = null, $patientId = null, $meta = []) {
        $amount = round((float)$amount, 2);
        if ($amount <= 0) return false;

        $autoTx = !$this->inTransaction;
        if ($autoTx) $this->beginTransaction();

        $accounts = &$this->data['treasury_accounts'];
        $targetAccount = null;
        foreach ($accounts as &$acc) {
            if (($acc['id'] ?? '') === $accountId) {
                $targetAccount = &$acc;
                break;
            }
        }

        if (!$targetAccount) {
            if ($autoTx) $this->rollBack();
            throw new InvalidArgumentException('Cuenta de tesorería no válida: ' . $accountId);
        }

        $type = strtoupper($type); // 'INCOME' | 'EXPENSE' | 'REFUND'
        if ($type === 'INCOME') {
            $targetAccount['balance'] = (float)($targetAccount['balance'] ?? 0) + $amount;
        } else {
            $targetAccount['balance'] = (float)($targetAccount['balance'] ?? 0) - $amount;
        }

        $newBalance = $targetAccount['balance'];

        $receiptNumber = !empty($meta['receiptNumber']) ? $meta['receiptNumber'] : (
            ($type === 'INCOME' ? 'REC-' : 'EGR-') . date('Ymd') . '-' . substr(strtoupper(bin2hex(random_bytes(2))), 0, 4)
        );

        $movement = [
            'id' => 'mov_' . bin2hex(random_bytes(8)),
            'timestamp' => date('c'),
            'accountId' => $accountId,
            'accountName' => $targetAccount['name'],
            'amount' => $amount,
            'type' => $type,
            'concept' => $concept,
            'category' => $meta['category'] ?? ($type === 'INCOME' ? 'Ingreso General' : 'Gasto Operativo'),
            'personName' => $meta['personName'] ?? ($type === 'INCOME' ? 'Paciente / Cliente' : 'Proveedor / Beneficiario'),
            'identification' => $meta['identification'] ?? '',
            'paymentMethod' => $meta['paymentMethod'] ?? 'Efectivo',
            'receiptNumber' => $receiptNumber,
            'notes' => $meta['notes'] ?? '',
            'registeredBy' => $meta['registeredBy'] ?? 'Admin',
            'referenceId' => $referenceId,
            'patientId' => $patientId,
            'balanceAfter' => $newBalance,
            'meta' => $meta
        ];

        if (!isset($this->data['treasury_movements'])) {
            $this->data['treasury_movements'] = [];
        }
        array_unshift($this->data['treasury_movements'], $movement);

        // Also record in audit log
        $this->logAudit('TREASURY', $movement['id'], 'PAYMENT', null, $movement, null, [
            'accountId' => $accountId,
            'amount' => $amount,
            'type' => $type
        ]);

        if ($autoTx) $this->commit();
        return $movement;
    }

    public function getTreasuryAccounts() {
        return $this->getCollection('treasury_accounts');
    }

    public function getTreasuryMovements($limit = 100, $accountId = null) {
        $movs = $this->getCollection('treasury_movements');
        if ($accountId) {
            $movs = array_values(array_filter($movs, fn($m) => ($m['accountId'] ?? '') === $accountId));
        }
        return array_slice($movs, 0, (int)$limit);
    }

    public function recordCashClosure($accountId, $countedAmount, $notes = '', $closedBy = null) {
        $countedAmount = round((float)$countedAmount, 2);
        if ($countedAmount < 0) {
            throw new InvalidArgumentException('El monto contado no puede ser negativo');
        }
        $autoTx = !$this->inTransaction;
        if ($autoTx) $this->beginTransaction();

        $accounts = &$this->data['treasury_accounts'];
        $targetAccount = null;
        foreach ($accounts as &$acc) {
            if ($acc['id'] === $accountId) {
                $targetAccount = &$acc;
                break;
            }
        }

        if (!$targetAccount) {
            if ($autoTx) $this->rollBack();
            throw new InvalidArgumentException('Cuenta de tesorería no válida: ' . $accountId);
        }

        $countedAmount = round($countedAmount, 2);
        $expectedBalance = round((float)($targetAccount['balance'] ?? 0), 2);
        $difference = round($countedAmount - $expectedBalance, 2);

        $status = 'CUADRADO';
        if ($difference > 0) $status = 'SOBRANTE';
        elseif ($difference < 0) $status = 'FALTANTE';

        $closure = [
            'id' => 'cls_' . bin2hex(random_bytes(8)),
            'timestamp' => date('c'),
            'date' => date('Y-m-d'),
            'time' => date('H:i:s'),
            'accountId' => $accountId,
            'accountName' => $targetAccount['name'],
            'expectedBalance' => $expectedBalance,
            'countedAmount' => $countedAmount,
            'difference' => $difference,
            'status' => $status,
            'notes' => trim($notes),
            'closedBy' => $closedBy ?? 'Dr. Jorge Valenzuela'
        ];

        if (!isset($this->data['treasury_closures'])) {
            $this->data['treasury_closures'] = [];
        }
        array_unshift($this->data['treasury_closures'], $closure);

        // Audit log for cash closure
        $this->logAudit('TREASURY', $closure['id'], 'CASH_CLOSURE', [
            'expectedBalance' => $expectedBalance
        ], [
            'countedAmount' => $countedAmount,
            'difference' => $difference,
            'status' => $status
        ], null, ['accountId' => $accountId, 'notes' => $notes]);

        if ($autoTx) $this->commit();
        return $closure;
    }

    public function getTreasuryClosures($limit = 100, $accountId = null) {
        $closures = $this->getCollection('treasury_closures');
        if ($accountId) {
            $closures = array_values(array_filter($closures, fn($c) => ($c['accountId'] ?? '') === $accountId));
        }
        return array_slice($closures, 0, (int)$limit);
    }

    /**
     * Registra un movimiento de tesorería de forma idempotente por referenceId.
     * Devuelve ['movement' => [...], 'created' => bool].
     * Bajo flock el chequeo + inserción ocurre dentro del lock exclusivo.
     */
    public function recordTreasuryMovementIdempotent($accountId, $amount, $type, $concept, $referenceId = null, $patientId = null, $meta = []) {
        $autoTx = !$this->inTransaction;
        if ($autoTx) $this->beginTransaction();

        try {
            if (!empty($referenceId)) {
                $existing = $this->findTreasuryMovementByReference($referenceId);
                if ($existing) {
                    if ($autoTx) $this->commit();
                    return ['movement' => $existing, 'created' => false];
                }
            }
            $movement = $this->recordTreasuryMovement($accountId, $amount, $type, $concept, $referenceId, $patientId, $meta);
            if ($autoTx) $this->commit();
            return ['movement' => $movement, 'created' => true];
        } catch (Throwable $e) {
            if ($autoTx) $this->rollBack();
            throw $e;
        }
    }

    public function findTreasuryMovementByReference($referenceId) {
        if ($referenceId === null || $referenceId === '') return null;
        if (!$this->inTransaction) {
            $this->load();
        }
        foreach (($this->data['treasury_movements'] ?? []) as $mov) {
            if (treasuryRef($mov) === (string)$referenceId) {
                return $mov;
            }
        }
        return null;
    }

    /**
     * Map payment method string to treasury account ID
     */
    public function resolveAccountIdByMethod($methodName) {
        return resolveTreasuryAccountId($methodName);
    }

    /**
     * Recalculate & validate budget calculations on the server side
     */
    public static function recalculateBudgetTotals($items, $discountPercent) {
        $subtotal = 0;
        $cleanItems = [];
        if (is_array($items)) {
            foreach ($items as $item) {
                $cant = max(1, (int)($item['cant'] ?? 1));
                $precio = max(0, (float)($item['precio'] ?? 0));
                $sub = round($cant * $precio, 2);
                $subtotal += $sub;
                $cleanItems[] = [
                    'pieza' => trim($item['pieza'] ?? ''),
                    'desc' => trim($item['desc'] ?? ''),
                    'cant' => $cant,
                    'precio' => $precio,
                    'subtotal' => $sub
                ];
            }
        }
        $discountPct = max(0, min(100, (float)$discountPercent));
        $discountAmount = round($subtotal * ($discountPct / 100), 2);
        $total = max(0, round($subtotal - $discountAmount, 2));

        return [
            'items' => $cleanItems,
            'subtotal' => $subtotal,
            'discountPercent' => $discountPct,
            'discountAmount' => $discountAmount,
            'total' => $total
        ];
    }

    private function getSeedData() {
        return [
            'users' => [
                [
                    'id' => 'usr-admin-1',
                    'username' => 'admin',
                    'password' => password_hash('admin123', PASSWORD_DEFAULT),
                    'name' => 'Dr. Jorge Valenzuela',
                    'role' => 'admin',
                    'email' => 'contacto@consultorios.pro',
                    'phone' => '+593991234567',
                    'license_code' => 'MSP-10293',
                    'appearance' => [
                        'theme' => 'light',
                        'fontSize' => 'normal',
                        'calendarView' => 'week'
                    ]
                ],
                [
                    'id' => 'usr-secretaria-1',
                    'username' => 'secretaria',
                    'password' => password_hash('secretaria123', PASSWORD_DEFAULT),
                    'name' => 'Ana Secretaria',
                    'role' => 'secretaria',
                    'email' => 'secretaria@consultorios.pro',
                    'phone' => '+593991111111',
                    'appearance' => ['theme' => 'light', 'fontSize' => 'normal', 'calendarView' => 'week']
                ],
                [
                    'id' => 'usr-recepcion-1',
                    'username' => 'recepcion',
                    'password' => password_hash('recepcion123', PASSWORD_DEFAULT),
                    'name' => 'Recepción Consultorio',
                    'role' => 'recepcion',
                    'email' => 'recepcion@consultorios.pro',
                    'phone' => '+593992222222',
                    'appearance' => ['theme' => 'light', 'fontSize' => 'normal', 'calendarView' => 'week']
                ],
                [
                    'id' => 'usr-medico-1',
                    'username' => 'medico',
                    'password' => password_hash('medico123', PASSWORD_DEFAULT),
                    'name' => 'Dr. Juan Carlos Gómez',
                    'role' => 'medico',
                    'email' => 'juancarlos@consultorios.pro',
                    'phone' => '+593991234567',
                    'license_code' => 'MSP-10293',
                    'appearance' => ['theme' => 'light', 'fontSize' => 'normal', 'calendarView' => 'week']
                ],
                [
                    'id' => 'usr-odontologo-1',
                    'username' => 'odontologo',
                    'password' => password_hash('odontologo123', PASSWORD_DEFAULT),
                    'name' => 'Dr. Odontólogo Test',
                    'role' => 'odontologo',
                    'email' => 'odontologo@consultorios.pro',
                    'license_code' => 'OD-12345',
                    'appearance' => ['theme' => 'light', 'fontSize' => 'normal', 'calendarView' => 'week']
                ]
            ],
            'professionals' => [
                [
                    'id' => 'prof-378c0d79a7',
                    'name' => 'Dr. Juan Carlos Gómez',
                    'specialty' => 'Odontología General',
                    'email' => 'juancarlos@consultorios.pro',
                    'phone' => '+593991234567',
                    'color' => '#3b82f6',
                    'slot_minutes' => 30,
                    'start_time' => '08:00',
                    'end_time' => '20:00',
                    'work_days' => '1,2,3,4,5',
                    'active' => 1
                ]
            ],
            'patients' => [
                [
                    'id' => 'pat-101',
                    'hcNumber' => 'ND-0001',
                    'name' => 'María Rodríguez',
                    'dni' => '35123456',
                    'phone' => '+593995551234',
                    'email' => 'maria.rodriguez@email.com',
                    'birthdate' => '1990-05-14',
                    'health_insurance' => 'Particular',
                    'affiliate_number' => '884920192',
                    'notes' => 'Paciente con antecedentes de hipertensión controlada.',
                    'allergies' => 'Penicilina'
                ]
            ],
            'appointments' => [
                [
                    'id' => 'apt-sample-1',
                    'patient_id' => 'pat-101',
                    'patient_name' => 'María Rodríguez',
                    'patient_phone' => '+593995551234',
                    'patient_email' => 'maria.rodriguez@email.com',
                    'professional_id' => 'prof-378c0d79a7',
                    'date' => date('Y-m-d'),
                    'time' => '10:00',
                    'duration' => 30,
                    'reason' => 'Control semestral y limpieza',
                    'status' => 'Confirmado',
                    'cost' => 15000,
                    'payments' => [],
                    'observation' => 'Paciente puntual'
                ]
            ],
            'treasury_accounts' => [
                [
                    'id' => 'acc_cash_1',
                    'name' => 'Caja General (Efectivo)',
                    'type' => 'ASSET',
                    'balance' => 0.00,
                    'currency' => 'ARS'
                ],
                [
                    'id' => 'acc_bank_1',
                    'name' => 'Banco Galicia (CBU / Transferencias)',
                    'type' => 'ASSET',
                    'balance' => 0.00,
                    'currency' => 'ARS'
                ],
            ],
            'treasury_movements' => [],
            'treasury_closures' => [],
            'payment_plans' => [],
            'payment_plan_payments' => [],
            'audit_logs' => [],
            'inventory' => [
                [
                    'id' => 'inv-1',
                    'code' => 'INS-001',
                    'name' => 'Anestesia Dental 2% Cartuchos x50',
                    'category' => 'Anestésicos',
                    'stock' => 18,
                    'min_stock' => 5,
                    'unit' => 'cajas',
                    'cost_price' => 4500,
                    'sale_price' => 6000,
                    'expiry_date' => '2027-12-31',
                    'location' => 'Gabinete 1 - Cajón 2'
                ],
                [
                    'id' => 'inv-2',
                    'code' => 'INS-002',
                    'name' => 'Guantes de Látex Talle M x100',
                    'category' => 'Descartables',
                    'stock' => 4,
                    'min_stock' => 8,
                    'unit' => 'cajas',
                    'cost_price' => 3200,
                    'sale_price' => 4000,
                    'expiry_date' => '2028-06-30',
                    'location' => 'Depósito Central'
                ],
                [
                    'id' => 'inv-3',
                    'code' => 'INS-003',
                    'name' => 'Resina Compuesta A2 Fotocurable',
                    'category' => 'Restauración',
                    'stock' => 12,
                    'min_stock' => 3,
                    'unit' => 'jeringas',
                    'cost_price' => 8900,
                    'sale_price' => 12000,
                    'expiry_date' => '2027-04-15',
                    'location' => 'Gabinete 2 - Estante A'
                ]
            ],
            'notifications' => [
                [
                    'id' => 'notif-1',
                    'title' => 'Bienvenido a Consultorios.pro',
                    'message' => 'Sistema inicializado correctamente con todos los módulos activos.',
                    'type' => 'info',
                    'is_read' => 0,
                    'created_at' => date('Y-m-d H:i')
                ]
            ],
            'inventory_movements' => []
        ];
    }
}

// Backward-compatible class alias
class JsonDatabase extends TransactSafeDatabase {}

/**
 * ==========================================================
 * MOTOR PERSISTENTE MYSQL / MARIADB CON PDO (ACID COMPLIANT)
 * ==========================================================
 */
class MySQLDatabase {
    private $pdo;
    private $inTransaction = false;

    // Campos que se almacenan como JSON estructurado en MySQL
    private $jsonFields = [
        'schedule', 'emergency_block', 'history_entries', 'odontogram_data',
        'attachments', 'diff', 'meta', 'clinicalHistory', 'clinicalNotes', 'treatmentPlans',
        'budgets', 'items', 'payments', 'installments', 'cost_adjustments', 'appearance'
    ];

    public function __construct($host = null, $port = null, $dbname = null, $user = null, $pass = null) {
        $host = $host ?: (getenv('DB_HOST') ?: '127.0.0.1');
        $port = $port ?: (getenv('DB_PORT') ?: '3306');
        $dbname = $dbname ?: (getenv('DB_NAME') ?: 'doctor2_pro');
        $user = $user ?: (getenv('DB_USER') ?: 'root');
        $pass = $pass !== null ? $pass : (getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');

        $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
        ];

        // Soporte SSL para bases en la nube (TiDB Cloud requiere conexión segura)
        $ssl = getenv('DB_SSL');
        $isCloudHost = false;
        $dbHost = getenv('DB_HOST') ?: '';
        if (str_contains($dbHost, 'tidbcloud') || str_contains($dbHost, 'aiven') || str_contains($dbHost, 'planetscale')) {
            $isCloudHost = true;
        }
        if ($ssl === 'true' || $ssl === '1' || $isCloudHost) {
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
        }

        $this->pdo = new PDO($dsn, $user, $pass, $options);
    }

    public function beginTransaction() {
        if (!$this->inTransaction) {
            $this->pdo->beginTransaction();
            $this->inTransaction = true;
        }
        return true;
    }

    public function commit() {
        if ($this->inTransaction) {
            $this->pdo->commit();
            $this->inTransaction = false;
        }
        return true;
    }

    public function rollBack() {
        if ($this->inTransaction) {
            $this->pdo->rollBack();
            $this->inTransaction = false;
        }
        return true;
    }

    private function sanitizeTableName($collection) {
        return preg_replace('/[^a-zA-Z0-9_]/', '', $collection);
    }

    private function processRowFromDb($row) {
        if (!$row || !is_array($row)) return $row;
        foreach ($this->jsonFields as $field) {
            if (isset($row[$field]) && is_string($row[$field])) {
                $decoded = json_decode($row[$field], true);
                if ($decoded !== null || $row[$field] === 'null') {
                    $row[$field] = $decoded;
                }
            }
        }
        return $row;
    }

    private function processItemForDb($item) {
        if (!is_array($item)) return $item;
        foreach ($this->jsonFields as $field) {
            if (isset($item[$field]) && !is_string($item[$field])) {
                $item[$field] = json_encode($item[$field], JSON_UNESCAPED_UNICODE);
            }
        }
        return $item;
    }

    public function getCollection($name) {
        $table = $this->sanitizeTableName($name);
        try {
            $stmt = $this->pdo->query("SELECT * FROM `{$table}`");
            $rows = $stmt->fetchAll();
            return array_map([$this, 'processRowFromDb'], $rows);
        } catch (Exception $e) {
            return [];
        }
    }

    public function findById($collection, $id) {
        $table = $this->sanitizeTableName($collection);
        $stmt = $this->pdo->prepare("SELECT * FROM `{$table}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? $this->processRowFromDb($row) : null;
    }

    public function findOneBy($collection, $key, $value) {
        $table = $this->sanitizeTableName($collection);
        $key = preg_replace('/[^a-zA-Z0-9_]/', '', $key);
        $stmt = $this->pdo->prepare("SELECT * FROM `{$table}` WHERE `{$key}` = :val LIMIT 1");
        $stmt->execute([':val' => $value]);
        $row = $stmt->fetch();
        return $row ? $this->processRowFromDb($row) : null;
    }

    public function insert($collection, $item) {
        $table = $this->sanitizeTableName($collection);
        if (empty($item['id'])) {
            $item['id'] = $collection . '_' . bin2hex(random_bytes(6));
        }

        $processed = $this->processItemForDb($item);
        $keys = array_keys($processed);
        $fields = '`' . implode('`, `', $keys) . '`';
        $placeholders = ':' . implode(', :', $keys);

        $sql = "INSERT INTO `{$table}` ({$fields}) VALUES ({$placeholders})";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($processed);

        return $item;
    }

    public function update($collection, $id, $updates) {
        $table = $this->sanitizeTableName($collection);
        $existing = $this->findById($collection, $id);
        if (!$existing) return false;

        $merged = array_merge($existing, $updates);
        $processed = $this->processItemForDb($merged);
        unset($processed['id']); // Do not update primary key

        $setParts = [];
        $params = [':id' => $id];
        foreach ($processed as $k => $v) {
            $cleanK = preg_replace('/[^a-zA-Z0-9_]/', '', $k);
            $setParts[] = "`{$cleanK}` = :{$cleanK}";
            $params[":{$cleanK}"] = $v;
        }

        if (empty($setParts)) return $merged;

        $sql = "UPDATE `{$table}` SET " . implode(', ', $setParts) . " WHERE `id` = :id";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $merged;
    }

    public function delete($collection, $id) {
        $table = $this->sanitizeTableName($collection);
        $stmt = $this->pdo->prepare("DELETE FROM `{$table}` WHERE `id` = :id");
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public function clearCollection($collection) {
        $table = $this->sanitizeTableName($collection);
        $this->pdo->exec("DELETE FROM `{$table}`");
    }

    public function ensureSoftDeleteColumn() {
        try {
            $this->pdo->exec("ALTER TABLE `appointments` ADD COLUMN IF NOT EXISTS `deleted_at` DATETIME NULL");
        } catch (Exception $e) {
            // Column may already exist or ALTER not supported; ignore
        }
        return true;
    }

    public function logAudit($entity, $entityId, $action, $oldValue = null, $newValue = null, $userId = null, $meta = []) {
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        if (str_contains($ip, ',')) {
            $ip = trim(explode(',', $ip)[0]);
        }

        $logEntry = [
            'id' => 'aud_' . bin2hex(random_bytes(8)),
            'timestamp' => date('Y-m-d H:i:s'),
            'user_id' => $userId ?: 'usr-admin-1',
            'user_name' => 'Usuario del Sistema',
            'ip' => $ip,
            'entity' => strtoupper($entity),
            'entity_id' => (string)$entityId,
            'action' => strtoupper($action),
            'diff' => json_encode(['old' => $oldValue, 'new' => $newValue], JSON_UNESCAPED_UNICODE),
            'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)
        ];

        try {
            $stmt = $this->pdo->prepare("INSERT INTO `audit_logs` (`id`, `timestamp`, `user_id`, `user_name`, `ip`, `entity`, `entity_id`, `action`, `diff`, `meta`) VALUES (:id, :timestamp, :user_id, :user_name, :ip, :entity, :entity_id, :action, :diff, :meta)");
            $stmt->execute($logEntry);
        } catch (Exception $e) {}

        return $logEntry;
    }

    public function getAuditLogs($limit = 100, $entity = null) {
        $sql = "SELECT * FROM `audit_logs`";
        $params = [];
        if ($entity) {
            $sql .= " WHERE `entity` = :entity";
            $params[':entity'] = strtoupper($entity);
        }
        $sql .= " ORDER BY `timestamp` DESC LIMIT " . (int)$limit;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map([$this, 'processRowFromDb'], $stmt->fetchAll());
    }

    public function recordTreasuryMovement($accountId, $amount, $type, $concept, $referenceId = null, $patientId = null, $meta = []) {
        $amount = round((float)$amount, 2);
        if ($amount <= 0) return false;

        $autoTx = !$this->inTransaction;
        if ($autoTx) $this->beginTransaction();

        try {
            $accRow = $this->findById('treasury_accounts', $accountId);
            if (!$accRow) {
                throw new InvalidArgumentException('Cuenta de tesorería no válida: ' . $accountId);
            }

            $type = strtoupper($type); // INCOME | EXPENSE | REFUND
            $signed = ($type === 'INCOME') ? $amount : (-1 * $amount);
            // Saldo proyectado para el comprobante. El UPDATE real se ejecuta
            // después del INSERT para que una clave duplicada no mueva dinero.
            $newBalance = round((float)($accRow['balance'] ?? 0) + $signed, 2);

            $receiptNumber = !empty($meta['receiptNumber']) ? $meta['receiptNumber'] : (
                ($type === 'INCOME' ? 'REC-' : 'EGR-') . date('Ymd') . '-' . substr(strtoupper(bin2hex(random_bytes(2))), 0, 4)
            );

            $movement = [
                'id' => 'mov_' . bin2hex(random_bytes(8)),
                'account_id' => $accountId,
                'type' => $type,
                'amount' => $amount,
                'category' => $meta['category'] ?? ($type === 'INCOME' ? 'Ingreso General' : 'Gasto Operativo'),
                'description' => $concept,
                'patient_id' => $patientId,
                'payment_method' => $meta['paymentMethod'] ?? 'Efectivo',
                'date' => date('Y-m-d H:i:s'),
                'created_by' => $meta['registeredBy'] ?? 'Admin',
                'person_name' => $meta['personName'] ?? null,
                'identification' => $meta['identification'] ?? null,
                'reference_id' => $referenceId,
                'receipt_number' => $receiptNumber,
                'notes' => $meta['notes'] ?? ($meta['note'] ?? null),
                'meta' => $meta,
                'balance_after' => $newBalance
            ];

            // 1) Insertar el movimiento. Si reference_id está duplicado, la
            //    excepción ocurre ANTES de tocar el saldo de la cuenta.
            $stmt = $this->pdo->prepare("INSERT INTO `treasury_movements` (`id`, `account_id`, `type`, `amount`, `category`, `description`, `patient_id`, `payment_method`, `date`, `created_by`, `person_name`, `identification`, `reference_id`, `receipt_number`, `notes`, `meta`, `balance_after`) VALUES (:id, :account_id, :type, :amount, :category, :description, :patient_id, :payment_method, :date, :created_by, :person_name, :identification, :reference_id, :receipt_number, :notes, :meta, :balance_after)");
            $stmt->execute($this->processItemForDb($movement));

            // 2) Recién ahora mover el saldo (INCOME suma, EXPENSE/REFUND resta).
            $stmt = $this->pdo->prepare("UPDATE `treasury_accounts` SET `balance` = `balance` + :delta WHERE `id` = :acc");
            $stmt->execute([':delta' => $signed, ':acc' => $accountId]);

            // 3) Ajustar balance_after al valor real escrito (concurrencia).
            $acc = $this->findById('treasury_accounts', $accountId);
            $actualBalance = $acc ? (float)$acc['balance'] : $newBalance;
            $stmt = $this->pdo->prepare("UPDATE `treasury_movements` SET `balance_after` = :bal WHERE `id` = :id");
            $stmt->execute([':bal' => $actualBalance, ':id' => $movement['id']]);
            $movement['balance_after'] = $actualBalance;

            if ($autoTx) $this->commit();
            return $this->processTreasuryMovementRow($movement);
        } catch (Throwable $e) {
            if ($autoTx) $this->rollBack();
            throw $e;
        }
    }

    public function recordTreasuryMovementIdempotent($accountId, $amount, $type, $concept, $referenceId = null, $patientId = null, $meta = []) {
        $autoTx = !$this->inTransaction;
        if ($autoTx) $this->beginTransaction();

        try {
            if (!empty($referenceId)) {
                $stmt = $this->pdo->prepare("SELECT * FROM `treasury_movements` WHERE `reference_id` = :ref LIMIT 1");
                $stmt->execute([':ref' => $referenceId]);
                $existing = $stmt->fetch();
                if ($existing) {
                    if ($autoTx) $this->commit();
                    return ['movement' => $this->processTreasuryMovementRow($existing), 'created' => false];
                }
            }

            $movement = $this->recordTreasuryMovement($accountId, $amount, $type, $concept, $referenceId, $patientId, $meta);
            if ($autoTx) $this->commit();
            return ['movement' => $movement, 'created' => true];
        } catch (PDOException $e) {
            // Carrera: otro request insertó el mismo reference_id (índice único)
            if (!empty($referenceId) && ($e->getCode() === '23000' || str_contains($e->getMessage(), 'Duplicate'))) {
                // Lectura actual (no snapshot) para ver la fila que acaba de
                // commitear la otra transacción.
                $stmt = $this->pdo->prepare("SELECT * FROM `treasury_movements` WHERE `reference_id` = :ref LIMIT 1 FOR UPDATE");
                $stmt->execute([':ref' => $referenceId]);
                $existing = $stmt->fetch();
                if ($existing) {
                    if ($autoTx) $this->commit();
                    return ['movement' => $this->processTreasuryMovementRow($existing), 'created' => false];
                }
            }
            if ($autoTx) $this->rollBack();
            throw $e;
        } catch (Throwable $e) {
            if ($autoTx) $this->rollBack();
            throw $e;
        }
    }

    public function findTreasuryMovementByReference($referenceId) {
        if ($referenceId === null || $referenceId === '') return null;
        $stmt = $this->pdo->prepare("SELECT * FROM `treasury_movements` WHERE `reference_id` = :ref LIMIT 1");
        $stmt->execute([':ref' => $referenceId]);
        $row = $stmt->fetch();
        return $row ? $this->processRowFromDb($row) : null;
    }

    public function resolveAccountIdByMethod($methodName) {
        return resolveTreasuryAccountId($methodName);
    }

    public function getTreasuryAccounts() {
        return $this->getCollection('treasury_accounts');
    }

    public function getTreasuryMovements($limit = 100, $accountId = null) {
        $sql = "SELECT * FROM `treasury_movements`";
        $params = [];
        if ($accountId) {
            $sql .= " WHERE `account_id` = :acc";
            $params[':acc'] = $accountId;
        }
        $sql .= " ORDER BY `date` DESC LIMIT " . (int)$limit;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map([$this, 'processTreasuryMovementRow'], $stmt->fetchAll());
    }

    /**
     * Adapta la fila MySQL (snake_case) al contrato que consume el frontend
     * y los helpers compartidos (camelCase), sin perder los campos originales.
     */
    private function processTreasuryMovementRow($row) {
        $row = $this->processRowFromDb($row);
        if (!$row) return $row;

        $accountId = $row['accountId'] ?? ($row['account_id'] ?? null);
        $accountName = null;
        if ($accountId) {
            $acc = $this->findById('treasury_accounts', $accountId);
            $accountName = $acc['name'] ?? $accountId;
        }

        return array_merge($row, [
            'accountId' => $accountId,
            'accountName' => $accountName,
            'concept' => $row['concept'] ?? ($row['description'] ?? ''),
            'personName' => $row['personName'] ?? ($row['person_name'] ?? ''),
            'identification' => $row['identification'] ?? '',
            'paymentMethod' => $row['paymentMethod'] ?? ($row['payment_method'] ?? 'Efectivo'),
            'receiptNumber' => $row['receiptNumber'] ?? ($row['receipt_number'] ?? ''),
            'notes' => $row['notes'] ?? '',
            'registeredBy' => $row['registeredBy'] ?? ($row['created_by'] ?? 'Admin'),
            'referenceId' => $row['referenceId'] ?? ($row['reference_id'] ?? null),
            'patientId' => $row['patientId'] ?? ($row['patient_id'] ?? null),
            'balanceAfter' => $row['balanceAfter'] ?? ($row['balance_after'] ?? null),
            'timestamp' => $row['timestamp'] ?? ($row['date'] ?? null)
        ]);
    }

    public function recordCashClosure($accountId, $countedAmount, $notes = '', $closedBy = null) {
        $countedAmount = round((float)$countedAmount, 2);
        if ($countedAmount < 0) {
            throw new InvalidArgumentException('El monto contado no puede ser negativo');
        }
        $autoTx = !$this->inTransaction;
        if ($autoTx) $this->beginTransaction();

        try {
            $acc = $this->findById('treasury_accounts', $accountId);
            if (!$acc) {
                throw new InvalidArgumentException('Cuenta de tesorería no válida: ' . $accountId);
            }
            $expectedBalance = round((float)($acc['balance'] ?? 0), 2);
            $difference = round($countedAmount - $expectedBalance, 2);
            $status = $difference > 0 ? 'SOBRANTE' : ($difference < 0 ? 'FALTANTE' : 'CUADRADO');

            $closure = [
                'id' => 'cls_' . bin2hex(random_bytes(8)),
                'timestamp' => date('Y-m-d H:i:s'),
                'date' => date('Y-m-d'),
                'time' => date('H:i:s'),
                'account_id' => $accountId,
                'account_name' => $acc['name'] ?? $accountId,
                'expected_balance' => $expectedBalance,
                'counted_amount' => $countedAmount,
                'difference' => $difference,
                'status' => $status,
                'notes' => trim($notes),
                'closed_by' => $closedBy ?? 'Admin'
            ];

            $stmt = $this->pdo->prepare("INSERT INTO `treasury_closures` (`id`, `timestamp`, `date`, `time`, `account_id`, `account_name`, `expected_balance`, `counted_amount`, `difference`, `status`, `notes`, `closed_by`) VALUES (:id, :timestamp, :date, :time, :account_id, :account_name, :expected_balance, :counted_amount, :difference, :status, :notes, :closed_by)");
            $stmt->execute($closure);

            if ($autoTx) $this->commit();
            return [
                'id' => $closure['id'],
                'timestamp' => $closure['timestamp'],
                'date' => $closure['date'],
                'time' => $closure['time'],
                'accountId' => $closure['account_id'],
                'accountName' => $closure['account_name'],
                'expectedBalance' => $closure['expected_balance'],
                'countedAmount' => $closure['counted_amount'],
                'difference' => $closure['difference'],
                'status' => $closure['status'],
                'notes' => $closure['notes'],
                'closedBy' => $closure['closed_by']
            ];
        } catch (Throwable $e) {
            if ($autoTx) $this->rollBack();
            throw $e;
        }
    }

    public function getTreasuryClosures($limit = 100, $accountId = null) {
        $sql = "SELECT * FROM `treasury_closures`";
        $params = [];
        if ($accountId) {
            $sql .= " WHERE `account_id` = :acc";
            $params[':acc'] = $accountId;
        }
        $sql .= " ORDER BY `timestamp` DESC LIMIT " . (int)$limit;
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return array_map(function ($c) {
                return [
                    'id' => $c['id'],
                    'timestamp' => $c['timestamp'],
                    'date' => $c['date'],
                    'time' => $c['time'],
                    'accountId' => $c['account_id'],
                    'accountName' => $c['account_name'],
                    'expectedBalance' => $c['expected_balance'],
                    'countedAmount' => $c['counted_amount'],
                    'difference' => $c['difference'],
                    'status' => $c['status'],
                    'notes' => $c['notes'],
                    'closedBy' => $c['closed_by']
                ];
            }, $stmt->fetchAll());
        } catch (Exception $e) {
            return [];
        }
    }

    public function save() {
        // MySQL persiste por statement; no-op por compatibilidad con el contrato JSON.
        return true;
    }
}

/**
 * Factory con detección híbrida automática:
 * 1. Si hay variables de entorno DB_HOST o api/config.php -> Conecta a MySQL / TiDB / Aiven.
 * 2. Si no o falla -> Fallback seguro a TransactSafeDatabase (data_store.json).
 */
function getDatabase() {
    static $db = null;
    if ($db !== null) {
        return $db;
    }

    // 1. Cargar archivo config.php si existe
    $configFile = __DIR__ . '/config.php';
    if (file_exists($configFile)) {
        $cfg = include $configFile;
        if (is_array($cfg)) {
            if (!getenv('DB_HOST') && !empty($cfg['DB_HOST'])) putenv("DB_HOST={$cfg['DB_HOST']}");
            if (!getenv('DB_PORT') && !empty($cfg['DB_PORT'])) putenv("DB_PORT={$cfg['DB_PORT']}");
            if (!getenv('DB_NAME') && !empty($cfg['DB_NAME'])) putenv("DB_NAME={$cfg['DB_NAME']}");
            if (!getenv('DB_USER') && !empty($cfg['DB_USER'])) putenv("DB_USER={$cfg['DB_USER']}");
            if (!getenv('DB_PASS') && isset($cfg['DB_PASS'])) putenv("DB_PASS={$cfg['DB_PASS']}");
            if (!getenv('DB_SSL') && isset($cfg['DB_SSL'])) putenv("DB_SSL=" . ($cfg['DB_SSL'] ? 'true' : 'false'));
        }
    }

    // 2. Intentar conexión MySQL si DB_HOST está configurado
    $host = getenv('DB_HOST') ?: (getenv('MYSQL_HOST') ?: null);
    if ($host && class_exists('PDO')) {
        try {
            $db = new MySQLDatabase($host);
            return $db;
        } catch (Exception $e) {
            error_log("⚠️ [Doctor2_Pro] Error conectando a MySQL ({$host}): " . $e->getMessage() . " -> Usando JSON Fallback.");
        }
    }

    // 3. Fallback a almacenamiento local JSON con lock
    $db = new TransactSafeDatabase();
    return $db;
}


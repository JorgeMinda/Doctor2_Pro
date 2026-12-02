<?php
/**
 * api/treasury.php - Endpoint REST para Tesorería, Cajas, Arqueos, Cierres Diarios y Auditoría.
 *
 * Reglas de permisos:
 *  - Cualquier usuario autenticado puede leer, registrar movimientos manuales
 *    (ingreso/egreso/contra-asiento), hacer arqueos/cierres y consultar auditoría.
 *    No hay distinción por rol: la única condición es tener sesión activa.
 *
 * La cuenta contable NO se recibe desde el cliente: se resuelve en el servidor
 * a partir del medio de pago (CASH -> acc_cash_1, TRANSFER_QR -> acc_bank_1).
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth-guard.php';
requireApiAuth();
$db = getDatabase();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';

// Todos los roles tienen las mismas capacidades. Solo se exige autenticación.
function treasuryCurrentUser($db) {
    $userId = $_SESSION['user_id'] ?? null;
    if (!$userId) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Sesión requerida']);
        exit;
    }
    $user = $db->findById('users', $userId);
    if (!$user) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Usuario no encontrado']);
        exit;
    }
    return $user;
}

function treasuryRole($user) {
    return strtolower((string)($user['role'] ?? ''));
}

function canManageTreasury($user) {
    return is_array($user) && !empty($user);
}

function canViewAudit($user) {
    return is_array($user) && !empty($user);
}

function treasuryAccountExists($db, $accountId) {
    foreach ($db->getCollection('treasury_accounts') as $acc) {
        if (($acc['id'] ?? '') === $accountId) return true;
    }
    return false;
}

if ($method === 'GET') {
    $user = treasuryCurrentUser($db);

    if ($action === 'audit') {
        $entity = $_GET['entity'] ?? null;
        $limit = (int)($_GET['limit'] ?? 100);
        echo json_encode([
            'success' => true,
            'audit_logs' => $db->getAuditLogs($limit, $entity)
        ]);
        exit;
    }

    if ($action === 'accounts' || empty($action)) {
        echo json_encode([
            'success' => true,
            'accounts' => $db->getTreasuryAccounts(),
            'permissions' => [
                'role' => treasuryRole($user),
                'canManage' => canManageTreasury($user),
                'canManualMovements' => canManageTreasury($user),
                'canClosures' => canManageTreasury($user),
                'canAudit' => canViewAudit($user)
            ]
        ]);
        exit;
    }

    if ($action === 'movements') {
        $accountId = $_GET['accountId'] ?? null;
        $limit = max(1, min(500, (int)($_GET['limit'] ?? 100)));
        echo json_encode([
            'success' => true,
            'movements' => $db->getTreasuryMovements($limit, $accountId)
        ]);
        exit;
    }

    if ($action === 'closures') {
        $accountId = $_GET['accountId'] ?? null;
        $limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));
        echo json_encode([
            'success' => true,
            'closures' => $db->getTreasuryClosures($limit, $accountId)
        ]);
        exit;
    }

    echo json_encode([
        'success' => true,
        'accounts' => $db->getTreasuryAccounts(),
        'movements' => $db->getTreasuryMovements(50),
        'closures' => $db->getTreasuryClosures(20),
        'permissions' => [
            'role' => treasuryRole($user),
            'canManage' => canManageTreasury($user),
            'canManualMovements' => canManageTreasury($user),
            'canClosures' => canManageTreasury($user),
            'canAudit' => canViewAudit($user)
        ]
    ]);
    exit;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) $input = [];
    $postAction = $input['action'] ?? $action;

    if ($postAction === 'closure' || $postAction === 'record_closure') {
        $user = treasuryCurrentUser($db);

        $accountId = trim((string)($input['accountId'] ?? 'acc_cash_1'));
        if ($accountId === '' || !treasuryAccountExists($db, $accountId)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Cuenta de tesorería no válida']);
            exit;
        }

        $countedAmount = round((float)($input['countedAmount'] ?? 0), 2);
        if ($countedAmount < 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'El monto contado no puede ser negativo']);
            exit;
        }

        try {
            $closure = $db->recordCashClosure(
                $accountId,
                $countedAmount,
                trim((string)($input['notes'] ?? '')),
                $user['name'] ?? 'Usuario'
            );
            echo json_encode([
                'success' => true,
                'closure' => $closure,
                'message' => 'Arqueo y cierre de caja registrado correctamente'
            ]);
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($postAction === 'movement' || $postAction === 'record_movement' || $postAction === 'add_movement') {
        // Cualquier rol autenticado puede registrar movimientos manuales.
        $user = treasuryCurrentUser($db);

        $rawMethod = trim((string)($input['paymentMethod'] ?? $input['payment_method'] ?? 'Efectivo'));
        $canonicalMethod = normalizePaymentMethod($rawMethod);
        if ($canonicalMethod === null) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Medio de pago inválido. Usá Efectivo / CASH o Transferencia / QR.']);
            exit;
        }

        $type = strtoupper(trim((string)($input['type'] ?? 'INCOME')));
        if (!in_array($type, ['INCOME', 'EXPENSE', 'REFUND'], true)) {
            $type = 'INCOME';
        }

        $amount = round((float)($input['amount'] ?? 0), 2);
        if ($amount <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'El monto debe ser mayor a 0']);
            exit;
        }

        // La cuenta se resuelve SIEMPRE en el servidor; se ignora accountId del cliente.
        $accountId = resolveTreasuryAccountId($canonicalMethod);
        if (!$accountId || !treasuryAccountExists($db, $accountId)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'La cuenta contable asociada al medio de pago no existe. Ejecutá la migración de cuentas.']);
            exit;
        }

        $concept = trim((string)($input['concept'] ?? ($input['description'] ?? 'Movimiento manual')));
        if ($concept === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'El concepto es obligatorio']);
            exit;
        }

        $receiptNumber = trim((string)($input['receiptNumber'] ?? ($input['receipt_number'] ?? '')));
        $referenceId = trim((string)($input['referenceId'] ?? ($input['reference_id'] ?? '')));
        if ($referenceId === '') {
            // Idempotencia defensiva para reintentos sin clave explícita.
            $seed = implode('|', [
                'manual', $type, $user['id'] ?? '', $amount, $canonicalMethod,
                $concept, $receiptNumber, trim((string)($input['notes'] ?? ''))
            ]);
            $referenceId = 'manual:' . substr(hash('sha256', $seed), 0, 32);
        }

        $patientId = $input['patientId'] ?? ($input['patient_id'] ?? null);
        $meta = [
            'origin' => $input['origin'] ?? 'MANUAL_ENTRY',
            'category' => trim((string)($input['category'] ?? ($type === 'INCOME' ? 'Ingreso General' : 'Gasto Operativo'))),
            'personName' => trim((string)($input['personName'] ?? ($input['patient_name'] ?? ($type === 'INCOME' ? 'Paciente / Cliente' : 'Proveedor / Beneficiario')))),
            'identification' => trim((string)($input['identification'] ?? '')),
            'paymentMethod' => paymentMethodLabel($canonicalMethod),
            'paymentMethodCode' => $canonicalMethod,
            'reference' => trim((string)($input['reference'] ?? '')),
            'receiptNumber' => $receiptNumber,
            'notes' => trim((string)($input['notes'] ?? '')),
            'registeredBy' => trim((string)($input['registeredBy'] ?? ($user['name'] ?? 'Admin')))
        ];

        try {
            $result = $db->recordTreasuryMovementIdempotent(
                $accountId,
                $amount,
                $type,
                $concept,
                $referenceId,
                $patientId,
                $meta
            );
            echo json_encode([
                'success' => true,
                'movement' => $result['movement'] ?? null,
                'duplicate' => empty($result['created']),
                'message' => empty($result['created'])
                    ? 'El movimiento ya estaba registrado (idempotencia).'
                    : ($type === 'INCOME'
                        ? 'Ingreso y comprobante registrado correctamente'
                        : ($type === 'REFUND' ? 'Contra-asiento registrado correctamente' : 'Egreso y comprobante registrado correctamente'))
            ]);
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Acción no válida: ' . htmlspecialchars((string)$postAction)]);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Método HTTP no permitido']);

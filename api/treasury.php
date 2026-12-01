<?php
/**
 * api/treasury.php - Endpoint REST para Tesorería, Cajas, Arqueos, Cierres Diarios y Auditoría
 * Roles permitidos para ingresos/egresos: admin, secretaria, recepcion, medico
 * Roles permitidos para cierres/arqueos: admin, secretaria, recepcion
 * Auditoría: solo admin
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth-guard.php';
requireApiAuth();
$db = getDatabase();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';

// Helper: validar sesión y rol
function requireTreasuryRole($allowedRoles) {
    global $db;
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
    $role = strtolower($user['role'] ?? '');
    if (!in_array($role, $allowedRoles, true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'No tenés permisos para esta operación de tesorería']);
        exit;
    }
    return $user;
}

if ($method === 'GET') {
    // Lecturas: permitir a roles de tesorería y admin
    $user = requireTreasuryRole(['admin', 'secretaria', 'secretario', 'recepcion', 'recepcionista', 'medico', 'odontologo']);

    if ($action === 'accounts' || empty($action)) {
        echo json_encode([
            'success' => true,
            'accounts' => $db->getTreasuryAccounts()
        ]);
        exit;
    }

    if ($action === 'movements') {
        $accountId = $_GET['accountId'] ?? null;
        $limit = (int)($_GET['limit'] ?? 100);
        echo json_encode([
            'success' => true,
            'movements' => $db->getTreasuryMovements($limit, $accountId)
        ]);
        exit;
    }

    if ($action === 'closures') {
        $accountId = $_GET['accountId'] ?? null;
        $limit = (int)($_GET['limit'] ?? 50);
        echo json_encode([
            'success' => true,
            'closures' => $db->getTreasuryClosures($limit, $accountId)
        ]);
        exit;
    }

    if ($action === 'audit') {
        // Auditoría solo admin
        $adminUser = requireTreasuryRole(['admin']);
        $entity = $_GET['entity'] ?? null;
        $limit = (int)($_GET['limit'] ?? 100);
        echo json_encode([
            'success' => true,
            'audit_logs' => $db->getAuditLogs($limit, $entity)
        ]);
        exit;
    }

    echo json_encode([
        'success' => true,
        'accounts' => $db->getTreasuryAccounts(),
        'movements' => $db->getTreasuryMovements(50),
        'closures' => $db->getTreasuryClosures(20)
    ]);
    exit;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $postAction = $input['action'] ?? $action;

    if ($postAction === 'closure' || $postAction === 'record_closure') {
        // Cierres/Arqueos: admin, secretaria, recepcion
        $user = requireTreasuryRole(['admin', 'secretaria', 'secretario', 'recepcion', 'recepcionista']);

        $accountId = $input['accountId'] ?? 'acc_cash_1';
        $countedAmount = (float)($input['countedAmount'] ?? 0);
        $notes = trim($input['notes'] ?? '');
        $closedBy = trim($input['closedBy'] ?? ($user['name'] ?? 'Admin'));

        $closure = $db->recordCashClosure($accountId, $countedAmount, $notes, $closedBy);
        if ($closure) {
            echo json_encode([
                'success' => true,
                'closure' => $closure,
                'message' => 'Arqueo y cierre de caja registrado correctamente'
            ]);
        } else {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'No se pudo registrar el cierre de caja']);
        }
        exit;
    }

    if ($postAction === 'movement' || $postAction === 'record_movement' || $postAction === 'add_movement') {
        // Movimientos (ingresos/egresos manuales): admin, secretaria, recepcion, medico
        $user = requireTreasuryRole(['admin', 'secretaria', 'secretario', 'recepcion', 'recepcionista', 'medico', 'odontologo']);

        $accountId = $input['accountId'] ?? $input['account_id'] ?? 'acc-cash';
        $amount = (float)($input['amount'] ?? 0);
        $type = strtoupper($input['type'] ?? 'INCOME');
        $concept = trim($input['concept'] ?? ($input['description'] ?? 'Movimiento manual'));
        $referenceId = $input['referenceId'] ?? ($input['reference_id'] ?? null);
        $patientId = $input['patientId'] ?? ($input['patient_id'] ?? null);

        if ($amount <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'El monto debe ser mayor a 0']);
            exit;
        }

        $meta = [
            'origin' => $input['origin'] ?? 'MANUAL_ENTRY',
            'category' => trim($input['category'] ?? ($type === 'INCOME' ? 'Ingreso General' : 'Gasto Operativo')),
            'personName' => trim($input['personName'] ?? ($input['patient_name'] ?? ($type === 'INCOME' ? 'Paciente / Cliente' : 'Proveedor / Beneficiario'))),
            'identification' => trim($input['identification'] ?? ''),
            'paymentMethod' => trim($input['paymentMethod'] ?? ($input['payment_method'] ?? 'Efectivo')),
            'receiptNumber' => trim($input['receiptNumber'] ?? ($input['receipt_number'] ?? '')),
            'notes' => trim($input['notes'] ?? ''),
            'registeredBy' => trim($input['registeredBy'] ?? ($user['name'] ?? 'Admin'))
        ];

        $movement = $db->recordTreasuryMovement($accountId, $amount, $type, $concept, $referenceId, $patientId, $meta);

        if ($movement) {
            echo json_encode([
                'success' => true,
                'movement' => $movement,
                'message' => ($type === 'INCOME' ? 'Ingreso y comprobante registrado correctamente' : 'Egreso y comprobante registrado correctamente')
            ]);
        } else {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Error al registrar el movimiento']);
        }
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Acción no válida: ' . htmlspecialchars($postAction)]);
    exit;
}

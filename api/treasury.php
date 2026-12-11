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

    // BUG FIX: Removed "|| empty($action)" - when action is empty, we should return ALL data
    if ($action === 'accounts') {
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

    // Default: return all treasury data (accounts, movements, closures, permissions)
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
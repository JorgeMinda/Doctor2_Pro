<?php
/**
 * sql/migrate_data.php - Migración del almacenamiento JSON (data_store.json).
 *
 * Uso:
 *   php sql/migrate_data.php            # VISTA PREVIA (no modifica nada)
 *   php sql/migrate_data.php --apply    # Aplica y crea backup previo
 *
 * Acciones:
 *  - Agrega usuarios/roles faltantes del seed (admin, secretaria, recepcion, medico, odontologo).
 *  - Consolida acc_mp_1 / acc_pos_1 (y aliases viejos) en acc_bank_1.
 *  - Normaliza acc-cash -> acc_cash_1 y acc-bank -> acc_bank_1.
 *  - Mueve movimientos y saldos, elimina cuentas obsoletas.
 *  - Reporta referenceId legados (appointment_id sin payment_id).
 *  - Deja auditoría de la migración.
 */

require_once __DIR__ . '/../api/db.php';

$apply = in_array('--apply', $argv ?? [], true);
$dataPath = __DIR__ . '/../api/data_store.json';
$lockPath = __DIR__ . '/../api/data_store.lock';

if (!file_exists($dataPath)) {
    fwrite(STDERR, "No existe {$dataPath}\n");
    exit(1);
}

$raw = file_get_contents($dataPath);
$data = json_decode($raw, true);
if (!is_array($data)) {
    fwrite(STDERR, "data_store.json no es JSON válido\n");
    exit(1);
}

$accounts = $data['treasury_accounts'] ?? [];
$movements = $data['treasury_movements'] ?? [];
$users = $data['users'] ?? [];
$appointments = $data['appointments'] ?? [];

$accountById = [];
foreach ($accounts as $acc) {
    $accountById[(string)($acc['id'] ?? '')] = $acc;
}

$aliasGroups = [
    'acc_cash_1' => ['acc_cash_1', 'acc-cash', 'acc_cash', 'cash'],
    'acc_bank_1' => ['acc_bank_1', 'acc-bank', 'acc_bank', 'bank', 'acc_mp_1', 'acc-mp', 'acc_mp', 'acc_pos_1', 'acc-pos', 'acc_pos'],
];
$canonical = [
    'acc_cash_1' => ['name' => 'Caja General (Efectivo)', 'type' => 'ASSET', 'currency' => 'ARS'],
    'acc_bank_1' => ['name' => 'Banco Galicia (CBU / Transferencias)', 'type' => 'ASSET', 'currency' => 'ARS'],
];

$obsolete = array_merge(
    array_diff($aliasGroups['acc_cash_1'], ['acc_cash_1']),
    array_diff($aliasGroups['acc_bank_1'], ['acc_bank_1'])
);

echo "=== VISTA PREVIA DE MIGRACIÓN JSON ===\n";
echo "Archivo: {$dataPath}\n";
echo "Modo: " . ($apply ? "APLICAR (con backup)" : "DRY-RUN (sin cambios)") . "\n\n";

echo "-- Cuentas actuales --\n";
foreach ($accounts as $acc) {
    printf("  %-12s %-45s saldo=%s\n", $acc['id'] ?? '?', $acc['name'] ?? '', $acc['balance'] ?? 0);
}

$resultBalances = ['acc_cash_1' => 0.0, 'acc_bank_1' => 0.0];
foreach ($aliasGroups as $target => $ids) {
    foreach ($ids as $id) {
        if (isset($accountById[$id])) {
            $resultBalances[$target] += (float)($accountById[$id]['balance'] ?? 0);
        }
    }
}

echo "\n-- Cuentas destino propuestas --\n";
foreach ($resultBalances as $target => $balance) {
    printf("  %-12s %-45s saldo=%s\n", $target, $canonical[$target]['name'], number_format($balance, 2, '.', ''));
}
echo "  Se eliminan: " . implode(', ', array_values(array_unique($obsolete))) . "\n";

echo "\n-- Movimientos a reasignar --\n";
$moveCounts = [];
foreach ($movements as $mov) {
    $accountId = (string)($mov['accountId'] ?? $mov['account_id'] ?? '');
    foreach ($aliasGroups as $target => $ids) {
        if (in_array($accountId, $ids, true) && $accountId !== $target) {
            $moveCounts[$accountId . ' -> ' . $target] = ($moveCounts[$accountId . ' -> ' . $target] ?? 0) + 1;
        }
    }
}
if (!$moveCounts) echo "  (ninguno)\n";
foreach ($moveCounts as $label => $count) printf("  %-30s %d\n", $label, $count);

echo "\n-- Roles / usuarios --\n";
$existingUsernames = array_map(fn($u) => strtolower((string)($u['username'] ?? '')), $users);
$seedUsers = [
    ['id' => 'usr-admin-1', 'username' => 'admin', 'password' => 'admin123', 'name' => 'Dr. Jorge Valenzuela', 'role' => 'admin', 'email' => 'contacto@consultorios.pro', 'phone' => '+593991234567', 'license_code' => 'MSP-10293'],
    ['id' => 'usr-secretaria-1', 'username' => 'secretaria', 'password' => 'secretaria123', 'name' => 'Ana Secretaria', 'role' => 'secretaria', 'email' => 'secretaria@consultorios.pro', 'phone' => '+593991111111'],
    ['id' => 'usr-recepcion-1', 'username' => 'recepcion', 'password' => 'recepcion123', 'name' => 'Recepción Consultorio', 'role' => 'recepcion', 'email' => 'recepcion@consultorios.pro', 'phone' => '+593992222222'],
    ['id' => 'usr-medico-1', 'username' => 'medico', 'password' => 'medico123', 'name' => 'Dr. Juan Carlos Gómez', 'role' => 'medico', 'email' => 'juancarlos@consultorios.pro', 'phone' => '+593991234567', 'license_code' => 'MSP-10293'],
    ['id' => 'usr-odontologo-1', 'username' => 'odontologo', 'password' => 'odontologo123', 'name' => 'Dr. Odontólogo Test', 'role' => 'odontologo', 'email' => 'odontologo@consultorios.pro', 'license_code' => 'OD-12345'],
];
foreach ($seedUsers as $u) {
    printf("  %-12s rol=%-12s %s\n", $u['username'], $u['role'], in_array(strtolower($u['username']), $existingUsernames, true) ? 'YA EXISTE' : 'SE CREARÁ');
}

echo "\n-- Referencias legadas (appointment_id sin payment_id) --\n";
$appointmentIds = [];
foreach ($appointments as $apt) $appointmentIds[(string)($apt['id'] ?? '')] = true;
$legacyRefs = [];
foreach ($movements as $mov) {
    $ref = (string)($mov['referenceId'] ?? $mov['reference_id'] ?? '');
    if ($ref !== '' && isset($appointmentIds[$ref])) $legacyRefs[] = $ref;
}
echo $legacyRefs ? ('  ' . implode(', ', array_unique($legacyRefs)) . " (se mantienen; el reverso las reconoce)\n") : "  (ninguna)\n";

if (!$apply) {
    echo "\nDry-run finalizado. Para aplicar:\n  php sql/migrate_data.php --apply\n";
    exit(0);
}

$backup = __DIR__ . '/../api/data_store.backup.' . date('YmdHis') . '.json';
if (!copy($dataPath, $backup)) {
    fwrite(STDERR, "No se pudo crear el backup {$backup}\n");
    exit(1);
}
echo "\nBackup creado: {$backup}\n";

$db = new TransactSafeDatabase($dataPath, $lockPath);
$db->beginTransaction();
try {
    // 1. Usuarios/roles faltantes
    $currentUsers = $db->getCollection('users');
    $currentUsernames = array_map(fn($u) => strtolower((string)($u['username'] ?? '')), $currentUsers);
    foreach ($seedUsers as $u) {
        if (in_array(strtolower($u['username']), $currentUsernames, true)) continue;
        $password = $u['password'];
        unset($u['password']);
        $u['password'] = password_hash($password, PASSWORD_DEFAULT);
        $u['appearance'] = ['theme' => 'light', 'fontSize' => 'normal', 'calendarView' => 'week'];
        $u['created_at'] = date('Y-m-d H:i:s');
        $db->insert('users', $u);
        echo "  + usuario {$u['username']} ({$u['role']})\n";
    }

    // 2. Asegurar cuentas destino
    $currentAccounts = $db->getCollection('treasury_accounts');
    $currentById = [];
    foreach ($currentAccounts as $acc) $currentById[(string)($acc['id'] ?? '')] = $acc;

    foreach ($canonical as $target => $meta) {
        if (!isset($currentById[$target])) {
            $db->insert('treasury_accounts', array_merge(['id' => $target, 'balance' => 0.0], $meta));
            echo "  + cuenta {$target}\n";
        }
    }

    // 3. Reasignar movimientos
    foreach ($db->getCollection('treasury_movements') as $mov) {
        $accountId = (string)($mov['accountId'] ?? $mov['account_id'] ?? '');
        foreach ($aliasGroups as $target => $ids) {
            if (in_array($accountId, $ids, true) && $accountId !== $target) {
                $db->update('treasury_movements', $mov['id'], [
                    'accountId' => $target,
                    'accountName' => $canonical[$target]['name']
                ]);
                echo "  ~ movimiento {$mov['id']} {$accountId} -> {$target}\n";
                break;
            }
        }
    }

    // 4. Trasladar saldos y eliminar cuentas obsoletas
    foreach ($resultBalances as $target => $balance) {
        $db->update('treasury_accounts', $target, ['balance' => round($balance, 2)]);
        echo "  = saldo {$target}: " . number_format($balance, 2, '.', '') . "\n";
    }
    foreach (array_unique($obsolete) as $id) {
        if (isset($currentById[$id])) {
            $db->delete('treasury_accounts', $id);
            echo "  - cuenta eliminada {$id}\n";
        }
    }

    // 5. Auditoría de la migración
    $db->logAudit('TREASURY', 'accounts-migration-v2', 'MIGRATION', null, [
        'newAccounts' => ['acc_cash_1', 'acc_bank_1'],
        'balances' => $resultBalances,
        'removedAccounts' => array_values(array_unique($obsolete))
    ], 'usr-admin-1', ['source' => 'sql/migrate_data.php']);

    $db->commit();
    echo "\nMigración aplicada correctamente.\n";
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    fwrite(STDERR, "El archivo no fue modificado. Backup: {$backup}\n");
    exit(1);
}

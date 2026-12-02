<?php
/**
 * tests/test_accounting.php - Pruebas de humo del motor contable.
 *
 * Ejecutar:
 *   php tests/test_accounting.php
 *
 * No toca api/data_store.json: trabaja sobre una copia temporal.
 * Verifica:
 *  1. rollBack() de db.php revierte la memoria Y deja data_store.json intacto.
 *  2. Idempotencia por referenceId (doble clic / reintentos).
 *  3. Estados de pago PAID / PARTIAL / PENDING calculados en servidor.
 *  4. Mapeo medio de pago -> cuenta (CASH -> acc_cash_1, TRANSFER_QR -> acc_bank_1).
 *  5. Cuentas inexistentes: se rechazan y no modifican el archivo.
 *  6. REFUND debita el saldo (contra-asiento, no borra el original).
 */

require_once __DIR__ . '/../api/db.php';

$failures = 0;
$tests = 0;

function check($condition, $label, $detail = '') {
    global $failures, $tests;
    $tests++;
    if ($condition) {
        echo "  [OK]   {$label}\n";
    } else {
        $failures++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    }
}

function countByReference($db, $referenceId) {
    $count = 0;
    foreach ($db->getCollection('treasury_movements') as $mov) {
        if (treasuryRef($mov) === $referenceId) $count++;
    }
    return $count;
}

function balanceOf($db, $accountId) {
    foreach ($db->getCollection('treasury_accounts') as $acc) {
        if (($acc['id'] ?? '') === $accountId) return round((float)($acc['balance'] ?? 0), 2);
    }
    return null;
}

$source = __DIR__ . '/../api/data_store.json';
if (!file_exists($source)) {
    fwrite(STDERR, "No existe {$source}\n");
    exit(1);
}

$tmpDir = sys_get_temp_dir();
$tmpPath = $tmpDir . '/doctor2_test_store_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.json';
$lockPath = $tmpDir . '/doctor2_test_store_' . getmypid() . '.lock';
if (!copy($source, $tmpPath)) {
    fwrite(STDERR, "No se pudo crear la copia temporal\n");
    exit(1);
}

echo "=== TEST CONTABLE DOCTOR2 ===\n";
echo "Copia de trabajo: {$tmpPath}\n\n";

try {
    $db = new TransactSafeDatabase($tmpPath, $lockPath);
    $originalAccounts = [];
    foreach ($db->getCollection('treasury_accounts') as $acc) {
        $originalAccounts[(string)$acc['id']] = round((float)($acc['balance'] ?? 0), 2);
    }
    $originalCash = $originalAccounts['acc_cash_1'] ?? 0.0;
    $originalAppointments = count($db->getCollection('appointments'));

    // ------------------------------------------------------------------
    echo "-- 1. Rollback de transacción (memoria + archivo) --\n";
    $hashBeforeRollback = hash_file('sha256', $tmpPath);

    $db->beginTransaction();
    $db->insert('appointments', [
        'id' => 'apt-rollback-test',
        'patient_name' => 'Paciente Rollback',
        'date' => date('Y-m-d'),
        'time' => '09:00',
        'cost' => 1000,
        'status' => 'Reservado'
    ]);
    $db->recordTreasuryMovement('acc_cash_1', 1000, 'INCOME', 'Ingreso que debe revertirse', 'rollback:test');
    $db->rollBack();

    $hashAfterRollback = hash_file('sha256', $tmpPath);
    check($hashBeforeRollback === $hashAfterRollback, 'data_store.json queda idéntico tras rollBack()');
    check($db->findById('appointments', 'apt-rollback-test') === null, 'La cita insertada no sobrevive al rollback');
    check(balanceOf($db, 'acc_cash_1') === $originalCash, 'El saldo en memoria vuelve al valor original');
    check(count($db->getCollection('appointments')) === $originalAppointments, 'No se agregaron citas al archivo');

    // ------------------------------------------------------------------
    echo "\n-- 2. Idempotencia por referenceId --\n";
    $ref = 'apt-test-idem:pay_001';
    $db->beginTransaction();
    $first = $db->recordTreasuryMovementIdempotent('acc_cash_1', 250, 'INCOME', 'Cobro idempotente', $ref);
    $second = $db->recordTreasuryMovementIdempotent('acc_cash_1', 250, 'INCOME', 'Cobro idempotente', $ref);
    $db->commit();

    check(!empty($first['created']), 'El primer registro crea el movimiento');
    check(empty($second['created']), 'El segundo registro se detecta como duplicado');
    check(countByReference($db, $ref) === 1, 'Existe un solo movimiento con la misma referencia');
    $cashAfterIdem = balanceOf($db, 'acc_cash_1');
    check(abs(($cashAfterIdem - $originalCash) - 250) < 0.005, 'El saldo se incrementó una sola vez (250)', "saldo={$cashAfterIdem}");

    // Doble clic en peticiones separadas (transacción automática nueva).
    $third = $db->recordTreasuryMovementIdempotent('acc_cash_1', 250, 'INCOME', 'Cobro idempotente', $ref);
    check(empty($third['created']), 'Un reintento posterior tampoco duplica');
    check(balanceOf($db, 'acc_cash_1') === $cashAfterIdem, 'El reintento posterior no altera el saldo');

    // ------------------------------------------------------------------
    echo "\n-- 3. Estados de pago calculados en servidor --\n";
    $pending = computePaymentState(1000, 0);
    check($pending['status'] === 'PENDING' && $pending['balance'] === 1000.0, 'Sin pago => PENDING / saldo 1000');

    $partial = computePaymentState(1000, 400);
    check($partial['status'] === 'PARTIAL' && $partial['balance'] === 600.0, 'Pago parcial => PARTIAL / saldo 600');

    $paid = computePaymentState(1000, 1000);
    check($paid['status'] === 'PAID' && $paid['balance'] === 0.0, 'Pago total => PAID / saldo 0');

    $over = computePaymentState(1000, 1250);
    check($over['status'] === 'PAID' && $over['balance'] === 0.0, 'Sobrepago no genera saldo negativo');

    $free = computePaymentState(0, 0);
    check($free['status'] === 'PAID' && $free['balance'] === 0.0, 'Turno sin costo => PAID / saldo 0');

    $rounding = computePaymentState(100.10, 100.09);
    check($rounding['balance'] === 0.01, 'Redondeo a centavos en el saldo', "balance={$rounding['balance']}");

    // ------------------------------------------------------------------
    echo "\n-- 4. Normalización de medios de pago y cuentas --\n";
    check(normalizePaymentMethod('Efectivo') === 'CASH', "'Efectivo' -> CASH");
    check(normalizePaymentMethod('efectivo') === 'CASH', "'efectivo' -> CASH");
    check(normalizePaymentMethod('Transferencia Bancaria') === 'TRANSFER_QR', "'Transferencia Bancaria' -> TRANSFER_QR");
    check(normalizePaymentMethod('Mercado Pago / QR') === 'TRANSFER_QR', "'Mercado Pago / QR' -> TRANSFER_QR");
    check(normalizePaymentMethod('Tarjeta de Débito') === 'TRANSFER_QR', "'Tarjeta de Débito' -> TRANSFER_QR");
    check(normalizePaymentMethod('CASH') === 'CASH', "'CASH' -> CASH");
    check(normalizePaymentMethod('TRANSFER_QR') === 'TRANSFER_QR', "'TRANSFER_QR' -> TRANSFER_QR");
    check(normalizePaymentMethod('Cripto') === null, 'Medio desconocido -> null');
    check(resolveTreasuryAccountId('Efectivo') === 'acc_cash_1', 'CASH se mapea a acc_cash_1');
    check(resolveTreasuryAccountId('Transferencia') === 'acc_bank_1', 'TRANSFER_QR se mapea a acc_bank_1');
    check(resolveTreasuryAccountId('Cripto') === null, 'Medio inválido no resuelve cuenta');

    // ------------------------------------------------------------------
    echo "\n-- 5. Cuenta inexistente: rechazo sin tocar el archivo --\n";
    $hashBeforeInvalid = hash_file('sha256', $tmpPath);
    $threw = false;
    try {
        $db->recordTreasuryMovement('acc_inexistente', 500, 'INCOME', 'No debe registrarse', 'invalid:account');
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    check($threw, 'recordTreasuryMovement rechaza una cuenta inexistente');
    check(hash_file('sha256', $tmpPath) === $hashBeforeInvalid, 'El archivo no cambia tras el rechazo');

    $threwClosure = false;
    try {
        $db->recordCashClosure('acc_inexistente', 1000, 'Arqueo inválido', 'Tester');
    } catch (InvalidArgumentException $e) {
        $threwClosure = true;
    }
    check($threwClosure, 'recordCashClosure rechaza una cuenta inexistente');
    check(hash_file('sha256', $tmpPath) === $hashBeforeInvalid, 'El archivo sigue intacto tras el arqueo inválido');

    $threwNegativeClosure = false;
    try {
        $db->recordCashClosure('acc_cash_1', -1, 'Arqueo negativo', 'Tester');
    } catch (InvalidArgumentException $e) {
        $threwNegativeClosure = true;
    }
    check($threwNegativeClosure, 'recordCashClosure rechaza un monto contado negativo');
    check(hash_file('sha256', $tmpPath) === $hashBeforeInvalid, 'El archivo sigue intacto tras el arqueo negativo');

    // ------------------------------------------------------------------
    echo "\n-- 6. REFUND debita (contra-asiento) --\n";
    $cashBeforeRefund = balanceOf($db, 'acc_cash_1');
    $refund = $db->recordTreasuryMovement('acc_cash_1', 100, 'REFUND', 'Contra-asiento de prueba', 'refund:test');
    $expectedRefund = round($cashBeforeRefund - 100, 2);
    check($refund !== false, 'El contra-asiento se registra');
    check(balanceOf($db, 'acc_cash_1') === $expectedRefund, 'REFUND resta 100 al saldo', 'saldo=' . balanceOf($db, 'acc_cash_1'));
    check($db->findTreasuryMovementByReference($ref) !== null, 'El movimiento original sigue existiendo tras el reverso');
    check(countByReference($db, 'rollback:test') === 0, 'El movimiento revertido por rollback nunca se persistió');

    // ------------------------------------------------------------------
    echo "\n-- 7. Persistencia y recarga --\n";
    $reloaded = new TransactSafeDatabase($tmpPath, $lockPath);
    check($reloaded->findTreasuryMovementByReference($ref) !== null, 'El movimiento idempotente se recupera del disco');
    check(balanceOf($reloaded, 'acc_cash_1') === balanceOf($db, 'acc_cash_1'), 'El saldo persistido coincide');

    echo "\n=== RESULTADO: " . ($tests - $failures) . "/{$tests} pruebas OK";
    echo $failures > 0 ? " - {$failures} FALLARON ===\n" : " ===\n";
} catch (Throwable $e) {
    echo "\n[EXCEPCIÓN] " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $failures++;
} finally {
    foreach ([$tmpPath, $lockPath] as $path) {
        if (file_exists($path)) @unlink($path);
    }
    foreach (glob($tmpDir . '/data_store_*.tmp') ?: [] as $stale) {
        @unlink($stale);
    }
}

exit($failures > 0 ? 1 : 0);

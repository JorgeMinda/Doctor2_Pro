<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth-guard.php';
requireApiAuth();
$db = getDatabase();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* ==========================================================
 * Helpers de cobros, estados de pago y reversos
 * ========================================================== */

function appointmentPaymentsSum($payments) {
    $sum = 0.0;
    foreach ((array)$payments as $p) {
        if (!is_array($p)) continue;
        $sum += round((float)($p['amount'] ?? $p['paidAmount'] ?? 0), 2);
    }
    return round($sum, 2);
}

/**
 * Normaliza la lista de pagos del turno.
 * - Asigna payment_id estable si el cliente no lo envía.
 * - Convierte el medio a CASH | TRANSFER_QR.
 * - En modo estricto valida medio y referencia para TRANSFER_QR.
 */
function normalizeAppointmentPayments($payments, $appointmentId, $strict = false) {
    $normalized = [];
    $index = 0;
    foreach ((array)$payments as $p) {
        if (!is_array($p)) { $index++; continue; }

        $method = normalizePaymentMethod($p['method'] ?? '');
        if ($method === null) {
            if ($strict) {
                throw new InvalidArgumentException('Método de pago inválido. Usá CASH o TRANSFER_QR.');
            }
            $method = 'CASH';
        }

        $amount = round((float)($p['amount'] ?? $p['paidAmount'] ?? 0), 2);
        if ($amount < 0) {
            throw new InvalidArgumentException('El monto de un pago no puede ser negativo.');
        }

        $reference = trim((string)($p['reference'] ?? ''));

        $paymentId = trim((string)($p['id'] ?? $p['payment_id'] ?? ''));
        if ($paymentId === '') {
            // Id determinístico para pagos legados o reintentos sin id.
            $seed = $appointmentId . '|' . $index . '|' . $amount . '|' . $method . '|' . $reference . '|' . ($p['date'] ?? '');
            $paymentId = 'pay_' . substr(hash('sha256', $seed), 0, 16);
        }

        $normalized[] = [
            'id' => $paymentId,
            'amount' => $amount,
            'paidAmount' => $amount,
            'method' => $method,
            'methodLabel' => paymentMethodLabel($method),
            'reference' => $reference,
            'date' => $p['date'] ?? date('Y-m-d H:i'),
            'note' => trim((string)($p['note'] ?? '')),
            'registeredBy' => trim((string)($p['registeredBy'] ?? ''))
        ];
        $index++;
    }
    return $normalized;
}

function findAppointmentIncomeMovement($db, $appointmentId, $paymentId) {
    $ref = $appointmentId . ':' . $paymentId;
    foreach ($db->getCollection('treasury_movements') as $m) {
        if (treasuryType($m) === 'INCOME' && treasuryRef($m) === $ref) {
            return $m;
        }
    }
    return null;
}

/**
 * Crea un contra-asiento (REFUND) por un movimiento INCOME.
 * No borra ni modifica el movimiento original. Idempotente por movimiento.
 */
function reverseIncomeMovement($db, $movement, $reason, $meta = []) {
    if (treasuryType($movement) !== 'INCOME') return false;

    $accountId = treasuryAccountId($movement);
    $amount = treasuryAmount($movement);
    if ($accountId === '' || $amount <= 0) return false;

    $ref = treasuryRef($movement);
    if ($ref === '') {
        $ref = 'mov:' . ($movement['id'] ?? uniqid());
    }
    $reversalRef = $ref . ':REV:' . ($movement['id'] ?? '');

    if ($db->findTreasuryMovementByReference($reversalRef)) {
        return false;
    }

    $result = $db->recordTreasuryMovementIdempotent(
        $accountId,
        $amount,
        'REFUND',
        'Reverso de cobro: ' . ($movement['concept'] ?? $movement['description'] ?? $ref),
        $reversalRef,
        $movement['patientId'] ?? $movement['patient_id'] ?? null,
        array_merge($meta, [
            'origin' => 'REVERSAL',
            'category' => 'Reverso / Contra-asiento',
            'reversalOf' => $movement['id'] ?? null,
            'originalReference' => $ref,
            'paymentMethod' => $movement['paymentMethod'] ?? $movement['payment_method'] ?? 'Efectivo',
            'notes' => $reason,
            'registeredBy' => $meta['registeredBy'] ?? 'Sistema'
        ])
    );

    return !empty($result['created']);
}

/**
 * Revierte todos los cobros activos de un turno (cambio de estado, cancelación,
 * papelera o eliminación de un pago).
 */
function reverseAppointmentCharges($db, $appointmentId, $reason, $meta = []) {
    $count = 0;
    foreach ($db->getCollection('treasury_movements') as $m) {
        if (treasuryType($m) !== 'INCOME') continue;
        $ref = treasuryRef($m);
        if ($ref !== $appointmentId && strpos($ref, $appointmentId . ':') !== 0) continue;
        if (reverseIncomeMovement($db, $m, $reason, $meta)) $count++;
    }
    return $count;
}

if ($method === 'GET') {
    $month = $_GET['month'] ?? '';
    $date = $_GET['date'] ?? '';
    $prof = $_GET['professional'] ?? '';
    $includeDeleted = isset($_GET['include_deleted']) && $_GET['include_deleted'] === '1';
    $deletedOnly = isset($_GET['deleted_only']) && $_GET['deleted_only'] === '1';

    // Asegurar columna deleted_at en MySQL
    if (method_exists($db, 'ensureSoftDeleteColumn')) {
        $db->ensureSoftDeleteColumn();
    }

    $appointments = $db->getCollection('appointments');

    // Filtrar eliminados (soft-delete) por defecto
    $appointments = array_filter($appointments, function($a) use ($includeDeleted, $deletedOnly) {
        $isDeleted = ($a['status'] ?? '') === 'Eliminado' || !empty($a['deleted_at']);
        if ($deletedOnly) return $isDeleted;
        if ($includeDeleted) return true;
        return !$isDeleted;
    });

    if ($date) {
        $appointments = array_filter($appointments, fn($a) => ($a['date'] ?? '') === $date);
    } elseif ($month) {
        $appointments = array_filter($appointments, fn($a) => str_starts_with($a['date'] ?? '', $month));
    }

    if ($prof) {
        $appointments = array_filter($appointments, fn($a) => ($a['professional_id'] ?? '') === $prof);
    }

    usort($appointments, function($a, $b) {
        return strcmp(($a['date'] ?? '') . ($a['time'] ?? ''), ($b['date'] ?? '') . ($b['time'] ?? ''));
    });

    echo json_encode(['success' => true, 'appointments' => array_values($appointments)]);
    exit;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);

    $id = 'apt-' . substr(md5(uniqid(rand(), true)), 0, 10);
    $patientName = trim($input['patient_name'] ?? '');
    $professionalId = $input['professional_id'] ?? '';
    $date = $input['date'] ?? '';
    $time = $input['time'] ?? '';
    $isEmergency = !empty($input['emergencia']);

    if (empty($patientName) || empty($date) || empty($time)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Datos obligatorios incompletos']);
        exit;
    }

    // Validación de rol para citas de emergencia (servidor)
    if ($isEmergency) {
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
        // Cualquier usuario autenticado puede crear citas de emergencia.
        // Validar profesional existente y activo
        if ($professionalId) {
            $prof = $db->findById('professionals', $professionalId);
            if (!$prof) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'El profesional seleccionado no existe']);
                exit;
            }
            if (isset($prof['active']) && ($prof['active'] === 0 || $prof['active'] === false || $prof['active'] === '0')) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'El profesional seleccionado no está activo']);
                exit;
            }
        }
    }

    $cost = round((float)($input['cost'] ?? 0), 2);
    try {
        $payments = normalizeAppointmentPayments($input['payments'] ?? [], $id, true);
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
    foreach ($payments as $p) {
        if ($p['amount'] > 0 && $p['method'] === 'TRANSFER_QR' && $p['reference'] === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'La referencia es obligatoria para pagos por TRANSFER_QR']);
            exit;
        }
    }

    $paid = appointmentPaymentsSum($payments);
    if ($paid > $cost + 0.005) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'El total cobrado no puede superar el costo del turno']);
        exit;
    }

    // Si se crea con pagos, solo se exige sesión autenticada (todos los roles pueden cobrar).
    if ($paid > 0) {
        $userId = $_SESSION['user_id'] ?? null;
        $user = $userId ? $db->findById('users', $userId) : null;
        if (!$user) {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => 'Sesión requerida']);
            exit;
        }
    }

    $paymentState = computePaymentState($cost, $paid);

    $newApt = [
        'id' => $id,
        'patient_id' => $input['patient_id'] ?? null,
        'patient_name' => $patientName,
        'patient_phone' => trim($input['patient_phone'] ?? ''),
        'patient_email' => trim($input['patient_email'] ?? ''),
        'professional_id' => $professionalId,
        'date' => $date,
        'time' => $time,
        'start_time' => $time,
        'duration' => (int)($input['duration'] ?? 30),
        'reason' => trim($input['reason'] ?? ''),
        'status' => $input['status'] ?? 'Reservado',
        'cost' => $cost,
        'payments' => $payments,
        'paid_amount' => $paymentState['paid'],
        'balance_amount' => $paymentState['balance'],
        'payment_status' => $paymentState['status'],
        'observation' => trim($input['observation'] ?? ''),
        'emergencia' => $isEmergency ? 1 : 0,
        'created_at' => date('Y-m-d H:i:s')
    ];

    $db->beginTransaction();
    try {
        $db->insert('appointments', $newApt);

        foreach ($payments as $p) {
            if ($p['amount'] <= 0) continue;
            $accountId = resolveTreasuryAccountId($p['method']);
            if (!$accountId) {
                throw new InvalidArgumentException('Método de pago inválido: ' . $p['method']);
            }
            $db->recordTreasuryMovementIdempotent(
                $accountId,
                $p['amount'],
                'INCOME',
                'Cobro turno #' . substr($id, -6) . ' - ' . $patientName . ' (' . $p['methodLabel'] . ')',
                $id . ':' . $p['id'],
                $newApt['patient_id'],
                [
                    'origin' => 'APPOINTMENT_PAYMENT',
                    'category' => 'Cobro de Consulta / Turno',
                    'personName' => $patientName,
                    'paymentMethod' => $p['methodLabel'],
                    'paymentMethodCode' => $p['method'],
                    'reference' => $p['reference'],
                    'appointmentId' => $id,
                    'paymentId' => $p['id'],
                    'paidAmount' => $p['amount'],
                    'notes' => $p['note'] ?? '',
                    'registeredBy' => $p['registeredBy'] ?: ($user['name'] ?? 'Usuario')
                ]
            );
        }

        $db->logAudit('APPOINTMENT', $id, 'CREATE', null, $newApt);

        // Notificación interna
        $db->insert('notifications', [
            'id' => 'notif-' . uniqid(),
            'title' => 'Nuevo Turno Agendado',
            'message' => "$patientName · $date $time hs",
            'type' => 'success',
            'is_read' => 0,
            'created_at' => date('Y-m-d H:i')
        ]);

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }

    echo json_encode(['success' => true, 'appointment' => $newApt, 'payment_state' => $paymentState]);
    exit;
}

if ($method === 'PATCH' || $method === 'PUT') {
    $input = json_decode(file_get_contents('php://input'), true);
    $id = $input['id'] ?? $_GET['id'] ?? '';

    if (empty($id)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'ID no especificado']);
        exit;
    }

    $oldApt = $db->findById('appointments', $id);
    if (!$oldApt) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Turno no encontrado']);
        exit;
    }

    // Restaurar cita eliminada (papelera)
    if (!empty($input['restore'])) {
        $input['deleted_at'] = null;
        if (empty($input['status']) || $input['status'] === 'Eliminado') {
            $input['status'] = 'Reservado';
        }
        unset($input['restore']); // no es una columna de la tabla
    }

    if (!is_array($input)) $input = [];

    $newStatus = $input['status'] ?? $oldApt['status'] ?? 'Reservado';
    $oldStatus = strtolower((string)($oldApt['status'] ?? ''));
    $newStatusLower = strtolower((string)$newStatus);
    $isCompleting = $newStatusLower === 'atendido' && $oldStatus !== 'atendido';
    $isAttended = $newStatusLower === 'atendido';
    $wasAttended = $oldStatus === 'atendido';
    $isCancelOrDelete = in_array($newStatusLower, ['cancelado', 'eliminado'], true);
    $isReinstating = $newStatusLower === 'reservado' && $oldStatus === 'eliminado';
    $userId = $_SESSION['user_id'] ?? null;

    $user = null;
    if ($userId) {
        $user = $db->findById('users', $userId);
    }
    if (!$user) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Sesión requerida']);
        exit;
    }

    $cost = round((float)($input['cost'] ?? $oldApt['cost'] ?? 0), 2);
    $oldCost = round((float)($oldApt['cost'] ?? 0), 2);
    $observation = trim((string)($input['observation'] ?? $oldApt['observation'] ?? ''));

    $oldPayments = is_array($oldApt['payments'] ?? null) ? $oldApt['payments'] : [];
    $hasPaymentsInput = array_key_exists('payments', $input) && is_array($input['payments']);
    try {
        $normalizedOldPayments = normalizeAppointmentPayments($oldPayments, $id, false);
        $normalizedNewPayments = $hasPaymentsInput
            ? normalizeAppointmentPayments($input['payments'], $id, true)
            : $normalizedOldPayments;
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }

    $oldPaid = appointmentPaymentsSum($normalizedOldPayments);
    $newPaid = appointmentPaymentsSum($normalizedNewPayments);

    $oldById = [];
    foreach ($normalizedOldPayments as $p) $oldById[$p['id']] = $p;
    $newById = [];
    foreach ($normalizedNewPayments as $p) $newById[$p['id']] = $p;

    $paymentSignature = function ($p) {
        return json_encode([
            round((float)($p['amount'] ?? 0), 2),
            (string)($p['method'] ?? ''),
            (string)($p['reference'] ?? '')
        ]);
    };

    // Los pagos NUEVOS por transferencia/QR exigen referencia.
    foreach ($normalizedNewPayments as $p) {
        if (isset($oldById[$p['id']])) continue;
        if ($p['amount'] > 0 && $p['method'] === 'TRANSFER_QR' && $p['reference'] === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'La referencia es obligatoria para pagos por TRANSFER_QR']);
            exit;
        }
    }

    // Un pago ya registrado es inmutable: para corregirlo hay que eliminarlo
    // (genera contra-asiento) y volver a registrarlo.
    foreach ($normalizedNewPayments as $p) {
        if (!isset($oldById[$p['id']])) continue;
        if ($paymentSignature($p) !== $paymentSignature($oldById[$p['id']])) {
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'No se puede modificar un pago ya registrado. Eliminalo y registrá uno nuevo para generar el contra-asiento correspondiente.'
            ]);
            exit;
        }
    }

    // Todos los roles autenticados pueden completar, cobrar y revertir.
    // (La autorización de sesión ya se validó más arriba.)

    // 3. Validaciones de saldo: pagos efectivos <= costo
    if ($newPaid > $cost + 0.005) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'El total cobrado (' . number_format($newPaid, 2) . ') no puede superar el costo (' . number_format($cost, 2) . ')'
        ]);
        exit;
    }
    if ($cost < $oldPaid - 0.005) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'El costo no puede ser menor al monto ya cobrado (' . number_format($oldPaid, 2) . ')'
        ]);
        exit;
    }

    $paymentState = computePaymentState($cost, $newPaid);

    // Iniciar transacción para atomicidad: cita + tesorería
    $db->beginTransaction();

    try {
        // 4. Registrar SOLO pagos nuevos por su monto efectivo (paidAmount > 0).
        //    Idempotencia: appointment_id:payment_id.
        foreach ($normalizedNewPayments as $p) {
            if (isset($oldById[$p['id']])) continue; // ya existía
            if ($p['amount'] <= 0) continue;

            $accountId = resolveTreasuryAccountId($p['method']);
            if (!$accountId) {
                throw new InvalidArgumentException('Método de pago inválido: ' . $p['method']);
            }

            $referenceId = $id . ':' . $p['id'];
            // Usar patient_name y patient_id del payload (si vienen), sino del oldApt
            $paymentPatientName = trim((string)($input['patient_name'] ?? $oldApt['patient_name'] ?? 'Paciente'));
            $paymentPatientId = $input['patient_id'] ?? $oldApt['patient_id'] ?? null;
            $db->recordTreasuryMovementIdempotent(
                $accountId,
                $p['amount'],
                'INCOME',
                'Cobro turno #' . substr($id, -6) . ' - ' . $paymentPatientName . ' (' . $p['methodLabel'] . ')',
                $referenceId,
                $paymentPatientId,
                [
                    'origin' => 'APPOINTMENT_PAYMENT',
                    'category' => 'Cobro de Consulta / Turno',
                    'personName' => $paymentPatientName,
                    'identification' => '',
                    'paymentMethod' => $p['methodLabel'],
                    'paymentMethodCode' => $p['method'],
                    'reference' => $p['reference'],
                    'appointmentId' => $id,
                    'paymentId' => $p['id'],
                    'paidAmount' => $p['amount'],
                    'notes' => $p['note'] ?? '',
                    'registeredBy' => $p['registeredBy'] ?: ($user['name'] ?? 'Usuario')
                ]
            );
        }

        // 5. Si se quitaron pagos, generar contra-asiento por cada uno (no borrar movimientos)
        $removedReversals = 0;
        foreach ($normalizedOldPayments as $p) {
            if (isset($newById[$p['id']])) continue;
            if ($p['amount'] <= 0) continue;
            $mov = findAppointmentIncomeMovement($db, $id, $p['id']);
            if ($mov && reverseIncomeMovement($db, $mov, 'Pago eliminado del turno', [
                'registeredBy' => $user['name'] ?? 'Usuario',
                'appointmentId' => $id,
                'paymentId' => $p['id']
            ])) {
                $removedReversals++;
            }
        }

        // 6. Reversos por cambio de estado desde Atendido, cancelación o papelera
        $reversedCount = 0;
        if (($wasAttended && !$isAttended) || ($isCancelOrDelete && !$wasAttended)) {
            $reversedCount = reverseAppointmentCharges($db, $id, 'Turno cambiado a ' . $newStatus, [
                'registeredBy' => $user['name'] ?? 'Usuario',
                'appointmentId' => $id,
                'status' => $newStatus
            ]);
            // El turno deja de retener cobros: el dinero fue devuelto. El
            // historial contable queda en tesorería (INCOME + REFUND) y en
            // auditoría, pero la cita vuelve a quedar pendiente de pago.
            $normalizedNewPayments = [];
            $newById = [];
            $newPaid = 0.0;
            $paymentState = computePaymentState($cost, 0);
            $db->logAudit('TREASURY', $id, 'REVERSAL', null, [
                'status' => $newStatus,
                'reversedMovements' => $reversedCount,
                'clearedPayments' => true
            ], $userId, ['appointmentId' => $id]);
        }

        // 7. Si cambió el costo tras cobrar: NO tocar movimientos, registrar ajuste
        $costAdjustments = is_array($oldApt['cost_adjustments'] ?? null) ? $oldApt['cost_adjustments'] : [];
        if (abs($cost - $oldCost) > 0.001 && ($oldPaid > 0 || $newPaid > 0)) {
            $adjustment = [
                'date' => date('Y-m-d H:i:s'),
                'oldCost' => $oldCost,
                'newCost' => $cost,
                'paid' => $newPaid,
                'balance' => $paymentState['balance'],
                'userId' => $userId,
                'userName' => $user['name'] ?? 'Usuario'
            ];
            $costAdjustments[] = $adjustment;
            $db->logAudit('APPOINTMENT', $id, 'COST_ADJUSTMENT', ['cost' => $oldCost], $adjustment, $userId, ['appointmentId' => $id]);
        }

        // 8. Persistir pagos normalizados y estado de pago calculado en servidor
        $input['payments'] = $normalizedNewPayments;
        $input['cost'] = $cost;
        $input['paid_amount'] = $paymentState['paid'];
        $input['balance_amount'] = $paymentState['balance'];
        $input['payment_status'] = $paymentState['status'];
        $input['cost_adjustments'] = $costAdjustments;
        $input['observation'] = $observation;

        // 9. Auditoría de restauración
        if ($isReinstating) {
            $db->logAudit('APPOINTMENT', $id, 'RESTORE', $oldApt, array_merge($input, ['status' => 'Reservado']), $userId);
        }

        $updated = $db->update('appointments', $id, $input);
        $db->logAudit('APPOINTMENT', $id, 'UPDATE', $oldApt, $input, $userId);

        $db->commit();

        echo json_encode([
            'success' => true,
            'appointment' => $updated,
            'payment_state' => $paymentState,
            'reversals' => $removedReversals + $reversedCount
        ]);
        exit;
    } catch (InvalidArgumentException $e) {
        $db->rollBack();
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    } catch (Throwable $e) {
        $db->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Error en transacción: ' . $e->getMessage()]);
        exit;
    }
}

if ($method === 'DELETE') {
    $id = $_GET['id'] ?? '';
    $hard = isset($_GET['hard']) && $_GET['hard'] === '1';
    $vaciar = isset($_GET['vaciar']) && $_GET['vaciar'] === '1';

    $userId = $_SESSION['user_id'] ?? null;
    $user = $userId ? $db->findById('users', $userId) : null;
    if (!$user) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Sesión requerida']);
        exit;
    }
    // Cualquier rol autenticado puede eliminar turnos (incluso con cobros activos).
    // Verificar targets antes de abrir la transacción
    $targets = [];
    if ($vaciar) {
        foreach ($db->getCollection('appointments') as $a) {
            $isDeleted = ($a['status'] ?? '') === 'Eliminado' || !empty($a['deleted_at']);
            if ($isDeleted) $targets[] = $a;
        }
    } elseif ($id) {
        $found = $db->findById('appointments', $id);
        if ($found) $targets[] = $found;
    }

    $db->beginTransaction();
    try {
        if ($vaciar) {
            foreach ($targets as $a) {
                $reversed = reverseAppointmentCharges($db, $a['id'], 'Turno eliminado definitivamente', [
                    'registeredBy' => $user['name'] ?? 'Usuario',
                    'appointmentId' => $a['id']
                ]);
                $db->logAudit('APPOINTMENT', $a['id'], 'DELETE_HARD', $a, null, $userId, [
                    'reversedMovements' => $reversed
                ]);
                $db->delete('appointments', $a['id']);
            }
            $db->commit();
            echo json_encode(['success' => true]);
            exit;
        }

        if ($id && !empty($targets)) {
            $oldApt = $targets[0];
            $reversed = reverseAppointmentCharges($db, $id, $hard ? 'Turno eliminado definitivamente' : 'Turno movido a papelera', [
                'registeredBy' => $user['name'] ?? 'Usuario',
                'appointmentId' => $id
            ]);

            if ($hard) {
                $db->delete('appointments', $id);
            } else {
                // Soft delete: conservar registro para auditoría / papelera.
                // Los cobros ya fueron revertidos, así que la cita no retiene
                // pagos activos aunque se restaure desde la papelera.
                $deletedState = computePaymentState((float)($oldApt['cost'] ?? 0), 0);
                $db->update('appointments', $id, [
                    'status' => 'Eliminado',
                    'deleted_at' => date('Y-m-d H:i:s'),
                    'payments' => [],
                    'paid_amount' => 0,
                    'balance_amount' => $deletedState['balance'],
                    'payment_status' => $deletedState['status']
                ]);
            }
            $db->logAudit(
                'APPOINTMENT',
                $id,
                $hard ? 'DELETE_HARD' : 'DELETE',
                $oldApt,
                $hard ? null : ['deleted_at' => date('Y-m-d H:i:s'), 'status' => 'Eliminado'],
                $userId,
                ['reversedMovements' => $reversed]
            );
        }

        $db->commit();
        echo json_encode(['success' => true]);
        exit;
    } catch (Throwable $e) {
        $db->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Error al eliminar el turno: ' . $e->getMessage()]);
        exit;
    }
}

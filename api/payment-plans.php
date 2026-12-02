<?php
/**
 * api/payment-plans.php - Planes de pago y cobro idempotente de cuotas.
 *
 * Contrato de idempotencia:
 *   referenceId = plan:{planId}:inst:{installmentId}:pay:{paymentId}
 *   + índice único en treasury_movements.reference_id
 *   + índice único en payment_plan_payments(reference_id)
 *
 * Permisos:
 *  - Cualquier usuario autenticado puede leer, crear, cancelar y cobrar cuotas.
 *    No hay distinción por rol: la única condición es tener sesión activa.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth-guard.php';
requireApiAuth();
$db = getDatabase();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';

function planCurrentUser($db) {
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

function requirePlanManager($user) {
    // Todos los roles tienen las mismas capacidades; basta con estar autenticado.
    if (!is_array($user) || empty($user)) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Sesión requerida']);
        exit;
    }
}

function planMoney($value) {
    return round((float)$value, 2);
}

function planMoneyCents($value) {
    return (int)round(((float)$value) * 100);
}

function planCentsToMoney($cents) {
    return round(((int)$cents) / 100, 2);
}

function planAddFrequency($date, $frequency, $steps = 1) {
    $dt = new DateTime($date);
    $frequency = strtoupper((string)$frequency);
    if ($frequency === 'WEEKLY') {
        $dt->modify('+' . (7 * $steps) . ' days');
    } elseif ($frequency === 'BIWEEKLY') {
        $dt->modify('+' . (14 * $steps) . ' days');
    } else {
        $dt->modify('+' . $steps . ' month');
    }
    return $dt->format('Y-m-d');
}

function planFindById($plans, $id) {
    foreach ($plans as $p) {
        if ((string)($p['id'] ?? '') === (string)$id) return $p;
    }
    return null;
}

function planFindInstallment($plan, $installmentId) {
    foreach (($plan['installments'] ?? []) as $idx => $inst) {
        if ((string)($inst['id'] ?? '') === (string)$installmentId) {
            return [$idx, $inst];
        }
    }
    return [null, null];
}

function planRecompute($plan) {
    $total = planMoney($plan['total'] ?? 0);
    $paid = 0.0;
    $installments = [];
    foreach (($plan['installments'] ?? []) as $inst) {
        $instPaid = planMoney($inst['paid_amount'] ?? 0);
        $instAmount = planMoney($inst['amount'] ?? 0);
        $paid += $instPaid;
        $instStatus = 'PENDING';
        if ($instPaid >= $instAmount - 0.005) {
            $instStatus = 'PAID';
        } elseif ($instPaid > 0) {
            $instStatus = 'PARTIAL';
        }
        $inst['paid_amount'] = $instPaid;
        $inst['balance_amount'] = planMoney(max(0, $instAmount - $instPaid));
        $inst['status'] = $instStatus;
        $installments[] = $inst;
    }
    $paid = planMoney($paid);
    $balance = planMoney(max(0, $total - $paid));

    $plan['installments'] = $installments;
    $plan['paid_amount'] = $paid;
    $plan['balance_amount'] = $balance;
    $plan['status'] = $balance <= 0.005 ? 'COMPLETED' : ($plan['status'] === 'CANCELLED' ? 'CANCELLED' : 'ACTIVE');
    $plan['updated_at'] = date('Y-m-d H:i:s');
    return $plan;
}

if ($method === 'GET') {
    $user = planCurrentUser($db);
    $plans = $db->getCollection('payment_plans');

    if ($action === 'detail') {
        $id = $_GET['id'] ?? '';
        $plan = planFindById($plans, $id);
        if (!$plan) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Plan de pago no encontrado']);
            exit;
        }
        echo json_encode(['success' => true, 'plan' => $plan]);
        exit;
    }

    $patientId = $_GET['patient_id'] ?? null;
    $status = $_GET['status'] ?? null;
    if ($patientId) {
        $plans = array_values(array_filter($plans, fn($p) => (string)($p['patient_id'] ?? '') === (string)$patientId));
    }
    if ($status) {
        $plans = array_values(array_filter($plans, fn($p) => strtoupper((string)($p['status'] ?? '')) === strtoupper($status)));
    }
    usort($plans, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));

    echo json_encode(['success' => true, 'plans' => $plans]);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Método HTTP no permitido']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = [];
$postAction = $input['action'] ?? $action;
$user = planCurrentUser($db);

if ($postAction === 'create') {
    requirePlanManager($user);

    $patientName = trim((string)($input['patient_name'] ?? $input['patientName'] ?? ''));
    $patientId = $input['patient_id'] ?? ($input['patientId'] ?? null);
    if ($patientName === '' && $patientId) {
        $patient = $db->findById('patients', $patientId);
        $patientName = trim((string)($patient['name'] ?? ''));
    }
    if ($patientName === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'El paciente es obligatorio']);
        exit;
    }

    $total = planMoney($input['total'] ?? 0);
    if ($total <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'El monto total debe ser mayor a 0']);
        exit;
    }

    $count = (int)($input['installments_count'] ?? $input['installmentsCount'] ?? 0);
    if ($count < 1 || $count > 60) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'La cantidad de cuotas debe estar entre 1 y 60']);
        exit;
    }

    $frequency = strtoupper(trim((string)($input['frequency'] ?? 'MONTHLY')));
    if (!in_array($frequency, ['MONTHLY', 'WEEKLY', 'BIWEEKLY'], true)) {
        $frequency = 'MONTHLY';
    }

    $startDate = trim((string)($input['start_date'] ?? $input['startDate'] ?? date('Y-m-d')));
    $startDt = DateTime::createFromFormat('Y-m-d', $startDate);
    if (!$startDt || $startDt->format('Y-m-d') !== $startDate) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'La fecha de inicio debe tener formato YYYY-MM-DD']);
        exit;
    }

    $totalCents = planMoneyCents($total);
    $baseCents = intdiv($totalCents, $count);
    $remainder = $totalCents % $count;
    if ($baseCents < 1 && $remainder < 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'El monto es demasiado bajo para la cantidad de cuotas']);
        exit;
    }

    $installments = [];
    for ($i = 0; $i < $count; $i++) {
        $cents = $baseCents + ($i === $count - 1 ? $remainder : 0);
        $due = planAddFrequency($startDate, $frequency, $i);
        $installments[] = [
            'id' => 'inst_' . bin2hex(random_bytes(6)),
            'number' => $i + 1,
            'due_date' => $due,
            'amount' => planCentsToMoney($cents),
            'paid_amount' => 0.0,
            'balance_amount' => planCentsToMoney($cents),
            'status' => 'PENDING',
            'payments' => []
        ];
    }

    $plan = planRecompute([
        'id' => 'plan_' . bin2hex(random_bytes(8)),
        'patient_id' => $patientId,
        'patient_name' => $patientName,
        'appointment_id' => $input['appointment_id'] ?? ($input['appointmentId'] ?? null),
        'professional_id' => $input['professional_id'] ?? ($input['professionalId'] ?? null),
        'total' => $total,
        'installments_count' => $count,
        'frequency' => $frequency,
        'start_date' => $startDate,
        'notes' => trim((string)($input['notes'] ?? '')),
        'status' => 'ACTIVE',
        'paid_amount' => 0.0,
        'balance_amount' => $total,
        'installments' => $installments,
        'created_at' => date('Y-m-d H:i:s'),
        'created_by' => $user['name'] ?? 'Usuario',
        'updated_at' => date('Y-m-d H:i:s')
    ]);

    $db->beginTransaction();
    try {
        $db->insert('payment_plans', $plan);
        $db->logAudit('PAYMENT_PLAN', $plan['id'], 'CREATE', null, [
            'patient_name' => $plan['patient_name'],
            'total' => $plan['total'],
            'installments_count' => $plan['installments_count']
        ], $user['id'] ?? null, ['planId' => $plan['id']]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'No se pudo crear el plan: ' . $e->getMessage()]);
        exit;
    }

    echo json_encode(['success' => true, 'plan' => $plan]);
    exit;
}

if ($postAction === 'pay') {
    requirePlanManager($user);

    $planId = trim((string)($input['planId'] ?? $input['plan_id'] ?? ''));
    $installmentId = trim((string)($input['installmentId'] ?? $input['installment_id'] ?? ''));
    $amount = planMoney($input['amount'] ?? 0);
    $canonicalMethod = normalizePaymentMethod($input['method'] ?? $input['paymentMethod'] ?? '');
    $reference = trim((string)($input['reference'] ?? ''));
    $note = trim((string)($input['note'] ?? ''));
    $paymentId = trim((string)($input['paymentId'] ?? $input['payment_id'] ?? ''));

    if ($planId === '' || $installmentId === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Plan y cuota son obligatorios']);
        exit;
    }
    if ($amount <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'El monto de la cuota debe ser mayor a 0']);
        exit;
    }
    if ($canonicalMethod === null) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Medio de pago inválido. Usá CASH o TRANSFER_QR.']);
        exit;
    }
    if ($canonicalMethod === 'TRANSFER_QR' && $reference === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'La referencia es obligatoria para pagos por TRANSFER_QR']);
        exit;
    }

    if ($paymentId === '') {
        // Clave defensiva para doble clic / reintentos sin paymentId explícito.
        $seed = implode('|', [$planId, $installmentId, $amount, $canonicalMethod, $reference]);
        $paymentId = 'pay_' . substr(hash('sha256', $seed), 0, 16);
    }

    $referenceId = 'plan:' . $planId . ':inst:' . $installmentId . ':pay:' . $paymentId;
    $accountId = resolveTreasuryAccountId($canonicalMethod);

    $db->beginTransaction();
    try {
        $plans = $db->getCollection('payment_plans');
        $plan = planFindById($plans, $planId);
        if (!$plan) {
            throw new InvalidArgumentException('Plan de pago no encontrado');
        }
        if (strtoupper((string)($plan['status'] ?? '')) === 'CANCELLED') {
            throw new InvalidArgumentException('El plan está cancelado y no admite cobros');
        }

        [$instIdx, $inst] = planFindInstallment($plan, $installmentId);
        if ($instIdx === null || !$inst) {
            throw new InvalidArgumentException('Cuota no encontrada');
        }

        // Idempotencia a nivel plan: si esta clave ya se aplicó, no duplicar.
        $already = $db->findOneBy('payment_plan_payments', 'reference_id', $referenceId);
        if (!$already && method_exists($db, 'findTreasuryMovementByReference')) {
            $existingMovement = $db->findTreasuryMovementByReference($referenceId);
            if ($existingMovement) $already = ['reference_id' => $referenceId];
        }

        $instAmount = planMoney($inst['amount'] ?? 0);
        $instPaid = planMoney($inst['paid_amount'] ?? 0);
        $remaining = planMoney(max(0, $instAmount - $instPaid));

        if (!$already) {
            if ($amount > $remaining + 0.005) {
                throw new InvalidArgumentException('El monto supera el saldo de la cuota (' . number_format($remaining, 2) . ')');
            }
            if (!$accountId) {
                throw new InvalidArgumentException('No se pudo resolver la cuenta de tesorería');
            }

            $movementResult = $db->recordTreasuryMovementIdempotent(
                $accountId,
                $amount,
                'INCOME',
                'Cobro cuota #' . ($inst['number'] ?? '?') . ' - ' . $plan['patient_name'] . ' (' . paymentMethodLabel($canonicalMethod) . ')',
                $referenceId,
                $plan['patient_id'] ?? null,
                [
                    'origin' => 'PAYMENT_PLAN_INSTALLMENT',
                    'category' => 'Plan de Pagos',
                    'personName' => $plan['patient_name'],
                    'paymentMethod' => paymentMethodLabel($canonicalMethod),
                    'paymentMethodCode' => $canonicalMethod,
                    'reference' => $reference,
                    'notes' => $note,
                    'planId' => $planId,
                    'installmentId' => $installmentId,
                    'paymentId' => $paymentId,
                    'registeredBy' => $user['name'] ?? 'Usuario'
                ]
            );

            // Otra petición concurrente ganó la carrera antes de que
            // pudiéramos insertar el movimiento. No duplicar la cuota.
            if (empty($movementResult['created'])) {
                $db->commit();
                echo json_encode([
                    'success' => true,
                    'duplicate' => true,
                    'plan' => $plan,
                    'movement' => $movementResult['movement'] ?? null,
                    'message' => 'La cuota ya estaba cobrada (idempotencia).'
                ]);
                exit;
            }

            $paymentEntry = [
                'id' => $paymentId,
                'amount' => $amount,
                'method' => $canonicalMethod,
                'methodLabel' => paymentMethodLabel($canonicalMethod),
                'reference' => $reference,
                'note' => $note,
                'date' => date('Y-m-d H:i:s'),
                'registeredBy' => $user['name'] ?? 'Usuario',
                'movementId' => $movementResult['movement']['id'] ?? null
            ];

            $inst['paid_amount'] = planMoney($instPaid + $amount);
            $inst['payments'] = is_array($inst['payments'] ?? null) ? $inst['payments'] : [];
            $inst['payments'][] = $paymentEntry;
            $plan['installments'][$instIdx] = $inst;
            $plan = planRecompute($plan);

            $db->update('payment_plans', $planId, [
                'installments' => $plan['installments'],
                'paid_amount' => $plan['paid_amount'],
                'balance_amount' => $plan['balance_amount'],
                'status' => $plan['status'],
                'updated_at' => $plan['updated_at']
            ]);

            // Registro relacional para garantizar idempotencia también en MySQL.
            try {
                $db->insert('payment_plan_payments', [
                    'id' => 'ppp_' . bin2hex(random_bytes(8)),
                    'plan_id' => $planId,
                    'installment_id' => $installmentId,
                    'payment_id' => $paymentId,
                    'reference_id' => $referenceId,
                    'amount' => $amount,
                    'method' => $canonicalMethod,
                    'reference' => $reference,
                    'movement_id' => $movementResult['movement']['id'] ?? null,
                    'notes' => $note,
                    'created_by' => $user['name'] ?? 'Usuario',
                    'created_at' => date('Y-m-d H:i:s')
                ]);
            } catch (Throwable $insertErr) {
                // Carrera de concurrencia: la clave única ya existe. El movimiento
                // también existe por su referenceId; se responde como duplicado.
                $existing = $db->findOneBy('payment_plan_payments', 'reference_id', $referenceId);
                if (!$existing) throw $insertErr;
            }

            $db->logAudit('PAYMENT_PLAN', $planId, 'PAYMENT', [
                'installment_id' => $installmentId,
                'paid_amount' => $instPaid,
                'balance_amount' => $remaining
            ], [
                'installment_id' => $installmentId,
                'amount' => $amount,
                'method' => $canonicalMethod,
                'reference_id' => $referenceId
            ], $user['id'] ?? null, ['planId' => $planId, 'installmentId' => $installmentId]);

            $db->commit();
            echo json_encode([
                'success' => true,
                'duplicate' => empty($movementResult['created']),
                'plan' => $plan,
                'movement' => $movementResult['movement'] ?? null,
                'message' => empty($movementResult['created'])
                    ? 'La cuota ya estaba cobrada (idempotencia).'
                    : 'Cuota cobrada correctamente'
            ]);
            exit;
        }

        // Duplicado exacto: devolver el estado actual sin tocar saldos.
        $db->commit();
        echo json_encode([
            'success' => true,
            'duplicate' => true,
            'plan' => $plan,
            'message' => 'La cuota ya estaba cobrada (idempotencia).'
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
        echo json_encode(['success' => false, 'error' => 'Error al cobrar la cuota: ' . $e->getMessage()]);
        exit;
    }
}

if ($postAction === 'cancel') {
    requirePlanManager($user);
    $planId = trim((string)($input['planId'] ?? $input['plan_id'] ?? ''));
    $plans = $db->getCollection('payment_plans');
    $plan = planFindById($plans, $planId);
    if (!$plan) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Plan de pago no encontrado']);
        exit;
    }
    if (planMoney($plan['paid_amount'] ?? 0) > 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'No se puede cancelar un plan con pagos registrados']);
        exit;
    }

    $db->beginTransaction();
    try {
        $db->update('payment_plans', $planId, [
            'status' => 'CANCELLED',
            'updated_at' => date('Y-m-d H:i:s')
        ]);
        $db->logAudit('PAYMENT_PLAN', $planId, 'CANCEL', ['status' => $plan['status']], ['status' => 'CANCELLED'], $user['id'] ?? null);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'No se pudo cancelar el plan: ' . $e->getMessage()]);
        exit;
    }

    $plan['status'] = 'CANCELLED';
    $plan['updated_at'] = date('Y-m-d H:i:s');
    echo json_encode(['success' => true, 'plan' => $plan]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Acción no válida']);

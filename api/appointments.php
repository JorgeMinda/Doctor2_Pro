<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth-guard.php';
requireApiAuth();
$db = getDatabase();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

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
        $role = strtolower($user['role'] ?? '');
        $allowed = in_array($role, ['admin', 'secretaria', 'secretario', 'recepcion', 'recepcionista', 'medico', 'odontologo'], true);
        if (!$allowed) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'No tenés permisos para crear citas de emergencia']);
            exit;
        }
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

    $newApt = [
        'id' => $id,
        'patient_id' => $input['patient_id'] ?? null,
        'patient_name' => $patientName,
        'patient_phone' => trim($input['patient_phone'] ?? ''),
        'patient_email' => trim($input['patient_email'] ?? ''),
        'professional_id' => $professionalId,
        'date' => $date,
        'time' => $time,
        'duration' => (int)($input['duration'] ?? 30),
        'reason' => trim($input['reason'] ?? ''),
        'status' => $input['status'] ?? 'Reservado',
        'cost' => (float)($input['cost'] ?? 0),
        'payments' => $input['payments'] ?? [],
        'observation' => trim($input['observation'] ?? ''),
        'emergencia' => $isEmergency ? 1 : 0,
        'created_at' => date('Y-m-d H:i:s')
    ];

    $db->insert('appointments', $newApt);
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

    echo json_encode(['success' => true, 'appointment' => $newApt]);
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
    }

    $newStatus = $input['status'] ?? $oldApt['status'] ?? 'Reservado';
    $isCompleting = strtolower($newStatus) === 'atendido' && strtolower($oldApt['status'] ?? '') !== 'atendido';
    $cost = (float)($input['cost'] ?? $oldApt['cost'] ?? 0);
    $observation = trim($input['observation'] ?? $oldApt['observation'] ?? '');

    // Validación de rol para marcar como "Atendido" / Completar atención
    if ($isCompleting) {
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
        $allowedCompleteRoles = ['admin', 'secretaria', 'secretario', 'recepcion', 'recepcionista', 'medico', 'odontologo'];
        if (!in_array($role, $allowedCompleteRoles, true)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'No tenés permisos para completar atenciones']);
            exit;
        }
    }

    // Iniciar transacción para atomicidad: cita + tesorería (si corresponde)
    $db->beginTransaction();

    try {
        // Check if new payments were added (pagos parciales/abonos)
        if (isset($input['payments']) && is_array($input['payments'])) {
            $oldPayments = $oldApt['payments'] ?? [];
            $newPayments = $input['payments'];

            // If new payments count is greater, process treasury ledger entries for new payments
            if (count($newPayments) > count($oldPayments)) {
                $addedCount = count($newPayments) - count($oldPayments);
                $recentPayments = array_slice($newPayments, -$addedCount);

                foreach ($recentPayments as $p) {
                    $pAmount = (float)($p['amount'] ?? 0);
                    if ($pAmount > 0) {
                        $pMethod = $p['method'] ?? 'Efectivo';
                        $accountId = $db->resolveAccountIdByMethod($pMethod);
                        $concept = "Cobro Turno #" . substr($id, -6) . " - " . ($oldApt['patient_name'] ?? 'Paciente') . " ($pMethod)";
                        $db->recordTreasuryMovement(
                            $accountId,
                            $pAmount,
                            'INCOME',
                            $concept,
                            $id, // referenceId = appointment_id para idempotencia
                            $oldApt['patient_id'] ?? null,
                            ['paymentMethod' => $pMethod, 'note' => $p['note'] ?? '']
                        );
                    }
                }
            }
        }

        // Si se completa la atención (estado -> Atendido) y hay costo, registrar ingreso en tesorería
        // Idempotencia: referenceId = appointment_id evita duplicados si se reabre y guarda
        if ($isCompleting && $cost > 0) {
            // Verificar si ya existe movimiento para este appointment_id (idempotencia)
            $existingMovements = $db->getTreasuryMovements(200);
            $alreadyRecorded = false;
            foreach ($existingMovements as $mov) {
                if (($mov['referenceId'] ?? '') === $id && ($mov['type'] ?? '') === 'INCOME') {
                    $alreadyRecorded = true;
                    break;
                }
            }

            if (!$alreadyRecorded) {
                $prof = $db->findById('professionals', $oldApt['professional_id'] ?? '');
                $profName = $prof ? $prof['name'] : 'Profesional';
                $method = 'Efectivo'; // Default, se puede extender con campo payment_method en la cita
                $accountId = $db->resolveAccountIdByMethod($method);
                $concept = "Atención completada: " . ($oldApt['reason'] ?? 'Consulta médica') . " - Dr. $profName";

                $db->recordTreasuryMovement(
                    $accountId,
                    $cost,
                    'INCOME',
                    $concept,
                    $id, // referenceId = appointment_id (clave idempotente)
                    $oldApt['patient_id'] ?? null,
                    [
                        'paymentMethod' => $method,
                        'category' => 'Consulta / Atención',
                        'note' => $observation,
                        'completedBy' => $user['name'] ?? 'Usuario'
                    ]
                );
            }
        }

        $updated = $db->update('appointments', $id, $input);
        $db->logAudit('APPOINTMENT', $id, 'UPDATE', $oldApt, $input);

        $db->commit();

        echo json_encode(['success' => true, 'appointment' => $updated]);
        exit;
    } catch (Exception $e) {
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

    if ($vaciar) {
        // Hard delete de todas las citas eliminadas (papelera)
        $all = $db->getCollection('appointments');
        foreach ($all as $a) {
            $isDeleted = ($a['status'] ?? '') === 'Eliminado' || !empty($a['deleted_at']);
            if ($isDeleted) {
                $db->logAudit('APPOINTMENT', $a['id'], 'DELETE_HARD', $a, null);
                $db->delete('appointments', $a['id']);
            }
        }
        echo json_encode(['success' => true]);
        exit;
    }

    if ($id) {
        $oldApt = $db->findById('appointments', $id);
        if ($oldApt) {
            if ($hard) {
                $db->delete('appointments', $id);
            } else {
                // Soft delete: conservar registro para auditoría / papelera
                try {
                    $db->update('appointments', $id, [
                        'status' => 'Eliminado',
                        'deleted_at' => date('Y-m-d H:i:s')
                    ]);
                } catch (Exception $e) {
                    $db->update('appointments', $id, ['status' => 'Eliminado']);
                }
            }
            $db->logAudit('APPOINTMENT', $id, $hard ? 'DELETE_HARD' : 'DELETE', $oldApt, $hard ? null : ['deleted_at' => date('Y-m-d H:i:s'), 'status' => 'Eliminado']);
        }
    }
    echo json_encode(['success' => true]);
    exit;
}

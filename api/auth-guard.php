<?php
/**
 * api/auth-guard.php - Middleware de Verificación de Autenticación
 * Protege los endpoints de la API verificando sesión de PHP o Token Bearer.
 */

function requireApiAuth() {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    // 1. Verificar sesión activa por cookie
    if (!empty($_SESSION['user_id'])) {
        return $_SESSION['user_id'];
    }

    // 2. Verificar encabezado Authorization (Bearer <base64>)
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (empty($authHeader) && function_exists('apache_request_headers')) {
        $apacheHeaders = apache_request_headers();
        $authHeader = $apacheHeaders['Authorization'] ?? $apacheHeaders['authorization'] ?? '';
    }

    if (preg_match('/Bearer\s+(\S+)/i', $authHeader, $matches)) {
        $token = $matches[1];
        $decoded = base64_decode($token, true);
        if ($decoded && strpos($decoded, ':') !== false) {
            $parts = explode(':', $decoded, 2);
            $userId = $parts[0] ?? '';
            if (!empty($userId)) {
                return $userId;
            }
        }
    }

    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => '401 Unauthorized: Sesión profesional requerida'
    ]);
    exit;
}

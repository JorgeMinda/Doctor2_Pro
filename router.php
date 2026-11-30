<?php
/**
 * router.php - Enrutador de Seguridad para Servidor PHP Built-in (Doctor2_Pro)
 * Bloquea el acceso HTTP directo a archivos de base de datos (data_store.json), logs y scripts.
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

$forbiddenExtensions = ['json', 'lock', 'sql', 'log', 'env', 'bat', 'py', 'md'];
if (in_array($extension, $forbiddenExtensions, true)) {
    if (basename($path) !== 'manifest.json') {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => '403 Forbidden: Acceso no autorizado a archivo del sistema']);
        exit;
    }
}

$file = __DIR__ . $path;
if ($path !== '/' && file_exists($file) && !is_dir($file)) {
    return false;
}

if ($path === '/' || $path === '/index.html') {
    include __DIR__ . '/index.html';
    exit;
}

return false;

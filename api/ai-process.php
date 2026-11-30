<?php
/**
 * api/ai-process.php - Procesador de IA para Historia Clínica Estructurada
 * Recibe texto por POST (JSON o form-data), lo envía a un modelo LLM y devuelve JSON estructurado.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$rawInput = file_get_contents('php://input');
$inputData = json_decode($rawInput, true) ?: $_POST;

$aiMode = $inputData['mode'] ?? 'cloud';
$model = $inputData['model'] ?? null;
$rawText = trim($inputData['text'] ?? '');

if (empty($rawText)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Texto clínico no proporcionado']);
    exit;
}

$apiEndpoint = null;
$apiKey = null;

if ($aiMode === 'local') {
    $apiEndpoint = 'http://localhost:11434/api/chat';
} else {
    $apiKey = $inputData['api_key'] ?? getenv('OPENAI_API_KEY') ?: '';
    if (empty($apiKey)) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'API Key requerida para modo cloud']);
        exit;
    }
}

$prompt = <<<PROMPTEOF
Eres un asistente de IA para un sistema de gestión clínica odontológica y médica.
Extrae la información del siguiente texto y devuelve EXCLUSIVAMENTE un objeto JSON válido con este esquema:
{
  "motivo": "Motivo de consulta principal (máx 100 caracteres)",
  "cie10": "Código CIE-10 del diagnóstico (ej: K02.1, K05.0, K03.9) - si no se encuentra, usa 'K02.9'",
  "pieza": "Número de pieza dental FDI (11-48) o 'Ninguna' si no aplica",
  "tratamiento": "Tratamiento o procedimiento sugerido (máx 200 caracteres)",
  "confidence": 0.95
}
Texto clínico a analizar:
PROMPTEOF;

$fullPrompt = $prompt . "\n\nTexto: " . $rawText;

if ($aiMode === 'local') {
    $payload = [
        'model' => $model ?? 'llama3:8b',
        'messages' => [
            ['role' => 'user', 'content' => $fullPrompt]
        ],
        'stream' => false,
        'options' => [
            'temperature' => 0.1,
            'top_p' => 0.9
        ]
    ];
} else {
    $payload = [
        'model' => $model ?? 'gpt-4o-mini',
        'messages' => [
            ['role' => 'system', 'content' => 'Responde únicamente con formato JSON válido.'],
            ['role' => 'user', 'content' => $fullPrompt]
        ],
        'temperature' => 0.1,
        'max_tokens' => 500
    ];
}

$ch = curl_init();
$headers = ['Content-Type: application/json'];

if ($aiMode === 'local') {
    curl_setopt($ch, CURLOPT_URL, $apiEndpoint);
} else {
    curl_setopt($ch, CURLOPT_URL, 'https://api.openai.com/v1/chat/completions');
    $headers[] = 'Authorization: Bearer ' . $apiKey;
}

curl_setopt($ch, CURLOPT_POST, 1);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
curl_setopt($ch, CURLOPT_TIMEOUT, 30);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr = curl_error($ch);
curl_close($ch);

$aiResponse = '';
if ($httpCode === 200 && $response) {
    $result = json_decode($response, true);
    if ($aiMode === 'local') {
        $aiResponse = $result['message']['content'] ?? ($result['choices'][0]['message']['content'] ?? '');
    } else {
        $aiResponse = $result['choices'][0]['message']['content'] ?? '';
    }
} else {
    http_response_code($httpCode >= 400 ? $httpCode : 502);
    echo json_encode([
        'success' => false,
        'error' => 'Error en comunicación con modelo de IA: ' . ($curlErr ?: $response),
        'mode' => $aiMode
    ]);
    exit;
}

// Parsear respuesta JSON de la IA
$cleanResponse = trim($aiResponse);
$startPos = strpos($cleanResponse, '{');
$endPos = strrpos($cleanResponse, '}');

if ($startPos !== false && $endPos !== false) {
    $jsonStr = substr($cleanResponse, $startPos, $endPos - $startPos + 1);
    $parsed = json_decode($jsonStr, true);

    if (is_array($parsed)) {
        echo json_encode([
            'success' => true,
            'motivo' => mb_substr($parsed['motivo'] ?? 'Consulta general', 0, 100),
            'cie10' => $parsed['cie10'] ?? 'K02.9',
            'pieza' => $parsed['pieza'] ?? 'Ninguna',
            'tratamiento' => mb_substr($parsed['tratamiento'] ?? 'Evaluación clínica', 0, 200),
            'confidence' => (float)($parsed['confidence'] ?? 0.8),
            'raw_text' => $rawText,
            'mode' => $aiMode
        ]);
        exit;
    }
}

http_response_code(422);
echo json_encode([
    'success' => false,
    'error' => 'No se pudo parsear respuesta JSON de la IA',
    'raw_ai_response' => $aiResponse
]);

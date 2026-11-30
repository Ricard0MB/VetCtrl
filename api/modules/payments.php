<?php
// api/modules/payments.php
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/auth.php';

$user = requireAuth();
$db = getDB();

// 👇 NUEVA LÓGICA: OBTENER LISTA DE PENDIENTES POR PAGAR
$action = $_GET['action'] ?? 'create';

if ($action === 'pendientes') {
    $tipo = $_GET['tipo'] ?? '';
    $isOwner = ($user['role_name'] === 'Propietario');
    
    // Filtro de seguridad: si es un cliente, solo ve sus propias mascotas
    $ownerFilter = $isOwner ? " AND p.owner_id = " . (int)$user['id'] : "";

    try {
        if ($tipo === 'consulta') {
            // 👇 QUITAMOS EL 'WHERE c.status = PENDIENTE' PORQUE NO EXISTE EN TU BD
            $stmt = $db->query("
                SELECT c.id, p.name as pet_name, 
                       COALESCE(c.reason, c.diagnosis, 'Consulta General') as descripcion, 
                       c.consultation_date as fecha
                FROM consultations c
                JOIN pets p ON c.pet_id = p.id
                WHERE 1=1 $ownerFilter
                ORDER BY c.consultation_date DESC
            ");
            jsonSuccess($stmt->fetchAll(PDO::FETCH_ASSOC));
            exit;
        } 
        elseif ($tipo === 'vacuna') {
            // ⚠️ Asumiendo que tu tabla se llama 'vaccines' y tiene 'application_date'
            $stmt = $db->query("
                SELECT v.id, p.name as pet_name, vt.name as descripcion, v.application_date as fecha
                FROM vaccines v
                JOIN pets p ON v.pet_id = p.id
                LEFT JOIN vaccine_types vt ON v.vaccine_type_id = vt.id
                WHERE 1=1 $ownerFilter
                ORDER BY v.application_date DESC
            ");
            jsonSuccess($stmt->fetchAll(PDO::FETCH_ASSOC));
            exit;
        }
        elseif ($tipo === 'tratamiento') {
            // ⚠️ Asumiendo que tu tabla se llama 'treatments' y tiene 'title'
            $stmt = $db->query("
                SELECT t.id, p.name as pet_name, t.title as descripcion, t.start_date as fecha
                FROM treatments t
                JOIN pets p ON t.pet_id = p.id
                WHERE 1=1 $ownerFilter
                ORDER BY t.start_date DESC
            ");
            jsonSuccess($stmt->fetchAll(PDO::FETCH_ASSOC));
            exit;
        }
    } catch (Exception $e) {
        jsonError('Error al buscar pendientes: ' . $e->getMessage(), 500);
    }
}

// --- FLUJO NORMAL DE CREACIÓN DE PAGO ---
$body = getJsonBody();
$cita_id = $body['cita_id'] ?? null;
$monto_usd = $body['monto_usd'] ?? 0;
$concepto = $body['concepto'] ?? 'Servicio Veterinario';

// --- 1. Obtener tasa BCV desde Cotizave (CORREGIDO) ---
$ch = curl_init('https://api.cotizave.com/v2/fx/VE/rates/ve-bcv'); // URL correcta
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'X-API-Key: ' . getenv('COTIZAVE_API_KEY'),
    'Accept: application/json'
]);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$res = curl_exec($ch);
$curl_error_cotizave = curl_error($ch);
$http_code_cotizave = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($res === false || $curl_error_cotizave || $http_code_cotizave !== 200) {
    jsonError('Error al conectar con Cotizave. Código HTTP: ' . $http_code_cotizave . '. Error: ' . $curl_error_cotizave, 500);
}

$data = json_decode($res, true);
$tasa_bcv = $data['mid'] ?? 0; // El campo correcto es 'mid'

if ($tasa_bcv <= 0) {
    jsonError('No se pudo obtener la tasa BCV. Respuesta de Cotizave: ' . $res, 500);
}

$monto_ves = $monto_usd * $tasa_bcv;

// --- 2. Crear link de pago en WayuPay (sandbox) ---
$wayuPayload = [
    'amount' => [
        'value' => round($monto_ves, 2),
        'currency' => 'VES'
    ],
    'product_name' => $concepto,
    'product_description' => 'Pago procesado por VetCtrl',
];

$payloadJson = json_encode($wayuPayload);

$publicKey = getenv('WAYU_PUBLIC_KEY'); // pk_sbox_...
$secretKey = getenv('WAYU_SECRET_KEY'); // sk_sbox_...

if (!$publicKey || !$secretKey) {
    jsonError('Faltan las claves de WayuPay en las variables de entorno.', 500);
}

// Firma: HMAC-SHA256( publicKey + ":" + timestamp , secretKey )
$timestamp = (string) time();
$message   = $publicKey . ':' . $timestamp;
$signature = hash_hmac('sha256', $message, $secretKey);

$ch = curl_init('https://api-sandbox.wayu.app/checkout/generate-payment-url');
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $payloadJson);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'X-Public-Key: ' . $publicKey,
    'X-Signature: '  . $signature,
    'X-Timestamp: '  . $timestamp,
]);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$wayuRes = curl_exec($ch);
$http_code_wayu = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_error_wayu = curl_error($ch);
curl_close($ch);

// --- 3. Validar respuesta de WayuPay ---
if ($wayuRes === false || $curl_error_wayu) {
    jsonError('Error de conexión con WayuPay: ' . $curl_error_wayu, 500);
}

$wayuData = json_decode($wayuRes, true);

if ($http_code_wayu < 200 || $http_code_wayu >= 300) {
    $msj_error = $wayuData['message'] ?? $wayuData['detail'] ?? $wayuRes;
    jsonError('WayuPay rechazó la petición (HTTP ' . $http_code_wayu . '): ' . $msj_error, 500);
}

$payment_link    = $wayuData['payment_url']    ?? null;
$transaction_id  = $wayuData['transaction_id'] ?? null;

if (!$payment_link) {
    jsonError('WayuPay no devolvió payment_url. Respuesta: ' . json_encode($wayuData), 500);
}

// --- 4. Guardar en la BD ---
try {
    $stmt = $db->prepare("INSERT INTO payments (cita_id, monto_usd, monto_ves, tasa_bcv, estado, id_transaccion_pasarela) VALUES (?, ?, ?, ?, 'pending', ?)");
    $stmt->execute([$cita_id, $monto_usd, $monto_ves, $tasa_bcv, $transaction_id]);
} catch (Exception $e) {
    error_log("Error al guardar pago en BD: " . $e->getMessage());
}

// --- 5. Devolver éxito ---
jsonSuccess([
    'payment_link' => $payment_link,
    'transaction_id' => $transaction_id
]);

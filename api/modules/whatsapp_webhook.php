<?php
// api/modules/whatsapp_webhook.php
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/response.php';

// 1. Verificación de Meta (GET) - Requisito oficial de WhatsApp
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $mode = $_GET['hub_mode'] ?? '';
    $token = $_GET['hub_verify_token'] ?? '';
    $challenge = $_GET['hub_challenge'] ?? '';
    
    // En producción, este token debe coincidir con el que configures en Meta
    $myToken = 'vetctrl_secret_token_123'; 

    if ($mode === 'subscribe' && $token === $myToken) {
        http_response_code(200);
        echo $challenge; // Meta requiere que devuelvas el challenge
        exit;
    }
    http_response_code(403);
    exit('Token inválido');
}

// 2. Recepción de Mensajes (POST)
$input = file_get_contents('php://input');
$data = json_decode($input, true);

// Validar que sea un mensaje real de WhatsApp
if (isset($data['entry'][0]['changes'][0]['value']['messages'][0])) {
    $messageObj = $data['entry'][0]['changes'][0]['value']['messages'][0];
    $fromPhone = $messageObj['from']; // Número del cliente
    $messageText = $messageObj['text']['body'] ?? '';

    if ($messageText) {
        $db = getDB();

        // Buscamos al usuario en la BD por su número de teléfono
        $stmt = $db->prepare("SELECT id, username FROM users WHERE phone = ? LIMIT 1");
        $stmt->execute([$fromPhone]);
        $user = $stmt->fetch();

        // 👇 LÓGICA CORREGIDA: Guardar en bitácora siempre, exista o no el usuario
        if ($user) {
            $roleId = $user['id'];
            $username = $user['username'];
            $botReply = "Hola {$user['username']}, soy VetBot. He recibido tu mensaje: '{$messageText}'. ¿En qué te puedo ayudar?";
        } else {
            $roleId = 0; // 0 indica que es un número no registrado
            $username = "Desconocido ($fromPhone)";
            $botReply = "Hola, soy VetBot. He recibido tu mensaje: '{$messageText}'. ¿En qué te puedo ayudar?";
        }

        // Registrar en bitácora SIEMPRE
        $db->prepare("INSERT INTO db_bitacora (role_id, username, action, timestamp) VALUES (?, ?, ?, NOW())")
           ->execute([$roleId, $username, "WhatsApp recibido de $fromPhone: $messageText"]);

        // En producción, aquí llamarías a la API de Meta para enviar el mensaje de vuelta:
        /*
        $metaUrl = "https://graph.facebook.com/v18.0/TU_PHONE_NUMBER_ID/messages";
        $metaPayload = [
            "messaging_product" => "whatsapp",
            "to" => $fromPhone,
            "text" => ["body" => $botReply]
        ];
        // cURL para enviar a Meta...
        */
    }
}

// Meta SIEMPRE requiere que respondas 200 OK rápidamente
http_response_code(200);
echo json_encode(['status' => 'received']);

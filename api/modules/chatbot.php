<?php
// api/modules/chatbot.php - Versión Definitiva y Estable

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/auth.php';

$method = getMethod();
if ($method !== 'POST') jsonError('Método no permitido', 405);

$user = requireAuth();
$db = getDB();
$body = getJsonBody();
$message = trim($body['message'] ?? '');
if (empty($message)) jsonError('El mensaje no puede estar vacío', 400);

// 1. Obtener mascotas según el ROL
$isOwner = ($user['role_name'] === 'Propietario');

if ($isOwner) {
    $stmtPets = $db->prepare("SELECT p.id, p.name, pt.name AS species_name FROM pets p LEFT JOIN pet_types pt ON p.type_id = pt.id WHERE p.owner_id = :id");
    $stmtPets->execute([':id' => $user['id']]);
} else {
    $stmtPets = $db->query("SELECT p.id, p.name, pt.name AS species_name FROM pets p LEFT JOIN pet_types pt ON p.type_id = pt.id");
}
$mascotas = $stmtPets->fetchAll();

$listaMascotasTexto = "";
foreach ($mascotas as $m) {
    $listaMascotasTexto .= "- ID: " . $m['id'] . ", Nombre: " . $m['name'] . ", Especie: " . $m['species_name'] . "\n";
}

// 2. Obtener lista de Veterinarios
$stmtVets = $db->query("SELECT id, username, specialty FROM users WHERE role_id = 1");
$vets = $stmtVets->fetchAll();
$listaVetsTexto = "";
foreach ($vets as $v) {
    $listaVetsTexto .= "- ID: " . $v['id'] . ", Nombre: Dr(a). " . $v['username'] . "\n";
}

// Estadísticas
$stmtStats = $db->prepare("
    SELECT 
        (SELECT COUNT(*) FROM pets WHERE owner_id = :id1) as total_pets,
        (SELECT COUNT(*) FROM appointments WHERE attendant_id = :id2 AND status = 'PENDIENTE') as citas_pendientes
");
$stmtStats->execute([':id1' => $user['id'], ':id2' => $user['id']]);
$stats = $stmtStats->fetch();

$permisoRegistro = $isOwner ? "NO puedes registrar mascotas. Solo el admin/vet puede." : "SÍ puedes registrar mascotas para cualquier dueño.";

// 3. Armar el prompt
$prompt  = "Eres VetBot, el asistente virtual de VetCtrl.\n";
$prompt .= "Usuario: '" . $user['username'] . "' | Rol: '" . $user['role_name'] . "'\n";
$prompt .= "Mascotas accesibles:\n" . $listaMascotasTexto . "\n";
$prompt .= "Veterinarios disponibles:\n" . $listaVetsTexto . "\n";
$prompt .= "Regla de tu rol: " . $permisoRegistro . "\n";
$prompt .= "Estadísticas actuales: " . $stats['total_pets'] . " mascotas, " . $stats['citas_pendientes'] . " citas pendientes.\n\n";
$prompt .= "REGLAS DE RESPUESTA (obligatorias):\n";
$prompt .= "- Si el usuario envía '🩺 Consulta médica' o pregunta por síntomas/salud -> Responde amablemente y SIEMPRE termina con este texto exacto en una línea aparte: '⚠️ Recuerde que esta información es solo un consejo orientativo y no reemplaza una visita al especialista veterinario.'\n";
$prompt .= "- Si el usuario pide AGENDAR una cita -> Pregúntale con cuál de los veterinarios de la lista desea atenderse si no lo ha dicho. Si ya tienes los datos, responde ÚNICAMENTE con este JSON: {\"accion\":\"agendar_cita\",\"pet_id\":ID,\"vet_id\":ID_VETERINARIO,\"fecha\":\"YYYY-MM-DD HH:MM:SS\",\"motivo\":\"texto\"}\n";
$prompt .= "- Si el usuario pide REGISTRAR una mascota y eres Admin/Vet -> Si faltan datos, pregúntalos. Si los tienes, responde SOLO con JSON: {\"accion\":\"registrar_mascota\",\"nombre\":\"texto\",\"especie\":\"texto\",\"genero\":\"Macho/Hembra\"}\n";
$prompt .= "- Si el usuario pide EDITAR una mascota -> Pregúntale qué desea cambiar. Si ya lo dijo, responde SOLO con JSON: {\"accion\":\"editar_mascota\",\"pet_id\":ID,\"nombre\":\"texto\"}\n";
$prompt .= "- Si hay AMBIGÜEDAD -> responde ÚNICAMENTE con este JSON: {\"accion\":\"pedir_aclaracion\",\"pregunta\":\"texto\",\"opciones\":[{\"id\":1,\"texto\":\"Luna (Perro)\"}]}\n";
$prompt .= "- Para CUALQUIER OTRA COSA -> responde en TEXTO PLANO, sin JSON.\n\n";
$prompt .= "NUNCA mezcles texto y JSON. NUNCA uses bloques de código.\n\n";
$prompt .= "Pregunta: " . $message;

// 4. Llamada a Gemini (Configuración limpia y rápida)
$apiKey = getenv('GEMINI_API_KEY');
if (!$apiKey) jsonError('Error de configuración: Falta GEMINI_API_KEY', 500);
// 👇 Usamos gemini-1.5-flash por defecto que es el más rápido y estable
$modelo = getenv('GEMINI_MODEL') ?: 'gemini-3.1-flash-lite'; 
$url = "https://generativelanguage.googleapis.com/v1beta/models/" . $modelo . ":generateContent?key=" . $apiKey;

$data = [
    "contents" => [["parts" => [["text" => $prompt]]]]
    // 👇 QUITAMOS el thinkingConfig y maxOutputTokens para que no falle
];

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_TIMEOUT, 30); 
$response = curl_exec($ch);
$curlErr = curl_error($ch);
curl_close($ch);

if ($response === false) jsonError('Error de conexión: ' . $curlErr, 502);

// 👇 ESTO ES PARA DEBUG. Si falla, mira los logs en Render
error_log("GEMINI RAW RESPONSE: " . $response); 

$json = json_decode($response, true);

// 👇 NUEVO: Mostrar si Google devolvió un error
if (isset($json['error'])) {
    $errorMsg = $json['error']['message'] ?? 'Error desconocido de Google';
    jsonSuccess(['reply' => ['texto' => "⚠️ Error de Gemini: " . $errorMsg]]);
    exit;
}

$textoIA = trim($json['candidates'][0]['content']['parts'][0]['text'] ?? '');

// 👇 NUEVO: Mostrar si la respuesta vino vacía
if ($textoIA === '') {
    jsonSuccess(['reply' => ['texto' => "⚠️ Gemini no devolvió texto. Respuesta cruda: " . substr($response, 0, 100)]]);
    exit;
}

$responsePayload = ['texto' => 'No entendí tu solicitud.'];

// 5. Parseo tolerante
if ($textoIA !== '') {
    $jsonLimpio = trim($textoIA);
    if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $jsonLimpio, $m)) {
        $jsonLimpio = $m[1];
    }
    $jsonLimpio = str_replace(['“', '”', '‘', '’'], ['"', '"', "'", "'"], $jsonLimpio);
    if (preg_match('/\{.*\}/s', $jsonLimpio, $m2)) {
        $jsonLimpio = $m2[0];
    }

    $accionData = json_decode($jsonLimpio, true);

    if (is_array($accionData) && isset($accionData['accion'])) {
        try {
            if ($accionData['accion'] === 'pedir_aclaracion') {
                $responsePayload = ['tipo' => 'opciones', 'pregunta' => $accionData['pregunta'], 'opciones' => $accionData['opciones']];
            } 
            elseif ($accionData['accion'] === 'agendar_cita') {
                $pet_id = (int)($accionData['pet_id'] ?? 0);
                $vet_id = (int)($accionData['vet_id'] ?? $user['id']);
                $fecha = $accionData['fecha'] ?? '';
                $motivo = $accionData['motivo'] ?? '';

                $stmtCheck = $db->prepare("SELECT owner_id FROM pets WHERE id = :id");
                $stmtCheck->execute([':id' => $pet_id]);
                $dueno = $stmtCheck->fetch();

                if ($pet_id <= 0 || ($isOwner && (int)$dueno['owner_id'] !== (int)$user['id'])) {
                    $responsePayload = ['texto' => "❌ No tienes permiso o la mascota no es válida."];
                } else {
                    $stmtCheckVet = $db->prepare("SELECT id FROM appointments WHERE attendant_id = :vet_id AND appointment_date = :date AND status != 'CANCELADA'");
                    $stmtCheckVet->execute([':vet_id' => $vet_id, ':date' => $fecha]);

                    if ($stmtCheckVet->rowCount() > 0) {
                        $responsePayload = ['texto' => "❌ El veterinario seleccionado ya tiene una cita en ese horario."];
                    } else {
                        $stmt = $db->prepare("INSERT INTO appointments (pet_id, attendant_id, appointment_date, reason, status) VALUES (:pet_id, :attendant_id, :date, :reason, 'PENDIENTE')");
                        $stmt->execute([':pet_id' => $pet_id, ':attendant_id' => $vet_id, ':date' => $fecha, ':reason' => "IA: " . $motivo]);
                        $responsePayload = ['texto' => "✅ He agendado la cita con el especialista para el día **" . $fecha . "**."];
                    }
                }
            }
            elseif ($accionData['accion'] === 'registrar_mascota') {
                if ($isOwner) {
                    $responsePayload = ['texto' => "❌ Los propietarios no pueden registrar mascotas desde el chat."];
                } else {
                    $especie = $accionData['especie'] ?? '';
                    $stmtEsp = $db->prepare("SELECT id FROM pet_types WHERE name LIKE :e LIMIT 1");
                    $stmtEsp->execute([':e' => "%" . $especie . "%"]);
                    $tipo = $stmtEsp->fetch();
                    if ($tipo) {
                        $stmt = $db->prepare("INSERT INTO pets (name, owner_id, attendant_id, type_id, gender, created_at) VALUES (:name, :owner, :attendant, :type, :gender, NOW())");
                        $stmt->execute([':name' => $accionData['nombre'], ':owner' => $user['id'], ':attendant' => $user['id'], ':type' => $tipo['id'], ':gender' => $accionData['genero']]);
                        $responsePayload = ['texto' => "✅ ¡Paciente **" . $accionData['nombre'] . "** registrado con éxito!"];
                    } else {
                        $responsePayload = ['texto' => "❌ Especie '" . $especie . "' no válida o no existe."];
                    }
                }
            }
            elseif ($accionData['accion'] === 'editar_mascota') {
                $pet_id = (int)($accionData['pet_id'] ?? 0);
                $stmtCheck = $db->prepare("SELECT owner_id FROM pets WHERE id = :id");
                $stmtCheck->execute([':id' => $pet_id]);
                $dueno = $stmtCheck->fetch();
                
                if ($pet_id <= 0 || ($isOwner && (int)$dueno['owner_id'] !== (int)$user['id'])) {
                    $responsePayload = ['texto' => "❌ No tienes permiso para editar esa mascota."];
                } else {
                    $stmt = $db->prepare("UPDATE pets SET name = :name WHERE id = :id");
                    $stmt->execute([':name' => $accionData['nombre'], ':id' => $pet_id]);
                    $responsePayload = ['texto' => "✅ He actualizado el nombre de la mascota a **" . $accionData['nombre'] . "**."];
                }
            }
        } catch (Exception $e) {
            error_log("Error acción: " . $e->getMessage());
        }
    } else {
        if (stripos($message, 'consulta') !== false || stripos($message, 'síntoma') !== false || stripos($message, 'duele') !== false || stripos($message, 'salud') !== false) {
            if (strpos($textoIA, '⚠️ Recuerde') === false) {
                $textoIA .= "\n\n⚠️ Recuerde que esta información es solo un consejo orientativo y no reemplaza una visita al especialista veterinario.";
            }
        }
        $responsePayload = ['texto' => $textoIA];
    }
}

jsonSuccess(['reply' => $responsePayload], 'Respuesta del bot');

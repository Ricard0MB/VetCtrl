<?php
// api/modules/vets.php
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/auth.php';

$user = requireRole(['admin']); // Solo el admin puede gestionar vets
$db = getDB();
$method = getMethod();
$body = getJsonBody();
$action = $_GET['action'] ?? '';
$vet_id = $_GET['id'] ?? 0;

// 1. LISTAR VETERINARIOS
if ($method === 'GET' && $action === 'list') {
    $stmt = $db->query("SELECT id, username, email, specialty, license_number, phone FROM users WHERE role_id = 1");
    jsonSuccess($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// 2. ESTADÍSTICAS
if ($method === 'GET' && $action === 'stats') {
    $id = (int)$_GET['id'];
    $sql = "
        SELECT 
            (SELECT COUNT(DISTINCT pet_id) FROM consultations WHERE attendant_id = ? AND MONTH(consultation_date) = MONTH(CURRENT_DATE())) as pacientes_atendidos,
            (SELECT COUNT(*) FROM consultations WHERE attendant_id = ? AND MONTH(consultation_date) = MONTH(CURRENT_DATE())) as total_consultas,
            (SELECT COUNT(*) FROM vaccines WHERE attendant_id = ? AND MONTH(application_date) = MONTH(CURRENT_DATE())) as vacunas_aplicadas,
            (SELECT COUNT(*) FROM treatments WHERE attendant_id = ? AND MONTH(start_date) = MONTH(CURRENT_DATE())) as tratamientos
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute([$id, $id, $id, $id]);
    $stats = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $stmtName = $db->prepare("SELECT username FROM users WHERE id = ?");
    $stmtName->execute([$id]);
    $stats['vet_name'] = $stmtName->fetchColumn() ?: 'Veterinario';
    
    jsonSuccess($stats);
    exit;
}

// 3. CREAR VETERINARIO
if ($method === 'POST') {
    $username = trim($body['username'] ?? '');
    $email = trim($body['email'] ?? '');
    $password = $body['password'] ?? '';
    $specialty = trim($body['specialty'] ?? 'General');
    $license = trim($body['license_number'] ?? '');
    $phone = trim($body['phone'] ?? '');

    if (!$username || !$email || !$password) {
        jsonError('Nombre, correo y contraseña son obligatorios', 400);
    }

    $hashed = password_hash($password, PASSWORD_DEFAULT);
    
    try {
        // Asumiendo que role_id = 1 es Veterinario
        $stmt = $db->prepare("INSERT INTO users (username, email, password, role_id, specialty, license_number, phone, created_at) VALUES (?, ?, ?, 1, ?, ?, ?, NOW())");
        $stmt->execute([$username, $email, $hashed, $specialty, $license, $phone]);
        jsonSuccess(['id' => $db->lastInsertId()], 'Veterinario registrado');
    } catch (Exception $e) {
        jsonError('Error al registrar: ' . $e->getMessage(), 500);
    }
    exit;
}

// 4. ACTUALIZAR VETERINARIO
if ($method === 'PUT' && $vet_id) {
    $specialty = trim($body['specialty'] ?? 'General');
    $license = trim($body['license_number'] ?? '');
    $phone = trim($body['phone'] ?? '');
    $username = trim($body['username'] ?? '');
    
    $stmt = $db->prepare("UPDATE users SET username = ?, specialty = ?, license_number = ?, phone = ? WHERE id = ?");
    $stmt->execute([$username, $specialty, $license, $phone, $vet_id]);
    jsonSuccess(null, 'Veterinario actualizado');
    exit;
}

// 5. ELIMINAR VETERINARIO
if ($method === 'DELETE' && $vet_id) {
    $stmt = $db->prepare("DELETE FROM users WHERE id = ? AND role_id = 1");
    $stmt->execute([$vet_id]);
    jsonSuccess(null, 'Veterinario eliminado');
    exit;
}

jsonError('Acción no válida', 400);

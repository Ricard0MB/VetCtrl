<?php
// api/modules/vets.php
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/auth.php';

$user = requireAuth();
$db = getDB();
$action = $_GET['action'] ?? 'list';

if ($action === 'stats') {
    $vet_id = (int)($_GET['id'] ?? 0);
    
    // Consultas SQL para contar la actividad del mes actual
    $sql = "
        SELECT 
            (SELECT COUNT(DISTINCT pet_id) FROM consultations WHERE attendant_id = ? AND MONTH(consultation_date) = MONTH(CURRENT_DATE())) as pacientes_atendidos,
            (SELECT COUNT(*) FROM consultations WHERE attendant_id = ? AND MONTH(consultation_date) = MONTH(CURRENT_DATE())) as total_consultas,
            (SELECT COUNT(*) FROM vaccines WHERE attendant_id = ? AND MONTH(application_date) = MONTH(CURRENT_DATE())) as vacunas_aplicadas,
            (SELECT COUNT(*) FROM treatments WHERE attendant_id = ? AND MONTH(start_date) = MONTH(CURRENT_DATE())) as tratamientos
    ";
    
    // En vets.php, cambia el jsonSuccess final por:
$stmtName = $db->prepare("SELECT username FROM users WHERE id = ?");
$stmtName->execute([$vetId]);
$vetName = $stmtName->fetchColumn();

$stats['vet_name'] = $vetName;
jsonSuccess($stats);
    exit;
}
?>

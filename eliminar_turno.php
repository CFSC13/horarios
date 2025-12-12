<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/auth.php';
requerir_login();

$id = (int)($_GET['id'] ?? 0);
if ($id) {
    $pdo->prepare("DELETE FROM turnos WHERE id = ?")->execute([$id]);
}
header('Location: asignar_turnos.php');
exit;
?>

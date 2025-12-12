<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/config.php';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title><?= APP_NAME ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="styles.css">
</head>
<body>
<header class="topbar">
    <div class="topbar-left">
        <h1><?= APP_NAME ?></h1>
    </div>
    <div class="topbar-right">
        <?php if (usuario_actual()): ?>
            <span>👩‍🏫 <?= htmlspecialchars(usuario_actual()['nombre']) ?></span>
            <a href="index.php" class="btn-link">Inicio</a>
            <a href="profesores.php" class="btn-link">Profesores</a>
            <a href="materias.php" class="btn-link">Materias</a>
            <a href="disponibilidad.php" class="btn-link">Disponibilidad</a>
            <a href="asignar_turnos.php" class="btn-link">Asignar turnos</a>
            <a href="asignacion_automatica.php" class="btn-link">Autoasignación</a>
            <a href="logout.php" class="btn-link btn-danger">Salir</a>
        <?php endif; ?>
    </div>
</header>
<main class="container">

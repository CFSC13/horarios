<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function usuario_actual() {
    return isset($_SESSION['usuario']) ? $_SESSION['usuario'] : null;
}

function requerir_login() {
    if (!usuario_actual()) {
        header('Location: login.php');
        exit;
    }
}
?>

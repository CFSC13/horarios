<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/auth.php';
requerir_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['nombre'])) {
    $nombre = trim($_POST['nombre']);
    if ($nombre !== '') {
        $stmt = $pdo->prepare("INSERT INTO profesores (nombre) VALUES (?)");
        $stmt->execute([$nombre]);
    }
}

if (isset($_GET['borrar'])) {
    $id = (int)$_GET['borrar'];
    $pdo->prepare("DELETE FROM profesores WHERE id = ?")->execute([$id]);
}

$profesores = $pdo->query("SELECT * FROM profesores ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/header.php';
?>
<section class="section">
    <h2>Profesores</h2>

    <form method="post" class="form-grid">
        <div class="form-group">
            <label for="nombre">Nombre del profesor</label>
            <input type="text" name="nombre" id="nombre" required>
        </div>
        <div class="form-group">
            <label>&nbsp;</label>
            <button type="submit" class="btn-primary">Agregar</button>
        </div>
    </form>

    <div class="table-responsive" style="margin-top:1rem;">
        <table>
            <thead>
                <tr>
                    <th>Nombre</th>
                    <th>Acciones</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($profesores as $p): ?>
                    <tr>
                        <td><?= htmlspecialchars($p['nombre']) ?></td>
                        <td>
                            <a href="?borrar=<?= $p['id'] ?>" class="btn-danger" onclick="return confirmarBorrado()">Borrar</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php include __DIR__ . '/footer.php'; ?>

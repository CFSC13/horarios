<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/auth.php';
requerir_login();

$profesores = $pdo->query("SELECT * FROM profesores ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['nombre'])) {
    $nombre = trim($_POST['nombre']);
    $profesor_id = (int)($_POST['profesor_id'] ?? 0);
    $modulos_semanales = (int)($_POST['modulos_semanales'] ?? 2);
    if ($nombre !== '' && $profesor_id) {
        $stmt = $pdo->prepare("INSERT INTO materias (nombre, profesor_id, modulos_semanales) VALUES (?, ?, ?)");
        $stmt->execute([$nombre, $profesor_id, $modulos_semanales]);
    }
}

if (isset($_GET['borrar'])) {
    $id = (int)$_GET['borrar'];
    $pdo->prepare("DELETE FROM materias WHERE id = ?")->execute([$id]);
}

$materias = $pdo->query("
    SELECT m.*, p.nombre AS profesor
    FROM materias m
    JOIN profesores p ON m.profesor_id = p.id
    ORDER BY m.nombre
")->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/header.php';
?>
<section class="section">
    <h2>Materias</h2>

    <form method="post" class="form-grid">
        <div class="form-group">
            <label for="nombre">Nombre de la materia</label>
            <input type="text" name="nombre" id="nombre" required>
        </div>
        <div class="form-group">
            <label for="profesor_id">Profesor a cargo</label>
            <select name="profesor_id" id="profesor_id" required>
                <option value="">Seleccione...</option>
                <?php foreach ($profesores as $p): ?>
                    <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['nombre']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="modulos_semanales">Módulos semanales</label>
            <select name="modulos_semanales" id="modulos_semanales">
                <?php for ($i=1; $i<=6; $i++): ?>
                    <option value="<?= $i ?>" <?= $i==2 ? 'selected' : '' ?>><?= $i ?></option>
                <?php endfor; ?>
            </select>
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
                    <th>Materia</th>
                    <th>Profesor</th>
                    <th>Módulos semanales</th>
                    <th>Acciones</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($materias as $m): ?>
                    <tr>
                        <td><?= htmlspecialchars($m['nombre']) ?></td>
                        <td><?= htmlspecialchars($m['profesor']) ?></td>
                        <td><?= (int)$m['modulos_semanales'] ?></td>
                        <td>
                            <a href="?borrar=<?= $m['id'] ?>" class="btn-danger" onclick="return confirmarBorrado()">Borrar</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php include __DIR__ . '/footer.php'; ?>

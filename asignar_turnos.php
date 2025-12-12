<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/auth.php';
requerir_login();

$dias = [
    1 => 'Lunes',
    2 => 'Martes',
    3 => 'Miércoles',
    4 => 'Jueves',
    5 => 'Viernes'
];

$modulos = [
    1 => '18:00 - 18:40',
    2 => '18:40 - 19:20',
    3 => '19:20 - 20:00',
    4 => '20:00 - 20:40',
    5 => '20:40 - 21:20',
    6 => '21:20 - 22:00',
];

$profesores = $pdo->query("SELECT * FROM profesores ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);
$materias = $pdo->query("SELECT * FROM materias ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);

$mensaje = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $profesor_id = (int)($_POST['profesor_id'] ?? 0);
    $materia_id = (int)($_POST['materia_id'] ?? 0);
    $dia = (int)($_POST['dia'] ?? 0);
    $modulo = (int)($_POST['modulo'] ?? 0);

    if (!$profesor_id || !$materia_id || !$dia || !$modulo) {
        $error = 'Complete todos los campos.';
    } else {
        // 1) Chequear disponibilidad
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM disponibilidades WHERE profesor_id = ? AND dia_semana = ? AND modulo = ?");
        $stmt->execute([$profesor_id, $dia, $modulo]);
        if ($stmt->fetchColumn() == 0) {
            $error = 'El profesor no está disponible en ese día y módulo.';
        } else {
            // 2) No más de 3 módulos en el mismo día
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM turnos WHERE profesor_id = ? AND dia_semana = ?");
            $stmt->execute([$profesor_id, $dia]);
            $cantidad_dia = (int)$stmt->fetchColumn();
            if ($cantidad_dia >= 3) {
                $error = 'El profesor ya tiene 3 módulos asignados ese día.';
            } else {
                // 3) Evitar solapamiento
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM turnos WHERE profesor_id = ? AND dia_semana = ? AND modulo = ?");
                $stmt->execute([$profesor_id, $dia, $modulo]);
                if ($stmt->fetchColumn() > 0) {
                    $error = 'Ese profesor ya tiene un turno en ese módulo.';
                } else {
                    // 4) Evitar "sandwich": los módulos de ese día deben ser consecutivos
                    $stmt = $pdo->prepare("SELECT modulo FROM turnos WHERE profesor_id = ? AND dia_semana = ? ORDER BY modulo");
                    $stmt->execute([$profesor_id, $dia]);
                    $modulos_existentes = $stmt->fetchAll(PDO::FETCH_COLUMN);
                    $modulos_nuevo = $modulos_existentes;
                    $modulos_nuevo[] = $modulo;
                    sort($modulos_nuevo);
                    $min = $modulos_nuevo[0];
                    $max = $modulos_nuevo[count($modulos_nuevo)-1];
                    $total = count($modulos_nuevo);
                    if ($max - $min + 1 != $total) {
                        $error = 'Esta asignación generaría horas libres ("sandwich") para el profesor. Asigne módulos consecutivos.';
                    } else {
                        // Ok, insertar
                        $stmt = $pdo->prepare("INSERT INTO turnos (profesor_id, materia_id, dia_semana, modulo) VALUES (?, ?, ?, ?)");
                        $stmt->execute([$profesor_id, $materia_id, $dia, $modulo]);
                        $mensaje = 'Turno asignado correctamente.';
                    }
                }
            }
        }
    }
}

// Para listado simple debajo
$stmt = $pdo->query("
    SELECT t.*, p.nombre AS profesor, m.nombre AS materia
    FROM turnos t
    JOIN profesores p ON t.profesor_id = p.id
    JOIN materias m ON t.materia_id = m.id
    ORDER BY t.dia_semana, t.modulo, p.nombre
");
$turnos = $stmt->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/header.php';
?>
<section class="section">
    <h2>Asignar turnos</h2>
    <p>Reglas: máximo 3 módulos por día y profesor. Los módulos asignados deben ser consecutivos (sin huecos en medio).</p>

    <?php if ($error): ?>
        <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
    <?php elseif ($mensaje): ?>
        <div class="alert" style="background:#e8f5e9;color:#2e7d32;"><?= htmlspecialchars($mensaje) ?></div>
    <?php endif; ?>

    <form method="post" class="form-grid">
        <div class="form-group">
            <label for="profesor_id">Profesor</label>
            <select name="profesor_id" id="profesor_id" required>
                <option value="">Seleccione...</option>
                <?php foreach ($profesores as $p): ?>
                    <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['nombre']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="materia_id">Materia</label>
            <select name="materia_id" id="materia_id" required>
                <option value="">Seleccione...</option>
                <?php foreach ($materias as $m): ?>
                    <option value="<?= $m['id'] ?>"><?= htmlspecialchars($m['nombre']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="dia">Día</label>
            <select name="dia" id="dia" required>
                <option value="">Seleccione...</option>
                <?php foreach ($dias as $id => $nombre): ?>
                    <option value="<?= $id ?>"><?= $nombre ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="modulo">Módulo (40 min)</label>
            <select name="modulo" id="modulo" required>
                <option value="">Seleccione...</option>
                <?php foreach ($modulos as $id => $txt): ?>
                    <option value="<?= $id ?>"><?= $id ?> - <?= $txt ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group form-full">
            <button type="submit" class="btn-primary">Asignar turno</button>
        </div>
    </form>

    <h3 style="margin-top:1.5rem;">Turnos cargados</h3>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Día</th>
                    <th>Módulo</th>
                    <th>Horario</th>
                    <th>Materia</th>
                    <th>Profesor</th>
                    <th>Acciones</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($turnos as $t): ?>
                    <tr>
                        <td><?= $dias[$t['dia_semana']] ?? $t['dia_semana'] ?></td>
                        <td><?= $t['modulo'] ?></td>
                        <td><?= $modulos[$t['modulo']] ?? '' ?></td>
                        <td><?= htmlspecialchars($t['materia']) ?></td>
                        <td><?= htmlspecialchars($t['profesor']) ?></td>
                        <td>
                            <a href="eliminar_turno.php?id=<?= $t['id'] ?>" class="btn-danger" onclick="return confirmarBorrado()">Borrar</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php include __DIR__ . '/footer.php'; ?>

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

$profesor_id = isset($_GET['profesor_id']) ? (int)$_GET['profesor_id'] : 0;
if (!$profesor_id && $profesores) {
    $profesor_id = $profesores[0]['id'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $profesor_id) {
    // limpiar y volver a insertar
    $pdo->prepare("DELETE FROM disponibilidades WHERE profesor_id = ?")->execute([$profesor_id]);

    foreach ($dias as $d_id => $d_nombre) {
        foreach ($modulos as $m_id => $m_txt) {
            $campo = 'd_' . $d_id . '_m_' . $m_id;
            if (!empty($_POST[$campo])) {
                $stmt = $pdo->prepare("INSERT INTO disponibilidades (profesor_id, dia_semana, modulo) VALUES (?, ?, ?)");
                $stmt->execute([$profesor_id, $d_id, $m_id]);
            }
        }
    }
}

$dispo = [];
if ($profesor_id) {
    $stmt = $pdo->prepare("SELECT dia_semana, modulo FROM disponibilidades WHERE profesor_id = ?");
    $stmt->execute([$profesor_id]);
    foreach ($stmt as $row) {
        $dispo[$row['dia_semana']][$row['modulo']] = true;
    }
}

include __DIR__ . '/header.php';
?>
<section class="section">
    <h2>Disponibilidad horaria de profesores</h2>

    <form method="get">
        <label for="profesor_id">Profesor</label>
        <select name="profesor_id" id="profesor_id" onchange="this.form.submit()">
            <?php foreach ($profesores as $p): ?>
                <option value="<?= $p['id'] ?>" <?= $p['id'] == $profesor_id ? 'selected' : '' ?>>
                    <?= htmlspecialchars($p['nombre']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="btn-secondary">Ver</button></noscript>
    </form>

    <?php if ($profesor_id): ?>
    <form method="post" style="margin-top:1rem;">
        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th>Módulo</th>
                        <?php foreach ($dias as $d): ?>
                            <th><?= $d ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($modulos as $m_id => $m_txt): ?>
                        <tr>
                            <td><strong><?= $m_id ?></strong><br><small><?= $m_txt ?></small></td>
                            <?php foreach ($dias as $d_id => $d_txt): ?>
                                <td style="text-align:center;">
                                    <?php $checked = !empty($dispo[$d_id][$m_id]); ?>
                                    <input type="checkbox" name="d_<?= $d_id ?>_m_<?= $m_id ?>" <?= $checked ? 'checked' : '' ?>>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <button type="submit" class="btn-primary" style="margin-top:0.75rem;">Guardar disponibilidad</button>
    </form>
    <?php endif; ?>
</section>
<?php include __DIR__ . '/footer.php'; ?>

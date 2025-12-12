<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/auth.php';
requerir_login();

// módulos de 40 minutos entre 18 y 22
$modulos = [
    1 => '18:00 - 18:40',
    2 => '18:40 - 19:20',
    3 => '19:20 - 20:00',
    4 => '20:00 - 20:40',
    5 => '20:40 - 21:20',
    6 => '21:20 - 22:00',
];

$dias = [
    1 => 'Lunes',
    2 => 'Martes',
    3 => 'Miércoles',
    4 => 'Jueves',
    5 => 'Viernes'
];

$stmt = $pdo->query("
    SELECT t.*, p.nombre AS profesor, m.nombre AS materia
    FROM turnos t
    JOIN profesores p ON t.profesor_id = p.id
    JOIN materias m ON t.materia_id = m.id
");
$turnos = [];
foreach ($stmt as $row) {
    $turnos[$row['dia_semana']][$row['modulo']][] = $row;
}

include __DIR__ . '/header.php';
?>
<section class="section">
    <h2>Grilla semanal de turnos</h2>
    <p>Cada módulo dura 40 minutos. Horario del instituto: 18:00 a 22:00. Máx. 3 módulos por profesor y día, sin "sandwich".</p>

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
                <?php foreach ($modulos as $num => $texto): ?>
                    <tr>
                        <td><strong><?= $num ?></strong><br><small><?= $texto ?></small></td>
                        <?php foreach ($dias as $dia_num => $dia_nombre): ?>
                            <td>
                                <?php if (!empty($turnos[$dia_num][$num])): ?>
                                    <?php foreach ($turnos[$dia_num][$num] as $t): ?>
                                        <div style="margin-bottom:0.25rem;">
                                            <strong><?= htmlspecialchars($t['materia']) ?></strong><br>
                                            <span><?= htmlspecialchars($t['profesor']) ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <span style="color:#aaa;font-size:0.8rem;">Libre</span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php include __DIR__ . '/footer.php'; ?>

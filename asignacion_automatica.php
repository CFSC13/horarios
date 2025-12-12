\
<?php
// =====================================================
// AUTOASIGNACIÓN PROFESIONAL (REEMPLAZO COMPLETO)
// Greedy + Simulated Annealing + 20 intentos (elige el mejor)
// Reglas:
// - Instituto 18:00-22:00 => módulos 1..6
// - Un profesor por día/módulo (sin solapamientos globales)
// - Profesor por día: 0 o 2..6 módulos (nunca 1), y consecutivos
// - Materia por día: hasta 4 módulos (4 = última opción), y consecutivos
// =====================================================

// En producción puedes comentar estas líneas
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/auth.php';
requerir_login();

// -------------------- Config --------------------
$INTENTOS = 20;        // cantidad de horarios a generar y comparar
$ANNEAL_ITERS = 900;   // iteraciones de annealing por intento (subir si querés más calidad)
$T0 = 9.0;             // temperatura inicial
$ALPHA = 0.995;        // enfriamiento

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

// -------------------- Helpers --------------------

function dia_valido_prof($mods) {
    $mods = array_values(array_unique($mods));
    sort($mods);
    $n = count($mods);
    if ($n == 0) return true;
    if ($n == 1) return false;       // prohibido 1
    if ($n > 6) return false;        // max 6
    $min = $mods[0]; $max = $mods[$n-1];
    return (($max - $min + 1) == $n); // consecutivos sin huecos
}

function dia_valido_materia($mods) {
    $mods = array_values(array_unique($mods));
    sort($mods);
    $n = count($mods);
    if ($n == 0) return true;
    if ($n > 4) return false;        // materia max 4 en un día
    $min = $mods[0]; $max = $mods[$n-1];
    return (($max - $min + 1) == $n);
}

function exp_rand() {
    return mt_rand() / mt_getrandmax();
}

function aceptar_movimiento($delta, $T) {
    if ($delta >= 0) return true;
    if ($T <= 0.00001) return false;
    $p = exp($delta / $T); // delta negativo
    return exp_rand() < $p;
}

function score_global($turnos_prof) {
    // Score alto = mejor.
    $score = 0;

    // Penalizar viernes, penalizar días con 6, premiar 3-4, etc.
    foreach ($turnos_prof as $pid => $diasProf) {
        foreach ($diasProf as $dia => $modsInfo) {
            $mods = array_keys($modsInfo);
            sort($mods);
            $n = count($mods);

            // Cargas diarias (profesor)
            if ($n == 0) continue;
            if ($n == 1) $score -= 200; // inválido (igual debería no pasar)
            if ($n == 2) $score += 6;
            if ($n == 3) $score += 10;
            if ($n == 4) $score += 8;
            if ($n == 5) $score += 2;
            if ($n == 6) $score -= 2; // permitido, pero no ideal

            // Viernes: leve incentivo para no dejarlo vacío
            if ((int)$dia === 5) $score += 2;

            // Huecos penalizan
            if ($n >= 2) {
                $min = $mods[0]; $max = $mods[$n-1];
                if ($max - $min + 1 != $n) $score -= 50;
            }
        }
    }

    // Materias: premiar bloques 3/2, penalizar uso de 4 (última opción)
    // Construir por materia/día
    $porMateria = []; // [mid][dia] = [modulos]
    foreach ($turnos_prof as $pid => $diasProf) {
        foreach ($diasProf as $dia => $modsInfo) {
            foreach ($modsInfo as $mod => $info) {
                $mid = (int)$info['materia_id'];
                $porMateria[$mid][$dia][] = (int)$mod;
            }
        }
    }
    foreach ($porMateria as $mid => $diasMat) {
        foreach ($diasMat as $dia => $mods) {
            $mods = array_values(array_unique($mods));
            sort($mods);
            $n = count($mods);

            if ($n == 4) $score -= 6;       // última opción
            elseif ($n == 3) $score += 5;
            elseif ($n == 2) $score += 3;
            elseif ($n == 1) $score -= 80;  // no debería pasar en la práctica si la regla del prof se cumple, pero por seguridad
        }
    }

    return $score;
}

function construir_global_ocupado($turnos_prof) {
    $glob = []; // [dia][mod] = pid
    foreach ($turnos_prof as $pid => $diasProf) {
        foreach ($diasProf as $dia => $modsInfo) {
            foreach ($modsInfo as $mod => $_info) {
                if (!empty($glob[$dia][$mod]) && $glob[$dia][$mod] !== $pid) {
                    return [false, null];
                }
                $glob[$dia][$mod] = $pid;
            }
        }
    }
    return [true, $glob];
}

function obtener_mods_prof_dia($turnos_prof, $pid, $dia) {
    if (empty($turnos_prof[$pid][$dia])) return [];
    $mods = array_keys($turnos_prof[$pid][$dia]);
    sort($mods);
    return $mods;
}

function obtener_mods_mat_dia($turnos_prof, $mid, $dia) {
    $mods = [];
    foreach ($turnos_prof as $pid => $diasProf) {
        if (empty($diasProf[$dia])) continue;
        foreach ($diasProf[$dia] as $mod => $info) {
            if ((int)$info['materia_id'] === (int)$mid) $mods[] = (int)$mod;
        }
    }
    $mods = array_values(array_unique($mods));
    sort($mods);
    return $mods;
}

function secuencias_consecutivas($modsOrdenados) {
    $modsOrdenados = array_values(array_unique($modsOrdenados));
    sort($modsOrdenados);
    $seqs = [];
    if (empty($modsOrdenados)) return $seqs;
    $act = [$modsOrdenados[0]];
    for ($i=1; $i<count($modsOrdenados); $i++) {
        if ($modsOrdenados[$i] === $modsOrdenados[$i-1] + 1) {
            $act[] = $modsOrdenados[$i];
        } else {
            if (count($act) >= 2) $seqs[] = $act;
            $act = [$modsOrdenados[$i]];
        }
    }
    if (count($act) >= 2) $seqs[] = $act;
    return $seqs;
}

// Genera un vecino moviendo 1 slot de una materia del mismo profesor a otro slot disponible.
// Mantiene reglas duras (prof y materia por día, consecutivo, no choques).
function generar_vecino($turnos_prof, $dispo, $dias_ids) {
    [$ok, $global] = construir_global_ocupado($turnos_prof);
    if (!$ok) return [false, null];

    $profes = array_keys($turnos_prof);
    if (empty($profes)) return [false, null];

    // elegir profesor al azar con algo asignado
    $pid = $profes[array_rand($profes)];
    if (empty($turnos_prof[$pid])) return [false, null];

    $diasProf = array_keys($turnos_prof[$pid]);
    $dia_from = $diasProf[array_rand($diasProf)];
    $mods_from = array_keys($turnos_prof[$pid][$dia_from]);
    if (empty($mods_from)) return [false, null];
    $mod_from = $mods_from[array_rand($mods_from)];

    $mid = (int)$turnos_prof[$pid][$dia_from][$mod_from]['materia_id'];

    if (empty($dispo[$pid])) return [false, null];

    for ($k=0; $k<40; $k++) {
        $dia_to = $dias_ids[array_rand($dias_ids)];
        if (empty($dispo[$pid][$dia_to])) continue;
        $mods_disp = $dispo[$pid][$dia_to];
        $mod_to = $mods_disp[array_rand($mods_disp)];

        // ocupado por otro profesor?
        if (!empty($global[$dia_to][$mod_to]) && $global[$dia_to][$mod_to] !== $pid) continue;
        // ya está ese módulo para este profesor
        if (!empty($turnos_prof[$pid][$dia_to][$mod_to])) continue;

        // construir copia
        $nuevo = $turnos_prof;

        unset($nuevo[$pid][$dia_from][$mod_from]);
        if (empty($nuevo[$pid][$dia_from])) unset($nuevo[$pid][$dia_from]);

        $nuevo[$pid][$dia_to][$mod_to] = ['materia_id' => $mid];

        // Validar día origen/destino para profesor
        $modsOrig = obtener_mods_prof_dia($nuevo, $pid, $dia_from);
        $modsDest = obtener_mods_prof_dia($nuevo, $pid, $dia_to);
        if (!dia_valido_prof($modsOrig) || !dia_valido_prof($modsDest)) continue;

        // Validar materia por día (origen y destino)
        $modsMatOrig = obtener_mods_mat_dia($nuevo, $mid, $dia_from);
        $modsMatDest = obtener_mods_mat_dia($nuevo, $mid, $dia_to);
        if (!dia_valido_materia($modsMatOrig) || !dia_valido_materia($modsMatDest)) continue;

        // Validar choques globales finales
        [$ok2, $_g] = construir_global_ocupado($nuevo);
        if (!$ok2) continue;

        return [true, $nuevo];
    }

    return [false, null];
}

function simulated_annealing($turnos_prof, $dispo, $dias_ids, $iter, $T0, $alpha) {
    $actual = $turnos_prof;
    $scoreActual = score_global($actual);

    $mejor = $actual;
    $mejorScore = $scoreActual;

    $T = $T0;

    for ($i=0; $i<$iter; $i++) {
        [$ok, $vecino] = generar_vecino($actual, $dispo, $dias_ids);
        if (!$ok) {
            $T *= $alpha;
            if ($T < 0.01) $T = 0.01;
            continue;
        }

        $scoreVecino = score_global($vecino);
        $delta = $scoreVecino - $scoreActual;

        if (aceptar_movimiento($delta, $T)) {
            $actual = $vecino;
            $scoreActual = $scoreVecino;

            if ($scoreActual > $mejorScore) {
                $mejor = $actual;
                $mejorScore = $scoreActual;
            }
        }

        $T *= $alpha;
        if ($T < 0.01) $T = 0.01;
    }

    return ['turnos' => $mejor, 'score' => $mejorScore];
}

// Intenta asignar una materia con greedy por bloques, respetando reglas.
// Retorna [$turnos_prof_actualizado, $global_actualizado, $asignados]
function asignar_materia_greedy($turnos_prof, $global, $dispo, $pid, $mid, $modsNecesarios, $dias, $permitirBloque4) {
    $asignados = 0;

    // Guardar cuántos módulos tiene la materia por día (rápido)
    $matDia = []; // [dia] => [modulos]
    foreach ($turnos_prof as $p2 => $diasP2) {
        foreach ($diasP2 as $d2 => $modsInfo) {
            foreach ($modsInfo as $m2 => $info2) {
                if ((int)$info2['materia_id'] === (int)$mid) {
                    $matDia[(int)$d2][] = (int)$m2;
                }
            }
        }
    }
    foreach ($matDia as $d2 => $arr) {
        $arr = array_values(array_unique($arr));
        sort($arr);
        $matDia[$d2] = $arr;
    }

    // tamaños de bloque (4 solo si permitirBloque4==true)
    $tamanios = $permitirBloque4 ? [3,2,4] : [3,2];

    $intentosMax = 600;
    $intentos = 0;

    while ($asignados < $modsNecesarios && $intentos < $intentosMax) {
        $intentos++;

        $mejorScore = -999999;
        $mejorDia = null;
        $mejorBloque = [];

        // Probar candidatos
        foreach ($dias as $dia_id => $dia_nombre) {
            if (empty($dispo[$pid][$dia_id])) continue;

            // libres = dispo - global ocupado por otro prof (global[day][mod] == true)
            $libres = [];
            foreach ($dispo[$pid][$dia_id] as $mod) {
                if (empty($global[$dia_id][$mod])) $libres[] = (int)$mod;
            }
            sort($libres);

            // nada para formar bloque de 2?
            if (count($libres) < 2) continue;

            // secuencias
            $seqs = secuencias_consecutivas($libres);
            if (empty($seqs)) continue;

            // módulos actuales del profesor ese día
            $modsProfDia = obtener_mods_prof_dia($turnos_prof, $pid, $dia_id);

            // módulos actuales de la materia ese día
            $modsMatDia = $matDia[$dia_id] ?? [];

            foreach ($seqs as $seq) {
                $len = count($seq);

                foreach ($tamanios as $tam) {
                    if ($tam > $len) continue;
                    if ($tam > ($modsNecesarios - $asignados)) continue;

                    for ($start=0; $start <= $len - $tam; $start++) {
                        $bloque = array_slice($seq, $start, $tam);

                        // validar profesor día: unión y consecutivo, 2..6
                        $unionProf = $modsProfDia;
                        foreach ($bloque as $bm) if (!in_array($bm, $unionProf, true)) $unionProf[] = $bm;
                        if (!dia_valido_prof($unionProf)) continue;

                        // validar materia día: unión y consecutivo, <=4
                        $unionMat = $modsMatDia;
                        foreach ($bloque as $bm) if (!in_array($bm, $unionMat, true)) $unionMat[] = $bm;
                        if (!dia_valido_materia($unionMat)) continue;

                        // score local: preferimos 3 > 2 > 4 y evitar viernes
                        $score = 0;
                        if ($tam == 3) $score += 10;
                        elseif ($tam == 2) $score += 7;
                        elseif ($tam == 4) $score += 2; // último recurso

                        if ((int)$dia_id === 5) $score += 1; // pequeño bonus para repartir mejor
                        // penalizar si el profesor quedaría con 6
                        $nProf = count(array_unique($unionProf));
                        if ($nProf == 6) $score -= 2;

                        // leve aleatoriedad para no ser determinista
                        $score += (mt_rand(0, 100) / 1000.0);

                        if ($score > $mejorScore) {
                            $mejorScore = $score;
                            $mejorDia = $dia_id;
                            $mejorBloque = $bloque;
                        }
                    }
                }
            }
        }

        if ($mejorDia === null || empty($mejorBloque)) {
            break;
        }

        // aplicar bloque
        foreach ($mejorBloque as $bm) {
            $turnos_prof[$pid][$mejorDia][$bm] = ['materia_id' => $mid];
            $global[$mejorDia][$bm] = true;

            // actualizar tracking materia/día
            if (!isset($matDia[$mejorDia])) $matDia[$mejorDia] = [];
            if (!in_array($bm, $matDia[$mejorDia], true)) {
                $matDia[$mejorDia][] = $bm;
                sort($matDia[$mejorDia]);
            }

            $asignados++;
            if ($asignados >= $modsNecesarios) break;
        }
    }

    return [$turnos_prof, $global, $asignados];
}

function generar_horario_intento($pdo, $dias, $INTENTOS_bloque4 = false) {
    // Disponibilidad completa
    $stmt = $pdo->query("
        SELECT profesor_id, dia_semana, modulo
        FROM disponibilidades
        ORDER BY profesor_id, dia_semana, modulo
    ");
    $dispo = []; // [pid][dia] = [mod...]
    $dispo_count = [];
    foreach ($stmt as $row) {
        $pid = (int)$row['profesor_id'];
        $d   = (int)$row['dia_semana'];
        $m   = (int)$row['modulo'];
        $dispo[$pid][$d][] = $m;
        $dispo_count[$pid] = ($dispo_count[$pid] ?? 0) + 1;
    }

    // Materias
    $materias = $pdo->query("
        SELECT m.id, m.nombre, m.profesor_id, m.modulos_semanales, p.nombre AS profesor_nombre
        FROM materias m
        JOIN profesores p ON m.profesor_id = p.id
        ORDER BY m.nombre
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Dificultad y orden
    foreach ($materias as &$m) {
        $pid = (int)$m['profesor_id'];
        $modSem = (int)$m['modulos_semanales'];
        $disp = $dispo_count[$pid] ?? 0;
        $m['dificultad'] = $modSem * 4 - $disp; // heurística simple
    }
    unset($m);

    // Aleatorizar levemente: shuffle, luego ordenar por dificultad desc
    shuffle($materias);
    usort($materias, function($a, $b) {
        return $b['dificultad'] <=> $a['dificultad'];
    });

    $turnos_prof = []; // [pid][dia][mod] = ['materia_id'=>]
    $global = [];      // [dia][mod] = true

    $logs = [];

    // Primera pasada: preferir bloques 3/2 (sin 4)
    foreach ($materias as $mat) {
        $mid = (int)$mat['id'];
        $pid = (int)$mat['profesor_id'];
        $need = (int)$mat['modulos_semanales'];
        if ($need <= 0) {
            $logs[] = "Materia {$mat['nombre']} ({$mat['profesor_nombre']}): 0 módulos, se omite.";
            continue;
        }
        if (empty($dispo[$pid])) {
            $logs[] = "Materia {$mat['nombre']} ({$mat['profesor_nombre']}): sin disponibilidad, no se asignó.";
            continue;
        }

        [$turnos_prof, $global, $asig] = asignar_materia_greedy($turnos_prof, $global, $dispo, $pid, $mid, $need, $dias, false);

        if ($asig < $need && $INTENTOS_bloque4) {
            // segunda pasada solo para esta materia: permitir bloque 4 como última opción
            [$turnos_prof, $global, $asig2] = asignar_materia_greedy($turnos_prof, $global, $dispo, $pid, $mid, $need - $asig, $dias, true);
            $asig += $asig2;
        }

        if ($asig < $need) {
            $logs[] = "Materia {$mat['nombre']} ({$mat['profesor_nombre']}): quedó con {$asig} de {$need} módulos.";
        } else {
            $logs[] = "Materia {$mat['nombre']} ({$mat['profesor_nombre']}): OK ({$need} módulos).";
        }
    }

    // Validación final rápida de reglas duras por profesor
    foreach ($turnos_prof as $pid => $diasProf) {
        foreach ($dias as $dia_id => $_) {
            $mods = obtener_mods_prof_dia($turnos_prof, $pid, $dia_id);
            if (!dia_valido_prof($mods)) {
                // si quedó inválido por alguna razón, penalizamos fuerte (el score lo reflejará)
                $logs[] = "ADVERTENCIA: Profesor {$pid} día {$dia_id} quedó inválido (esto reduce score).";
            }
        }
    }

    return [$turnos_prof, $dispo, $logs];
}

function guardarTurnosBD($pdo, $turnos_prof) {
    $pdo->beginTransaction();
    $pdo->exec("DELETE FROM turnos");

    $values = [];
    $params = [];

    foreach ($turnos_prof as $pid => $diasProf) {
        foreach ($diasProf as $dia => $modsInfo) {
            foreach ($modsInfo as $mod => $info) {
                $values[] = "(?, ?, ?, ?)";
                $params[] = $pid;
                $params[] = (int)$info['materia_id'];
                $params[] = (int)$dia;
                $params[] = (int)$mod;
            }
        }
    }

    if (!empty($values)) {
        $sql = "INSERT INTO turnos (profesor_id, materia_id, dia_semana, modulo) VALUES " . implode(", ", $values);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    }

    $pdo->commit();
}

// -------------------- UI + Controller --------------------

$resultados = [];
$ejecutado = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generar'])) {
    $ejecutado = true;

    // Semilla variable para que cambie de verdad
    mt_srand((int)(microtime(true) * 1000000));

    $dias_ids = array_keys($dias);

    $mejorScore = -999999999;
    $mejorTurnos = null;
    $mejoresLogs = [];

    for ($i = 1; $i <= $INTENTOS; $i++) {
        // Generar base greedy (con 4 como último recurso habilitado)
        [$turnos_intento, $dispo, $logs] = generar_horario_intento($pdo, $dias, true);

        // Annealing
        $res = simulated_annealing($turnos_intento, $dispo, $dias_ids, $ANNEAL_ITERS, $T0, $ALPHA);

        $score = $res['score'];
        if ($score > $mejorScore) {
            $mejorScore = $score;
            $mejorTurnos = $res['turnos'];
            $mejoresLogs = $logs;
        }
    }

    // Guardar el mejor
    try {
        guardarTurnosBD($pdo, $mejorTurnos);
        $resultados[] = "OK: se generaron {$INTENTOS} intentos y se guardó el mejor.";
        $resultados[] = "Score del mejor horario: {$mejorScore}";
    } catch (Exception $e) {
        $resultados[] = "Error al guardar el horario: " . $e->getMessage();
    }

    // Mostrar log de materias (resumen)
    foreach ($mejoresLogs as $l) {
        $resultados[] = $l;
    }
}

// Cargar grilla resultante
$stmt = $pdo->query("
    SELECT t.*, p.nombre AS profesor, m.nombre AS materia
    FROM turnos t
    JOIN profesores p ON t.profesor_id = p.id
    JOIN materias m ON t.materia_id = m.id
");
$turnos = [];
foreach ($stmt as $row) {
    $turnos[(int)$row['dia_semana']][(int)$row['modulo']][] = $row;
}

include __DIR__ . '/header.php';
?>
<section class="section">
    <h2>Autoasignación de turnos (Híbrido profesional)</h2>
    <p>
        Genera un horario usando <strong>Greedy + Simulated Annealing</strong>.<br>
        Prueba <strong><?= (int)$INTENTOS ?></strong> horarios distintos y guarda el mejor (según score).<br><br>
        Reglas: sin solapamientos; profesor por día 0 o 2..6 módulos consecutivos; materia por día hasta 4 módulos (4 como última opción).
    </p>

    <form method="post" onsubmit="return confirm('Se eliminarán todos los turnos actuales y se generará una grilla nueva. ¿Continuar?');">
        <button type="submit" name="generar" value="1" class="btn-primary">Generar grilla automática (<?= (int)$INTENTOS ?> intentos)</button>
    </form>

    <?php if ($ejecutado): ?>
        <div class="table-responsive" style="margin-top:1rem;">
            <table>
                <thead><tr><th>Resultado</th></tr></thead>
                <tbody>
                    <?php foreach ($resultados as $msg): ?>
                        <tr><td><?= htmlspecialchars($msg) ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <h3 style="margin-top:1.5rem;">Grilla generada</h3>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Módulo</th>
                    <?php foreach ($dias as $d): ?>
                        <th><?= htmlspecialchars($d) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($modulos as $num => $texto): ?>
                    <tr>
                        <td><strong><?= (int)$num ?></strong><br><small><?= htmlspecialchars($texto) ?></small></td>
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

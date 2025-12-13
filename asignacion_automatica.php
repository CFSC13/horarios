<?php
// =====================================================
// AUTOASIGNACIÓN MEJORADA (COMPATIBLE)
// Greedy múltiple + LNS (Large Neighborhood Search) destroy&repair
//
// Objetivo: minimizar módulos faltantes (primario) y mejorar calidad (secundario).
//
// Reglas duras:
// - 5 días, 6 módulos (18-22)
// - En cada (día,módulo) SOLO 1 profesor/materia
// - Profesor por día: 0 o 2..6 módulos, consecutivos (nunca 1)
// - Materia por día: 1..4 módulos, consecutivos (4 = último recurso)
//
// Mejoras:
// - Evitar fuerte materias con 4 módulos en un día
// - Evitar fuerte materias con 1 módulo en un día
// - REDUCIR horas “sándwich” globales (huecos en la grilla por día)
// =====================================================

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/auth.php';
requerir_login();

// -------------------- Config --------------------
$INTENTOS     = 100;
$LNS_ITERS    = 1200;   // bajá a 600-900 si se vuelve lento en hosting
$DESTROY_MIN  = 1;
$DESTROY_MAX  = 3;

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

function exp_rand() { return mt_rand() / mt_getrandmax(); }

function dia_valido_prof($mods) {
    $mods = array_values(array_unique($mods));
    sort($mods);
    $n = count($mods);
    if ($n == 0) return true;
    if ($n == 1) return false;
    if ($n > 6) return false;
    $min = $mods[0]; $max = $mods[$n-1];
    return (($max - $min + 1) == $n);
}

function dia_valido_materia($mods) {
    $mods = array_values(array_unique($mods));
    sort($mods);
    $n = count($mods);
    if ($n == 0) return true;
    if ($n > 4) return false;
    $min = $mods[0]; $max = $mods[$n-1];
    return (($max - $min + 1) == $n);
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
            if (count($act) >= 1) $seqs[] = $act;
            $act = [$modsOrdenados[$i]];
        }
    }
    if (count($act) >= 1) $seqs[] = $act;
    return $seqs;
}

function construir_global($turnos_prof) {
    $global = []; // [dia][mod] = pid
    foreach ($turnos_prof as $pid => $diasProf) {
        foreach ($diasProf as $dia => $modsInfo) {
            foreach ($modsInfo as $mod => $info) {
                if (isset($global[$dia][$mod]) && $global[$dia][$mod] !== $pid) {
                    return [false, null];
                }
                $global[$dia][$mod] = $pid;
            }
        }
    }
    return [true, $global];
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

function contar_asignados_por_materia($turnos_prof) {
    $c = [];
    foreach ($turnos_prof as $pid => $diasProf) {
        foreach ($diasProf as $dia => $modsInfo) {
            foreach ($modsInfo as $mod => $info) {
                $mid = (int)$info['materia_id'];
                $c[$mid] = ($c[$mid] ?? 0) + 1;
            }
        }
    }
    return $c;
}

function contar_segmentos($mods) {
    $mods = array_values(array_unique($mods));
    sort($mods);
    if (empty($mods)) return 0;
    $seg = 1;
    for ($i=1; $i<count($mods); $i++) {
        if ($mods[$i] !== $mods[$i-1] + 1) $seg++;
    }
    return $seg;
}

function contar_huecos($mods) {
    $mods = array_values(array_unique($mods));
    sort($mods);
    if (empty($mods)) return 0;
    $min = $mods[0]; $max = $mods[count($mods)-1];
    return ($max - $min + 1) - count($mods);
}

// -------------------- Score --------------------

// Score "suave" (no incluye faltantes)
function score_soft($turnos_prof) {
    $score = 0;

    // Profesores: 0 o 2..6 consecutivos (ya se valida al construir)
    foreach ($turnos_prof as $pid => $diasProf) {
        foreach ($diasProf as $dia => $modsInfo) {
            $mods = array_keys($modsInfo);
            sort($mods);
            $n = count($mods);
            if ($n == 0) continue;

            if ($n == 1) $score -= 500;
            elseif ($n == 2) $score += 6;
            elseif ($n == 3) $score += 10;
            elseif ($n == 4) $score += 8;
            elseif ($n == 5) $score += 2;
            elseif ($n == 6) $score -= 2;

            if ($n >= 2) {
                $min = $mods[0]; $max = $mods[$n-1];
                if ($max - $min + 1 != $n) $score -= 200; // sandwich prof (no debería)
            }
        }
    }

    // Materias: MUY duro contra 4 y contra 1
    $porMateria = []; // [mid][dia]=mods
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

            if ($n == 3) $score += 14;
            elseif ($n == 2) $score += 10;
            elseif ($n == 4) $score -= 160; // MUY fuerte
            elseif ($n == 1) $score -= 260; // MUY fuerte
        }
    }

    // ===== Penalización GLOBAL por “horas sándwich” en la grilla =====
    // Para cada día, miramos módulos ocupados (sin importar quién) y penalizamos huecos/segmentos.
    $porDia = []; // [dia] => [mods ocupados]
    foreach ($turnos_prof as $pid => $diasProf) {
        foreach ($diasProf as $dia => $modsInfo) {
            foreach ($modsInfo as $mod => $_info) {
                $porDia[(int)$dia][] = (int)$mod;
            }
        }
    }
    foreach ($porDia as $dia => $modsOcc) {
        $modsOcc = array_values(array_unique($modsOcc));
        sort($modsOcc);
        if (empty($modsOcc)) continue;

        $huecos = contar_huecos($modsOcc);              // huecos dentro del rango min..max
        $seg = contar_segmentos($modsOcc);              // cuántos “bloques” separados hay
        $score -= $huecos * 70;                         // castigo fuerte a huecos
        $score -= max(0, $seg - 1) * 120;               // castigo fuerte a múltiples bloques
    }

    return $score;
}

function evaluar($turnos_prof, $needMap) {
    $asig = contar_asignados_por_materia($turnos_prof);
    $missing = 0;
    foreach ($needMap as $mid => $need) {
        $have = (int)($asig[$mid] ?? 0);
        if ($have < $need) $missing += ($need - $have);
    }
    return [
        'missing' => $missing,
        'soft' => score_soft($turnos_prof)
    ];
}

// Comparación: menor missing mejor; si empata, mayor soft mejor
function es_mejor($A, $B) {
    if ($B === null) return true;
    if ($A['missing'] < $B['missing']) return true;
    if ($A['missing'] > $B['missing']) return false;
    return $A['soft'] > $B['soft'];
}

function asignar_bloque(&$turnos_prof, &$global, $pid, $mid, $dia, $bloque) {
    foreach ($bloque as $m) {
        $turnos_prof[$pid][$dia][$m] = ['materia_id' => $mid];
        $global[$dia][$m] = $pid;
    }
}

// -------------------- Selección de bloque (anti-4, anti-sandwich global) --------------------

function mejor_bloque_con_tamanios($turnos_prof, $global, $dispo, $pid, $mid, $faltan, $dias, $tamanios) {
    $best = null;
    $bestScore = -1e18;

    foreach ($dias as $dia_id => $_nombre) {
        if (empty($dispo[$pid][$dia_id])) continue;

        // módulos libres donde el prof está disponible
        $libres = [];
        foreach ($dispo[$pid][$dia_id] as $m) {
            $m = (int)$m;
            if (!isset($global[$dia_id][$m])) $libres[] = $m;
        }
        if (empty($libres)) continue;
        sort($libres);

        $seqs = secuencias_consecutivas($libres);
        if (empty($seqs)) continue;

        $modsProfDia = obtener_mods_prof_dia($turnos_prof, $pid, $dia_id);
        $modsMatDia  = obtener_mods_mat_dia($turnos_prof, $mid, $dia_id);

        // ocupación global del día (para penalizar sandwich)
        $occDia = [];
        if (!empty($global[$dia_id])) {
            $occDia = array_map('intval', array_keys($global[$dia_id]));
            sort($occDia);
        }
        $holesBefore = contar_huecos($occDia);
        $segBefore   = contar_segmentos($occDia);
        $minBefore   = empty($occDia) ? null : $occDia[0];
        $maxBefore   = empty($occDia) ? null : $occDia[count($occDia)-1];

        foreach ($seqs as $seq) {
            $len = count($seq);

            foreach ($tamanios as $tam) {
                if ($tam > $len) continue;
                if ($tam > $faltan) continue;

                for ($start=0; $start <= $len-$tam; $start++) {
                    $bloque = array_slice($seq, $start, $tam);

                    // validar prof
                    $unionProf = $modsProfDia;
                    foreach ($bloque as $bm) if (!in_array($bm, $unionProf, true)) $unionProf[] = $bm;
                    if (!dia_valido_prof($unionProf)) continue;

                    // validar materia
                    $unionMat = $modsMatDia;
                    foreach ($bloque as $bm) if (!in_array($bm, $unionMat, true)) $unionMat[] = $bm;
                    if (!dia_valido_materia($unionMat)) continue;

                    $nMat = count(array_unique($unionMat));

                    // base por tamaño (muy anti-4 y anti-1)
                    $s = 0;
                    if ($tam == 3) $s += 220;
                    elseif ($tam == 2) $s += 170;
                    elseif ($tam == 4) $s -= 240;
                    elseif ($tam == 1) $s -= 190;

                    // evitar dejar resto 1 (ej: 3+1 cuando faltan=4)
                    $resto = $faltan - $tam;
                    if ($resto == 1) $s -= 340;

                    // castigo/bonus según cómo queda la materia ese día
                    if ($nMat == 3) $s += 35;
                    elseif ($nMat == 2) $s += 25;
                    elseif ($nMat == 4) $s -= 240;
                    elseif ($nMat == 1) $s -= 360;

                    // ===== anti-sandwich global del día =====
                    // simulamos ocupación del día agregando este bloque y miramos huecos/segmentos
                    $occAfter = $occDia;
                    foreach ($bloque as $bm) $occAfter[] = (int)$bm;
                    $occAfter = array_values(array_unique($occAfter));
                    sort($occAfter);

                    $holesAfter = contar_huecos($occAfter);
                    $segAfter   = contar_segmentos($occAfter);

                    $dH = $holesAfter - $holesBefore;
                    $dS = $segAfter - $segBefore;

                    if ($dH < 0) $s += (-$dH) * 120;     // rellena huecos: fuerte bonus
                    if ($dH > 0) $s -= ($dH) * 180;      // crea huecos: fuerte castigo

                    if ($dS < 0) $s += (-$dS) * 140;     // reduce segmentos: bonus
                    if ($dS > 0) $s -= ($dS) * 220;      // crea segmentos: castigo fuerte

                    // adicional: preferir bloques pegados al rango ya ocupado (compactar el día)
                    if (!empty($occDia)) {
                        $bMin = min($bloque); $bMax = max($bloque);
                        if ($bMin == $minBefore - 1 || $bMax == $maxBefore + 1) $s += 40; // adyacente
                        if ($bMax < $minBefore - 1 || $bMin > $maxBefore + 1) $s -= 120;  // lejos => suele crear sandwich
                    }

                    // preferir no abrir día nuevo para prof (compacta agenda prof también)
                    if (!empty($modsProfDia)) $s += 6;

                    // aleatoriedad mínima
                    $s += (mt_rand(0, 100) / 2500.0);

                    if ($s > $bestScore) {
                        $bestScore = $s;
                        $best = ['dia' => $dia_id, 'bloque' => $bloque];
                    }
                }
            }
        }
    }

    return $best;
}

function encontrar_mejor_bloque($turnos_prof, $global, $dispo, $pid, $mid, $faltan, $dias, $permitir4, $permitir1) {
    if (empty($dispo[$pid])) return null;

    // Primero buscar SOLO 3/2 (y opcional 1 si está permitido),
    // si no hay nada viable, recién permitir 4.
    $t12 = [];
    if ($faltan >= 3) $t12[] = 3;
    if ($faltan >= 2) $t12[] = 2;
    if ($permitir1 && $faltan >= 1) $t12[] = 1;

    if (!empty($t12)) {
        $best = mejor_bloque_con_tamanios($turnos_prof, $global, $dispo, $pid, $mid, $faltan, $dias, $t12);
        if ($best !== null) return $best;
    }

    if ($permitir4 && $faltan >= 4) {
        return mejor_bloque_con_tamanios($turnos_prof, $global, $dispo, $pid, $mid, $faltan, $dias, [4]);
    }

    return null;
}

function asignar_materia(&$turnos_prof, &$global, $dispo, $pid, $mid, $faltan, $dias, $permitir4, $permitir1) {
    $asig = 0;
    $guard = 0;
    $maxGuard = 2500;

    while ($asig < $faltan && $guard < $maxGuard) {
        $guard++;

        $best = encontrar_mejor_bloque($turnos_prof, $global, $dispo, $pid, $mid, $faltan - $asig, $dias, $permitir4, $permitir1);
        if ($best === null) break;

        asignar_bloque($turnos_prof, $global, $pid, $mid, $best['dia'], $best['bloque']);
        $asig += count($best['bloque']);
    }

    return $asig;
}

// -------------------- Construcción Greedy --------------------

function construir_greedy($materiasOrden, $dispo, $dias, $needMap) {
    $turnos_prof = [];
    $global = [];
    $logs = [];

    foreach ($materiasOrden as $mat) {
        $mid = (int)$mat['id'];
        $pid = (int)$mat['profesor_id'];
        $need = (int)$needMap[$mid];

        if ($need <= 0) continue;
        if (empty($dispo[$pid])) {
            $logs[] = "Materia {$mat['nombre']} ({$mat['profesor_nombre']}): sin disponibilidad.";
            continue;
        }

        $asigTotal = 0;

        // 1) SOLO 3/2
        $asigTotal += asignar_materia($turnos_prof, $global, $dispo, $pid, $mid, $need - $asigTotal, $dias, false, false);

        // 2) 4 solo si no quedó otra
        if ($asigTotal < $need) {
            $asigTotal += asignar_materia($turnos_prof, $global, $dispo, $pid, $mid, $need - $asigTotal, $dias, true, false);
        }

        // 3) 1 ultra último recurso (solo si extiende bloque del prof)
        if ($asigTotal < $need) {
            $asigTotal += asignar_materia($turnos_prof, $global, $dispo, $pid, $mid, $need - $asigTotal, $dias, true, true);
        }

        if ($asigTotal < $need) {
            $logs[] = "Materia {$mat['nombre']} ({$mat['profesor_nombre']}): {$asigTotal}/{$need}";
        }
    }

    return [$turnos_prof, $logs];
}

// -------------------- Destroy & Repair (LNS) --------------------

function destruir($turnos_prof, $kMin, $kMax) {
    // Quita bloques completos (profesor/día)
    $bloques = []; // [pid,dia]
    foreach ($turnos_prof as $pid => $diasProf) {
        foreach ($diasProf as $dia => $modsInfo) {
            $mods = array_keys($modsInfo);
            if (count($mods) >= 2) {
                $bloques[] = [(int)$pid, (int)$dia];
            }
        }
    }
    if (empty($bloques)) return $turnos_prof;

    shuffle($bloques);
    $k = mt_rand($kMin, $kMax);
    $k = min($k, count($bloques));

    for ($i=0; $i<$k; $i++) {
        [$pid, $dia] = $bloques[$i];
        foreach ($turnos_prof[$pid][$dia] as $mod => $_info) {
            unset($turnos_prof[$pid][$dia][$mod]);
        }
        unset($turnos_prof[$pid][$dia]);
        if (empty($turnos_prof[$pid])) unset($turnos_prof[$pid]);
    }

    return $turnos_prof;
}

function reparar($turnos_prof, $dispo, $dias, $materias, $needMap) {
    [$ok, $global] = construir_global($turnos_prof);
    if (!$ok) {
        $turnos_prof = [];
        $global = [];
    }

    $asig = contar_asignados_por_materia($turnos_prof);

    $pend = [];
    foreach ($materias as $mat) {
        $mid = (int)$mat['id'];
        $pid = (int)$mat['profesor_id'];
        $need = (int)$needMap[$mid];
        $have = (int)($asig[$mid] ?? 0);
        $faltan = $need - $have;
        if ($faltan > 0 && !empty($dispo[$pid])) {
            $pend[] = ['mid'=>$mid,'pid'=>$pid,'faltan'=>$faltan];
        }
    }

    if (empty($pend)) return $turnos_prof;

    shuffle($pend);
    usort($pend, function($a, $b) { return $b['faltan'] <=> $a['faltan']; });

    foreach ($pend as $p) {
        $mid = $p['mid'];
        $pid = $p['pid'];

        $need = (int)$needMap[$mid];
        $have = (int)($asig[$mid] ?? 0);
        $faltan = $need - $have;
        if ($faltan <= 0) continue;

        // 1) SOLO 3/2 (prioriza compactar el día por el scoring)
        $g1 = asignar_materia($turnos_prof, $global, $dispo, $pid, $mid, $faltan, $dias, false, false);
        $have += $g1; $faltan -= $g1;

        // 2) 4 solo si no queda alternativa
        if ($faltan > 0) {
            $g2 = asignar_materia($turnos_prof, $global, $dispo, $pid, $mid, $faltan, $dias, true, false);
            $have += $g2; $faltan -= $g2;
        }

        // 3) 1 ultra último
        if ($faltan > 0) {
            $g3 = asignar_materia($turnos_prof, $global, $dispo, $pid, $mid, $faltan, $dias, true, true);
            $have += $g3; $faltan -= $g3;
        }

        $asig[$mid] = $have;
    }

    return $turnos_prof;
}

function lns_mejorar($base, $dispo, $dias, $materias, $needMap, $iters, $kMin, $kMax) {
    $current = $base;
    $best = $base;

    $evalC = evaluar($current, $needMap);
    $evalB = $evalC;

    $T = 1.0;

    for ($i=0; $i<$iters; $i++) {
        $cand = destruir($current, $kMin, $kMax);
        $cand = reparar($cand, $dispo, $dias, $materias, $needMap);

        $evalN = evaluar($cand, $needMap);

        $accept = false;

        if (es_mejor($evalN, $evalC)) {
            $accept = true;
        } else {
            $dMissing = $evalN['missing'] - $evalC['missing'];
            $dSoft = $evalN['soft'] - $evalC['soft'];

            $cost = ($dMissing * 60) - ($dSoft * 0.08);
            $p = exp(-max(0, $cost) / max(0.0001, $T));
            if (exp_rand() < $p) $accept = true;
        }

        if ($accept) {
            $current = $cand;
            $evalC = $evalN;
        }

        if (es_mejor($evalN, $evalB)) {
            $best = $cand;
            $evalB = $evalN;
        }

        $T *= 0.999;
        if ($T < 0.05) $T = 0.05;
    }

    return [$best, $evalB];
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

// -------------------- Controller --------------------

$resultados = [];
$ejecutado = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generar'])) {
    $ejecutado = true;
    mt_srand((int)(microtime(true) * 1000000));

    // Disponibilidad
    $stmt = $pdo->query("
        SELECT profesor_id, dia_semana, modulo
        FROM disponibilidades
        ORDER BY profesor_id, dia_semana, modulo
    ");
    $dispo = [];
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

    // Need map
    $needMap = [];
    foreach ($materias as $m) {
        $needMap[(int)$m['id']] = (int)$m['modulos_semanales'];
    }

    // dificultad (ordenar difíciles primero)
    foreach ($materias as &$m) {
        $pid = (int)$m['profesor_id'];
        $modSem = (int)$m['modulos_semanales'];
        $disp = $dispo_count[$pid] ?? 0;
        $m['dificultad'] = $modSem * 4 - $disp;
    }
    unset($m);

    $bestTurnos = null;
    $bestEval = null;

    // Greedy intentos
    for ($i=1; $i<=$INTENTOS; $i++) {
        $orden = $materias;
        shuffle($orden);
        usort($orden, function($a, $b) {
            return $b['dificultad'] <=> $a['dificultad'];
        });

        [$turnosTmp, $_logs] = construir_greedy($orden, $dispo, $dias, $needMap);
        $ev = evaluar($turnosTmp, $needMap);

        if (es_mejor($ev, $bestEval)) {
            $bestEval = $ev;
            $bestTurnos = $turnosTmp;
        }

        if ($bestEval && $bestEval['missing'] == 0) break;
    }

    // LNS mejora
    [$mejor, $evalMejor] = lns_mejorar($bestTurnos, $dispo, $dias, $materias, $needMap, $LNS_ITERS, $DESTROY_MIN, $DESTROY_MAX);

    // Guardar
    try {
        guardarTurnosBD($pdo, $mejor);

        $resultados[] = "OK: Greedy intentos = {$INTENTOS} + LNS iters = {$LNS_ITERS}";
        $resultados[] = "Módulos faltantes (total): " . (int)$evalMejor['missing'];
        $resultados[] = "Score suave: " . (int)$evalMejor['soft'];

        // resumen por materia
        $asigFinal = contar_asignados_por_materia($mejor);
        foreach ($materias as $m) {
            $mid = (int)$m['id'];
            $need = (int)$needMap[$mid];
            $have = (int)($asigFinal[$mid] ?? 0);
            if ($need > 0) $resultados[] = "{$m['nombre']} ({$m['profesor_nombre']}): {$have}/{$need}";
        }

    } catch (Exception $e) {
        $resultados[] = "Error al guardar el horario: " . $e->getMessage();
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
    <h2>Autoasignación de turnos (Greedy + LNS)</h2>
    <p>
        Objetivo: minimizar módulos faltantes, evitar 4/1 por materia y reducir huecos (“sándwich”) en la grilla diaria.
    </p>

    <form method="post" onsubmit="return confirm('Se eliminarán todos los turnos actuales y se generará una grilla nueva. ¿Continuar?');">
        <button type="submit" name="generar" value="1" class="btn-primary">
            Generar grilla automática (<?= (int)$INTENTOS ?> + LNS)
        </button>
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

<?php
// Ranking de Percu Hero: guarda y entrega los mejores puntajes de cada canción y dificultad.
//
//   GET  ranking.php?c=0&d=1                       → {"ok":true,"top":[{"n":"Ana","p":12345,"nota":"A"},…]}
//   POST ranking.php  {"c":0,"d":1,"nombre":"Ana","puntos":12345,"nota":"A"}
//                                                  → {"ok":true,"top":[…],"puesto":3}
//
// Va junto al index.html del juego. Los puntajes quedan en datos/ranking.json (la carpeta se crea sola,
// con un .htaccess que impide leerla desde afuera). Un nombre aparece una sola vez por tabla, con su
// mejor puntaje. No guarda direcciones IP: sólo una huella para que nadie mande puntajes en ráfaga.

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const CANCIONES   = 3;        // tablas: canción 0..2 × dificultad 0..2
const DIFICULTADES = 3;
const GUARDAR     = 50;       // puntajes que se guardan por tabla
const MOSTRAR     = 10;       // puntajes que se entregan
const PUNTOS_MAX  = 3000000;  // nada del juego llega tan alto: lo que pase de aquí se rechaza
const NOMBRE_MAX  = 12;
const ESPERA_S    = 3;        // segundos entre dos puntajes desde la misma red (en un taller comparten una)

function salir($datos, $codigo = 200) {
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function tabla_pedida($c, $d) {
    if (!is_numeric($c) || !is_numeric($d)) return null;
    $c = (int)$c; $d = (int)$d;
    if ($c < 0 || $c >= CANCIONES || $d < 0 || $d >= DIFICULTADES) return null;
    return $c . '_' . $d;
}

function limpiar_nombre($n) {
    if (!is_string($n)) return '';
    $n = preg_replace('/[^\p{L}\p{N} ._\-]/u', '', $n);      // letras, números, espacio, punto, guiones
    if ($n === null) return '';
    $n = trim(preg_replace('/\s+/u', ' ', $n));
    return mb_substr($n, 0, NOMBRE_MAX, 'UTF-8');
}

function top($lista) {
    return array_map(function ($e) { return ['n' => $e['n'], 'p' => $e['p'], 'nota' => $e['nota']]; },
                     array_slice($lista, 0, MOSTRAR));
}

$carpeta = __DIR__ . '/datos';
if (!is_dir($carpeta)) {
    @mkdir($carpeta, 0755);
    @file_put_contents($carpeta . '/.htaccess', "Require all denied\n");
}
$fh = @fopen($carpeta . '/ranking.json', 'c+');
if (!$fh) salir(['ok' => false, 'error' => 'No se pudo abrir el ranking.'], 500);

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
flock($fh, $metodo === 'POST' ? LOCK_EX : LOCK_SH);
$datos = json_decode(stream_get_contents($fh), true);
if (!is_array($datos)) $datos = [];
$tablas  = isset($datos['tablas'])  && is_array($datos['tablas'])  ? $datos['tablas']  : [];
$ultimos = isset($datos['ultimos']) && is_array($datos['ultimos']) ? $datos['ultimos'] : [];

if ($metodo !== 'POST') {
    $t = tabla_pedida($_GET['c'] ?? null, $_GET['d'] ?? null);
    flock($fh, LOCK_UN); fclose($fh);
    if ($t === null) salir(['ok' => false, 'error' => 'Tabla desconocida.'], 400);
    salir(['ok' => true, 'top' => top($tablas[$t] ?? [])]);
}

// ── Puntaje nuevo ────────────────────────────────────────────────────────────────────────────────
$cuerpo = file_get_contents('php://input', false, null, 0, 2000);
$e = json_decode($cuerpo, true);
$t = is_array($e) ? tabla_pedida($e['c'] ?? null, $e['d'] ?? null) : null;
$nombre = is_array($e) ? limpiar_nombre($e['nombre'] ?? '') : '';
$puntos = is_array($e) && is_numeric($e['puntos'] ?? null) ? (int)$e['puntos'] : -1;
$nota   = is_array($e) && in_array($e['nota'] ?? '', ['S', 'A', 'B', 'C', 'D', '-'], true) ? $e['nota'] : '-';

$error = null;
if ($t === null)                              $error = 'Tabla desconocida.';
elseif ($nombre === '')                       $error = 'Escribe un nombre (letras o números).';
elseif ($puntos <= 0 || $puntos > PUNTOS_MAX) $error = 'Puntaje fuera de rango.';

$ahora = time();
$huella = substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|percuhero'), 0, 16);
foreach ($ultimos as $k => $v) if ($ahora - (int)$v > 120) unset($ultimos[$k]);
if (!$error && isset($ultimos[$huella]) && $ahora - (int)$ultimos[$huella] < ESPERA_S)
    $error = 'Espera unos segundos y prueba de nuevo.';

if ($error) { flock($fh, LOCK_UN); fclose($fh); salir(['ok' => false, 'error' => $error], 400); }

$lista = $tablas[$t] ?? [];
$clave = mb_strtolower($nombre, 'UTF-8');
$estaba = false;
foreach ($lista as &$fila) {
    if (mb_strtolower($fila['n'], 'UTF-8') === $clave) {
        $estaba = true;
        if ($puntos > $fila['p']) { $fila = ['n' => $nombre, 'p' => $puntos, 'nota' => $nota, 't' => $ahora]; }
    }
}
unset($fila);
if (!$estaba) $lista[] = ['n' => $nombre, 'p' => $puntos, 'nota' => $nota, 't' => $ahora];
usort($lista, function ($a, $b) { return $b['p'] <=> $a['p'] ?: $a['t'] <=> $b['t']; });   // empate: gana el más antiguo
$lista = array_slice($lista, 0, GUARDAR);

$puesto = 0;
foreach ($lista as $i => $fila) if (mb_strtolower($fila['n'], 'UTF-8') === $clave) { $puesto = $i + 1; break; }

$tablas[$t] = $lista;
$ultimos[$huella] = $ahora;
ftruncate($fh, 0); rewind($fh);
fwrite($fh, json_encode(['tablas' => $tablas, 'ultimos' => $ultimos], JSON_UNESCAPED_UNICODE));
fflush($fh); flock($fh, LOCK_UN); fclose($fh);

salir(['ok' => true, 'top' => top($lista), 'puesto' => $puesto]);

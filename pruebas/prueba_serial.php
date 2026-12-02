<?php
/**
 * prueba_serial.php - Pruebas de transmision con el sensor simulado.
 * Cada escenario levanta su propio sensor (simulador/sensor.py) en un puerto virtual y
 * compara lo que recibio el programa con la bitacora de lo que el sensor envio de verdad.
 */
require __DIR__ . '/../src/Protocolo.php';
require __DIR__ . '/../src/PuertoSerial.php';
require __DIR__ . '/../src/SensorEmergencia.php';

use CiudadanoAlert\Serial\{Protocolo, PuertoSerial, SensorEmergencia, ErrorSensor};

$total = $fallas = 0;
function revisar(string $nombre, bool $ok, string $detalle = ''): void
{
    global $total, $fallas;
    $total++;
    if (!$ok) {
        $fallas++;
        echo "FALLA $nombre $detalle\n";
    }
}

/** Levanta un sensor simulado y devuelve [proceso, puerto, bitacora]. */
function sensor(string $nombre, array $opciones = []): array
{
    $puerto = "/tmp/ttySENSOR-$nombre";
    $bitacora = "/tmp/bitacora-$nombre.jsonl";
    @unlink($bitacora);
    $cmd = ['python3', __DIR__ . '/../simulador/sensor.py', '--puerto', $puerto, '--bitacora', $bitacora];
    foreach ($opciones as $k => $v) {
        array_push($cmd, "--$k", (string) $v);
    }
    $p = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => STDERR], $tubos);
    for ($i = 0; $i < 100 && !file_exists($puerto); $i++) {
        usleep(50000);
    }
    if (!file_exists($puerto)) {
        throw new RuntimeException("el sensor simulado no creo $puerto");
    }
    return [$p, $puerto, $bitacora];
}

function detener(array $s): array
{
    proc_terminate($s[0]);
    proc_close($s[0]);
    return array_map(fn ($l) => json_decode($l, true), file($s[2], FILE_IGNORE_NEW_LINES));
}

function conectar(string $puerto, int $vel = 9600, string $paridad = 'N', float $espera = 0.3, int $intentos = 3, int $parada = 1): array
{
    $p = new PuertoSerial($puerto, $vel, 8, $paridad, $parada);
    $p->abrir();
    return [$p, new SensorEmergencia($p, $espera, $intentos)];
}

/** Valores que el sensor envio sin danar, por numero de secuencia. */
function enviadosIntactos(array $bitacora): array
{
    $corruptas = [];
    foreach ($bitacora as $e) {
        if ($e['evento'] === 'corrupta') {
            $corruptas[$e['trama']] = true;
        }
    }
    $v = [];
    foreach ($bitacora as $e) {
        if ($e['evento'] === 'enviada' && $e['tipo'] === 'DATO' && !isset($corruptas[$e['trama']])) {
            $c = Protocolo::analizar($e['trama']);
            $v[$c[1]][] = array_map('intval', array_slice($c, 2));
        }
    }
    return $v;
}

// ---- 1. Protocolo: CRC y deteccion de errores ---------------------------------------
revisar('CRC-16/CCITT-FALSE de "123456789" = 29B1', Protocolo::crc16('123456789') === 0x29B1);
revisar('armar', Protocolo::armar('LEER', 7) === "\$LEER,7*BA94\r\n");
revisar('analizar valida', Protocolo::analizar("\$DATO,3,245,40,3,98*" . sprintf('%04X', Protocolo::crc16('DATO,3,245,40,3,98')) . "\r\n") === ['DATO', '3', '245', '40', '3', '98']);
revisar('basura antes de la trama', Protocolo::analizar("\x91#\x07\$LEER,7*BA94\r\n") === ['LEER', '7']);
mt_srand(12);
$aceptadas = 0;
$casos = 0;
for ($i = 0; $i < 20000; $i++) {
    $t = Protocolo::armar('DATO', mt_rand(1, 9999), mt_rand(200, 900), mt_rand(0, 999), mt_rand(0, 99), mt_rand(0, 100));
    $n = strlen($t) - 2;
    foreach ([1, 2] as $cambios) {                       // 1 o 2 bits cambiados en cualquier byte
        $m = $t;
        $pos = [];
        for ($k = 0; $k < $cambios; $k++) {
            $p = mt_rand(1, $n - 1);
            $m[$p] = chr(ord($m[$p]) ^ (1 << mt_rand(0, 7)));
            $pos[] = $p;
        }
        if ($m === $t) {
            continue;
        }
        $casos++;
        if (Protocolo::analizar($m) !== null && Protocolo::analizar($m) !== Protocolo::analizar($t)) {
            $aceptadas++;
        }
    }
}
revisar("tramas con 1 o 2 bits cambiados rechazadas ($casos casos)", $aceptadas === 0, "$aceptadas aceptadas");

// ---- 2. Configuracion del puerto ----------------------------------------------------
$s = sensor('config');
foreach ([[19200, 1], [4800, 1], [9600, 2]] as [$v, $par]) {
    [$p, $c] = conectar($s[1], $v, parada: $par);
    revisar("lee de vuelta $v 8N$par", $p->leerConfiguracion() === "$v 8N$par", $p->leerConfiguracion());
    try {
        $c->ping();
        revisar("sensor rechaza $v 8N$par", false, 'respondio PONG');
    } catch (ErrorSensor $e) {
        revisar("sensor rechaza $v 8N$par", str_contains($e->getMessage(), 'CFG'), $e->getMessage());
    }
    $p->cerrar();
}
// Un puerto virtual (PTY) no implementa paridad: el programa lo detecta y lo informa
try {
    conectar($s[1], 9600, 'E');
    revisar('paridad no aplicada se reporta', false, 'abrio sin error');
} catch (RuntimeException $e) {
    revisar('paridad no aplicada se reporta', str_contains($e->getMessage(), 'stty'), $e->getMessage());
}
[$p, $c] = conectar($s[1]);
revisar('9600 8N1 aceptado', $c->ping()['id'] === 'SENS-CDMX-014');
try {
    $c->umbral('presion', 5);
    revisar('variable desconocida rechazada', false);
} catch (ErrorSensor $e) {
    revisar('variable desconocida rechazada', str_contains($e->getMessage(), 'CMD'));
}
$p->cerrar();
detener($s);

// ---- 3. Canal limpio: 500 lecturas, cada una igual a la que envio el sensor ----------
$s = sensor('limpio', ['semilla' => 3]);
[$p, $c] = conectar($s[1]);
$recibidas = [];
for ($i = 0; $i < 500; $i++) {
    $d = $c->leer();
    $recibidas[] = [(int) round($d['temperatura'] * 10), $d['humo'], $d['co'], $d['bateria']];
}
$p->cerrar();
$b = detener($s);
$enviadas = array_values(array_map(fn ($e) => $e['valores'], array_filter($b, fn ($e) => $e['evento'] === 'lectura')));
revisar('canal limpio: 500 lecturas identicas a las enviadas', $recibidas === $enviadas);
revisar('canal limpio: sin reintentos ni tramas descartadas', $c->estadisticas['reintentos'] === 0 && $c->estadisticas['tramas_invalidas'] === 0);
$limpio = $c->estadisticas;

// ---- 4. Canal con ruido: bits cambiados, tramas perdidas y basura --------------------
$s = sensor('ruido', ['semilla' => 5, 'ruido' => 0.10, 'perdida' => 0.05, 'basura' => 0.10]);
[$p, $c] = conectar($s[1], espera: 0.1, intentos: 6);
$aceptadas = [];
$errores = 0;
for ($i = 0; $i < 500; $i++) {
    try {
        $d = $c->leer();
        $aceptadas[] = [$i + 1, [(int) round($d['temperatura'] * 10), $d['humo'], $d['co'], $d['bateria']]];
    } catch (ErrorSensor) {
        $errores++;
    }
}
$p->cerrar();
$b = detener($s);
$intactos = enviadosIntactos($b);
$malas = 0;
foreach ($aceptadas as [$seq, $v]) {
    if (!in_array($v, $intactos[(string) $seq] ?? [], true)) {
        $malas++;
    }
}
$corruptas = count(array_filter($b, fn ($e) => $e['evento'] === 'corrupta'));
$perdidas = count(array_filter($b, fn ($e) => $e['evento'] === 'perdida'));
revisar('canal con ruido: 500 de 500 lecturas completadas', count($aceptadas) === 500, "$errores sin completar");
revisar('canal con ruido: ningun dato danado aceptado', $malas === 0, "$malas danados");
revisar('canal con ruido: hubo errores que recuperar', $corruptas > 0 && $perdidas > 0 && $c->estadisticas['reintentos'] > 0);
$ruido = $c->estadisticas + ['corruptas' => $corruptas, 'perdidas' => $perdidas, 'enviadas_dato' => count(array_filter($b, fn ($e) => $e['evento'] === 'enviada' && $e['tipo'] === 'DATO'))];

// ---- 5. Alertas: 40 % de tramas y 30 % de ACK perdidos; retransmision sin duplicados -----
$s = sensor('alertas', ['semilla' => 8, 'escenario' => 'incendio', 'inicio' => 0.5, 'perdida' => 0.4, 'ack-perdido' => 0.3]);
[$p, $c] = conectar($s[1], espera: 0.1, intentos: 10);
$alertas = [];
$fin = microtime(true) + 8;
while (microtime(true) < $fin) {
    $c->leer();
    $alertas = array_merge($alertas, $c->escuchar(0.2));
}
$p->cerrar();
$b = detener($s);
$emitidas = array_column(array_filter($b, fn ($e) => $e['evento'] === 'alerta'), 'num');
$enviosAlerta = count(array_filter($b, fn ($e) => in_array($e['evento'], ['enviada', 'perdida'], true) && $e['tipo'] === 'ALERTA'));
$acks = array_unique(array_column(array_filter($b, fn ($e) => $e['evento'] === 'ack'), 'num'));
sort($acks);
$llegaron = array_column($alertas, 'evento');
sort($llegaron);
revisar('alertas: las 3 alertas emitidas llegaron', $llegaron === $emitidas && count($emitidas) === 3, json_encode($llegaron));
revisar('alertas: el sensor recibio la confirmacion de las 3', $acks === [1, 2, 3], json_encode($acks));
revisar('alertas: sin duplicados aunque se retransmitieron', count($alertas) === 3 && $c->estadisticas['alertas_repetidas'] > 0, "{$c->estadisticas['alertas_repetidas']} repetidas");

echo "Canal limpio: {$limpio['comandos']} comandos, {$limpio['reintentos']} reintentos\n";
echo "Canal con ruido: {$ruido['enviadas_dato']} tramas DATO enviadas, {$ruido['corruptas']} con bits cambiados, {$ruido['perdidas']} tramas perdidas; "
   . "{$ruido['tramas_invalidas']} tramas descartadas por el programa, {$ruido['reintentos']} reintentos, 0 datos danados aceptados\n";
echo "Alertas con 40 % de tramas y 30 % de ACK perdidos: " . count($emitidas) . " emitidas, $enviosAlerta envios (con retransmisiones), "
   . count($alertas) . " procesadas, {$c->estadisticas['alertas_repetidas']} repetidas ignoradas\n";
echo number_format($total) . " verificaciones, $fallas fallas\n";
exit($fallas ? 1 : 0);

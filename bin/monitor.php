<?php
/**
 * monitor.php - Programa de consola: conecta con el sensor, lee mediciones, configura
 * umbrales y convierte las alertas en notificaciones para Ciudadano Alert.
 *
 *   php bin/monitor.php --puerto /tmp/ttySENSOR --lecturas 5 --escuchar 8 --umbral temp=500
 *
 * Opciones: --puerto, --velocidad (9600), --formato (8N1), --lecturas, --escuchar (segundos),
 * --umbral var=valor (se puede repetir), --base ruta.sqlite (guarda lecturas y alertas).
 */
require __DIR__ . '/../src/Protocolo.php';
require __DIR__ . '/../src/PuertoSerial.php';
require __DIR__ . '/../src/SensorEmergencia.php';

use CiudadanoAlert\Serial\{PuertoSerial, SensorEmergencia, ErrorSensor};

date_default_timezone_set('America/Mexico_City');
$o = getopt('', ['puerto:', 'velocidad:', 'formato:', 'lecturas:', 'escuchar:', 'umbral:', 'base:']);
$formato = $o['formato'] ?? '8N1';
$puerto = new PuertoSerial($o['puerto'] ?? '/tmp/ttySENSOR', (int) ($o['velocidad'] ?? 9600),
                           (int) $formato[0], $formato[1], (int) $formato[2]);
$base = isset($o['base']) ? new PDO('sqlite:' . $o['base'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) : null;
$base?->exec('CREATE TABLE IF NOT EXISTS lecturas (momento TEXT, temperatura REAL, humo INT, co INT, bateria INT)');
$base?->exec('CREATE TABLE IF NOT EXISTS alertas (momento TEXT, evento INT, variable TEXT, valor INT, umbral INT, nivel TEXT)');

function linea(string $texto): void
{
    printf("[%s] %s\n", date('H:i:s'), $texto);
}

const NOMBRES = ['temp' => ['temperatura', 10, ' C'], 'humo' => ['humo', 1, ' ppm'], 'co' => ['monoxido de carbono', 1, ' ppm']];

function notificar(array $a, ?PDO $base): void
{
    [$nombre, $escala, $unidad] = NOMBRES[$a['variable']] ?? [$a['variable'], 1, ''];
    $exceso = $a['valor'] / max(1, $a['umbral']);
    $nivel = $exceso >= 1.5 ? 'CRITICA' : 'ALERTA';
    linea(sprintf('NOTIFICACION %s: %s en %s%s (umbral %s%s), evento %d', $nivel, $nombre,
        $a['valor'] / $escala, $unidad, $a['umbral'] / $escala, $unidad, $a['evento']));
    $base?->prepare('INSERT INTO alertas VALUES (?, ?, ?, ?, ?, ?)')
          ->execute([date('c'), $a['evento'], $a['variable'], $a['valor'], $a['umbral'], $nivel]);
}

try {
    $puerto->abrir();
    linea("Puerto {$puerto->ruta} abierto y configurado: " . $puerto->leerConfiguracion());
    $sensor = new SensorEmergencia($puerto);
    $p = $sensor->ping();
    linea("Sensor {$p['id']} (firmware {$p['version']}) responde");
    foreach ((array) ($o['umbral'] ?? []) as $u) {
        [$var, $val] = explode('=', $u);
        $sensor->umbral($var, (int) $val);
        linea("Umbral de $var fijado en $val");
    }
    for ($i = 1; $i <= (int) ($o['lecturas'] ?? 3); $i++) {
        $d = $sensor->leer();
        linea(sprintf('Lectura %d: %.1f C, humo %d ppm, CO %d ppm, bateria %d %%', $i, $d['temperatura'], $d['humo'], $d['co'], $d['bateria']));
        $base?->prepare('INSERT INTO lecturas VALUES (?, ?, ?, ?, ?)')->execute([date('c'), ...array_values($d)]);
        foreach ($sensor->tomarAlertas() as $a) {
            notificar($a, $base);
        }
        usleep(200000);
    }
    if (isset($o['escuchar'])) {
        linea("Escuchando alertas durante {$o['escuchar']} s...");
        $fin = microtime(true) + (float) $o['escuchar'];
        while (microtime(true) < $fin) {
            $d = $sensor->leer();                                   // una lectura cada medio segundo
            foreach ($sensor->escuchar(0.5) as $a) {
                notificar($a, $base);
            }
        }
    }
    $e = $sensor->estado();
    linea("Estado del sensor: {$e['lecturas']} lecturas, {$e['errores_crc']} tramas danadas recibidas, {$e['alertas']} alertas");
    $s = $sensor->estadisticas;
    linea("Programa: {$s['comandos']} comandos, {$s['reintentos']} reintentos, {$s['tramas_invalidas']} tramas descartadas, "
        . "{$s['alertas']} alertas ({$s['alertas_repetidas']} repetidas ignoradas); "
        . "{$puerto->bytesEnviados} bytes enviados, {$puerto->bytesRecibidos} recibidos");
    $puerto->cerrar();
} catch (ErrorSensor | RuntimeException $e) {
    linea('ERROR: ' . $e->getMessage());
    exit(1);
}

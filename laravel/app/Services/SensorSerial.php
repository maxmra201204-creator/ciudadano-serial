<?php

namespace App\Services;

use CiudadanoAlert\Serial\PuertoSerial;
use CiudadanoAlert\Serial\SensorEmergencia;

/**
 * Crea el cliente del sensor con la configuracion de config/sensor.php.
 * Las clases de src/ (Protocolo, PuertoSerial, SensorEmergencia) se cargan con Composer:
 *   "autoload": { "psr-4": { "CiudadanoAlert\\Serial\\": "src/" } }
 */
class SensorSerial
{
    public function conectar(): array
    {
        $c = config('sensor');
        $puerto = new PuertoSerial($c['puerto'], $c['velocidad'], (int) $c['formato'][0], $c['formato'][1], (int) $c['formato'][2]);
        $puerto->abrir();
        $sensor = new SensorEmergencia($puerto, $c['espera'], $c['intentos']);
        foreach ($c['umbrales'] as $variable => $valor) {
            $sensor->umbral($variable, $valor);
        }

        return [$puerto, $sensor];
    }
}

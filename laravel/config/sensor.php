<?php

/*
 * Configuracion del sensor serial. En produccion el puerto es el dispositivo USB-serial
 * (/dev/ttyUSB0) que el contenedor recibe con "devices:" en docker-compose.yml.
 */
return [
    'puerto' => env('SENSOR_PUERTO', '/dev/ttyUSB0'),
    'velocidad' => (int) env('SENSOR_VELOCIDAD', 9600),
    'formato' => env('SENSOR_FORMATO', '8N1'),          // bits de datos, paridad, bits de parada
    'espera' => 0.3,                                     // segundos por respuesta
    'intentos' => 3,
    'umbrales' => ['temp' => 600, 'humo' => 300, 'co' => 50],
];

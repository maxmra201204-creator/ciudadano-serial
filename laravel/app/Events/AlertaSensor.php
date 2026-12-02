<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Se dispara por cada alerta nueva del sensor. Los listeners de Ciudadano Alert la
 * convierten en notificaciones (SMS, push, correo, pantallas en la via publica...).
 */
class AlertaSensor
{
    use Dispatchable;

    public function __construct(
        public string $sensor,
        public int $evento,
        public string $variable,
        public int $valor,
        public int $umbral,
        public string $nivel,
    ) {}
}

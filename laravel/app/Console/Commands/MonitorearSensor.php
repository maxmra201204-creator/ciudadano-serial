<?php

namespace App\Console\Commands;

use App\Events\AlertaSensor;
use App\Services\SensorSerial;
use CiudadanoAlert\Serial\ErrorSensor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * php artisan sensor:monitorear --intervalo=5
 *
 * Proceso de larga duracion (supervisado por Supervisor o un contenedor con restart):
 * lee el sensor cada N segundos, guarda la lectura y dispara AlertaSensor por cada alerta.
 */
class MonitorearSensor extends Command
{
    protected $signature = 'sensor:monitorear {--intervalo=5 : segundos entre lecturas} {--veces=0 : 0 = sin fin}';

    protected $description = 'Lee el sensor de emergencia por el puerto serial y publica sus alertas';

    public function handle(SensorSerial $servicio): int
    {
        [$puerto, $sensor] = $servicio->conectar();
        $id = $sensor->ping()['id'];
        $this->info("Conectado a {$id} en {$puerto->ruta} ({$puerto->leerConfiguracion()})");

        for ($i = 0; $this->option('veces') == 0 || $i < $this->option('veces'); $i++) {
            try {
                $d = $sensor->leer();
                DB::table('lecturas_sensor')->insert($d + ['sensor' => $id, 'created_at' => now()]);
                foreach ($sensor->escuchar((float) $this->option('intervalo')) as $a) {
                    $nivel = $a['valor'] >= 1.5 * $a['umbral'] ? 'CRITICA' : 'ALERTA';
                    // insertOrIgnore: si el proceso se reinicia y el sensor repite una alerta vieja,
                    // el indice unico (sensor, evento) la descarta y no se notifica dos veces
                    $nueva = DB::table('alertas_sensor')->insertOrIgnore($a + ['sensor' => $id, 'nivel' => $nivel, 'created_at' => now()]);
                    if (! $nueva) {
                        continue;
                    }
                    AlertaSensor::dispatch($id, $a['evento'], $a['variable'], $a['valor'], $a['umbral'], $nivel);
                    $this->warn("Alerta {$nivel}: {$a['variable']} = {$a['valor']} (umbral {$a['umbral']})");
                }
            } catch (ErrorSensor $e) {
                $this->error($e->getMessage());     // se registra y se sigue: el sensor puede recuperarse
            }
        }
        $puerto->cerrar();

        return self::SUCCESS;
    }
}

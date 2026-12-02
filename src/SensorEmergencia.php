<?php
/**
 * SensorEmergencia.php - Cliente del sensor: envia comandos, valida respuestas y recibe alertas.
 *
 * Integridad de los datos:
 *   - Cada trama lleva CRC-16; una trama danada se descarta y se cuenta.
 *   - Cada comando lleva un numero de secuencia; solo se acepta la respuesta con el mismo numero.
 *   - Si la respuesta no llega o llega danada, el comando se repite (hasta 3 intentos).
 *   - Las alertas espontaneas se confirman con $ACK; si el sensor no recibe el ACK la repite,
 *     y el cliente reconoce las repetidas por su numero de evento para no procesarlas dos veces.
 */
namespace CiudadanoAlert\Serial;

use RuntimeException;

final class ErrorSensor extends RuntimeException {}

final class SensorEmergencia
{
    private int $secuencia = 0;
    /** @var list<array{evento:int,variable:string,valor:int,umbral:int}> */
    private array $alertas = [];
    /** @var array<int,true> */
    private array $eventosVistos = [];
    public array $estadisticas = ['comandos' => 0, 'reintentos' => 0, 'tramas_invalidas' => 0,
                                  'sin_respuesta' => 0, 'alertas' => 0, 'alertas_repetidas' => 0];

    public function __construct(private PuertoSerial $puerto, private float $espera = 0.3, private int $intentos = 3) {}

    /** @return array{id:string,version:string} */
    public function ping(): array
    {
        $r = $this->comando('PING', [], 'PONG', 4);
        return ['id' => $r[2], 'version' => $r[3]];
    }

    /** @return array{temperatura:float,humo:int,co:int,bateria:int} */
    public function leer(): array
    {
        $r = $this->comando('LEER', [], 'DATO', 6);
        foreach (array_slice($r, 2) as $v) {
            if (!ctype_digit($v)) {
                throw new ErrorSensor("valor no numerico en DATO: $v");
            }
        }
        return ['temperatura' => (int) $r[2] / 10, 'humo' => (int) $r[3],
                'co' => (int) $r[4], 'bateria' => (int) $r[5]];
    }

    public function umbral(string $variable, int $valor): void
    {
        $this->comando('UMBRAL', [$variable, $valor], 'OK', 2);
    }

    /** @return array{lecturas:int,errores_crc:int,alertas:int} */
    public function estado(): array
    {
        $r = $this->comando('ESTADO', [], 'ESTADO', 5);
        return ['lecturas' => (int) $r[2], 'errores_crc' => (int) $r[3], 'alertas' => (int) $r[4]];
    }

    /** Escucha el puerto durante $segundos y devuelve las alertas nuevas (confirmadas con ACK). */
    public function escuchar(float $segundos): array
    {
        $limite = microtime(true) + $segundos;
        while (($resta = $limite - microtime(true)) > 0) {
            $linea = $this->puerto->leerLinea($resta);
            if ($linea !== null) {
                $this->procesar($linea);
            }
        }
        return $this->tomarAlertas();
    }

    /** Alertas recibidas desde la ultima llamada (tambien las que llegan entre comandos). */
    public function tomarAlertas(): array
    {
        $a = $this->alertas;
        $this->alertas = [];
        return $a;
    }

    /**
     * Envia un comando y espera la respuesta con el mismo numero de secuencia.
     * @return list<string> campos de la respuesta
     */
    private function comando(string $tipo, array $args, string $esperado, int $campos): array
    {
        $this->secuencia = $this->secuencia % 9999 + 1;
        $seq = (string) $this->secuencia;
        $this->estadisticas['comandos']++;
        for ($intento = 1; $intento <= $this->intentos; $intento++) {
            if ($intento > 1) {
                $this->estadisticas['reintentos']++;
            }
            $this->puerto->escribir(Protocolo::armar($tipo, $seq, ...$args));
            $limite = microtime(true) + $this->espera;
            while (($resta = $limite - microtime(true)) > 0) {
                $linea = $this->puerto->leerLinea($resta);
                if ($linea === null) {
                    break;
                }
                $r = $this->procesar($linea);
                if ($r === null || ($r[1] ?? null) !== $seq) {
                    continue;                     // trama danada, alerta o respuesta vieja
                }
                if ($r[0] === 'ERR') {
                    throw new ErrorSensor("el sensor respondio error {$r[2]} a $tipo");
                }
                if ($r[0] === $esperado && count($r) === $campos) {
                    return $r;
                }
            }
            $this->estadisticas['sin_respuesta']++;
        }
        throw new ErrorSensor("sin respuesta valida a $tipo despues de {$this->intentos} intentos");
    }

    /** Valida una linea; atiende las alertas y devuelve los campos de las demas tramas. */
    private function procesar(string $linea): ?array
    {
        $c = Protocolo::analizar($linea);
        if ($c === null) {
            $this->estadisticas['tramas_invalidas']++;
            return null;
        }
        if ($c[0] === 'ALERTA' && count($c) === 5 && ctype_digit($c[1])) {
            $evento = (int) $c[1];
            $this->puerto->escribir(Protocolo::armar('ACK', $evento));     // confirmar siempre
            if (isset($this->eventosVistos[$evento])) {
                $this->estadisticas['alertas_repetidas']++;
            } else {
                $this->eventosVistos[$evento] = true;
                $this->estadisticas['alertas']++;
                $this->alertas[] = ['evento' => $evento, 'variable' => $c[2], 'valor' => (int) $c[3], 'umbral' => (int) $c[4]];
            }
            return null;
        }
        return $c;
    }
}

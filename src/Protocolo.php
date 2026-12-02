<?php
/**
 * Protocolo.php - Tramas del sensor de emergencia: armado, validacion y CRC-16.
 *
 *   $TIPO,campo1,campo2,...*CRC\r\n
 *
 * El CRC-16/CCITT-FALSE (polinomio 0x1021, inicio 0xFFFF) se calcula sobre los bytes
 * entre '$' y '*' y se escribe en 4 digitos hexadecimales. Detecta todos los errores de
 * 1 y 2 bits y todas las rafagas de hasta 16 bits.
 */
namespace CiudadanoAlert\Serial;

final class Protocolo
{
    public static function crc16(string $datos): int
    {
        $crc = 0xFFFF;
        for ($i = 0, $n = strlen($datos); $i < $n; $i++) {
            $crc ^= ord($datos[$i]) << 8;
            for ($b = 0; $b < 8; $b++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }
        return $crc;
    }

    /** Arma una trama: armar('LEER', 7) -> "$LEER,7*XXXX\r\n" */
    public static function armar(string|int ...$campos): string
    {
        $cuerpo = implode(',', $campos);
        return sprintf("$%s*%04X\r\n", $cuerpo, self::crc16($cuerpo));
    }

    /**
     * Valida una linea recibida. Devuelve los campos, o null si la trama no empieza con '$',
     * no tiene '*', el CRC no son 4 digitos hexadecimales o no coincide con el contenido.
     * @return list<string>|null
     */
    public static function analizar(string $linea): ?array
    {
        $linea = trim($linea);
        $inicio = strrpos($linea, '$');          // si llego basura antes, empezar en el ultimo '$'
        if ($inicio === false) {
            return null;
        }
        $linea = substr($linea, $inicio + 1);
        $asterisco = strrpos($linea, '*');
        if ($asterisco === false) {
            return null;
        }
        $cuerpo = substr($linea, 0, $asterisco);
        $crc = substr($linea, $asterisco + 1);
        if (!preg_match('/^[0-9A-F]{4}$/', $crc) || hexdec($crc) !== self::crc16($cuerpo)) {
            return null;
        }
        if (!preg_match('/^[\x20-\x7E]*$/', $cuerpo)) {
            return null;                          // solo ASCII imprimible
        }
        return explode(',', $cuerpo);
    }
}

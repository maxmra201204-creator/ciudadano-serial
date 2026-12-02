<?php
/**
 * PuertoSerial.php - Abrir, configurar, escribir y leer un puerto serial desde PHP en Linux.
 *
 * PHP no trae funciones para puertos seriales: un puerto es un archivo de dispositivo
 * (/dev/ttyS0, /dev/ttyUSB0, /dev/ttyACM0) que se lee y escribe con fopen/fread/fwrite.
 * Los parametros de la linea (velocidad, bits de datos, paridad, bits de parada) se
 * configuran con el comando del sistema `stty`, que llama a tcsetattr() del kernel.
 */
namespace CiudadanoAlert\Serial;

use RuntimeException;

final class PuertoSerial
{
    private const VELOCIDADES = [1200, 2400, 4800, 9600, 19200, 38400, 57600, 115200];
    private const PARIDADES = ['N' => '-parenb', 'E' => 'parenb -parodd', 'O' => 'parenb parodd'];

    /** @var resource|null */
    private $manejador = null;
    private string $bufer = '';
    public int $bytesEnviados = 0;
    public int $bytesRecibidos = 0;

    public function __construct(
        public readonly string $ruta,
        public readonly int $velocidad = 9600,
        public readonly int $bitsDatos = 8,
        public readonly string $paridad = 'N',
        public readonly int $bitsParada = 1,
    ) {
        if (!in_array($velocidad, self::VELOCIDADES, true)) {
            throw new \InvalidArgumentException("velocidad no soportada: $velocidad");
        }
        if ($bitsDatos < 5 || $bitsDatos > 8 || !isset(self::PARIDADES[$paridad]) || !in_array($bitsParada, [1, 2], true)) {
            throw new \InvalidArgumentException('formato no valido (datos 5-8, paridad N/E/O, parada 1-2)');
        }
    }

    /** Formato corto, por ejemplo "9600 8N1". */
    public function formato(): string
    {
        return "{$this->velocidad} {$this->bitsDatos}{$this->paridad}{$this->bitsParada}";
    }

    public function abrir(): void
    {
        $this->configurar();
        $h = @fopen($this->ruta, 'r+b');
        if ($h === false) {
            throw new RuntimeException("no se pudo abrir {$this->ruta}");
        }
        stream_set_blocking($h, false);          // las lecturas usan stream_select con tiempo limite
        stream_set_write_buffer($h, 0);
        $this->manejador = $h;
    }

    /**
     * Aplica la configuracion con stty y la vuelve a leer para comprobarla.
     * raw: sin modo canonico, sin eco y sin traducir \r o \n (los bytes pasan tal cual).
     */
    private function configurar(): void
    {
        $opciones = sprintf('%d cs%d %s %s raw -echo -echoe -echok -ixon -ixoff -crtscts clocal cread',
            $this->velocidad, $this->bitsDatos, self::PARIDADES[$this->paridad],
            $this->bitsParada === 2 ? 'cstopb' : '-cstopb');
        exec('stty -F ' . escapeshellarg($this->ruta) . " $opciones 2>&1", $salida, $codigo);
        if ($codigo !== 0) {
            throw new RuntimeException('stty fallo: ' . implode(' ', $salida));
        }
        $leida = $this->leerConfiguracion();
        if ($leida !== $this->formato()) {
            throw new RuntimeException("el puerto quedo en $leida y se pidio {$this->formato()}");
        }
    }

    /** Lee la configuracion actual del puerto con `stty -a` y la devuelve como "9600 8N1". */
    public function leerConfiguracion(): string
    {
        exec('stty -F ' . escapeshellarg($this->ruta) . ' -a 2>&1', $salida, $codigo);
        $t = implode(' ', $salida);
        if ($codigo !== 0 || !preg_match('/speed (\d+) baud/', $t, $v) || !preg_match('/(?<![-\w])cs([5-8])/', $t, $cs)) {
            throw new RuntimeException("no se pudo leer la configuracion de {$this->ruta}");
        }
        $paridad = preg_match('/(?<![-\w])parenb/', $t) ? (preg_match('/(?<![-\w])parodd/', $t) ? 'O' : 'E') : 'N';
        $parada = preg_match('/(?<![-\w])cstopb/', $t) ? 2 : 1;
        return "{$v[1]} {$cs[1]}{$paridad}{$parada}";
    }

    public function escribir(string $datos): void
    {
        $total = 0;
        while ($total < strlen($datos)) {
            $n = fwrite($this->manejador, substr($datos, $total));
            if ($n === false) {
                throw new RuntimeException('error al escribir en el puerto');
            }
            $total += $n;
        }
        $this->bytesEnviados += $total;
    }

    /** Devuelve la siguiente linea terminada en \n, o null si no llega en $segundos. */
    public function leerLinea(float $segundos): ?string
    {
        $limite = microtime(true) + $segundos;
        while (($p = strpos($this->bufer, "\n")) === false) {
            $resta = $limite - microtime(true);
            if ($resta <= 0) {
                return null;
            }
            $leer = [$this->manejador];
            $nada = null;
            if (stream_select($leer, $nada, $nada, (int) $resta, (int) (fmod($resta, 1) * 1e6)) > 0) {
                $datos = fread($this->manejador, 4096);
                if ($datos !== false && $datos !== '') {
                    $this->bufer .= $datos;
                    $this->bytesRecibidos += strlen($datos);
                }
            }
        }
        $linea = substr($this->bufer, 0, $p + 1);
        $this->bufer = substr($this->bufer, $p + 1);
        return $linea;
    }

    public function cerrar(): void
    {
        if ($this->manejador) {
            fclose($this->manejador);
            $this->manejador = null;
        }
    }
}

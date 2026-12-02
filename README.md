# ciudadano-serial

Programa en PHP que se comunica por **puerto serial** con un sensor de emergencia
(temperatura, humo y monóxido de carbono) para **Ciudadano Alert**: configura el puerto,
envía comandos, recibe lecturas y alertas, y verifica la integridad de cada trama con CRC-16.

| Archivo | Contenido |
|---|---|
| `src/PuertoSerial.php` | Abre el puerto, lo configura con `stty` (velocidad, bits de datos, paridad, parada) y lo comprueba |
| `src/Protocolo.php` | Tramas `$TIPO,campos*CRC` con CRC-16/CCITT-FALSE |
| `src/SensorEmergencia.php` | Comandos con número de secuencia, reintentos, alertas con ACK y sin duplicados |
| `bin/monitor.php` | Programa de consola: lecturas, umbrales y notificaciones; guarda en SQLite |
| `simulador/sensor.py` | Sensor simulado en un puerto virtual (PTY), con ruido, pérdidas y escenario de incendio |
| `pruebas/prueba_serial.php` | Pruebas de transmisión contra el simulador |
| `laravel/` | Servicio, comando `php artisan sensor:monitorear`, evento `AlertaSensor` y migración |

## Uso

```sh
make test                      # pruebas de transmisión (unos 15 s)
make demo                      # sensor simulado con incendio + monitor
make sensor                    # solo el sensor (en otra terminal: php bin/monitor.php --puerto /tmp/ttySENSOR)
```

Configuración del sensor: **9600 baudios, 8 bits de datos, sin paridad, 1 bit de parada (8N1)**.

## Docker

```sh
docker build -t ciudadano/serial .        # ejecuta las pruebas al construir
docker run --rm ciudadano/serial          # demostración
docker compose --profile hardware run --rm monitor   # con un sensor real en /dev/ttyUSB0
```

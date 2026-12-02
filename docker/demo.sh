#!/bin/sh
# demo.sh - levanta el sensor simulado y ejecuta el monitor contra el, en el mismo contenedor.
# Escenario: incendio a los 3 s; umbral de temperatura 50.0 C.
set -e
rm -f /tmp/ciudadano.sqlite
python3 simulador/sensor.py --puerto /tmp/ttySENSOR --escenario incendio --inicio 3 &
SENSOR=$!
trap 'kill $SENSOR 2>/dev/null' EXIT
while [ ! -e /tmp/ttySENSOR ]; do sleep 0.1; done
php bin/monitor.php --puerto /tmp/ttySENSOR --lecturas 3 --escuchar 5 --umbral temp=500 --base /tmp/ciudadano.sqlite
echo
echo "Alertas guardadas en la base:"
php -r '$b = new PDO("sqlite:/tmp/ciudadano.sqlite"); foreach ($b->query("SELECT evento, variable, valor, umbral, nivel FROM alertas") as $f) echo "  evento {$f[0]}: {$f[1]} = {$f[2]} (umbral {$f[3]}) -> {$f[4]}\n";'

# Makefile - Comunicacion serial con el sensor de emergencia (Ciudadano Alert)
test:
	php pruebas/prueba_serial.php

demo:
	sh docker/demo.sh

# Sensor simulado en primer plano (para usar bin/monitor.php desde otra terminal)
sensor:
	python3 simulador/sensor.py --puerto /tmp/ttySENSOR --escenario incendio --inicio 10

.PHONY: test demo sensor

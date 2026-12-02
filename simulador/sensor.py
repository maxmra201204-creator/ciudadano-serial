"""sensor.py - Sensor de emergencia simulado conectado a un puerto serial virtual.

Crea un par de pseudoterminales (PTY): el programa PHP abre el extremo "esclavo"
como si fuera un puerto serial fisico (/dev/ttyUSB0, COM3...), y este script hace
de dispositivo en el otro extremo. Un enlace simbolico da al puerto un nombre fijo:

    python3 simulador/sensor.py --puerto /tmp/ttySENSOR

Como un equipo real, el sensor solo entiende al programa si el puerto esta configurado
igual que el: 9600 baudios, 8 bits de datos, sin paridad, 1 bit de parada (9600 8N1).
Si no, contesta $ERR,<seq>,CFG.

Protocolo (texto ASCII, una trama por linea):

    $TIPO,campo1,campo2,...*CRC\\r\\n       CRC = CRC-16/CCITT-FALSE en 4 digitos hex
                                           de los bytes entre '$' y '*'

    Programa -> sensor                    Sensor -> programa
    $PING,seq                             $PONG,seq,id,version
    $LEER,seq                             $DATO,seq,temp_dC,humo_ppm,co_ppm,bateria_pct
    $UMBRAL,seq,variable,valor            $OK,seq   o   $ERR,seq,codigo
    $ESTADO,seq                           $ESTADO,seq,lecturas,errores_crc,alertas
    $ACK,evento                           (confirma una alerta; no tiene respuesta)
                                          $ALERTA,evento,variable,valor,umbral  (espontanea)

Una alerta sin $ACK se retransmite cada 0.5 s, hasta 10 veces.

Opciones de prueba: --ruido p (probabilidad de cambiar un byte de cada trama enviada),
--perdida p (probabilidad de no enviar una trama), --ack-perdido p (probabilidad
de ignorar un $ACK, como si se perdiera en el cable), --basura p (bytes aleatorios entre
tramas), --escenario incendio (la temperatura y el humo suben despues de --inicio s).
Cada trama que envia o recibe se registra en --bitacora (JSON por linea).
"""
import argparse, json, os, pty, random, select, signal, sys, termios, time

VERSION = '1.2'


def crc16(datos: bytes) -> int:
    """CRC-16/CCITT-FALSE: polinomio 0x1021, valor inicial 0xFFFF."""
    crc = 0xFFFF
    for b in datos:
        crc ^= b << 8
        for _ in range(8):
            crc = ((crc << 1) ^ 0x1021) & 0xFFFF if crc & 0x8000 else (crc << 1) & 0xFFFF
    return crc


def trama(*campos) -> bytes:
    cuerpo = ','.join(str(c) for c in campos).encode('ascii')
    return b'$' + cuerpo + b'*' + f'{crc16(cuerpo):04X}'.encode() + b'\r\n'


def analizar(linea: bytes):
    """Devuelve la lista de campos, o None si la trama esta mal formada o el CRC no coincide."""
    linea = linea.strip()
    if not linea.startswith(b'$') or b'*' not in linea:
        return None
    cuerpo, _, crc = linea[1:].rpartition(b'*')
    try:
        if int(crc, 16) != crc16(cuerpo) or len(crc) != 4:
            return None
        return cuerpo.decode('ascii').split(',')
    except ValueError:
        return None


class Sensor:
    def __init__(self, a):
        self.a = a
        self.rnd = random.Random(a.semilla)
        self.inicio = time.monotonic()
        self.umbral = {'temp': 600, 'humo': 300, 'co': 50}      # 60.0 C, 300 ppm, 50 ppm
        self.lecturas = self.errores_crc = self.eventos = 0
        self.pendientes = {}                                     # evento -> [trama, envios, proximo]
        self.alertado = set()
        self.bitacora = open(a.bitacora, 'a') if a.bitacora else None
        self.maestro, esclavo = pty.openpty()
        self.esclavo_fd = esclavo
        # El puerto queda con la configuracion por omision de Linux (38400 baudios, modo
        # canonico con eco). El programa PHP debe configurarlo; si no, el sensor no le contesta.
        nombre = os.ttyname(esclavo)
        if os.path.lexists(a.puerto):
            os.remove(a.puerto)
        os.symlink(nombre, a.puerto)
        self.registrar('inicio', puerto=a.puerto, pty=nombre)

    def registrar(self, evento, **datos):
        if self.bitacora:
            datos.update(t=round(time.monotonic() - self.inicio, 4), evento=evento)
            self.bitacora.write(json.dumps(datos) + '\n')
            self.bitacora.flush()

    def configuracion_correcta(self):
        """Lee la configuracion que el programa le dio al puerto (termios del esclavo)."""
        iflag, oflag, cflag, lflag, ispeed, ospeed, cc = termios.tcgetattr(self.esclavo_fd)
        return (ospeed == termios.B9600 and ispeed in (termios.B9600, 0)
                and cflag & termios.CSIZE == termios.CS8
                and not cflag & termios.PARENB and not cflag & termios.CSTOPB
                and not lflag & termios.ICANON and not lflag & termios.ECHO)

    def enviar(self, datos: bytes, tipo):
        if self.a.basura and self.rnd.random() < self.a.basura:
            ruido = bytes(self.rnd.randrange(256) for _ in range(self.rnd.randint(1, 8)))
            os.write(self.maestro, ruido.replace(b'\n', b'#'))
        if self.rnd.random() < self.a.perdida:
            self.registrar('perdida', tipo=tipo, trama=datos.decode())
            return
        enviado = bytearray(datos)
        if self.rnd.random() < self.a.ruido:
            i = self.rnd.randrange(1, len(enviado) - 2)          # no toca '$' ni el fin de linea
            enviado[i] ^= 1 << self.rnd.randrange(7)
            self.registrar('corrupta', tipo=tipo, trama=datos.decode(), enviada=bytes(enviado).decode('latin-1'))
        os.write(self.maestro, bytes(enviado))
        self.registrar('enviada', tipo=tipo, trama=datos.decode())

    def medir(self):
        """Valores del sensor en enteros: temperatura en decimas de grado, gases en ppm."""
        t = time.monotonic() - self.inicio
        fuego = self.a.escenario == 'incendio' and t >= self.a.inicio_evento
        sube = min(1.0, (t - self.a.inicio_evento) / 2.0) if fuego else 0.0
        temp = 245 + self.rnd.randint(-5, 5) + int(sube * 500)
        humo = 40 + self.rnd.randint(0, 10) + int(sube * 600)
        co = 3 + self.rnd.randint(0, 2) + int(sube * 80)
        bat = max(0, 98 - int(t // 60))
        return temp, humo, co, bat

    def revisar_alertas(self, valores):
        for var, val in zip(('temp', 'humo', 'co'), valores[:3]):
            if val > self.umbral[var] and var not in self.alertado:
                self.alertado.add(var)
                self.eventos += 1
                t = trama('ALERTA', self.eventos, var, val, self.umbral[var])
                self.pendientes[self.eventos] = [t, 0, 0.0]
                self.registrar('alerta', num=self.eventos, variable=var, valor=val, umbral=self.umbral[var])

    def atender(self, campos):
        tipo, seq = campos[0], campos[1] if len(campos) > 1 else '0'
        if tipo == 'ACK':
            if self.rnd.random() < self.a.ack_perdido:          # el ACK "se pierde en el cable"
                self.registrar('ack_perdido', num=int(seq))
                return
            if self.pendientes.pop(int(seq), None) is not None:
                self.registrar('ack', num=int(seq))
            return
        if not self.configuracion_correcta():
            self.enviar(trama('ERR', seq, 'CFG'), 'ERR')
            return
        if tipo == 'PING':
            self.enviar(trama('PONG', seq, self.a.id, VERSION), 'PONG')
        elif tipo == 'LEER':
            v = self.medir()
            self.lecturas += 1
            self.registrar('lectura', seq=seq, valores=v)
            self.enviar(trama('DATO', seq, *v), 'DATO')
            self.revisar_alertas(v)
        elif tipo == 'UMBRAL' and len(campos) == 4 and campos[2] in self.umbral and campos[3].isdigit():
            self.umbral[campos[2]] = int(campos[3])
            self.alertado.discard(campos[2])
            self.enviar(trama('OK', seq), 'OK')
        elif tipo == 'ESTADO':
            self.enviar(trama('ESTADO', seq, self.lecturas, self.errores_crc, self.eventos), 'ESTADO')
        else:
            self.enviar(trama('ERR', seq, 'CMD'), 'ERR')

    def ciclo(self):
        bufer = b''
        while True:
            listos, _, _ = select.select([self.maestro], [], [], 0.05)
            if listos:
                try:
                    bufer += os.read(self.maestro, 4096)
                except OSError:
                    bufer = b''                      # el programa cerro el puerto: seguir esperando
                while b'\n' in bufer:
                    linea, bufer = bufer.split(b'\n', 1)
                    campos = analizar(linea)
                    if campos is None:
                        self.errores_crc += 1
                        self.registrar('recibida_invalida', linea=linea.decode('latin-1'))
                        self.enviar(trama('ERR', 0, 'CRC'), 'ERR')
                    else:
                        self.registrar('recibida', campos=campos)
                        self.atender(campos)
            # retransmision de alertas sin confirmar
            ahora = time.monotonic()
            for ev, p in list(self.pendientes.items()):
                if ahora >= p[2]:
                    if p[1] >= 10:
                        self.registrar('alerta_abandonada', num=ev)
                        del self.pendientes[ev]
                        continue
                    p[1] += 1
                    p[2] = ahora + 0.5
                    self.enviar(p[0], 'ALERTA')


def main():
    a = argparse.ArgumentParser()
    a.add_argument('--puerto', default='/tmp/ttySENSOR')
    a.add_argument('--id', default='SENS-CDMX-014')
    a.add_argument('--semilla', type=int, default=1)
    a.add_argument('--ruido', type=float, default=0.0)
    a.add_argument('--perdida', type=float, default=0.0)
    a.add_argument('--basura', type=float, default=0.0)
    a.add_argument('--ack-perdido', dest='ack_perdido', type=float, default=0.0)
    a.add_argument('--escenario', choices=['normal', 'incendio'], default='normal')
    a.add_argument('--inicio', dest='inicio_evento', type=float, default=3.0)
    a.add_argument('--bitacora')
    args = a.parse_args()
    s = Sensor(args)
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
    print(f'Sensor {args.id} listo en {args.puerto}', flush=True)
    try:
        s.ciclo()
    finally:
        if os.path.islink(args.puerto):
            os.remove(args.puerto)


if __name__ == '__main__':
    main()

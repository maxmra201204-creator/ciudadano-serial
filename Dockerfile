# Entorno de desarrollo: PHP 8.3 (con SQLite), Python 3 para el sensor simulado y stty
FROM ubuntu:24.04
RUN apt-get update \
 && apt-get install -y --no-install-recommends php-cli php-sqlite3 python3 make coreutils \
 && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY . .
# Si una prueba de transmision falla, la imagen no se construye
RUN make test
# Por omision: el sensor simulado y el monitor en el mismo contenedor
CMD ["sh", "docker/demo.sh"]

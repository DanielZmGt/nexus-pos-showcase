# Nexus POS – PHP 8.2 + Apache (mod_php)
#
# Audit 4.2 (2026-05-21): endurecido para correr Apache rootless en puerto
# no-privilegiado 8080 + USER www-data:www-data. El default del image
# `php:8.2-apache` arranca Apache como root (binding privilegiado al 80) y
# después dropa workers a www-data. Eso significa que cualquier escalada por
# bug en mod_php / extensión / config corre como root durante el bootstrap.
# Acá lo prevenimos: el proceso entero corre como www-data desde PID 1.
#
# El mapping del docker-compose.yml usa 8090:8080 para que la URL pública
# (http://localhost:8090) no cambie.
FROM public.ecr.aws/docker/library/php:8.2-apache

# Extensiones necesarias por la app (PDO MySQL, GD, intl, zip) + cliente mysql para depurar
# + curl para el healthcheck del docker-compose (Audit 4.2).
RUN apt-get update && apt-get install -y --no-install-recommends \
        libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libicu-dev \
        libonig-dev unzip default-mysql-client curl \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mysqli gd zip intl mbstring \
    && a2enmod rewrite headers env \
    && rm -rf /var/lib/apt/lists/*

# Tuning PHP para POS (uploads, sesiones, zona horaria)
# date.timezone = UTC a propósito: el POS guarda en UTC y convierte al mostrar
# con fecha_local()/fecha_hoy_local(). Dejarlo en UTC (igual que php_portable.ini)
# hace que cualquier date() nativo perdido salte a la vista. Ver docs/AUDIT_TIME.md.
RUN { \
    echo "upload_max_filesize=20M"; \
    echo "post_max_size=20M"; \
    echo "memory_limit=256M"; \
    echo "max_execution_time=120"; \
    echo "date.timezone=UTC"; \
    echo "display_errors=Off"; \
    echo "log_errors=On"; \
} > /usr/local/etc/php/conf.d/nexus.ini

# Apache: respetar variables de entorno del contenedor (PassEnv) y honrar .htaccess si la app lo requiere
RUN sed -ri 's!<Directory /var/www/>.*!&\n    AllowOverride All!' /etc/apache2/apache2.conf || true

# Audit 4.2: switch Apache a puerto 8080 + permisos para que www-data pueda
# escribir los PID/log/lock files (normalmente dueño root en la image base).
RUN sed -i 's/Listen 80/Listen 8080/' /etc/apache2/ports.conf \
    && sed -i 's/:80>/:8080>/g' /etc/apache2/sites-available/000-default.conf \
    && chown -R www-data:www-data /var/run/apache2 /var/log/apache2 /var/lock/apache2 /etc/apache2

WORKDIR /var/www/html
COPY --chown=www-data:www-data . /var/www/html/

# Directorios escribibles por Apache (el bind mount del compose sobreescribe
# /var/www/html en dev, pero este chown cubre despliegues sin bind mount).
RUN mkdir -p uploads data/sessions \
    && chown -R www-data:www-data uploads data \
    && chmod -R 755 uploads data \
    && chmod 700 data/sessions

# Audit 4.2: dropear privilegios. A partir de acá Apache no puede bindear <1024;
# por eso EXPOSE 8080 (no 80). En el compose: ports: ["8090:8080"].
USER www-data:www-data

EXPOSE 8080

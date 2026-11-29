# Basis-Image von PHP mit Apache
FROM php:8.5-apache

# Installiere benötigte PHP-Erweiterungen
RUN apt-get update && apt-get install -y \
    nano \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libwebp-dev \
    libzip-dev \
    git \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install gd zip bcmath exif \
    && php -r 'exit(gd_info()["WebP Support"] ? 0 : 1);' \
    && a2enmod rewrite \
    && sed -i 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf


COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# PHP-Einstellungen. Als ein Dokument geschrieben statt mit sieben echo:
# Eine der Zeilen benutzte ">" statt ">>" und warf alles davor weg, sodass
# weder display_errors noch log_errors ankamen. Ein Fehler führte dann zu
# einer weißen Seite ohne jeden Eintrag im Protokoll.
RUN { \
    echo "display_errors=Off"; \
    echo "log_errors=On"; \
    echo "error_log=/proc/self/fd/2"; \
    echo "error_reporting=E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED"; \
    echo "memory_limit=128M"; \
    echo "upload_max_filesize=20M"; \
    echo "post_max_size=20M"; \
    } > /usr/local/etc/php/conf.d/docker-php.ini

COPY mpm_prefork.conf /etc/apache2/mods-available/mpm_prefork.conf
COPY template/ /var/template_init/
# Abhängigkeiten (Slim, TinyMCE). vendor/ bleibt außerhalb des Webroots,
# weil dieser in der Entwicklung per Bind-Mount überlagert wird; TinyMCE
# wird in den Webroot kopiert, weil er vom Browser geladen wird - Quill,
# der zweite wählbare Editor, liegt fertig gebaut schon in src/js/vendor
# und src/css und braucht keinen eigenen Schritt hier.
COPY composer.json composer.lock /var/composer/
RUN cd /var/composer && composer install --no-dev --optimize-autoloader \
    && cp -r ./vendor/tinymce/tinymce /var/www/html/
COPY entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

WORKDIR /var/git
# Pinned to release 2.6 by commit, not by tag or branch: the file is patched
# below and runs with full access to the webroot, so an upstream change must
# not reach the image unreviewed. The grep fails the build if the patch no
# longer applies.
RUN git clone https://github.com/prasathmani/tinyfilemanager && cd tinyfilemanager && \
    git checkout -q 232fc78f2e3d1d36171fe7c766283aa2d1424f0d && \
    grep -q '^\$use_auth = true;' tinyfilemanager.php && \
    sed -i "s/\$use_auth = true;/\$use_auth = false;/" tinyfilemanager.php && \
    sed -i '1a\
session_start(); if(!($_SESSION["usertyp"] == 3)) die("login required");' tinyfilemanager.php && \
    cp tinyfilemanager.php /var/www/html

##

WORKDIR /var/www/html

COPY src/ /var/www/html/

RUN mkdir /var/db \
    && mkdir /var/template \
    && mkdir -p /var/www/html/images/uploads \
    && ln -s /var/template /var/www/html/template_files \
    && chown -R www-data:www-data /var/www/html \
    && chown -R www-data:www-data /var/db \
    && chown -R www-data:www-data /var/template

USER www-data

ENTRYPOINT ["/entrypoint.sh"]
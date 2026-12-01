# PHP 8.4.27 fixes CVE-2026-109618 and CVE-2026-109619. Keep the
# patch version explicit so an old cached image cannot silently remain in use.
FROM php:8.4.27-apache-trixie

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends libonig-dev libsqlite3-dev; \
    docker-php-ext-install -j"$(nproc)" mbstring pdo_sqlite; \
    apt-get purge -y --auto-remove libonig-dev libsqlite3-dev; \
    rm -rf /var/lib/apt/lists/*

RUN a2enmod headers rewrite \
    && a2dismod autoindex -f \
    && printf 'ServerTokens Prod\nServerSignature Off\nTraceEnable Off\n' \
       > /etc/apache2/conf-available/security-hardening.conf \
    && a2enconf security-hardening

COPY docker/apache-markit.conf /etc/apache2/conf-available/markit.conf
COPY docker/php-production.ini /usr/local/etc/php/conf.d/zz-markit-production.ini
RUN a2enconf markit

WORKDIR /var/www/html

# Copy only runtime files. Development files, secrets, and Git metadata must not
# become web-readable image layers.
COPY --chown=www-data:www-data auth.php db.php file_operations.php index.php login.php logout.php ./
COPY --chown=www-data:www-data scripts.js styles.css manifest.json favicon.ico mmd_512.png mmd_1024.png ./

# Administrative utilities remain available to docker exec, but are kept out
# of Apache's document root so they cannot be invoked over HTTP.
COPY add_user.php migrate_to_db.php export_to_zip.php db.php /opt/markit-tools/

# Only the persistent database directory is writable by the Apache worker.
RUN install -d -o www-data -g www-data -m 0750 /var/www/sqlite_data \
    && find /var/www/html -type d -exec chmod 0755 {} + \
    && find /var/www/html -type f -exec chmod 0644 {} + \
    && chmod -R 0755 /opt/markit-tools

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=3s --start-period=10s --retries=3 \
    CMD curl --fail --silent --output /dev/null http://127.0.0.1/login.php || exit 1

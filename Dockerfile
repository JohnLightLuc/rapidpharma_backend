FROM php:8.3-fpm

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx unzip \
    && rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled/default \
    && ln -sf /dev/stdout /var/log/nginx/access.log \
    && ln -sf /dev/stderr /var/log/nginx/error.log \
    && install-php-extensions exif gd opcache pcntl pdo_mysql zip \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

COPY . .
COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY php/uploads.ini /usr/local/etc/php/conf.d/uploads.ini
# storage est exclu de l'image (volume) : Laravel a besoin de ses dossiers dès la construction
RUN mkdir -p storage/app/private storage/app/public storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views \
    && composer dump-autoload --no-dev --optimize \
    && ln -sfn /app/storage/app/public public/storage \
    && chown -R www-data:www-data bootstrap/cache

# Valeurs par défaut, remplaçables dans Coolify. Les logs s'affichent dans Coolify.
ENV APP_ENV=production APP_DEBUG=false APP_LOCALE=fr APP_TIMEZONE=Africa/Abidjan LOG_CHANNEL=stderr LOG_LEVEL=info
ENV SESSION_DRIVER=array CACHE_STORE=database DB_CONNECTION=mysql TRUSTED_PROXIES=private_ranges

EXPOSE 80
HEALTHCHECK --interval=15s --timeout=5s --start-period=60s --retries=5 CMD curl -fsS http://127.0.0.1/up || exit 1
CMD ["bash", "docker/start.sh"]

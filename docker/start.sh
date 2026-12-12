#!/bin/bash
set -e
cd /app

if [ -z "$APP_KEY" ]; then
    echo "APP_KEY manquante. La créer avec « php artisan key:generate --show », puis l'ajouter dans Coolify."
    exit 1
fi

php_www() { runuser -u www-data -- php "$@"; }

# Le volume monté sur /app/storage est vide au premier démarrage
mkdir -p storage/app/private storage/app/public storage/logs storage/framework/{cache/data,sessions,views}
chown -R www-data:www-data storage

php_www artisan migrate --force

php_www artisan optimize

# Tâches planifiées, chaque minute
(while true; do php_www artisan schedule:work || true; sleep 5; done) &

# File d'attente : notifications push. Relancée toutes les heures pour reprendre le code déployé et libérer la mémoire.
(while true; do php_www artisan queue:work --sleep=1 --tries=1 --max-time=3600 || true; sleep 5; done) &

# Temps réel des discussions (Reverb) quand BROADCAST_CONNECTION=reverb. nginx relaie /app vers lui.
if [ "$BROADCAST_CONNECTION" = "reverb" ]; then
    (while true; do php_www artisan reverb:start --host=127.0.0.1 --port=8080 || true; sleep 5; done) &
fi

php-fpm -F &
nginx -g "daemon off;" &

# Si PHP ou Nginx s'arrête, le conteneur s'arrête aussi et Coolify le relance
trap 'kill $(jobs -p) 2>/dev/null; exit 0' TERM QUIT INT
wait -n
exit 1

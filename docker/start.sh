#!/bin/sh
# Starts everything the app needs in one container.
cd /var/www/html

# Reverb runs in this container: no need to go around over the internet
export REVERB_HOST=127.0.0.1 REVERB_PORT=8080 REVERB_SCHEME=http
export DB_PERSISTENT=${DB_PERSISTENT:-true}

as_app() { su-exec www-data "$@"; }

# Starts a program again when it stops
keep_running() {
    while true; do
        as_app "$@"
        echo "Stopped, starting again: $*"
        sleep 3
    done
}

# A new volume on storage/app is empty and belongs to root
mkdir -p storage/app/public storage/app/private
chown -R www-data:www-data storage bootstrap/cache

# The database can need a moment to wake up
for try in 1 2 3 4 5; do
    as_app php artisan migrate --force && break
    sleep 5
done

php artisan storage:link --force
as_app php artisan config:cache || as_app php artisan config:clear
as_app php artisan route:cache || as_app php artisan route:clear
as_app php artisan view:cache

keep_running php artisan reverb:start --host=0.0.0.0 --port=8080 &
keep_running php artisan queue:work --sleep=3 --tries=3 --max-time=3600 &

# The daily backup is asked for on the hour, also in India (half an hour apart)
while true; do
    sleep $((1801 - $(date +%s) % 1800))
    as_app php artisan schedule:run
done &

php-fpm -D
exec nginx -g 'daemon off;'

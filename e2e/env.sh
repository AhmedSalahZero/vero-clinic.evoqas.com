# The journey tests run on their own scratch database, never on the one in .env. JOURNEY_DB picks another one: vero_clinic_<name>_test.
case "${JOURNEY_DB:=vero_clinic_journey}" in vero_clinic_journey|vero_clinic_*_test) ;; *) echo "Stopped: '$JOURNEY_DB' is not a scratch database." >&2; exit 1;; esac
export APP_ENV=local APP_DEBUG=true APP_URL=http://127.0.0.1:${JOURNEY_PORT:-8123}
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=${JOURNEY_DB_PORT:-3399} DB_USERNAME=root DB_PASSWORD= DB_DATABASE=$JOURNEY_DB
export DB_URL= DB_SOCKET=   # either one would win over the line above
export CACHE_STORE=${JOURNEY_CACHE:-file} SESSION_DRIVER=file QUEUE_CONNECTION=sync MAIL_MAILER=log XDEBUG_MODE=off
export JOURNEY_PASSWORD="Jx1!$(hostname | md5sum | cut -c1-14)"   # opens the scratch copy only, and differs on every machine
export DEFAULT_PASSWORD=$JOURNEY_PASSWORD

# A cached config ignores the lines above, and would send the reset to the database of .env.
journey_db_only() {
    local db; db=$(php artisan tinker --execute='$c = config("database.connections.".config("database.default")); echo $c["host"].":".$c["port"]."/".$c["database"];')
    [ "$db" = "$DB_HOST:$DB_PORT/$DB_DATABASE" ] || { echo "Stopped: the app would use the database '$db', not the journey one. Run: php artisan config:clear" >&2; return 1; }
}

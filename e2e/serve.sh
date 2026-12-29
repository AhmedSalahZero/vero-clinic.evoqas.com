#!/bin/bash
# Builds the screens and serves the journey copy of the app.   bash e2e/serve.sh
cd "$(dirname "$0")/.." && . e2e/env.sh
[ -f public/hot ] && { echo "Stop npm run dev first: public/hot is there."; exit 1; }
journey_db_only || exit 1
npm run build --silent >/dev/null && PHP_CLI_SERVER_WORKERS=6 php artisan serve --no-reload --host=127.0.0.1 --port="${JOURNEY_PORT:-8123}"

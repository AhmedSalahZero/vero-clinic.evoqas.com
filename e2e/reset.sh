#!/bin/bash
# Puts the journey database back to its starting point.   bash e2e/reset.sh
cd "$(dirname "$0")/.." && . e2e/env.sh
set -e
journey_db_only
php artisan migrate:fresh --seed --force --quiet || { echo "The seeding failed: run it without --quiet to see why." >&2; exit 1; }
php artisan cache:clear --quiet
php e2e/seed.php

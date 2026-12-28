#!/bin/bash
# Runs on the server. gpush calls it after every push.
set -euo pipefail
cd "$(dirname "$0")"

PHP="${PHP:-/usr/local/bin/ea-php84}"
COMPOSER="$(command -v composer)"

echo ">>> Fetching latest code"
git fetch origin master

# The server has no Node, so public/build comes from git. Check it before the site goes down.
echo ">>> Checking the built files"
git show origin/master:public/build/manifest.json | "$PHP" -r '
    exec("git ls-tree -r --name-only origin/master public/build", $present);
    $missing = [];
    foreach (json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR) as $entry) {
        foreach ([$entry["file"], ...$entry["css"] ?? [], ...$entry["assets"] ?? []] as $file) {
            if (! in_array("public/build/$file", $present, true)) { $missing[] = $file; }
        }
    }
    if ($missing) {
        fwrite(STDERR, "ERROR: not in git: ".implode(", ", array_unique($missing)).". Run npm run build, commit public/build and deploy again.\n");
        exit(1);
    }
'

trap 'echo "ERROR: deploy stopped, the site is still in maintenance mode. Fix the problem and run ./deploy.sh again." >&2' ERR

echo ">>> Maintenance mode ON"
# An install that broke halfway leaves an app that cannot start. Go on, the install below repairs it.
if ! down_error="$("$PHP" artisan down 2>&1)"; then
    if "$PHP" artisan --version >/dev/null 2>&1; then
        echo "ERROR: could not start maintenance mode, nothing was changed. $down_error" >&2
        exit 1
    fi
    echo "    The app cannot start, so it is down already. Going on."
fi

echo ">>> Updating the code"
git merge --ff-only origin/master

echo ">>> Installing dependencies"
"$PHP" "$COMPOSER" install --no-dev --no-interaction --prefer-dist --optimize-autoloader

echo ">>> Clearing cache"
"$PHP" artisan optimize:clear

echo ">>> Running migrations"
"$PHP" artisan migrate --force

echo ">>> Restarting the queue worker"
"$PHP" artisan queue:restart

echo ">>> Maintenance mode OFF"
"$PHP" artisan up

echo ">>> Deployment finished"

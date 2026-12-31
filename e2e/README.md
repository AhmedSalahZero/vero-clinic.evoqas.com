# Browser journeys

They try the app in a real browser, as each role, on a scratch database. They never touch the database in `.env`: `serve.sh` and `reset.sh` stop when the app is not on the journey database (for example after `php artisan config:cache`).

1. A MySQL or MariaDB server on `127.0.0.1:3399`, user `root` without a password, with an empty database `vero_clinic_journey`.
2. `npm i --no-save playwright && npx playwright install chromium`
3. `bash e2e/serve.sh` and leave it running (stop `npm run dev` first)
4. In another terminal:

```
. e2e/env.sh
export JOURNEY_IDS=$(bash e2e/reset.sh)
node e2e/branch-lock.mjs
node e2e/windows.mjs        # the windows: reasons inside, keyboard, phone
node e2e/visit-two.mjs      # the visit: a slow net, a refused save, two people, the allergy
```

The pictures go to `storage/e2e-run` (`JOURNEY_SHOTS` changes it). `kit.mjs` holds the shared steps: sign in, language, size, open a shift, check, picture. `seed.php` makes the records: the same set in two branches, and a patient who uses both. Run `reset.sh` before each journey.

# Vero Clinics

Clinic management, analysis and a full accounting engine in one bilingual (English / Arabic) installable app.

**Stack:** Laravel 12 · PHP 8.4 · Vue 3 (Inertia) · Tailwind 4 · MySQL

This is **part 1 of phase 3 — the foundation**: the project base, the complete stylesheet, the page layout
(collapsible sidebar, top bar, phone bar), sign-in, English/Arabic with right-to-left, the 12 roles and
their menus, clinic feature switches, and the platform owner's "create organization" screen.
The remaining administration screens and the clinic modules arrive phase by phase.

---

## 1. First-time setup (Laravel Herd on your computer)

1. **Create the database** in MySQL Workbench (once):

   ```sql
   CREATE DATABASE vero_clinic CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

2. **Put the project where Herd looks for sites.** Herd serves every folder inside its sites folder
   automatically. Name the folder `vero-clinic` and the address becomes **http://vero-clinic.test**.

3. **Open a terminal in the project folder** (in Herd: right-click the site → *Open in Terminal*) and run:

   ```bash
   composer install
   npm install
   cp .env.example .env
   php artisan key:generate
   ```

   * `composer install` / `npm install` download the libraries (a few minutes, once).

4. **Set `DEFAULT_PASSWORD` in `.env`.** The example uses database `vero_clinic` and user `root` with no
   password, the Herd default. If yours is different, change `DB_USERNAME` / `DB_PASSWORD` too. Then run:

   ```bash
   php artisan migrate --seed
   npm run build
   ```

   * `php artisan migrate --seed` creates all the tables and the demo data.
   * `npm run build` prepares the screens. While you are working on screens use `npm run dev` instead.

5. **Open http://vero-clinic.test** and sign in.

## 2. Who can sign in (demo data)

The seeder creates these accounts. Their password is the `DEFAULT_PASSWORD` you set in `.env` before seeding.

| Role | Email |
|---|---|
| Platform owner (Super Admin) | `SUPER_ADMIN_EMAIL` in `.env` |
| Organization owner | `owner@veroclinics.test` |
| Branch manager | `branch@veroclinics.test` |
| Doctor | `doctor@veroclinics.test` |
| Nurse | `nurse@veroclinics.test` |
| Receptionist | `reception@veroclinics.test` |
| Cashier | `cashier@veroclinics.test` |
| Pharmacist | `pharmacy@veroclinics.test` |
| Lab / radiology technician | `lab@veroclinics.test` |
| Accountant | `accountant@veroclinics.test` |
| HR / payroll officer | `hr@veroclinics.test` |
| Auditor (read-only) | `auditor@veroclinics.test` |

Sign in as each one and watch the menu change. The platform owner can create a new clinic group
(**Organizations → New organization**) and switch its modules on or off.

## 3. Running the tests

Create a second, empty database once (the tests rebuild it every run and never touch `vero_clinic`):

```sql
CREATE DATABASE vero_clinic_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Then, in the project terminal:

```bash
php artisan test
```

All tests should pass.

## 4. Where things are

| You want to change… | Look here |
|---|---|
| Who sees which menu item, the 12 roles, the clinic feature switches | `config/clinic.php` |
| Screen text in English / Arabic | `lang/en/ui.php` and `lang/ar/ui.php` |
| Colours, fonts, spacing, any visual detail | `resources/css/vero/` |
| The page frame (sidebar, top bar) | `resources/js/Layouts/ShellLayout.vue`, `resources/js/Components/` |
| Sign-in and password reset | `resources/js/Pages/Auth/` |
| The standard chart of accounts | `app/Services/ChartOfAccounts.php` |

## 5. On the server

The site is https://vero-clinic.evoqas.com.

`gpush "message"` builds, commits, pushes and runs `deploy.sh` on the server. The server has no Node, so `public/build`, `public/sw.js`, `public/workbox-*.js` and `public/manifest.webmanifest` are kept in git. If a deploy fails after maintenance mode starts, the site stays down until the problem is fixed and `./deploy.sh` runs through.

- The domain is not in cPanel. Apache reads it from `/etc/apache2/conf.d/zz-vero-clinic.evoqas.com.conf`. Certbot renews the certificate and reloads Apache.
- New users get an invitation email and choose their own password (`AUTH_EMAIL_VERIFICATION_ENABLED=true`).
- Password reset and subscription reminder emails wait in the `jobs` table. The `vero-clinic` worker in `/etc/supervisor/laravel-worker.conf` sends them. Invitations and verification codes are sent at once.
- Cron runs `schedule:run` every minute. It sends the reminder before a subscription ends.
- Never run `db:seed` on the server.

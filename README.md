# Aayojan AI Ping

WhatsApp CRM built with Laravel, React, MySQL and the WhatsApp Cloud API.

## Requirements

- PHP 8.2+, Composer
- Node.js 22+, npm
- MySQL

## Local setup (PowerShell)

```powershell
composer install
npm ci
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
```

Start MySQL and create the database named by `DB_DATABASE` in `.env`. Set the connection details and `QUEUE_CONNECTION=database`, then run:

```powershell
php artisan key:generate # new installs only; preserve an existing APP_KEY
php artisan migrate
npm run build
php artisan app:make-admin owner@example.com --role=owner
```

Start each command in its own terminal:

```powershell
php artisan serve
php artisan queue:work database --queue=inbound,default --sleep=1 --tries=3 --timeout=60
php artisan reverb:start
php artisan schedule:work
```

Open <http://127.0.0.1:8000>. The queue worker is required for broadcasts and other background jobs. For frontend hot reload, use `npm run dev` instead of `npm run build`.

## Production (Render)

- Deploy using the repository `Dockerfile`. The container starts Apache, the database queue worker, Reverb and scheduled tasks.
- Set `APP_KEY`, database connection values, Meta credentials and required `MAIL_*` values in Render's environment settings. Never commit secrets.
- After deploying a release with migrations, run `php artisan migrate --force` in the Render Shell. Back up the database first.
- Keep the same `APP_KEY` across deployments. Do not run `php artisan key:generate` on an existing production app.

For local mail or environment changes, update `.env` and run `php artisan config:clear`.

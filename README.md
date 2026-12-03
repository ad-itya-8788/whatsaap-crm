
# Aayojan AI Ping

**WhatsApp Messenger for Business**

Aayojan AI Ping is a WhatsApp CRM designed for business communication, real-time messaging, contact management, broadcasts, AI-powered replies, automation, and team collaboration.

Developed by **Aayojan AI**.

## Technology Stack

- Laravel – Backend and REST APIs
- React.js – Frontend
- Inertia.js – Laravel and React integration
- MySQL – Database
- Laravel Reverb – Real-time WebSocket communication
- Vite – Frontend asset compilation
- Meta WhatsApp Cloud API – WhatsApp integration

## 1. Installation

Run the following commands from the project root:

```bash
composer install
npm ci
```

For a fresh installation, create the environment file if it does not already exist:

```powershell
Copy-Item .env.example .env
```

Configure your MySQL database and required credentials in `.env`.

## 2. Generate Application Key

```bash
php artisan key:generate
```

Laravel uses APP_KEY for application encryption and security.

Generate this key only for a new installation. Never regenerate an existing production key unnecessarily.

## 3. Laravel Reverb

Laravel Reverb provides real-time messages, notifications, conversation updates, and message delivery statuses using WebSockets.

Reverb is already integrated into this project.

If Reverb is not installed:

```bash
composer require laravel/reverb
php artisan reverb:install
```

Configure the following variables in `.env`:

```env
BROADCAST_CONNECTION=reverb

REVERB_APP_ID=
REVERB_APP_KEY=
REVERB_APP_SECRET=

REVERB_HOST=127.0.0.1
REVERB_PORT=8080
REVERB_SCHEME=http

REVERB_ALLOWED_ORIGINS=http://localhost:8000,http://127.0.0.1:8000,http://localhost:5173,http://127.0.0.1:5173
```

If Reverb credentials are missing, generate them using:

```bash
php -r "echo random_int(100000,999999), PHP_EOL;"
php -r "echo bin2hex(random_bytes(16)), PHP_EOL;"
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Use the outputs as REVERB_APP_ID, REVERB_APP_KEY, and REVERB_APP_SECRET respectively.

## 4. Database Setup

```bash
php artisan migrate
```

Configure the owner account:

```bash
php artisan app:make-admin owner@example.com --role=owner
```

Replace the example email with the actual owner email.

## 5. Build Frontend

```bash
npm run build
```

For frontend development with hot reload:

```bash
npm run dev
```

Inertia.js connects Laravel with React without requiring a separate frontend server for the production build.

## 6. Run Application

Open separate terminals.

### Terminal 1 – Laravel Server

```bash
php artisan serve
```

### Terminal 2 – Reverb WebSocket Server

```bash
php artisan reverb:start
```

### Terminal 3 – Queue Worker

```bash
php artisan queue:work
```

### Terminal 4 – Task Scheduler

```bash
php artisan schedule:work
```

Open the application:

http://127.0.0.1:8000

## 7. Update Existing Project

```bash
git pull --ff-only origin main
composer install
npm ci
php artisan migrate
php artisan optimize:clear
npm run build
```

Back up the database before applying new migrations. Restart running workers and Reverb after updating the code.

Preserve the existing .env file and APP_KEY.

## 8. Production Deployment

For an existing Render deployment with auto-deploy enabled:

```bash
git push origin main
```

For Docker deployment:

```bash
docker compose up -d --build
```

## Official Documentation

- [Laravel](https://laravel.com/docs)
- [Laravel Reverb](https://laravel.com/docs/reverb)
- [React](https://react.dev)
- [Inertia.js](https://inertiajs.com)
- [Meta WhatsApp Cloud API](https://developers.facebook.com/docs/whatsapp/cloud-api/)

---

**Designed & Developed by Aayojan AI**

https://www.aayojanai.com

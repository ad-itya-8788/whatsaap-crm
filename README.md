# Aayojan AI Ping

WhatsApp CRM jahan team conversations, contacts, broadcasts, templates aur team members manage kar sakte hain.

## Zaroori cheezein

- PHP 8.2 ya usse naya
- Composer
- Node.js aur npm
- MySQL (XAMPP users XAMPP se MySQL start kar sakte hain)
- Git

## 1. Project clone karo

PowerShell mein:

```powershell
git clone https://github.com/pranavladgeai-max/whtasapp-app-2.git
cd whtasapp-app-2
```

## 2. Packages install karo

Project folder ke andar:

```powershell
composer install
npm install
```

## 3. `.env` file banao

`.env` pehle se nahi hai tabhi ye command chalao:

```powershell
Copy-Item .env.example .env
```

`.env` mein local settings check karo:

```env
APP_ENV=local
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=your_database_name
DB_USERNAME=root
DB_PASSWORD=

QUEUE_CONNECTION=database
```

XAMPP/phpMyAdmin mein `DB_DATABASE` ke naam ka database banao. Agar MySQL ka username ya password alag hai to `.env` mein uske hisaab se badlo.

Nayi installation par application key banao:

```powershell
php artisan key:generate
```

Existing `.env` ya production `APP_KEY` ko dobara generate mat karo.

## 4. Database tables banao

Pehle XAMPP mein MySQL start karo, phir:

```powershell
php artisan migrate
```

Pehla owner account banane ke liye:

```powershell
php artisan app:make-admin owner@example.com --role=owner
```

Command password maangegi. Apna owner email aur secure password use karo.

## 5. Frontend build karo

```powershell
npm run build
```

Frontend files badalne par normal use ke liye dobara `npm run build` chalao. Development mein live reload chahiye to ek alag terminal mein:

```powershell
npm run dev
```

## 6. Local project chalao

Har command ko alag PowerShell terminal mein chalao. Terminal band mat karo.

**Terminal 1 — website:**

```powershell
php artisan serve
```

**Terminal 2 — emails aur background jobs (zaroori):**

```powershell
php artisan queue:work database --queue=default --sleep=1 --tries=3 --timeout=60
```

`php artisan serve` sirf website chalata hai; queue worker khud start nahi hota. Worker ke bina email jobs database mein pending rahengi.

**Terminal 3 — live updates ke liye Reverb:**

```powershell
php artisan reverb:start
```

**Terminal 4 — scheduled tasks ke liye:**

```powershell
php artisan schedule:work
```

Ab browser mein kholo: <http://127.0.0.1:8000>

## 7. Local email settings

Email bhejne ke liye `.env` mein apne email provider ki settings bharo. Gmail use kar rahe ho to normal Gmail password ke badle Google App Password use karo.

```env
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_TIMEOUT=15
MAIL_USERNAME=your-sender@gmail.com
MAIL_PASSWORD=your-google-app-password
MAIL_FROM_ADDRESS=your-sender@gmail.com
MAIL_FROM_NAME="Aayojan AI Ping"
```

`.env` badalne ke baad local cache clear karo aur queue worker restart karo:

```powershell
php artisan config:clear
```

## 8. Render par deploy

- Render service ko repository ke Dockerfile se deploy karo; production mein `php artisan serve` mat chalao.
- Code push karne ke baad Render deploy karega.
- Render Dashboard ke **Environment** section mein `APP_KEY`, database, WhatsApp/Meta aur `MAIL_*` values set karo. Passwords ya tokens GitHub par mat rakho.
- `.env.production.example` ko Render runtime config mat samjho. Docker image `.env*` files copy nahi karti; actual values Render Environment se aati hain.
- Docker entrypoint production mein website ke saath queue worker bhi start karta hai.
- Nayi database migrations ke liye Render Shell mein zaroorat ke mutabik ye chalao:

```bash
php artisan migrate --force
```

## 9. Existing project update

Apne deploy branch par:

```powershell
git pull --ff-only origin main
composer install
npm install
php artisan migrate
php artisan optimize:clear
npm run build
```

Existing `.env` aur `APP_KEY` ko preserve karo. Migration se pehle production database ka backup lo.

## 10. WhatsApp account disconnect

CRM se disconnect karne par workspace ki WhatsApp configuration aur saved credentials delete hote hain; Meta par number deregister nahi hota. Existing contacts, messages aur reports waise hi rehte hain, aur disconnect ke waqt chal rahe broadcasts pause ho jaate hain. Number ko doosre workspace mein tabhi connect kiya ja sakta hai jab pehle workspace se disconnect ho. Is lifecycle ke liye nayi WhatsApp migration nahi chahiye; account ke Phone Number ID par global unique constraint pehle se maujood hai.

Settings ke status reads local saved state dikhate hain. Meta se live connection check karne ke liye **Verify registration** use karo.

## Tests

Frontend tests:

```powershell
npm test
```

# Deploying PCB Management System on Render (Docker)

This application runs on **PHP 8.4 + Apache + PostgreSQL** inside Docker on Render.

## 1. Prerequisites
- Git repository containing this project (including `Dockerfile`, `docker/entrypoint.sh`, and `.dockerignore`).
- A **Render PostgreSQL** database instance.
- A **Render Persistent Disk** attached to the Web Service for private QC/manufacturing documents (never stored inside `/var/www/html`).

## 2. Create Render Web Service
1. Go to **Render Dashboard → New → Web Service**.
2. Connect your repository.
3. Choose **Runtime: Docker** (uses root `Dockerfile`).
4. Attach a **Persistent Disk**:
   - **Mount Path:** `/var/data`
   - **Size:** e.g. `1 GB` (increase based on QC document volume)

## 3. Required Environment Variables
Set these under **Environment** in your Render Web Service:

| Variable | Example / Value | Notes |
|---|---|---|
| `DATABASE_URL` | *(Copy **Internal Database URL** from Render PostgreSQL)* | Preferred. Supports `sslmode=require`. |
| `DB_SSLMODE` | `require` | Recommended for managed PostgreSQL on Render. |
| `APP_BASE` | *(leave empty string `""`)* | Serves app at root URL `https://<your-app>.onrender.com/`. |
| `APP_TIMEZONE` | `Asia/Kolkata` | Matches default PostgreSQL session timezone. |
| `PRIVATE_STORAGE_PATH` | `/var/data/pcb_management_private` | Must be on the persistent disk and **outside** `/var/www/html`. |

Alternatively, instead of `DATABASE_URL`, you can provide:
- `DB_HOST`
- `DB_PORT` (default `5432`)
- `DB_NAME`
- `DB_USER`
- `DB_PASSWORD`
- `DB_SSLMODE` (`require`)

## 4. Local XAMPP Setup (No Hardcoded Credentials)
Because credentials were removed from `config/database.php`, create an untracked `.env` file in `c:\xampp\htdocs\pcb_management\.env` for local XAMPP:

```env
DB_HOST=localhost
DB_PORT=5432
DB_NAME=pcb_management
DB_USER=postgres
DB_PASSWORD=your_local_password
DB_SSLMODE=disable
APP_BASE=/pcb_management
```

`.env` is excluded by `.dockerignore` and must **never** be committed to Git.

## 5. Database Restore / Migration on Render
Do **not** run destructive resets. Restore your verified dump into the Render PostgreSQL instance using `pg_restore` (with the **External Database URL**):

```bash
pg_restore --no-owner --no-privileges -d "$EXTERNAL_DATABASE_URL" pcb_management_before_022_cleanup.dump
```

Then copy your existing local private documents folder (`C:\xampp\pcb_management_private\*`) onto `/var/data/pcb_management_private/` (if needed) so existing document download/view links continue working.

## 6. Post-Deploy Checks
1. Open `https://<your-app>.onrender.com/login.php` and verify HTTPS login works.
2. Confirm `config/database.php` connects cleanly (no `Database connection failed.`).
3. Verify QC document Upload & View saves inside `/var/data/pcb_management_private`.
4. Confirm existing stock balances, BOMs, production orders, dispatch records, and Traceability Search load accurately.

# AssetFlow Backend

Laravel 12 REST API for the AssetFlow graduation project. This guide sets up a fresh local backend for React integration with Sprint 1–3 demo data.

## Requirements

- PHP 8.2 or newer, Composer, and the PHP `pdo_sqlite` extension for the SQLite setup below. MySQL is also supported if configured separately.
- A fresh, local development database. Keep existing databases and their `.env` files separate.

## Fresh local setup

```powershell
git clone <repository-url>
cd Backend
composer install
Copy-Item .env.example .env
New-Item database/database.sqlite -ItemType File
php artisan key:generate
php artisan migrate --seed
php artisan serve --host=localhost --port=8000
```

Replace `<repository-url>` with the team's repository URL. If your cloned directory has another name, enter that directory instead of `Backend`. Run `New-Item` only when `database/database.sqlite` does not already exist. `.env.example` uses `DB_CONNECTION=sqlite`; check that `.env` points to this fresh file before running migrations or seeders. `php artisan key:generate` fills `APP_KEY` in the local `.env`. No Gemini key is needed for demo data. For an existing local database, use `php artisan migrate` and `php artisan db:seed` only after checking its connection and data; do not reset it.

The API base URL is `http://localhost:8000`. Protected entity routes start with `/api`; login and logout are `/login` and `/logout`.

## Demo accounts — LOCAL DEVELOPMENT ONLY

| Email | Role | Initial password |
| --- | --- | --- |
| `test@example.com` | `maintenance_manager` | `password` |
| `reporter@example.com` | `reporter` | `password` |
| `technician@example.com` | `technician` | `password` |

The seeders run only in `local` or `testing`. They create one demo organization, one site, two assets, two services, three asset–service links, and two sample issues. Running them again reuses demo records and does not reset existing passwords or issue severity. A conflicting existing demo email, asset code, or service criticality stops seeding instead of overwriting data. These accounts are for local use only; do not deploy them to a shared or production environment.

The generator issue has manual severity `high`. Its `critical` service makes impact `high` and priority `high`. The pump issue has manual severity `medium`. Its `normal` service makes impact `low` and priority `low`. View these values with `GET /api/issues/{issue}` after login as the manager or the issue reporter. No external AI request is made by the seeders.

## React and Sanctum

The intended React origin is `http://localhost:5173`. Use `localhost` for both apps. The supplied CORS and Sanctum settings allow credentialed requests from that origin to `http://localhost:8000`.

1. Request `GET /sanctum/csrf-cookie` with `credentials: 'include'`.
2. Send `POST /login` with JSON `email` and `password`, session cookies, and the decoded `XSRF-TOKEN` cookie in `X-XSRF-TOKEN`.
3. Use `credentials: 'include'` for `GET /api/me` and other API requests. For POST, PATCH, and DELETE, send the CSRF header as well.
4. Send `POST /logout` with the same cookies and CSRF header.

Send `Accept: application/json` and `Content-Type: application/json` for JSON bodies. This API uses Sanctum session cookies, not JWT or Bearer tokens. Browsers handle cookies when credentials are included; plain `fetch` does not add `X-XSRF-TOKEN` automatically. The Postman Collection is [docs/AssetFlow_Sprint1.postman_collection.json](docs/AssetFlow_Sprint1.postman_collection.json); see [docs/POSTMAN_SETUP.md](docs/POSTMAN_SETUP.md) for setup and scenarios.

## Common responses

| Status | Check |
| --- | --- |
| `401` | Missing or expired session: obtain the CSRF cookie and log in again. |
| `403` | The account is inactive or its role cannot perform the action. |
| `419` | Missing or stale CSRF cookie/header, or mixed `localhost` and `127.0.0.1`. |
| `422` | Invalid request fields or login credentials; inspect the JSON `errors` object. |

# ERIS

The Examination-Related Information System of the Civil Service Commission
Regional Office VIII, rebuilt on Laravel + Vue + Inertia + Tailwind + MySQL.
It replaces the legacy PHP app at `../eris/eris` (reference only). It is a
separate app under the IMIS hub: staff sign in only through IMIS, and IMIS
grants their ERIS role. See [`docs/migration-plan.md`](docs/migration-plan.md)
for what is being ported and in what order.

## Stack

Laravel 13, PHP 8.3+, Inertia 3 + Vue 3 (JavaScript, no TypeScript),
Tailwind v4, MySQL, PHPUnit.

## Local setup

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm run build
php artisan serve --port=8040
```

Then fill in `.env`:

| Variable | What it is |
| --- | --- |
| `IMIS_SSO_URL` | IMIS `POST /api/v1/sso/validate`, e.g. `http://localhost:8000/api/v1/sso/validate` |
| `IMIS_PORTAL_URL` | IMIS home, linked from the sign-in page |
| `LEGACY_DB_*` | The legacy ERIS database (import commands only) |

In IMIS: add ERIS's `host:port` to `SSO_HUB_HOSTS`, register ERIS as an
application pointing at `http://localhost:8040/sso`, and give it the roles
in `App\Enums\UserRole` (`admin`, `user`, matching the roles IMIS already holds for ERIS; the `application_roles.code`
values).

## Conventions

- Staff accounts are stubs linked by `imis_user_id` and rewritten from IMIS
  at every sign-in. There are no passwords and no sign-in form.
- Every staff action goes in `audit_logs` (`AuditLog::record()`).
- Brand tokens live in `resources/css/app.css` under `@theme`, matching IMIS.
- Tests: `php artisan test --compact`.
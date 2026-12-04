# members_api

Global API for "members" system.

# Documentation

- [Version 3](/index/versions/3/README.md) (LATEST)
- [OpenAPI specification](/index/versions/3/openapi.yaml) for version 3

# URL Structure

The URL structure for accessing the API follows the pattern:

```
https://members.eob.cz/api/<version>/<club>/<endpoint>
```

**Example:** https://members.eob.cz/api/3/spe/

---

**`GET /api/3/clubs`**

**Output:**

```json
[
  {
    "clubname": "spe",
    "is_release": true,
    "fullname": "KOB Sokol Pezinok",
    "shortcut": "SPE",
    "baseadr": "https://prihlasky.sokolpezinok.sk/",
    "mainwww": "https://www.sokolpezinok.sk/",
    "emailadr": "admin@sokolpezinok.sk"
  }
]
```

# Crash Reporter

Any error is caught by [ApiCrashReporter](core/exceptions.php). By default, ApiCrashReporter renders HTML.

**Example:** https://members.eob.cz/api/3/spe/this-triggers-not-found-error

**JSON Output:**

```json
{
  "code": 404,
  "message": "Route not found: \"\/api\/3\/spe\/this-triggers-not-found-error\/\""
}
```

# Log Viewer

**`/api/logging`**

# Members dynamic clubs

Implemented, haven't been tested properly.

# Timezone

Race dates and entry deadlines are stored as unix timestamps of the club's local midnight. Each request applies the club's `$g_timezone` from `cfg/_cfg.php` (same setting as the members web app), falling back to `Europe/Prague` when it is missing or invalid. Dates are never interpreted in the server's PHP or MySQL default timezone; race days are compared by calendar day in the club timezone.

```sh
php tests/timezone.php
```

# Local environment and end-to-end tests

`docker-compose.e2e.yml` runs the API (PHP 8.2 + Apache, server timezone UTC) with a MariaDB seeded from the members autotest dump (timezone Europe/Prague). It needs a checkout of [OMembers/members](https://github.com/OMembers/members) for the dump and the cfg enums, by default in `../members`:

```sh
MEMBERS_DIR=../members docker compose -f docker-compose.e2e.yml up -d --build --wait
docker compose -f docker-compose.e2e.yml exec api php tests/e2e/run.php
docker compose -f docker-compose.e2e.yml exec api php tests/e2e/cron-blocks.php   # cron reminder / push texts
docker compose -f docker-compose.e2e.yml down -v   # -v drops the database
```

- API: `http://localhost:10200/api/debug/3/<club>/...` (port via `E2E_API_PORT`).
- Clubs: `e2e` uses the current members schema (exact deadlines); `e2elegacy` has race tables without `transport_do` / `ubytovani_do` (older members, legacy deadlines). Both share users and accounts.
- Logins: the members autotest accounts (e.g. `test_a` / `54321`). The e2e suite creates its own users (`e2e_member`, `e2e_chief`, `e2e_ovecka`, `e2e_regs`, password `e2e-pass`) and races (ids 9101-9199), so it can be re-run.
- Tokens are per club: log in to the club you call.
- The database uses a non-strict `sql_mode`, because `system/login` inserts into `tokens` without `app_last_opened`.
- `MEMBERS_API_CLUBS` (comma-separated) and `MEMBERS_API_CLUBS_PATH` override `Manifest::$available_clubs` / `$path_to_clubs`; production sets neither.
- `docker/e2e/secrets.php` is the local `.secrets/secrets.php` (also an example for production).

Plain PHP unit tests need no environment: `php tests/timezone.php`, `php tests/race-deadlines.php`.

# License

This project is licensed under `Boost Software License 1.0`.

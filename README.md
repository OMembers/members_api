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

# License

This project is licensed under `Boost Software License 1.0`.

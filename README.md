# Bunkr22 POS

Point-of-sale and back-office system for the Bunkr22 cloud kitchen: orders and
KOT printing, menu/deals/recipes, inventory and production, purchases and
suppliers, expenses and waste, Foodpanda settlements, cash/bank money flow,
customer credit, owner accounts, P&L and sales analytics.

The whole app is one file, `public/index.php`: a small PHP JSON API plus a
vanilla-JavaScript single-page app.

## How data is stored

All live data is a single JSON document in the `app_state` table
(`state_key = 'main'`). The browser loads it with `?action=state` and writes
the complete document back with `?action=save_state` after every change.

The other tables in `db/schema.sql` are read only once, to seed `app_state`
when it is empty. The app never reads or writes them after that.

## Project layout

```
public/index.php     the application
db/schema.sql        empty database schema (reconstructed from the code)
Dockerfile           PHP 8.5 + Apache image used by Railway
docker/php.ini       PHP settings for the container
docker-compose.yml   local test environment (app + MySQL)
.env.example         the environment variables the app reads
```

## Configuration

| Variable | Purpose | Default |
|---|---|---|
| `MYSQLHOST` / `DB_HOST` | Database host | `127.0.0.1` |
| `MYSQLPORT` / `DB_PORT` | Database port | `3306` |
| `MYSQLUSER` / `DB_USER` | Database user | `root` |
| `MYSQLPASSWORD` / `DB_PASS` | Database password | *(empty)* |
| `MYSQLDATABASE` / `DB_NAME` | Database name | `bunkr22_pos` |
| `BASIC_AUTH_USER` + `BASIC_AUTH_PASSWORD` | Temporary login prompt; active only when both are set | *(off)* |

`DB_*` names take priority over Railway's `MYSQL*` names. With nothing set the
app behaves exactly like the original XAMPP install.

## Run locally

Requires Docker.

```bash
docker compose up --build        # http://localhost:8080
docker compose down -v           # stop and delete the local test database
```

The app also still runs unchanged from XAMPP: copy `public/index.php` into
`htdocs`.

## Deploy to Railway

1. **New Project → Deploy from GitHub repo** → pick this repo. Railway builds
   the `Dockerfile`.
2. In the same project: **+ New → Database → MySQL**.
3. App service → **Variables** → add:
   ```
   MYSQLHOST=${{MySQL.MYSQLHOST}}
   MYSQLPORT=${{MySQL.MYSQLPORT}}
   MYSQLUSER=${{MySQL.MYSQLUSER}}
   MYSQLPASSWORD=${{MySQL.MYSQLPASSWORD}}
   MYSQLDATABASE=${{MySQL.MYSQLDATABASE}}
   BASIC_AUTH_USER=<choose>
   BASIC_AUTH_PASSWORD=<long random password>
   ```
4. Tables are created automatically from `db/schema.sql` the first time the
   app connects to an empty database. Existing tables are never touched.
5. App service → **Settings → Networking → Generate Domain**.
6. Open the domain, enter the basic-auth login, and confirm the app loads
   and an order can be saved.

Every push to `main` redeploys automatically.

## TODO: data migration (live restaurant data → Railway)

The live database is on the restaurant computer (XAMPP, MariaDB 10.11).

1. On the restaurant computer, export:
   - In the app: **Settings → Export Backup** (JSON).
   - Database dump:
     `C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction bunkr22_pos > bunkr22_pos.sql`
2. MariaDB 10.11.8+ adds a first line (`/*M!999999\- enable the sandbox mode */`)
   that the MySQL client rejects. Delete that line before importing.
3. Do a rehearsal import into Railway, check order counts and totals, then
   wipe it.
4. Real cutover in the daytime, before the 17:00 business-day start: fresh
   backup and dump → import → compare `SHA2(state_json, 256)` of the `app_state`
   row on both sides → point the restaurant browser at the Railway URL →
   stop the local MySQL so nothing writes to the old copy.

Never commit dumps or backups. `.gitignore` blocks `*.sql` (except the schema)
and `cloud-kitchen-backup-*.json`.

## Roadmap

- Replace the basic-auth gate with Clerk sign-in, and verify the session on
  every API request.
- Stop two devices from overwriting each other's saves (version check on
  `app_state`).
- Known bugs found in review, not yet fixed:
  - Duplicate JS function definitions. The later copy wins, so the deal
    beverage-choice editor is unreachable.
  - Editing a purchase resets its "amount paid" and payment account.
  - Cancelled owner/PR orders still count toward owner balances.
  - Deleting or cancelling a credit order leaves its credit balance open.
  - Dashboard "This Month" and P&L "Yesterday" use UTC dates (off by a day
    in Pakistan time).
  - Dashboard and Money Flow use the 17:00 business day, while P&L and
    Analytics use calendar dates. The three profit figures are each
    calculated differently.

# Bunkr22 POS

Point-of-sale and back-office system for the Bunkr22 cloud kitchen: orders and
KOT printing, menu/deals/recipes, inventory and production, purchases and
suppliers, expenses and waste, Foodpanda settlements, cash/bank money flow,
customer credit, owner accounts, customer CRM, P&L and sales analytics.

Profit is calculated the same way on the Dashboard, P&L, Sales Analytics and
printed/CSV reports, using the restaurant business day (starts 17:00):
net sales (items − discounts) − food cost − platform commission − operating
expenses − waste − food-prepared cancellation losses. An order can be
cancelled as "Not Prepared" (ingredients restocked) or "Food Prepared" (no
restock; its food cost is recorded as a loss).
A Desktop / Mobile / Auto layout switch (saved per device, under Options)
picks the layout. On phones the app uses a mobile layout: a top bar, a bottom
tab bar (Home, New Order, Orders, Inventory, More), a slide-in menu with every
section, tables shown as cards, and a POS that switches between the menu and
the order with a running cart bar. Auto picks it for screens up to 760px wide
and for phones held sideways. The desktop layout is unchanged.

### Customer CRM matching

Customers are built from orders automatically (owner and PR orders excluded):

- An order the cashier linked by picking a customer at the POS keeps that link.
- An order with a phone number matches only the customer with that phone.
- An order without a phone matches only a name-only customer with that name.

Name-only and phone customers are never merged automatically, so different
people who share a name stay separate. The POS suggestions show
"Name · phone" so the cashier can pick the right one.

The whole app is one file, `public/index.php`: a small PHP JSON API plus a
vanilla-JavaScript single-page app.

## How data is stored

All live data is a single JSON document in the `app_state` table
(`state_key = 'main'`). The browser loads it with `?action=state` and writes
the complete document back with `?action=save_state` after every change.

The other tables in `db/schema.sql` are read only once, to seed `app_state`
when it is empty. The app never reads or writes them after that.

Writes (`save_state`, `reset_state`) must be a POST with
`Content-Type: application/json` from the app's own page; anything else gets
`403`. This stops another website from wiping or overwriting the data through
a logged-in browser. Saves run one at a time, in order, and the page flushes any
unsaved change before it reloads data from MySQL.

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

## Data migration (laptop → Railway)

All live data is the single `app_state` document, so the app's own
**Export Full Backup** / **Import Backup** buttons move everything: orders,
inventory, purchases, expenses, credits, settlements, settings and the order
counter. No command-line tools needed. (Rehearsed from MariaDB 10.11 to MySQL 9:
every count and total matched, and numbering continued.)

Do it in the daytime, before the 17:00 business-day start, with no orders
being taken.

1. **Laptop:** refresh the app → **Settings → Export Full Backup (JSON)**.
2. **Laptop, extra safety copy:** phpMyAdmin → `bunkr22_pos` → **Export → Go**.
   Keep both files somewhere safe, never in this repo.
3. **Laptop:** run the check snippet below in the browser console (F12) and
   screenshot the table.
4. **Railway:** **Settings → Import Backup** → pick the JSON file. Wait 5–10
   seconds after the "Backup imported successfully" message (the save runs
   in the background), then reload the page.
5. **Railway:** run the same snippet. Every row must match step 3.
6. **Cutover:** XAMPP Control Panel → stop Apache and MySQL on the laptop.
   Use only the Railway URL from now on.

**Rollback:** exporting never changes the laptop's data. Until real orders are
entered on Railway, restarting XAMPP on the laptop puts you back exactly
where you were.

Check snippet (paste into the browser console on each side):

```js
(async()=>{const s=(await (await fetch(location.pathname+'?action=state',{cache:'no-store'})).json()).state,n=a=>(a||[]).length,t=(a,k)=>(a||[]).reduce((x,o)=>x+(Number(o[k])||0),0).toFixed(2);console.table({'Orders':n(s.orders),'Order totals':t(s.orders,'total'),'Purchases':n(s.purchases),'Purchase totals':t(s.purchases,'total'),'Expenses':n(s.expenses),'Expense totals':t(s.expenses,'amount'),'Menu items':n(s.menu),'Deals':n(s.deals),'Ingredients':n(s.ingredients),'Stock on hand':t(s.ingredients,'currentStock'),'Credit accounts':n(s.credits),'Settlements':n(s.platformSettlements),'Next order #':s.settings.orderCounter})})()
```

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
  - Cancelling or deleting an order paid by Credit does not adjust that customer's credit balance.

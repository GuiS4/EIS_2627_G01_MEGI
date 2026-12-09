# Entreprise-Information-System (CourierFlow)

Courier Management System (Sprint 1 Frontend Prototype) developed for the Enterprise Information Systems course (FEUP — Group 01).

## Project Structure

```text
├── assets/                                  # Static assets, icons and images
├── css/                                     # Stylesheets
│   ├── adminstyle.css                       # Staff & Admin governance and analytics styling
│   ├── client.css                           # Client portal styling
│   ├── courier.css                          # Courier workspace & shared dashboard layout
│   ├── login.css                            # Login page styling
│   ├── register.css                         # Registration page styling
│   ├── style.css                            # Global layout and base styling
│   ├── teams.css                            # Teams page styling
│   └── vehicles.css                         # Fleet & vehicles page styling
├── js/                                      # Client-side scripts
│   ├── main.js                              # Shared utilities, CFApi (PHP REST API helper), public stats, PHP session auth
│   ├── client.js                            # Client portal: products, order + live price, payment, tracking, RTO fee, e-POD (API)
│   ├── courier.js                           # Courier: 60 s proposals, route pooling + vehicle check, stops, re-weighing, e-POD, history (API)
│   ├── vehicles.js                          # Shared fleet pool & vehicle registration (API)
│   ├── staff.js                             # Staff panel: courier & vehicle approvals, certificate alerts (API)
│   └── admin.js                             # Admin: KPIs, analytics, pricing, staff approvals, personal info (API)
├── ER diagram (first draft).drawio.png      # Entity-Relationship (ER) diagram
├── index.html                               # Public landing page
├── login.html                               # User login
├── register.html                            # User registration (Client and Courier)
├── client.html                              # Client workspace
├── courier.html                             # Courier workspace
├── vehicles.html                            # Fleet & Vehicles workspace (Courier)
├── staff.html                               # Staff workspace
├── admin.html                               # Admin workspace
└── teams.html                               # Project Team (Group 01) page
```

## Demo Credentials

| Role | Email | Password |
| :--- | :--- | :--- |
| **Client** | `client@client.demo` | `Client123!` |
| **Courier** | `courier@courier.demo` | `Courier123!` |
| **Staff** | `staff@staff.demo` | `Staff123!` |
| **Admin** | `admin@admin.demo` | `Admin123!` |

## Running the Application

All workspace pages (`login`, `register`, `client`, `courier`, `vehicles`, `staff`, `admin`) read and write their data through the PHP REST API (`api/`) backed by MySQL. On macOS with XAMPP: start MySQL in XAMPP, then run `./start-local.sh`, or run `php -S localhost:8000 tests/dev_server.php` with Homebrew/MAMP MySQL and log in at `http://localhost:8000/login.html`.

## Logistics Engine (Sprint 2 backend)

PHP 8 REST API in `api/` that implements pricing (spec §5), WP2 route pooling, WP3 dispatch queue, WP4 re-weighting / Return to Origin, and logistics statistics. Architecture is 3-tier: **Controllers** (`api/src/Controllers`, REST routing) → **Services** (`api/src/Services`, business rules = BLL) → **Repositories** (`api/src/Repositories`, PDO prepared statements = DAL).

### Setup
1. Import `database/schema.sql`, then `database/seed_logistics.sql` (sample couriers, vehicles and orders) in phpMyAdmin.
   Existing database from before the logistics engine? Run `database/migrations/002_logistics_engine.sql` instead of re-creating it.
   Existing database from before the merged client/courier/admin pages? Also run `database/migrations/003_user_department.sql`.
2. XAMPP/Apache: open `http://localhost/<project-folder>/courier.html` (`api/.htaccess` routes `/api/...` to `api/index.php`).
   Without Apache: `php -S localhost:8000 tests/dev_server.php` from the project root. It also has a **dev-only** login shortcut: `http://localhost:8000/__dev/login?email=courier@courier.demo`.
3. The API reads the logged-in user from `$_SESSION['user_id']` (set by the login module) — see `api/src/Http/Auth.php`.

Optional environment variables: `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `CF_OSRM_URL` (`off` = straight-line distances), `CF_PROPOSAL_SECONDS` (default 60), `CF_DEMO_PAYMENTS` (`1` re-enables the old demo payment stand-in; by default it only runs in the CLI tests).

### Endpoints
| Method & path | Who | What |
| :--- | :--- | :--- |
| `GET /api/pricing` · `POST /api/pricing/quote` | anyone | Current rates · price breakdown for a shipment |
| `PUT /api/admin/pricing` | admin | Change base fee, rate per km, rate per kg |
| `POST /api/auth/register` · `/login` · `/logout` · `GET /api/auth/session` | anyone | Password-hashed registration, PHP session login/logout, session status |
| `GET /api/vehicle-types` · `GET/POST /api/vehicles` · `GET/PUT/DELETE /api/vehicles/{id}` · `POST .../{id}/approve` · `/reject` | courier · staff/admin | Shared fleet CRUD, certificate updates, staff/admin approval |
| `GET/POST /api/users` · `GET/PUT/DELETE /api/users/{id}` · `POST .../{id}/approve` · `/reject` | staff · admin | Role-scoped user CRUD, role management, courier/staff approvals |
| `POST /api/orders` · `GET /api/orders` · `GET/PUT/DELETE /api/orders/{id}` · `GET /api/staff/orders` | client · staff/admin | Create, list, track, edit/delete unpaid pending orders, staff overview |
| `POST /api/orders/{id}/pay` | client | **WP1**: starts a MockGateway payment, returns the checkout `payment_url` |
| `POST /api/payments/confirm` | client | **WP1**: back from MockGateway (`payment_intent`): verifies the result with MockGateway, then marks paid and dispatches |
| `GET /api/orders/{id}/payments` | client | All payment attempts of an order |
| `GET /api/courier/proposals` | courier | Proposals with seconds left (also expires old ones and re-dispatches) |
| `POST /api/proposals/{id}/accept` · `/decline` | courier | Answer within 60 s; decline goes to the next nearest courier |
| `GET /api/courier/pool` · `POST /api/routes/preview` | courier | Accepted orders + vehicles · live capacity check |
| `POST /api/routes` · `GET /api/routes` · `GET /api/routes/{id}` | courier | Create pooled route (capacity validated) · list · stops + map geometry |
| `POST /api/routes/{id}/start` · `/cancel` · `/stops/{stop}/complete` | courier | Run the route; drop-off = order Completed + e-POD + new courier position |
| `POST /api/orders/{id}/reweigh` | courier | Submit measured weight; heavier → RTO Hold |
| `POST /api/orders/{id}/rto/pay` | client | **WP1 + WP4**: pay the RTO fee through MockGateway (`resolution`: `deliver` or `return`) |
| `GET /api/stats/public` · `GET /api/stats/logistics` | anyone · staff/admin | Public numbers · logistics KPIs |
| `GET /api/me` · `PUT /api/me` | any logged-in user | Own profile (page header, admin "Personal information") |
| `GET /api/products` · `POST /api/products` · `DELETE /api/products/{id}` | client | Product catalogue; `POST /api/orders` and the quote accept `product_ids` (weight and volume are summed) |
| `GET /api/courier/orders` | courier | Every order the courier accepted, with products, vehicle, timeline and e-POD (delivery history) |
| `GET /api/admin/overview` | admin | Users by role/approval, fleet, order value, all orders with courier and vehicle |
| `GET/POST /api/admin/staff` · `PUT/DELETE /api/admin/staff/{id}` · `POST .../{id}/approve` · `/reject` | admin | Staff directory and approvals |

### Payments — WP1 (MockGateway)

The client pays on a MockGateway checkout page (our gateway uses MockGateway's *Stripe* template). Code: `api/src/Payments/MockGatewayClient.php` (API calls), `api/src/Services/PaymentService.php` (rules), `api/src/Controllers/PaymentController.php` (endpoints), `js/client.js` (buttons + return handling).

1. **Pay** on `client.html` → `POST /api/orders/{id}/pay` creates a `Pending` payment and calls MockGateway `init` (amount in cents, like Stripe).
2. The client is redirected to the MockGateway checkout page and picks an outcome (succeeded, canceled, …).
3. MockGateway sends the client back to `client.html?payment_intent=…`. `POST /api/payments/confirm` asks MockGateway `verify` for the **real** status — the `redirect_status` in the URL is never trusted for a success.
4. Success → order `Paid` and offered to the nearest courier (`DispatchService::dispatchOrder`). For an RTO fee → `ReweighService::settle()` releases or returns the parcel.

**Setup:** nothing to do — the team's MockGateway sandbox (test key, no real money) is built into `api/src/Config.php`. To use another gateway or other DB settings, copy `api/config.example.php` to `api/config.local.php` (ignored by git). No internet during the demo? Set `'payment_mode' => 'simulation'` there: `payment-simulator.html` then replaces the MockGateway page.

### Tests
```bash
php tests/auth_integration.php        # registration, password hashing, login, session & logout on local MySQL
php tests/core_api_integration.php    # vehicles CRUD, users/roles CRUD, unpaid order update/delete on local MySQL
php tests/logistics_unit.php          # pricing (spec example = €9.70), capacity, stop order — no DB needed
php tests/logistics_integration.php   # full flow on local MySQL, rolled back at the end
php tests/payment_integration.php     # WP1 payments + RTO fee (simulated gateway), rolled back at the end
```

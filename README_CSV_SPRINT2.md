# CourierFlow — Sprint 2, section 6: CSV import/export

This patch **adds** CLI-only imports for `users`, `staff`, `vehicles` and `orders`, and extends the existing `scripts/export_csv.php` with those four categories. Original `import_vehicle_types.php` is unchanged. Existing `vehicle_types` / `pricing_settings` exports are preserved.

## Install

From the project's root on branch `feature/csv-import-export`, copy files from this archive preserving paths. Do not copy any `api` or `database/schema.sql` replacement: this patch does **not** change the database schema or other team members' code. Review `git diff` before commit.

## Test (Windows PowerShell)

```powershell
& "C:\xampp\php\php.exe" .\tests\csv_validation.php
& "C:\xampp\php\php.exe" .\scripts\import_csv.php users .\database\samples\users.csv
```

The first command validates local CSV syntax and types without database writes. The second runs a **transactional dry-run** that inserts temporarily and rolls back (requires XAMPP MySQL). If the example emails already exist, use fresh demo identifiers or a clean test database; duplicate records are rejected intentionally.

**Back up MySQL** before applying any CSV imports. For repeatable tests, set `DB_NAME=courierflow_test` via an environment variable or use `api/config.local.php` per the project's current configuration. Never run these examples with real customer data.

## Import demonstration (one time only, preferably on a separate test DB)

```powershell
& "C:\xampp\php\php.exe" .\scripts\import_csv.php users .\database\samples\users.csv --apply
& "C:\xampp\php\php.exe" .\scripts\import_csv.php staff .\database\samples\staff.csv --apply
& "C:\xampp\php\php.exe" .\scripts\import_csv.php vehicles .\database\samples\vehicles.csv --apply
& "C:\xampp\php\php.exe" .\scripts\import_csv.php orders .\database\samples\orders.csv --apply
```

Omit `--apply` for the default **dry-run**. All rows are checked inside one database transaction; errors roll back the entire import. Records with duplicate unique keys are rejected instead of silently overwritten. Import users before vehicles and orders (these resolve email references), and ensure `vehicle_types` and `pricing_settings` are seeded first.

Users import columns: `name,username,email,password,role,department,phone,nif` (only client/courier; no admin self-seeding). Staff import columns: `name,username,email,password,department,phone,nif`. Passwords are *plaintext only in the import CSV*, hashed with `password_hash` immediately before database insert. **Delete temporary CSV files containing passwords after use. Never commit production password CSVs.** The example passwords are for disposable test accounts only. Imported couriers/staff/vehicles are `Pending` (approval handled by the normal workflows); clients are `Approved`.

Vehicles import columns: `courier_email,vehicle_type,model,license_plate,insurance_expiry_date,inspection_expiry_date,insurance_document_name,inspection_document_name`. Vehicle document fields are names/metadata, **not uploaded documents**. Couriers and vehicle types must already exist.

Orders import columns: `client_email,origin_address,destination_address,origin_lat,origin_lng,destination_lat,destination_lng,distance_km,declared_weight_kg,volume_m3`. A new order's price is calculated from `pricing_settings`, and it is always inserted as `Unpaid` / `Pending`. Payment must be completed normally via MockGateway. No fake paid orders are created by the CSV importer. Client must exist.

## Export (CLI)

```powershell
& "C:\xampp\php\php.exe" .\scripts\export_csv.php users .\users_export.csv
& "C:\xampp\php\php.exe" .\scripts\export_csv.php staff .\staff_export.csv
& "C:\xampp\php\php.exe" .\scripts\export_csv.php vehicles .\vehicles_export.csv
& "C:\xampp\php\php.exe" .\scripts\export_csv.php orders .\orders_export.csv
```

Exports never overwrite files and never include password hashes. Export fields show current status and pricing for reporting. **Exports are not intended to be directly reimported**: users/staff require a *new password* and export excludes passwords; vehicle export contains approval status; orders export contains paid/status/price which must *not* be trusted during import. All text is escaped for common spreadsheet formula injection. CSVs can contain personal data; store securely and avoid committing exports.

## Limitations

- CLI only. This fulfills basic backoffice CSV operations but **does not add an Admin UI** for CSV uploads/downloads. If the instructor expects UI buttons, that is additional work.
- Designed for **initial data seeding**, not a lossless backup/restore or synchronization system. Orders do not import historical payment/route state. Existing user/vehicle/order records are not updated.
- Does not insert Admin accounts; avoid granting elevated roles through an unattended import.
- `csv_validation.php` checks parser/validation only. Full DB validation requires the local XAMPP instance, and live frontend end-to-end testing remains separate.

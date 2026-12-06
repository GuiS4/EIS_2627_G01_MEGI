-- CourierFlow: run ONCE on a database created before this change (fresh installs get it from schema.sql).
-- Adds the staff/admin department used by the Admin "Personal information" and "Staff approvals" sections.
USE courierflow;
ALTER TABLE users ADD COLUMN department VARCHAR(80) NULL AFTER nif;

-- Run this on a database created with an older schema.sql (before the logistics engine).
-- New installs get these columns directly from schema.sql.
USE courierflow;

ALTER TABLE orders
 ADD COLUMN courier_id BIGINT UNSIGNED NULL AFTER client_id,
 ADD CONSTRAINT fk_orders_courier FOREIGN KEY (courier_id) REFERENCES users(id),
 ADD INDEX idx_order_courier (courier_id,status);

ALTER TABLE reweighting_incidents
 ADD COLUMN weight_adjustment DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER additional_fee,
 ADD COLUMN distance_adjustment DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER weight_adjustment,
 ADD COLUMN resume_status ENUM('Initiated','In Progress') NOT NULL DEFAULT 'In Progress' AFTER distance_adjustment;

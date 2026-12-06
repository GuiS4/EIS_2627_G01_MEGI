-- CourierFlow: sample data for the logistics engine (run ONCE, after schema.sql).
-- Demo passwords (bcrypt-hashed): Client123!  Courier123!  Staff123!  Admin123!
-- Users are matched by e-mail, so this also works if the login module already created the demo accounts.
SET NAMES utf8mb4;
USE courierflow;

INSERT INTO users (name, username, email, password_hash, role, approval_status, last_lat, last_lng) VALUES
 ('Ana Client',    'client_demo',   'client@client.demo',   '$2y$10$j8lygVzJ9mbRGhX7/NWyve/0s4CsFfrkdOX1SqaNRS4G9kbF6y4du', 'client',  'Approved', NULL, NULL),
 ('Alex Silva',    'courier_demo',  'courier@courier.demo', '$2y$10$oPKFzm3qwdSnG33MoYXBTe6Uy4vmtV.PCt3aULl7Ijl1q8dXDKaHa', 'courier', 'Approved', 41.1844000, -8.6963000),
 ('Maria Costa',   'maria_courier', 'maria@courier.demo',   '$2y$10$oPKFzm3qwdSnG33MoYXBTe6Uy4vmtV.PCt3aULl7Ijl1q8dXDKaHa', 'courier', 'Approved', 41.1500000, -8.6100000),
 ('Daniel Santos', 'daniel_courier','daniel@courier.demo',  '$2y$10$oPKFzm3qwdSnG33MoYXBTe6Uy4vmtV.PCt3aULl7Ijl1q8dXDKaHa', 'courier', 'Approved', NULL, NULL),
 ('Sofia Staff',   'staff_demo',    'staff@staff.demo',     '$2y$10$wJKiBFckuUMC7X31nW/aC.QgvLrUpbqIXHlxMwNXfNelMhcm3byOO', 'staff',   'Approved', NULL, NULL),
 ('Admin',         'admin_demo',    'admin@admin.demo',     '$2y$10$sqhwWBh45V0lhZmoqcX87OgtYEkubKnqOkkwH5YzXhWQ/zltlndZK', 'admin',   'Approved', NULL, NULL)
ON DUPLICATE KEY UPDATE id = id;

SET @client  = (SELECT id FROM users WHERE email = 'client@client.demo');
SET @alex    = (SELECT id FROM users WHERE email = 'courier@courier.demo');
SET @maria   = (SELECT id FROM users WHERE email = 'maria@courier.demo');
SET @daniel  = (SELECT id FROM users WHERE email = 'daniel@courier.demo');
SET @staff   = (SELECT id FROM users WHERE email = 'staff@staff.demo');

-- Shared vehicle pool (approved, documents valid until 2028).
INSERT INTO vehicles (courier_id, vehicle_type_id, model, license_plate, insurance_expiry_date, inspection_expiry_date, insurance_document_name, inspection_document_name, approval_status, approved_by) VALUES
 (@alex,   (SELECT id FROM vehicle_types WHERE name = 'Van'),  'Renault Kangoo', 'AA-12-BC', '2028-06-30', '2028-06-30', 'kangoo-insurance.pdf', 'kangoo-inspection.pdf', 'Approved', @staff),
 (@maria,  (SELECT id FROM vehicle_types WHERE name = 'Moto'), 'Honda PCX 125',  'MO-34-TO', '2028-03-31', '2028-03-31', 'pcx-insurance.pdf',    'pcx-inspection.pdf',    'Approved', @staff),
 (@daniel, (SELECT id FROM vehicle_types WHERE name = 'Bike'), 'Cargo Bike',     'BK-56-CE', '2028-01-31', '2028-01-31', 'bike-insurance.pdf',   'bike-inspection.pdf',   'Approved', @staff)
ON DUPLICATE KEY UPDATE id = id;
SET @van = (SELECT id FROM vehicles WHERE license_plate = 'AA-12-BC');

-- A route Alex completed yesterday with two pooled orders.
INSERT INTO routes (courier_id, vehicle_id, status, total_distance_km, started_at, completed_at)
VALUES (@alex, @van, 'Completed', 14.800, NOW() - INTERVAL 1 DAY - INTERVAL 2 HOUR, NOW() - INTERVAL 1 DAY);
SET @route1 = LAST_INSERT_ID();

-- Prices follow: 2.50 + km x 0.40 + MAX(kg, m3 x 200) x 0.30
INSERT INTO orders (client_id, courier_id, route_id, origin_address, destination_address, origin_lat, origin_lng, destination_lat, destination_lng,
                    distance_km, declared_weight_kg, actual_weight_kg, volume_m3, total_price, payment_status, status, created_at) VALUES
 (@client, @alex, @route1, 'FEUP, Rua Dr. Roberto Frias, Porto', 'Avenida dos Aliados, Porto', 41.1780000, -8.5980000, 41.1496000, -8.6110000, 4.100, 3.000, 3.000, 0.02000, 5.34, 'Paid', 'Completed', NOW() - INTERVAL 1 DAY - INTERVAL 3 HOUR);
SET @o1 = LAST_INSERT_ID();
INSERT INTO orders (client_id, courier_id, route_id, origin_address, destination_address, origin_lat, origin_lng, destination_lat, destination_lng,
                    distance_km, declared_weight_kg, actual_weight_kg, volume_m3, total_price, payment_status, status, created_at) VALUES
 (@client, @alex, @route1, 'Rotunda da Boavista, Porto', 'Mercado de Matosinhos', 41.1579000, -8.6291000, 41.1844000, -8.6963000, 7.200, 8.000, 7.800, 0.03000, 7.78, 'Paid', 'Completed', NOW() - INTERVAL 1 DAY - INTERVAL 3 HOUR);
SET @o2 = LAST_INSERT_ID();

INSERT INTO route_stops (route_id, order_id, stop_sequence, stop_type, latitude, longitude, arrived_at) VALUES
 (@route1, @o2, 1, 'Pickup',  41.1579000, -8.6291000, NOW() - INTERVAL 1 DAY - INTERVAL 110 MINUTE),
 (@route1, @o1, 2, 'Pickup',  41.1780000, -8.5980000, NOW() - INTERVAL 1 DAY - INTERVAL 90 MINUTE),
 (@route1, @o1, 3, 'Dropoff', 41.1496000, -8.6110000, NOW() - INTERVAL 1 DAY - INTERVAL 60 MINUTE),
 (@route1, @o2, 4, 'Dropoff', 41.1844000, -8.6963000, NOW() - INTERVAL 1 DAY);
INSERT INTO proof_of_delivery (order_id, courier_id, delivered_at) VALUES
 (@o1, @alex, NOW() - INTERVAL 1 DAY - INTERVAL 60 MINUTE),
 (@o2, @alex, NOW() - INTERVAL 1 DAY);

-- Paid orders waiting in the dispatch queue: proposals appear as soon as a courier opens the page.
INSERT INTO orders (client_id, origin_address, destination_address, origin_lat, origin_lng, destination_lat, destination_lng,
                    distance_km, declared_weight_kg, volume_m3, total_price, payment_status, status) VALUES
 (@client, 'Estação de Campanhã, Porto', 'Foz do Douro, Porto',        41.1488000, -8.5855000, 41.1530000, -8.6760000, 9.400,  5.000, 0.02000, 7.76, 'Paid',   'Pending'),
 (@client, 'Estação de São Bento, Porto', 'Cais de Gaia',              41.1456000, -8.6106000, 41.1370000, -8.6130000, 2.600,  2.000, 0.01000, 4.14, 'Paid',   'Pending'),
 (@client, 'Hospital de São João, Porto', 'Maia Centro',               41.1823000, -8.6010000, 41.2357000, -8.6199000, 8.900, 12.000, 0.05000, 9.66, 'Paid',   'Pending'),
 (@client, 'Mercado do Bolhão, Porto',   'Leça da Palmeira',           41.1497000, -8.6058000, 41.1890000, -8.7000000, 10.500, 4.000, 0.02000, 7.90, 'Unpaid', 'Pending');

-- Successful initial payments for every paid order.
INSERT INTO payments (order_id, gateway_reference, payment_kind, amount, status, created_at)
SELECT id, CONCAT('SEED-', id), 'Initial', total_price, 'Succeeded', created_at FROM orders WHERE client_id = @client AND payment_status = 'Paid'
ON DUPLICATE KEY UPDATE id = payments.id;

-- Client product catalogue (selected when creating an order on the client page).
INSERT INTO products (client_id, description, category, weight_kg, volume_m3) VALUES
 (@client, 'Workstation Monitor & Dock', 'electronics', 2.500, 0.00200),
 (@client, 'Legal Contract Folder',      'documents',   0.300, 0.00050),
 (@client, 'Winter Jacket',              'clothing',    1.200, 0.01000);

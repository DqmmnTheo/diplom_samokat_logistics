SET NAMES utf8mb4;
USE diplom;

SET FOREIGN_KEY_CHECKS = 0;
TRUNCATE TABLE notifications;
TRUNCATE TABLE order_items;
TRUNCATE TABLE orders;
TRUNCATE TABLE clients;
TRUNCATE TABLE couriers;
TRUNCATE TABLE users;
SET FOREIGN_KEY_CHECKS = 1;

INSERT INTO users (id, fio, login, password, role_id, phone) VALUES
(1, 'Проценко Сергей Владимирович', 'admin', 'admin', 1, '+79001000001'),
(2, 'Поздеева Мария Ивановна', 'manager', 'manager', 2, '+79001000002'),

(3, 'Логинов Алексей Константинович', 'courier_center_velo', '1234', 3, '+79001010001'),
(4, 'Стужин Андрей Ильич', 'courier_center_auto', '1234', 3, '+79001010002'),
(5, 'Сагалов Егор Сергеевич', 'courier_bragino_velo', '1234', 3, '+79001020001'),
(6, 'Сараев Влад Андреевич', 'courier_bragino_auto', '1234', 3, '+79001020002'),
(7, 'Шакиров Валерий Маратович', 'courier_frunze_velo', '1234', 3, '+79001030001'),
(8, 'Бутузов Иван Владимирович', 'courier_frunze_auto', '1234', 3, '+79001030002'),

(9, 'Никитин Максим Игоревич', 'client_center_1', '1234', 4, '+79002010001'),
(10, 'Соколова Мария Олеговна', 'client_center_2', '1234', 4, '+79002010002'),
(11, 'Белова Ирина Витальевна', 'client_bragino_1', '1234', 4, '+79002020001'),
(12, 'Кузнецов Роман Алексеевич', 'client_bragino_2', '1234', 4, '+79002020002'),
(13, 'Ефимова Ксения Дмитриевна', 'client_frunze_1', '1234', 4, '+79002030001'),
(14, 'Орлов Степан Евгеньевич', 'client_frunze_2', '1234', 4, '+79002030002');

INSERT INTO couriers (user_id, darkstore_id, transport_type, status, lat, lng, max_weight_kg) VALUES
(3, 1, 'велосипед', 'в смене', 57.6256, 39.8890, 12.00),
(4, 1, 'автомобиль', 'в смене', 57.6256, 39.8890, 30.00),
(5, 2, 'велосипед', 'в смене', 57.6745, 39.8140, 12.00),
(6, 2, 'автомобиль', 'в смене', 57.6745, 39.8140, 30.00),
(7, 3, 'велосипед', 'в смене', 57.5794, 39.8558, 12.00),
(8, 3, 'автомобиль', 'в смене', 57.5794, 39.8558, 30.00);

INSERT INTO clients (id, user_id, name, phone) VALUES
(1, 9,  'Никитин Максим Игоревич', '+79002010001'),
(2, 10, 'Соколова Мария Олеговна', '+79002010002'),
(3, 11, 'Белова Ирина Витальевна', '+79002020001'),
(4, 12, 'Кузнецов Роман Алексеевич', '+79002020002'),
(5, 13, 'Ефимова Ксения Дмитриевна', '+79002030001'),
(6, 14, 'Орлов Степан Евгеньевич', '+79002030002');

INSERT INTO orders (id, client_id, darkstore_id, city, street, house, apartment, lat, lng, status, courier_id, total_weight, overload_bonus_pct, overload_confirmed, created_at, delivery_deadline_at, delivered_at) VALUES
(1, 1, 1, 'Ярославль', 'Свободы', '10', '5', 57.6250, 39.8800, 'новый', NULL, 2.500, 0, 0, NOW() - INTERVAL 30 MINUTE, NOW() + INTERVAL 30 MINUTE, NULL),
(2, 2, 1, 'Ярославль', 'Победы', '5', '12', 57.6280, 39.8850, 'назначен', 3, 1.200, 0, 0, NOW() - INTERVAL 50 MINUTE, NOW() + INTERVAL 20 MINUTE, NULL),
(3, 3, 2, 'Ярославль', 'Ленинградский проспект', '62', '44', 57.693604, 39.772828, 'в пути', 5, 20.560, 10, 1, NOW() - INTERVAL 45 MINUTE, NOW() + INTERVAL 15 MINUTE, NULL),
(4, 4, 2, 'Ярославль', 'Панина', '3', '18', 57.690800, 39.778500, 'новый', NULL, 2.100, 0, 0, NOW() - INTERVAL 20 MINUTE, NOW() + INTERVAL 40 MINUTE, NULL),
(5, 5, 3, 'Ярославль', 'Московский проспект', '139', '27', 57.579400, 39.855800, 'доставлен', 7, 3.400, 0, 0, NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 1 DAY + INTERVAL 45 MINUTE, NOW() - INTERVAL 1 DAY + INTERVAL 40 MINUTE),
(6, 6, 3, 'Ярославль', 'Суздальское шоссе', '20', '31', 57.585000, 39.874000, 'доставлен', 8, 1.800, 0, 0, NOW() - INTERVAL 2 DAY, NOW() - INTERVAL 2 DAY + INTERVAL 1 HOUR, NOW() - INTERVAL 2 DAY + INTERVAL 52 MINUTE),
(7, 1, 1, 'Ярославль', 'Республиканская', '68', '16', 57.632100, 39.890200, 'доставлен', 4, 6.300, 0, 0, NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 3 DAY + INTERVAL 1 HOUR, NOW() - INTERVAL 3 DAY + INTERVAL 55 MINUTE),
(8, 4, 2, 'Ярославль', 'Бабича', '12', '7', 57.685700, 39.801500, 'доставлен', 6, 4.200, 0, 0, NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 1 DAY + INTERVAL 70 MINUTE, NOW() - INTERVAL 1 DAY + INTERVAL 65 MINUTE);

INSERT INTO order_items (order_id, product_id, qty, price) VALUES
(1, 1, 1, 89.00), (1, 4, 1, 55.00),
(2, 2, 2, 45.00), (2, 3, 1, 65.00),
(3, 5, 2, 450.00), (3, 4, 6, 55.00),
(4, 1, 1, 89.00), (4, 3, 2, 65.00),
(5, 5, 1, 450.00), (5, 1, 2, 89.00),
(6, 2, 3, 45.00), (6, 4, 1, 55.00),
(7, 5, 3, 450.00), (7, 1, 1, 89.00),
(8, 1, 2, 89.00), (8, 3, 2, 65.00);

ALTER TABLE users AUTO_INCREMENT = 15;
ALTER TABLE orders AUTO_INCREMENT = 9;

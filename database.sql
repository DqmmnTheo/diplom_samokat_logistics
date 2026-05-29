-- =============================================================
-- База данных: diplom
-- Проект: Автоматизированная система подбора маршрутов курьеров «Самокат»
-- Город: Ярославль
-- Нормальная форма: 3НФ
-- =============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP DATABASE IF EXISTS `diplom`;
CREATE DATABASE `diplom` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `diplom`;

-- ---------------------------------------------------
-- 1. Справочник ролей
-- ---------------------------------------------------
CREATE TABLE `roles` (
    `id`   TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(20)      NOT NULL UNIQUE COMMENT 'admin | manager | courier | client',
    `name` VARCHAR(50)      NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `roles` (`code`, `name`) VALUES
    ('admin',   'Администратор'),
    ('manager', 'Менеджер (диспетчер)'),
    ('courier', 'Курьер'),
    ('client',  'Клиент');

-- ---------------------------------------------------
-- 2. Пользователи
-- ---------------------------------------------------
CREATE TABLE `users` (
    `id`         INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `fio`        VARCHAR(255)     NOT NULL,
    `login`      VARCHAR(100)     NOT NULL UNIQUE,
    `password`   VARCHAR(255)     NOT NULL,
    `role_id`    TINYINT UNSIGNED NOT NULL,
    `phone`      VARCHAR(20)      DEFAULT NULL,
    `created_at` TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `roles`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------
-- 3. Дарксторы (склады Самоката)
-- ---------------------------------------------------
CREATE TABLE `darkstores` (
    `id`      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`    VARCHAR(255) NOT NULL,
    `address` VARCHAR(255) NOT NULL,
    `lat`     DECIMAL(9,6) NOT NULL,
    `lng`     DECIMAL(9,6) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `darkstores` (`name`, `address`, `lat`, `lng`) VALUES
    ('Даркстор Центр', 'г. Ярославль, ул. Свободы, д. 2', 57.6256, 39.8890),
    ('Даркстор Брагино', 'г. Ярославль, пр-т Дзержинского, д. 48', 57.6745, 39.8140),
    ('Даркстор Фрунзе', 'г. Ярославль, Московский проспект, д. 139', 57.5794, 39.8558);

-- ---------------------------------------------------
-- 4. Курьеры
-- ---------------------------------------------------
CREATE TABLE `couriers` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`         INT UNSIGNED NOT NULL UNIQUE,
    `darkstore_id`    INT UNSIGNED DEFAULT NULL,
    `transport_type`  ENUM('пеший','велосипед','автомобиль') NOT NULL DEFAULT 'велосипед',
    `status`          ENUM('свободен','в смене','на маршруте') NOT NULL DEFAULT 'свободен',
    `lat`             DECIMAL(9,6) DEFAULT NULL,
    `lng`             DECIMAL(9,6) DEFAULT NULL,
    `max_weight_kg`   DECIMAL(5,2) NOT NULL DEFAULT 20.00,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_couriers_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_couriers_ds`   FOREIGN KEY (`darkstore_id`) REFERENCES `darkstores`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------
-- 5. Товарная номенклатура
-- ---------------------------------------------------
CREATE TABLE `categories` (
    `id`   SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100)      NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `categories` (`name`) VALUES 
    ('Молочные продукты'), ('Хлеб и выпечка'), ('Напитки'), ('Заморозка');

CREATE TABLE `products` (
    `id`          INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    `category_id` SMALLINT UNSIGNED NOT NULL,
    `name`        VARCHAR(255)      NOT NULL,
    `price`       DECIMAL(10,2)     NOT NULL,
    `weight_kg`   DECIMAL(7,3)      NOT NULL DEFAULT 0.500,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_products_cat` FOREIGN KEY (`category_id`) REFERENCES `categories`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `products` (`category_id`, `name`, `price`, `weight_kg`) VALUES
    (1, 'Молоко 3.2%', 89.00, 1.030),
    (1, 'Йогурт натуральный', 45.00, 0.150),
    (2, 'Багет французский', 65.00, 0.250),
    (3, 'Вода без газа 1.5л', 55.00, 1.520),
    (4, 'Пельмени Сибирские 800г', 450.00, 0.850);

-- ---------------------------------------------------
-- 6. Клиенты
-- ---------------------------------------------------
CREATE TABLE `clients` (
    `id`       INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`  INT UNSIGNED DEFAULT NULL,
    `name`     VARCHAR(255) NOT NULL,
    `phone`    VARCHAR(20)  NOT NULL,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_clients_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------
-- 7. Заказы (с детальными полями адреса)
-- ---------------------------------------------------
CREATE TABLE `orders` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `client_id`     INT UNSIGNED NOT NULL,
    `darkstore_id`  INT UNSIGNED NOT NULL,
    `city`          VARCHAR(100) NOT NULL DEFAULT 'Ярославль',
    `street`        VARCHAR(150) NOT NULL,
    `house`         VARCHAR(20)  NOT NULL,
    `building`      VARCHAR(20)  DEFAULT NULL,
    `entrance`      VARCHAR(10)  DEFAULT NULL,
    `floor`         VARCHAR(5)   DEFAULT NULL,
    `apartment`     VARCHAR(10)  DEFAULT NULL,
    `lat`           DECIMAL(9,6) DEFAULT NULL,
    `lng`           DECIMAL(9,6) DEFAULT NULL,
    `status`        ENUM('новый','подготовка','назначен','в пути','доставлен','отменён') NOT NULL DEFAULT 'новый',
    `courier_id`    INT UNSIGNED DEFAULT NULL,
    `total_weight`  DECIMAL(7,3) NOT NULL DEFAULT 0.000,
    `overload_bonus_pct` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `overload_confirmed` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at`    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `delivery_deadline_at` TIMESTAMP DEFAULT NULL,
    `delivered_at`  TIMESTAMP    DEFAULT NULL,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_orders_client`  FOREIGN KEY (`client_id`)    REFERENCES `clients`(`id`),
    CONSTRAINT `fk_orders_ds`      FOREIGN KEY (`darkstore_id`) REFERENCES `darkstores`(`id`),
    CONSTRAINT `fk_orders_courier` FOREIGN KEY (`courier_id`)   REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------
-- 8. Состав заказов
-- ---------------------------------------------------
CREATE TABLE `order_items` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `order_id`   INT UNSIGNED NOT NULL,
    `product_id` INT UNSIGNED NOT NULL,
    `qty`        SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `price`      DECIMAL(10,2)     NOT NULL,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_oi_order`   FOREIGN KEY (`order_id`)   REFERENCES `orders`(`id`)   ON DELETE CASCADE,
    CONSTRAINT `fk_oi_product` FOREIGN KEY (`product_id`) REFERENCES `products`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------
-- 9. Уведомления
-- ---------------------------------------------------
CREATE TABLE `notifications` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`     INT UNSIGNED NOT NULL,
    `message`     TEXT         NOT NULL,
    `is_read`     TINYINT(1)   NOT NULL DEFAULT 0,
    `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX `idx_orders_dispatch` ON `orders` (`status`, `darkstore_id`, `courier_id`);
CREATE INDEX `idx_orders_geo` ON `orders` (`darkstore_id`, `lat`, `lng`);
CREATE INDEX `idx_orders_deadline` ON `orders` (`delivery_deadline_at`);
CREATE INDEX `idx_couriers_shift` ON `couriers` (`status`, `darkstore_id`, `transport_type`);
CREATE INDEX `idx_notifications_user` ON `notifications` (`user_id`, `is_read`, `created_at`);

-- ---------------------------------------------------
-- ТЕСТОВЫЕ ПОЛЬЗОВАТЕЛИ
-- ---------------------------------------------------
INSERT INTO `users` (`fio`, `login`, `password`, `role_id`, `phone`) VALUES
    ('Проценко С.А.', 'admin', 'admin', 1, '+79001112233'),
    ('Сараев В.В.', 'manager', 'manager', 2, '+79005556677'),
    ('Курьер Центр Вело', 'courier_center_velo', '1234', 3, '+79100000001'),
    ('Курьер Центр Авто', 'courier_center_auto', '1234', 3, '+79100000004'),
    ('Курьер Брагино Вело', 'courier_bragino_velo', '1234', 3, '+79100000002'),
    ('Курьер Брагино Авто', 'courier_bragino_auto', '1234', 3, '+79100000005'),
    ('Курьер Фрунзе Вело', 'courier_frunze_velo', '1234', 3, '+79100000003'),
    ('Курьер Фрунзе Авто', 'courier_frunze_auto', '1234', 3, '+79100000006'),
    ('Сергеев Сергей', 'client1', '1234', 4, '+79201112233'),
    ('Иванова Анна', 'client2', '1234', 4, '+79202223344');

INSERT INTO `couriers` (`user_id`, `darkstore_id`, `transport_type`, `status`, `lat`, `lng`, `max_weight_kg`) VALUES
    (3, 1, 'велосипед', 'в смене', 57.6256, 39.8890, 12.00),
    (4, 1, 'автомобиль', 'в смене', 57.6256, 39.8890, 30.00),
    (5, 2, 'велосипед', 'в смене', 57.6745, 39.8140, 12.00),
    (6, 2, 'автомобиль', 'в смене', 57.6745, 39.8140, 30.00),
    (7, 3, 'велосипед', 'в смене', 57.5794, 39.8558, 12.00),
    (8, 3, 'автомобиль', 'в смене', 57.5794, 39.8558, 30.00);

INSERT INTO `clients` (`user_id`, `name`, `phone`) VALUES
    (9, 'Сергеев Сергей', '+79201112233'),
    (10, 'Иванова Анна', '+79202223344');

-- ---------------------------------------------------
-- ТЕСТОВЫЕ ЗАКАЗЫ (Ярославль)
-- ---------------------------------------------------

INSERT INTO `orders` (`id`, `client_id`, `darkstore_id`, `street`, `house`, `apartment`, `lat`, `lng`, `total_weight`, `delivery_deadline_at`) VALUES
    (1, 1, 1, 'Свободы', '10', '5', 57.6250, 39.8800, 2.5, DATE_ADD(NOW(), INTERVAL 45 MINUTE)),
    (2, 2, 1, 'Победы', '5', '12', 57.6280, 39.8850, 1.2, DATE_ADD(NOW(), INTERVAL 60 MINUTE)),
    (3, 1, 2, 'Ленинградский проспект', '62', '44', 57.693604, 39.772828, 5.0, DATE_ADD(NOW(), INTERVAL 50 MINUTE)),
    (4, 2, 2, 'Панина', '3', '18', 57.690800, 39.778500, 2.1, DATE_ADD(NOW(), INTERVAL 65 MINUTE)),
    (5, 1, 3, 'Московский проспект', '139', '27', 57.579400, 39.855800, 3.4, DATE_ADD(NOW(), INTERVAL 55 MINUTE)),
    (6, 2, 3, 'Суздальское шоссе', '20', '31', 57.585000, 39.874000, 1.8, DATE_ADD(NOW(), INTERVAL 70 MINUTE));

INSERT INTO `order_items` (`order_id`, `product_id`, `qty`, `price`) VALUES
    (1, 1, 1, 89.00), (1, 4, 1, 55.00),
    (2, 2, 2, 45.00), (2, 3, 1, 65.00),
    (3, 5, 2, 450.00), (3, 4, 1, 55.00),
    (4, 1, 1, 89.00), (4, 3, 2, 65.00),
    (5, 5, 1, 450.00), (5, 1, 2, 89.00),
    (6, 2, 3, 45.00), (6, 4, 1, 55.00);

SET FOREIGN_KEY_CHECKS = 1;

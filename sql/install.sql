CREATE TABLE IF NOT EXISTS `PREFIX_bbminsync_mapping` (
    `id_mapping` INT AUTO_INCREMENT PRIMARY KEY,
    `entity_type` ENUM('category', 'product') NOT NULL,
    `id_prestashop` INT UNSIGNED NOT NULL,
    `id_bigbuy` VARCHAR(255) NOT NULL, -- ID из BigBuy может быть строкой (например, SKU)
    `sku_bigbuy` VARCHAR(255) NULL DEFAULT NULL,
    `date_add` DATETIME NOT NULL,
    `date_upd` DATETIME NOT NULL,
    INDEX `idx_entity_prestashop_bbminsync` (`entity_type`, `id_prestashop`),
    INDEX `idx_entity_bigbuy_bbminsync` (`entity_type`, `id_bigbuy`),
    UNIQUE `uniq_entity_prestashop_bbminsync` (`entity_type`, `id_prestashop`),
    UNIQUE `uniq_entity_bigbuy_bbminsync` (`entity_type`, `id_bigbuy`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Добавим уникальные индексы, чтобы избежать дублирования связей
-- Индексы для быстрого поиска
-- Safe to re-run. Adds inventory tables and backfills existing stock and sales.
USE groceryshop;

CREATE TABLE IF NOT EXISTS categories (
    category_id INT NOT NULL AUTO_INCREMENT,
    owner_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (category_id),
    UNIQUE KEY uq_categories_owner_name (owner_id, name),
    FOREIGN KEY (owner_id) REFERENCES owners(owner_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS suppliers (
    supplier_id INT NOT NULL AUTO_INCREMENT,
    owner_id INT NOT NULL,
    name VARCHAR(120) NOT NULL,
    contact_name VARCHAR(120) DEFAULT NULL,
    email VARCHAR(150) DEFAULT NULL,
    phone VARCHAR(30) DEFAULT NULL,
    address TEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (supplier_id),
    KEY idx_suppliers_owner_name (owner_id, name),
    FOREIGN KEY (owner_id) REFERENCES owners(owner_id) ON DELETE CASCADE
) ENGINE=InnoDB;

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS category_id INT DEFAULT NULL AFTER category,
    ADD COLUMN IF NOT EXISTS supplier_id INT DEFAULT NULL AFTER category_id,
    ADD COLUMN IF NOT EXISTS sku VARCHAR(64) NULL AFTER supplier_id,
    ADD COLUMN IF NOT EXISTS barcode VARCHAR(100) DEFAULT NULL AFTER sku,
    ADD COLUMN IF NOT EXISTS description TEXT DEFAULT NULL AFTER barcode,
    ADD COLUMN IF NOT EXISTS unit VARCHAR(30) NOT NULL DEFAULT 'piece' AFTER description,
    ADD COLUMN IF NOT EXISTS reorder_level INT NOT NULL DEFAULT 5 AFTER cost_price,
    ADD COLUMN IF NOT EXISTS manufactured_on DATE DEFAULT NULL AFTER reorder_level,
    ADD COLUMN IF NOT EXISTS expires_on DATE DEFAULT NULL AFTER manufactured_on,
    ADD COLUMN IF NOT EXISTS image_path VARCHAR(255) DEFAULT NULL AFTER expires_on,
    ADD COLUMN IF NOT EXISTS is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER image_path;

ALTER TABLE sales
    ADD COLUMN IF NOT EXISTS unit_cost DECIMAL(10,2) DEFAULT NULL AFTER total_price,
    ADD COLUMN IF NOT EXISTS discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER unit_cost;

INSERT INTO categories (owner_id, name)
SELECT DISTINCT owner_id, LEFT(TRIM(category), 100)
FROM products
WHERE TRIM(category) <> ''
ON DUPLICATE KEY UPDATE name = VALUES(name);

UPDATE products p
JOIN categories c
    ON c.owner_id = p.owner_id
    AND c.name = LEFT(TRIM(p.category), 100)
SET p.category_id = c.category_id
WHERE p.category_id IS NULL AND TRIM(p.category) <> '';

UPDATE products
SET sku = CONCAT('SKU-', LPAD(product_id, 8, '0'))
WHERE sku IS NULL OR sku = '';

ALTER TABLE products
    MODIFY COLUMN sku VARCHAR(64) NOT NULL,
    ADD UNIQUE INDEX IF NOT EXISTS uq_products_owner_sku (owner_id, sku),
    ADD UNIQUE INDEX IF NOT EXISTS uq_products_owner_barcode (owner_id, barcode),
    ADD INDEX IF NOT EXISTS idx_products_owner_category (owner_id, category_id),
    ADD INDEX IF NOT EXISTS idx_products_owner_stock (owner_id, is_active, quantity);

CREATE TABLE IF NOT EXISTS purchases (
    purchase_id INT NOT NULL AUTO_INCREMENT,
    owner_id INT NOT NULL,
    supplier_id INT DEFAULT NULL,
    purchase_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reference_no VARCHAR(100) DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    total_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (purchase_id),
    KEY idx_purchases_owner_date (owner_id, purchase_date),
    FOREIGN KEY (owner_id) REFERENCES owners(owner_id) ON DELETE CASCADE,
    FOREIGN KEY (supplier_id) REFERENCES suppliers(supplier_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS purchase_items (
    purchase_item_id INT NOT NULL AUTO_INCREMENT,
    purchase_id INT NOT NULL,
    product_id INT NOT NULL,
    quantity INT NOT NULL,
    unit_cost DECIMAL(10,2) NOT NULL,
    line_total DECIMAL(12,2) NOT NULL,
    PRIMARY KEY (purchase_item_id),
    KEY idx_purchase_items_product (product_id),
    FOREIGN KEY (purchase_id) REFERENCES purchases(purchase_id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS stock_movements (
    movement_id BIGINT NOT NULL AUTO_INCREMENT,
    owner_id INT NOT NULL,
    product_id INT NOT NULL,
    movement_type ENUM('opening','purchase','sale','sale_return','purchase_return','adjustment') NOT NULL,
    quantity_change INT NOT NULL,
    quantity_after INT NOT NULL,
    unit_cost DECIMAL(10,2) DEFAULT NULL,
    reference_type VARCHAR(32) DEFAULT NULL,
    reference_id BIGINT DEFAULT NULL,
    event_key VARCHAR(100) DEFAULT NULL,
    reason VARCHAR(255) NOT NULL,
    performed_by INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (movement_id),
    UNIQUE KEY uq_movements_owner_event (owner_id, event_key),
    KEY idx_movements_owner_date (owner_id, created_at),
    KEY idx_movements_product_date (product_id, created_at),
    FOREIGN KEY (owner_id) REFERENCES owners(owner_id) ON DELETE CASCADE,
    FOREIGN KEY (performed_by) REFERENCES owners(owner_id),
    FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS stock_returns (
    return_id BIGINT NOT NULL AUTO_INCREMENT,
    owner_id INT NOT NULL,
    product_id INT NOT NULL,
    return_type ENUM('sale','purchase') NOT NULL,
    sale_id INT DEFAULT NULL,
    purchase_item_id INT DEFAULT NULL,
    quantity INT NOT NULL,
    refund_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    reason VARCHAR(255) NOT NULL,
    created_by INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (return_id),
    KEY idx_returns_owner_date (owner_id, created_at),
    FOREIGN KEY (owner_id) REFERENCES owners(owner_id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES owners(owner_id),
    FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE RESTRICT,
    FOREIGN KEY (sale_id) REFERENCES sales(sale_id) ON DELETE RESTRICT,
    FOREIGN KEY (purchase_item_id) REFERENCES purchase_items(purchase_item_id) ON DELETE RESTRICT
) ENGINE=InnoDB;

ALTER TABLE stock_returns
    ADD COLUMN IF NOT EXISTS refund_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER quantity;

DELIMITER //
DROP PROCEDURE IF EXISTS add_inventory_product_foreign_keys//
CREATE PROCEDURE add_inventory_product_foreign_keys()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE()
          AND TABLE_NAME = 'products'
          AND CONSTRAINT_NAME = 'fk_products_category'
    ) THEN
        ALTER TABLE products
            ADD CONSTRAINT fk_products_category
            FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE SET NULL;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE()
          AND TABLE_NAME = 'products'
          AND CONSTRAINT_NAME = 'fk_products_supplier'
    ) THEN
        ALTER TABLE products
            ADD CONSTRAINT fk_products_supplier
            FOREIGN KEY (supplier_id) REFERENCES suppliers(supplier_id) ON DELETE SET NULL;
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE()
          AND TABLE_NAME = 'sales'
          AND CONSTRAINT_NAME = 'sales_ibfk_1'
          AND DELETE_RULE = 'CASCADE'
    ) THEN
        ALTER TABLE sales DROP FOREIGN KEY sales_ibfk_1;
        ALTER TABLE sales
            ADD CONSTRAINT fk_sales_product_history
            FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE RESTRICT;
    END IF;
END//
DELIMITER ;

CALL add_inventory_product_foreign_keys();
DROP PROCEDURE add_inventory_product_foreign_keys;

INSERT INTO stock_movements
    (owner_id, product_id, movement_type, quantity_change, quantity_after, reference_type, event_key, reason, performed_by, created_at)
SELECT p.owner_id, p.product_id, 'opening',
       p.quantity + COALESCE(s.sold, 0),
       p.quantity + COALESCE(s.sold, 0),
       'migration',
       CONCAT('migration-opening-', p.product_id),
       'Migrated opening balance; existing sales history is recorded separately',
       p.owner_id,
       COALESCE(DATE_SUB(s.first_sale, INTERVAL 1 SECOND), NOW())
FROM products p
LEFT JOIN (
    SELECT product_id, SUM(quantity_sold) AS sold, MIN(sale_date) AS first_sale
    FROM sales
    GROUP BY product_id
) s ON s.product_id = p.product_id
WHERE NOT EXISTS (
    SELECT 1 FROM stock_movements m
    WHERE m.owner_id = p.owner_id
      AND m.event_key = CONCAT('migration-opening-', p.product_id)
);

INSERT INTO stock_movements
    (owner_id, product_id, movement_type, quantity_change, quantity_after, reference_type, reference_id, event_key, reason, performed_by, created_at)
SELECT s.owner_id, s.product_id, 'sale',
       -s.quantity_sold,
       p.quantity + COALESCE(t.total_sold, 0) - COALESCE((
           SELECT SUM(prior.quantity_sold)
           FROM sales prior
           WHERE prior.product_id = s.product_id
             AND (prior.sale_date < s.sale_date OR (prior.sale_date = s.sale_date AND prior.sale_id <= s.sale_id))
       ), 0),
       'sale',
       s.sale_id,
       CONCAT('migration-sale-', s.sale_id),
       'Migrated historical sale',
       s.owner_id,
       s.sale_date
FROM sales s
JOIN products p ON p.product_id = s.product_id
LEFT JOIN (
    SELECT product_id, SUM(quantity_sold) AS total_sold
    FROM sales
    GROUP BY product_id
) t ON t.product_id = s.product_id
WHERE NOT EXISTS (
    SELECT 1 FROM stock_movements m
    WHERE m.owner_id = s.owner_id
      AND m.event_key = CONCAT('migration-sale-', s.sale_id)
);

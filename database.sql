-- Fresh-install schema. Existing installations must run migrate_inventory.sql.
CREATE DATABASE IF NOT EXISTS groceryshop;
use groceryshop;
CREATE TABLE IF NOT EXISTS owners (
    owner_id INT NOT NULL AUTO_INCREMENT,
    name VARCHAR(30) NOT NULL,
    email VARCHAR(100) NOT NULL UNIQUE,
    password VARCHAR(100) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    phone VARCHAR(15) NOT NULL,
    PRIMARY KEY (owner_id)
);

CREATE TABLE IF NOT EXISTS customers (
    customer_id INT NOT NULL AUTO_INCREMENT,
    owner_id INT NOT NULL,
    name VARCHAR(50) NOT NULL,
    phone VARCHAR(15) NOT NULL,
    discount TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (customer_id),
    FOREIGN KEY (owner_id) REFERENCES owners(owner_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS categories (
    category_id INT NOT NULL AUTO_INCREMENT,
    owner_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (category_id),
    UNIQUE KEY uq_categories_owner_name (owner_id, name),
    FOREIGN KEY (owner_id) REFERENCES owners(owner_id) ON DELETE CASCADE
);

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
);

CREATE TABLE IF NOT EXISTS products (
    product_id INT NOT NULL AUTO_INCREMENT,
    owner_id INT NOT NULL,
    name VARCHAR(255) NOT NULL,
    category VARCHAR(255) NOT NULL,
    category_id INT DEFAULT NULL,
    supplier_id INT DEFAULT NULL,
    sku VARCHAR(64) NOT NULL,
    barcode VARCHAR(100) DEFAULT NULL,
    description TEXT DEFAULT NULL,
    unit VARCHAR(30) NOT NULL DEFAULT 'piece',
    price DECIMAL(10,2) NOT NULL,
    quantity INT NOT NULL,
    cost_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    reorder_level INT NOT NULL DEFAULT 5,
    manufactured_on DATE DEFAULT NULL,
    expires_on DATE DEFAULT NULL,
    image_path VARCHAR(255) DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (product_id),
    UNIQUE KEY uq_products_owner_sku (owner_id, sku),
    UNIQUE KEY uq_products_owner_barcode (owner_id, barcode),
    KEY idx_products_owner_category (owner_id, category_id),
    KEY idx_products_owner_stock (owner_id, is_active, quantity),
    FOREIGN KEY (owner_id) REFERENCES owners(owner_id) ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE SET NULL,
    FOREIGN KEY (supplier_id) REFERENCES suppliers(supplier_id) ON DELETE SET NULL
);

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
);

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
);

CREATE TABLE IF NOT EXISTS sales (
    sale_id INT NOT NULL AUTO_INCREMENT,
    product_id INT NOT NULL,
    quantity_sold INT NOT NULL,
    total_price DECIMAL(10,2) NOT NULL,
    unit_cost DECIMAL(10,2) DEFAULT NULL,
    discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    sale_date DATETIME DEFAULT CURRENT_TIMESTAMP,
    owner_id INT NOT NULL,
    customer_id INT,
    PRIMARY KEY (sale_id),
    FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE RESTRICT,
    FOREIGN KEY (owner_id) REFERENCES owners(owner_id) ON DELETE CASCADE,
    FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE SET NULL
);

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
);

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
);

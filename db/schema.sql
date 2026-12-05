-- Bunkr22 POS database schema
--
-- Reconstructed from the queries in public/index.php (the original schema
-- file was not available). Use it to create a fresh, empty database.
--
-- How the app uses these tables:
--   * app_state holds ALL live POS data as one JSON document (state_key='main').
--   * The other tables are read only once, to seed app_state when it is empty.
--     After that the app never reads or writes them.
--
-- Moving the restaurant's real data: import a dump of the live bunkr22_pos
-- database instead of this file (see README.md, "Data migration").

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS app_state (
  state_key   VARCHAR(64)  NOT NULL,
  state_json  LONGTEXT     NOT NULL,
  updated_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (state_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS settings (
  setting_key    VARCHAR(100) NOT NULL,
  setting_value  TEXT NULL,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS categories (
  id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name  VARCHAR(150) NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS suppliers (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  supplier_name   VARCHAR(200) NOT NULL,
  contact_person  VARCHAR(200) NULL,
  phone           VARCHAR(50)  NULL,
  email           VARCHAR(200) NULL,
  address         TEXT NULL,
  payment_terms   VARCHAR(200) NULL,
  notes           TEXT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS platforms (
  id                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name                    VARCHAR(100) NOT NULL,
  commission_percent      DECIMAL(6,2)  NOT NULL DEFAULT 0,
  fixed_commission        DECIMAL(12,2) NOT NULL DEFAULT 0,
  commission_tax_percent  DECIMAL(6,2)  NOT NULL DEFAULT 0,
  settlement_notes        TEXT NULL,
  is_active               TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS inventory_items (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name                VARCHAR(200) NOT NULL,
  sku                 VARCHAR(100) NULL,
  category_id         INT UNSIGNED NULL,
  supplier_id         INT UNSIGNED NULL,
  unit                VARCHAR(20)   NOT NULL DEFAULT 'g',
  current_qty         DECIMAL(14,3) NOT NULL DEFAULT 0,
  opening_stock       DECIMAL(14,3) NOT NULL DEFAULT 0,
  minimum_stock       DECIMAL(14,3) NOT NULL DEFAULT 0,
  reorder_level       DECIMAL(14,3) NOT NULL DEFAULT 0,
  average_cost        DECIMAL(14,4) NOT NULL DEFAULT 0,
  last_purchase_cost  DECIMAL(14,4) NOT NULL DEFAULT 0,
  expiry_date         DATE NULL,
  batch_number        VARCHAR(100) NULL,
  active              TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  KEY idx_inventory_category (category_id),
  KEY idx_inventory_supplier (supplier_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS menu_items (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name               VARCHAR(200) NOT NULL,
  category_id        INT UNSIGNED NULL,
  description        TEXT NULL,
  selling_price      DECIMAL(12,2) NOT NULL DEFAULT 0,
  available          TINYINT(1) NOT NULL DEFAULT 1,
  preparation_notes  TEXT NULL,
  PRIMARY KEY (id),
  KEY idx_menu_category (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS recipe_items (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  menu_item_id       INT UNSIGNED NOT NULL,
  inventory_item_id  INT UNSIGNED NOT NULL,
  quantity           DECIMAL(14,3) NOT NULL DEFAULT 0,
  unit               VARCHAR(20)   NOT NULL DEFAULT 'g',
  PRIMARY KEY (id),
  KEY idx_recipe_menu (menu_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS orders (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_number        VARCHAR(50)  NOT NULL,
  order_date          DATETIME     NOT NULL,
  channel             VARCHAR(50)  NOT NULL DEFAULT 'Direct',
  customer_name       VARCHAR(200) NULL,
  customer_phone      VARCHAR(50)  NULL,
  delivery_address    TEXT NULL,
  order_notes         TEXT NULL,
  payment_method      VARCHAR(50)  NOT NULL DEFAULT 'Cash',
  discount_type       VARCHAR(20)  NOT NULL DEFAULT 'percent',
  discount_value      DECIMAL(12,2) NOT NULL DEFAULT 0,
  subtotal            DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount_amount     DECIMAL(12,2) NOT NULL DEFAULT 0,
  commission_amount   DECIMAL(12,2) NOT NULL DEFAULT 0,
  tax_amount          DECIMAL(12,2) NOT NULL DEFAULT 0,
  service_charge      DECIMAL(12,2) NOT NULL DEFAULT 0,
  delivery_charge     DECIMAL(12,2) NOT NULL DEFAULT 0,
  tip_amount          DECIMAL(12,2) NOT NULL DEFAULT 0,
  grand_total         DECIMAL(12,2) NOT NULL DEFAULT 0,
  status              VARCHAR(30)   NOT NULL DEFAULT 'Accepted',
  inventory_deducted  TINYINT(1)    NOT NULL DEFAULT 0,
  cogs_amount         DECIMAL(12,2) NOT NULL DEFAULT 0,
  cash_received       DECIMAL(12,2) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_orders_date (order_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS order_items (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id            INT UNSIGNED NOT NULL,
  menu_item_id        INT UNSIGNED NULL,
  item_name           VARCHAR(200) NOT NULL,
  unit_price          DECIMAL(12,2) NOT NULL DEFAULT 0,
  quantity            DECIMAL(10,2) NOT NULL DEFAULT 1,
  customization_note  TEXT NULL,
  PRIMARY KEY (id),
  KEY idx_order_items_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS purchases (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  purchase_date      DATETIME NOT NULL,
  invoice_number     VARCHAR(100) NULL,
  supplier_id        INT UNSIGNED NULL,
  inventory_item_id  INT UNSIGNED NOT NULL,
  quantity           DECIMAL(14,3) NOT NULL DEFAULT 0,
  unit               VARCHAR(20)   NOT NULL DEFAULT 'g',
  unit_price         DECIMAL(14,4) NOT NULL DEFAULT 0,
  total_price        DECIMAL(12,2) NOT NULL DEFAULT 0,
  expiry_date        DATE NULL,
  batch_number       VARCHAR(100) NULL,
  payment_status     VARCHAR(20)  NOT NULL DEFAULT 'Paid',
  notes              TEXT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS expenses (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  expense_date    DATETIME NOT NULL,
  description     TEXT NULL,
  amount          DECIMAL(12,2) NOT NULL DEFAULT 0,
  payment_method  VARCHAR(50)  NULL,
  vendor          VARCHAR(200) NULL,
  notes           TEXT NULL,
  receipt_ref     VARCHAR(100) NULL,
  recurring       TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS waste_entries (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  waste_date         DATETIME NOT NULL,
  inventory_item_id  INT UNSIGNED NOT NULL,
  quantity           DECIMAL(14,3) NOT NULL DEFAULT 0,
  unit               VARCHAR(20)   NOT NULL DEFAULT 'g',
  reason             VARCHAR(100)  NOT NULL DEFAULT 'Other',
  cost               DECIMAL(12,2) NOT NULL DEFAULT 0,
  notes              TEXT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS stock_movements (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  movement_date      DATETIME NOT NULL,
  inventory_item_id  INT UNSIGNED NOT NULL,
  movement_type      VARCHAR(60)   NOT NULL,
  quantity           DECIMAL(14,3) NOT NULL DEFAULT 0,
  reference_id       VARCHAR(100) NULL,
  notes              TEXT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

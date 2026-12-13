-- Purchases from suppliers.

CREATE TABLE purchases (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    supplier      TEXT NOT NULL COLLATE NOCASE,
    invoice_no    TEXT NOT NULL COLLATE NOCASE,
    purchase_date TEXT NOT NULL,
    total         INTEGER NOT NULL CHECK (total >= 0),
    created_at    TEXT NOT NULL,
    created_by    INTEGER NOT NULL REFERENCES users (id),
    UNIQUE (supplier, invoice_no)
);

CREATE TABLE purchase_items (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    purchase_id    INTEGER NOT NULL REFERENCES purchases (id),
    product_id     INTEGER NOT NULL REFERENCES products (id),
    batch_no       TEXT NOT NULL,
    expiry_date    TEXT NOT NULL,
    quantity       INTEGER NOT NULL CHECK (quantity > 0),
    purchase_price INTEGER NOT NULL CHECK (purchase_price > 0)
);
CREATE INDEX idx_purchase_items_purchase ON purchase_items (purchase_id);

-- Prices, GST rate and expiry dates may be unknown (NULL) until someone fills
-- them in. SQLite cannot drop NOT NULL, so three tables are rebuilt. Views and
-- triggers that refer to them are created again.

DROP VIEW sales_lines;
DROP TRIGGER stock_ledger_apply;

-- Without a selling price the MRP is charged. Without a GST rate the default
-- rate of the store is used.
CREATE TABLE products_new (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    name           TEXT NOT NULL COLLATE NOCASE,
    company        TEXT NOT NULL DEFAULT '' COLLATE NOCASE,
    pack_size      TEXT NOT NULL DEFAULT '' COLLATE NOCASE,
    mrp            INTEGER CHECK (mrp > 0),
    purchase_price INTEGER CHECK (purchase_price > 0),
    selling_price  INTEGER CHECK (selling_price > 0),
    gst_rate       INTEGER CHECK (gst_rate BETWEEN 0 AND 10000),
    schedule_type  TEXT REFERENCES schedule_rules (schedule_type),
    reorder_level  INTEGER CHECK (reorder_level >= 0),
    active         INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    created_at     TEXT NOT NULL,
    hsn_code       TEXT NOT NULL DEFAULT '',
    unit           TEXT NOT NULL DEFAULT 'Unit',
    CHECK (selling_price <= mrp),
    UNIQUE (name, company, pack_size)
);
INSERT INTO products_new SELECT id, name, company, pack_size, mrp, purchase_price, selling_price,
    gst_rate, schedule_type, reorder_level, active, created_at, hsn_code, unit FROM products;
DROP TABLE products;
ALTER TABLE products_new RENAME TO products;

-- A batch without an expiry date is kept in stock but cannot be sold.
-- mrp and selling_price are set only when they differ from the medicine.
-- loose_quantity is information from an import: loose units of an opened pack.
CREATE TABLE batches_new (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    product_id       INTEGER NOT NULL REFERENCES products (id),
    batch_no         TEXT NOT NULL COLLATE NOCASE,
    expiry_date      TEXT,
    purchase_price   INTEGER CHECK (purchase_price > 0),
    quantity_on_hand INTEGER NOT NULL DEFAULT 0 CHECK (quantity_on_hand >= 0),
    vendor           TEXT NOT NULL DEFAULT '',
    mrp              INTEGER CHECK (mrp > 0),
    selling_price    INTEGER CHECK (selling_price > 0),
    loose_quantity   INTEGER NOT NULL DEFAULT 0 CHECK (loose_quantity >= 0),
    CHECK (selling_price <= mrp),
    UNIQUE (product_id, batch_no)
);
INSERT INTO batches_new (id, product_id, batch_no, expiry_date, purchase_price,
    quantity_on_hand, vendor) SELECT id, product_id, batch_no, expiry_date, purchase_price,
    quantity_on_hand, vendor FROM batches;
DROP TABLE batches;
ALTER TABLE batches_new RENAME TO batches;
CREATE INDEX idx_batches_expiry ON batches (expiry_date);

CREATE TABLE bill_items_new (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    bill_id        INTEGER NOT NULL REFERENCES bills (id),
    batch_id       INTEGER NOT NULL REFERENCES batches (id),
    product_name   TEXT NOT NULL,
    quantity       INTEGER NOT NULL CHECK (quantity > 0),
    mrp            INTEGER,
    rate           INTEGER NOT NULL,
    discount       INTEGER NOT NULL CHECK (discount >= 0),
    gst_rate       INTEGER NOT NULL,
    taxable_amount INTEGER NOT NULL,
    gst_amount     INTEGER NOT NULL,
    amount         INTEGER NOT NULL CHECK (amount >= 0),
    purchase_price INTEGER,
    hsn_code       TEXT NOT NULL DEFAULT '',
    unit           TEXT NOT NULL DEFAULT 'Unit',
    CHECK (amount = quantity * rate - discount),
    CHECK (amount = taxable_amount + gst_amount)
);
INSERT INTO bill_items_new SELECT id, bill_id, batch_id, product_name, quantity, mrp, rate,
    discount, gst_rate, taxable_amount, gst_amount, amount, purchase_price, hsn_code, unit
    FROM bill_items;
DROP TABLE bill_items;
ALTER TABLE bill_items_new RENAME TO bill_items;
CREATE INDEX idx_bill_items_bill ON bill_items (bill_id);
CREATE INDEX idx_bill_items_batch ON bill_items (batch_id);

CREATE TRIGGER stock_ledger_apply AFTER INSERT ON stock_ledger
BEGIN
    UPDATE batches SET quantity_on_hand = quantity_on_hand + NEW.quantity
    WHERE id = NEW.batch_id;
END;

CREATE TRIGGER batches_start_empty BEFORE INSERT ON batches
WHEN NEW.quantity_on_hand <> 0
BEGIN SELECT RAISE(ABORT, 'a new batch must start empty'); END;

CREATE TRIGGER batches_match_ledger BEFORE UPDATE OF quantity_on_hand ON batches
WHEN NEW.quantity_on_hand <>
     (SELECT COALESCE(SUM(quantity), 0) FROM stock_ledger WHERE batch_id = NEW.id)
BEGIN SELECT RAISE(ABORT, 'stock can only change through the stock ledger'); END;

-- cost is NULL when the purchase price is not known.
CREATE VIEW sales_lines AS
SELECT b.bill_date AS happened_at, i.batch_id, i.quantity, i.amount, i.gst_amount,
       i.quantity * i.purchase_price AS cost, 0 AS is_return
FROM bill_items i JOIN bills b ON b.id = i.bill_id
UNION ALL
SELECT r.created_at, i.batch_id, -ri.quantity, -ri.amount, -ri.gst_amount,
       -ri.quantity * i.purchase_price, 1
FROM return_items ri
JOIN returns r ON r.id = ri.return_id
JOIN bill_items i ON i.id = ri.bill_item_id;

-- What a batch is sold for: its own prices, or else those of the medicine.
CREATE VIEW batch_prices AS
SELECT b.id AS batch_id,
       CASE WHEN COALESCE(b.mrp, b.selling_price) IS NULL THEN p.mrp ELSE b.mrp END AS mrp,
       CASE WHEN COALESCE(b.mrp, b.selling_price) IS NULL THEN COALESCE(p.selling_price, p.mrp)
            ELSE COALESCE(b.selling_price, b.mrp) END AS rate
FROM batches b JOIN products p ON p.id = b.product_id;

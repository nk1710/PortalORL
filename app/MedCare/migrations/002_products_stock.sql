-- Products, batches and the stock ledger.
-- Money columns hold paise. gst_rate holds hundredths of a percent (5% = 500).

-- Decides which schedule types need a doctor name and prescription on the bill.
CREATE TABLE schedule_rules (
    schedule_type         TEXT PRIMARY KEY COLLATE NOCASE,
    requires_prescription INTEGER NOT NULL CHECK (requires_prescription IN (0, 1))
);
INSERT INTO schedule_rules VALUES ('G', 0), ('H', 1), ('H1', 1), ('X', 1);

CREATE TABLE products (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    name           TEXT NOT NULL COLLATE NOCASE,
    company        TEXT NOT NULL DEFAULT '' COLLATE NOCASE,
    pack_size      TEXT NOT NULL DEFAULT '' COLLATE NOCASE,
    mrp            INTEGER NOT NULL CHECK (mrp > 0),
    purchase_price INTEGER NOT NULL CHECK (purchase_price > 0),
    selling_price  INTEGER NOT NULL CHECK (selling_price > 0),
    gst_rate       INTEGER NOT NULL CHECK (gst_rate BETWEEN 0 AND 10000),
    schedule_type  TEXT REFERENCES schedule_rules (schedule_type),
    reorder_level  INTEGER CHECK (reorder_level >= 0),
    active         INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    created_at     TEXT NOT NULL,
    CHECK (selling_price <= mrp),
    UNIQUE (name, company, pack_size)
);

-- purchase_price is the real cost of this batch and is used for profit.
CREATE TABLE batches (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    product_id       INTEGER NOT NULL REFERENCES products (id),
    batch_no         TEXT NOT NULL COLLATE NOCASE,
    expiry_date      TEXT NOT NULL,
    purchase_price   INTEGER NOT NULL CHECK (purchase_price > 0),
    quantity_on_hand INTEGER NOT NULL DEFAULT 0 CHECK (quantity_on_hand >= 0),
    UNIQUE (product_id, batch_no)
);
CREATE INDEX idx_batches_expiry ON batches (expiry_date);

CREATE TABLE stock_ledger (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    batch_id      INTEGER NOT NULL REFERENCES batches (id),
    movement_type TEXT NOT NULL CHECK (movement_type IN
                  ('PURCHASE', 'SALE', 'RETURN', 'ADJUSTMENT', 'EXPIRY_WRITE_OFF')),
    quantity      INTEGER NOT NULL CHECK (quantity <> 0),
    reference     TEXT NOT NULL DEFAULT '',
    created_at    TEXT NOT NULL,
    created_by    INTEGER NOT NULL
);
CREATE INDEX idx_ledger_batch ON stock_ledger (batch_id, quantity);

-- The ledger is the source of truth: it is append-only, and only the ledger can
-- change the cached quantity of a batch.
CREATE TRIGGER stock_ledger_apply AFTER INSERT ON stock_ledger
BEGIN
    UPDATE batches SET quantity_on_hand = quantity_on_hand + NEW.quantity
    WHERE id = NEW.batch_id;
END;

CREATE TRIGGER stock_ledger_no_update BEFORE UPDATE ON stock_ledger
BEGIN SELECT RAISE(ABORT, 'stock ledger entries cannot be changed'); END;

CREATE TRIGGER stock_ledger_no_delete BEFORE DELETE ON stock_ledger
BEGIN SELECT RAISE(ABORT, 'stock ledger entries cannot be deleted'); END;

CREATE TRIGGER batches_start_empty BEFORE INSERT ON batches
WHEN NEW.quantity_on_hand <> 0
BEGIN SELECT RAISE(ABORT, 'a new batch must start empty'); END;

CREATE TRIGGER batches_match_ledger BEFORE UPDATE OF quantity_on_hand ON batches
WHEN NEW.quantity_on_hand <>
     (SELECT COALESCE(SUM(quantity), 0) FROM stock_ledger WHERE batch_id = NEW.id)
BEGIN SELECT RAISE(ABORT, 'stock can only change through the stock ledger'); END;

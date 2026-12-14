-- Sale of loose tablets. Prices stay per pack. Stock is whole packs plus the loose
-- tablets of opened packs; both change only through the stock ledger.

DROP VIEW sales_lines;
DROP TRIGGER stock_ledger_apply;
DROP TRIGGER batches_match_ledger;
DROP TRIGGER batches_start_empty;

-- Tablets in one pack. NULL: not known yet, billing asks for it. 1: cannot be split.
ALTER TABLE products ADD COLUMN units_per_pack INTEGER CHECK (units_per_pack BETWEEN 1 AND 1000);

-- Opening a pack is one entry, such as -1 pack and +5 loose.
CREATE TABLE stock_ledger_new (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    batch_id      INTEGER NOT NULL REFERENCES batches (id),
    movement_type TEXT NOT NULL CHECK (movement_type IN
                  ('PURCHASE', 'SALE', 'RETURN', 'ADJUSTMENT', 'EXPIRY_WRITE_OFF')),
    quantity      INTEGER NOT NULL,
    loose         INTEGER NOT NULL DEFAULT 0,
    reference     TEXT NOT NULL DEFAULT '',
    created_at    TEXT NOT NULL,
    created_by    INTEGER NOT NULL,
    CHECK (quantity <> 0 OR loose <> 0)
);
INSERT INTO stock_ledger_new (id, batch_id, movement_type, quantity, reference, created_at, created_by)
SELECT id, batch_id, movement_type, quantity, reference, created_at, created_by FROM stock_ledger;
DROP TABLE stock_ledger;
ALTER TABLE stock_ledger_new RENAME TO stock_ledger;
CREATE INDEX idx_ledger_batch ON stock_ledger (batch_id, quantity, loose);

-- Loose units were only noted by imports until now.
INSERT INTO stock_ledger (batch_id, movement_type, quantity, loose, reference, created_at, created_by)
SELECT id, 'ADJUSTMENT', 0, loose_quantity, 'Loose units noted by an earlier import',
       strftime('%Y-%m-%d %H:%M:%S', 'now', '+330 minutes'), 0
FROM batches WHERE loose_quantity > 0;

CREATE TRIGGER stock_ledger_apply AFTER INSERT ON stock_ledger
BEGIN
    UPDATE batches SET quantity_on_hand = quantity_on_hand + NEW.quantity,
                       loose_quantity = loose_quantity + NEW.loose
    WHERE id = NEW.batch_id;
END;

CREATE TRIGGER stock_ledger_no_update BEFORE UPDATE ON stock_ledger
BEGIN SELECT RAISE(ABORT, 'stock ledger entries cannot be changed'); END;

CREATE TRIGGER stock_ledger_no_delete BEFORE DELETE ON stock_ledger
BEGIN SELECT RAISE(ABORT, 'stock ledger entries cannot be deleted'); END;

CREATE TRIGGER batches_start_empty BEFORE INSERT ON batches
WHEN NEW.quantity_on_hand <> 0 OR NEW.loose_quantity <> 0
BEGIN SELECT RAISE(ABORT, 'a new batch must start empty'); END;

CREATE TRIGGER batches_match_ledger BEFORE UPDATE OF quantity_on_hand, loose_quantity ON batches
WHEN NEW.quantity_on_hand <>
     (SELECT COALESCE(SUM(quantity), 0) FROM stock_ledger WHERE batch_id = NEW.id)
  OR NEW.loose_quantity <>
     (SELECT COALESCE(SUM(loose), 0) FROM stock_ledger WHERE batch_id = NEW.id)
BEGIN SELECT RAISE(ABORT, 'stock can only change through the stock ledger'); END;

-- mrp, rate and purchase_price are always per pack. pack_units is 1 for whole packs.
-- For loose tablets it is the number in a pack, and quantity counts tablets.
CREATE TABLE bill_items_new (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    bill_id        INTEGER NOT NULL REFERENCES bills (id),
    batch_id       INTEGER NOT NULL REFERENCES batches (id),
    product_name   TEXT NOT NULL,
    quantity       INTEGER NOT NULL CHECK (quantity > 0),
    pack_units     INTEGER NOT NULL DEFAULT 1 CHECK (pack_units >= 1),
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
    CHECK (amount = (2 * quantity * rate + pack_units) / (2 * pack_units) - discount),
    CHECK (amount = taxable_amount + gst_amount)
);
INSERT INTO bill_items_new (id, bill_id, batch_id, product_name, quantity, mrp, rate, discount, gst_rate,
                            taxable_amount, gst_amount, amount, purchase_price, hsn_code, unit)
SELECT id, bill_id, batch_id, product_name, quantity, mrp, rate, discount, gst_rate,
       taxable_amount, gst_amount, amount, purchase_price, hsn_code, unit FROM bill_items;
DROP TABLE bill_items;
ALTER TABLE bill_items_new RENAME TO bill_items;
CREATE INDEX idx_bill_items_bill ON bill_items (bill_id);
CREATE INDEX idx_bill_items_batch ON bill_items (batch_id);

-- quantity counts whole packs and loose counts tablets; packs is both together.
-- cost is NULL when the purchase price is not known.
CREATE VIEW sales_lines AS
SELECT b.bill_date AS happened_at, i.batch_id,
       CASE WHEN i.pack_units = 1 THEN i.quantity ELSE 0 END AS quantity,
       CASE WHEN i.pack_units = 1 THEN 0 ELSE i.quantity END AS loose,
       1.0 * i.quantity / i.pack_units AS packs, i.amount, i.gst_amount,
       (2 * i.quantity * i.purchase_price + i.pack_units) / (2 * i.pack_units) AS cost, 0 AS is_return
FROM bill_items i JOIN bills b ON b.id = i.bill_id
UNION ALL
SELECT r.created_at, i.batch_id,
       CASE WHEN i.pack_units = 1 THEN -ri.quantity ELSE 0 END,
       CASE WHEN i.pack_units = 1 THEN 0 ELSE -ri.quantity END,
       -1.0 * ri.quantity / i.pack_units, -ri.amount, -ri.gst_amount,
       -((2 * ri.quantity * i.purchase_price + i.pack_units) / (2 * i.pack_units)), 1
FROM return_items ri
JOIN returns r ON r.id = ri.return_id
JOIN bill_items i ON i.id = ri.bill_item_id;

-- Value of the stock of a batch. Loose tablets have no value until the pack size is known.
CREATE VIEW batch_values AS
SELECT b.id AS batch_id,
       b.quantity_on_hand * b.purchase_price + COALESCE((2 * b.loose_quantity * b.purchase_price
           + p.units_per_pack) / (2 * p.units_per_pack), 0) AS cost_value,
       b.quantity_on_hand * v.mrp + COALESCE((2 * b.loose_quantity * v.mrp
           + p.units_per_pack) / (2 * p.units_per_pack), 0) AS mrp_value
FROM batches b JOIN products p ON p.id = b.product_id JOIN batch_prices v ON v.batch_id = b.id;

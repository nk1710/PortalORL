-- Data for the hospital report formats: HSN code, unit, vendor, bill type,
-- patient number, rounding to whole rupees, credit bills and their payments.

ALTER TABLE products ADD COLUMN hsn_code TEXT NOT NULL DEFAULT '';
ALTER TABLE products ADD COLUMN unit TEXT NOT NULL DEFAULT 'Unit';
ALTER TABLE batches ADD COLUMN vendor TEXT NOT NULL DEFAULT '';
UPDATE batches SET vendor = COALESCE((
    SELECT p.supplier FROM purchase_items i JOIN purchases p ON p.id = i.purchase_id
    WHERE i.product_id = batches.product_id AND i.batch_no = batches.batch_no COLLATE NOCASE
    ORDER BY p.id DESC LIMIT 1), '');
ALTER TABLE bill_items ADD COLUMN hsn_code TEXT NOT NULL DEFAULT '';
ALTER TABLE bill_items ADD COLUMN unit TEXT NOT NULL DEFAULT 'Unit';

-- SQLite cannot change a CHECK, so the bills table is rebuilt. The view is
-- dropped first because it refers to the table, and is created again unchanged.
DROP VIEW sales_lines;

-- total is what the customer has to pay, rounded to whole rupees by round_off.
CREATE TABLE bills_new (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    bill_no          TEXT NOT NULL UNIQUE,
    request_token    TEXT NOT NULL UNIQUE,
    customer_id      INTEGER REFERENCES customers (id),
    bill_date        TEXT NOT NULL,
    bill_type        TEXT NOT NULL DEFAULT '' CHECK (bill_type IN ('', 'OPD', 'IPD', 'Day Care')),
    patient_no       TEXT NOT NULL DEFAULT '',
    subtotal         INTEGER NOT NULL CHECK (subtotal >= 0),
    discount         INTEGER NOT NULL CHECK (discount BETWEEN 0 AND subtotal),
    gst_total        INTEGER NOT NULL CHECK (gst_total >= 0),
    round_off        INTEGER NOT NULL DEFAULT 0 CHECK (round_off BETWEEN -50 AND 50),
    total            INTEGER NOT NULL,
    payment_mode     TEXT NOT NULL CHECK (payment_mode IN ('CASH', 'UPI', 'CARD', 'CREDIT')),
    doctor_name      TEXT NOT NULL DEFAULT '',
    prescription_ref TEXT NOT NULL DEFAULT '',
    created_by       INTEGER NOT NULL REFERENCES users (id),
    CHECK (total = subtotal - discount + round_off)
);
INSERT INTO bills_new (id, bill_no, request_token, customer_id, bill_date, subtotal, discount,
                       gst_total, total, payment_mode, doctor_name, prescription_ref, created_by)
SELECT id, bill_no, request_token, customer_id, bill_date, subtotal, discount,
       gst_total, total, payment_mode, doctor_name, prescription_ref, created_by FROM bills;
DROP TABLE bills;
ALTER TABLE bills_new RENAME TO bills;
CREATE INDEX idx_bills_date ON bills (bill_date);
CREATE INDEX idx_bills_customer ON bills (customer_id);

-- Money received. A normal bill has one row; a credit bill gets rows later.
CREATE TABLE payments (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    bill_id      INTEGER NOT NULL REFERENCES bills (id),
    amount       INTEGER NOT NULL CHECK (amount > 0),
    payment_mode TEXT NOT NULL CHECK (payment_mode IN ('CASH', 'UPI', 'CARD')),
    created_at   TEXT NOT NULL,
    created_by   INTEGER NOT NULL REFERENCES users (id)
);
CREATE INDEX idx_payments_bill ON payments (bill_id);
INSERT INTO payments (bill_id, amount, payment_mode, created_at, created_by)
SELECT id, total, payment_mode, bill_date, created_by FROM bills WHERE total > 0;

-- The part of a refund handed back in cash. The rest reduced an unpaid credit bill.
ALTER TABLE returns ADD COLUMN cash_refund INTEGER NOT NULL DEFAULT 0;
UPDATE returns SET cash_refund = refund_total;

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

CREATE VIEW bill_balances AS
SELECT b.id AS bill_id, COALESCE(p.paid, 0) AS paid,
       b.total - COALESCE(p.paid, 0) - COALESCE(r.reduced, 0) AS due
FROM bills b
LEFT JOIN (SELECT bill_id, SUM(amount) AS paid FROM payments GROUP BY bill_id) p
       ON p.bill_id = b.id
LEFT JOIN (SELECT bill_id, SUM(refund_total - cash_refund) AS reduced FROM returns
           GROUP BY bill_id) r ON r.bill_id = b.id;

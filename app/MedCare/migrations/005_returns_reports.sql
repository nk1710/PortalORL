-- Customer returns, and one view that all sales figures are based on.

CREATE TABLE returns (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    bill_id      INTEGER NOT NULL REFERENCES bills (id),
    refund_total INTEGER NOT NULL CHECK (refund_total >= 0),
    reason       TEXT NOT NULL,
    created_at   TEXT NOT NULL,
    created_by   INTEGER NOT NULL REFERENCES users (id)
);
CREATE INDEX idx_returns_bill ON returns (bill_id);
CREATE INDEX idx_returns_created ON returns (created_at);

CREATE TABLE return_items (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    return_id      INTEGER NOT NULL REFERENCES returns (id),
    bill_item_id   INTEGER NOT NULL REFERENCES bill_items (id),
    quantity       INTEGER NOT NULL CHECK (quantity > 0),
    taxable_amount INTEGER NOT NULL,
    gst_amount     INTEGER NOT NULL,
    amount         INTEGER NOT NULL CHECK (amount >= 0),
    CHECK (amount = taxable_amount + gst_amount)
);
CREATE INDEX idx_return_items_bill_item ON return_items (bill_item_id);

-- Sales are positive and returns negative, each on the day it happened.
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

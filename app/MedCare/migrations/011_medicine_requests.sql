-- Changes of medicines by staff, which wait until a manager or an admin approves them.
-- data is JSON with the old and the new values. batch_id is set when only the expiry date of a batch was missing.
CREATE TABLE medicine_requests (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    product_id  INTEGER NOT NULL REFERENCES products (id),
    batch_id    INTEGER REFERENCES batches (id),
    data        TEXT NOT NULL,
    reason      TEXT NOT NULL DEFAULT '',
    status      TEXT NOT NULL CHECK (status IN ('PENDING', 'APPROVED', 'REJECTED')),
    created_at  TEXT NOT NULL,
    created_by  INTEGER NOT NULL REFERENCES users (id),
    decided_at  TEXT,
    decided_by  INTEGER REFERENCES users (id),
    answer      TEXT NOT NULL DEFAULT ''
);
CREATE INDEX idx_medicine_requests_product ON medicine_requests (product_id);
CREATE INDEX idx_medicine_requests_pending ON medicine_requests (status) WHERE status = 'PENDING';

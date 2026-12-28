-- Attendance that employees mark themselves on the phone, with the place where they were.
-- A punch at the office counts at once. A remote one waits for an admin.
-- distance and accuracy are in metres. radius is the one that was valid at that time.
CREATE TABLE mobile_punches (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    employee_id INTEGER NOT NULL REFERENCES employees (id),
    at          TEXT NOT NULL,
    kind        TEXT NOT NULL CHECK (kind IN ('IN', 'OUT')),
    place       TEXT NOT NULL CHECK (place IN ('OFFICE', 'REMOTE')),
    latitude    REAL NOT NULL,
    longitude   REAL NOT NULL,
    accuracy    INTEGER NOT NULL,
    distance    INTEGER NOT NULL,
    status      TEXT NOT NULL CHECK (status IN ('PENDING', 'APPROVED', 'REJECTED')),
    decided_by  TEXT NOT NULL DEFAULT '',
    decided_at  TEXT,
    note        TEXT NOT NULL DEFAULT ''
);
CREATE INDEX idx_mobile_punches ON mobile_punches (employee_id, at);
CREATE INDEX idx_mobile_punches_at ON mobile_punches (at);
CREATE INDEX idx_mobile_punches_status ON mobile_punches (status);

-- The punches that count are also in the table punches, like those of the machine. They belong to this one import.
ALTER TABLE punch_imports ADD COLUMN is_mobile INTEGER NOT NULL DEFAULT 0;
INSERT INTO punch_imports (file_name, username, created_at, is_mobile)
    VALUES ('Marked on the phone', 'system', datetime('now', 'localtime'), 1);

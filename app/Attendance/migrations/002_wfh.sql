-- Allow a day to be marked "Work from home" (WFH): a full paid working day without a punch.
-- SQLite cannot change a CHECK constraint in place, so the corrections table is rebuilt.

CREATE TABLE corrections_new (
    employee_id INTEGER NOT NULL REFERENCES employees (id),
    day         TEXT NOT NULL,
    status      TEXT NOT NULL CHECK (status IN ('TIMES', 'P', 'HD', 'A', 'WO', 'WFH')),
    in_time     TEXT,
    out_time    TEXT,
    reason      TEXT NOT NULL,
    username    TEXT NOT NULL,
    created_at  TEXT NOT NULL,
    PRIMARY KEY (employee_id, day),
    CHECK (status <> 'TIMES' OR (in_time IS NOT NULL AND out_time IS NOT NULL))
);
INSERT INTO corrections_new SELECT * FROM corrections;
DROP TABLE corrections;
ALTER TABLE corrections_new RENAME TO corrections;

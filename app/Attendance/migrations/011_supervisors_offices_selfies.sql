-- Supervisors, more than one office, and selfies.

-- Who decides about the requests and remote punches of somebody. Without one, only the admins do.
ALTER TABLE employees ADD COLUMN supervisor_id INTEGER REFERENCES employees (id);
CREATE INDEX idx_employees_supervisor ON employees (supervisor_id);

-- Places where the attendance on the phone counts at once. radius is in metres.
CREATE TABLE offices (
    id        INTEGER PRIMARY KEY AUTOINCREMENT,
    name      TEXT NOT NULL UNIQUE COLLATE NOCASE,
    latitude  REAL NOT NULL,
    longitude REAL NOT NULL,
    radius    INTEGER NOT NULL
);

-- The first office was in the settings. The places of the others are those of Google Maps in January 2027.
INSERT INTO offices (name, latitude, longitude, radius) VALUES (
    COALESCE((SELECT value FROM settings WHERE key = 'office_name'), 'ORL International Hospital, Jasola'),
    CAST(COALESCE((SELECT value FROM settings WHERE key = 'office_latitude'), '28.5407197') AS REAL),
    CAST(COALESCE((SELECT value FROM settings WHERE key = 'office_longitude'), '77.295892') AS REAL),
    CAST(COALESCE((SELECT value FROM settings WHERE key = 'office_radius'), '100') AS INTEGER));
INSERT OR IGNORE INTO offices (name, latitude, longitude, radius) VALUES
    ('ORL International Clinic, CR Park', 28.5403448, 77.2470572, 100),
    ('ENT & Gynae Clinic, Arjun Nagar', 28.5600421, 77.1999758, 100),
    ('ORL International Hospital, Palwal', 28.1392497, 77.3236766, 100);

-- office: the one that was nearest. selfie: a file in the folder attendance/selfies of the data, empty after it was deleted.
ALTER TABLE mobile_punches ADD COLUMN office TEXT NOT NULL DEFAULT '';
ALTER TABLE mobile_punches ADD COLUMN selfie TEXT NOT NULL DEFAULT '';
UPDATE mobile_punches SET office = (SELECT name FROM offices WHERE id = 1);
DELETE FROM settings WHERE key IN ('office_name', 'office_latitude', 'office_longitude', 'office_radius');

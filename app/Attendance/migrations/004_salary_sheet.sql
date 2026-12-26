-- Days and overtime from the salary sheet of the hospital, as JSON, or an empty text.
ALTER TABLE payslips ADD COLUMN sheet TEXT NOT NULL DEFAULT '';

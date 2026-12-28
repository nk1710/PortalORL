-- How many days off somebody has in a month. NULL means as many as the month has Sundays.
-- It replaces weekly_offs, which stays but is not read any more.
ALTER TABLE employees ADD COLUMN monthly_offs INTEGER CHECK (monthly_offs BETWEEN 0 AND 31);
UPDATE employees SET monthly_offs = weekly_offs * 4 WHERE weekly_offs <> 1;

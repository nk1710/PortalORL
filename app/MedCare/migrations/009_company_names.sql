-- Palwal is ORL International Pharmacy; Arjun Nagar and CR Park are ORL International Clinic.
-- Names that were typed in stay as they are.
UPDATE settings SET value = REPLACE(value, 'ORL International Hospital', 'ORL International Clinic')
WHERE key = 'store_name' AND (value LIKE '%Arjun Nagar%' OR value LIKE '%CR Park%');
UPDATE settings SET value = REPLACE(value, 'ORL International Hospital', 'ORL International Pharmacy')
WHERE key = 'store_name';

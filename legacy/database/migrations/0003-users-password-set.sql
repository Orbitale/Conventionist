-- QUIRKS-1 Q-07 (PO decision): accounts created by the public forms (submit an activity, register
-- as attendee) for an unknown e-mail, and accounts created by an admin without a password, have NO
-- password until their owner sets one (verification link in "set password" mode, or a password
-- reset). They are marked explicitly instead of storing an unusable value:
-- `password_set = 0` and `password = ''` (never a valid scrypt hash, so nobody can log in).
ALTER TABLE users ADD COLUMN password_set INTEGER NOT NULL DEFAULT 1;

-- Accounts auto-created before this migration stored the unusable password `!` (OQ-019). The
-- built-in local administrator of the tauri/demo targets also has `!` but never logs in: it keeps
-- `password_set = 1`.
UPDATE users SET password_set = 0, password = ''
WHERE password = '!' AND id <> '00000000-0000-4000-8000-000000000001';

-- Web target only (SPEC D-5, AUTH-011): server-side "reset session" of the password reset flow,
-- port of the legacy ResetPasswordBundle session storage. Opening the e-mail link
-- `/password/reset/{token}` stores the token here and redirects to the URL without it; the browser
-- only keeps an opaque HttpOnly cookie (`conventionist_reset`).
-- `id` = SHA-256 of the cookie value; the token is kept as `selector` + `hashed_token`
-- (SHA-256 of the verifier, same encoding as reset_password_requests), never in clear.
-- Short-lived (15 minutes), deleted once the password is changed.
CREATE TABLE password_reset_sessions (
    id           TEXT NOT NULL PRIMARY KEY,
    selector     TEXT NOT NULL,
    hashed_token TEXT NOT NULL,
    created_at   TEXT NOT NULL,
    expires_at   TEXT NOT NULL
);
CREATE INDEX password_reset_sessions_expires_at ON password_reset_sessions (expires_at);

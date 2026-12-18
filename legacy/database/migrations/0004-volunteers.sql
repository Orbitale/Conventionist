-- Volunteer management (docs/VOLUNTEERS.md, section C.1). Append-only: never edit once committed.
-- Conventions of 0001-init.sql: UUID TEXT keys, `YYYY-MM-DD HH:MM:SS` datetimes, booleans 0/1,
-- JSON as TEXT. Relations without ON DELETE prevent deleting a parent that still has children.

-- V-01: volunteer registration is closed by default.
ALTER TABLE events ADD COLUMN allow_volunteer_registration INTEGER NOT NULL DEFAULT 0;

CREATE TABLE volunteer_teams (
    id          TEXT NOT NULL PRIMARY KEY,
    event_id    TEXT NOT NULL REFERENCES events (id),
    name        TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    color       TEXT          DEFAULT NULL,
    created_at  TEXT NOT NULL,
    updated_at  TEXT NOT NULL
);
CREATE INDEX volunteer_teams_event_id ON volunteer_teams (event_id);

CREATE TABLE volunteer_team_leads (
    team_id TEXT NOT NULL REFERENCES volunteer_teams (id) ON DELETE CASCADE,
    user_id TEXT NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    PRIMARY KEY (team_id, user_id)
);
CREATE INDEX volunteer_team_leads_user_id ON volunteer_team_leads (user_id);

CREATE TABLE volunteer_posts (
    id              TEXT NOT NULL PRIMARY KEY,
    team_id         TEXT NOT NULL REFERENCES volunteer_teams (id),
    name            TEXT NOT NULL,
    instructions    TEXT NOT NULL DEFAULT '',
    required_skills TEXT NOT NULL DEFAULT '[]',
    booth_id        TEXT          DEFAULT NULL REFERENCES booths (id),
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL
);
CREATE INDEX volunteer_posts_team_id ON volunteer_posts (team_id);
CREATE INDEX volunteer_posts_booth_id ON volunteer_posts (booth_id);

CREATE TABLE volunteer_shifts (
    id              TEXT    NOT NULL PRIMARY KEY,
    post_id         TEXT    NOT NULL REFERENCES volunteer_posts (id),
    time_slot_id    TEXT             DEFAULT NULL REFERENCES time_slots (id),
    starts_at       TEXT    NOT NULL,
    ends_at         TEXT    NOT NULL,
    min_volunteers  INTEGER NOT NULL DEFAULT 1,
    max_volunteers  INTEGER          DEFAULT NULL,
    is_open         INTEGER NOT NULL DEFAULT 1,
    created_at      TEXT    NOT NULL,
    updated_at      TEXT    NOT NULL
);
CREATE INDEX volunteer_shifts_post_id ON volunteer_shifts (post_id);
CREATE INDEX volunteer_shifts_time_slot_id ON volunteer_shifts (time_slot_id);

CREATE TABLE volunteers (
    id         TEXT NOT NULL PRIMARY KEY,
    event_id   TEXT NOT NULL REFERENCES events (id),
    user_id    TEXT          DEFAULT NULL REFERENCES users (id),
    name       TEXT NOT NULL,
    email      TEXT          DEFAULT NULL,
    phone      TEXT          DEFAULT NULL,
    skills     TEXT NOT NULL DEFAULT '[]',
    message    TEXT NOT NULL DEFAULT '',
    notes      TEXT NOT NULL DEFAULT '',
    status     TEXT NOT NULL DEFAULT 'pending'
        CHECK (status IN ('pending', 'accepted', 'rejected', 'withdrawn')),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX volunteers_event_id ON volunteers (event_id);
CREATE UNIQUE INDEX volunteers_event_user_unique ON volunteers (event_id, user_id);

CREATE TABLE volunteer_team_preferences (
    volunteer_id TEXT NOT NULL REFERENCES volunteers (id) ON DELETE CASCADE,
    team_id      TEXT NOT NULL REFERENCES volunteer_teams (id) ON DELETE CASCADE,
    PRIMARY KEY (volunteer_id, team_id)
);

CREATE TABLE volunteer_availabilities (
    id           TEXT NOT NULL PRIMARY KEY,
    volunteer_id TEXT NOT NULL REFERENCES volunteers (id) ON DELETE CASCADE,
    starts_at    TEXT NOT NULL,
    ends_at      TEXT NOT NULL
);
CREATE INDEX volunteer_availabilities_volunteer_id ON volunteer_availabilities (volunteer_id);

CREATE TABLE volunteer_assignments (
    id             TEXT NOT NULL PRIMARY KEY,
    shift_id       TEXT NOT NULL REFERENCES volunteer_shifts (id),
    volunteer_id   TEXT NOT NULL REFERENCES volunteers (id) ON DELETE CASCADE,
    status         TEXT NOT NULL DEFAULT 'confirmed'
        CHECK (status IN ('confirmed', 'waitlisted')),
    checked_in_at  TEXT          DEFAULT NULL,
    checked_out_at TEXT          DEFAULT NULL,
    no_show        INTEGER NOT NULL DEFAULT 0,
    created_at     TEXT NOT NULL,
    updated_at     TEXT NOT NULL
);
CREATE UNIQUE INDEX volunteer_assignments_unique ON volunteer_assignments (shift_id, volunteer_id);
CREATE INDEX volunteer_assignments_volunteer_id ON volunteer_assignments (volunteer_id);

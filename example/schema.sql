CREATE TABLE pages (
    id INTEGER PRIMARY KEY,
    slug TEXT NOT NULL UNIQUE,
    revision INTEGER NOT NULL
);

-- Keep each request receipt at least as long as a caller can retry.
CREATE TABLE edits (
    request_id TEXT PRIMARY KEY NOT NULL,
    page_id INTEGER NOT NULL,
    base_revision INTEGER NOT NULL,
    new_slug TEXT NOT NULL
);

-- A failure in one destination must not acknowledge the other.
CREATE TABLE outbox (
    request_id TEXT NOT NULL REFERENCES edits (request_id),
    destination TEXT NOT NULL,
    payload TEXT NOT NULL,
    sent INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (request_id, destination)
);

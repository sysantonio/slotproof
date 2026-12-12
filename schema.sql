CREATE EXTENSION IF NOT EXISTS btree_gist;

CREATE TABLE slotproof_reservations (
    tenant      text NOT NULL CHECK (length(tenant) BETWEEN 1 AND 128),
    request_key text NOT NULL CHECK (length(request_key) BETWEEN 1 AND 128),
    resource    text NOT NULL CHECK (length(resource) BETWEEN 1 AND 128),
    starts_at   timestamptz NOT NULL,
    ends_at     timestamptz NOT NULL,
    state       text NOT NULL CHECK (state IN ('booked', 'unavailable', 'cancelled')),
    PRIMARY KEY (tenant, request_key),
    CHECK (isfinite(starts_at) AND isfinite(ends_at) AND starts_at < ends_at),
    CONSTRAINT slotproof_no_overlap EXCLUDE USING gist (
        tenant WITH =,
        resource WITH =,
        tstzrange(starts_at, ends_at, '[)') WITH &&
    ) WHERE (state = 'booked')
);

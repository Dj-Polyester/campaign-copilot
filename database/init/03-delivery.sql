-- Keep operational tables outside the public segment-query schema.
BEGIN;
CREATE SCHEMA IF NOT EXISTS delivery;

DROP TABLE IF EXISTS delivery.mock_inbox;
DROP TABLE IF EXISTS delivery.jobs;
DROP TABLE IF EXISTS delivery.channel_clock;

CREATE TABLE delivery.jobs (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    campaign_id bigint NOT NULL REFERENCES public.campaigns,
    user_id bigint NOT NULL REFERENCES public.users,
    channel text NOT NULL CHECK (channel IN ('sms','email')),
    subject text CHECK (subject IS NULL OR (channel = 'email' AND char_length(subject) <= 80)),
    message text NOT NULL CHECK (message <> '' AND (channel <> 'sms' OR char_length(message) <= 160)),
    status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','sent','skipped','failed')),
    attempts integer NOT NULL DEFAULT 0,
    available_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (campaign_id, user_id, channel)
);
CREATE INDEX IF NOT EXISTS jobs_pending_idx ON delivery.jobs (channel, available_at, id) WHERE status = 'pending';
CREATE TABLE delivery.channel_clock (
    channel text PRIMARY KEY,
    last_attempt timestamptz NOT NULL DEFAULT '-infinity'
);
INSERT INTO delivery.channel_clock(channel) VALUES ('sms'), ('email') ON CONFLICT DO NOTHING;
CREATE TABLE delivery.mock_inbox (
    job_id bigint PRIMARY KEY REFERENCES delivery.jobs,
    recipient text NOT NULL,
    subject text,
    message text NOT NULL,
    received_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
COMMIT;

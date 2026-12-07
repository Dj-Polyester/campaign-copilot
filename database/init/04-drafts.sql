CREATE TABLE IF NOT EXISTS public.campaign_drafts (
    id uuid PRIMARY KEY,
    brief text NOT NULL,
    proposal jsonb NOT NULL,
    campaign_id bigint UNIQUE REFERENCES public.campaigns(id),
    created_at timestamptz NOT NULL DEFAULT now()
);

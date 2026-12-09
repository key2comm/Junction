-- softswitch_account_lines(): how many calls a customer may have up at once,
-- in (on its DIDs) and out together: Max concurrent calls plus its burstable
-- lines. NULL: no limit (no Max concurrent calls; burstable lines don't apply).
-- Counted by FreeSWITCH (route.lua, lcr.lua) and Kamailio (softswitch_edge_limits).
CREATE OR REPLACE FUNCTION softswitch_account_lines(p_account bigint)
RETURNS integer
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT a.max_channels + coalesce(a.burst_channels, 0) FROM accounts a WHERE a.id = p_account
$$;
REVOKE ALL ON FUNCTION softswitch_account_lines(bigint) FROM PUBLIC;

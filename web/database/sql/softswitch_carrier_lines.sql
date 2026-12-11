-- Bi-directional carrier lines: one limit on a carrier's calls in (to its
-- DIDs) and out (calls we send it) together, kept on the carrier's routing
-- record (its oldest trunk, like max_inbound). FreeSWITCH counts both in the
-- hash softswitch_carrier_total <carrier account>, Kamailio in the counter
-- carrier_total:<carrier account>.

-- The combined limit for calls in from a carrier (all of it: calls in can't go
-- anywhere else). NULL: no combined limit.
CREATE OR REPLACE FUNCTION softswitch_carrier_total(p_account bigint)
RETURNS integer
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT t.max_total FROM trunks t WHERE t.account_id = p_account ORDER BY t.id LIMIT 1
$$;
REVOKE ALL ON FUNCTION softswitch_carrier_total(bigint) FROM PUBLIC;

-- For the trunks a call out may use (lcr.lua): each one's carrier and, when it
-- has a combined limit, how many calls may be up before calls out move on to
-- the next carrier: the limit less the lines kept for calls in.
CREATE OR REPLACE FUNCTION softswitch_carrier_lines(p_trunks bigint[])
RETURNS TABLE (trunk_id bigint, carrier_id bigint, max_total integer, out_limit integer)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT t.id, t.account_id, c.max_total, greatest(c.max_total - c.inbound_reserve, 0)
    FROM trunks t
    JOIN LATERAL (SELECT x.max_total, x.inbound_reserve FROM trunks x WHERE x.account_id = t.account_id ORDER BY x.id LIMIT 1) c ON true
    WHERE t.id = ANY (p_trunks) AND c.max_total IS NOT NULL
$$;
REVOKE ALL ON FUNCTION softswitch_carrier_lines(bigint[]) FROM PUBLIC;

-- FreeSWITCH found a carrier's lines full: a call out moved to the next
-- carrier ('out'), or a call in was refused ('in'). Read by the alert
-- "Carrier lines full" (Alerts), which emails the alert address.
CREATE OR REPLACE FUNCTION softswitch_carrier_full(p_account bigint, p_direction text, p_calls integer)
RETURNS void
LANGUAGE sql VOLATILE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    INSERT INTO carrier_overflows (account_id, direction, calls, max_total, last_at)
    SELECT p_account, p_direction, greatest(p_calls, 0), softswitch_carrier_total(p_account), now()
    WHERE p_direction IN ('in', 'out') AND softswitch_carrier_total(p_account) IS NOT NULL
    ON CONFLICT (account_id, direction) DO UPDATE
        SET calls = EXCLUDED.calls, max_total = EXCLUDED.max_total, last_at = EXCLUDED.last_at
$$;
REVOKE ALL ON FUNCTION softswitch_carrier_full(bigint, text, integer) FROM PUBLIC;

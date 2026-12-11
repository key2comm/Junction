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
-- has a combined limit: out_limit, the calls up at which new calls out are
-- diverted to other carriers (85% of 100: 85); resume_at, below which they
-- come back (50% of 100: 50); and whether they are being diverted now.
CREATE OR REPLACE FUNCTION softswitch_carrier_lines(p_trunks bigint[])
RETURNS TABLE (trunk_id bigint, carrier_id bigint, max_total integer, out_limit integer, resume_at numeric, diverting boolean)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT t.id, t.account_id, c.max_total,
           floor(c.max_total * least(c.divert_at_pct, 100) / 100.0)::integer,
           round(c.max_total * least(c.resume_below_pct, c.divert_at_pct, 100) / 100.0, 2),
           EXISTS (SELECT 1 FROM carrier_overflows o WHERE o.account_id = t.account_id AND o.direction = 'out' AND o.active)
    FROM trunks t
    JOIN LATERAL (SELECT x.max_total, x.divert_at_pct, x.resume_below_pct FROM trunks x
                  WHERE x.account_id = t.account_id ORDER BY x.id LIMIT 1) c ON true
    WHERE t.id = ANY (p_trunks) AND c.max_total IS NOT NULL
$$;
REVOKE ALL ON FUNCTION softswitch_carrier_lines(bigint[]) FROM PUBLIC;

-- A carrier's lines reached the point of diverting calls out ('out': diverted
-- from now on, until softswitch_carrier_normal()), or a call in was refused
-- because all of them were in use ('in'). Read by the alert "Carrier lines
-- full" (Alerts), which emails the alert address.
CREATE OR REPLACE FUNCTION softswitch_carrier_full(p_account bigint, p_direction text, p_calls integer)
RETURNS void
LANGUAGE sql VOLATILE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    INSERT INTO carrier_overflows AS o (account_id, direction, active, calls, max_total, started_at, last_at)
    SELECT p_account, p_direction, true, greatest(p_calls, 0), softswitch_carrier_total(p_account), now(), now()
    WHERE p_direction IN ('in', 'out') AND softswitch_carrier_total(p_account) IS NOT NULL
    ON CONFLICT (account_id, direction) DO UPDATE
        SET calls = EXCLUDED.calls, max_total = EXCLUDED.max_total, last_at = EXCLUDED.last_at, active = true,
            started_at = CASE WHEN o.active THEN o.started_at ELSE EXCLUDED.started_at END
$$;
REVOKE ALL ON FUNCTION softswitch_carrier_full(bigint, text, integer) FROM PUBLIC;

-- Calls up on a diverting carrier fell below its resume point: calls out go
-- to it as usual again (and the alert resolves).
CREATE OR REPLACE FUNCTION softswitch_carrier_normal(p_account bigint, p_calls integer)
RETURNS void
LANGUAGE sql VOLATILE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    UPDATE carrier_overflows SET active = false, calls = greatest(p_calls, 0), last_at = now()
    WHERE account_id = p_account AND direction = 'out' AND active
$$;
REVOKE ALL ON FUNCTION softswitch_carrier_normal(bigint, integer) FROM PUBLIC;

-- Overflow (lcr.lua): calls out were diverted from a carrier (its
-- bi-directional lines) and the usual route didn't complete the call. The customer's routing plan's other
-- carriers with a rate for the number, at any cost (a loss is accepted, so
-- that the diverted carrier's lines stay free for calls in), cheapest first,
-- skipping the trunks already tried. Routes for any matching prefix count, the
-- longest first per trunk. Rows as softswitch_route()'s for lcr.lua; funds were
-- already checked and reserved by softswitch_route().
CREATE OR REPLACE FUNCTION softswitch_overflow_route(p_account bigint, p_number text, p_exclude bigint[], p_at timestamptz DEFAULT now())
RETURNS TABLE (attempt integer, trunk_id bigint, gateway_id bigint, gateway_name text, dial_number text,
               buy_rate_id bigint, buy_prefix text, buy_rate numeric, trunk_max_channels integer)
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    plan routing_plans%ROWTYPE;
    num text;
    prefixes text[];
BEGIN
    SELECT p.* INTO plan FROM accounts a JOIN routing_plans p ON p.id = a.routing_plan_id WHERE a.id = p_account;
    IF NOT FOUND THEN
        RETURN;
    END IF;
    num := regexp_replace(coalesce(p_number, ''), '\D', '', 'g');
    IF num = '' OR length(num) > 32 THEN
        RETURN;
    END IF;
    prefixes := ARRAY(SELECT left(num, n) FROM generate_series(length(num), 1, -1) AS n);
    IF num IN ('211', '311', '411', '511', '611', '711', '811', '911', '933', '988') THEN
        prefixes := ARRAY[num];
    END IF;

    RETURN QUERY
    WITH cand AS (
        SELECT DISTINCT ON (t.id) t.id AS trunk_id, t.tech_prefix, t.strip_digits, t.max_channels,
               rule.id AS rule_id, rule.cut_digits, rule.add_digits,
               br.id AS buy_rate_id, br.prefix AS buy_prefix, br.rate AS buy_rate
        FROM routing_plan_routes rr
        JOIN trunks t ON t.id = rr.trunk_id
        JOIN LATERAL (
            SELECT x.id, x.prefix, x.rate FROM rates x
            WHERE x.rate_deck_id = t.rate_deck_id AND x.prefix = ANY (prefixes)
              AND x.effective_from <= p_at AND (x.effective_to IS NULL OR x.effective_to > p_at)
            ORDER BY length(x.prefix) DESC, x.effective_from DESC
            LIMIT 1
        ) br ON true
        LEFT JOIN LATERAL (
            SELECT cr.id, cr.cut_digits, cr.add_digits FROM carrier_rules cr
            WHERE cr.trunk_id = t.id AND cr.enabled
              AND left(num, length(cr.cut_digits)) = cr.cut_digits
              AND (cr.min_length IS NULL OR length(num) >= cr.min_length)
              AND (cr.max_length IS NULL OR length(num) <= cr.max_length)
            ORDER BY length(cr.cut_digits) DESC, cr.id
            LIMIT 1
        ) rule ON true
        WHERE rr.routing_plan_id = plan.id AND rr.enabled AND t.enabled
          AND (rr.prefix = '' OR rr.prefix = ANY (prefixes))
          AND t.id <> ALL (coalesce(p_exclude, '{}'))
          AND EXISTS (SELECT 1 FROM gateways g WHERE g.trunk_id = t.id AND g.enabled)
        ORDER BY t.id, length(rr.prefix) DESC
    ), ranked AS (
        SELECT c.*, row_number() OVER (ORDER BY c.buy_rate, c.trunk_id) AS n FROM cand c
    )
    SELECT k.n::integer, k.trunk_id, g.id, g.name::text,
           (k.tech_prefix || CASE WHEN k.rule_id IS NOT NULL
               THEN k.add_digits || substr(num, length(k.cut_digits) + 1)
               ELSE substr(num, k.strip_digits + 1) END)::text,
           k.buy_rate_id, k.buy_prefix::text, k.buy_rate, k.max_channels
    FROM ranked k JOIN gateways g ON g.trunk_id = k.trunk_id AND g.enabled
    WHERE k.n <= greatest(plan.max_attempts, 1)
    ORDER BY k.n, g.priority, g.id;
END
$$;
REVOKE ALL ON FUNCTION softswitch_overflow_route(bigint, text, bigint[], timestamptz) FROM PUBLIC;

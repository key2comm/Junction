-- softswitch_route(): routes a call (route.lua calls it for every new call).
--
-- The one definition. App\Support\DatabaseFunctions applies this file after
-- every `php artisan migrate` (installs, updates and tests), so to change the
-- function, edit it here: no migration is needed, and it may use anything the
-- migrations create. (Migrations up to 000039 used to redefine it in turn.)
--
-- Reject reasons: unknown_customer, account_inactive, invalid_number,
-- blocked_destination, no_sell_rate, no_routing_plan, insufficient_funds,
-- no_route, negative_margin, intl_call_cap, intl_spend_cap, and the
-- dialing-rule and blocked-number reasons below. When p_uuid is given and the
-- call is routable, its funds are reserved (and an international call to a
-- capped account is recorded in intl_cap_calls).
CREATE OR REPLACE FUNCTION softswitch_route(
    p_account_id bigint,
    p_number text,
    p_uuid uuid DEFAULT NULL,
    p_at timestamptz DEFAULT now(),
    p_max_duration integer DEFAULT 14400
) RETURNS SETOF softswitch_route_row
LANGUAGE plpgsql VOLATILE SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    r softswitch_route_row;
    acct accounts%ROWTYPE;
    plan routing_plans%ROWTYPE;
    sell rates%ROWTYPE;
    num text;
    prefixes text[];
    available numeric;
    billing boolean;
    maxdur integer;
    route_prefix text;
    dest_country text;
    prof billing_profiles%ROWTYPE;
    covered boolean := false;
    used bigint;
    intl_capped boolean;
    cap_calls bigint;
    cap_spent numeric;
    cap_left numeric;
    cap_dur integer;
BEGIN
    SELECT * INTO acct FROM accounts WHERE id = p_account_id;
    IF NOT FOUND OR NOT acct.is_customer THEN
        r.status := 'reject'; r.reason := 'unknown_customer'; RETURN NEXT r; RETURN;
    END IF;
    IF acct.status <> 'active' THEN
        r.status := 'reject'; r.reason := 'account_inactive'; RETURN NEXT r; RETURN;
    END IF;

    num := regexp_replace(coalesce(p_number, ''), '\D', '', 'g');
    IF num = '' OR length(num) > 32 THEN
        r.status := 'reject'; r.reason := 'invalid_number'; RETURN NEXT r; RETURN;
    END IF;
    prefixes := ARRAY(SELECT left(num, n) FROM generate_series(length(num), 1, -1) AS n);
    -- N11 and other 3-digit service numbers only match rates for that exact number
    -- (911 is not India's 91, 611 is not Australia's 61).
    IF num IN ('211', '311', '411', '511', '611', '711', '811', '911', '933', '988') THEN
        prefixes := ARRAY[num];
    END IF;
    r.destination := num;

    -- The customer's blocked numbers (exact numbers it may not call).
    IF softswitch_number_blocked(acct.id, num, 'outbound') THEN
        r.status := 'reject'; r.reason := 'blocked_number'; RETURN NEXT r; RETURN;
    END IF;

    IF EXISTS (SELECT 1 FROM blocked_prefixes b
               WHERE (b.account_id IS NULL OR b.account_id = acct.id) AND b.prefix = ANY (prefixes)) THEN
        r.status := 'reject'; r.reason := 'blocked_destination'; RETURN NEXT r; RETURN;
    END IF;

    -- Dialing rules (Accounts → Dialing rules): Canada/USA always; other
    -- countries only when the account allows all of them or that one.
    -- Emergency and non-emergency 3-digit numbers: always allowed, as Canada/USA calls.
    IF num IN ('211', '311', '411', '511', '611', '711', '811', '911', '933', '988') THEN
        dest_country := 'NANP';
    ELSIF acct.dialing_scope <> 'international' THEN
        dest_country := softswitch_dial_country(num);
        IF dest_country IS DISTINCT FROM 'NANP'
           AND NOT (acct.dialing_scope = 'countries' AND dest_country IS NOT NULL AND acct.dialing_countries ? dest_country) THEN
            r.status := 'reject'; r.reason := 'destination_not_allowed'; RETURN NEXT r; RETURN;
        END IF;
    END IF;

    SELECT x.* INTO sell FROM rates x
    WHERE x.rate_deck_id = acct.sell_rate_deck_id AND x.prefix = ANY (prefixes)
      AND x.effective_from <= p_at AND (x.effective_to IS NULL OR x.effective_to > p_at)
    ORDER BY length(x.prefix) DESC, x.effective_from DESC
    LIMIT 1;
    IF NOT FOUND THEN
        r.status := 'reject'; r.reason := 'no_sell_rate'; RETURN NEXT r; RETURN;
    END IF;
    r.sell_rate_id := sell.id;
    r.sell_prefix := sell.prefix;
    r.sell_rate := sell.rate;

    SELECT * INTO plan FROM routing_plans WHERE id = acct.routing_plan_id;
    IF NOT FOUND THEN
        r.status := 'reject'; r.reason := 'no_routing_plan'; RETURN NEXT r; RETURN;
    END IF;

    -- Billing profile: Canada/USA calls inside the plan (unlimited, or
    -- while included minutes remain this month) cost nothing up front.
    IF acct.billing_profile_id IS NOT NULL THEN
        SELECT * INTO prof FROM billing_profiles WHERE id = acct.billing_profile_id;
        IF FOUND AND prof.nanp_plan <> 'metered' AND coalesce(dest_country, softswitch_dial_country(num)) = 'NANP' THEN
            IF prof.nanp_plan = 'unlimited' THEN
                covered := true;
            ELSE
                SELECT u.seconds INTO used FROM account_bundle_usage u
                WHERE u.account_id = acct.id AND u.period = to_char(p_at AT TIME ZONE acct.timezone, 'YYYY-MM');
                covered := coalesce(used, 0) < prof.nanp_minutes::bigint * 60;
            END IF;
        END IF;
    END IF;

    -- Emergency numbers never wait on funds.
    IF num IN ('911', '933', '988') THEN
        covered := true;
    END IF;

    -- Funds (only when the built-in billing is on). Serialise per account
    -- while reserving so two calls can't both see the same balance.
    billing := softswitch_billing_enabled();
    -- International fraud cap (Accounts → Dialing rules): calls outside Canada/USA.
    intl_capped := (acct.intl_max_calls_hour IS NOT NULL OR acct.intl_max_spend_hour IS NOT NULL)
        AND coalesce(dest_country, softswitch_dial_country(num)) IS DISTINCT FROM 'NANP';
    IF (billing OR intl_capped) AND p_uuid IS NOT NULL THEN
        PERFORM pg_advisory_xact_lock(1936092008, acct.id::integer);
    END IF;
    IF billing THEN
        available := acct.balance + acct.credit_limit
            - coalesce((SELECT sum(c.reserved) FROM active_calls c WHERE c.account_id = acct.id AND c.uuid IS DISTINCT FROM p_uuid), 0)
            - coalesce((SELECT sum(d.sell_cost) FROM cdrs d WHERE d.customer_account_id = acct.id AND d.posted_at IS NULL AND d.sell_cost IS NOT NULL), 0);
    END IF;

    IF NOT billing OR covered THEN
        maxdur := p_max_duration;
    ELSIF sell.rate = 0 THEN
        maxdur := p_max_duration;
        IF available < sell.connect_fee THEN
            r.status := 'reject'; r.reason := 'insufficient_funds'; RETURN NEXT r; RETURN;
        END IF;
    ELSE
        maxdur := floor((available - sell.connect_fee) * 60 / sell.rate);
        IF maxdur < sell.initial_increment THEN
            r.status := 'reject'; r.reason := 'insufficient_funds'; RETURN NEXT r; RETURN;
        END IF;
        -- Only whole billing increments are affordable.
        maxdur := sell.initial_increment + ((maxdur - sell.initial_increment) / sell.increment) * sell.increment;
        maxdur := least(maxdur, p_max_duration);
    END IF;

    -- The cap counts the international calls routed in the last hour, and
    -- their spend: the sell cost of finished calls, and for calls still up,
    -- their cost so far. A call is cut off where it alone would reach the
    -- spend cap (calls up at the same time can together go past it).
    IF intl_capped THEN
        SELECT count(*), coalesce(sum(coalesce(c.spent, c.connect_fee
                   + c.rate * least(greatest(extract(epoch FROM p_at - c.started_at), 0), c.max_duration) / 60)), 0)
        INTO cap_calls, cap_spent
        FROM intl_cap_calls c
        WHERE c.account_id = acct.id AND c.started_at > p_at - interval '1 hour' AND c.started_at <= p_at
          AND c.uuid IS DISTINCT FROM p_uuid;
        IF cap_calls >= acct.intl_max_calls_hour THEN
            r.status := 'reject'; r.reason := 'intl_call_cap'; RETURN NEXT r; RETURN;
        END IF;
        IF acct.intl_max_spend_hour IS NOT NULL THEN
            cap_left := acct.intl_max_spend_hour - cap_spent;
            IF cap_left <= 0 OR cap_left < sell.connect_fee THEN
                r.status := 'reject'; r.reason := 'intl_spend_cap'; RETURN NEXT r; RETURN;
            END IF;
            IF sell.rate > 0 THEN
                cap_dur := least(floor((cap_left - sell.connect_fee) * 60 / sell.rate), p_max_duration);
                IF cap_dur < sell.initial_increment THEN
                    r.status := 'reject'; r.reason := 'intl_spend_cap'; RETURN NEXT r; RETURN;
                END IF;
                cap_dur := sell.initial_increment + ((cap_dur - sell.initial_increment) / sell.increment) * sell.increment;
                maxdur := least(maxdur, cap_dur);
            END IF;
        END IF;
    END IF;
    r.max_duration := maxdur;

    -- The longest routed prefix that has a usable trunk decides the candidates.
    SELECT rr.prefix INTO route_prefix
    FROM routing_plan_routes rr JOIN trunks t ON t.id = rr.trunk_id
    WHERE rr.routing_plan_id = plan.id AND rr.enabled AND t.enabled
      AND (rr.prefix = '' OR rr.prefix = ANY (prefixes))
      AND EXISTS (SELECT 1 FROM gateways g WHERE g.trunk_id = t.id AND g.enabled)
    ORDER BY length(rr.prefix) DESC
    LIMIT 1;
    IF NOT FOUND THEN
        r.status := 'reject'; r.reason := 'no_route'; RETURN NEXT r; RETURN;
    END IF;

    RETURN QUERY
    WITH cand AS (
        SELECT rr.trunk_id, rr.priority, rr.weight, t.tech_prefix, t.strip_digits,
               rule.id AS rule_id, rule.cut_digits, rule.add_digits,
               t.max_channels, t.max_cps, br.id AS buy_rate_id, br.prefix AS buy_prefix, br.rate AS buy_rate,
               -- Quality-aware routing: a trunk performing below the plan's bar over
               -- the last hour (destination-level figures when there are enough,
               -- else the trunk's overall figures) is tried after healthy ones.
               CASE WHEN NOT plan.quality_routing THEN false ELSE coalesce(
                   CASE WHEN qp.attempts >= plan.quality_min_attempts THEN
                       qp.answered * 100.0 / qp.attempts < plan.quality_min_asr
                       OR (qp.pdd_count >= 10 AND qp.pdd_avg > plan.quality_max_pdd_ms) END,
                   CASE WHEN qt.attempts >= plan.quality_min_attempts THEN
                       qt.answered * 100.0 / qt.attempts < plan.quality_min_asr
                       OR (qt.pdd_count >= 10 AND qt.pdd_avg > plan.quality_max_pdd_ms) END,
                   false) END AS demoted
        FROM routing_plan_routes rr
        JOIN trunks t ON t.id = rr.trunk_id
        JOIN LATERAL (
            SELECT x.id, x.prefix, x.rate FROM rates x
            WHERE x.rate_deck_id = t.rate_deck_id AND x.prefix = ANY (prefixes)
              AND x.effective_from <= p_at AND (x.effective_to IS NULL OR x.effective_to > p_at)
            ORDER BY length(x.prefix) DESC, x.effective_from DESC
            LIMIT 1
        ) br ON true
        -- Carrier rules (the carrier page): the longest matching "cut" decides
        -- the number sent, instead of the carrier's strip digits.
        LEFT JOIN LATERAL (
            SELECT cr.id, cr.cut_digits, cr.add_digits FROM carrier_rules cr
            WHERE cr.trunk_id = t.id AND cr.enabled
              AND left(num, length(cr.cut_digits)) = cr.cut_digits
              AND (cr.min_length IS NULL OR length(num) >= cr.min_length)
              AND (cr.max_length IS NULL OR length(num) <= cr.max_length)
            ORDER BY length(cr.cut_digits) DESC, cr.id
            LIMIT 1
        ) rule ON true
        LEFT JOIN trunk_quality qp ON qp.trunk_id = t.id AND qp.prefix = br.prefix
        LEFT JOIN trunk_quality qt ON qt.trunk_id = t.id AND qt.prefix = ''
        WHERE rr.routing_plan_id = plan.id AND rr.enabled AND t.enabled AND rr.prefix = route_prefix
          AND (br.rate <= sell.rate OR num IN ('911', '933', '988'))
          AND EXISTS (SELECT 1 FROM gateways g WHERE g.trunk_id = t.id AND g.enabled)
    ), ranked AS (
        SELECT c.*, row_number() OVER (ORDER BY
            c.demoted,
            CASE WHEN plan.mode = 'lcr' THEN c.buy_rate ELSE 0 END,
            CASE WHEN plan.mode = 'weight' THEN -ln(1 - random()) / c.weight ELSE 0 END,
            c.priority, c.buy_rate, c.trunk_id) AS attempt
        FROM cand c
    ), gws AS (
        SELECT k.*, g.id AS gateway_id, g.name AS gateway_name,
               row_number() OVER (PARTITION BY k.trunk_id ORDER BY g.priority, -ln(1 - random()) / g.weight, g.id) AS gateway_order
        FROM ranked k JOIN gateways g ON g.trunk_id = k.trunk_id AND g.enabled
        WHERE k.attempt <= plan.max_attempts
    )
    SELECT 'ok'::text, NULL::text, gws.attempt::integer, gws.gateway_order::integer, gws.trunk_id, gws.gateway_id,
           gws.gateway_name::text, (gws.tech_prefix || CASE WHEN gws.rule_id IS NOT NULL
               THEN gws.add_digits || substr(num, length(gws.cut_digits) + 1)
               ELSE substr(num, gws.strip_digits + 1) END)::text, num,
           gws.buy_rate_id, gws.buy_prefix::text, gws.buy_rate, sell.id, sell.prefix::text, sell.rate, maxdur,
           gws.max_channels, gws.max_cps, gws.demoted
    FROM gws
    ORDER BY gws.attempt, gws.gateway_order;

    IF FOUND THEN
        IF p_uuid IS NOT NULL THEN
            INSERT INTO active_calls (uuid, account_id, reserved, max_duration)
            VALUES (p_uuid, acct.id, CASE WHEN billing AND NOT covered THEN sell.connect_fee + sell.rate * maxdur / 60 ELSE 0 END, maxdur)
            ON CONFLICT (uuid) DO UPDATE SET reserved = EXCLUDED.reserved, max_duration = EXCLUDED.max_duration;
            IF intl_capped THEN
                INSERT INTO intl_cap_calls (uuid, account_id, started_at, connect_fee, rate, max_duration)
                VALUES (p_uuid, acct.id, p_at, sell.connect_fee, sell.rate, maxdur)
                ON CONFLICT (uuid) DO UPDATE SET started_at = EXCLUDED.started_at, connect_fee = EXCLUDED.connect_fee,
                    rate = EXCLUDED.rate, max_duration = EXCLUDED.max_duration, spent = NULL;
            END IF;
        END IF;
        RETURN;
    END IF;

    -- Nothing usable: say why.
    r.status := 'reject';
    r.reason := CASE WHEN EXISTS (
            SELECT 1 FROM routing_plan_routes rr JOIN trunks t ON t.id = rr.trunk_id
            JOIN rates x ON x.rate_deck_id = t.rate_deck_id AND x.prefix = ANY (prefixes)
                 AND x.effective_from <= p_at AND (x.effective_to IS NULL OR x.effective_to > p_at)
            WHERE rr.routing_plan_id = plan.id AND rr.enabled AND t.enabled AND rr.prefix = route_prefix
              AND x.rate > sell.rate
              AND EXISTS (SELECT 1 FROM gateways g WHERE g.trunk_id = t.id AND g.enabled)
        ) THEN 'negative_margin' ELSE 'no_route' END;
    RETURN NEXT r;
END;
$$;
REVOKE ALL ON FUNCTION softswitch_route(bigint, text, uuid, timestamptz, integer) FROM PUBLIC;

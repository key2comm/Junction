-- The limits Kamailio (the SIP edge) counts for a new call from a carrier,
-- across all FreeSWITCH nodes: one row per counter, the same ones route.lua
-- and lcr.lua count, found the same way route.lua identifies the call:
--   1. one of our DIDs: its provider's inbound channel limit,  carrier_in:<account>
--      and its bi-directional lines (in + out together)        carrier_total:<account>
--      and (assigned and active) its customer's concurrent calls customer:<account>
--   2. a customer by source IP (+ tech prefix): its limits      customer:<account>
--   3. a customer's device by its receiving rules: the device's
--      outbound and total limits, and the customer's            endpoint_out:<id>, endpoint:<id>, customer:<account>
-- No rows: nothing to count (FreeSWITCH refuses unknown callers itself).
-- max_channels: concurrent calls (null: no limit). A customer's is Max concurrent
-- calls plus its burstable lines (softswitch_account_lines), shared by its
-- calls in and out. CPS as cps_calls calls per
-- cps_window seconds ("2.5" CPS -> 2 per 1 s; "0.2" -> 1 per 5 s, like lcr.lua).
CREATE OR REPLACE FUNCTION softswitch_edge_limits(p_ip inet, p_number text, p_from_host text, p_caller text)
RETURNS TABLE (counter text, max_channels integer, cps_calls integer, cps_window integer)
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    d record;
    c record;
    e record;
BEGIN
    SELECT * INTO d FROM softswitch_did(p_number);
    IF FOUND THEN
        IF d.provider_id IS NOT NULL AND d.provider_max_inbound IS NOT NULL THEN
            RETURN QUERY SELECT 'carrier_in:' || d.provider_id, d.provider_max_inbound, NULL::integer, NULL::integer;
        END IF;
        IF d.provider_id IS NOT NULL AND softswitch_carrier_total(d.provider_id) IS NOT NULL THEN
            RETURN QUERY SELECT 'carrier_total:' || d.provider_id, softswitch_carrier_total(d.provider_id), NULL::integer, NULL::integer;
        END IF;
        IF d.account_id IS NOT NULL AND d.status = 'active' AND d.account_active THEN
            RETURN QUERY SELECT x.* FROM softswitch_edge_counter('customer:' || d.account_id, softswitch_account_lines(d.account_id), NULL) x;
        END IF;
        RETURN;
    END IF;

    SELECT * INTO c FROM softswitch_identify(p_ip, p_number);
    IF FOUND THEN
        RETURN QUERY SELECT x.* FROM softswitch_edge_counter('customer:' || c.account_id, softswitch_account_lines(c.account_id), c.max_cps) x;
        RETURN;
    END IF;

    SELECT * INTO e FROM softswitch_identify_endpoint(p_ip, p_from_host, p_caller);
    IF FOUND THEN
        RETURN QUERY SELECT 'endpoint_out:' || e.endpoint_id, e.max_outbound, NULL::integer, NULL::integer WHERE e.max_outbound IS NOT NULL;
        RETURN QUERY SELECT 'endpoint:' || e.endpoint_id, e.max_total, NULL::integer, NULL::integer WHERE e.max_total IS NOT NULL;
        RETURN QUERY SELECT x.* FROM softswitch_edge_counter('customer:' || e.account_id, softswitch_account_lines(e.account_id), e.max_cps) x;
    END IF;
END
$$;
REVOKE ALL ON FUNCTION softswitch_edge_limits(inet, text, text, text) FROM PUBLIC;

-- One counter row, or none when there is no limit at all.
CREATE OR REPLACE FUNCTION softswitch_edge_counter(p_counter text, p_max_channels integer, p_max_cps numeric)
RETURNS TABLE (counter text, max_channels integer, cps_calls integer, cps_window integer)
LANGUAGE sql IMMUTABLE SET search_path = public, pg_temp AS $$
    SELECT p_counter, p_max_channels,
           CASE WHEN p_max_cps >= 1 THEN floor(p_max_cps)::integer WHEN p_max_cps > 0 THEN 1 END,
           CASE WHEN p_max_cps >= 1 THEN 1 WHEN p_max_cps > 0 THEN ceil(1 / p_max_cps)::integer END
    WHERE p_max_channels IS NOT NULL OR p_max_cps > 0
$$;
REVOKE ALL ON FUNCTION softswitch_edge_counter(text, integer, numeric) FROM PUBLIC;

-- Media nodes: Kamailio keeps calls to one of our DIDs on the main server's
-- FreeSWITCH, where the PBX features (extensions, IVRs, voicemail) are.
CREATE OR REPLACE FUNCTION softswitch_edge_local(p_number text)
RETURNS boolean
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
BEGIN
    RETURN EXISTS (SELECT 1 FROM softswitch_did(p_number));
END
$$;
REVOKE ALL ON FUNCTION softswitch_edge_local(text) FROM PUBLIC;

-- Media nodes: the files they keep the same as the main server's (vendor
-- gateways, STIR/SHAKEN), published by the app (App\Services\Freeswitch\MediaNodeFiles)
-- and read by node_sync.lua with FreeSWITCH's role.
CREATE OR REPLACE FUNCTION softswitch_node_files()
RETURNS TABLE (name text, content text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT f.name::text, f.content FROM media_node_files f ORDER BY f.name
$$;
REVOKE ALL ON FUNCTION softswitch_node_files() FROM PUBLIC;

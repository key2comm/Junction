-- STIR/SHAKEN for one customer's call (route.lua / lcr.lua): no row while
-- STIR/SHAKEN is off (Settings → STIR/SHAKEN), else the attestation to sign
-- its calls with (null: don't sign; also null until a certificate is set up)
-- and whether to verify the Identity header on its calls (off|record|reject;
-- off until trusted root certificates are set up).
CREATE OR REPLACE FUNCTION softswitch_stir(p_account_id bigint)
RETURNS TABLE (attest text, verify text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT CASE WHEN EXISTS (SELECT 1 FROM app_settings WHERE key = 'stir.signing' AND value = 'true'::jsonb)
                THEN a.stir_attest::text END,
           CASE WHEN EXISTS (SELECT 1 FROM app_settings WHERE key = 'stir.verifying' AND value = 'true'::jsonb)
                THEN a.stir_verify::text ELSE 'off' END
    FROM accounts a
    WHERE a.id = p_account_id
      AND EXISTS (SELECT 1 FROM app_settings WHERE key = 'stir.enabled' AND value = 'true'::jsonb)
$$;
REVOKE ALL ON FUNCTION softswitch_stir(bigint) FROM PUBLIC;

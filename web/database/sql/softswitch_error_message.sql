-- softswitch_error_message(): what a caller refused for p_reason hears
-- (Settings → Error messages; util.lua's u.reject_with_message). No row in
-- error_messages: the built-in message.
CREATE OR REPLACE FUNCTION softswitch_error_message(p_reason text)
RETURNS TABLE (mode text, file text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT coalesce(m.mode, 'builtin')::text, m.file::text
    FROM (SELECT 1) one LEFT JOIN error_messages m ON m.reason = p_reason
$$;
REVOKE ALL ON FUNCTION softswitch_error_message(text) FROM PUBLIC;

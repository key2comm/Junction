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

-- softswitch_error_answer(): play error messages on an answered call (true, the
-- default: the switch answers, waits a second, plays the message, then hangs
-- up, so every carrier passes the audio), or as early media before the SIP
-- error (false: never answered, but some carriers play ringing instead).
-- Settings → Error messages, app_settings 'error_messages.answer'.
CREATE OR REPLACE FUNCTION softswitch_error_answer()
RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT coalesce((SELECT value FROM app_settings WHERE key = 'error_messages.answer') IS DISTINCT FROM 'false'::jsonb, true)
$$;
REVOKE ALL ON FUNCTION softswitch_error_answer() FROM PUBLIC;

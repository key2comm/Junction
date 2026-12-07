<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * softswitch_gateway_options() also says whether the gateway has its own From
 * domain. Behind Kamailio (the SIP edge), FreeSWITCH's carrier profile listens
 * on loopback, and calls would carry that address as the From and
 * Remote-Party-ID host unless the From domain is set: lcr.lua sets it to the
 * switch's public address for gateways without one of their own, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS softswitch_gateway_options(bigint[]);
            CREATE FUNCTION softswitch_gateway_options(p_ids bigint[])
            RETURNS TABLE (gateway_id bigint, send_rpid boolean, send_pai boolean, cid_host text, codecs text, has_from_domain boolean)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
                SELECT g.id, g.send_rpid, g.send_pai, coalesce(nullif(g.from_domain, ''), g.host)::text,
                       (SELECT string_agg(c, ',' ORDER BY n) FROM json_array_elements_text(t.codecs) WITH ORDINALITY AS x(c, n)),
                       coalesce(g.from_domain, '') <> ''
                FROM gateways g JOIN trunks t ON t.id = g.trunk_id
                WHERE g.id = ANY (p_ids)
            $$;
            REVOKE ALL ON FUNCTION softswitch_gateway_options(bigint[]) FROM PUBLIC;
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('This migration cannot be reversed.');
    }
};

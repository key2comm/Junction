<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Routing → PBX/Devices: a device's failover device. When a call to the device
 * fails to connect (unreachable, refused, not registered; not busy or no
 * answer), it goes to the failover device instead: another device of the same
 * customer that has calls sent to it.
 *
 * softswitch_endpoint() returns the new column. Adding a column to what it
 * returns means dropping and recreating it, so the roles that could execute it
 * (FreeSWITCH's) are granted it again here, with no gap before the installer
 * grants it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('endpoints', function (Blueprint $table) {
            $table->foreignId('failover_endpoint_id')->nullable()->after('forward_number')->constrained('endpoints')->nullOnDelete();
        });
        if (DB::getDriverName() === 'pgsql') {
            $this->define(true);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->define(false);
        }
        Schema::table('endpoints', function (Blueprint $table) {
            $table->dropConstrainedForeignId('failover_endpoint_id');
        });
    }

    private function define(bool $failover): void
    {
        $column = $failover ? ', failover_endpoint_id bigint' : '';
        $select = $failover ? ', e.failover_endpoint_id' : '';
        DB::unprepared(<<<SQL
            CREATE TEMP TABLE softswitch_endpoint_grantees ON COMMIT DROP AS
                SELECT DISTINCT grantee::text AS role FROM information_schema.routine_privileges
                WHERE routine_name = 'softswitch_endpoint' AND privilege_type = 'EXECUTE'
                  AND grantee NOT IN ('PUBLIC', current_user);

            DROP FUNCTION IF EXISTS softswitch_endpoint(bigint);
            CREATE FUNCTION softswitch_endpoint(p_id bigint)
            RETURNS TABLE (id bigint, account_id bigint, kind text, name text, active boolean, hosts text, transport text, port integer,
                           delivery text, flow text, forward_number text, ring_seconds integer, pbx_type text, pbx_target text,
                           codecs text, caller_id_number text, forward_caller_id text,
                           max_inbound integer, max_total integer, account_max_channels integer, account_max_cps numeric, sip_username text{$column})
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
                SELECT e.id, e.account_id, e.kind::text, e.name::text,
                       e.enabled AND (e.account_id IS NULL OR (a.status = 'active' AND a.is_customer)),
                       (SELECT string_agg(h, ',' ORDER BY n) FROM jsonb_array_elements_text(e.hosts) WITH ORDINALITY AS x(h, n)),
                       e.transport::text, e.port::integer, e.delivery::text, e.flow::text, e.forward_number::text, e.ring_seconds::integer,
                       e.pbx_destination->>'type', e.pbx_destination->>'target',
                       (SELECT string_agg(c, ',' ORDER BY n) FROM jsonb_array_elements_text(e.codecs) WITH ORDINALITY AS x(c, n)),
                       e.caller_id_number::text, e.forward_caller_id::text,
                       e.max_inbound::integer, e.max_total::integer, a.max_channels, a.max_cps, e.sip_username::text{$select}
                FROM endpoints e LEFT JOIN accounts a ON a.id = e.account_id
                WHERE e.id = p_id
            \$\$;
            REVOKE ALL ON FUNCTION softswitch_endpoint(bigint) FROM PUBLIC;

            DO \$\$
            DECLARE r text;
            BEGIN
                FOR r IN SELECT role FROM softswitch_endpoint_grantees LOOP
                    EXECUTE format('GRANT EXECUTE ON FUNCTION softswitch_endpoint(bigint) TO %I', r);
                END LOOP;
            END \$\$;
            SQL);
    }
};

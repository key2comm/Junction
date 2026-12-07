<?php

return [
    // Release (web/VERSION; see CHANGELOG.md at the repository root).
    'version' => trim((string) @file_get_contents(base_path('VERSION'))) ?: 'dev',

    // Dashboard → App version: where to look for newer releases. A private
    // repository needs a GitHub token with read access.
    'updates' => [
        'repo' => env('SOFTSWITCH_UPDATE_REPO', 'key2comm/Junction'),
        'token' => env('SOFTSWITCH_UPDATE_TOKEN'),
    ],

    // High availability (set by the installer): "primary" (the main server),
    // "standby" (the backup) or null (a single server); peer = the other server.
    'ha' => [
        'role' => env('SOFTSWITCH_HA_ROLE') ?: null,
        'peer' => env('SOFTSWITCH_HA_PEER') ?: null,
        // How far behind the backup may fall before it alerts (seconds).
        'max_lag' => (int) env('SOFTSWITCH_HA_MAX_LAG', 300),
    ],

    // Public IPv4 of this switch (set by the installer). Used to sanity-check
    // DNS before requesting a Let's Encrypt certificate.
    'public_ip' => env('SOFTSWITCH_PUBLIC_IP'),

    'carrier_port' => (int) env('SOFTSWITCH_CARRIER_PORT', 5080),

    // Kamailio is the SIP edge for carrier traffic (installer SS_KAMAILIO=yes): carriers
    // talk to it, and FreeSWITCH's carrier profile sends everything through it.
    'edge' => (bool) env('SOFTSWITCH_EDGE', false),

    // Public FQDN of this switch (phones and the web phone connect to it).
    'hostname' => env('SOFTSWITCH_HOSTNAME'),

    'pbx_port' => (int) env('SOFTSWITCH_PBX_PORT', 5060),

    // Built-in self-test: fake vendor/customer on this FreeSWITCH profile port.
    'selftest_port' => (int) env('SOFTSWITCH_SELFTEST_PORT', 5090),

    // Postpaid invoices are due this many days after issue.
    'invoice_due_days' => (int) env('SOFTSWITCH_INVOICE_DUE_DAYS', 15),

    // Longest call allowed, in seconds (the funds reservation covers this much).
    'max_call_duration' => (int) env('SOFTSWITCH_MAX_CALL_DURATION', 14400),

    // Credentials FreeSWITCH uses for loopback callbacks (/internal/*).
    'internal' => [
        'user' => env('SOFTSWITCH_INTERNAL_USER', 'freeswitch'),
        'password' => env('SOFTSWITCH_INTERNAL_PASSWORD'),
    ],

    // Media nodes (installer SS_MEDIA_NODES): more FreeSWITCH servers behind Kamailio.
    // Their FreeSWITCH posts call records here, and the scheduler reads their calls
    // and health over their event socket (same port and password as this server's).
    'media_nodes' => array_values(array_filter(preg_split('/[\s,]+/', (string) env('SOFTSWITCH_MEDIA_NODES', '')),
        fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false)),

    'esl' => [
        'host' => env('SOFTSWITCH_ESL_HOST', '127.0.0.1'),
        'port' => (int) env('SOFTSWITCH_ESL_PORT', 8021),
        'password' => env('SOFTSWITCH_ESL_PASSWORD'),
    ],

    'freeswitch' => [
        // Carrier-profile gateway files written by App\Services\Freeswitch\GatewaySync.
        'gateway_dir' => env('SOFTSWITCH_FS_GATEWAY_DIR', '/usr/local/freeswitch/etc/freeswitch/sip_profiles/carrier'),
        // PBX SIP users and IVR greetings written by App\Services\Freeswitch\PbxSync.
        'directory_dir' => env('SOFTSWITCH_FS_DIRECTORY_DIR', '/usr/local/freeswitch/etc/freeswitch/directory/pbx'),
        // The "carriers" ACL (carriers sending to the PBX port), written by App\Services\Freeswitch\CarrierAcl.
        'acl_dir' => env('SOFTSWITCH_FS_ACL_DIR', '/usr/local/freeswitch/etc/freeswitch/acl'),
        'greeting_dir' => env('SOFTSWITCH_FS_GREETING_DIR', '/usr/local/freeswitch/var/lib/freeswitch/greetings'),
        // Call records mod_xml_cdr could not post after its retries (System health checks it).
        'cdr_error_dir' => env('SOFTSWITCH_FS_CDR_ERROR_DIR', '/usr/local/freeswitch/var/log/freeswitch/xml_cdr'),
        // Settings → Logs reads it (the app user is in the freeswitch group).
        'log_file' => env('SOFTSWITCH_FS_LOG_FILE', '/usr/local/freeswitch/var/log/freeswitch/freeswitch.log'),
        // STIR/SHAKEN key, certificate URL and trusted roots, written by App\Services\StirShaken.
        'stir_dir' => env('SOFTSWITCH_FS_STIR_DIR', '/usr/local/freeswitch/etc/freeswitch/stir_shaken'),
    ],

    // Whether FreeSWITCH was built with libstirshaken (installer step 50; Settings → STIR/SHAKEN).
    'stir_shaken' => (bool) env('SOFTSWITCH_STIR_SHAKEN', false),

    // Extra carrier IPs from the installer config, always allowed through the firewall.
    'static_carrier_ips' => env('SOFTSWITCH_STATIC_CARRIER_IPS', ''),

    // Raw SIP capture written by softswitch-capture.service (Settings → Call captures).
    'capture_dir' => env('SOFTSWITCH_CAPTURE_DIR', '/var/lib/softswitch/capture'),

    'firewall' => [
        'helper' => env('SOFTSWITCH_FIREWALL_HELPER', '/usr/local/sbin/softswitch-firewall'),
    ],

    'certificate' => [
        // Root-owned helper installed by installer/steps/80-web.sh, allowed via sudoers.
        'helper' => env('SOFTSWITCH_CERT_HELPER', '/usr/local/sbin/softswitch-cert'),
    ],
];

# Softswitch build plan

A Class 4 softswitch routes and manages high-volume long-distance and international VoIP traffic between wholesale carriers, aggregators, and service providers. This one runs on FreeSWITCH and adds a small set of PBX features on the side.

## Concepts

- **Customer (ingress carrier):** sends us traffic and is billed by the minute. Authenticated by IP, with optional tech-prefix.
- **Vendor (egress carrier):** we send traffic to them and pay their rate deck. Reached through FreeSWITCH gateways.
- **Rate deck:** per-prefix price list. There's one for each vendor (buy) and one for each customer (sell).
- **LCR:** for each call, match the longest prefix against vendor decks, rank by cost (plus quality and priority), then try the vendors in order on failure codes.
- **Controls:** limits on calls per second (CPS) and concurrent channels for each customer and vendor, a margin check (never sell below cost), blocked prefixes, and maximum call duration.
- **Quality stats:** ASR (answer rate), ACD (average call length), and PDD (post-dial delay), tracked per vendor and per route, and used to steer routing.
- **CDRs:** one record for each call attempt, holding both the customer leg and the vendor leg, rated at both buy and sell prices.
- **Topology hiding:** customers and vendors never see each other's IPs or headers. FreeSWITCH, acting as a back-to-back user agent (B2BUA), does this naturally.

## Capacity note

FreeSWITCH relays every call's media (RTP). The current 1 vCPU droplet is for building and testing only, and handles roughly 30–50 calls without transcoding. Production needs a larger server, or several media servers behind Kamailio.

## Kamailio edge (target 100–200 concurrent calls)

Kamailio is the edge and FreeSWITCH stays the core. Carriers (customers and vendors) only ever talk to Kamailio, which handles security, customer authentication, CPS and channel limits, and spreads load across one or two FreeSWITCH nodes. FreeSWITCH keeps doing LCR, carrier interop fixes, STIR/SHAKEN and CDRs. PBX phones keep registering to FreeSWITCH directly (5060). Media (RTP) never passes through Kamailio.

1. **Done: Kamailio in front, single server** (installer step 75, `SS_KAMAILIO=yes`, the default). Kamailio owns the public carrier port; FreeSWITCH's carrier profile listens on `127.0.0.1:5070` and uses Kamailio (`127.0.0.1:5082`) as its outbound proxy for everything it sends. topos hides FreeSWITCH (dialog state in schema `kamailio` of the softswitch database, so calls survive a Kamailio restart). The caller's address reaches route.lua in `X-SS-Src-IP` (trusted only from Kamailio); `X-SS-*` headers are stripped in both directions; `X-SS-Proxy` carries a gateway's own outbound proxy. Replies pass through unchanged (`remap_503_500` off) so FreeSWITCH fails over on the vendor's real code. Behind Kamailio, lcr.lua/endpoint.lua set `sip_invite_domain` to the public IP (gateways without a From domain), or From would show 127.0.0.1. Gateway REGISTERs (topos skips them) get Kamailio's public address as Contact. System health probes Kamailio with SIP OPTIONS (rule `edge_down`). Known: FreeSWITCH's loopback Via stays visible inside REGISTERs to vendors.
2. **Done: limits in Kamailio.** `public.softswitch_edge_limits(ip, number, from_host, caller)` (web/database/sql/softswitch_edge.sql, run by Kamailio's role through sqlops) says which counters an incoming call has: `carrier_in:<provider>` for a DID, else `customer:<account>`, else (a device found by IP, From host or caller) `endpoint_out:<id>`, `endpoint:<id>` and its customer. Concurrent calls are dialog profile `ch` (one entry per counter, released when the dialog ends; `default_timeout` = longest call + 10 min for lost BYEs); CPS is htable `cps` (per counter: window start `::t` and calls `::n`, a window opening with its first call, as FreeSWITCH's `hash` limit does). Check and count happen under `lock("edge_limits")`. A full counter → `X-SS-Limit: channel_limit|cps_limit` to route.lua, which refuses with the same reason and CDR; otherwise `X-SS-Counted` lists what was counted. Outgoing, FreeSWITCH sends `X-SS-Count: trunk:5/30;endpoint:7/10` (the trunk, a device's limits, and the customer's when the edge didn't count it, e.g. PBX/device calls); Kamailio answers `503 Junction Channel Limit <kind>` when one is full, and lcr.lua skips that trunk, or refuses the call for any other kind. FreeSWITCH keeps its own `hash` limits, so one node behaves as before. Known: dialog counts are in memory (a Kamailio restart forgets calls already up); counters for calls arriving through SIP login (internal profile) are only counted on the way out.
3. **Done: media nodes.** On the main server `SS_MEDIA_NODES` lists them and `SS_PRIVATE_IP` (default: the source address routed towards the first) is where they reach it. The main server's Kamailio also listens on `SS_PRIVATE_IP:5082`, puts each node in dispatcher set 1 (`sip:<node>:5070`, socket = the private address; set 2 is the main server's own FreeSWITCH) and spreads calls round-robin; OPTIONS probing (10 s, 2 failures) takes a dead node out, and a call a node doesn't answer within 5 s fails over (`CORE_FAILOVER`). Calls from the switch itself (the self-test, whose fake vendor exists only here) and to our DIDs (`softswitch_edge_local()`: PBX features are only here) go to set 2. PostgreSQL listens on the private address too, with TLS, and `hostssl` lets only the nodes in as FreeSWITCH's role; nginx's internal server (8008, CDRs) listens there for them, and `InternalAuth` accepts their addresses. Installer step 96 writes `/etc/softswitch/join-media-node.conf` (main's addresses, shared call settings, and the FreeSWITCH DB, ESL and internal-callback secrets). Copied to a server as `/etc/softswitch/media-node.conf`, it makes `install.sh` a media node install: steps 70/75/80/90/95 skip, step 20 uses `softswitch-media.nft` (only the main server reaches 5070 and 8021, plus SSH and RTP), and step 60 points FreeSWITCH at the main server (DSN with `sslmode=require`, CDR URL, outbound proxy `sip:<main>:5082`, `softswitch_edge_ip` = main, `softswitch_edge_public_ip` = main's public IP for the From host; ESL on 0.0.0.0 with ACL `esl` = loopback + main). Gateway and STIR/SHAKEN files reach nodes through the database: GatewaySync and StirShaken publish them in `media_node_files` (MediaNodeFiles; node gateways never register), and `node_sync.lua` (lua startup-script, then every 15 s via `sched_api`) reads `softswitch_node_files()` as FreeSWITCH's role, writes changes and reloads changed gateways. The app reads every node over ESL (FreeswitchNodes): Live calls (a silent node is left out), HangupCall (tries each node), System health (`node:<ip>` checks, rule `node_down`) and metrics (`junction_media_node_up`, `_sessions`). Tested on theswitch with a fake node (an unused private address): Kamailio marks it inactive, a call forced to it fails over after 5 s, the self-test passes, `node_down` raises and resolves; a node's rendered config was validated (xmllint, `nft -c`). **Not yet tested with a real second server.** Known: nodes follow the main server (after an HA promote they need the backup's join file); STIR/SHAKEN changes need a FreeSWITCH restart on each node; nodes have no PBX features of their own.

## Test server

| | |
|---|---|
| Host | SSH alias `theswitch` (the hostname, IP and login live in each device's `~/.ssh/config`, never in the repo: it is public) |
| Hosting | a small cloud server |
| OS | Rocky Linux 10.2 |
| Size | 1 vCPU, 1.7 GB RAM, 49 GB disk |

## Port layout

| Port | Purpose | Who can reach it |
|---|---|---|
| 22/tcp | SSH (keys only) | anywhere, rate-limited and covered by fail2ban |
| 80, 443/tcp | nginx: Let's Encrypt, admin UI, WSS proxy | anywhere |
| 5080/udp+tcp | Kamailio (the SIP edge): **all wholesale traffic** from customers and vendors, IP-authenticated. With `SS_KAMAILIO=no`, FreeSWITCH's `carrier` profile instead | **only IPs in the `carriers` set** |
| 5081/tls | Kamailio TLS: only to call customer devices over TLS | closed to inbound |
| 5070/udp+tcp, 5082/udp+tcp | FreeSWITCH `carrier` profile and Kamailio's side facing it | localhost only; with media nodes, 5082 also on the private address, for the nodes (and on a node, 5070 for the main server) |
| 5432/tcp, 8008/tcp | PostgreSQL (TLS) and the internal CDR endpoint | localhost only; also the HA backup (5432) and media nodes (both) |
| 8021/tcp | FreeSWITCH event socket | localhost only; on a media node also the main server |
| 5060/udp+tcp, 5061/tls | FreeSWITCH `internal` profile: PBX phones only, digest auth | anywhere, covered by fail2ban |
| 7443 | FreeSWITCH WSS for WebRTC phones (self-signed, loopback), proxied by nginx at `wss://<host>/ws` | localhost only |
| 16384-32768/udp | RTP media | anywhere |
| 9090 | Cockpit | closed |

## Architecture

```mermaid
flowchart LR
  C[Customer carriers] -- SIP 5080 --> K[Kamailio<br/>SIP edge]
  K -- "SIP (loopback)" --> FS[FreeSWITCH B2BUA<br/>Lua routing]
  FS -- "SIP (loopback)" --> K
  K -- SIP 5080 --> V[Vendor carriers]
  C <-. RTP .-> FS
  FS <-. RTP .-> V
  FS -- "routing lookups (read-only)" --> DB[(PostgreSQL)]
  FS -- CDRs --> DB
  L[Laravel<br/>billing + API + admin UI] --> DB
  L -- ESL --> FS
  U[Admin UI<br/>Vue + Inertia] --> L
  API[API clients /<br/>customer portal] -- REST /api/v1 --> L
```

- **The call path never waits on PHP.** FreeSWITCH's Lua routing reads PostgreSQL directly, using cached prepared queries, so calls keep routing even if the web app is down or slow.
- **Laravel is the system of record.** It owns every write (carriers, rates, routes, balances), billing, the API, and the admin UI.
- **One API, two consumers.** The admin UI and outside API clients use the same domain logic. Inertia pages and the REST controllers call the same services.

## Billing

- **Accounts:** a company can be a customer, a vendor, or both. Customers are prepaid or postpaid, with a credit limit, currency, and time zone.
- **Rating:** rate decks are versioned with effective dates (increases need notice; decreases apply immediately). Each rate has its own billing increments (60/60, 6/6, 1/1), a minimum duration, and a connection fee. Every CDR is rated twice, at sell (customer) and buy (vendor) prices, which gives the margin per call.
- **Real-time enforcement:** at call setup, Lua checks the customer's available balance (balance + credit − amount reserved by calls in progress), works out the maximum call duration at the sell rate, and schedules a hangup at that point. A blocked prefix, a below-cost margin, or no funds rejects the call with a configurable SIP code.
- **Money flow:** balances, payments, and manual adjustments are recorded in an immutable ledger. Invoices are generated per billing cycle as PDF and CSV. Vendor invoices are reconciled against our CDRs later.

## LCR

- Longest-prefix match against each vendor's current rate deck, filtered by the customer's routing plan (allowed vendors, route classes such as premium/standard/CLI).
- Vendors ranked by cost, then priority or weight, and adjusted by quality (ASR/ACD/PDD). Static overrides are available (fixed order, load-balance percentages, blocked vendors per prefix).
- Failover to the next vendor on any failed attempt (403, 404, 5xx, timeouts...), with a maximum number of attempts and a time budget. Answers about the called party are final and don't trigger failover: 486 and 600 (busy), 487 (caller hung up), 603 (declined), 604 (doesn't exist anywhere), or ringing with no answer.
- Every attempt is logged so "why did this call go to vendor X" can be answered from the CDR.

## API

- Versioned REST API at `/api/v1` (Laravel). Authentication with Sanctum tokens; scopes separate admin access from customer-portal access.
- Resources: accounts, carrier IPs and gateways, rate decks (including CSV import), routing plans, CDRs (filter and export), balances and payments, invoices, live calls, and stats.
- An OpenAPI spec is generated from the code and published with the docs. Webhooks (low balance, gateway down, rate import finished) come later.

## Phases

1. **Harden the host** (done on the test server): nftables firewall, fail2ban, SSH key-only.
2. **FreeSWITCH** (building): from public source with no SignalWire token. Replace the stock config with a Softswitch config that has two profiles (`carrier` on 5080, `internal` on 5060) and the event socket on localhost.
3. **Data model and Laravel skeleton** (done): schema, rating, ledger, and admin pages for accounts, rate decks (CSV import), trunks and gateways, and routing plans. PostgreSQL install step. Laravel + Vue + Inertia app under `/var/www/html`, with nginx, PHP-FPM, and Let's Encrypt. Migrations for accounts, IPs, gateways, rate decks, routing plans, CDRs, and the ledger. Admin login.
4. **Routing engine** (done; the built-in self-test passes on the live switch): routing in PostgreSQL functions shared by FreeSWITCH and the route tester, route.lua, the Softswitch FreeSWITCH config, CDR ingestion and rating, usage posting, and gateway and firewall sync. Lua dialplan with customer identification by source IP (and tech-prefix), number normalization, LCR, failover, CPS and channel limits, balance checks, and maximum duration. FreeSWITCH gateways and the firewall `carriers` set generated from the database.
5. **Billing** (done: per-call rating, usage posting in 15-minute batches, call records page, monthly invoices per customer time zone, vendor payables and vendor invoice reconciliation, SMTP settings in the admin UI, low-balance alerts, invoice emailing, dashboard): CDRs into PostgreSQL, rating, ledger, invoices, rate deck import with effective dates.
6. **API** (done: /api/v1, 37 operations, bearer tokens with abilities and customer scoping, OpenAPI 3.1 at /api/v1/openapi.json, customer portal at /portal): `/api/v1` with token scopes and OpenAPI docs. A customer portal built on the same API.
7. **Quality and operations** (done: per-attempt PDD from vendor-leg CDRs, hourly vendor quality stats, Vendor quality page and API, live calls with hang-up, fraud and operational alerts with optional auto-suspend, quality-aware routing): ASR/ACD/PDD stats, alerts, live calls view, and dashboards.
8. **Minimal PBX** (done; all 11 self-test scenarios pass on the live switch): extensions, IVRs and DIDs belong to customer accounts. Extensions dial 2-6 digits internally and 7 or more digits out, through the account's LCR, limits, funds and billing (`lcr.lua`, shared with carrier traffic). Unanswered calls go to voicemail, and `*97` checks it. The IVR plays an uploaded WAV greeting and acts on one key. Carrier-delivered DIDs reach an extension, IVR or voicemail for free. WebRTC goes through nginx `wss://<host>/ws` to the loopback WSS. A JsSIP web phone is in the admin UI and the portal. SIP users are generated into `directory/pbx/` by `PbxSync`. CDRs have a `direction` (carrier, pbx_out, pbx_in, pbx_local).

## Deploy model

The project ships as an installer (`install.sh` plus `installer/steps/`), so anyone can install it on their own EL9/EL10 server. `deploy/` holds the config templates; `@SS_VAR@` placeholders are filled in from `/etc/softswitch/softswitch.conf`. Nothing is hand-edited on servers. Change the repo and re-run the installer.

FreeSWITCH is built from public source (signalwire/freeswitch, freeswitch/sofia-sip, freeswitch/spandsp). No SignalWire token or paid repo is needed.

STIR/SHAKEN (optional, Settings → STIR/SHAKEN) uses mod_sofia's built-in support, so the installer also builds signalwire/libstirshaken with signalwire/libks and benmcollins/libjwt. If they fail to build, FreeSWITCH is built without them and the feature shows as unavailable. Known limits of mod_sofia's implementation: it fetches the caller's certificate on every verified call (there's no cache), it signs the number exactly as sent to the carrier (tech prefix included), and it reads the key and roots only when FreeSWITCH starts.

## Later

- Support more operating systems (Debian/Ubuntu).

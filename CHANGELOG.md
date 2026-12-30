# Changelog

## v2.12.0 (2026-12-29)

### Added
- **Settings → Logs now says why a call was refused.** Under each SIP response of 400 or more (a 403, 503...), the log shows the reason in plain words, found by the message's Call-ID: for example "Refused by the switch (account_inactive): The account is suspended or closed. Customer ACME01." When the switch sent the call on to carriers, it lists each carrier tried and its answer ("#1 CARRIER / Main via gw1: 403 (CALL_REJECTED)"), and says when a carrier's own 403 is the one the caller saw. A refusal with no call record says it happened before routing (a source address that isn't allowed, a wrong or missing SIP password, or a login that isn't set up). The normal 401 digest challenge is left alone.
- **Settings → Logs: copy what you need.** Each SIP message has a Copy button (with its time, addresses and the reason it was refused), there is a Copy all button for the SIP messages and one for the FreeSWITCH log lines, and the text can be selected with the mouse (the message header is no longer a button, so part of a line can be copied).
- **SIP scanning is banned automatically.** An address that isn't a customer, carrier or device but makes 3 calls in 15 minutes that the switch refuses ("no customer matches the sender") is put on the firewall blacklist for 7 days, labelled **SIP Scanning-AUTO** (Settings → Firewall), and a new alert **SIP scanning** (on by default; Alerts → Rules sets the count, minutes and days) says for example "IP 203.0.113.50 with header User-Agent: friendly-scanner tried 3 calls in 15 minutes and failed: banned until 2027-01-05 10:00 UTC". Trusted, whitelisted, private and customer or carrier addresses are never banned. Unban one from Settings → Firewall.
- The call record keeps the caller's User-Agent header, so a scanner can be recognised.
- The reasons on a call record's page (and in the AI diagnosis and alerts) cover more refusals: the call limits, the calls-per-second limit, banned, unassigned and switched-off DIDs, unknown extensions, extensions not allowed to call out, and "no customer matches the sender".

## v2.11.2 (2026-12-17)

### Fixed
- **A North American DID dialled as 10 digits now stays on the switch.** DIDs are saved as the provider delivers them (usually 1NXXNXXXXXX), but the on-switch check in v2.11.1 only looked for the number exactly as dialled. A customer calling 9054916800 for the DID 19054916800 was still sent to a carrier, which answered 404 UNALLOCATED_NUMBER. The check now tries the number with and without the leading 1. A new self-test scenario dials one of our DIDs as 10 digits.

## v2.11.1 (2026-12-16)

### Fixed
- **Calls to a number we host no longer go out to a carrier.** Before routing any call out (calls from customers by IP, from a device's SIP trunk login or PBX, from an extension, and calls a DID forwards), the switch now checks whether the number is one of its own DIDs. If it is, the call is delivered on the switch, to the DID's destination. It is free, and it shows in the caller's call records as a PBX call with the DID. Before, this check only ran on the number as the carrier sent it, so calls from PBX phones and device trunk logins, and numbers dialled with a tech prefix or without the leading 1, still went out. A DID that is banned, unassigned or switched off plays its message instead of going to a carrier. Calls between our own numbers that forward in a circle are cut off after 3 hops.
- The self-test has two new scenarios for this (a device trunk login and an extension calling one of our DIDs).
- A tariff built from several carriers lists them in name order in its import history (the order used to depend on the database).

## v2.11.0 (2026-12-15)

### Security
- **API tokens follow their creator's access.** A token stops working when the user who made it is removed, and only does what that user's role can still do: demote an admin and their tokens lose the same access. This includes customer tokens an admin made. Customer tokens made in the portal keep working while their creator still belongs to that customer.
- **Account edits follow the role matrix.** Anyone who can edit customers could also change billing fields (credit limit, billing type, tax region, billing profile, currency, billing email) and routing fields (tariff, routing plan, call limits, dialing rules, STIR/SHAKEN, a carrier's routing record). A role that can't change a field now gets an error on it. Operations can still suspend accounts. The same applies in the REST API.
- **The SIP capture pauses when the disk is nearly full.** A new check (`softswitch-capture-guard`, every minute) stops the capture when less than 10% of the disk is free and starts it again at 15%. Set `SS_CAPTURE_MIN_FREE_PCT` in `/etc/softswitch/softswitch.conf` to change the floor. A new alert, **SIP capture paused**, is on by default, and Settings → Call captures shows the state.
- The device edit page no longer shows a device's SIP trunk password to roles that can't change routing (Read-only, Billing). They see that one is set.
- PBX extension names can't contain `$`, and extension SIP passwords use the same letters, digits and `! # % * + , . / : = ? @ ^ _ ~ -` as device passwords. A `$` already saved is written safely into the FreeSWITCH directory.
- Call-record (PCAP) extraction holds at most 64 MB of packets per call, and reads the capture in two passes so it doesn't keep every fragment in memory.
- The DID export (CSV) prefixes cells that start with `=`, `+`, `-` or `@`, as the other exports do, so a spreadsheet doesn't run them as formulas.
- Rate imports drop exact duplicate rows with one sort instead of a row-by-row self-join, so a file of repeated lines can't tie up the database. The uploaded file is deleted when the import finishes, fails or its worker dies.
- A changed or reset password signs out every other session.
- Backups and scheduled reports over SFTP need the server's host key fingerprint, and refuse any other server.
- Settings → Backups is for owners only (a backup holds the app key and the whole database).
- Only owners and admins can add or edit carrier SIP trunks (the gateway hosts the firewall trusts). Other roles can see them.
- Password reset links are built from the configured site address.
- PBX extension passwords, voicemail PINs and the admin web phone are only for roles that can change routing.

## v2.10.0 (2026-12-11)

### Added
- **Bi-directional lines per carrier.** The carrier form has a new *Max concurrent calls bi-directional*, next to the inbound and outbound limits, for carriers with one two-way trunk: calls in (to its DIDs) and out (calls we send it) count together. For example, 100 lines can be used as 60 in + 40 out. The inbound and outbound limits still apply on their own; leave them empty to let either side use all the lines. A call in over the total is refused with 503 (`channel_limit`), and the caller hears the "Too many calls" message.
  - **Calls out are diverted before the lines fill up**, so callers on the carrier's DIDs don't get busy signals. *Divert calls out at* (default 85%): from then on, new calls out go to the routing plan's other carriers for the number, cheapest first, **even at a loss** (a buy rate above what the customer pays). They keep going elsewhere until fewer than *Back to normal under* (default 50%) of the lines are in use. Then calls out go to the carrier as usual again. The carrier page shows when calls out are being diverted.
  - A new alert, **Carrier lines full** (on by default), emails the alert address when a carrier reaches its divert point ("at 85% of its 100 bi-directional lines: new calls out go to other carriers, even at a loss, until under 50%"), and when calls in are refused because all the lines are in use. It resolves when the carrier is back under its resume point.
  - Counted across all FreeSWITCH servers when Kamailio is in use. The REST API has `max_total`, `divert_at_pct` and `resume_below_pct` on trunks.
  - The self-test has three new scenarios: a DID call is refused while the carrier's only line has a call out, a call out isn't sent to a carrier whose lines are full, and calls out stay diverted until the carrier is under its resume point.
- **Reports: Carrier peak concurrent calls.** A new section for summary reports (Settings → Reports; tick it on an existing report to add it). For each carrier it shows the most calls you had up with it at once, and when. For example: "Vendor peaked at 30 concurrent calls, 10:00-11:00".
  - It counts calls out to the carrier's trunks (from the INVITE to the end, ringing included, since that holds a channel) and calls in to the DIDs it provides. It shows them together and apart, next to the carrier's channel limits.
  - A daily report lists every hour. Weekly and monthly reports list each day's peak and the hour it happened.
  - Times are in the report's time zone. The AI analysis sees these figures too, so it can point out carriers running close to their limits.

## v2.9.0 (2026-12-09)

### Added
- **Error message for "Destination not allowed" (403).** Settings → Error messages has a new entry. When a customer calls a number its dialing rules don't allow (for example another country, while it may call Canada and the USA only), the caller hears a message before the call is refused, instead of just a failed call. As for the other messages, choose the built-in one ("I'm sorry, your call cannot be completed as dialed."), your own recording, or none. It plays the way *How messages play* says (on an answered call, by default). Customer calls refused for other reasons still get the SIP error only, so their carriers can try another route straight away.

### Fixed
- Settings → Error messages: *Too many calls* now says it also plays when a customer is at its concurrent calls limit (Max concurrent calls + burstable lines), not only when the DID's carrier is at its inbound limit.

## v2.8.1 (2026-12-09)

### Changed
- **Error messages now play on an answered call by default.** Many carriers ignore early media: they play their own ringing to the caller instead of the message, and some retry the call when it's refused, so the caller hears ringing for a long time. The switch now answers the refused DID call, waits a second, plays the message and hangs up, so every carrier passes it on. The call record still shows a refused call (not answered, nothing billed) with its reason and SIP error. The caller's phone company sees a short answered call. To keep the old behaviour, choose *Play it before answering (early media)* at the top of Settings → Error messages.

## v2.8.0 (2026-12-08)

### Added
- **Burstable lines per customer.** On the account form, next to Max concurrent calls (and in Settings → Client defaults, for new customers): extra lines on top of Max concurrent calls, for customers who pay for room to burst when they get busy. For example, 10 concurrent calls + 10 burstable lines lets the customer have up to 20 calls at once. 0 means no extra lines, never unlimited. Without a Max concurrent calls, the customer has no limit and burstable lines don't apply. The account page shows the total ("10 + 10 burstable = 20 lines"), and so does the customer portal. To bill the monthly fee, create a monthly item under Billing → Billing items (for example "Burstable line") and add it to the customer's bill.
  - The self-test has new scenarios: a call over Max concurrent calls uses a burstable line and the next one is refused, a DID call counts with calls out, and a DID call forwarded out counts only once.

### Changed
- **Max concurrent calls now counts calls in as well as calls out.** Calls to a customer's DIDs now count against its limit (Max concurrent calls + burstable lines), together with its calls out; before, only calls out counted. A call over the limit is refused with 503 and the reason `channel_limit`, and the caller hears the "Too many calls" message (Settings → Error messages). A DID call forwarded out (to a phone number, by a device) counts once. **Check customers that receive DID calls before updating:** if their Max concurrent calls was sized for calls out only, raise it or add burstable lines.
- The customer portal's *Calls in progress* now counts calls in as well as out, like the admin dashboard.

## v2.7.0 (2026-12-08)

### Added
- **Error messages for refused DID calls (Settings → Error messages).** When a call to one of your DIDs is refused, the caller now hears a message before the SIP error, instead of just a failed call. The message plays as early media, so the call is never answered and the caller isn't charged. For each reason, choose the built-in message (FreeSWITCH's own English prompts, e.g. "I'm sorry, your call cannot be completed as dialed. Please check the number and try again."), upload your own WAV recording, or turn the message off.
  - Reasons: DID not assigned (404), DID deactivated (404), DID banned (403), customer suspended (403), caller blocked (403), too many calls (503).
  - Calls from customers to other numbers are still refused with the SIP error only, so their carriers can try another route straight away.
  - The self-test has a new scenario: a call to an unassigned DID hears its message, then gets 404.

### Fixed
- A call to a DID that isn't assigned to a customer (status Free) was recorded with the reason `did_deactivated`. It now has its own reason, `did_unassigned`.
- **Backups failed since v2.5.0** with "permission denied for schema kamailio". Backups now leave out Kamailio's schema (only its temporary call state, which the installer recreates), as they already leave out the high-availability schema. **Run a backup after updating** (Settings → Backups → Run now) to make sure you have a recent one.
- **One over-long alert title stopped every alert.** The *Backup missed* alert quoting that pg_dump error was too long to save, and the failure stopped the alert check each minute, so no other alert (fraud included) could open either. Alert titles are now cut to fit.

## v2.6.1 (2026-12-08)

### Fixed
- **Dashboard: Calls in progress now counts every call.** It counted only outbound customer calls, so inbound DID calls (and PBX calls) never showed. It now uses the same live view as the Live calls page and refreshes every 10 seconds (it was every 30).

## v2.6.0 (2026-12-07)

### Added
- **International fraud cap per customer.** On the account form, under Dialing rules (and in Settings → Client defaults, for new customers): a maximum number of calls per hour, a maximum spend per hour (in the customer's currency, at their tariff's prices), or both, for calls outside Canada and the USA. Empty means no limit.
  - Calls over the cap are refused with 403 and the reason `intl_call_cap` or `intl_spend_cap` in their call record.
  - The hour is a rolling one: the international calls routed in the last 60 minutes count, at their sell cost once they've ended and at their cost so far while they're up.
  - A call is cut off where it alone would reach the spend cap. Calls up at the same time are each checked against what had been spent when they started, so together they can go past it; set a calls-per-hour cap as well to bound that.
  - The cap works whether or not the built-in billing is on.
  - The account page shows the cap, and the international calls and spend counted against it in the last hour.
  - The self-test has a new scenario: with a cap of one call an hour, the second call is refused.
  - A new fraud alert rule, *International cap reached* (on by default; it can suspend the customer automatically if you turn that on), opens when a customer's calls are refused for it.

## v2.5.0 (2026-12-07)

### Added
- **Kamailio as the SIP edge for carrier traffic.** Customers and vendors now talk only to Kamailio, on the same carrier port as before (5080), and FreeSWITCH moves behind it on loopback. Routing, rates, failover, STIR/SHAKEN and call records work exactly as before; carriers see the same address and port, so **nothing changes on their side**. What's new:
  - **Carriers only ever see Kamailio.** It hides FreeSWITCH completely (its addresses never appear in the SIP messages carriers receive), and calls to vendors and to customer devices go out through Kamailio too, over UDP, TCP or TLS as before.
  - Call records still show the caller's own address as the source IP.
  - A gateway's outbound proxy, and gateway registrations with vendors, go through Kamailio (vendors are given Kamailio's address to send their calls to).
  - **Settings → System health** checks every 15 seconds that Kamailio answers on the carrier port, with a new alert rule, *SIP edge (Kamailio) down* (on by default, after 2 minutes).
  - On a high-availability pair, Kamailio runs on the main server and starts on the backup when it's promoted, like FreeSWITCH.
  - This is the first step towards spreading calls over more than one FreeSWITCH server.
- **Kamailio counts channel and CPS limits.** Customer channel and CPS limits, DID provider inbound limits, device (SIP login) limits and vendor trunk channel limits are now counted by Kamailio, which sees every call, so they will still hold when calls are spread over several FreeSWITCH servers. A call over a limit is refused with 503 as before, with the same reason (`channel_limit`, `cps_limit`) in its call record, and a full vendor trunk is skipped for the next one in the route. FreeSWITCH keeps counting too, so a single server behaves exactly as before.
  - A CPS window starts with the call that opens it, the same way in Kamailio as in FreeSWITCH.
  - The self-test has two new scenarios: a second call over a channel limit, and a call too soon for a CPS limit, are both refused.
  - Restarting Kamailio forgets the channel counts of calls already up (until they end, FreeSWITCH's own count still applies on each server).

- **Media nodes: more FreeSWITCH servers behind Kamailio.** List them in `SS_MEDIA_NODES` on the main server, and install each one from the join file the main server writes (README, "Media nodes"). A media node runs FreeSWITCH only. Carriers keep talking to the main server, whose Kamailio spreads their calls over every node and stops using a node that doesn't answer (a call it doesn't take within 5 seconds goes to another). Routing, limits, billing and call records stay on the main server.
  - Calls to your DIDs, and the self-test, stay on the main server, where the PBX features are.
  - Vendor gateways reach the nodes within 15 seconds of a change (only the main server registers with vendors). STIR/SHAKEN works on nodes too; a new certificate needs a FreeSWITCH restart there.
  - Live calls lists every node's calls (with the node they're on) and can hang them up. Settings → System health checks each node, with a new alert rule, *Media node down* (on by default, after 2 minutes). The metrics include each node.
  - Nothing changes on a server without media nodes.

### Fixed
- A fresh database (e.g. for the test suite) could fail to migrate, because one function's columns had changed in a later update.
  - The update installs Kamailio 6.1 from the Kamailio project's official, signed packages and **restarts FreeSWITCH once** (its carrier profile moves to loopback), which drops calls in progress: update in a quiet window. PBX phones are not affected and keep registering to FreeSWITCH on 5060. To keep carriers talking to FreeSWITCH directly, set `SS_KAMAILIO=no` in `/etc/softswitch/softswitch.conf` before updating.

## v2.4.0 (2026-12-06)

### Added
- **STIR/SHAKEN, optional** (Settings → STIR/SHAKEN). Off by default, and the switch works exactly as before while it's off: Identity headers your customers send still go to your carriers unchanged. When it's on:
  - **Signing:** paste your STIR/SHAKEN certificate, its private key (EC P-256, stored encrypted, never shown again) and the https:// address where you publish the certificate (x5u). Then set each customer to attestation **A**, **B** or **C** (or *Don't sign*) on its form. Their calls to carriers, and PBX extensions' outside calls, are signed. A call that arrives already signed is passed on unchanged, not signed again.
  - **Verifying:** paste the STI-PA's trusted root certificates, then set each customer to *Check and record the result* or *Check, and refuse bad signatures* (SIP 438). Unsigned calls are let through. The result (e.g. `TN-Validation-Passed-A`) is shown on the call record, along with the attestation the call was signed with.
  - Turning it on or off, and the per-customer settings, apply to the next call. A new certificate, key or root list needs a FreeSWITCH restart, which the page reminds you about.
  - The installer builds SignalWire's open-source libstirshaken (with libks and libjwt) and links FreeSWITCH to it, so **this update rebuilds FreeSWITCH** (allow extra time) and restarts it. If those libraries fail to build, FreeSWITCH is built without them and the page says STIR/SHAKEN isn't available. `SS_STIR_SHAKEN=no` in `/etc/softswitch/softswitch.conf` skips them.

## v2.3.0 (2026-12-06)

### Added
- **Block countries, or allow only some** (Settings → Firewall → Countries). Choose *Block these countries* or *Allow only these countries* and pick the countries. New connections from elsewhere are dropped for everything on the server (PBX phones, admin pages, SSH). Never affected: the whitelist, customers' and carriers' SIP trunks, private networks, the HA backup server, port 80 (Let's Encrypt checks) and replies to calls and connections the switch makes itself. Blocking more is applied for 3 minutes first and undone automatically unless you confirm it, like the lockdown, and you can't block the country you're connecting from unless your address is whitelisted. The page shows which country your address is registered in and how many packets the country rules have dropped. The country data comes from the five regional internet registries (ARIN, RIPE NCC, APNIC, LACNIC, AFRINIC), with no account or licence key needed: click *Download* once, and it updates every week while countries are in use.
- **Alerts in Slack, Microsoft Teams or your own system.** The new **Settings → Alert channels** page posts each new alert to a Slack channel, a Teams channel (through a Teams *Workflows* webhook) or any web address, as well as emailing it. For each channel you choose all alerts or critical ones only, and whether to post again when an alert is resolved. Saving a channel, or *Send a test*, posts a test message, and the page shows whether the last message got through. Webhook requests are JSON, signed with an HMAC-SHA256 signature (`X-Junction-Signature`) so your system can check they came from your switch. Webhook addresses are stored encrypted and never shown again. The Alerts page links to the new settings page.

## v2.2.2 (2026-12-05)

### Changed
- **Answered calls are green** on Call records, the call's page and the customer portal's call list (they were blue).
- **Settings → Logs uses the full width** of the page, and both SIP messages and the FreeSWITCH log now show the **newest at the top** (the FreeSWITCH log was oldest first), with a *Newest at the top* box to flip the order.

## v2.2.1 (2026-12-05)

### Changed
- **Missed calls are no longer counted as rejected or failed.** A call the caller hung up before it was answered (SIP 487, ORIGINATOR_CANCEL) shows as **Missed** in purple on Call records and on the call's page (and on its carrier attempt). The Outcome filter has a *Missed* choice, and *Failed* and *Rejected* no longer include missed calls. The dashboard and summary reports show missed calls separately.

### Fixed
- **Calls with no SIP code or hangup cause recorded were left out** of the *Failed* and *Rejected* filters and counts.

## v2.2.0 (2026-12-06)

### Added
- **Alerts for refused calls**: a customer's calls refused with **403 destination_not_allowed** (outside their dialing rules) or **503 no_sell_rate** (no rate in their tariff) now open an alert, emailed once per customer with the numbers they tried. It resolves by itself when the refusals stop, and emails again if they start again. On by default (any refused call within 15 minutes); the number of calls and minutes can be changed, or the alerts turned off, under Alerts → Rules.

### Changed
- **Busy calls are no longer counted as failed.** A call that wasn't answered because the called party was busy (SIP 486 or 600, USER_BUSY) shows as **Busy** in orange on Call records and on the call's page (and on its carrier attempt). The Outcome filter has a *Busy* choice, and *Failed* no longer includes busy calls. The dashboard's *Failed* figure and the summary reports leave busy calls out and show them separately. ASR still counts a busy call as an unanswered attempt, as is standard.

### Fixed
- **"Rejected before routing" no longer counts answered internal PBX calls** (they never need a carrier).

## v2.1.0 (2026-12-05)

### Added
- **Settings → Logs**: search what the switch saw, by IP address, phone number, SIP username or Call-ID, over the last 5 minutes to 24 hours. *SIP messages* lists every SIP message on the SIP ports (newest first, click one for the whole message), including ones the firewall dropped, so you can see whether a phone or PBX's packets arrive at all and what the switch answered (401, 403…). *FreeSWITCH log* shows FreeSWITCH's own log lines (authentication failures, refused registrations, errors). *Keep refreshing* searches again every 10 seconds while a device tries to connect. SIP messages are recorded while Settings → Call captures is on.
- **Settings → API Keys**: save an API key for ChatGPT (OpenAI) and/or Claude (Anthropic), and optionally the model to use (Claude Opus 5.5 and GPT-5 by default). Keys are stored encrypted, only their last 4 characters are ever shown, and saving one tests it.
- **Diagnose a call with AI** (Call records → a call → *Diagnose with AI*, under the PCAP button): opens a page in a new tab where you say what was reported ("no audio"), choose ChatGPT or Claude, and get a report: what happened, the likely cause with the evidence (SIP messages, SDP, media counters) and what to check or fix. Ask follow-up questions in the same conversation. The AI is sent the call record, both legs' media statistics and SDP, and the SIP messages from the call's capture.
- **Media statistics are kept for every call**: codec, media addresses, audio packets in and out, MOS and jitter, and both SDPs, for the caller's leg and each carrier attempt. The call page shows packets each way (zero in one direction is highlighted on an answered call), codec and MOS.
- A separate background worker (`softswitch-queue-ai`) asks the AI, so a slow answer never holds up the switch's other jobs.
- **Summary reports** (Settings → Reports, which replaces Scheduled reports): a report can now be a summary of the day (or week, or month) instead of a call records CSV, emailed as the message itself to whoever you choose and kept on the server to view. It covers: total calls, received and made, total minutes, ASR and ACD compared with the period before; the top 5 customers, carriers and destinations; calls by hour; why calls failed and carriers answering with errors; possible abuse and fraud (calls from unknown IPs such as SIP scanners, refused calls, customers with mostly very short calls, sudden traffic spikes); carriers with the worst answer rates; revenue and margin; and alerts raised. Choose the sections, and optionally an AI (ChatGPT or Claude) that reads the figures (totals only, never individual calls) and writes what needs attention, signs of abuse and recommendations. If the AI can't answer, the report still goes out and says why.

## v2.0.1 (2026-12-04)

### Fixed
- **Fixed issue with Device Status devices not showing registered when they were connected.** The web server isn't allowed to talk to FreeSWITCH (SELinux), so the page couldn't read the registrations and showed every device as Unknown. The scheduler now reads them every 15 seconds and the page shows that reading, as System health does. If the reading stops coming, the page says the scheduler isn't running.

## v2.0.0 (2026-12-04)

### Added
- **Carrier rules** (on each carrier's page): change the number sent to that carrier only. A rule has a name, Cut, Add and an optional min and max length: when a dialled number starts with Cut and its length fits, Cut is replaced by Add. For example Cut `611`, Add `19058507060` sends calls to 611 to a support number, and Cut `1868`, Add `0111868` sends Trinidad in the carrier's international format. The longest matching Cut wins. Rules can be switched on and off, and a "Try a number" box shows what would be sent.
- **Failover device** (Routing → PBX/Devices → a device): if a call to the device can't connect (offline, an error, or its SIP trunk isn't registered), it goes to another device of the same customer instead, which then follows its own settings (its call flow, or its own failover). Busy and unanswered calls don't fail over. The failover must be another of the customer's devices that calls are sent to; a device can't fail over to itself or in a loop, and a device that others fail over to can't be deleted or switched to receiving calls until they're changed.
- **Device Status** (Routing → Device Status): every device reached over a SIP trunk (username & password), with whether it is connected (registered with the switch) right now, where it registered from and its PBX software. Not-connected devices are listed first, and the page checks again every 15 seconds.

### Fixed
- **411 and 611 are treated as Canada/USA service numbers**, like 211 and 911: before, they matched Switzerland's (41) and Australia's (61) rates, and were refused for customers limited to Canada/USA.
- **Browser tab titles say Junction**, for example "Alerts - Junction", instead of "Alerts - Laravel".

## v1.1.0 (2026-11-25)

### Security
- **SECURITY.md** says how to report a vulnerability privately, and which versions get fixes.

### Added
- **Backups every hour**: Settings → Backups has a new *How often* choice, every night (as before, the default) or every hour at the minute you choose. Hourly backups are all kept for a day; after that only the last one of each day is kept, up to *Keep for* days. Copies sent by SFTP or S3 are thinned the same way.
- **Runbooks** (`docs/RUNBOOKS.md`): step-by-step fixes for restoring from a backup, failing over to the backup server, a firewall lockout, an expired certificate and FreeSWITCH not starting. They also set the recovery targets: at most 1 hour of lost data, and calls flowing again within 1 hour.

### Fixed
- **Backups could stop for up to 6 hours after an update or a restart.** If the scheduler was restarted while it was checking whether a backup was due, the check's "already running" lock stayed behind and blocked backups until it expired. The scheduler now clears its leftover locks when it starts.

### Changed
- **The call routing function has one definition** (`web/database/sql/softswitch_route.sql`), applied after every database update. Before, ten database migrations redefined it in turn, and four of them built theirs by find-and-replace on the previous one, so changing an old one could silently break the later ones. The function itself is unchanged (checked against a running server).
- **Automatic checks on GitHub**: every push runs the frontend build, the type check and all tests on PostgreSQL, and Dependabot proposes updates for Composer, npm and GitHub Actions each week. (The settings were in the wrong folder, so neither had ever run.)

## v1.0.16 (2026-11-25)

### Security
- **The running app can no longer change its own code.** The web app, background jobs and scheduler can read the program files but only write their data folder (`storage/`). Before, a flaw in the app could have been used to plant code that stayed. In detail:
  - the program files and settings file (`.env`) belong to root;
  - the cached settings and routes, which are program code too, are made by the installer as root;
  - Composer and npm, which run other people's install scripts, now run as their own user (`softswitch-build`) in a separate copy that holds no passwords, never as root or as the app;
  - the web server can read only the public files (`public/`), not the rest of the app or its settings.
- **Every Junction service runs in a systemd sandbox**: the web app (PHP-FPM), background jobs, scheduler, FreeSWITCH, SIP capture and high availability. Each one can only write the folders it needs, sees no home folders, devices or kernel settings, and can't load kernel modules or change the clock. Where nothing needs sudo (the web app, FreeSWITCH, high availability), the service can't gain privileges at all.
- **Updates are signed.** `update.sh` now installs the newest *release* (not the latest unreleased code), and only after checking that it is signed with the Junction release key. Your server keeps that key in `/etc/softswitch/release-signers` and never takes a new one from an update, so even someone who took over the GitHub repository couldn't push code to your server. `sudo ./update.sh --main` still installs the latest code for testing, with a warning that it isn't signed. Updating to this version is the last unsigned update: it saves the key, and every update after it is checked.
- The project documents no longer name the development test server (hostname, IP address, login) or customer details.

## v1.0.15 (2026-11-23)

### Fixes
- Security: the installer's frontend build log moved from the app user's home folder to `/var/log/softswitch-install/frontend-build.log` (root only). Where it was, the app user could have pointed it at another file and had the installer overwrite that file as root.
- The Grafana dashboard works when shared externally (Grafana's public dashboards): it no longer has a "Server" variable, which public dashboards don't fill in, so every panel showed "No data". With several servers in one Grafana, the panels add them up as before. Download it again from Settings → System health and import it over the old one.

## v1.0.14 (2026-11-22)

### Fixes
- Settings → System health: the sample Prometheus configuration was nearly invisible (light text on a light background).
- Updating no longer stops when the operating system's package mirrors are briefly out of step (for example "cannot install the best candidate" for libcurl-devel): the installed version is kept.
- The web app's build step is retried once if it fails, and its output is kept in `/var/lib/softswitch/frontend-build.log` instead of being thrown away.

## v1.0.13 (2026-11-22)

### Grafana
- **Call quality in Grafana**: the metrics now include ASR, ACD, PDD and failed attempts by reason (busy, no answer, congestion, rejected) per carrier trunk, and calls, ASR, ACD and PDD per customer, over the calls that ended in the last 15 minutes. Short calls that start and end between two Prometheus reads are counted too. The Grafana dashboard has a new *Call quality* section; download it again from Settings → System health and import it over the old one.
- Settings → System health now explains the Grafana Cloud setup (Connections → Metrics Endpoint, no Prometheus to run) and that a Grafana data source can't point at the switch directly.

## v1.0.12 (2026-11-22)

### System health
- **Settings → System health**: one page showing whether everything is working: the scheduler, FreeSWITCH and its SIP profiles, background jobs, call records being saved, disk space, backups, the SSL certificate and the monthly call record tables. Also shows CPU, memory, disk, bandwidth per network interface, FreeSWITCH call legs and calls per second, and the database size month by month. It refreshes every 15 seconds. Admins of every level can see it.
- **Server alerts**: new rules on the Alerts page, on by default, emailed like the others and resolved automatically once fixed:
  - FreeSWITCH down for 2 minutes, or a SIP profile not running
  - disk 90% full
  - background jobs stuck for 10 minutes
  - call records not saved for 10 minutes
  - the last backup failed, or no backup for 26 hours
  - the certificate expiring within 14 days
  - next month's call record table missing

  Thresholds can be changed under Alerts → Rules.

### Grafana
- **Metrics for Grafana**: `/api/v1/metrics` gives CPU, memory, disk, bandwidth, active calls (in total and per customer), calls per second, FreeSWITCH, open alerts, backups, certificate expiry and database size in Prometheus format. It needs an API token with the new *Read server metrics* permission. A ready-made Grafana dashboard can be downloaded from Settings → System health, which also has a sample Prometheus configuration.

## v1.0.11 (2026-11-21)

### Call records
- **Call records are stored by month**, so they stay fast as they grow: a search over a date range only reads those months, however many years are kept. Nothing changes in how you search, view or export them, and **no call record is ever deleted**.
- The update moves the existing records into the new layout once (every record is copied and counted before the old table goes, in one step). The coming months are made automatically each night, and a record dated outside them is still kept and filed into its month.

## v1.0.10 (2026-11-21)

### Backups (Settings → Backups)
- **Nightly database backups**, on by default at 02:00 (UTC until you pick your time zone), kept 7 days on the server. Run now makes one straight away; each backup can be downloaded (after confirming your password) or deleted.
- **Copies off the server:** by email (attached up to 10 MB), by SFTP, and to Amazon S3 or S3-compatible storage (DigitalOcean Spaces, Wasabi, Backblaze B2, Cloudflare R2, MinIO and others). Each destination has its own "keep for" days (0 = never delete there).
- **Encryption:** with a backup password, backups are encrypted (AES-256) and also carry the app key, which a new server needs to read saved SIP and SMTP passwords. Copies sent off the server need a password unless you tick "Send them unencrypted".
- A failed backup or upload is shown on the page and emailed. A backup is skipped rather than fill the disk. The backup (standby) server doesn't make its own.
- How to restore is on the page and in README.txt inside every backup.

### Audit log (Settings → Audit log)
- **Who changed what:** every change made in the admin pages, the customer portal and the REST API, with the old and new values, plus sign-ins, sign-outs and failed sign-ins, with the user and IP address.
- Passwords, keys and other secrets are never stored, only that they changed. Requests that were refused (validation, access level) aren't logged.
- **Only owners and admins can see it**; only owners can change how long entries are kept (default 1 year). Nobody can edit or delete entries.
- Search, and filter by admin, type of record, sign-ins, admin/portal/API and dates. Click an entry to see each field that changed.

## v1.0.9 (2026-11-20)

### Search
- **DIDs:** the search finds a number, a comment or a customer (name or account code). A "Search in" option next to it limits the search to one of them. The customer filter is now a searchable dropdown.
- **New or edit PBX/Device:** the Customer dropdown is searchable. It narrows as you type the name or account code.
- **PBX:** a search box at the top narrows the customer list by name or account code.
- **PBX/Devices:** a search box narrows the list by PBX/Device name or customer, and the customer filter is a searchable dropdown.

## v1.0.8 (2026-11-20)

### Routing
- **Fixed: a call stopped at the first carrier that refused it.** The switch only tried the next carrier in the LCR group for a few answers (408, 480, 488 and 5xx). Any other refusal, such as 403 Forbidden, went straight back to the caller, even with more carriers left to try.
  - Now every failed attempt moves on to the next carrier, up to the LCR group's maximum attempts.
  - Only answers about the called party end the call: 486 or 600 (busy), 487 (the caller hung up), 603 (declined), 604 (the number doesn't exist anywhere), or ringing with no answer.
  - The call self-test has a new check: a carrier that refuses with 403, then the next carrier completes the call.

## v1.0.7 (2026-11-19)

### Carrier SIP trunks
- **Send calls from port 5060:** each carrier SIP trunk has a new **Send calls from** option (under Advanced options). Choose port 5060 for carriers that only accept calls from 5060. The default stays 5080 (the carrier port), so existing trunks don't change. TLS trunks always send from the carrier port.
- Carriers could already send calls to either port: 5060 accepts calls from carrier IPs without a password and routes them like 5080. The installer's summary now says so.

## v1.0.6 (2026-11-19)

### Blocked numbers
- **Customers → a customer → Blocked numbers:** exact numbers this customer can't call, or can't receive calls from, or both. For example, a number the customer doesn't want its users calling, or a retired number that was used for call forwarding.
  - Only for that customer: other customers on the switch can still call the number.
  - Outgoing calls are refused (403) from every device, PBX extension and call forward.
  - Incoming calls to the customer's DIDs are refused (403) when the caller's number is on the list.
  - Numbers can be typed in any format; a 10-digit Canada/USA number gets its 1. Each one can have a reason, and what it blocks can be changed later.

### DIDs
- **The Customer field is searchable**, on the DID form and in the DID import's "Customer for all rows". Type part of a customer's name or account code to narrow the list. Arrow keys and Enter work too.

## v1.0.5 (2026-11-18)

### Emergency and service numbers
- **Fixed: only carriers with the exact number get these calls.** 211, 311, 511, 711, 811, 911, 933 and 988 now only match a rate for that exact number (for example `911`).
  - Before this, they also matched country rates that begin with the same digits, so any carrier with an India (`91`) rate could get a 911 call. 988 matched Iran (`98`), 933 Afghanistan (`93`), 711 Russia (`7`), and so on.
  - The customer's tariff needs the exact number too. Without it, the call is refused (no rate) rather than billed at a country's rate.
- **911, 933 and 988 are never refused for margin.** They go to the carrier even when it costs more than the customer's rate, so a 0 rate in the tariff (free emergency calls) works.

## v1.0.4 (2026-11-18)

### Emergency numbers
- **911, 933 and 988 skip the funds check.** A prepaid customer with no balance, or a postpaid one over their credit limit, can still make them, and the call isn't cut off when funds run out. They're still rated and billed from the tariff afterwards. 211, 311, 511, 711 and 811 still need funds.
- **Fixed:** the 3-digit service numbers from 1.0.3 weren't covered by a billing profile's unlimited or included Canada/USA minutes when the call was billed. They were still read as country codes at that step (911 as India), so they paid the tariff rate. They're now covered as 1.0.3 said.

## v1.0.3 (2026-11-18)

### Dialing rules
- **Emergency and non-emergency 3-digit numbers are always allowed:** 211, 311, 511, 711, 811, 911, 933 and 988, whatever the customer's dialing rules.
  - Before this, customers on "Canada and USA only" or chosen countries were refused them (403). The numbers were read as country codes, for example 911 as India (+91) and 988 as Iran (+98).
  - They count as Canada/USA calls, so a billing profile's unlimited or included Canada/USA minutes cover them.

## v1.0.2 (2026-11-17)

### DIDs
- **Export:** Routing → DIDs has an **Export** button that downloads every DID, with all its fields, as a CSV. The current filters apply.
  - The columns match the import, so an export can be edited and imported back.
  - It also includes the customer and provider names, a readable destination, and when each DID was added and last changed.
- **New status: Free.** A DID with no customer yet, ready to be given to any customer.
  - Only the number and provider are needed: choosing Free on the DID form hides the customer, destination and language. The form now starts with the status.
  - Calls to it are refused as "not found" (404).
  - It works in imports too: status "free" (or "not assigned"), with the Customer column left empty.
  - Setting a DID back to Free clears its customer and destination.

## v1.0.1 (2026-11-17)

A minor fix to the updater.

### Updating
- **Fixed: the web UI kept showing "Update available" after an update.** After a `git pull`, which the README says to run once on older versions, `update.sh` said "Already up to date" and didn't install the new code. The server kept running the old version, so the dashboard was right to say an update was available.
  - The installer now records which code it installed.
  - `update.sh` installs whenever the code in the Junction folder differs from that record, however it got there.

## v1.0.0 (2026-11-17)

### High availability
- **A backup server kept in sync with the main one.**
  - The database is copied continuously over an encrypted connection (PostgreSQL streaming replication), usually within seconds.
  - Files are copied every minute: secrets, the app key, certificates, IVR greetings, branding and uploads.
  - Only the other server may connect, through both the firewall and the database's access rules.
- **Set up with three settings** in `/etc/softswitch/softswitch.conf`: `SS_HA_ROLE`, `SS_HA_PEER` and, on the backup, `SS_HA_PASSWORD`. Then run `sudo ./install.sh` on each server. The main server's install prints what to put on the backup.
- **The backup stays idle:** FreeSWITCH and the background jobs are stopped, and the admin UI shows only the sync status.
- **One-click failover:** an Owner or Admin clicks **Make this the main server** on the backup, or runs `sudo softswitch-ha promote` there. The backup starts taking calls; then you point your DNS name at it. `sudo softswitch-ha clone` turns the old main server into the new backup.
- **Monitoring:**
  - The main server's dashboard shows whether the backup is in sync.
  - A new alert, "Backup server not in sync", fires if the backup disconnects or falls more than 5 minutes behind.
  - The backup emails you if it loses contact with the main server, and again when it's back in sync.
- `sudo softswitch-ha status` shows where either server stands.
- The call self-test now sends its PBX and device test calls straight to the server it runs on, instead of to wherever the hostname points in DNS. So it also checks a backup that was just promoted, before DNS has moved.

### Installer
- **Fixed: on a new server, the install stopped silently in step 90**, right after installing PHP packages. It tried to empty the app's cache before the cache's database table existed. As a result, the admin login was never shown.
- If any step fails, the installer now names the command that failed, with its file and line, and tells you to re-run it. A step can no longer stop without saying why.
- On a new server, FreeSWITCH's first start can be slow, and the installer sometimes gave up at step 60 before it was ready. It now waits up to 3 minutes. If FreeSWITCH or a SIP profile still doesn't start, the installer shows FreeSWITCH's own error lines instead of just pointing at the log.
- Step 80 no longer prints php-fpm's help text. It checked the PHP config with an option that php-fpm doesn't support.
- Re-running the installer no longer prints SELinux's "already defined, modifying instead" notices.

## v0.1.2-beta (2026-11-15)

### Admin users and access levels
- **Settings → Admin users** (Owners only): invite people to manage the server, change their access level, or remove them. It also shows each person's 2FA status and when they were last active.
- **Five access levels:**
  - **Owner**: everything, including managing admins.
  - **Admin**: everything except managing admins.
  - **Operations (NOC)**: customers, carriers, rates, LCR groups, PBX, DIDs, live calls, call records and alerts. No billing or server settings.
  - **Billing**: customers, invoices, payments, billing items and profiles, taxes and billing settings. Can see routing and calls but not change them.
  - **Read-only**: can see everything except server settings, and change nothing.
- **Invitations:** the person gets an email with a link to choose their name and password. The link works once and expires after 7 days. If email isn't set up, you get the link to send yourself. Invitations can be resent or cancelled.
- The menu only shows what each person can open. Pages they can see but not change are marked "View only".
- Admins that already exist become Owners when you update, and so does the first admin the installer creates.

### Updating
- **`sudo ./update.sh`** downloads the latest version from GitHub and applies it, keeping your settings and data. `sudo ./update.sh <release>` switches to a specific release.
- When an update is available, the dashboard shows the command to run.

## v0.1.1-beta (2026-11-14)

### Junction
- The project is now called **Junction** (github.com/key2comm/Junction). The admin UI, SIP User-Agent and API title say Junction. Paths, services and the database keep their `softswitch` names, so upgrading changes nothing on disk.

### Dashboard
- The Server card shows the hostname, IP address, OS and app version.
- **App version** compares this server with the latest release on GitHub ("Up to date" or "Update available"). It checks every 6 hours, or on **Check now**.

### Billing items and billing profiles
- **Billing → Billing items:** a shared catalog of things to put on any customer's bill.
  - Each item has a name, a price, what it's charged "per" (ext, DID…), and monthly or one-time.
  - Prices are in each customer's own currency.
- **Billing → Billing profiles:** named plans made from items, plus how Canada/USA calls are charged:
  - pay per minute;
  - unlimited Canada/USA;
  - a monthly pool of included Canada/USA minutes, then the tariff rate.

  International calls always pay the tariff rate. Canada/USA means +1 except the Caribbean.
- **Billing plan on each customer's page:**
  - choose the profile;
  - change quantities or set the customer's own price;
  - add extra items;
  - see the included minutes used this month and the recent plan charges.
- **New customers:**
  - the New customer form has a Billing profile field;
  - Settings → Client defaults can pre-select one.
- **How charging works:**
  - Monthly items are charged in advance on the 1st, in the customer's time zone.
  - Adding, changing or removing an item mid-month is prorated by days.
  - One-time items are charged when added.
  - Invoices list the plan charges, including next month's, and note the Canada/USA minutes the plan covered.
- **Routing:** calls covered by the plan don't need funds, so prepaid customers on unlimited Canada/USA aren't refused for a low balance. International calls still are.

### Taxes
- **Billing → Taxes:** sales taxes for every Canadian province and territory and every US state (plus DC).
  - Canada is pre-filled with GST/HST/PST/QST for telecom services.
  - US states start at 0%.
  - Any tax can be renamed, re-rated or switched off, and extra taxes or fees can be added per region.
- **Tax region:** each customer has one, set on the customer form (Settings → Client defaults can pre-select it). Customers without one aren't taxed.
- **What gets taxed:**
  - Plan items and call usage are taxed as they're charged, so prepaid balances always include tax.
  - Credits get their tax back.
  - A rate change applies from the next charge.
- **Invoices:**
  - each tax is listed with what it was charged on;
  - your tax registration numbers (Settings → Billing) are printed on every invoice.

## v0.1.0-beta (2026-11-10)

First public beta. Softswitch is a Class 4 (wholesale) softswitch built on FreeSWITCH, with light PBX features, a web admin UI, a customer portal and a REST API. It installs on one Rocky Linux / RHEL-family server with `install.sh`.

This is a beta. Test it on your own traffic before relying on it, and expect changes before 1.0.

### Routing
- Customers, carriers and LCR groups. Calls are routed by least cost, priority or weight, with automatic failover between carriers.
- Carriers own their settings:
  - separate inbound and outbound concurrent call limits;
  - codecs, which apply to every outbound call;
  - one or more SIP trunks (IP/FQDN, port, UDP/TCP/TLS);
  - advanced trunk options: From user, Auth user, From domain, RPID, PAI and outbound proxy.
- Tariffs and carrier rates:
  - CSV import with column matching;
  - tariffs built from carrier rates plus a markup;
  - rates can also be edited one at a time.
- Quality-aware routing: carriers that fall below an LCR group's ASR/PDD bar are pushed down the route list.
- Customer dialing rules: Canada/USA only, all international, or Canada/USA plus chosen countries.
- Built-in route tester, and a live-call self-test (`php artisan softswitch:selftest`) that places real SIP calls through the switch.

### PBX and devices
- PBXs and devices, including shared PBXs and SIP trunk devices with IP authentication, and caller ID rules.
- Minimal hosted PBX: extensions, voicemail, IVR, DIDs and a browser (WebRTC) phone. The web phone works behind NAT without a STUN server.
- DIDs:
  - provider, language and status per DID;
  - CSV import with a sample file and column matching.

### Calls and monitoring
- Admin dashboard:
  - calls in progress, calls today and this month, and ASR/ACD;
  - the last 24 hours (total, answered, failed) and the last 7 days as charts;
  - server CPU, memory, disk and load.
- Live calls: customer, call and carrier, auto-refreshing every 5, 25, 40 or 60 seconds, with hang-up.
- Call records:
  - filtering and CSV export;
  - a per-call detail page;
  - a SIP-signalling PCAP for every call, kept 90 days by default (configurable).
- Carrier quality stats (ASR, ACD, PDD, failures).
- Fraud and operational alerts by email.

### Billing (optional)
- Prepaid and postpaid customers, credit limits, payments and adjustments, and low-balance alerts.
- Monthly invoices in each customer's time zone, emailed to them.
- Carrier payables and carrier invoice reconciliation.
- Billing can be switched off for routing-only use (Settings → Billing).

### Customer portal and API
- Customer portal:
  - an overview with call stats;
  - calls with CSV export;
  - rates, invoices, a web phone and API tokens.
- REST API v1 with bearer tokens, including customer-scoped tokens, and an OpenAPI 3.1 spec.

### Settings and security
- Settings for:
  - SSL certificate (Let's Encrypt), email (SMTP) and API tokens;
  - branding (logo, icon, company name);
  - client defaults;
  - scheduled CDR reports (daily, weekly or monthly; saved on the server, emailed, or uploaded by SFTP).
- Firewall management:
  - whitelist, blacklist and service lockdown;
  - fail2ban bans;
  - carrier SIP trunk IPs are trusted automatically;
  - every change has an automatic rollback timer.
- Each user sees times in their own time zone. SELinux stays enforcing.

### Known limitations
- Single server only. There is no clustering or high availability yet.
- Call captures cover SIP on ports 5060 and 5080 only. TLS (5061) and WebRTC (WSS) signalling is encrypted, so it can't be captured.
- The web phone needs UDP ports 16384–32768 open to the browser.

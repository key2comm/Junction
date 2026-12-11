--[[
  Softswitch Class 4 call routing. Runs for every call on the carrier profile
  (dialplan/carrier.xml). The decisions are made by PostgreSQL functions
  (softswitch_identify / softswitch_route), the same ones the admin UI's route
  tester uses; this script applies them to the call:

    0. a number we host (a PBX DID) goes to its PBX destination instead
    1. identify the customer by source IP (+ tech prefix), or else by a
       customer device's receiving rules (From domain, caller number, IP)
    2. STIR/SHAKEN (when on): check the caller's Identity header (stir.lua)
    3. least-cost route it to the vendors (lcr.lua): limits, funds, failover,
       signing the call with our certificate when the customer is set up for it
    4. leave softswitch_* variables on the call for the CDR (posted by mod_xml_cdr)

  Installed to $${script_dir}/softswitch/ by install.sh, with util.lua, lcr.lua
  and pbx.lua.
]]

local util = require "softswitch.util"
local lcr = require "softswitch.lcr"
local lit = util.lit

local u = util.new(session)
local var, setvar = u.var, u.setvar

local src_ip = var("network_addr") or var("sip_network_ip") or ""
local dialled = var("destination_number") or ""

-- Behind Kamailio (the SIP edge), every call comes from Kamailio, which puts the
-- caller's own address in X-SS-Src-IP (and strips that header from anyone else).
-- Trust it only from Kamailio's address.
local edge_ip = freeswitch.getGlobalVariable("softswitch_edge_ip") or ""
local from_edge = edge_ip ~= "" and src_ip == edge_ip and var("sofia_profile_name") == "carrier"
-- Kamailio also counts the call's limits across all FreeSWITCH nodes
-- (softswitch_edge_limits); X-SS-Limit says which one it found full. The call
-- is refused here, so it's recorded like any other refused call.
local edge_limit, edge_limit_counter
if from_edge then
  src_ip = var("sip_h_X-SS-Src-IP") or ""
  -- "channel_limit carrier_total:5": the kind of limit, then the full counter.
  local l, c = (var("sip_h_X-SS-Limit") or ""):match("^([a-z_]+)%s*([a-z_]*:?%d*)$")
  if l == "channel_limit" or l == "cps_limit" then edge_limit, edge_limit_counter = l, c end
end
-- Did Kamailio count this call against the customer's limits on the way in?
local function edge_counted(account_id)
  return from_edge and (";" .. (var("sip_h_X-SS-Counted") or "") .. ";"):find(";customer:" .. tonumber(account_id) .. ";", 1, true) ~= nil
end
setvar("softswitch_source_ip", src_ip)

if not src_ip:match("^[%x%.:]+$") or #src_ip > 45 then
  return u.reject("unknown_customer")
end
if not dialled:match("^[%d%+%*#]+$") or #dialled > 64 then
  return u.reject("invalid_number")
end

local dbh = u.db()
if not dbh then
  return u.reject("database_unavailable")
end

-- 0. One of our DIDs? Only allowlisted carriers reach this profile (nftables),
-- and inbound DID calls are free, so no customer identification is needed.
local did
dbh:query(string.format("SELECT * FROM softswitch_did(%s)", lit(dialled)), function(row) did = did or row end)
if did then
  dbh:release()
  setvar("softswitch_direction", "pbx_in")
  setvar("softswitch_account_id", did.account_id)
  setvar("softswitch_destination", did.number)
  setvar("softswitch_did", did.number) -- the CDR shows the DID's provider as the carrier
  setvar("softswitch_language", did.language)
  -- Refusals play the caller a message first (Settings -> Error messages).
  if did.status == "banned" then return u.reject_with_message("did_banned") end
  if did.status == "free" or not did.account_id then return u.reject_with_message("did_unassigned") end
  if did.status ~= "active" then return u.reject_with_message("did_deactivated") end
  if did.account_active ~= "t" then return u.reject_with_message("account_inactive") end
  -- The customer's blocked numbers: a caller it doesn't take calls from.
  local caller = var("caller_id_number") or var("sip_from_user") or ""
  if caller:match("^[%d%+%-%.%(%) ]+$") and #caller <= 32 then
    local row = u.row(string.format("SELECT softswitch_number_blocked(%d, %s, 'inbound') AS b", tonumber(did.account_id), lit(caller)))
    if row and row.b == "t" then return u.reject_with_message("blocked_number") end
  end
  local endpoint = require "softswitch.endpoint"
  -- The carrier providing the DID: its inbound concurrent call limit.
  if tonumber(did.provider_id) and tonumber(did.provider_max_inbound) then
    if not endpoint.count(session, "softswitch_carrier_in", did.provider_id, did.provider_max_inbound) then
      return u.reject_with_message("channel_limit")
    end
  end
  -- ...and its bi-directional lines (calls in and out together; lcr.lua counts
  -- calls out in the same hash).
  if tonumber(did.provider_id) then
    local total = u.row(string.format("SELECT softswitch_carrier_total(%d) AS n", tonumber(did.provider_id)))
    if total and tonumber(total.n) then
      if not endpoint.count(session, "softswitch_carrier_total", did.provider_id, total.n) then
        u.carrier_full(did.provider_id, "in", total.n)
        return u.reject_with_message("channel_limit")
      end
      -- A DID call forwarded out through the same carrier: lcr.lua leaves this count alone.
      setvar("softswitch_carrier_in_counted", tostring(tonumber(did.provider_id)))
    end
  end
  -- The customer's concurrent calls (Max concurrent calls + burstable lines),
  -- shared with its calls out (lcr.lua counts those in the same hash; a DID
  -- call it forwards out isn't counted twice).
  local lines = u.row(string.format("SELECT softswitch_account_lines(%d) AS n", tonumber(did.account_id)))
  if not lines then return u.reject("database_unavailable") end
  if not endpoint.count(session, "softswitch_customer", did.account_id, lines.n) then
    return u.reject_with_message("channel_limit")
  end
  if edge_counted(did.account_id) then setvar("softswitch_edge_counted", tostring(tonumber(did.account_id))) end
  if edge_limit then
    if tonumber(did.provider_id) and edge_limit_counter == "carrier_total:" .. tonumber(did.provider_id) then
      u.carrier_full(did.provider_id, "in", 0)
    end
    return u.reject_with_message(edge_limit)
  end
  local pbx = require "softswitch.pbx"
  return pbx.inbound(session, u, tonumber(did.account_id), did.dest_type, did.dest_target)
end

-- 1. Who is this?
local customer
dbh:query(string.format("SELECT * FROM softswitch_identify(%s::inet, %s)", lit(src_ip), lit(dialled)), function(row)
  customer = row
end)
local ep
if not customer then
  -- A customer device's receiving rules: From domain, caller number, or source IP.
  local from_host = (var("sip_from_host") or ""):lower()
  local caller = var("caller_id_number") or var("sip_from_user") or ""
  if not from_host:match("^[%w%.%-]*$") or #from_host > 253 then from_host = "" end
  if not caller:match("^[%w%+%.%-]*$") or #caller > 64 then caller = "" end
  dbh:query(string.format("SELECT * FROM softswitch_identify_endpoint(%s::inet, %s, %s)", lit(src_ip), lit(from_host), lit(caller)), function(row)
    ep = ep or row
  end)
end
dbh:release()
if ep then
  -- A customer device calling out: its own limits and caller ID, then the account's.
  local endpoint = require "softswitch.endpoint"
  setvar("softswitch_account_id", ep.account_id)
  setvar("softswitch_endpoint_id", ep.endpoint_id)
  setvar("softswitch_matched_by", ep.matched)
  if not endpoint.count(session, "softswitch_endpoint_out", ep.endpoint_id, ep.max_outbound)
    or not endpoint.count(session, "softswitch_endpoint", ep.endpoint_id, ep.max_total) then
    return u.reject("channel_limit")
  end
  if ep.caller_id_number then
    session:setVariable("effective_caller_id_number", ep.caller_id_number)
    session:setVariable("effective_caller_id_name", ep.caller_id_number)
  end
  local number = dialled:gsub("^%+", "")
  customer = { account_id = ep.account_id, number = util.add_one(number, ep.add_one), max_cps = ep.max_cps }
end
if not customer then
  return u.reject("unknown_customer")
end
setvar("softswitch_account_id", customer.account_id)
if edge_limit then return u.reject(edge_limit) end

-- 2. STIR/SHAKEN: verify the caller's signature (may refuse the call), and how to sign it.
local stir = require "softswitch.stir"
local attest = stir.inbound(session, u, tonumber(customer.account_id))
if not session:ready() then return end

-- 3. Route it.
lcr.run(session, u, {
  account_id = tonumber(customer.account_id),
  number = customer.number,
  max_cps = customer.max_cps,
  -- Calls on the PBX port (internal profile) already settled on a codec from
  -- the PBX codec list (often Opus/G.722), which carriers rarely take:
  -- offer the vendor carrier codecs and transcode, like device trunk calls.
  transcode = var("sofia_profile_name") == "internal",
  stir_attest = attest,
  -- Kamailio counted it against the customer's limits on the way in (it lists
  -- what it counted); otherwise the vendor legs ask it to.
  edge_counted = edge_counted(customer.account_id),
})

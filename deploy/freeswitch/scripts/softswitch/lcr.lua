--[[
  Least-cost routing of one call to the vendors, shared by carrier traffic
  (route.lua) and PBX extensions calling outside numbers (phone.lua).

    lcr.run(session, u, ctx)
      u   = util.new(session)
      ctx = { account_id, number, max_cps, transcode, stir_attest, edge_counted, counters }
      The account's concurrent calls limit is read here (softswitch_account_lines:
        Max concurrent calls + burstable lines), shared with its calls in (route.lua)
      stir_attest: sign the vendor legs at this STIR/SHAKEN attestation (A/B/C; stir.lua)
      edge_counted: Kamailio already counted this call against the customer's
        limits when it came in (route.lua, or a DID call it forwards out:
        softswitch_edge_counted); otherwise the vendor legs ask it to
      counters: more counters for Kamailio to count on the vendor legs
        ({ { "endpoint_out:7", 5 }, ... }: a device's limits, device.lua)
    Behind Kamailio (the SIP edge), the vendor legs also carry the trunk's
    channel limit, so it holds across all FreeSWITCH nodes (util.edge_count).

  1. enforce the account's channel and CPS limits
  2. ask the routing engine (softswitch_route) for the vendor attempts; this
     also reserves the call's funds
  3. try each vendor gateway in order, failing over on temporary failures
  4. leave softswitch_* variables on the call for the CDR (mod_xml_cdr)
]]

local util = require "softswitch.util"
local lit = util.lit

local M = {}

-- A failed vendor attempt fails over to the next gateway/vendor, unless the
-- answer is about the called party: those go straight back to the caller.
-- So a carrier that refuses the call (403, 401, 404, 5xx...) doesn't end it.
local FINAL_SIP = {
  [486] = true, -- Busy Here
  [487] = true, -- Request Terminated (the caller hung up)
  [600] = true, -- Busy Everywhere
  [603] = true, -- Decline
  [604] = true, -- Does Not Exist Anywhere
}
-- Without a SIP code (e.g. the call rang out), the hangup cause decides.
local FINAL_CAUSE = {
  USER_BUSY = true, ORIGINATOR_CANCEL = true, NO_ANSWER = true, NORMAL_CLEARING = true,
  CALL_REJECTED_BY_USER = true, LOSE_RACE = true,
}
local function failover(code, cause)
  if code then return not FINAL_SIP[code] end
  return not FINAL_CAUSE[cause]
end

-- "2.5" calls per second -> limit app rate syntax ("2/1"; below 1 cps: "1/N").
local function cps_rate(cps)
  cps = tonumber(cps)
  if not cps or cps <= 0 then return nil end
  if cps >= 1 then return math.floor(cps) .. "/1" end
  return "1/" .. math.ceil(1 / cps)
end

function M.run(session, u, ctx)
  local api = freeswitch.API()
  local uuid = u.uuid
  local var, setvar = u.var, u.setvar
  local account_id = ctx.account_id

  -- 1. Account limits (atomic: the limit app hangs up the call when exceeded).
  -- Concurrent calls: Max concurrent calls + burstable lines, counted with the
  -- customer's calls in (route.lua counts a DID call in the same hash, and a
  -- channel already counted there isn't counted twice).
  local row = u.row(string.format("SELECT softswitch_account_lines(%d) AS n", account_id))
  if not row then return u.reject("database_unavailable") end
  local lines = tonumber(row.n)
  if lines then
    setvar("softswitch_reject_reason", "channel_limit")
    session:execute("limit", "hash softswitch_customer " .. account_id .. " " .. lines .. " !NORMAL_TEMPORARY_FAILURE")
    if not session:ready() then setvar("softswitch_sip_code", 503); return end
  end
  local edge_counted = ctx.edge_counted or var("softswitch_edge_counted") == tostring(account_id)
  local rate = cps_rate(ctx.max_cps)
  if rate then
    setvar("softswitch_reject_reason", "cps_limit")
    session:execute("limit", "hash softswitch_customer_cps " .. account_id .. " " .. rate .. " !NORMAL_TEMPORARY_FAILURE")
    if not session:ready() then setvar("softswitch_sip_code", 503); return end
  end
  setvar("softswitch_reject_reason", nil)

  -- 1b. A number we host never goes out to a carrier: if the number is one of
  -- our DIDs, the call is delivered on the switch (free), whoever is calling and
  -- however the number was dialled (the number is already cleaned up here: tech
  -- prefix and leading +). DIDs are saved as the provider delivers them (usually
  -- 1NXXNXXXXXX), but customers often dial North American numbers as 10 digits:
  -- try the other form too, with or without the 1.
  local candidates = { ctx.number }
  if ctx.number:match("^[2-9]%d%d[2-9]%d%d%d%d%d%d$") then
    candidates[2] = "1" .. ctx.number
  elseif ctx.number:match("^1[2-9]%d%d[2-9]%d%d%d%d%d%d$") then
    candidates[2] = ctx.number:sub(2)
  end
  local hosted, hosted_err
  for _, n in ipairs(candidates) do
    hosted, hosted_err = u.row(string.format("SELECT * FROM softswitch_did(%s)", lit(n)))
    if hosted_err then return u.reject(hosted_err) end
    if hosted then break end
  end
  if hosted then
    return require("softswitch.did").deliver(session, u, hosted, { on_net = true, caller_account_id = account_id })
  end

  -- 2. Route (reserves the call's funds).
  local dbh = u.db()
  if not dbh then return u.reject("database_unavailable") end
  local max_call = tonumber(freeswitch.getGlobalVariable("softswitch_max_call_duration")) or 14400
  local attempts, first = {}, nil
  -- One routing row per gateway: attempt n is a trunk with its gateways in order.
  local function add_row(list, row)
    local n = tonumber(row.attempt)
    list[n] = list[n] or {
      trunk_id = tonumber(row.trunk_id), dial_number = row.dial_number,
      buy_rate_id = tonumber(row.buy_rate_id), buy_prefix = row.buy_prefix, buy_rate = row.buy_rate,
      max_channels = tonumber(row.trunk_max_channels), gateways = {},
    }
    table.insert(list[n].gateways, { id = tonumber(row.gateway_id), name = row.gateway_name })
  end
  dbh:query(string.format("SELECT * FROM softswitch_route(%d, %s, %s::uuid, now(), %d)", account_id, lit(ctx.number), lit(uuid), max_call), function(row)
    first = first or row
    if row.status == "ok" then add_row(attempts, row) end
  end)
  -- Per SIP trunk: caller ID headers (RPID / PAI) and the carrier's codecs; per
  -- trunk: its carrier's bi-directional lines (calls in and out together).
  local options = {}
  local function load_extras(h, list)
    local ids, trunk_ids = {}, {}
    for _, a in pairs(list) do
      table.insert(trunk_ids, a.trunk_id)
      for _, gw in ipairs(a.gateways) do table.insert(ids, gw.id) end
    end
    if #ids == 0 then return end
    h:query("SELECT * FROM softswitch_gateway_options(ARRAY[" .. table.concat(ids, ",") .. "]::bigint[])", function(row)
      options[tonumber(row.gateway_id)] = row
    end)
    h:query("SELECT * FROM softswitch_carrier_lines(ARRAY[" .. table.concat(trunk_ids, ",") .. "]::bigint[])", function(row)
      for _, a in pairs(list) do
        if a.trunk_id == tonumber(row.trunk_id) then
          a.carrier_id, a.max_total, a.out_limit = tonumber(row.carrier_id), tonumber(row.max_total), tonumber(row.out_limit)
          a.resume_at, a.diverting = tonumber(row.resume_at), row.diverting == "t"
        end
      end
    end)
  end
  load_extras(dbh, attempts)
  dbh:release()

  if not first then
    return u.reject("database_unavailable")
  end
  setvar("softswitch_destination", first.destination)
  setvar("softswitch_sell_rate_id", first.sell_rate_id)
  if first.status ~= "ok" then
    -- Outside the customer's dialing rules: no other route would take it, so the
    -- caller hears why (Settings -> Error messages). Other refusals: the SIP error only.
    if first.reason == "destination_not_allowed" then return u.reject_with_message(first.reason) end
    return u.reject(first.reason)
  end
  local max_duration = tonumber(first.max_duration)
  setvar("softswitch_max_duration", max_duration)

  -- 3. Try the vendors.
  session:setVariable("continue_on_fail", "true")
  session:setVariable("hangup_after_bridge", "false")
  session:setVariable("ignore_early_media", "false")
  session:setVariable("call_timeout", freeswitch.getGlobalVariable("softswitch_answer_timeout") or "60")
  session:setVariable("progress_timeout", freeswitch.getGlobalVariable("softswitch_progress_timeout") or "10")
  -- Fallback when a carrier has no codec list of its own (see leg_vars): offer
  -- the vendor the codecs the caller offered, or for transcoded calls (PBX
  -- port) the full carrier list (PCMU first): without an explicit list
  -- FreeSWITCH offers only the A-leg's codec, e.g. G.722 (488).
  if not ctx.transcode then
    local offered = var("ep_codec_string")
    if offered then session:setVariable("absolute_codec_string", offered) end
  else
    session:setVariable("absolute_codec_string", freeswitch.getGlobalVariable("carrier_codecs") or "PCMU,PCMA")
  end
  -- The customer can't talk longer than they can pay for.
  session:setVariable("execute_on_answer", "sched_hangup +" .. max_duration .. " ALLOTTED_TIMEOUT")

  local log_rows, last_cause, last_code, answered = {}, "NO_ROUTE_DESTINATION", nil, false

  -- Variables for one vendor leg: the carrier's codecs (its order, e.g. PCMU
  -- first) and how the caller ID is sent: Remote-Party-ID, P-Asserted-Identity,
  -- both, or neither (From only).
  -- Behind Kamailio: the From host for gateways without a From domain of their own.
  local edge_from = util.edge_from_domain()
  local function from_domain(o)
    if edge_from and not (o and o.has_from_domain == "t") then return edge_from end
  end

  -- A DID call from this carrier being forwarded out through it again: already
  -- counted in its bi-directional lines (route.lua), so not counted (or released) here.
  local function carrier_counted(a)
    return a.carrier_id ~= nil and var("softswitch_carrier_in_counted") == tostring(a.carrier_id)
  end

  -- Behind Kamailio: what it counts on a vendor leg of trunk a.
  local function edge_counters(a)
    local counters = { { "trunk:" .. a.trunk_id, a.max_channels } }
    if a.out_limit and not carrier_counted(a) then table.insert(counters, { "carrier_total:" .. a.carrier_id, a.out_limit }) end
    if not edge_counted then table.insert(counters, { "customer:" .. account_id, lines }) end
    for _, c in ipairs(ctx.counters or {}) do table.insert(counters, c) end
    return util.edge_count(counters)
  end

  local function leg_vars(gw_id, a)
    local o = options[gw_id]
    local vars = {}
    if from_domain(o) then table.insert(vars, from_domain(o)) end
    local count = edge_counters(a)
    if count then table.insert(vars, count) end
    if not o then
      if ctx.stir_attest then table.insert(vars, "sip_stir_shaken_attest=" .. ctx.stir_attest) end
      return #vars > 0 and ("," .. table.concat(vars, ",")) or ""
    end
    local codecs = o.codecs or ""
    if codecs:match("^[%w%-,]+$") then table.insert(vars, "absolute_codec_string='" .. codecs .. "'") end
    local rpid, pai = o.send_rpid == "t", o.send_pai == "t"
    if pai and not rpid then
      table.insert(vars, "sip_cid_type=pid")
    elseif rpid then
      table.insert(vars, "sip_cid_type=rpid")
      local num = (var("effective_caller_id_number") or var("caller_id_number") or ""):gsub("[^%w%+]", "")
      local host = (o.cid_host or ""):gsub("[^%w%.%-:%[%]]", "")
      if pai and num ~= "" and host ~= "" then
        table.insert(vars, "sip_h_P-Asserted-Identity=<sip:" .. num .. "@" .. host .. ">")
      end
    else
      table.insert(vars, "sip_cid_type=none")
    end
    -- STIR/SHAKEN: mod_sofia signs the INVITE (Identity header) with our certificate.
    if ctx.stir_attest then table.insert(vars, "sip_stir_shaken_attest=" .. ctx.stir_attest) end
    return "," .. table.concat(vars, ",")
  end

  local function record(a, gw, started, cause, code, ok)
    table.insert(log_rows, string.format(
      '{"trunk":%d,"gateway":%d,"buy_rate_id":%d,"buy_prefix":%s,"buy_rate":%s,"start":%d,"end":%d,"sip":%s,"cause":"%s","answered":%s}',
      a.trunk_id, gw.id, a.buy_rate_id or 0, string.format("%q", a.buy_prefix or ""), string.format("%q", a.buy_rate or ""),
      started, os.time(), code and tostring(code) or "null", (cause or ""):gsub("[^%w_]", ""), ok and "true" or "false"))
    setvar("softswitch_attempts", "[" .. table.concat(log_rows, ",") .. "]")
  end

  -- Tries the trunks in order. True when the call is settled (answered, or a
  -- final answer such as busy): no other carrier is tried.
  local skipped_full, tried = false, {}
  local function try_trunks(list)
    for n = 1, #list do
      local a = list[n]
      if not session:ready() then return true end
      tried[#tried + 1] = a.trunk_id

      -- Trunk channel limit: skip a full trunk (counted per bridged call, released on failover).
      local trunk_ok = true
      if a.max_channels then
        local usage = tonumber(api:execute("limit_usage", "hash softswitch_trunk " .. a.trunk_id)) or 0
        trunk_ok = usage < a.max_channels
      end
      -- Its carrier's bi-directional lines: from the divert point (e.g. 85% in
      -- use) new calls out go to other carriers, even at a loss, so callers on
      -- its DIDs don't get busy, until fewer than the resume point (e.g. 50%)
      -- are in use.
      local carrier_full = false
      if trunk_ok and a.out_limit and not carrier_counted(a) then
        local usage = tonumber(api:execute("limit_usage", "hash softswitch_carrier_total " .. a.carrier_id)) or 0
        if a.diverting and a.resume_at and usage < a.resume_at then
          u.carrier_normal(a.carrier_id, usage)
          a.diverting = false
        end
        if a.diverting then
          carrier_full = true
        elseif usage >= a.out_limit then
          carrier_full = true
          u.carrier_full(a.carrier_id, "out", usage)
        end
        if carrier_full then
          for _, other in ipairs(list) do
            if other.carrier_id == a.carrier_id then other.diverting = true end
          end
        end
      end

      local stop = false
      if carrier_full then
        skipped_full = true
        last_cause = "NORMAL_CIRCUIT_CONGESTION"
        u.log("INFO", "trunk " .. a.trunk_id .. ": calls out diverted from its carrier (bi-directional lines), skipped")
      elseif trunk_ok then
        session:execute("limit", "hash softswitch_trunk " .. a.trunk_id .. " -1")
        local count_carrier = a.out_limit and not carrier_counted(a)
        if count_carrier then session:execute("limit", "hash softswitch_carrier_total " .. a.carrier_id .. " -1") end
        for _, gw in ipairs(a.gateways) do
          if not session:ready() then stop = true; break end
          local started = os.time()
          -- Tag the vendor leg so its own CDR (exact timings, PDD) joins this attempt.
          local leg = "{softswitch_gateway_id=" .. gw.id .. ",softswitch_parent_uuid=" .. uuid .. ",softswitch_attempt_no=" .. (#log_rows + 1) .. "," .. u.leg_call_id() .. leg_vars(gw.id, a) .. "}"
          setvar("sip_invite_failure_status", nil)
          setvar("sip_invite_failure_phrase", nil)
          session:execute("bridge", leg .. "sofia/gateway/" .. gw.name .. "/" .. a.dial_number)

          local disposition = var("originate_disposition") or ""
          local cause = var("last_bridge_hangup_cause") or var("originate_failed_cause") or disposition
          local code = tonumber((var("last_bridge_proto_specific_hangup_cause") or ""):match("sip:(%d+)"))
          answered = disposition == "SUCCESS" or (tonumber(var("answer_epoch")) or 0) > 0

          -- Kamailio found a counter full (calls on all FreeSWITCH nodes): the leg
          -- never reached the carrier, so it isn't an attempt.
          local full = not answered and util.edge_limited(var)
          if full == "trunk" or full == "carrier_total" then
            -- Like a full trunk here: skip it (all its gateways), try the next.
            last_cause = "NORMAL_CIRCUIT_CONGESTION"
            if full == "carrier_total" then skipped_full = true; u.carrier_full(a.carrier_id, "out", a.out_limit) end
            u.log("INFO", "trunk " .. a.trunk_id .. " at its " .. (full == "trunk" and "channel limit" or "carrier's bi-directional lines")
              .. " (counted by Kamailio), skipped")
            break
          elseif full then
            -- The customer's (or its device's) own limit: refuse the call, as lcr/route.lua would.
            u.log("NOTICE", "call refused: " .. full .. " at its channel limit (counted by Kamailio)")
            setvar("softswitch_reject_reason", "channel_limit")
            last_cause, last_code = "NORMAL_TEMPORARY_FAILURE", 503
            stop = true
            break
          end

          record(a, gw, started, answered and "ANSWERED" or cause, answered and 200 or code, answered)

          if answered then
            setvar("softswitch_trunk_id", a.trunk_id)
            setvar("softswitch_gateway_id", gw.id)
            setvar("softswitch_buy_rate_id", a.buy_rate_id)
            stop = true
            break
          end
          last_cause = cause ~= "" and cause or "NORMAL_TEMPORARY_FAILURE"
          last_code = code
          if not failover(code, last_cause) then
            stop = true -- final answer about the called party (busy, declined, caller hung up...)
            break
          end
          u.log("INFO", "attempt " .. n .. " via " .. gw.name .. " failed (" .. last_cause .. (code and (", sip " .. code) or "") .. "), failing over")
        end
        if stop then return true end
        api:execute("uuid_limit_release", uuid .. " hash softswitch_trunk " .. a.trunk_id)
        if count_carrier then api:execute("uuid_limit_release", uuid .. " hash softswitch_carrier_total " .. a.carrier_id) end
      else
        last_cause = "NORMAL_CIRCUIT_CONGESTION"
        u.log("INFO", "trunk " .. a.trunk_id .. " at its channel limit, skipped")
      end
    end
    return false
  end

  local settled = try_trunks(attempts)

  -- A carrier's bi-directional lines were full and no other carrier in the
  -- plan completed the call: try the plan's other carriers for the number,
  -- even at a loss (buy rate over the customer's rate), so the full carrier's
  -- lines stay free for calls in.
  if not settled and not answered and skipped_full and session:ready() then
    local overflow = {}
    local h = u.db()
    if h then
      h:query(string.format("SELECT * FROM softswitch_overflow_route(%d, %s, ARRAY[%s]::bigint[])",
        account_id, lit(ctx.number), table.concat(tried, ",")), function(row) add_row(overflow, row) end)
      load_extras(h, overflow)
      h:release()
    end
    if #overflow > 0 then
      u.log("NOTICE", "carrier lines full: trying " .. #overflow .. " other carrier(s), at any cost")
      setvar("softswitch_overflow", "true")
      try_trunks(overflow)
    end
  end

  -- 4. Tell the caller how it went (an answered call simply ends).
  if not answered then
    -- Record what the caller was told (the last vendor's answer, e.g. 486).
    if last_code then setvar("softswitch_sip_code", last_code) end
  end
  if not answered and session:ready() then
    u.log("NOTICE", "no vendor completed the call (" .. last_cause .. ")")
    session:hangup(last_cause)
  end
end

return M

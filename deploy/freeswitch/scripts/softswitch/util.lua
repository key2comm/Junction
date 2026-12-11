--[[
  Helpers shared by the Softswitch call scripts (route.lua, phone.lua and the
  lcr / pbx modules). Load with: local util = require "softswitch.util"
]]

local M = {}

function M.new(session)
  local u = {}
  local uuid = session:get_uuid()
  u.uuid = uuid

  function u.log(level, msg)
    freeswitch.consoleLog(level, "[softswitch] " .. uuid .. " " .. msg .. "\n")
  end

  function u.var(name)
    local v = session:getVariable(name)
    if v == nil or v == "" or v == "_undef_" then return nil end
    return v
  end

  function u.setvar(name, value)
    session:setVariable(name, value ~= nil and tostring(value) or "")
  end

  -- The Call-ID for a leg this call places: "<this call's uuid>-<n><random>".
  -- The call's PCAP (Calls -> Call records) finds every leg by that prefix.
  local legs = 0
  function u.leg_call_id()
    legs = legs + 1
    return "sip_invite_call_id=" .. uuid .. "-" .. legs .. string.format("%04x", math.random(0, 0xffff))
  end

  -- Reject reasons -> SIP response sent to the caller.
  local REJECT = {
    unknown_customer     = "403 Forbidden",
    account_inactive     = "403 Forbidden",
    invalid_number       = "484 Address Incomplete",
    blocked_destination  = "403 Forbidden",
    blocked_number       = "403 Forbidden",
    destination_not_allowed = "403 Forbidden",
    insufficient_funds   = "402 Payment Required",
    intl_call_cap        = "403 Forbidden",
    intl_spend_cap       = "403 Forbidden",
    no_sell_rate         = "503 Service Unavailable",
    no_routing_plan      = "503 Service Unavailable",
    no_route             = "503 Service Unavailable",
    negative_margin      = "503 Service Unavailable",
    channel_limit        = "503 Service Unavailable",
    cps_limit            = "503 Service Unavailable",
    database_unavailable = "503 Service Unavailable",
    stir_failed          = "438 Invalid Identity Header",
    -- PBX and DIDs
    unknown_extension    = "404 Not Found",
    did_deactivated      = "404 Not Found",
    did_unassigned       = "404 Not Found",
    did_banned           = "403 Forbidden",
    outbound_not_allowed = "403 Forbidden",
  }

  function u.reject(reason)
    local response = REJECT[reason] or "503 Service Unavailable"
    u.setvar("softswitch_reject_reason", reason)
    u.setvar("softswitch_sip_code", response:match("^(%d+)"))
    u.log("NOTICE", "rejected: " .. reason .. " (" .. response .. ")")
    if session:ready() then
      session:execute("respond", response)
    end
  end

  -- Settings -> Error messages: what a caller refused on a call to one of our
  -- DIDs (or a customer's call to a destination it may not call) hears first. Built-in messages are FreeSWITCH's own prompts; "custom"
  -- is an uploaded recording in the greeting directory; "off" is the SIP error
  -- only. softswitch_error_answer() says how it plays:
  --   answered (default): answer, wait a second, play it, hang up. Every carrier
  --     passes the audio; the CDR still shows a refused call (not answered).
  --   early media: play it before the SIP error, never answered. Some carriers
  --     ignore early media and play their own ringing (and retry the call).

  -- The hangup cause after an answered message, for the SIP error it stands for.
  local HANGUP_CAUSE = { ["403"] = "CALL_REJECTED", ["404"] = "UNALLOCATED_NUMBER", ["503"] = "NORMAL_TEMPORARY_FAILURE" }
  local SORRY = "ivr/ivr-im_sorry.wav!ivr/ivr-call_cannot_be_completed_as_dialed.wav"
  local BUILTIN_MESSAGES = {
    did_unassigned   = SORRY .. "!ivr/ivr-please_check_number_try_again.wav",
    did_deactivated  = SORRY .. "!ivr/ivr-please_check_number_try_again.wav",
    did_banned       = SORRY,
    account_inactive = SORRY,
    blocked_number   = SORRY,
    channel_limit    = SORRY .. "!ivr/ivr-please_try_again.wav",
    destination_not_allowed = SORRY, -- a customer's call (lcr.lua): its dialing rules
  }

  function u.reject_with_message(reason)
    u.setvar("softswitch_reject_reason", reason) -- recorded even if the caller hangs up during the message
    if session:ready() and BUILTIN_MESSAGES[reason] then
      local row = u.row(string.format("SELECT * FROM softswitch_error_message(%s)", M.lit(reason)))
      local play
      if row and row.mode == "custom" and row.file and row.file:match("^err%-[%a_]+%-%w+%.wav$") then
        local path = (freeswitch.getGlobalVariable("softswitch_greeting_dir") or "") .. "/" .. row.file
        local f = io.open(path, "rb")
        if f then f:close(); play = path end
      end
      if not play and not (row and row.mode == "off") then
        play = "file_string://" .. BUILTIN_MESSAGES[reason]
      end
      if play then
        local answer = u.row("SELECT softswitch_error_answer() AS a")
        if answer and answer.a == "t" then
          local response = REJECT[reason] or "503 Service Unavailable"
          u.setvar("softswitch_message_answered", "true") -- the CDR records it as refused, not answered
          u.setvar("softswitch_sip_code", response:match("^(%d+)"))
          u.log("NOTICE", "rejected: " .. reason .. " (" .. response .. "), message played on an answered call")
          session:answer()
          session:sleep(1000)
          if session:ready() then session:execute("playback", play) end
          if session:ready() then session:sleep(500) end
          if session:ready() then session:hangup(HANGUP_CAUSE[response:match("^(%d+)")] or "NORMAL_CLEARING") end
          return
        end
        session:preAnswer()
        session:execute("playback", play)
      end
    end
    u.reject(reason)
  end

  -- A pooled database handle, or nil (logged) when PostgreSQL is unreachable.
  function u.db()
    local dsn = freeswitch.getGlobalVariable("softswitch_db_dsn")
    local dbh = dsn and freeswitch.Dbh(dsn)
    if not dbh or not dbh:connected() then
      u.log("ERR", "database unavailable")
      return nil
    end
    return dbh
  end

  -- First row of a query (or nil). Opens and releases its own handle.
  function u.row(sql)
    local dbh = u.db()
    if not dbh then return nil, "database_unavailable" end
    local found
    dbh:query(sql, function(r) found = found or r end)
    dbh:release()
    return found
  end

  -- A carrier's bi-directional lines reached the divert point: calls out go to
  -- other carriers from now on ("out", until u.carrier_normal), or a call in
  -- was refused, all of them in use ("in"; saved at most once a minute).
  -- Read by the "Carrier lines full" alert.
  function u.carrier_full(carrier_id, direction, calls)
    carrier_id = tonumber(carrier_id)
    if not carrier_id or (direction ~= "in" and direction ~= "out") then return end
    if direction == "in" then
      local key = "softswitch_carrier_full_in_" .. carrier_id
      local now = os.time()
      if now - (tonumber(freeswitch.getGlobalVariable(key)) or 0) < 60 then return end
      freeswitch.API():execute("global_setvar", key .. "=" .. now)
    end
    u.log("NOTICE", "carrier " .. carrier_id .. ": bi-directional lines " .. (tonumber(calls) or 0) .. " calls up"
      .. (direction == "out" and ", calls out diverted to other carriers" or ", all in use: call in refused"))
    u.row(string.format("SELECT softswitch_carrier_full(%d, '%s', %d)", carrier_id, direction, tonumber(calls) or 0))
  end

  -- Calls up on a diverting carrier fell below its resume point: calls out go to it again.
  function u.carrier_normal(carrier_id, calls)
    carrier_id = tonumber(carrier_id)
    if not carrier_id then return end
    u.log("NOTICE", "carrier " .. carrier_id .. ": bi-directional lines down to " .. (tonumber(calls) or 0) .. " calls, calls out back to normal")
    u.row(string.format("SELECT softswitch_carrier_normal(%d, %d)", carrier_id, tonumber(calls) or 0))
  end

  return u
end

-- A device that dials North American numbers as 10 digits (NXX NXX XXXX):
-- add the 1 so they route as 1NXXNXXXXXX. Anything else is left alone.
function M.add_one(number, enabled)
  if enabled == "t" and number:match("^[2-9]%d%d[2-9]%d%d%d%d%d%d$") then
    return "1" .. number
  end
  return number
end

-- SQL string literal. Inputs are validated before use; quoting is belt and braces.
-- Behind Kamailio (the SIP edge) the carrier profile listens on loopback, and
-- calls it sends would carry that as the From and Remote-Party-ID host: this
-- channel variable makes it the switch's public address, as without Kamailio.
-- nil when Kamailio is off (the profile then uses the public address itself).
function M.edge_from_domain()
  if (freeswitch.getGlobalVariable("softswitch_edge_ip") or "") == "" then return nil end
  -- Kamailio's public address (on a media node, the main server's, not this node's).
  local ip = freeswitch.getGlobalVariable("softswitch_edge_public_ip") or ""
  if ip == "" then ip = freeswitch.getGlobalVariable("softswitch_public_ip") or "" end
  if not ip:match("^[%x%.:]+$") then return nil end
  return "sip_invite_domain=" .. ip
end

-- Kamailio (the SIP edge) counts channel limits across all FreeSWITCH nodes.
-- On calls this node sends out through it, X-SS-Count names the counters
-- ("trunk:5/30;endpoint:7/10": counter/max); Kamailio refuses a leg whose
-- counter is full with "503 Junction Channel Limit <kind>" (trunk, customer,
-- endpoint...). This node keeps counting too (its own calls only), so a single
-- server behaves exactly as without Kamailio.
M.EDGE_LIMIT_PHRASE = "Junction Channel Limit"

function M.edge()
  return (freeswitch.getGlobalVariable("softswitch_edge_ip") or "") ~= ""
end

-- counters: list of { "trunk:5", max } (max nil: not limited). The leg
-- variable, or nil when there is nothing for Kamailio to count.
function M.edge_count(counters)
  if not M.edge() then return nil end
  local items = {}
  for _, c in ipairs(counters) do
    local max = tonumber(c[2])
    if max and max >= 0 and tostring(c[1]):match("^[a-z_]+:%d+$") then
      table.insert(items, c[1] .. "/" .. math.floor(max))
    end
  end
  if #items == 0 then return nil end
  return "sip_h_X-SS-Count=" .. table.concat(items, ";")
end

-- Did Kamailio refuse the last leg because a counter was full? Its kind
-- ("trunk", "customer", "endpoint_in"...), or nil.
function M.edge_limited(var)
  if var("sip_invite_failure_status") ~= "503" then return nil end
  return (var("sip_invite_failure_phrase") or ""):match("^" .. M.EDGE_LIMIT_PHRASE .. " ([a-z_]+)$")
end

function M.lit(s)
  if s == nil then return "NULL" end
  return "'" .. tostring(s):gsub("'", "''") .. "'"
end

return M

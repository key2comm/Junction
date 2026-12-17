--[[
  Delivering a call to a DID we host (route.lua, lcr.lua).

  Two ways a call gets here:
    * from a carrier: the DID's provider sent it to us (route.lua). The call is
      free, counted against the provider's inbound and bi-directional limits and
      the DID's customer's lines.
    * on the switch ("on_net"): one of our own customers or devices dialled a
      number that is a DID here (lcr.lua checks before any call goes out), so it
      never leaves for a carrier. It is free too, and shown in the caller's call
      records; nothing is counted against the provider, because the call doesn't
      come from it.

  did is a row of softswitch_did(). opts:
    on_net            the call is from our own side (see above)
    caller_account_id on_net: the customer that is calling
    edge_counted, edge_limit, edge_limit_counter   what Kamailio told route.lua
]]

local util = require "softswitch.util"
local lit = util.lit

local M = {}

-- A forwarded DID can point at another of our DIDs, which can forward again...
M.MAX_ON_NET_HOPS = 3

function M.deliver(session, u, did, opts)
  opts = opts or {}
  local var, setvar = u.var, u.setvar
  local on_net = opts.on_net == true

  if on_net then
    local hops = (tonumber(var("softswitch_on_net_hops")) or 0) + 1
    if hops > M.MAX_ON_NET_HOPS then
      u.log("WARNING", "calls between our own numbers loop at " .. tostring(did.number) .. "; refusing")
      return u.reject("no_route")
    end
    setvar("softswitch_on_net_hops", tostring(hops))
  end

  -- The caller's own account for a call on the switch, so it shows in their call
  -- records; the DID's customer for a call from a carrier.
  setvar("softswitch_direction", on_net and "pbx_local" or "pbx_in")
  setvar("softswitch_account_id", on_net and opts.caller_account_id or did.account_id)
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
  if not on_net then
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
  end
  -- The customer's concurrent calls (Max concurrent calls + burstable lines),
  -- shared with its calls out (lcr.lua counts those in the same hash; a DID
  -- call it forwards out isn't counted twice). A customer calling its own DID
  -- was already counted by lcr.lua.
  if not (on_net and tonumber(did.account_id) == tonumber(opts.caller_account_id)) then
    local lines = u.row(string.format("SELECT softswitch_account_lines(%d) AS n", tonumber(did.account_id)))
    if not lines then return u.reject("database_unavailable") end
    if not endpoint.count(session, "softswitch_customer", did.account_id, lines.n) then
      return u.reject_with_message("channel_limit")
    end
  end
  if opts.edge_counted and opts.edge_counted(did.account_id) then setvar("softswitch_edge_counted", tostring(tonumber(did.account_id))) end
  if opts.edge_limit then
    if tonumber(did.provider_id) and opts.edge_limit_counter == "carrier_total:" .. tonumber(did.provider_id) then
      u.carrier_full(did.provider_id, "in", 0)
    end
    return u.reject_with_message(opts.edge_limit)
  end
  local pbx = require "softswitch.pbx"
  return pbx.inbound(session, u, tonumber(did.account_id), did.dest_type, did.dest_target)
end

return M

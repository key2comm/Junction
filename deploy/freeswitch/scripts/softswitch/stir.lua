--[[
  STIR/SHAKEN for one call (Settings → STIR/SHAKEN; off until an admin turns
  it on). mod_sofia does the cryptography when FreeSWITCH is built with
  libstirshaken (installer step 50); this script decides, per customer:

    stir.inbound(session, u, account_id)  calls from a customer (route.lua):
      check its Identity header (off / record / reject a bad signature), then
      return the attestation to sign the call with, or nil
    stir.outbound(session, u, account_id) PBX extensions calling out (phone.lua):
      the attestation only

  A call that already carries an Identity header is never re-signed: the
  header goes on to the vendor unchanged (FreeSWITCH copies it to the vendor
  leg). The CDR gets softswitch_stir_attest (A/B/C or "passthrough") and
  softswitch_stir_verstat (the verification result).
]]

local M = {}

-- The customer's settings: { attest, verify }, or nil while STIR/SHAKEN is off.
local function settings(u, account_id)
  if not tonumber(account_id) then return nil end
  return u.row(string.format("SELECT * FROM softswitch_stir(%d)", tonumber(account_id)))
end

local function attestation(u, row)
  if not row then return nil end
  if u.var("sip_h_identity") then
    u.setvar("softswitch_stir_attest", "passthrough")
    return nil
  end
  local a = row.attest
  if a == "A" or a == "B" or a == "C" then
    u.setvar("softswitch_stir_attest", a)
    return a
  end
  return nil
end

function M.inbound(session, u, account_id)
  local row = settings(u, account_id)
  if not row then return nil end
  if row.verify == "record" or row.verify == "reject" then
    -- Sets sip_verstat (TN-Validation-Passed / -Failed / No-TN-Validation) and
    -- sip_verstat_detailed (e.g. TN-Validation-Passed-B). Fetches the signer's
    -- certificate from its x5u URL, so it can add a moment to call setup.
    session:execute("sofia_stir_shaken_vs")
    local verstat = u.var("sip_verstat_detailed") or u.var("sip_verstat")
    if verstat then u.setvar("softswitch_stir_verstat", verstat:sub(1, 40)) end
    if row.verify == "reject" and u.var("sip_verstat") == "TN-Validation-Failed" then
      u.reject("stir_failed")
      return nil
    end
  end
  return attestation(u, row)
end

function M.outbound(session, u, account_id)
  return attestation(u, settings(u, account_id))
end

return M

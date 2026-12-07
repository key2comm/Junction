--[[
  Media node only (softswitch_media_node=true): keeps this node's vendor
  gateway files and STIR/SHAKEN files the same as the main server's.

  The main server's app publishes them in its database (table
  media_node_files, read through softswitch_node_files()). This script runs
  when FreeSWITCH starts (lua.conf.xml startup-script) and then every 15
  seconds (sched_api). It writes what changed, removes what's gone, and
  reloads the changed gateways the way the app's GatewaySync does on the main
  server. Gateways never register from a media node (the main server's do).
  FreeSWITCH reads the STIR/SHAKEN files only when it starts, so a change there
  is logged with a reminder to restart this node.

  If the database can't be reached, the files are left as they are.
  On any other server this script does nothing.
]]

if freeswitch.getGlobalVariable("softswitch_media_node") ~= "true" then return end

local INTERVAL = 15
local api = freeswitch.API()

local function log(level, msg)
  freeswitch.consoleLog(level, "[node_sync] " .. msg .. "\n")
end

-- Schedule the next run first, so a failure below can't stop the syncing.
api:executeString("sched_del softswitch_node_sync")
api:executeString("sched_api +" .. INTERVAL .. " softswitch_node_sync luarun softswitch/node_sync.lua")

local conf = freeswitch.getGlobalVariable("conf_dir") or ""
if not conf:match("^/[%w/_.-]+$") then
  log("ERR", "unexpected conf_dir '" .. conf .. "'")
  return
end
local DIRS = {
  gateway = conf .. "/sip_profiles/carrier",
  stir = conf .. "/stir_shaken",
}
-- File names each kind may have (as the app writes them).
local function valid(kind, rel)
  if kind == "gateway" then return rel:match("^[%w_-]+%.xml$") ~= nil end
  if kind == "stir" then return rel:match("^[%w_.-]+$") ~= nil or rel:match("^ca/%x+%.%d+$") ~= nil end
  return false
end

-- 1. What the main server has.
local dsn = freeswitch.getGlobalVariable("softswitch_db_dsn")
local dbh = dsn and freeswitch.Dbh(dsn)
if not dbh or not dbh:connected() then
  log("WARNING", "the main server's database is unreachable; files left as they are")
  return
end
local wanted = { gateway = {}, stir = {} }
local ok = dbh:query("SELECT name, content FROM softswitch_node_files()", function(row)
  local kind, rel = tostring(row.name):match("^(%a+)/(.+)$")
  if kind and valid(kind, rel) then
    wanted[kind][rel] = row.content or ""
  else
    log("WARNING", "ignored unexpected file '" .. tostring(row.name) .. "'")
  end
end)
dbh:release()
if not ok then
  log("WARNING", "could not read the main server's files; files left as they are")
  return
end

-- 2. What this node has.
local function existing(kind)
  local files = {}
  local depth = kind == "stir" and 2 or 1
  local p = io.popen("find '" .. DIRS[kind] .. "' -maxdepth " .. depth .. " -type f ! -name '*.tmp' -printf '%P\\n' 2>/dev/null")
  if p then
    for rel in p:lines() do
      if valid(kind, rel) then files[rel] = true end
    end
    p:close()
  end
  return files
end

local function read(path)
  local f = io.open(path, "rb")
  if not f then return nil end
  local s = f:read("*a")
  f:close()
  return s
end

local function write(path, content)
  local dir = path:match("^(.*)/[^/]+$")
  os.execute("mkdir -p '" .. dir .. "'")
  local tmp = path .. ".tmp"
  local f, err = io.open(tmp, "wb")
  if not f then
    log("ERR", "cannot write " .. path .. ": " .. tostring(err))
    return false
  end
  f:write(content)
  f:close()
  os.execute("chmod 0640 '" .. tmp .. "'")
  return os.rename(tmp, path)
end

-- 3. Bring this node in line.
local changed = { gateway = {}, stir = {} }
for kind, dir in pairs(DIRS) do
  for rel, content in pairs(wanted[kind]) do
    local path = dir .. "/" .. rel
    if read(path) ~= content and write(path, content) then
      table.insert(changed[kind], rel)
    end
  end
  for rel in pairs(existing(kind)) do
    if wanted[kind][rel] == nil then
      os.remove(dir .. "/" .. rel)
      table.insert(changed[kind], rel)
    end
  end
end

if #changed.gateway > 0 then
  log("NOTICE", "gateways updated from the main server: " .. table.concat(changed.gateway, ", "))
  -- (While FreeSWITCH is still starting, the carrier profile loads them itself.)
  if (api:executeString("sofia status profile carrier") or ""):match("RUNNING") then
    for _, rel in ipairs(changed.gateway) do
      api:executeString("sofia profile carrier killgw " .. (rel:gsub("%.xml$", "")))
    end
    -- Includes are only re-read by reloadxml; rescan then loads the new gateways.
    api:executeString("reloadxml")
    api:executeString("sofia profile carrier rescan")
  end
end
if #changed.stir > 0 then
  log("WARNING", "STIR/SHAKEN files updated from the main server; restart FreeSWITCH on this node to use them")
end

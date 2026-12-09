-- Fboard Lua plugin example.
-- Copy this directory to plugins/demo and enable it from the admin panel.
-- db.ping example: enabling it requires adding "db" to permissions in plugin.json (lands in X05).
-- fboard.db.query only allows SELECT/WITH; bind parameters as a table.

function handle(method, params)
  if method == "action.execute" then
    local message = (params._config and params._config.message) or "hello"
    return {
      ok = true,
      action = params.action,
      message = message,
      uuid = fboard.uuid(),
    }
  end

  if method == "hook.filter" then
    -- Hook filters must return { value = ... }.
    return { value = params.value }
  end

  if method == "db.ping" then
    local ok, result = pcall(function()
      return fboard.db.query("SELECT 1 AS ok", {})
    end)
    if not ok then
      return { ok = false, error = tostring(result) }
    end
    local rows = result or {}
    return {
      ok = true,
      rows = #rows,
      first_ok = rows[1] and rows[1].ok or nil,
    }
  end

  if method == "plugin.ui" then
    return {
      {
        slot = "dashboard.top",
        component = "markdown",
        content = "Demo Lua plugin loaded.",
      },
    }
  end

  return nil
end

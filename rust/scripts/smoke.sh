#!/usr/bin/env bash
# Minimal smoke test against a running Rust core.
#
# Usage:
#   BASE=http://127.0.0.1:7001 \
#   EMAIL=admin@example.com PASSWORD=admin12345 \
#   SERVER_TOKEN=... SUBSCRIBE_TOKEN=... \
#   MACHINE_ID=1 MACHINE_TOKEN=... METRICS_TOKEN=... ./rust/scripts/smoke.sh
set -euo pipefail

BASE="${BASE:-http://127.0.0.1:7001}"
EMAIL="${EMAIL:-admin@example.com}"
PASSWORD="${PASSWORD:-admin12345}"
SERVER_TOKEN="${SERVER_TOKEN:-}"
SUBSCRIBE_TOKEN="${SUBSCRIBE_TOKEN:-}"
MACHINE_ID="${MACHINE_ID:-0}"
MACHINE_TOKEN="${MACHINE_TOKEN:-}"
METRICS_TOKEN="${METRICS_TOKEN:-}"

say() { printf '\n== %s\n' "$1"; }

say "healthz"
curl -fsS "$BASE/healthz" >/dev/null

say "readyz"
curl -fsS "$BASE/readyz" >/dev/null

say "security headers"
# routes.rs registers SetResponseHeaderLayer (CSP / X-Content-Type-Options /
# X-Frame-Options) over all routes incl. /healthz; missing any header fails.
HEADERS=$(curl -fsS -D - -o /dev/null "$BASE/healthz")
for hdr in content-security-policy x-content-type-options x-frame-options; do
  if ! printf '%s\n' "$HEADERS" | grep -qi "^$hdr:"; then
    echo "FAIL: missing security header: $hdr" >&2
    exit 1
  fi
done

say "413 body-limit probe"
# No credentials needed: routes.rs DefaultBodyLimit::max(state.cfg.body_limit_bytes)
# (default 2MiB, FBOARD_BODY_LIMIT_BYTES in config.rs) rejects oversized bodies
# in the middleware stack before the login handler runs.
BODY_LIMIT="${FBOARD_BODY_LIMIT_BYTES:-2097152}"
TMP_BODY=$(mktemp)
trap 'rm -f "$TMP_BODY"' EXIT
BODY_LIMIT="$BODY_LIMIT" python3 -c 'import json,os,sys; lim=int(os.environ["BODY_LIMIT"]); sys.stdout.write(json.dumps({"email":"probe@example.com","password":"probe","pad":"x"*(lim+1024)}))' > "$TMP_BODY"
CODE=$(curl -sS -o /dev/null -w '%{http_code}' -X POST "$BASE/api/v1/passport/auth/login" \
  -H 'Content-Type: application/json' \
  --data-binary @"$TMP_BODY")
if [ "$CODE" != "413" ]; then
  echo "FAIL: oversized login body expected 413, got $CODE" >&2
  exit 1
fi

say "version"
curl -fsS "$BASE/version" | FBOARD_EXPECT_GIT_SHA="${FBOARD_EXPECT_GIT_SHA:-}" python3 -c 'import sys,os,json; d=json.load(sys.stdin); assert "version" in d, "missing version field"; assert "git_sha" in d, "missing git_sha field"; exp=os.environ.get("FBOARD_EXPECT_GIT_SHA",""); assert not exp or d["git_sha"]==exp, "git_sha mismatch: got %r want %r" % (d["git_sha"], exp); print(d["version"])'

if [ -n "$METRICS_TOKEN" ]; then
  say "metrics auth"
  CODE=$(curl -sS -o /dev/null -w '%{http_code}' "$BASE/metrics")
  if [ "$CODE" != "401" ]; then
    echo "FAIL: /metrics without token expected 401, got $CODE" >&2
    exit 1
  fi
  curl -fsS "$BASE/metrics" -H "Authorization: Bearer $METRICS_TOKEN" >/dev/null
else
  say "metrics auth skipped"
  echo "METRICS_TOKEN not set, skipping /metrics auth checks"
fi

say "guest config"
curl -fsS "$BASE/api/v1/guest/comm/config" | head -c 300; echo

say "login"
LOGIN=$(curl -fsS -X POST "$BASE/api/v1/passport/auth/login" \
  -H 'Content-Type: application/json' \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\"}")
AUTH=$(printf '%s' "$LOGIN" | python3 -c 'import sys,json;print(json.load(sys.stdin)["data"]["auth_data"])')
printf '%s\n' "$LOGIN" | head -c 300; echo

say "user info"
curl -fsS "$BASE/api/v1/user/info" -H "Authorization: $AUTH" | head -c 300; echo

say "plans"
curl -fsS "$BASE/api/v1/guest/plan/fetch" | head -c 300; echo

if [ -n "$SUBSCRIBE_TOKEN" ]; then
  say "subscription (general)"
  curl -fsS "$BASE/s/$SUBSCRIBE_TOKEN" -A 'v2rayN/6.31' | base64 -d | head -3
  say "subscription (clash)"
  curl -fsS "$BASE/s/$SUBSCRIBE_TOKEN" -A 'Clash/1.18' | head -3
  say "subscription (sing-box)"
  curl -fsS "$BASE/s/$SUBSCRIBE_TOKEN" -A 'sing-box/1.10' | head -c 200; echo
fi

if [ -n "$SERVER_TOKEN" ]; then
  say "node handshake"
  curl -fsS "$BASE/api/v2/server/handshake?token=$SERVER_TOKEN&node_id=1"; echo
  say "node config"
  curl -fsS "$BASE/api/v2/server/config?token=$SERVER_TOKEN&node_id=1" | head -c 300; echo
  say "node users"
  curl -fsS "$BASE/api/v2/server/user?token=$SERVER_TOKEN&node_id=1" | head -c 300; echo
fi

if [ "$MACHINE_ID" != "0" ] && [ -n "$MACHINE_TOKEN" ]; then
  say "machine nodes"
  curl -fsS -X POST "$BASE/api/v2/server/machine/nodes" \
    -H 'Content-Type: application/json' \
    -d "{\"machine_id\":$MACHINE_ID,\"token\":\"$MACHINE_TOKEN\"}"; echo
fi

say "admin core"
for path in \
  "/api/v2/admin/config/fetch?key=app_name" \
  "/api/v2/admin/plan/fetch" \
  "/api/v2/admin/server/manage/getNodes" \
  "/api/v2/admin/plugin/getPlugins" \
  "/api/v2/admin/stat/getStats"; do
  printf '%-52s ' "$path"
  if curl -fsS "$BASE$path" -H "Authorization: $AUTH" >/dev/null; then
    echo OK
  else
    echo "FAIL $path" >&2
    exit 1
  fi
done

say "done"

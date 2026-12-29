#!/usr/bin/env bash

#
# -------------------------------------------------------------------------
# Order plugin for GLPI
# -------------------------------------------------------------------------
#
# LICENSE
#
# This file is part of Order.
#
# Order is free software; you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation; either version 3 of the License, or
# (at your option) any later version.
#
# Order is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with Order. If not, see <http://www.gnu.org/licenses/>.
# -------------------------------------------------------------------------
# @copyright Copyright (C) 2009-2023 by Order plugin team.
# @license   GPLv3 https://www.gnu.org/licenses/gpl-3.0.html
# @link      https://github.com/pluginsGLPI/order
# -------------------------------------------------------------------------
#

# GLPI 12 gate: proves that a plugin (or several at once) survives the
# upgrade of a GLPI 11 database to GLPI 12, and that it installs on an
# empty GLPI 12.
#
#   tools/glpi12/upgrade-path.sh                         # every *.conf beside this script
#   tools/glpi12/upgrade-path.sh a/plugin.conf b/x.conf  # several plugins in one database
#
# What it does, in the order production will do it:
#   1. installs GLPI $FROM_VERSION with the GLPI 11 line of the plugin ($BASE_REF),
#   2. fills the plugin's tables (seed.php) and takes a snapshot of them,
#   3. puts the GLPI $TO_VERSION code and THIS working copy of the plugin in
#      place, keeps config/ and files/, runs `database:update`,
#   4. resumes plugin execution, updates and activates the plugin,
#   5. checks: no row or column of the snapshot is lost or changed, every
#      class loads, every page answers, verify.php passes, a second install
#      changes nothing, GLPI's error log names the plugin nowhere,
#   6. installs, checks and uninstalls the plugin on an empty GLPI 12.
#
# Environment: FROM_VERSION TO_VERSION BASE_REF GLPI_CACHE WORK KEEP=1 PORT
#              DB_HOST DB_USER DB_PASS DB_NAME (dropped and recreated) PHP_BIN
#              STEPS="upgrade fresh"
# The DB_* account needs the right to create databases. KEEP=1 leaves the
# upgraded GLPI in $WORK/glpi12 for the other suites (GLPI_APP=…).
set -uo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
FROM_VERSION="${FROM_VERSION:-11.0.4}"
TO_VERSION="${TO_VERSION:-12.0.3}"
BASE_REF="${BASE_REF:-origin/main}"
GLPI_CACHE="${GLPI_CACHE:-$HOME/.cache/glpi-releases}"
PHP_BIN="${PHP_BIN:-php}"
export DB_HOST="${DB_HOST:-127.0.0.1}" DB_USER="${DB_USER:-glpi}" DB_PASS="${DB_PASS:-glpi}"
STEPS="${STEPS:-upgrade fresh}"
PORT="${PORT:-8312}"

if [ $# -gt 0 ]; then CONFS=("$@"); else CONFS=("$HERE"/*.conf); fi

# ── one entry per plugin ─────────────────────────────────────────────────
KEYS=(); SRCS=(); REPOS=(); DIRS=(); PREFIXES=(); PAGES_ALL=(); SKIPS=(); CHANGES=(); PREPS=()
for conf in "${CONFS[@]}"; do
  conf="$(cd "$(dirname "$conf")" && pwd)/$(basename "$conf")"
  [ -f "$conf" ] || { echo "No such file: $conf" >&2; exit 2; }
  PLUGIN_KEY='' PLUGIN_SRC='.' PLUGIN_TABLES='' PAGES='' SKIP_PAGES='' EXPECT_CHANGED='' PREPARE=''
  # shellcheck disable=SC1090
  . "$conf"
  KEYS+=("$PLUGIN_KEY"); SRCS+=("$PLUGIN_SRC"); DIRS+=("${conf%.conf}")
  REPOS+=("$(git -C "$(dirname "$conf")" rev-parse --show-toplevel)")
  PREFIXES+=("${PLUGIN_TABLES:-glpi_plugin_${PLUGIN_KEY}_}")
  PAGES_ALL+=("$PAGES"); SKIPS+=("$SKIP_PAGES"); CHANGES+=("$EXPECT_CHANGED"); PREPS+=("$PREPARE")
done

DB_NAME="${DB_NAME:-glpi12_gate_$(IFS=_; echo "${KEYS[*]}" | cut -c1-40)}"
if [ -n "${WORK:-}" ]; then mkdir -p "$WORK"; OWN_WORK=0; else WORK="$(mktemp -d)"; OWN_WORK=1; fi
WORK="$(cd "$WORK" && pwd)"

FAILED=0; SUMMARY=()
step()   { printf '\n\033[1m== %s ==\033[0m\n' "$1"; }
result() { # $1 = exit code, $2 = what
  if [ "$1" -eq 0 ]; then echo "PASS: $2"; SUMMARY+=("PASS  $2"); else echo "FAIL: $2"; SUMMARY+=("FAIL  $2"); FAILED=1; fi
}
finish() {
  printf '\n\033[1m== summary: GLPI %s -> %s, %s ==\033[0m\n' "$FROM_VERSION" "$TO_VERSION" "${KEYS[*]}"
  [ ${#SUMMARY[@]} -gt 0 ] && printf '  %s\n' "${SUMMARY[@]}"
  [ -n "${SRV:-}" ] && kill "$SRV" 2>/dev/null
  if [ "${KEEP:-0}" = 1 ]; then echo "kept: $WORK (database $DB_NAME)"; elif [ "$OWN_WORK" = 1 ]; then rm -rf "$WORK"; fi
  if [ $FAILED -eq 0 ]; then echo "GLPI 12 gate: PASS"; else echo "GLPI 12 gate: FAIL"; fi
  exit $FAILED
}
abort() { result 1 "$1"; finish; }

console() { # $1 = glpi dir, rest = console arguments
  local app="$1"; shift
  (cd "$app" && "$PHP_BIN" bin/console "$@" --no-interaction --allow-superuser)
}
unpack() { # $1 = version, $2 = target; leaves $2 as the glpi folder
  local tgz="$GLPI_CACHE/glpi-$1.tgz"
  mkdir -p "$GLPI_CACHE"
  if [ ! -s "$tgz" ]; then
    curl -fsSL -o "$tgz.part$$" "https://github.com/glpi-project/glpi/releases/download/$1/glpi-$1.tgz" && mv "$tgz.part$$" "$tgz" || return 1
  fi
  rm -rf "$2" "$2.x" && mkdir -p "$2.x" && tar -xzf "$tgz" -C "$2.x" && mv "$2.x/glpi" "$2" && rmdir "$2.x"
}
strict() { # $1 = glpi 12 dir: log deprecations and strict Twig errors too
  printf "<?php\ndefine('GLPI_LOG_LVL', 'debug');\ndefine('GLPI_STRICT_ENV', true);\n" > "$1/config/local_define.php"
}
copy_plugin() { # $1 = index, $2 = plugins dir: this working copy, tracked and new files, never ignored ones
  local dst="$2/${KEYS[$1]}"
  rm -rf "$dst" && mkdir -p "$dst"
  (cd "${REPOS[$1]}/${SRCS[$1]}" && git ls-files -z --cached --others --exclude-standard . | while IFS= read -r -d '' f; do [ -e "$f" ] && printf '%s\0' "$f"; done | tar -cf - --null -T -) | tar -xf - -C "$dst"
}
serve() { # $1 = glpi dir
  [ -n "${SRV:-}" ] && kill "$SRV" 2>/dev/null
  (cd "$1" && PHP_CLI_SERVER_WORKERS=4 exec "$PHP_BIN" -S "127.0.0.1:$PORT" -t public public/index.php >"$WORK/server.log" 2>&1) &
  SRV=$!
  for _ in $(seq 1 40); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && return 0; sleep 0.25; done
  return 1
}
checks() { # $1 = glpi dir, $2 = label
  local i rc
  serve "$1" || { result 1 "$2: web server"; return; }
  for i in "${!KEYS[@]}"; do
    "$PHP_BIN" "$HERE/kit.php" classes "$1" "${KEYS[$i]}";                       result $? "$2: ${KEYS[$i]}: every class loads"
    PAGES="${PAGES_ALL[$i]}" SKIP_PAGES="${SKIPS[$i]}" \
      "$PHP_BIN" "$HERE/kit.php" crawl "$1" "${KEYS[$i]}" "http://127.0.0.1:$PORT"; result $? "$2: ${KEYS[$i]}: every page answers"
  done
  kill "$SRV" 2>/dev/null; SRV=''
}

mysql_do() { "$PHP_BIN" -r '$m = new mysqli(getenv("DB_HOST"), getenv("DB_USER"), getenv("DB_PASS")); $m->query($argv[1]) or exit(1);' "$1"; }

if [[ " $STEPS " == *" upgrade "* ]]; then
  step "GLPI $FROM_VERSION with the GLPI 11 line of: ${KEYS[*]}"
  unpack "$FROM_VERSION" "$WORK/glpi11" || abort "download GLPI $FROM_VERSION"
  unpack "$TO_VERSION"   "$WORK/glpi12" || abort "download GLPI $TO_VERSION"
  mysql_do "DROP DATABASE IF EXISTS \`$DB_NAME\`" || abort "database account"
  console "$WORK/glpi11" database:install -H "$DB_HOST" -d "$DB_NAME" -u "$DB_USER" -p "$DB_PASS" --no-telemetry --force >"$WORK/install11.log" 2>&1 \
    || { tail -20 "$WORK/install11.log"; abort "install GLPI $FROM_VERSION"; }
  for i in "${!KEYS[@]}"; do
    mkdir -p "$WORK/glpi11/plugins/${KEYS[$i]}"
    git -C "${REPOS[$i]}" archive "$BASE_REF:${SRCS[$i]/#./}" | tar -xf - -C "$WORK/glpi11/plugins/${KEYS[$i]}" || abort "read $BASE_REF of ${KEYS[$i]}"
    # Assets a plugin's own suite needs before its install (custom asset definitions…).
    [ -n "${PREPS[$i]}" ] && { (GLPI_APP="$WORK/glpi11" bash -c "cd '${REPOS[$i]}' && ${PREPS[$i]}") || abort "${KEYS[$i]}: PREPARE"; }
  done
  for key in "${KEYS[@]}"; do
    console "$WORK/glpi11" plugin:install -u glpi "$key" && console "$WORK/glpi11" plugin:activate "$key"
    result $? "GLPI $FROM_VERSION: $key installs"
  done
  for i in "${!KEYS[@]}"; do
    if [ -f "${DIRS[$i]}.seed.php" ]; then
      GLPI_APP="$WORK/glpi11" "$PHP_BIN" "${DIRS[$i]}.seed.php"; result $? "GLPI $FROM_VERSION: ${KEYS[$i]} data seeded"
    fi
  done
  "$PHP_BIN" "$HERE/kit.php" snapshot "$WORK/glpi11" "$WORK/before.json" "${KEYS[*]}" "${PREFIXES[*]}" || abort "snapshot"

  step "upgrade to GLPI $TO_VERSION"
  cp "$WORK"/glpi11/config/{config_db.php,glpicrypt.key} "$WORK/glpi12/config/"
  [ -f "$WORK/glpi11/config/oauth.pem" ] && cp "$WORK"/glpi11/config/oauth.* "$WORK/glpi12/config/"
  rm -rf "$WORK/glpi12/files" && cp -a "$WORK/glpi11/files" "$WORK/glpi12/files"
  rm -rf "$WORK/glpi12/files/_cache" "$WORK/glpi12/files/_log"; mkdir -p "$WORK/glpi12/files/_cache" "$WORK/glpi12/files/_log"
  strict "$WORK/glpi12"
  for i in "${!KEYS[@]}"; do copy_plugin "$i" "$WORK/glpi12/plugins" || abort "copy ${KEYS[$i]}"; done
  console "$WORK/glpi12" database:update --no-telemetry >"$WORK/update12.log" 2>&1; rc=$?
  [ $rc -ne 0 ] && tail -30 "$WORK/update12.log"
  result $rc "GLPI $TO_VERSION: database update"
  # What GLPI says about old column types etc. of the plugin's tables: information, not a failure.
  grep -iE "deprecated|signed" "$WORK/update12.log" | sed 's/^/  note: /'
  # GLPI suspends every plugin when the core's major version changes, and
  # `database:update` leaves them suspended: nothing about plugins works before this.
  console "$WORK/glpi12" plugin:resume_execution >/dev/null; result $? "GLPI $TO_VERSION: plugin execution resumed"
  for key in "${KEYS[@]}"; do
    # A plugin whose version did not change is still installed: --force runs its update anyway.
    console "$WORK/glpi12" plugin:install -u glpi --force "$key" && console "$WORK/glpi12" plugin:activate "$key"
    result $? "GLPI $TO_VERSION: $key updates and activates"
  done
  "$PHP_BIN" "$HERE/kit.php" active "$WORK/glpi12" "${KEYS[*]}";  result $? "GLPI $TO_VERSION: plugins stay active"
  "$PHP_BIN" "$HERE/kit.php" snapshot "$WORK/glpi12" "$WORK/after.json" "${KEYS[*]}" "${PREFIXES[*]}" \
    && EXPECT_CHANGED="${CHANGES[*]}" "$PHP_BIN" "$HERE/kit.php" compare "$WORK/before.json" "$WORK/after.json"
  result $? "upgrade: no plugin data lost"
  for i in "${!KEYS[@]}"; do
    if [ -f "${DIRS[$i]}.verify.php" ]; then
      GLPI_APP="$WORK/glpi12" "$PHP_BIN" "${DIRS[$i]}.verify.php"; result $? "upgrade: ${KEYS[$i]} reads its GLPI 11 data"
    fi
  done
  rc=0
  for key in "${KEYS[@]}"; do
    { console "$WORK/glpi12" plugin:install -u glpi --force "$key" && console "$WORK/glpi12" plugin:activate "$key"; } >"$WORK/again.log" 2>&1 || { rc=1; tail -5 "$WORK/again.log"; }
  done
  [ $rc -eq 0 ] && "$PHP_BIN" "$HERE/kit.php" snapshot "$WORK/glpi12" "$WORK/again.json" "${KEYS[*]}" "${PREFIXES[*]}" \
    && EXPECT_CHANGED="${CHANGES[*]}" "$PHP_BIN" "$HERE/kit.php" compare "$WORK/after.json" "$WORK/again.json" same
  result $? "upgrade: a second plugin update changes nothing"
  checks "$WORK/glpi12" "upgraded"
  "$PHP_BIN" "$HERE/kit.php" log "$WORK/glpi12" "${KEYS[*]}";     result $? "upgraded: nothing about the plugin in GLPI's error log"
fi

if [[ " $STEPS " == *" fresh "* ]]; then
  step "empty GLPI $TO_VERSION"
  unpack "$TO_VERSION" "$WORK/fresh12" || abort "download GLPI $TO_VERSION"
  mysql_do "DROP DATABASE IF EXISTS \`${DB_NAME}_fresh\`"
  console "$WORK/fresh12" database:install -H "$DB_HOST" -d "${DB_NAME}_fresh" -u "$DB_USER" -p "$DB_PASS" --no-telemetry --force >"$WORK/install12.log" 2>&1 \
    || { tail -20 "$WORK/install12.log"; abort "install GLPI $TO_VERSION"; }
  strict "$WORK/fresh12"
  for i in "${!KEYS[@]}"; do
    copy_plugin "$i" "$WORK/fresh12/plugins"
    console "$WORK/fresh12" plugin:install -u glpi "${KEYS[$i]}" && console "$WORK/fresh12" plugin:activate "${KEYS[$i]}"
    result $? "empty GLPI $TO_VERSION: ${KEYS[$i]} installs"
  done
  checks "$WORK/fresh12" "empty"
  for i in "${!KEYS[@]}"; do
    console "$WORK/fresh12" plugin:uninstall "${KEYS[$i]}" \
      && "$PHP_BIN" "$HERE/kit.php" gone "$WORK/fresh12" "${PREFIXES[$i]}"
    result $? "empty GLPI $TO_VERSION: ${KEYS[$i]} uninstalls without leaving tables"
  done
  "$PHP_BIN" "$HERE/kit.php" log "$WORK/fresh12" "${KEYS[*]}";    result $? "empty: nothing about the plugin in GLPI's error log"
  [ "${KEEP:-0}" = 1 ] || mysql_do "DROP DATABASE IF EXISTS \`${DB_NAME}_fresh\`"
fi
[ "${KEEP:-0}" = 1 ] || mysql_do "DROP DATABASE IF EXISTS \`$DB_NAME\`"
finish

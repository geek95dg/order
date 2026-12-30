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

#
# Rebuild lib/mpdf/: the PDF engine the plugin carries with it.
#
#   tools/mpdf/build-lib.sh [TARGET_DIR]
#
# Why a copy and not a normal vendor/ install:
#   * GLPI 11 ships no mPDF (only TCPDF) and GLPI 12 moves TCPDF to a new
#     major, so the plugin brings its own pinned engine.
#   * psr/log and psr/http-message are NOT copied: GLPI already loads them
#     (11.0.x and 12.x: psr/log 3.0.2, psr/http-message 2.0). composer.json
#     "replace"s them so Composer resolves mPDF's shims against those exact
#     versions, and the plugin never ships a second, possibly different copy.
#   * Only what mPDF needs at run time is kept: its src/ and data/, the
#     DejaVu fonts (Polish characters; sans, serif and mono), FPDI, DeepCopy
#     and the two small mPDF shims. Tests, tooling and the other ~70 fonts
#     (~85 MB) are dropped.
#
# The versions are pinned by tools/mpdf/composer.lock (exact commits).
# To move to a newer mPDF: change the version in composer.json, run
# `composer update --lock --no-install` in tools/mpdf/, run this script,
# run the plugin's PDF tests, and do the same in every plugin of the family
# (they must carry the same version, see lib/mpdf/README.md).
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TARGET="${1:-}"
if [ -z "${TARGET}" ]; then
    echo "usage: $0 TARGET_DIR   (the plugin's lib/mpdf directory)" >&2
    exit 2
fi
mkdir -p "${TARGET}"
TARGET="$(cd "${TARGET}" && pwd)"

WORK="$(mktemp -d)"
trap 'rm -rf "${WORK}"' EXIT

cp "${HERE}/composer.json" "${HERE}/composer.lock" "${WORK}/"
# --no-scripts / --no-plugins: nothing from a downloaded package runs here.
composer install --working-dir="${WORK}" --no-dev --no-scripts --no-plugins \
    --no-interaction --no-progress --quiet

V="${WORK}/vendor"
STAGE="${WORK}/stage"
mkdir -p "${STAGE}/mpdf/ttfonts" "${STAGE}/fpdi" "${STAGE}/deep-copy" \
         "${STAGE}/psr-log-aware-trait" "${STAGE}/psr-http-message-shim"

# mPDF: code, data tables, licence. src/functions*.php only hold polyfills
# for PHP < 8 and development helpers; the engine never loads them.
cp -R "${V}/mpdf/mpdf/src" "${V}/mpdf/mpdf/data" "${STAGE}/mpdf/"
rm -f "${STAGE}/mpdf/src/functions.php" "${STAGE}/mpdf/src/functions-dev.php"
cp "${V}/mpdf/mpdf/LICENSE.txt" "${V}/mpdf/mpdf/CREDITS.txt" "${STAGE}/mpdf/"
for f in DejaVuSans DejaVuSans-Bold DejaVuSans-Oblique DejaVuSans-BoldOblique \
         DejaVuSerif DejaVuSerif-Bold DejaVuSerif-Italic DejaVuSerif-BoldItalic \
         DejaVuSansMono DejaVuSansMono-Bold DejaVuSansMono-Oblique DejaVuSansMono-BoldOblique; do
    cp "${V}/mpdf/mpdf/ttfonts/${f}.ttf" "${STAGE}/mpdf/ttfonts/"
done
cp "${V}/mpdf/mpdf/ttfonts/DejaVuinfo.txt" "${STAGE}/mpdf/ttfonts/"

cp -R "${V}/setasign/fpdi/src" "${V}/setasign/fpdi/LICENSE.txt" "${STAGE}/fpdi/"
cp -R "${V}/myclabs/deep-copy/src" "${V}/myclabs/deep-copy/LICENSE" "${STAGE}/deep-copy/"
cp -R "${V}/mpdf/psr-log-aware-trait/src" "${STAGE}/psr-log-aware-trait/"
cp -R "${V}/mpdf/psr-http-message-shim/src" "${STAGE}/psr-http-message-shim/"

# Record exactly what was copied (name, version, commit) for audits.
php -r '
    $lock = json_decode(file_get_contents($argv[1]), true);
    foreach ($lock["packages"] as $p) {
        // random_compat is a PHP 5 polyfill mPDF still requires; nothing of it is copied.
        if ($p["name"] === "paragonie/random_compat") {
            continue;
        }
        printf("%s %s %s %s\n", $p["name"], $p["version"], $p["source"]["reference"], implode(",", (array) ($p["license"] ?? [])));
    }
' "${WORK}/composer.lock" > "${STAGE}/VERSIONS"

# Replace the old copy, keeping the hand-written README.
for d in mpdf fpdi deep-copy psr-log-aware-trait psr-http-message-shim; do
    rm -rf "${TARGET:?}/${d}"
    cp -R "${STAGE}/${d}" "${TARGET}/${d}"
done
cp "${STAGE}/VERSIONS" "${TARGET}/VERSIONS"
echo "lib/mpdf rebuilt in ${TARGET}:"
cat "${TARGET}/VERSIONS"
du -sh "${TARGET}"

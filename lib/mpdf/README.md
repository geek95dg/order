# lib/mpdf — the plugin's PDF engine (third-party code, do not edit)

This directory is a pruned copy of [mPDF](https://github.com/mpdf/mpdf) and
the few libraries it needs at run time. The plugin's PDF engine class loads
it with its own autoloader, on first use only.

| Directory | Package | Licence |
|---|---|---|
| `mpdf/` | mpdf/mpdf (`src/`, `data/`, 12 DejaVu fonts) | GPL-2.0-only |
| `fpdi/` | setasign/fpdi (`src/`) | MIT |
| `deep-copy/` | myclabs/deep-copy (`src/`) | MIT |
| `psr-log-aware-trait/` | mpdf/psr-log-aware-trait (`src/`) | MIT |
| `psr-http-message-shim/` | mpdf/psr-http-message-shim (`src/`) | MIT |

`VERSIONS` lists the exact version and commit of each package.

## Why it is bundled

* wkhtmltopdf (the previous engine) is abandoned and missing from Ubuntu
  26.04; Chromium is only a snap there. Both were external programs.
* GLPI 11.0.x ships TCPDF but no mPDF, and GLPI 12 moves TCPDF to a new
  major version, so relying on GLPI's own PDF library would tie the
  plugin's documents to the core's version.
* mPDF is plain PHP (needs `ext-gd` and `ext-mbstring`, which GLPI requires
  anyway).

## What is left out, on purpose

* `psr/log` and `psr/http-message`: GLPI loads them already (11.0.x and
  12.x both ship psr/log 3.0.2 and psr/http-message 2.0). The engine's
  autoloader only serves the namespaces of this directory, so GLPI's copies
  are the ones used and a plugin never brings a second, different one.
* `paragonie/random_compat` (a PHP 5 polyfill) and mPDF's
  `src/functions.php` (polyfills for PHP < 8).
* mPDF's tests, tooling and ~70 other fonts (~85 MB). Only DejaVu Sans,
  Serif and Sans Mono (regular, bold, italic, bold italic) are kept: they
  cover Polish, and every font family a document names is printed in the
  DejaVu font of its kind (sans, serif or monospace).

## Rebuilding / upgrading

`tools/mpdf/build-lib.sh <this directory>` rebuilds it from Packagist with
the versions pinned in `tools/mpdf/composer.lock`. To upgrade: change the
version in `tools/mpdf/composer.json`, run
`composer update --lock --no-install --no-scripts --no-plugins` in
`tools/mpdf/`, run the build script, run the plugin's PDF tests.

**Keep the same version in every plugin of the family** (equipmenttransfer,
pdfexporter, order, assetsmovement). Each plugin registers its own
autoloader for the `Mpdf\` namespace; when two of them render a PDF in the
same PHP request (a cron run, for example), the first registered serves all
`Mpdf\` classes, which is only safe when the copies are identical.

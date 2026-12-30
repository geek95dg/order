<?php

/**
 * -------------------------------------------------------------------------
 * Order plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of Order.
 *
 * Order is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * Order is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Order. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 * @copyright Copyright (C) 2009-2023 by Order plugin team.
 * @license   GPLv3 https://www.gnu.org/licenses/gpl-3.0.html
 * @link      https://github.com/pluginsGLPI/order
 * -------------------------------------------------------------------------
 */

/**
 * Integration tests of the OT document's PDF engine (2.15.0).
 *
 * They run inside a real GLPI with this plugin installed and active, so the
 * OT goes through the plugin's own code (PluginOrderOt::processAction(): HTML,
 * PDF, GLPI Document linked to the order, bill) on the real database - no
 * stub anywhere. They write orders, suppliers, assets and documents: run
 * them on a throwaway instance only.
 *
 *   GLPI_APP=/path/to/glpi php tests/integration/run.php
 *
 * Needs poppler-utils (pdftotext, pdfinfo, pdffonts, pdfimages) and a GLPI
 * whose plugins/order is this checkout (a copy or a symlink), logged in as
 * glpi/glpi (a fresh install). Two checks make the engine fail on purpose:
 * one puts a file where mPDF's temporary directory goes, one renames the
 * plugin's lib/mpdf for a moment; both are put back when the run ends,
 * however it ends (short of a kill -9).
 *
 * Exit code 0 = every assertion passed.
 */

// ── locate and boot GLPI ─────────────────────────────────────────────────
$app = getenv('GLPI_APP') ?: '';
if ($app === '' || !is_file($app . '/vendor/autoload.php')) {
    fwrite(STDERR, "Cannot find a GLPI installation. Set GLPI_APP=/path/to/glpi.\n");
    exit(2);
}
chdir($app);
require_once $app . '/vendor/autoload.php';
(new \Glpi\Kernel\Kernel())->boot();
require_once $app . '/inc/includes.php';

// A request the engine must never make would otherwise hang the run.
ini_set('default_socket_timeout', '5');

// ── micro test harness ───────────────────────────────────────────────────
final class T
{
    public static int $passed = 0;
    /** @var string[] */
    public static array $failures = [];
    private static string $group = '';

    public static function group(string $name): void
    {
        self::$group = $name;
        echo "\n\033[1m# {$name}\033[0m\n";
    }

    public static function ok(bool $cond, string $what, string $detail = ''): void
    {
        if ($cond) {
            self::$passed++;
            echo "  \033[32mok\033[0m   {$what}\n";
            return;
        }
        self::$failures[] = self::$group . ' :: ' . $what . ($detail !== '' ? "\n       {$detail}" : '');
        echo "  \033[31mFAIL\033[0m {$what}\n";
        if ($detail !== '') {
            echo "       {$detail}\n";
        }
    }

    public static function same(mixed $expected, mixed $actual, string $what): void
    {
        self::ok(
            $expected === $actual,
            $what,
            'expected: ' . var_export($expected, true) . "\n       actual:   " . var_export($actual, true),
        );
    }

    public static function contains(string $haystack, string $needle, string $what): void
    {
        self::ok(
            str_contains($haystack, $needle),
            $what,
            'not found: ' . var_export($needle, true) . "\n       in: " . mb_substr(preg_replace('/\s+/', ' ', $haystack) ?? '', 0, 300),
        );
    }

    public static function notContains(string $haystack, string $needle, string $what): void
    {
        self::ok(!str_contains($haystack, $needle), $what, 'unexpectedly found: ' . var_export($needle, true));
    }

    public static function summary(): int
    {
        $n = count(self::$failures);
        echo "\n" . str_repeat('-', 60) . "\n";
        if ($n === 0) {
            echo "\033[32mAll " . self::$passed . " assertions passed.\033[0m\n";
            return 0;
        }
        echo "\033[31m{$n} failure(s), " . self::$passed . " passed:\033[0m\n";
        foreach (self::$failures as $f) {
            echo "  - {$f}\n";
        }
        return 1;
    }
}

// ── helpers ──────────────────────────────────────────────────────────────

/**
 * Run a program with an argument array (no shell) and return its exit code
 * and standard output.
 *
 * @param string[] $cmd
 * @return array{code: int, out: string}
 */
function qaRun(array $cmd): array
{
    $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return ['code' => -1, 'out' => ''];
    }
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($proc), 'out' => $out];
}

function pdfText(string $pdf): string
{
    return qaRun(['pdftotext', '-enc', 'UTF-8', $pdf, '-'])['out'];
}

/** Text without any white space: a word the PDF wraps over two lines still matches. */
function squeeze(string $text): string
{
    return preg_replace('/\s+/u', '', $text) ?? '';
}

function pdfPages(string $pdf): int
{
    return preg_match('/^Pages:\s+(\d+)/m', qaRun(['pdfinfo', $pdf])['out'], $m) ? (int) $m[1] : -1;
}

function pdfInfo(string $pdf, string $key): string
{
    return preg_match('/^' . preg_quote($key, '/') . ':\s*(.*)$/m', qaRun(['pdfinfo', $pdf])['out'], $m) ? trim($m[1]) : '';
}

function pdfImageCount(string $pdf): int
{
    $lines = array_filter(explode("\n", qaRun(['pdfimages', '-list', $pdf])['out']), 'strlen');
    return max(0, count($lines) - 2);
}

/** Height (pt) of the first word $word in the PDF's text boxes. */
function wordHeight(string $pdf, string $word): float
{
    $bbox = qaRun(['pdftotext', '-bbox', $pdf, '-'])['out'];
    $re = '/<word xMin="[\d.]+" yMin="([\d.]+)" xMax="[\d.]+" yMax="([\d.]+)">' . preg_quote($word, '/') . '<\/word>/';
    return preg_match($re, $bbox, $m) ? (float) $m[2] - (float) $m[1] : -1.0;
}

function orderLog(): string
{
    return (string) @file_get_contents(GLPI_LOG_DIR . '/order.log');
}

/** @return string[] the OT files the engine left in GLPI's temporary directory */
function tmpOtFiles(): array
{
    return glob(GLPI_TMP_DIR . '/OT_*') ?: [];
}

/** Session messages of one level, as GLPI shows them after the redirect. */
function messages(int $level): array
{
    return (array) ($_SESSION['MESSAGE_AFTER_REDIRECT'][$level] ?? []);
}

/**
 * An order with delivered lines, each linked to a real asset with a serial,
 * the way the delivery and the item generation leave it.
 *
 * @param array<int, array{0: string, 1: string, 2: string, 3: float}> $lines itemtype, reference name, serial, price
 */
function makeOrder(string $supplierName, array $lines): int
{
    $suffix = bin2hex(random_bytes(3));
    $suppliers_id = (int) (new Supplier())->add(['name' => $supplierName, 'entities_id' => 0]);
    $order = new PluginOrderOrder();
    $orders_id = (int) $order->add([
        'entities_id'  => 0,
        'num_order'    => 'QA-' . $suffix,
        'name'         => 'QA ' . $suffix,
        'suppliers_id' => $suppliers_id,
        'order_date'   => '2026-11-20',
    ]);
    foreach ($lines as $i => [$itemtype, $refname, $serial, $price]) {
        $refs_id = (int) (new PluginOrderReference())->add([
            // Reference names are unique per entity; the suffix keeps re-runs apart.
            'name'        => $refname . ' {' . $suffix . '-' . $i . '}',
            'itemtype'    => $itemtype,
            'entities_id' => 0,
        ]);
        $asset = getItemForItemtype($itemtype);
        $assets_id = (int) $asset->add(['name' => 'qa-' . $suffix . '-' . $i, 'serial' => $serial, 'entities_id' => 0]);
        (new PluginOrderOrder_Item())->add([
            'plugin_order_orders_id'     => $orders_id,
            'plugin_order_references_id' => $refs_id,
            'itemtype'                   => $itemtype,
            'items_id'                   => $assets_id,
            'entities_id'                => 0,
            'price_taxfree'              => $price,
            'price_discounted'           => $price,
            'price_ati'                  => round($price * 1.23, 2),
            'states_id'                  => PluginOrderOrder::ORDER_DEVICE_DELIVRED,
            'delivery_date'              => sprintf('2026-12-%02d', 1 + $i % 28),
        ]);
    }
    return $orders_id;
}

/** @return array{doc: Document, path: string} */
function documentOf(int $doc_id): array
{
    $doc = new Document();
    $doc->getFromDB($doc_id);
    return ['doc' => $doc, 'path' => GLPI_DOC_DIR . '/' . ($doc->fields['filepath'] ?? '')];
}

/**
 * A plain HTTP server on a free local port that logs every request it gets
 * and answers it with something mPDF could use (a PNG, a style sheet): if
 * the engine ever fetched a resource, the log says so and the image shows up
 * in the PDF.
 *
 * @return array{base: string, port: int, proc: resource, log: string, dir: string}|null
 */
function qaCanary(): ?array
{
    $probe = @stream_socket_server('tcp://127.0.0.1:0');
    if ($probe === false) {
        return null;
    }
    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);
    $port = (int) substr($name, (int) strrpos($name, ':') + 1);

    $dir = sys_get_temp_dir() . '/order-qa-canary-' . $port;
    @mkdir($dir, 0700, true);
    $log = $dir . '/requests.log';
    file_put_contents($log, '');
    $png = base64_encode(qaPng(40, 30));
    file_put_contents($dir . '/router.php', <<<PHP
        <?php
        file_put_contents(__DIR__ . '/requests.log', (\$_SERVER['REQUEST_URI'] ?? '?') . "\\n", FILE_APPEND);
        if (str_ends_with(parse_url(\$_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '', '.css')) {
            header('Content-Type: text/css');
            echo 'body { color: red; background: url(/from-css.png); }';
            return true;
        }
        header('Content-Type: image/png');
        echo base64_decode('{$png}');
        return true;
        PHP);

    $proc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir . '/server.out', 'a'], 2 => ['file', $dir . '/server.out', 'a']],
        $pipes,
        $dir,
    );
    if (!is_resource($proc)) {
        return null;
    }
    $canary = ['base' => 'http://127.0.0.1:' . $port, 'port' => $port, 'proc' => $proc, 'log' => $log, 'dir' => $dir];
    register_shutdown_function(static function () use ($proc, $dir): void {
        if (is_resource($proc)) {
            @proc_terminate($proc);
            @proc_close($proc);
        }
        // A failed check has printed what the server logged.
        foreach (['requests.log', 'router.php', 'server.out'] as $file) {
            @unlink($dir . '/' . $file);
        }
        @rmdir($dir);
    });
    $deadline = microtime(true) + 15;
    while (microtime(true) < $deadline) {
        $s = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.5);
        if ($s !== false) {
            fclose($s);
            return $canary;
        }
        usleep(100000);
    }
    return null;
}

function qaPng(int $w, int $h): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, (int) imagecolorallocate($im, 200, 30, 30));
    ob_start();
    imagepng($im);
    return (string) ob_get_clean();
}

/** Put a renamed path back, once, whatever ends the run. */
function qaRestoreLater(string $from, string $to): callable
{
    $done = false;
    $restore = static function () use ($from, $to, &$done): void {
        if (!$done && file_exists($from)) {
            if (is_file($to)) {
                @unlink($to);
            }
            if (!file_exists($to)) {
                rename($from, $to);
            }
        }
        $done = true;
    };
    register_shutdown_function($restore);
    return $restore;
}

// ── log in so session-dependent code behaves as in a real request ────────
$auth = new Auth();
if (!$auth->login('glpi', 'glpi', true)) {
    fwrite(STDERR, "Cannot log in as glpi/glpi - is this a fresh GLPI install?\n");
    exit(2);
}
$_SESSION['glpiactive_entity'] = 0;
$_SESSION['glpiactiveentities'] = [0];
$_SESSION['glpiactiveentities_string'] = "'0'";
Session::loadLanguage('en_GB');

$plugin_dir = Plugin::getPhpDir('order');
$lines = [
    ['Computer', 'Laptop Dell Latitude 5450 – 16 GB RAM, dysk 512 GB', 'CN-5CG4123XYZ', 4599.99],
    ['Monitor', 'Monitor Dell P2425H 24" (stojak z regulacją wysokości)', 'CN0ABC123ŁÓ', 829.00],
    ['Phone', 'Telefon służbowy Samsung Galaxy A55 – 8/256 GB', 'R58W12345ŻŹ', 1749.50],
    ['Peripheral', 'Stacja dokująca Dell WD19S – zasilacz 130 W', 'HB2Q9Z3', 1099.00],
    ['Computer', 'Komputer stacjonarny HP Elite Mini 800 G9 – księgowość', 'CZC4412ĆŚ', 3899.00],
    ['Monitor', 'Monitor iiyama ProLite XUB2493HS – sala konferencyjna', '1164323A0042', 639.90],
];
$params = [
    'cost_center'    => 'MPK-4410 Magazyn Ożarów',
    'invoice_number' => 'FV/2026/12/0815',
    'num_order'      => 'ZAM/2026/ŁÓDŹ/0042',
    'date_usage'     => '2026-12-15',
    'date_warehouse' => '',
    'serial_source'  => '',
];

// ═════════════════════════════════════════════════════════════════════════
T::group('1. The plugin and its bundled engine');

T::ok(Plugin::isPluginActive('order'), 'the order plugin is installed and active in this GLPI');
T::same('2.15.0', PLUGIN_ORDER_VERSION, 'plugin version');
T::ok(PluginOrderPdfengine::isAvailable(), 'the bundled mPDF is usable on this PHP (gd, mbstring, lib/mpdf)');
T::same('v8.3.2', PluginOrderPdfengine::version(), 'lib/mpdf/VERSIONS names mPDF 8.3.2');
T::ok(!method_exists(PluginOrderOt::class, 'findBinary'), 'no PDF program is looked for any more (findBinary() is gone)');

// No PDF code may start a program: no exec() family call and no name of the
// old programs in any string of the plugin's own PHP code.
$forbidden_calls = ['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec'];
$offenders = [];
$programs = [];
$files = array_merge(
    glob($plugin_dir . '/{inc,front,ajax}/*.php', GLOB_BRACE) ?: [],
    glob($plugin_dir . '/report/*/*.php') ?: [],
    [$plugin_dir . '/setup.php', $plugin_dir . '/hook.php'],
);
foreach ($files as $file) {
    $tokens = array_values(array_filter(
        token_get_all((string) file_get_contents($file)),
        static fn($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
    ));
    foreach ($tokens as $k => $tok) {
        if (!is_array($tok)) {
            continue;
        }
        $prev = $tokens[$k - 1] ?? null;
        $is_member = is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true);
        if (
            in_array($tok[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
            && !$is_member
            && in_array(strtolower(ltrim($tok[1], '\\')), $forbidden_calls, true)
            && ($tokens[$k + 1] ?? null) === '('
        ) {
            $offenders[] = basename($file) . ':' . $tok[2] . ' ' . $tok[1] . '()';
        }
        if (
            in_array($tok[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)
            && preg_match('/wkhtmltopdf|chromium|chrome/i', $tok[1])
        ) {
            $programs[] = basename($file) . ':' . $tok[2];
        }
    }
}
T::same([], $offenders, 'no exec / shell_exec / proc_open / ... call in the plugin code');
T::same([], $programs, 'no wkhtmltopdf / Chromium left in the plugin code');

// ═════════════════════════════════════════════════════════════════════════
T::group('2. An OT through the plugin\'s own code: PDF, Document, bill');

$tmp_before = tmpOtFiles();
$orders_id = makeOrder('Komputronik S.A. – Dział Sprzedaży Hurtowej (Łódź)', $lines);
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$result = (new PluginOrderOt())->processAction($orders_id, $params);
T::ok(is_array($result) && (int) $result['doc_id'] > 0, 'processAction() creates the OT document', var_export($result, true));
T::ok(is_array($result) && (int) $result['bill_id'] > 0, 'and the bill of the invoice number');
$doc_id = is_array($result) ? (int) $result['doc_id'] : 0;
['doc' => $doc, 'path' => $pdf] = documentOf($doc_id);
T::same('application/pdf', $doc->fields['mime'] ?? null, 'the Document is a PDF');
T::ok(str_ends_with((string) ($doc->fields['filename'] ?? ''), '.pdf'), 'named .pdf', (string) ($doc->fields['filename'] ?? ''));
T::ok(str_starts_with((string) ($doc->fields['filepath'] ?? ''), '_plugins/order/ot/'), 'stored with the other OT documents');
T::same('%PDF-', (string) @file_get_contents($pdf, false, null, 0, 5), 'the stored file is a PDF');
T::same(
    1,
    countElementsInTable('glpi_documents_items', ['documents_id' => $doc_id, 'itemtype' => PluginOrderOrder::class, 'items_id' => $orders_id]),
    'the Document is linked to the order',
);
T::same([], messages(WARNING), 'no warning is shown');
T::same($tmp_before, tmpOtFiles(), 'nothing is left in GLPI\'s temporary directory');

$text = pdfText($pdf);
$flat = squeeze($text);
foreach (
    [
        'Potwierdzenie włączenia do użytku / Lokalizacja środków trwałych',
        '(Nachweis der Inbetriebnahme / Verteilung der Sachanlagen)',
        'Zmiany lokalizacji środków trwałych / (Verschiebung von Anlagenvermögen)',
        'Dostawca / Producent: Komputronik S.A. – Dział Sprzedaży Hurtowej (Łódź)',
        'Numer faktury: FV/2026/12/0815',
        // Table cells wrap, and the text of a row comes out cell by cell:
        // the line of a cell is what can be looked for.
        'Komputer stacjonarny HP Elite Mini 800',
        'G9 – księgowość',
        'Telefon służbowy Samsung Galaxy A55',
        'R58W12345ŻŹ',
        'CZC4412ĆŚ',
        'MPK-4410 Magazyn',
        'Ożarów',
        'ZAM/2026/ŁÓDŹ/',
        'SUMA / Summe: 12 816,39',
        'czytelny podpis',
    ] as $expected
) {
    T::contains($flat, squeeze($expected), 'the text is extractable: ' . $expected);
}
T::same(1, pdfPages($pdf), 'one page, as the wkhtmltopdf OT (6 lines)');
T::contains(pdfInfo($pdf, 'Page size'), '595.28 x 841.89 pts (A4)', 'A4 portrait');
T::same('OT - ZAM/2026/ŁÓDŹ/0042', pdfInfo($pdf, 'Title'), 'the PDF title names the OT');
$fonts = qaRun(['pdffonts', $pdf])['out'];
T::contains($fonts, 'DejaVuSans', 'DejaVu Sans is the font');
$not_embedded = [];
foreach (array_slice(explode("\n", trim($fonts)), 2) as $row) {
    // name type encoding emb sub uni object ID: "emb" is the fifth field from the end.
    $f = preg_split('/\s+/', trim($row)) ?: [];
    if (count($f) >= 7 && $f[count($f) - 5] !== 'yes') {
        $not_embedded[] = $f[0];
    }
}
T::same([], $not_embedded, 'every font is embedded');
T::same(0, pdfImageCount($pdf), 'no image (the OT has none)');
// The wkhtmltopdf OT printed its 22px title 14.75 pt high: the engine's zoom
// keeps that scale (at 100 % it would be about 19 pt).
$h = wordHeight($pdf, 'OT');
T::ok(abs($h - 14.75) < 0.5, 'the title is printed at the wkhtmltopdf scale', 'height ' . $h . ' pt');

// More lines than the template's 20 rows still fit the one page, as before.
$orders_25 = makeOrder('Komputronik S.A. (25)', array_map(
    static fn(int $i): array => [$lines[$i % 6][0], $lines[$i % 6][1], $lines[$i % 6][2] . '-' . $i, $lines[$i % 6][3]],
    range(0, 24),
));
$result_25 = (new PluginOrderOt())->processAction($orders_25, ['invoice_number' => ''] + $params);
$pdf_25 = documentOf(is_array($result_25) ? (int) $result_25['doc_id'] : 0)['path'];
T::same('%PDF-', (string) @file_get_contents($pdf_25, false, null, 0, 5), '25 lines: a PDF');
T::same(1, pdfPages($pdf_25), '25 lines: one page, as the wkhtmltopdf OT');
T::contains(pdfText($pdf_25), 'CN-5CG4123XYZ-24', '25 lines: the 25th line is printed');
T::same(false, is_array($result_25) ? $result_25['bill_id'] : null, '25 lines, no invoice number: no bill');

// Where the second page starts: the wkhtmltopdf OT of these lines took one
// page up to 26 lines and two from 27 on, and the row heights of the item
// tables (class ot-items) keep that.
foreach ([26 => 1, 27 => 2] as $count => $pages) {
    $orders_n = makeOrder('Komputronik S.A. (' . $count . ')', array_map(
        static fn(int $i): array => [$lines[$i % 6][0], $lines[$i % 6][1], $lines[$i % 6][2] . '-' . $i, $lines[$i % 6][3]],
        range(0, $count - 1),
    ));
    $result_n = (new PluginOrderOt())->processAction($orders_n, ['invoice_number' => ''] + $params);
    $pdf_n = documentOf(is_array($result_n) ? (int) $result_n['doc_id'] : 0)['path'];
    T::same($pages, pdfPages($pdf_n), $count . ' lines: ' . $pages . ' page(s), as the wkhtmltopdf OT');
}

// ═════════════════════════════════════════════════════════════════════════
T::group('3. mPDF fails: the OT is kept as an HTML document (the 2.14.2 defect)');

// Before 2.15.0 a PDF program that failed deleted the HTML file before the
// fallback returned it, and the order got no document at all. mPDF is made
// to fail here by a file where its temporary directory goes.
$mpdf_tmp = GLPI_TMP_DIR . '/order_mpdf' . (function_exists('posix_geteuid') ? '_' . posix_geteuid() : '');
$aside = $mpdf_tmp . '.qa-aside-' . getmypid();
$restore_tmp = qaRestoreLater($aside, $mpdf_tmp);
if (is_dir($mpdf_tmp)) {
    rename($mpdf_tmp, $aside);
}
file_put_contents($mpdf_tmp, 'not a directory');
$log_before = strlen(orderLog());
$orders_fail = makeOrder('Hurtownia Żółw – Łódź', array_slice($lines, 0, 3));
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$result_fail = (new PluginOrderOt())->processAction($orders_fail, $params);
@unlink($mpdf_tmp);
$restore_tmp();

$fail_doc_id = is_array($result_fail) ? (int) $result_fail['doc_id'] : 0;
T::ok($fail_doc_id > 0, 'the order still gets its OT document', var_export($result_fail, true));
['doc' => $fail_doc, 'path' => $fail_path] = documentOf($fail_doc_id);
T::same('text/html', $fail_doc->fields['mime'] ?? null, 'as HTML');
T::ok(str_ends_with((string) ($fail_doc->fields['filename'] ?? ''), '.html'), 'named .html', (string) ($fail_doc->fields['filename'] ?? ''));
$fail_html = (string) @file_get_contents($fail_path);
T::contains($fail_html, 'Hurtownia Żółw – Łódź', 'the stored file is the OT itself');
T::contains($fail_html, '</html>', 'complete');
T::same(
    1,
    countElementsInTable('glpi_documents_items', ['documents_id' => $fail_doc_id, 'itemtype' => PluginOrderOrder::class, 'items_id' => $orders_fail]),
    'linked to the order',
);
T::ok(is_array($result_fail) && (int) $result_fail['bill_id'] > 0, 'the bill is created all the same');
$warning = __s('The PDF could not be produced, so the OT document was saved as an HTML file. The reason is in the order.log file of GLPI.', 'order');
T::same([$warning], messages(WARNING), 'the user is told, in general terms');
T::same([], messages(ERROR), 'no error message (and no engine detail) on screen');
$log = substr(orderLog(), $log_before);
T::contains($log, 'PDF engine: cannot create the temporary directory', 'order.log says why');
T::contains($log, 'OT kept as HTML: the PDF engine failed', 'order.log says what was kept');
T::same($tmp_before, tmpOtFiles(), 'nothing is left in GLPI\'s temporary directory');
T::same('%PDF-', (string) @file_get_contents(
    (function (): string {
        $f = GLPI_TMP_DIR . '/order-qa-recovered.pdf';
        PluginOrderPdfengine::renderToFile('<html><body><p>ok</p></body></html>', $f);
        return $f;
    })(),
    false,
    null,
    0,
    5,
), 'with its directory back, mPDF renders again');
@unlink(GLPI_TMP_DIR . '/order-qa-recovered.pdf');

// lib/mpdf missing (a broken deployment): the same fallback, and the setup
// page says the engine cannot run.
$lib = $plugin_dir . '/lib/mpdf';
$lib_aside = $plugin_dir . '/lib/mpdf.qa-off-' . getmypid();
$restore_lib = qaRestoreLater($lib_aside, $lib);
$renamed = @rename($lib, $lib_aside);
T::ok($renamed, 'lib/mpdf can be moved aside for the check', 'is the plugin directory writable?');
T::ok(!PluginOrderPdfengine::isAvailable(), 'without lib/mpdf the engine reports itself unavailable');
$orders_nolib = makeOrder('Hurtownia bez silnika', array_slice($lines, 0, 2));
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$log_before = strlen(orderLog());
$result_nolib = (new PluginOrderOt())->processAction($orders_nolib, $params);
ob_start();
(new PluginOrderConfig())->showForm(1);
$form_nolib = (string) ob_get_clean();
$restore_lib();
T::ok(is_dir($lib) && PluginOrderPdfengine::isAvailable(), 'lib/mpdf is back');
['doc' => $nolib_doc] = documentOf(is_array($result_nolib) ? (int) $result_nolib['doc_id'] : 0);
T::same('text/html', $nolib_doc->fields['mime'] ?? null, 'the OT is kept as HTML');
T::same([$warning], messages(WARNING), 'and the user is told');
T::contains(substr(orderLog(), $log_before), 'PDF engine: lib/mpdf is missing or PHP lacks gd/mbstring', 'order.log says why');
T::contains(
    $form_nolib,
    __s("The bundled mPDF cannot run: the PHP extensions gd and mbstring or the plugin's lib/mpdf directory are missing. OT documents are saved as HTML files.", 'order'),
    'the setup page says the engine cannot run',
);

// ═════════════════════════════════════════════════════════════════════════
T::group('4. Nothing outside the document is fetched or read');

$canary = qaCanary();
T::ok($canary !== null, 'a local HTTP server for the checks starts');
if ($canary !== null) {
    $base = $canary['base'];
    // The canary works: a request does reach its log.
    $probe = @file_get_contents($base . '/probe.png');
    T::ok(is_string($probe) && str_starts_with($probe, "\x89PNG"), 'the server answers with an image');
    T::same("/probe.png\n", (string) file_get_contents($canary['log']), 'and logs the request');
    file_put_contents($canary['log'], '');

    // A PNG on this server's disk, outside any directory the engine may read.
    $secret_dir = sys_get_temp_dir() . '/order-qa-secret-' . getmypid();
    @mkdir($secret_dir, 0700, true);
    $secret = $secret_dir . '/secret.png';
    file_put_contents($secret, qaPng(30, 20));

    // a) Through the plugin: the texts a user types into the OT carry the
    //    payloads. The OT escapes them, so they are printed as text.
    $orders_xss = makeOrder(
        'Dostawca <img src="' . $base . '/supplier.png">',
        [['Computer', 'Ref <link rel="stylesheet" href="' . $base . '/ref.css">', 'SN<img src="' . $secret . '">', 10.0]],
    );
    $result_xss = (new PluginOrderOt())->processAction($orders_xss, [
        'cost_center'    => '<div style="background:url(' . $base . '/mpk.png)">x</div>',
        'invoice_number' => '<img src="file://' . $secret . '">',
        'num_order'      => '<img src="/etc/passwd"><div style="background-image:url(\'' . $base . '/num.png\')">N</div>',
    ] + $params);
    ['doc' => $xss_doc, 'path' => $xss_pdf] = documentOf(is_array($result_xss) ? (int) $result_xss['doc_id'] : 0);
    T::same('application/pdf', $xss_doc->fields['mime'] ?? null, 'an OT full of markup is still a PDF');
    T::same('', (string) file_get_contents($canary['log']), 'it made no request');
    T::same(0, pdfImageCount($xss_pdf), 'it embeds no image (neither remote nor local)');
    T::contains(squeeze(pdfText($xss_pdf)), squeeze('<img src="' . $base . '/supplier.png">'), 'the typed markup is printed as text');

    // b) The engine itself, with markup no OT field can produce (the OT
    //    escapes everything): the second line of defence.
    $svg = base64_encode('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="20" height="20">'
        . '<image xlink:href="' . $base . '/svg-image.png" width="20" height="20"/></svg>');
    $hostile = '<html><head>'
        . '<link rel="stylesheet" href="' . $base . '/link.css">'
        . '<style>@import url("' . $base . '/import.css"); .bg { background: url(' . $base . '/class-bg.png); }</style>'
        . '</head><body>'
        . '<p>zażółć gęślą jaźń</p>'
        . '<img src="' . $base . '/img.png">'
        . '<img src="//127.0.0.1:' . $canary['port'] . '/protocol-relative.png">'
        . '<div class="bg">class background</div>'
        . '<div style="background-image: url(\'' . $base . '/inline-bg.png\')">inline background</div>'
        . '<img src="data:image/svg+xml;base64,' . $svg . '">'
        . '<img src="' . $secret . '">'
        . '<img src="file://' . $secret . '">'
        . '<img src="/etc/passwd">'
        . '<img src="/etc/hostname">'
        . '</body></html>';
    $log_before = strlen(orderLog());
    $bytes = PluginOrderPdfengine::render($hostile, ['zoom' => PluginOrderPdfengine::ZOOM_WKHTMLTOPDF]);
    $hostile_pdf = GLPI_TMP_DIR . '/order-qa-hostile.pdf';
    file_put_contents($hostile_pdf, $bytes);
    T::same('%PDF-', substr($bytes, 0, 5), 'hostile markup still renders');
    T::same('', (string) file_get_contents($canary['log']), 'no request: <img>, //host, <link>, @import, CSS url(), SVG <image>');
    T::same(0, pdfImageCount($hostile_pdf), 'no image embedded: neither remote nor a local file (path, file://, /etc)');
    T::contains(pdfText($hostile_pdf), 'zażółć gęślą jaźń', 'the text around them is printed');
    $log = substr(orderLog(), $log_before);
    T::contains($log, 'local file refused', 'order.log names the refused local files');
    T::notContains($log, $secret_dir, 'by file name only, not by path');

    // Controls: the checks above can fail. A data: URI and a file in a
    // directory the caller allows are embedded.
    $png_uri = 'data:image/png;base64,' . base64_encode(qaPng(30, 20));
    $allowed = PluginOrderPdfengine::render('<html><body><img src="' . $png_uri . '"><img src="' . $secret . '"></body></html>', ['allowed_dirs' => [$secret_dir]]);
    file_put_contents($hostile_pdf, $allowed);
    T::same(2, pdfImageCount($hostile_pdf), 'control: a data: URI and a file of an allowed directory are embedded');
    T::same('', (string) file_get_contents($canary['log']), 'control: still no request');

    @unlink($hostile_pdf);
    @unlink($secret);
    @rmdir($secret_dir);
    proc_terminate($canary['proc']);
    proc_close($canary['proc']);
}

// ═════════════════════════════════════════════════════════════════════════
T::group('5. Setup page and translations');

ob_start();
(new PluginOrderConfig())->showForm(1);
$form = (string) ob_get_clean();
T::contains($form, sprintf(__s('mPDF %s, bundled with the plugin: ready', 'order'), '8.3.2'), 'the setup page shows the bundled engine and that it is ready');
T::notContains(strtolower($form), 'wkhtmltopdf', 'and no wkhtmltopdf setting');

Session::loadLanguage('pl_PL');
T::same('Silnik PDF', __('PDF engine', 'order'), 'pl_PL: the new strings are translated (.mo compiled)');
T::same(
    'Nie udało się utworzyć pliku PDF, więc dokument OT zapisano jako plik HTML. Przyczyna jest w pliku order.log GLPI.',
    __('The PDF could not be produced, so the OT document was saved as an HTML file. The reason is in the order.log file of GLPI.', 'order'),
    'pl_PL: the fallback message',
);
Session::loadLanguage('en_GB');

exit(T::summary());

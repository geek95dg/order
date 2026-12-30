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

use Mpdf\Config\FontVariables;
use Mpdf\Container\SimpleContainer;
use Mpdf\File\LocalContentLoaderInterface;
use Mpdf\Http\ClientInterface;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Mpdf\PageFormat;
use Mpdf\PsrHttpMessageShim\Response;
use Psr\Http\Message\RequestInterface;
use Safe\Exceptions\FilesystemException;
use Safe\Exceptions\InfoException;
use Safe\Exceptions\JsonException;
use Safe\Exceptions\PcreException;
use setasign\Fpdi\PdfParser\StreamReader;

use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\ini_get;
use function Safe\ini_set;
use function Safe\json_encode;
use function Safe\mkdir;
use function Safe\preg_match;
use function Safe\preg_replace;
use function Safe\preg_replace_callback;
use function Safe\realpath;
use function Safe\spl_autoload_register;

/**
 * PDF engine of the plugin: renders an HTML document to PDF with the mPDF
 * library the plugin carries in lib/mpdf/ (2.15.0).
 *
 * Why this engine, and why bundled:
 *  - wkhtmltopdf, the engine used until 2.14.2, is abandoned (archived in
 *    2023, no security fixes) and Ubuntu 26.04 no longer packages it.
 *    Chromium, the second choice, is only a snap there, which does not run
 *    reliably as the web server user. Both were external programs started
 *    with exec().
 *  - GLPI 11.0.4 ships TCPDF but no mPDF, and GLPI 12 moves TCPDF to a new
 *    major version, so the plugin brings its own pinned copy of mPDF
 *    (lib/mpdf/README.md says what is in it and how to rebuild it).
 *  - mPDF is plain PHP: no binary, no shell, the same output on every
 *    server, on GLPI 11 and GLPI 12 alike.
 *
 * Security (the documents carry text typed by GLPI users):
 *  - mPDF fetches every <img src>, <link href>, CSS url() and @import it
 *    meets, over HTTP(S) or from the local disk: a server-side request
 *    forgery and a local file read in the hands of whoever types the text.
 *    The engine hands mPDF an HTTP client that refuses every request and a
 *    local loader that reads nothing outside the directories the caller
 *    names (none by default). Images therefore have to be embedded as
 *    data: URIs; the OT document has none.
 *  - No stream wrapper (http://, file://, php://, phar://...) may be named
 *    in a path at all; mPDF checks that before it reaches the two services
 *    above, which are the second line.
 *  - Annotation file attachments (<annotation file="...">) stay disabled.
 *    The only PDF ever imported is the engine's own first pass of a zoomed
 *    render (shrinkPages()).
 *  - Nothing here runs a program or touches a shell.
 *
 * The library's autoloader is registered on first use only, after GLPI's
 * (so GLPI's psr/log and psr/http-message are the ones used), and only for
 * mPDF's own namespaces.
 */
class PluginOrderPdfengine
{
    /** Where lib/mpdf/ lives, relative to this file. */
    private const LIB_DIR = __DIR__ . '/../lib/mpdf';

    /**
     * Font families of the bundled DejaVu fonts (they cover Polish). A family
     * a template names that is not one of these (Segoe UI, Arial, Times New
     * Roman, Courier New...) is printed in the DejaVu font of its kind: see
     * fontKindLists().
     */
    private const FONT_DATA = [
        'dejavusans' => [
            'R'  => 'DejaVuSans.ttf',
            'B'  => 'DejaVuSans-Bold.ttf',
            'I'  => 'DejaVuSans-Oblique.ttf',
            'BI' => 'DejaVuSans-BoldOblique.ttf',
        ],
        'dejavuserif' => [
            'R'  => 'DejaVuSerif.ttf',
            'B'  => 'DejaVuSerif-Bold.ttf',
            'I'  => 'DejaVuSerif-Italic.ttf',
            'BI' => 'DejaVuSerif-BoldItalic.ttf',
        ],
        'dejavusansmono' => [
            'R'  => 'DejaVuSansMono.ttf',
            'B'  => 'DejaVuSansMono-Bold.ttf',
            'I'  => 'DejaVuSansMono-Oblique.ttf',
            'BI' => 'DejaVuSansMono-BoldOblique.ttf',
        ],
    ];

    /**
     * Families mPDF's own lists do not know, by kind (mPDF's names: lower
     * case, no spaces). Without them a "Segoe UI" or "Consolas" block would
     * fall back to the default font instead of its kind.
     */
    private const EXTRA_SANS = ['segoeui', 'opensans', 'roboto', 'helveticaneue', 'systemui'];

    private const EXTRA_MONO = ['consolas', 'menlo', 'monaco', 'couriernew'];

    /**
     * Zoom that reproduces the scale of the PDFs wkhtmltopdf produced. It
     * printed every page at about 77 % of the CSS sizes (an 11pt text came
     * out at about 8.5pt; measured on wkhtmltopdf 0.12.6 with the plugin's
     * own options), and the layouts were made for that: a protocol that
     * filled one page would take two at 100 %. Callers whose documents were
     * designed for wkhtmltopdf pass this as the zoom option.
     */
    public const ZOOM_WKHTMLTOPDF = 0.77;

    private static bool $autoloaderRegistered = false;

    /**
     * Whether the bundled library is present and usable on this PHP. Used by
     * the configuration page to show the engine's state.
     */
    public static function isAvailable(): bool
    {
        return is_file(self::LIB_DIR . '/mpdf/src/Mpdf.php')
            && extension_loaded('gd')
            && extension_loaded('mbstring');
    }

    /** Version of the bundled mPDF, for the configuration page and the logs. */
    public static function version(): string
    {
        try {
            $versions = @file_get_contents(self::LIB_DIR . '/VERSIONS');
        } catch (FilesystemException) {
            // An incomplete copy of the library has no version to show; the
            // configuration page still has to open.
            return '';
        }

        if (preg_match('/^mpdf\/mpdf (\S+)/m', $versions, $m)) {
            return $m[1];
        }

        return '';
    }

    /**
     * Render a full HTML document (<html><head><style>...</style></head>
     * <body>...) to PDF and write it to $pdfPath.
     *
     * @param array{
     *     format?: string,
     *     orientation?: 'P'|'L',
     *     margin_top?: float|int,
     *     margin_bottom?: float|int,
     *     margin_left?: float|int,
     *     margin_right?: float|int,
     *     font_size?: float|int,
     *     title?: string,
     *     zoom?: float,
     *     pack_tables?: bool,
     *     allowed_dirs?: string[],
     * } $options margins in millimetres (of the final page), font_size in
     *   points; zoom: see ZOOM_WKHTMLTOPDF (default 1 = sizes as written);
     *   allowed_dirs: absolute directories local images may be read from
     *   (default: none, images come as data: URIs)
     *
     * @throws RuntimeException when the library is missing or mPDF fails;
     *         the caller decides what to fall back to. The details are in the
     *         plugin log, never in the exception message.
     */
    public static function renderToFile(string $html, string $pdfPath, array $options = []): void
    {
        $bytes = self::render($html, $options);
        try {
            $written = @file_put_contents($pdfPath, $bytes);
        } catch (FilesystemException) {
            // Not a RuntimeException, which is all the callers fall back on:
            // reported below, like a file that was only partly written.
            $written = false;
        }

        if ($written !== strlen($bytes)) {
            self::log('ERROR', 'PDF engine: cannot write the PDF file', ['path' => $pdfPath]);
            throw new RuntimeException('PDF engine: cannot write the PDF file');
        }
    }

    /**
     * Render a full HTML document to PDF and return the PDF bytes.
     *
     * @param array $options see renderToFile()
     * @throws RuntimeException see renderToFile()
     */
    public static function render(string $html, array $options = []): string
    {
        if (!self::isAvailable()) {
            self::log('ERROR', 'PDF engine: lib/mpdf is missing or PHP lacks gd/mbstring');
            throw new RuntimeException('PDF engine unavailable');
        }

        self::registerAutoloader();

        // The PDF's title: the caller's, else the document's own <title>.
        // Set explicitly because the second pass of a zoomed render builds
        // a new document that never sees the HTML's <title>.
        if (empty($options['title'])) {
            try {
                if (preg_match('#<title\b[^>]*>(.*?)</title>#is', $html, $m)) {
                    $options['title'] = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                }
            } catch (PcreException) {
                // A <title> too long for PCRE's limits: the PDF gets none,
                // which is no reason to lose the document.
            }
        }

        $zoom = min(1.0, max(0.3, (float) ($options['zoom'] ?? 1.0)));
        try {
            $bytes = self::renderPages($html, $options, $zoom);
            if ($zoom < 1.0) {
                $bytes = self::shrinkPages($bytes, $options);
            }
        } catch (Throwable $throwable) {
            // mPDF's message may quote the document; it goes to the plugin
            // log only, the caller gets a generic exception.
            self::log('ERROR', 'PDF engine: mPDF failed', [
                'error' => $throwable->getMessage(),
                'class' => $throwable::class,
            ]);
            throw new RuntimeException('PDF engine: rendering failed', 0, $throwable);
        }

        if (!str_starts_with($bytes, '%PDF-')) {
            self::log('ERROR', 'PDF engine: mPDF returned no PDF');
            throw new RuntimeException('PDF engine: rendering failed');
        }

        return $bytes;
    }

    /**
     * First (or only) pass: the HTML laid out by mPDF. With a zoom below 1
     * the page and its margins are 1/zoom times larger, so the document
     * is laid out as on a wider sheet; shrinkPages() then scales each page
     * back onto the real page size.
     */
    private static function renderPages(string $html, array $options, float $zoom): string
    {
        $mpdf = new Mpdf(self::buildConfig($options, $zoom), self::buildContainer($options));
        self::setMetadata($mpdf, $options);

        // mPDF refuses a document longer than pcre.backtrack_limit (PHP's
        // default: 1 000 000 bytes) rather than let one of its regular
        // expressions give up half-way. A report of a few thousand table
        // rows is longer than that (assetsmovement: 1.7 MB for 5000
        // changes), so the limit is raised to twice the document's length
        // (headroom for mPDF's own expressions) for this call only, and
        // restored for the rest of the request.
        $previous = ini_get('pcre.backtrack_limit');
        $needed   = 2 * strlen($html);
        $raised   = false;
        if ((int) $previous < $needed) {
            try {
                ini_set('pcre.backtrack_limit', (string) $needed);
                $raised = true;
            } catch (InfoException) {
                // The server pins the limit (php_admin_value): mPDF still
                // renders every document that fits in it.
            }
        }

        try {
            $mpdf->WriteHTML(self::normalizeHtml($html));
        } finally {
            if ($raised) {
                // Not refused: the same setting was accepted a moment ago.
                ini_set('pcre.backtrack_limit', $previous);
            }
        }

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /**
     * Second pass of a zoomed render: each page of the first pass placed,
     * scaled, on a page of the real size. The pages are placed as vector
     * form objects (FPDI), so the text stays text: selectable, searchable,
     * sharp at any zoom. The input is the engine's own first pass, never a
     * PDF from outside.
     */
    private static function shrinkPages(string $bytes, array $options): string
    {
        $mpdf = new Mpdf(self::buildConfig($options, 1.0), self::buildContainer($options));
        self::setMetadata($mpdf, $options);
        $count = $mpdf->setSourceFile(StreamReader::createByString($bytes));
        for ($page = 1; $page <= $count; $page++) {
            $template = $mpdf->importPage($page);
            $mpdf->AddPage();
            $mpdf->useTemplate($template, 0, 0, $mpdf->w, $mpdf->h);
        }

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /**
     * Work around mPDF behaviours that would wreck a layout browsers (and
     * wkhtmltopdf) print fine.
     *
     *  - @page rules in a <style> block are dropped: the page size and the
     *    margins come from the caller's options, as they came from
     *    wkhtmltopdf's command line. mPDF would honour a document's
     *    `@page { size: A4; margin: ... }` and, on the enlarged page of a
     *    zoomed render, print an A4 sheet in the middle of it.
     *  - A table with an inline `width:auto` is laid out at zero width by
     *    mPDF (every character on its own line). auto is the CSS default
     *    anyway, so the declaration is dropped.
     *
     * A part PCRE gives up on (its limits, on a very long document) is left
     * as it is: an odd layout is better than no PDF.
     */
    public static function normalizeHtml(string $html): string
    {
        $html = self::replaceOrKeep(
            '#(<style\b[^>]*>)(.*?)(</style>)#is',
            static fn(array $m): string => $m[1]
                . self::replaceOrKeep('/@page\b[^{]*\{(?:[^{}]|\{[^{}]*\})*\}/i', static fn(): string => '', $m[2])
                . $m[3],
            $html,
        );

        return self::replaceOrKeep(
            '/<table\b[^>]*>/i',
            static fn(array $m): string => self::replaceOrKeep(
                '/(?<![-\w])width\s*:\s*auto\s*(;|(?=["\']))/i',
                static fn(): string => '',
                $m[0],
            ),
            $html,
        );
    }

    /**
     * preg_replace_callback() that answers the text unchanged when PCRE gives
     * up on it. Each replacement of normalizeHtml() fails on its own, so one
     * oversized style block does not undo the others.
     */
    private static function replaceOrKeep(string $pattern, callable $callback, string $text): string
    {
        try {
            return preg_replace_callback($pattern, $callback, $text);
        } catch (PcreException) {
            return $text;
        }
    }

    private static function setMetadata(Mpdf $mpdf, array $options): void
    {
        $mpdf->SetCreator('GLPI Order plugin');
        if (!empty($options['title'])) {
            $mpdf->SetTitle((string) $options['title']);
        }
    }

    /**
     * mPDF settings. Everything that would reach outside the document is
     * off; see the class comment. $zoom < 1 enlarges the page and the
     * margins by 1/zoom (first pass of a zoomed render).
     */
    private static function buildConfig(array $options, float $zoom): array
    {
        $orientation = (($options['orientation'] ?? 'P') === 'L') ? 'L' : 'P';
        // Portrait width x height in mm; mPDF turns it for 'L'.
        $points = PageFormat::getSizeFromName((string) ($options['format'] ?? 'A4'));
        $mm     = 25.4 / 72;

        return [
            'mode'              => 'utf-8',
            'format'            => [$points[0] * $mm / $zoom, $points[1] * $mm / $zoom],
            'orientation'       => $orientation,
            'margin_top'        => (float) ($options['margin_top'] ?? 15) / $zoom,
            'margin_bottom'     => (float) ($options['margin_bottom'] ?? 20) / $zoom,
            'margin_left'       => (float) ($options['margin_left'] ?? 20) / $zoom,
            'margin_right'      => (float) ($options['margin_right'] ?? 20) / $zoom,
            'margin_header'     => 0,
            'margin_footer'     => 0,
            'default_font'      => 'dejavusans',
            'default_font_size' => (float) ($options['font_size'] ?? 11),
            'fontDir'           => [self::LIB_DIR . '/mpdf/ttfonts'],
            'fontdata'          => self::FONT_DATA,
            'backupSubsFont'    => ['dejavusans'],
            'useSubstitutions'  => false,
            'autoScriptToLang'  => false,
            'autoLangToFont'    => false,
            'tempDir'           => self::tempDir(),
            // Large tables (reports) take far less memory packed.
            'packTableData'     => !empty($options['pack_tables']),
            // No stream wrapper may be named in a path (file paths without a
            // scheme still go through the local loader below).
            'whitelistStreamWrappers' => [],
            'allowAnnotationFiles'    => false,
            'showImageErrors'         => false,
            'debug'                   => false,
        ] + self::fontKindLists();
    }

    /**
     * mPDF prints a family it does not have in the first available font of
     * the list the family belongs to (sans / serif / monospace). Its default
     * lists already name Arial, Tahoma, Verdana, Times, Georgia, Courier and
     * the like; the bundled font of each kind goes first so that it is the
     * one picked.
     *
     * @return array{sans_fonts: string[], serif_fonts: string[], mono_fonts: string[]}
     */
    private static function fontKindLists(): array
    {
        $defaults = (new FontVariables())->getDefaults();
        $merge = static fn(string $first, array ...$lists): array
            => array_values(array_unique(array_merge([$first], ...$lists)));

        return [
            'sans_fonts'  => $merge('dejavusans', self::EXTRA_SANS, $defaults['sans_fonts']),
            'serif_fonts' => $merge('dejavuserif', $defaults['serif_fonts']),
            'mono_fonts'  => $merge('dejavusansmono', self::EXTRA_MONO, $defaults['mono_fonts']),
        ];
    }

    /**
     * Services handed to mPDF in place of its own HTTP client and local file
     * loader: no request ever leaves the server, and only files under the
     * allowed directories are read.
     */
    private static function buildContainer(array $options): SimpleContainer
    {
        $allowed = [];
        foreach ((array) ($options['allowed_dirs'] ?? []) as $dir) {
            try {
                $real = realpath((string) $dir);
            } catch (FilesystemException) {
                // A directory that does not exist allows nothing.
                continue;
            }

            if (is_dir($real)) {
                $allowed[] = rtrim($real, '/') . '/';
            }
        }

        $httpClient = new class implements ClientInterface {
            public function sendRequest(RequestInterface $request)
            {
                // Host only: a URL's query string may carry anything.
                PluginOrderPdfengine::log('WARNING', 'PDF engine: remote resource refused', [
                    'host' => $request->getUri()->getHost(),
                ]);
                return new Response(403);
            }
        };

        // mPDF's own data directory: on a refused or broken image mPDF asks
        // for its "no image" placeholder there. It is refused like the rest
        // (a missing image prints nothing, as in a browser), only not logged.
        $ownData = self::LIB_DIR . '/mpdf/data/';
        try {
            $ownData = realpath($ownData) . '/';
        } catch (FilesystemException) {
            // An incomplete copy of the library: mPDF will not start either,
            // and its message, which names the missing file, is the one the
            // log should have.
        }

        $localLoader = new class ($allowed, $ownData) implements LocalContentLoaderInterface {
            /** @param string[] $allowed real paths ending with "/" */
            public function __construct(private readonly array $allowed, private readonly string $ownData) {}

            public function load($path)
            {
                try {
                    $real = realpath(preg_replace('#^file://#i', '', (string) $path));
                } catch (FilesystemException|PcreException) {
                    // No such file: refused below like any other, so that a
                    // broken path costs the image, not the document.
                    $real = false;
                }

                if ($real !== false && is_file($real)) {
                    foreach ($this->allowed as $dir) {
                        if (str_starts_with($real, $dir)) {
                            try {
                                return file_get_contents($real);
                            } catch (FilesystemException) {
                                // Allowed but not readable: a missing image.
                                return null;
                            }
                        }
                    }
                }

                if ($real === false || !str_starts_with($real, $this->ownData)) {
                    PluginOrderPdfengine::log('WARNING', 'PDF engine: local file refused', [
                        'file' => basename((string) $path),
                    ]);
                }

                return null;
            }
        };

        return new SimpleContainer([
            'httpClient'         => $httpClient,
            'localContentLoader' => $localLoader,
        ]);
    }

    /**
     * One line in GLPI's log directory, order.log: the plugin has no logger
     * of its own, and these details (mPDF's message, a refused host or file)
     * are for the administrator, never for the user's screen. Public only
     * because the HTTP client and the file loader of buildContainer() are
     * anonymous classes, which cannot reach a private method.
     *
     * @internal
     */
    public static function log(string $level, string $message, array $context = []): void
    {
        $line = sprintf('[%s] %s', $level, $message);
        if ($context !== []) {
            try {
                $line .= ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            } catch (JsonException) {
                // The message alone is still worth its line; logging must
                // never get in the way of the caller's fallback.
            }
        }

        Toolbox::logInFile('order', $line . "\n");
    }

    /**
     * mPDF's scratch directory (font cache, image conversions) under GLPI's
     * temporary directory. Per system user, because a cron run as another
     * user than the web server would otherwise leave files the web server
     * cannot overwrite.
     */
    private static function tempDir(): string
    {
        $base = defined('GLPI_TMP_DIR') ? GLPI_TMP_DIR : sys_get_temp_dir();
        $dir  = $base . '/order_mpdf'
            . (function_exists('posix_geteuid') ? '_' . posix_geteuid() : '');
        if (!is_dir($dir)) {
            try {
                @mkdir($dir, 0770, true);
            } catch (FilesystemException) {
                // Another request may have created it a moment ago: what
                // counts is whether it is there now.
            }
        }

        if (!is_dir($dir)) {
            self::log('ERROR', 'PDF engine: cannot create the temporary directory', ['dir' => $dir]);
            throw new RuntimeException('PDF engine: no temporary directory');
        }

        return $dir;
    }

    /**
     * PSR-4 loader for the bundled library, appended after GLPI's own
     * autoloader. When another plugin of the family has already loaded its
     * copy of mPDF in this request, that copy is used: all of them carry the
     * same pinned version (lib/mpdf/README.md).
     */
    private static function registerAutoloader(): void
    {
        if (self::$autoloaderRegistered) {
            return;
        }

        self::$autoloaderRegistered = true;

        $lib = self::LIB_DIR;
        // Longest prefix first: the shims live under Mpdf\ too.
        $prefixes = [
            'Mpdf\\PsrLogAwareTrait\\'   => $lib . '/psr-log-aware-trait/src/',
            'Mpdf\\PsrHttpMessageShim\\' => $lib . '/psr-http-message-shim/src/',
            'Mpdf\\'                     => $lib . '/mpdf/src/',
            'setasign\\Fpdi\\'           => $lib . '/fpdi/src/',
            'DeepCopy\\'                 => $lib . '/deep-copy/src/DeepCopy/',
        ];

        spl_autoload_register(static function (string $class) use ($prefixes): void {
            foreach ($prefixes as $prefix => $dir) {
                if (str_starts_with($class, $prefix)) {
                    $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                    if (is_file($file)) {
                        require_once $file;
                    }

                    return;
                }
            }
        });
    }
}

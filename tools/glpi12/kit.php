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
 * Checks behind tools/glpi12/upgrade-path.sh. One sub-command per check:
 *
 *   snapshot <glpi> <out.json> "<keys>" "<table prefixes>"   dump the plugins' data
 *   compare  <before.json> <after.json> [same]               nothing lost / nothing changed
 *   active   <glpi> "<keys>"                                 the plugins are active
 *   classes  <glpi> <key>                                    load every class of the plugin
 *   crawl    <glpi> <key> <base url>                         open every page as super-admin
 *   log      <glpi> "<keys>"                                 GLPI's error log names no plugin file
 *   gone     <glpi> <table prefix>                           an uninstall left no table
 *
 * snapshot, active, log and gone read the database or the log directly and
 * do not boot GLPI, so they work the same on GLPI 11 and 12.
 */

[$cmd, $args] = [$argv[1] ?? '', array_slice($argv, 2)];

/** Opens GLPI's own database with the credentials of its config_db.php. */
function db(string $glpi): mysqli
{
    $src = file_get_contents($glpi . '/config/config_db.php');
    $get = static function (string $name) use ($src): string {
        return preg_match('/\$' . $name . '\s*=\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $src, $m) ? stripslashes($m[1]) : '';
    };
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli($get('dbhost'), $get('dbuser'), rawurldecode($get('dbpassword')), $get('dbdefault'));
    $db->set_charset('utf8mb4');
    $db->query("SET time_zone = '+00:00'");
    return $db;
}

/** @return list<string> the plugin's tables */
function tables(mysqli $db, string $prefix): array
{
    $like = addcslashes($db->real_escape_string($prefix), '_%');
    return array_column($db->query("SHOW TABLES LIKE '{$like}%'")->fetch_all(), 0);
}

function fail(array $problems, string $ok): never
{
    if ($problems === []) {
        echo "  {$ok}\n";
        exit(0);
    }
    foreach (array_slice($problems, 0, 60) as $p) {
        echo "  - {$p}\n";
    }
    if (count($problems) > 60) {
        echo '  … and ' . (count($problems) - 60) . " more\n";
    }
    exit(1);
}

switch ($cmd) {
    case 'snapshot':
        [$glpi, $out, $keys, $prefixes] = $args;
        $db   = db($glpi);
        $data = ['tables' => [], 'core' => []];
        foreach (preg_split('/\s+/', trim($prefixes)) as $prefix) {
            foreach (tables($db, $prefix) as $table) {
                $cols = array_column($db->query("SHOW COLUMNS FROM `{$table}`")->fetch_all(MYSQLI_ASSOC), 'Field');
                $rows = [];
                foreach ($db->query("SELECT * FROM `{$table}`") as $n => $row) {
                    $id = $row['id'] ?? $n;
                    // Long or binary values are kept as a hash: the file stays small and valid JSON.
                    $rows[$id] = array_map(
                        static fn($v) => $v !== null && (strlen((string) $v) > 200 || !mb_check_encoding((string) $v, 'UTF-8'))
                            ? 'sha1:' . sha1((string) $v) : ($v === null ? null : (string) $v),
                        $row,
                    );
                }
                $data['tables'][$table] = ['columns' => $cols, 'rows' => $rows];
            }
        }
        // What the plugin owns in core tables. Keyed by content, never by id.
        foreach (preg_split('/\s+/', trim($keys)) as $key) {
            $k    = $db->real_escape_string($key);
            $like = [];
            // Four backslashes = one: LIKE and the SQL string each halve them.
            foreach (['Plugin' . ucfirst($k) . '%', 'GlpiPlugin' . str_repeat('\\', 4) . ucfirst($k) . str_repeat('\\', 4) . '%'] as $l) {
                $like[] = "itemtype LIKE '{$l}'";
            }
            $own  = '(' . implode(' OR ', $like) . ')';
            $list = [
                'automatic action'   => "SELECT CONCAT(itemtype, ' / ', name) FROM glpi_crontasks WHERE {$own}",
                'automatic action setting' => "SELECT CONCAT(itemtype, ' / ', name, ' frequency=', frequency, ' state=', state, ' mode=', mode, ' param=', COALESCE(param, '')) FROM glpi_crontasks WHERE {$own}",
                'notification'       => "SELECT CONCAT(itemtype, ' / ', event, ' / ', name, ' active=', is_active) FROM glpi_notifications WHERE {$own}",
                'notification template' => "SELECT CONCAT(itemtype, ' / ', name) FROM glpi_notificationtemplates WHERE {$own}",
                'notification text'  => "SELECT CONCAT(t.itemtype, ' / ', t.name, ' [', tr.language, '] ', SHA1(CONCAT_WS('|', tr.subject, tr.content_text, tr.content_html))) FROM glpi_notificationtemplatetranslations tr JOIN glpi_notificationtemplates t ON t.id = tr.notificationtemplates_id WHERE " . str_replace('itemtype', 't.itemtype', $own),
                'display preference' => "SELECT CONCAT(itemtype, ' / ', num, ' / user ', users_id) FROM glpi_displaypreferences WHERE {$own}",
                'profile right'      => "SELECT CONCAT(p.name, ' / ', r.name, ' = ', r.rights) FROM glpi_profilerights r JOIN glpi_profiles p ON p.id = r.profiles_id WHERE r.name LIKE 'plugin\\_{$k}%'",
                'config value'       => "SELECT CONCAT(context, ' / ', name, ' = ', SHA1(COALESCE(value, ''))) FROM glpi_configs WHERE context LIKE 'plugin:{$k}%' OR context = '{$k}' OR context LIKE 'plugin\\_{$k}%'",
                'document link'      => "SELECT CONCAT(itemtype, ' #', items_id, ' doc ', documents_id) FROM glpi_documents_items WHERE {$own}",
                'history line'       => "SELECT CONCAT(itemtype, ' #', items_id, ' log ', id) FROM glpi_logs WHERE {$own}",
            ];
            foreach ($list as $what => $sql) {
                $data['core'][$what] = array_merge($data['core'][$what] ?? [], array_map('strval', array_column($db->query($sql)->fetch_all(), 0)));
            }
        }
        file_put_contents($out, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $n = array_sum(array_map(static fn($t) => count($t['rows']), $data['tables']));
        $empty = array_keys(array_filter($data['tables'], static fn($t) => $t['rows'] === []));
        echo '  ' . count($data['tables']) . " tables, {$n} rows" . ($empty !== [] ? '; EMPTY: ' . implode(', ', $empty) : '') . "\n";
        exit(0);

    case 'compare':
        // EXPECT_CHANGED: "table.column table.* core:notification…" that the plugin update changes on purpose.
        $before  = json_decode(file_get_contents($args[0]), true);
        $after   = json_decode(file_get_contents($args[1]), true);
        $same    = ($args[2] ?? '') === 'same';
        $allowed = array_filter(preg_split('/\s+/', (string) getenv('EXPECT_CHANGED')));
        $ok      = static function (string $table, string $column) use ($allowed): bool {
            return in_array("{$table}.{$column}", $allowed, true) || in_array("{$table}.*", $allowed, true);
        };
        $bad = [];
        $n   = 0;
        foreach ($before['tables'] as $table => $old) {
            $new = $after['tables'][$table] ?? null;
            if ($new === null) {
                $ok($table, '*') || $bad[] = "table {$table} is gone";
                continue;
            }
            foreach (array_diff($old['columns'], $new['columns']) as $c) {
                $ok($table, $c) || $bad[] = "{$table}.{$c}: column is gone";
            }
            foreach ($old['rows'] as $id => $row) {
                $n++;
                if (!isset($new['rows'][$id])) {
                    $ok($table, '*') || $bad[] = "{$table} #{$id}: row is gone";
                    continue;
                }
                foreach ($row as $c => $v) {
                    if (array_key_exists($c, $new['rows'][$id]) && $new['rows'][$id][$c] !== $v && !$ok($table, $c)) {
                        $bad[] = "{$table} #{$id}.{$c}: " . var_export($v, true) . ' became ' . var_export($new['rows'][$id][$c], true);
                    }
                }
            }
            if ($same && count($new['rows']) !== count($old['rows']) && !$ok($table, '*')) {
                $bad[] = "{$table}: " . count($old['rows']) . ' rows became ' . count($new['rows']);
            }
        }
        foreach ($before['core'] as $what => $old) {
            if (in_array('core:' . strtr($what, ' ', '-'), $allowed, true)) {
                continue;
            }
            $count = array_count_values($after['core'][$what] ?? []);
            foreach (array_count_values($old) as $line => $times) {
                $n++;
                ($count[$line] ?? 0) >= $times || $bad[] = "{$what} lost or changed: {$line}";
                // A duplicated automatic action / notification is as wrong as a lost one.
                if ($what !== 'history line' && ($count[$line] ?? 0) > $times) {
                    $bad[] = "{$what} duplicated: {$line}";
                }
            }
            if ($same && $what !== 'history line') {
                foreach (array_diff(array_keys($count), $old) as $line) {
                    $bad[] = "{$what} appeared: {$line}";
                }
            }
        }
        fail($bad, "{$n} rows and settings compared, none lost");

        // no break
    case 'active':
        $db  = db($args[0]);
        $bad = [];
        foreach (preg_split('/\s+/', trim($args[1])) as $key) {
            $row = $db->query("SELECT state, version FROM glpi_plugins WHERE directory = '" . $db->real_escape_string($key) . "'")->fetch_assoc();
            (int) ($row['state'] ?? 0) === 1 ? print("  {$key} {$row['version']} is active\n") : $bad[] = "{$key}: state " . ($row['state'] ?? 'unknown') . ' instead of 1 (active)';
        }
        $mode = $db->query("SELECT value FROM glpi_configs WHERE context = 'core' AND name = 'plugins_execution_mode'")->fetch_row()[0] ?? 'on';
        $mode === 'on' || $bad[] = "plugin execution mode is {$mode}";
        fail($bad, 'execution mode on');

        // no break
    case 'classes':
        // PHP refuses a class whose property type or method signature differs
        // from the core's only when the class is loaded, and a fatal error
        // cannot be caught: each file gets its own process.
        [$glpi, $key] = $args;
        $dir = $glpi . '/plugins/' . $key;
        if (isset($args[2])) {
            chdir($glpi);
            require_once $glpi . '/vendor/autoload.php';
            $GLOBALS['kernel'] = new \Glpi\Kernel\Kernel();
            $GLOBALS['kernel']->boot();
            foreach (array_slice($args, 2) as $class) {
                if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
                    echo "cannot be autoloaded: {$class}\n";
                }
            }
            echo "KIT-DONE\n";
            exit(0);
        }
        $classes = [];
        $files   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $rel = substr($file->getPathname(), strlen($dir) + 1);
            if ($file->getExtension() !== 'php' || !preg_match('#^(src|inc)/#', $rel)) {
                continue;
            }
            $src = file_get_contents($file->getPathname());
            $ns  = preg_match('/^\s*namespace\s+([\w\\\\]+)\s*;/m', $src, $m) ? $m[1] . '\\' : '';
            if (preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)/mi', $src, $m)) {
                $classes[$ns . $m[1]] = $rel;
            }
        }
        $bad = [];
        $run = static function (array $names) use ($glpi, $key): array {
            $cmd = array_merge([PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', __FILE__, 'classes', $glpi, $key], $names);
            $out = shell_exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1') ?? '';
            return [str_contains($out, 'KIT-DONE'), trim(str_replace('KIT-DONE', '', $out))];
        };
        // All at once first; one by one only to name the culprits.
        [$done, $out] = $run(array_keys($classes));
        if (!$done || $out !== '') {
            foreach ($classes as $class => $rel) {
                [$done, $out] = $run([$class]);
                if (!$done || $out !== '') {
                    $bad[] = "{$rel}: " . mb_strimwidth(preg_replace('/\s+/', ' ', $out), 0, 400, '…');
                }
            }
        }
        fail($bad, count($classes) . ' classes load');

        // no break
    case 'crawl':
        [$glpi, $key, $base] = $args;
        $jar = tempnam(sys_get_temp_dir(), 'kit');
        $get = static function (string $path, ?array $post = null) use ($base, $jar): array {
            $c = curl_init($base . $path);
            curl_setopt_array($c, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
                CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => ['Sec-Fetch-Site: same-origin'],
            ] + ($post !== null ? [CURLOPT_POSTFIELDS => http_build_query($post)] : []));
            $body = (string) curl_exec($c);
            $res  = [curl_getinfo($c, CURLINFO_RESPONSE_CODE), $body, (string) curl_getinfo($c, CURLINFO_REDIRECT_URL)];
            curl_close($c);
            return $res;
        };
        $get('/index.php');
        [$code, , $to] = $get('/front/login.php', ['login_name' => 'glpi', 'login_password' => 'glpi', 'submit' => '1']);
        if ($code !== 302 || str_contains($to, 'error')) {
            fail(["login answered {$code} {$to}"], '');
        }
        // GLPI asks for the password again before some administration pages (GLPI 12).
        $pages = preg_split('/\s+/', trim((string) getenv('PAGES')), -1, PREG_SPLIT_NO_EMPTY);
        $skip  = preg_split('/\s+/', trim((string) getenv('SKIP_PAGES')), -1, PREG_SPLIT_NO_EMPTY);
        $known = array_map(static fn($p) => preg_split('/\?|=>/', $p)[0], $pages);
        foreach (glob($glpi . '/plugins/' . $key . '/front/*.php') as $f) {
            $p = '/front/' . basename($f);
            if (!in_array($p, $known, true) && !in_array($p, $skip, true)) {
                $pages[] = $p;
            }
        }
        $bad    = [];
        $assets = []; // the plugin's own css / js named by the pages
        foreach ($pages as $page) {
            $want = null;
            if (preg_match('/^(.*)=>(\d{3})$/', $page, $m)) { // "/front/x.php=>404": the expected status
                [, $page, $want] = $m;
            }
            $path = str_starts_with($page, '//') ? substr($page, 1) : "/plugins/{$key}{$page}"; // "//front/…" = a core page
            [$code, $body, $to] = $get($path);
            // A form handler may refuse a bare GET (4xx); a page may not, and nothing may crash.
            $limit   = str_contains($page, '.form.php') ? 500 : 400;
            $problem = $want !== null ? ($code !== (int) $want ? "expected {$want}" : '') : ($code >= $limit || $code === 0 ? 'error status' : '');
            if ($problem === '' && preg_match('/(Fatal error|Uncaught |An unexpected error occurred|<b>Warning<\/b>|<b>Notice<\/b>|<b>Deprecated<\/b>)/', $body, $m)) {
                $problem = "page shows \"{$m[1]}\"";
            }
            printf("  %3d %s%s%s\n", $code, $path, $to !== '' ? ' -> ' . str_replace($base, '', $to) : '', $problem !== '' ? "   <-- {$problem}" : '');
            $problem === '' || $bad[] = "{$path}: {$code}, {$problem}";
            preg_match_all('#(?:src|href)="[^"]*?(/plugins/' . preg_quote($key, '#') . '/[^"]+?\.(?:css|js|mjs|scss)(?:\?[^"]*)?)"#', $body, $m);
            $assets += array_flip($m[1]);
        }
        // An asset GLPI cannot serve leaves the page dead although it answers 200.
        foreach (array_keys($assets) as $url) {
            [$code] = $get(html_entity_decode($url));
            $code === 200 || $bad[] = "{$url}: {$code}";
            !str_contains($url, "/plugins/{$key}/public/") || $bad[] = "{$url}: /public in a plugin URL is deprecated";
        }
        unlink($jar);
        fail($bad, count($pages) . ' pages opened, ' . count($assets) . ' css/js files of the plugin loaded');

        // no break
    case 'log':
        [$glpi, $keys] = $args;
        $bad = [];
        foreach (glob($glpi . '/files/_log/*.log') as $file) {
            // Not access-errors.log: it holds every refused request, and refusals are what verify.php asks for.
            if (!in_array(basename($file), ['php-errors.log', 'sql-errors.log'], true)) {
                continue;
            }
            // One entry = a dated line and the indented lines (message, backtrace) below it.
            foreach (preg_split('/^(?=\[\d{4}-\d\d-\d\d)/m', file_get_contents($file), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
                foreach (preg_split('/\s+/', trim($keys)) as $key) {
                    if (str_contains($entry, "/plugins/{$key}/") || str_contains($entry, "plugin_{$key}_") || str_contains($entry, "./plugins/{$key}")) {
                        $where = preg_match('#plugins/' . preg_quote($key, '#') . '/[^\s(]+[( ]?(?:line )?\d*#', $entry, $m) ? $m[0] : '';
                        $line  = mb_strimwidth(preg_replace('/^\[[^\]]+\]\s*/', '', strtok($entry, "\n")), 0, 300, '…');
                        $bad[$line . $where] = basename($file) . ": {$line} [{$where}]";
                        break;
                    }
                }
            }
        }
        fail(array_values($bad), 'clean');

        // no break
    case 'gone':
        fail(tables(db($args[0]), $args[1]), 'no table left');
}
fwrite(STDERR, "Unknown command '{$cmd}'. See the header of this file.\n");
exit(2);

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
 * Proves that the GLPI 12 line of the order plugin reads the data
 * order.seed.php left in a GLPI 11 database, and does with it what the
 * GLPI 11 line does.
 *
 *   GLPI_APP=/path/to/glpi php tools/glpi12/order.verify.php
 *
 * The same file passes on GLPI 11.0.4 with the GLPI 11 line of the plugin:
 * that run is the baseline, what is checked here is the behaviour of `main`.
 * The few checks that only one of the two can meet ask for $glpi12.
 *
 * It creates, changes and deletes a lot, then puts everything back the way it
 * found it: the gate compares the plugin's data before and after a second
 * plugin update. Other plugins may be installed next to this one.
 * PORT = port of the PHP web server it starts (default: any).
 */

$app = getenv('GLPI_APP') ?: '';
if ($app === '' || !is_file($app . '/vendor/autoload.php')) {
    fwrite(STDERR, "Set GLPI_APP=/path/to/glpi (with the seeded data of order.seed.php).\n");
    exit(2);
}
chdir($app);
require_once $app . '/vendor/autoload.php';
$kernel = new \Glpi\Kernel\Kernel();
$kernel->boot();
$GLOBALS['kernel'] = $kernel;

/** @var DBmysql $DB */
global $DB, $CFG_GLPI, $ORDER_TYPES;

$glpi12   = version_compare(GLPI_VERSION, '12.0.0-dev', '>=');
$passed   = 0;
$failures = [];
function ok(bool $cond, string $what, mixed $detail = null): void
{
    global $passed, $failures;
    if ($cond) {
        $passed++;
        return;
    }
    $failures[] = $what . ($detail !== null ? ' -- ' . mb_strimwidth(is_string($detail) ? $detail : (string) json_encode($detail), 0, 500, '…') : '');
    echo '  FAIL ' . end($failures) . "\n";
}
function same(mixed $expected, mixed $actual, string $what): void
{
    ok($expected === $actual, $what, ['expected' => $expected, 'actual' => $actual]);
}
function section(string $name): void
{
    echo "  # {$name}\n";
}
/** Runs one check whose failure must not hide the next ones. */
function step(string $what, callable $do): mixed
{
    $level = ob_get_level();
    try {
        return $do();
    } catch (Throwable $e) {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        ok(false, $what, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
        return null;
    }
}
function html(callable $do): string
{
    ob_start();
    try {
        $do();
    } finally {
        $out = (string) ob_get_clean();
    }
    return $out;
}
function row(string $class, array $crit): CommonDBTM
{
    $item = new $class();
    ok((bool) $item->getFromDBByCrit($crit), "{$class} " . json_encode($crit) . ' found');
    return $item;
}
function mk(string $class, array $input): int
{
    $id = (int) (new $class())->add($input);
    ok($id > 0, "{$class} created", $input);
    return $id;
}
/** @return list<array> the lines of an order */
function lines(int $orders_id, array $more = []): array
{
    global $DB;
    return array_values(iterator_to_array($DB->request(['FROM' => 'glpi_plugin_order_orders_items', 'WHERE' => ['plugin_order_orders_id' => $orders_id] + $more, 'ORDER' => 'id'])));
}
function messages(): string
{
    $text = json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    return $text;
}
function massiveAction(string $itemtype, array $ids, string $processor, string $action, array $input = []): array
{
    $items = [$itemtype => array_combine($ids, $ids)];
    $ma    = new MassiveAction(['items' => $items, 'initial_items' => $items, 'action' => $action, 'action_name' => $action, 'processor' => $processor] + $input, [], 'process');
    return $ma->process();
}
function massiveForm(string $itemtype, array $ids, string $processor, string $action, array $input = []): string
{
    $items = [$itemtype => array_combine($ids, $ids)];
    $ma    = new MassiveAction(['items' => $items, 'initial_items' => $items, 'action' => $action, 'action_name' => $action, 'processor' => $processor] + $input, [], 'specialize');
    return html(static fn() => $ma->showSubForm());
}

if (!(new Auth())->login('glpi', 'glpi', true)) {
    fwrite(STDERR, "Cannot log in as glpi/glpi.\n");
    exit(2);
}
Session::changeActiveEntities(0, true);
$me = (int) Session::getLoginUserID();
plugin_init_order(); // ran before the login; a page request runs it with the session

// ── safety net: everything back as it was, whatever happens ──────────────
$log_size = [];
foreach (['php-errors.log', 'sql-errors.log'] as $name) {
    $log_size[$name] = is_file(GLPI_LOG_DIR . "/{$name}") ? filesize(GLPI_LOG_DIR . "/{$name}") : 0;
}
$last = static fn(string $table): int => (int) ($DB->request(['SELECT' => ['MAX' => 'id AS id'], 'FROM' => $table])->current()['id'] ?? 0);
// Core objects the checks create; purged by GLPI, so that other plugins notice.
$definition = new \Glpi\Asset\AssetDefinition();
ok($definition->getFromDBByCrit(['system_name' => 'QaTablet']), 'custom asset definition');
$tablet     = $definition->getAssetClassName();
$core_items = [];
foreach ([Computer::class, Monitor::class, $tablet, Ticket::class, Document::class, DocumentCategory::class, User::class] as $class) {
    $core_items[$class] = $last($class::getTable());
}
$core_rows = [];
foreach (['glpi_alerts', 'glpi_queuednotifications'] as $table) {
    $core_rows[$table] = $last($table);
}
$tables = array_column(iterator_to_array($DB->listTables('glpi\_plugin\_order\_%')), 'TABLE_NAME');
$tables = array_merge($tables, ['glpi_crontasks', 'glpi_displaypreferences', 'glpi_documents_items', 'glpi_logs']);
$save   = static function () use ($DB, $tables): void {
    foreach ($tables as $table) {
        $DB->doQuery("DROP TABLE IF EXISTS `qa_{$table}`");
        $DB->doQuery("CREATE TABLE `qa_{$table}` AS SELECT * FROM `{$table}`");
    }
};
$save();
$ot_files = glob(GLPI_DOC_DIR . '/_plugins/order/ot/*');
$server   = null;
$restore  = static function () use ($DB, $tables, $core_items, $core_rows, $ot_files, &$server): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
        $server = null;
    }
    foreach ($core_items as $class => $id) {
        foreach (array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => $class::getTable(), 'WHERE' => ['id' => ['>', $id]]])), 'id') as $new) {
            (new $class())->delete(['id' => $new], true);
        }
    }
    // GLPI keeps the file of a purged document that has no checksum.
    array_map('unlink', array_diff(glob(GLPI_DOC_DIR . '/_plugins/order/ot/*'), $ot_files));
    foreach ($core_rows as $table => $id) {
        $DB->delete($table, ['id' => ['>', $id], 'itemtype' => ['LIKE', 'PluginOrder%']]);
    }
    $DB->doQuery("SET SESSION sql_mode = CONCAT(@@sql_mode, ',NO_AUTO_VALUE_ON_ZERO')");
    foreach ($tables as $table) {
        if ($DB->tableExists("qa_{$table}", false)) {
            $DB->doQuery("DELETE FROM `{$table}`");
            $DB->doQuery("INSERT INTO `{$table}` SELECT * FROM `qa_{$table}`");
            $DB->doQuery("DROP TABLE `qa_{$table}`");
        }
    }
};
register_shutdown_function($restore);

// ═════════════════════════════════════════════════════════════════════════
section('data of GLPI 11');
// ═════════════════════════════════════════════════════════════════════════
$order = static fn(string $num): PluginOrderOrder => row(PluginOrderOrder::class, ['num_order' => $num]);
[$draft, $wait, $part, $stock, $paid, $late, $cancel, $trash, $branch] = array_map($order, ['PO-1001', 'PO-1002', 'PO-1003', 'PO-1004', 'PO-1005', 'PO-1006', 'PO-1007', 'PO-1008', 'PO-1010']);
$template = row(PluginOrderOrder::class, ['is_template' => 1]);
foreach ([[$draft, 'isDraft'], [$wait, 'isWaitingForApproval'], [$part, 'isPartiallyDelivered'], [$stock, 'isDelivered'], [$cancel, 'isCanceled']] as [$o, $is]) {
    ok($o->$is(), "{$o->fields['num_order']}: {$is}", $o->fields['plugin_order_orderstates_id']);
}
same('changed <b>comment</b>', $draft->fields['comment'], 'comment kept');
same(1, $trash->fields['is_deleted'], 'order in the trash');

$oi     = new PluginOrderOrder_Item();
$prices = $oi->getAllPrices($draft->getID());
// 3 × 1000 − 10 % (VAT 20) + 2 × 25 (VAT 8) + 77.7 (VAT 8)
same(['2827.70', '3377.92'], [number_format((float) $prices['priceHT'], 2, '.', ''), number_format((float) $prices['priceTTC'], 2, '.', '')], 'prices of the draft, each line with its own VAT');
$rates = [];
foreach (lines($draft->getID()) as $line) {
    $rates[$line['itemtype']] = Dropdown::getDropdownName('glpi_plugin_order_ordertaxes', $line['plugin_order_ordertaxes_id']);
}
same(['Computer' => '20', 'PluginOrderOther' => '8', 'PluginOrderReferenceFree' => '8'], $rates, 'VAT per line survived the update');
$entities = array_values(array_unique(array_column(lines($wait->getID()), 'entities_id')));
same(2, count($entities), 'a line transferred to another entity stays there', $entities);
same(3.75, (float) $oi->getEcotaxTotal($draft->getID()), 'ecotax total');

$config = PluginOrderConfig::getConfig(true);
same([30, 60], $config->getNotInvoicedReminderDays(), 'reminder days');
same(['buyers@example.org'], $config->getNotInvoicedReminderEmails(), 'reminder addresses');
ok($config->useValidation() && $config->canUseSupplierSatisfaction() && $config->canGenerateOrderPDF() && $config->canCopyDocuments() && $config->useFreeReference()
    && $config->canRenameDocuments() && $config->canAddImmobilizationNumber() && $config->canAddBillDetails(), 'configuration kept');
ok(is_file((string) $config->getMailHeaderPath()), 'mail header image kept');

ok($definition->hasCapacityEnabled(new PluginOrderOrderableCapacity()), 'custom asset is orderable');
ok(in_array($tablet, $ORDER_TYPES, true), 'custom asset is one of the order types');
same(['custom_imei' => 'IMEI'], PluginOrderGenerationField::getForItemtype($tablet), 'mapped field of the custom asset');
ok(isset(PluginOrderGenerationField::getAvailableFields('Computer')['contact']), 'fields of a native asset');

foreach (['Computer', 'Monitor', $tablet] as $itemtype) {
    $line = array_values(array_filter(lines($part->getID(), ['itemtype' => $itemtype]), static fn(array $l) => $l['items_id'] > 0))[0] ?? null;
    ok($line !== null, "{$itemtype}: generated line");
    $asset = getItemForItemtype($itemtype);
    ok($line !== null && $asset->getFromDB($line['items_id']), "{$itemtype}: generated asset");
    $infocom = new Infocom();
    ok($infocom->getFromDBforDevice($itemtype, $line['items_id']), "{$itemtype}: infocom");
    same('PO-1003', $infocom->fields['order_number'], "{$itemtype}: order number in the infocom");
    same((float) $line['price_discounted'], (float) $infocom->fields['value'], "{$itemtype}: value in the infocom");
    if ($itemtype === $tablet) {
        same('3569000' . $line['id'], $asset->fields['custom_imei'] ?? null, 'IMEI of the custom asset');
    }
}
$bills = PluginOrderBill::getForOrder($paid->getID(), true);
same(2, count($bills), 'bills of the invoiced order, the archived one included');
same(1, count(PluginOrderBill::getForOrder($paid->getID())), 'one bill in force');
same(PluginOrderBillState::PAID, $paid->fields['plugin_order_billstates_id'], 'order is invoiced');
$ot_docs = array_values(iterator_to_array($DB->request(['FROM' => 'glpi_documents', 'WHERE' => ['filepath' => ['LIKE', '\\_plugins/order/ot/%']], 'ORDER' => 'id'])));
same(2, count($ot_docs), 'OT documents of the invoiced order');
foreach ($ot_docs as $doc) {
    ok($doc['filename'] !== '' && $doc['mime'] !== '' && is_file(GLPI_DOC_DIR . '/' . $doc['filepath']), "{$doc['name']}: its file", $doc);
}
$right = row(ProfileRight::class, ['profiles_id' => 6, 'name' => 'plugin_order_order']);
same(READ | CREATE | UPDATE | PluginOrderOrder::RIGHT_DELIVERY, $right->fields['rights'], 'rights of the second profile');

// ═════════════════════════════════════════════════════════════════════════
section('search');
// ═════════════════════════════════════════════════════════════════════════
$search = static function (string $itemtype, array $criteria, array $columns): array {
    $data = Search::getDatas($itemtype, ['reset' => 'reset', 'is_deleted' => 0, 'start' => 0, 'criteria' => $criteria, 'sort' => [1], 'order' => ['ASC']], $columns);
    return ['total' => $data['data']['totalcount'] ?? null, 'rows' => $data['data']['rows'] ?? []];
};
foreach ([PluginOrderOrder::class, PluginOrderReference::class, PluginOrderBill::class, PluginOrderOrdertype::class, 'Computer', 'Monitor', $tablet, 'Contract'] as $itemtype) {
    $columns = array_values(array_filter(array_keys(Search::getOptions($itemtype)), 'is_int'));
    if (in_array($itemtype, ['Computer', 'Monitor', $tablet, 'Contract'], true)) {
        $columns = [1, 3160, 3161]; // the plugin's options on a core item
    }
    step("search {$itemtype}", static function () use ($search, $itemtype, $columns): void {
        $all = $search($itemtype, [], $columns);
        ok($all['total'] > 0 && $all['rows'] !== [], "{$itemtype}: all " . count($columns) . ' columns at once', $all['total']);
    });
    foreach ($columns as $column) {
        step("search {$itemtype}, option {$column}", static function () use ($search, $itemtype, $column): void {
            $found = $search($itemtype, [['link' => 'AND', 'field' => $column, 'searchtype' => 'contains', 'value' => 'qa-no-such-value']], [1, $column]);
            ok($found['total'] !== null, "{$itemtype}: filter on option {$column}");
        });
    }
}
same(1, $search(PluginOrderOrder::class, [['link' => 'AND', 'field' => 1, 'searchtype' => 'contains', 'value' => 'PO-1003']], [1])['total'], 'order found by name');
$late_budget = Dropdown::getDropdownName('glpi_budgets', $late->fields['budgets_id']);
same(1, $search(PluginOrderOrder::class, [['link' => 'AND', 'field' => 9, 'searchtype' => 'contains', 'value' => "^{$late_budget}$"]], [1, 9])['total'], 'order found by its budget');
ok($search(PluginOrderOrder::class, [['link' => 'AND', 'field' => 8, 'searchtype' => 'contains', 'value' => 'QA-OR Contact']], [1, 8])['total'] >= 8, 'orders found by their contact');
ok($search('Computer', [['link' => 'AND', 'field' => 3161, 'searchtype' => 'contains', 'value' => 'PO-1003']], [1, 3161])['total'] >= 1, 'computer found by its order number');
ok($search($tablet, [['link' => 'AND', 'field' => 3160, 'searchtype' => 'contains', 'value' => 'PO-1003']], [1, 3160])['total'] >= 1, 'custom asset found by its order name');
// The type is shown by name; a reference without a model has an empty column, not the id 0.
$found = $search(PluginOrderReference::class, [['link' => 'AND', 'field' => 1, 'searchtype' => 'contains', 'value' => '^QA-OR Ref monitor$']], [1, 4, 6])['rows'][0] ?? [];
$shown = [];
foreach ($found as $key => $value) {
    if (preg_match('/^' . PluginOrderReference::class . '_\d+$/', (string) $key) && isset($value['displayname'])) {
        $shown[] = trim(strip_tags((string) $value['displayname']));
    }
}
ok(in_array('QA-OR 27 inch', $shown, true) && in_array('', $shown, true) && !in_array('0', $shown, true), 'references: type by name, no model shown empty', $shown);

// ═════════════════════════════════════════════════════════════════════════
section('forms and tabs');
// ═════════════════════════════════════════════════════════════════════════
$tabs = static function (CommonGLPI $item, string $only = ''): array {
    $html = [];
    foreach ($item->defineAllTabs(['id' => $item instanceof CommonDBTM ? $item->getID() : 0]) as $key => $label) {
        if ($key === 'no_all_tab' || (string) $key === '-1' || ($only !== '' && !str_starts_with($key, $only))) {
            continue;
        }
        step($item::class . " tab {$key}", static function () use ($item, $key, &$html): void {
            $html[$key] = html(static fn() => CommonGLPI::displayStandardTab($item, $key));
        });
    }
    return $html;
};
$_SERVER['REQUEST_URI'] ??= '/';
$all = $tabs($draft);
ok(count($all) >= 6, 'tabs of an order', array_keys($all));
ok(str_contains($all['PluginOrderOrder$main'] ?? '', 'PO-1001'), 'order form shows the number');
ok(str_contains(implode('', $all), 'QA-OR Free desk'), 'free reference is listed');
ok(!$glpi12 || !str_contains(implode('', $all), '_glpi_csrf_token'), 'no CSRF token fields left');
$html = implode('', $tabs($part, 'PluginOrderBill'));
ok(str_contains($html, 'QA-OR Bill') && str_contains($html, 'QA-OR Ref laptop'), 'bill tab: the bill and what it covers', substr($html, 0, 200));
foreach ([$wait, $part, $stock, $paid, $late, $cancel, $trash, $template, $branch] as $o) {
    $html = implode('', $tabs($o));
    ok(strlen($html) > 1000, "tabs of {$o->fields['num_order']}");
}
$reference = row(PluginOrderReference::class, ['name' => 'QA-OR Ref laptop']);
$ref_tab   = row(PluginOrderReference::class, ['name' => 'QA-OR Ref tablet']);
$bill      = row(PluginOrderBill::class, ['number' => 'FV/3/2026']);
foreach ([$reference, $ref_tab, row(PluginOrderReference::class, ['name' => 'QA-OR Ref bag']), $bill, row(PluginOrderBill::class, ['number' => 'FV/2/2026'])] as $item) {
    $html = $tabs($item);
    ok(count($html) >= 2 && strlen(implode('', $html)) > 1000, $item::class . ' ' . $item->fields['name'] . ': tabs', array_map('strlen', $html));
}
foreach ([PluginOrderOrder_Item::class, PluginOrderReference_Supplier::class, PluginOrderSurveySupplier::class, PluginOrderOrderTax::class, PluginOrderOrdertype::class] as $class) {
    $item = new $class();
    $item->getFromDB((int) $DB->request(['SELECT' => ['MIN' => 'id AS id'], 'FROM' => $class::getTable()])->current()['id']);
    ok(strlen(implode('', $tabs($item))) > 500, "{$class}: form and tabs");
}
$supplier = row(Supplier::class, ['name' => 'QA-OR Supplier A']);
$html     = implode('', $tabs($supplier, 'PluginOrder'));
ok(str_contains($html, 'QA-OR Ref laptop'), 'supplier: its references');
ok(preg_match('/QA-OR Complete.{0,60}?7/s', strip_tags($html)) === 1, 'supplier: its deliveries by state', substr(strip_tags($html), -300));
$survey   = new PluginOrderSurveySupplier();
same(4.0, (float) $survey->getTotalNotation($paid->getID()), 'mark of an order');
ok(str_contains(implode('', $tabs($stock, 'PluginOrderSurveySupplier')), 'late but friendly'), 'survey tab of a delivered order');
$survey->getFromDBByCrit(['plugin_order_orders_id' => $stock->getID()]);
$html = html(static fn() => $survey->showForm($survey->getID()));
$marks = [];
foreach (range(1, 5) as $i) {
    $marks[$i] = preg_match("/<select[^>]*name='answer{$i}'[^>]*>(.*?)<\/select>/s", $html, $m) && preg_match("/value='(\d)' selected/", $m[1], $m) ? (int) $m[1] : null;
}
same([1 => 4, 2 => 3, 3 => 5, 4 => 1, 5 => 2], $marks, 'survey form: the five marks');
$budget = row(Budget::class, ['name' => 'QA-OR Budget']);
$html   = implode('', $tabs($budget, 'PluginOrder'));
ok(str_contains($html, 'QA-OR PO-1003') && str_contains($html, "?unlink_order=unlink_order&id={$part->getID()}\""), 'budget: linked orders, each with its unlink', substr($html, 0, 300));
$doccat = row(DocumentCategory::class, ['name' => 'QA-OR Purchase documents']);
ok(str_contains(implode('', $tabs($doccat, 'PluginOrder')), 'ZAK'), 'document category: prefix');
$profile = new Profile();
$profile->getFromDB(6);
ok(str_contains(implode('', $tabs($profile, 'PluginOrder')), 'plugin_order_order'), 'profile: rights matrix');
ok(str_contains(implode('', $tabs(new Preference(), 'PluginOrder')), 'example.odt'), 'preferences: chosen model');
ok(str_contains(html(static fn() => $config->showForm(1)), 'custom_imei'), 'configuration form with the mapped fields');
$pc_line = array_values(array_filter(lines($part->getID(), ['itemtype' => 'Computer']), static fn(array $l) => $l['items_id'] > 0))[0];
$pc      = new Computer();
$pc->getFromDB($pc_line['items_id']);
ok(str_contains(implode('', $tabs($pc, 'Infocom')), 'PO-1003'), 'financial tab of a generated asset names the order');
$html = '';
foreach ((array) Plugin::getAddSearchOptions('Computer') as $id => $opt) {
    $html .= " {$id}";
}
ok(str_contains($html, '3160'), 'search options added to assets');
$actions = array_keys(MassiveAction::getAllMassiveActions(PluginOrderOrder::class));
ok(in_array('PluginOrderOrder:transfert', $actions, true) && in_array('PluginOrderOrder:generate_ot', $actions, true) && in_array('PluginOrderOrder:invoice', $actions, true), 'massive actions of the plugin', $actions);
ok(preg_grep('/:(update|associate_group|dissociate_group)$/', $actions) === [], 'no massive action an order cannot do', $actions);

// ═════════════════════════════════════════════════════════════════════════
section('a new order from A to Z');
// ═════════════════════════════════════════════════════════════════════════
$tax20 = row(PluginOrderOrderTax::class, ['name' => '20'])->getID();
$tax8  = row(PluginOrderOrderTax::class, ['name' => '8'])->getID();
messages();
ok(!(new PluginOrderOrder())->add(['name' => 'no number', 'entities_id' => 0]), 'an order needs a number');
ok(str_contains(messages(), 'number is mandatory'), 'and says so');
$new_id = mk(PluginOrderOrder::class, ['num_order' => 'PO-2001', 'entities_id' => 0, 'is_recursive' => 1, 'suppliers_id' => $supplier->getID(), 'order_date' => date('Y-m-d'),
    'budgets_id' => $budget->getID(), 'plugin_order_accountsections_id' => 0, 'plugin_order_ordertaxes_id' => $tax20, 'plugin_order_orderstates_id' => 1, 'port_price' => 10,
    'locations_id' => $draft->fields['locations_id'], 'users_id' => $me, 'groups_id' => $draft->fields['groups_id'], 'users_id_delivery' => $draft->fields['users_id_delivery']]);
$new = new PluginOrderOrder();
$new->getFromDB($new_id);
same('PO-2001', $new->fields['name'], 'the name follows the number');
$oi->addDetails($reference->getID(), 'Computer', $new_id, 2, 1234.56, 10, $tax20, 0);
$oi->addDetails($ref_tab->getID(), $tablet, $new_id, 2, 450.5, 0, $tax8, 0);
same(4, count(lines($new_id)), 'four lines');
same(['1111.104000', '1333.324800'], [$l = lines($new_id)[0]['price_discounted'], lines($new_id)[0]['price_ati']], 'discount and VAT of a line');
$old = ['plugin_order_orders_id' => $new_id, 'old_plugin_order_references_id' => $reference->getID(), 'old_price_taxfree' => '1234.560000', 'old_discount' => '10.000000']; // as the form posts them
same(2, count($oi->queryRef($new_id, $reference->getID(), '1234.560000', '10.000000')), 'lines of one reference, price and discount');
same(2, (int) $oi->getTotalQuantityByRefAndDiscount($new_id, $reference->getID(), '1234.560000', '10.000000'), 'their number');
$oi->updateQuantity($old + ['quantity' => 3]);
same(3, count(lines($new_id, ['itemtype' => 'Computer'])), 'quantity raised');
$oi->updatePrice_taxfree(['item_id' => lines($new_id)[0]['id'], 'price_taxfree' => 1000]);
$oi->updateDiscount(['item_id' => lines($new_id)[0]['id'], 'discount' => 50, 'price' => 1000]);
same(['500.000000', '600.000000'], [lines($new_id)[0]['price_discounted'], lines($new_id)[0]['price_ati']], 'price and discount changed');
$oi->updateAnalyticNature(['item_id' => lines($new_id)[0]['id'], 'plugin_order_analyticnatures_id' => row(PluginOrderAnalyticnature::class, ['name' => 'QA-OR Store IT'])->getID()]);
ok(lines($new_id)[0]['plugin_order_analyticnatures_id'] > 0, 'analytic nature set');

$mails = static fn(): int => countElementsInTable('glpi_queuednotifications', ['itemtype' => 'PluginOrderOrder']);
$n     = $mails();
$states = new PluginOrderConfig();
$new->updateOrderStatus($new_id, $states->getWaitingForApprovalState(), 'please');
$new->updateOrderStatus($new_id, $states->getApprovedState(), 'fine');
$new->getFromDB($new_id);
ok($new->isApproved() && $mails() > $n, 'validation workflow sends its mails', $mails() - $n);
$mail = $DB->request(['FROM' => 'glpi_queuednotifications', 'WHERE' => ['itemtype' => 'PluginOrderOrder'], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
ok(str_contains($mail['body_html'], '/front/document.send.php?docid=' . $config->getMailHeaderDocumentId()) && str_contains($mail['body_html'], 'PO-2001'), 'the mail names the order below the header image', $mail['body_html']);

$dstate = row(PluginOrderDeliverystate::class, ['name' => 'QA-OR Complete'])->getID();
(new PluginOrderReception())->updateBulkReceptionStatus(['plugin_order_orders_id' => $new_id, 'plugin_order_references_id' => $ref_tab->getID(), 'number_reception' => 2,
    'delivery_date' => date('Y-m-d'), 'delivery_number' => 'DN-9', 'plugin_order_deliverystates_id' => $dstate]);
$new->getFromDB($new_id);
ok($new->isPartiallyDelivered(), 'delivery of one reference: partly delivered');
$tab_ids = array_column(lines($new_id, ['itemtype' => $tablet]), 'id');
$pc_ids  = array_column(lines($new_id, ['itemtype' => 'Computer']), 'id');

$form = massiveForm(PluginOrderReception::class, $pc_ids, PluginOrderReception::class, 'reception', ['plugin_order_orders_id' => $new_id]);
ok(str_contains($form, 'delivery_number'), 'massive action: delivery form');
$res = massiveAction(PluginOrderReception::class, $pc_ids, PluginOrderReception::class, 'reception', ['plugin_order_orders_id' => $new_id, 'delivery_date' => date('Y-m-d'), 'delivery_number' => 'DN-10', 'plugin_order_deliverystates_id' => $dstate]);
same(3, $res['ok'], 'massive action: delivery', $res);
$new->getFromDB($new_id);
ok($new->isDelivered() && $new->fields['deliverydate'] !== null, 'everything delivered');

$form = massiveForm(PluginOrderLink::class, $tab_ids, PluginOrderLink::class, 'generation', ['plugin_order_orders_id' => $new_id]);
ok(str_contains($form, '[custom_imei]') && str_contains($form, 'mass_serial_insertion'), 'massive action: generation form with the IMEI column', substr($form, 0, 300));
$rows = [];
foreach ($tab_ids as $n => $id) {
    $rows[$n] = ['id' => $id, 'itemtype' => $tablet, 'entities_id' => 0, 'name' => "QA-T-{$n}", 'serial' => "SER-T-{$n}", 'otherserial' => "INV-T-{$n}", 'locations_id' => 0,
        'groups_id' => [$draft->fields['groups_id']], 'states_id' => 0, 'immo_number' => "IM-{$n}", 'plugin_order_references_id' => $ref_tab->getID(), 'extra' => ['custom_imei' => "99{$n}", 'comment' => 'not mapped']];
}
$res = massiveAction(PluginOrderLink::class, $tab_ids, PluginOrderLink::class, 'generation', ['plugin_order_orders_id' => $new_id, 'id' => $rows]);
same(2, $res['ok'], 'massive action: generation of custom assets', $res);
$asset = getItemForItemtype($tablet);
ok($asset->getFromDBByCrit(['serial' => 'SER-T-1']), 'custom asset exists');
same(
    ['991', $draft->fields['locations_id'], $ref_tab->fields['types_id'], $ref_tab->fields['models_id']],
    [$asset->fields['custom_imei'], $asset->fields['locations_id'], $asset->fields['assets_assettypes_id'], $asset->fields['assets_assetmodels_id']],
    'IMEI, location, type and model of the custom asset',
);
ok(($asset->fields['comment'] ?? '') !== 'not mapped', 'a field nobody mapped is not written');
ok($asset->fields['states_id'] > 0, 'state of the configuration');
same([$draft->fields['groups_id']], array_map('intval', (array) $asset->fields['groups_id']), 'group of the custom asset');
$infocom = new Infocom();
$infocom->getFromDBforDevice($tablet, $asset->getID());
same(['PO-2001', date('Y-m-d')], [$infocom->fields['order_number'], $infocom->fields['delivery_date']], 'infocom of the custom asset');
// The column of the line comes with an update of the plugin, not with a new installation.
if ($DB->fieldExists('glpi_plugin_order_orders_items', 'immo_number')) {
    same('IM-1', $infocom->fields['immo_number'], 'and its immobilization number');
}
same(null, $infocom->fields['warranty_date'], 'no warranty date without a bill');
$infocom->update(['id' => $infocom->getID(), 'order_number' => 'hacked', 'value' => 1]);
$infocom->getFromDB($infocom->getID());
same('PO-2001', $infocom->fields['order_number'], 'fields owned by the order cannot be changed in the infocom');

$pc_free = mk(Computer::class, ['name' => 'QA-link', 'entities_id' => 0, 'computertypes_id' => $reference->fields['types_id'], 'computermodels_id' => $reference->fields['models_id']]);
$form = massiveForm(PluginOrderLink::class, [$pc_ids[0]], PluginOrderLink::class, 'createLink', ['plugin_order_orders_id' => $new_id, 'plugin_order_references_id' => $reference->getID()]);
ok(str_contains($form, 'items_id'), 'massive action: link form');
$res = massiveAction(PluginOrderLink::class, [$pc_ids[0]], PluginOrderLink::class, 'createLink', ['plugin_order_orders_id' => $new_id, 'items_id' => $pc_free]);
same([1, $pc_free], [$res['ok'], lines($new_id, ['id' => $pc_ids[0]])[0]['items_id']], 'massive action: link to an existing computer', $res);
$res = massiveAction(PluginOrderLink::class, [$pc_ids[0]], PluginOrderLink::class, 'cancelReceipt', ['plugin_order_orders_id' => $new_id]);
same(1, $res['ko'], 'delivery of a linked line cannot be cancelled');
$res = massiveAction(PluginOrderLink::class, [$pc_ids[0]], PluginOrderLink::class, 'deleteLink', ['plugin_order_orders_id' => $new_id]);
same([1, 0], [$res['ok'], lines($new_id, ['id' => $pc_ids[0]])[0]['items_id']], 'massive action: unlink');
$infocom->getFromDBforDevice('Computer', $pc_free);
same([null, null], [$infocom->fields['order_date'], $infocom->fields['delivery_date']], 'no order date in the infocom after the unlink');
$res = massiveAction(PluginOrderLink::class, [$pc_ids[0]], PluginOrderLink::class, 'cancelReceipt', ['plugin_order_orders_id' => $new_id]);
same([1, 0, null], [$res['ok'], lines($new_id, ['id' => $pc_ids[0]])[0]['states_id'], lines($new_id, ['id' => $pc_ids[0]])[0]['delivery_date']], 'massive action: delivery cancelled');
$asset->delete(['id' => $asset->getID()], true);
same(3 + 1, count(lines($new_id)), 'purging an asset removes its line');

$form = massiveForm(PluginOrderOrder::class, [$new_id], PluginOrderOrder::class, 'invoice');
ok(substr_count($form, 'invoice_items[]') === 4, 'massive action: invoicing form with the positions');
$res = massiveAction(PluginOrderOrder::class, [$new_id], PluginOrderOrder::class, 'invoice', ['invoice_number' => 'FV/9/2026', 'invoice_items_shown' => 1, 'invoice_items' => [$pc_ids[1]]]);
$b1  = row(PluginOrderBill::class, ['number' => 'FV/9/2026']);
same([1, 1], [$res['ok'], count(lines($new_id, ['plugin_order_bills_id' => $b1->getID()]))], 'massive action: a bill on one position', $res);
$form = massiveForm(PluginOrderOrder::class, [$new_id], PluginOrderOrder::class, 'generate_ot');
ok(str_contains($form, 'ot_serial_source'), 'massive action: OT form');
$res = massiveAction(PluginOrderOrder::class, [$new_id], PluginOrderOrder::class, 'generate_ot', ['invoice_number' => 'FV/10/2026', 'cost_center' => 'MPK-9', 'ot_num_order' => '', 'date_usage' => date('Y-m-d'), 'date_warehouse' => '', 'ot_serial_source' => 'custom_imei']);
same(1, $res['ok'], 'massive action: OT document', $res);
ok(preg_match('/ot\.form\.php\?download=1&doc_id=(\d+)/', $res['redirect'], $m) === 1, 'it leads to the download', $res['redirect']);
$ot_doc = new Document();
ok($ot_doc->getFromDB((int) ($m[1] ?? 0)), 'OT document stored');
$file = GLPI_DOC_DIR . '/' . $ot_doc->fields['filepath'];
ok(is_file($file) && filesize($file) > 1000 && $ot_doc->fields['filename'] === basename($file) && $ot_doc->fields['mime'] !== '', 'its file', $ot_doc->fields);
echo '    OT document: ' . $ot_doc->fields['filename'] . ', ' . (is_file($file) ? filesize($file) : 0) . " bytes\n";
$new->getFromDB($new_id);
same(PluginOrderBillState::PAID, $new->fields['plugin_order_billstates_id'], 'order invoiced as a whole');
same(1, row(PluginOrderBill::class, ['number' => 'FV/9/2026'])->fields['is_archived'], 'the superseded bill is archived');
$new->updateOrderStatus($new_id, $states->getDraftState(), 'reopened');
$new->getFromDB($new_id);
ok($new->hasInvoiceAwaitingReview() && $new->confirmExistingInvoice($new_id), 'reopened order closed again with its bill');

ok(in_array($new->isOverBudget($new_id), [PluginOrderOrder::ORDER_IS_OVER_BUDGET, PluginOrderOrder::ORDER_IS_EQUAL_BUDGET, PluginOrderOrder::ORDER_IS_UNDER_BUDGET], true), 'budget check');
same(PluginOrderOrder::ORDER_IS_OVER_BUDGET, $late->isOverBudget($late->getID()), 'order over its small budget');
$new->unlinkBudget($new_id);
$new->getFromDB($new_id);
same(0, $new->fields['budgets_id'], 'budget unlinked');
$sub = row(Entity::class, ['name' => 'QA-OR Branch'])->getID();
$new->transfer($new_id, $sub);
$new->getFromDB($new_id);
same($sub, $new->fields['entities_id'], 'order transferred');
$n = countElementsInTable('glpi_plugin_order_references');
(new PluginOrderReference())->copy($reference->getID());
same($n + 1, countElementsInTable('glpi_plugin_order_references'), 'reference copied');
$from_template = (new PluginOrderOrder())->add(['id' => $template->getID(), 'withtemplate' => 2, 'name' => 'from template', 'num_order' => 'PO-2002', 'entities_id' => 0, 'plugin_order_orderstates_id' => 1]);
ok((int) $from_template > 0, 'order from a template');
$clone = (int) $draft->clone();
ok($clone > 0 && $clone !== $draft->getID(), 'order cloned');
$new->delete(['id' => $new_id], true);
same([0, 0], [count(lines($new_id)), countElementsInTable('glpi_plugin_order_orders', ['id' => $new_id])], 'purging an order removes its lines');

// Purging what an order refers to: GLPI walks the plugin's relations.
foreach ([PluginOrderOrderPayment::class => ['name' => 'QA-OR 30 days net'], PluginOrderOrderTax::class => ['name' => '8'],
    PluginOrderAnalyticnature::class => ['name' => 'QA-OR Store IT'], PluginOrderDeliverystate::class => ['name' => 'QA-OR Complete'], PluginOrderOthertype::class => ['name' => 'QA-OR Accessory']] as $class => $crit) {
    step("purge {$class}", static function () use ($class, $crit): void {
        $item = row($class, $crit);
        ok($item->isUsed(), "{$class} is known to be in use");
        ok($item->delete(['id' => $item->getID(), '_replace_by' => 0], true), "{$class} purged");
    });
}
step('purge an account section', static function (): void {
    $config  = new PluginOrderConfig();
    $setting = static function (int $mandatory) use ($config): void {
        $config->update(['id' => 1, 'order_accountsection_display' => 1, 'order_accountsection_mandatory' => $mandatory]);
        PluginOrderConfig::getConfig(true);
    };
    $section = row(PluginOrderAccountsection::class, ['name' => 'QA-OR 215000']);
    $id      = $section->getID();
    $uses    = static fn(int $section_id): int => countElementsInTable('glpi_plugin_order_orders', ['plugin_order_accountsections_id' => $section_id]);
    $used    = $uses($id);
    ok($used > 0 && $section->isUsed(), 'account section is known to be in use');
    $setting(1);
    same([false, $used], [(bool) $section->delete(['id' => $id], true), $uses($id)], 'a mandatory section in use is not deleted without a replacement');
    messages();
    $other = mk(PluginOrderAccountsection::class, ['name' => 'QA-OR other section']);
    ok($section->delete(['id' => $id, '_replace_by' => $other], true), 'a mandatory section is replaced');
    same([0, $used], [$uses($id), $uses($other)], 'the orders have the other section');
    $setting(0);
    $section->getFromDB($other);
    ok($section->delete(['id' => $other], true), 'a section that is not mandatory is deleted');
    same(0, $uses($other), 'no order keeps its number');
});
step('purge a profile', static function (): void {
    $id = mk(Profile::class, ['name' => 'QA-OR throwaway', 'interface' => 'central']);
    ok((new Profile())->delete(['id' => $id], true), 'a GLPI profile can be purged');
    same(0, countElementsInTable('glpi_profilerights', ['profiles_id' => $id]), 'with its rights');
});
step('purge a document category', static function (): void {
    $id = mk(DocumentCategory::class, ['name' => 'QA-OR throwaway']);
    $prefix = new PluginOrderDocumentCategory();
    ok($prefix->getFromDBByCrit(['documentcategories_id' => $id]) ? $prefix->update(['id' => $prefix->getID(), 'documentcategories_id' => $id, 'documentcategories_prefix' => 'OLD']) : (bool) $prefix->add(['documentcategories_id' => $id, 'documentcategories_prefix' => 'OLD']), 'prefix of a category');
    ok((new DocumentCategory())->delete(['id' => $id], true), 'document category purged');
    same(0, countElementsInTable('glpi_plugin_order_documentcategories', ['documentcategories_id' => $id]), 'with its prefix');
});

// ═════════════════════════════════════════════════════════════════════════
section('automatic actions');
// ═════════════════════════════════════════════════════════════════════════
$cron = new CronTask();
foreach (['computeLateOrders', 'notInvoicedReminder'] as $name) {
    step("automatic action {$name}", static function () use ($cron, $name): void {
        ok($cron->getFromDBbyName('PluginOrderOrder', $name), "{$name} is registered");
        $cron->update(['id' => $cron->getID(), 'state' => CronTask::STATE_WAITING, 'mode' => CronTask::MODE_INTERNAL, 'hourmin' => 0, 'hourmax' => 24, 'lastrun' => null]);
        same($name, CronTask::launch(CronTask::MODE_INTERNAL, 1, $name), "{$name} runs");
        $cron->getFromDB($cron->getID());
        same(CronTask::STATE_WAITING, $cron->fields['state'], "{$name} ended normally");
    });
}
$late->getFromDB($late->getID());
same(1, $late->fields['is_late'], 'overdue order marked late');
same(2, countElementsInTable('glpi_plugin_order_orders_reminders', ['plugin_order_orders_id' => $late->getID()]), 'reminders sent in GLPI 11 are not sent again');
ok(countElementsInTable('glpi_alerts', ['itemtype' => 'PluginOrderOrder', 'items_id' => $late->getID()]) === 1, 'alert of the overdue order');

// ═════════════════════════════════════════════════════════════════════════
section('parts for the reports and datainjection plugins');
// ═════════════════════════════════════════════════════════════════════════
global $INJECTABLE_TYPES;
plugin_datainjection_populate_order();
if (!interface_exists('PluginDatainjectionInjectionInterface')) { // comes with the datainjection plugin
    require_once GLPI_ROOT . '/plugins/order/stubs/PluginDatainjectionInjectionInterface.php';
}
same(['PluginOrderOrderInjection' => 'order', 'PluginOrderReferenceInjection' => 'order'], array_intersect($INJECTABLE_TYPES, ['order']), 'injectable types');
ok(count((new PluginOrderOrderInjection())->getOptions()) > 10 && count((new PluginOrderReferenceInjection())->getOptions()) > 5, 'injection options');
if ($glpi12 && !Plugin::isPluginActive('reports')) {
    // Stand-ins that only collect the request, the plugin itself is not installed here.
    eval('class PluginReportsAutoReport { public static string $sql = ""; public function __construct($t = "") {} public function __call($n, $a) { if ($n === "setSqlRequest") { self::$sql = $a[0]; } return $n === "addSqlCriteriasRestriction" ? "" : true; } }');
    foreach (['DateIntervalCriteria', 'LocationCriteria', 'SupplierCriteria', 'DropdownCriteria', 'ColumnLink', 'ColumnInteger', 'Column', 'ColumnDateTime'] as $name) {
        eval("class PluginReports{$name} { public function __construct(...\$a) {} }");
    }
    foreach (['orderdelivery' => 6, 'deliveryinfos' => 2] as $report => $rows) {
        step("report {$report}", static function () use ($DB, $report, $rows): void {
            (static function () use ($report): void {
                include GLPI_ROOT . "/plugins/order/report/{$report}/{$report}.php";
            })();
            $n = $DB->numrows($DB->doQuery(PluginReportsAutoReport::$sql));
            ok($n >= $rows, "report {$report}: its request runs", $n);
        });
    }
}

// ═════════════════════════════════════════════════════════════════════════
section('over HTTP');
// ═════════════════════════════════════════════════════════════════════════
$restore(); // the pages work on the seeded state again
$save();
$port = (int) getenv('PORT');
if ($port === 0) {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port   = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
}
$base   = "http://127.0.0.1:{$port}";
$server = proc_open(['php', '-S', "127.0.0.1:{$port}", '-t', 'public', 'public/index.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $app);
for ($i = 0; $i < 60 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(250000);
}
/** One browser = one curl handle, which keeps the cookies. */
$browser = static function () use ($base, $glpi12): Closure {
    $c = curl_init();
    return static function (string $path, ?array $post = null, string $site = 'same-origin') use ($base, $c, $glpi12): array {
        $disposition = '';
        $headers     = ["Sec-Fetch-Site: {$site}", "Referer: {$base}/plugins/order/front/order.php"];
        if ($post !== null && !$glpi12) { // GLPI 11 wants a token from a page of the same session
            curl_reset($c);
            curl_setopt_array($c, [CURLOPT_URL => $base . (str_contains($path, 'login.php') ? '/index.php' : '/front/preference.php'), CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_PROXY => '']);
            preg_match('/property="glpi:csrf_token" content="([^"]+)"/', (string) curl_exec($c), $m);
            if (str_contains($path, '/ajax/')) {
                array_push($headers, 'X-Requested-With: XMLHttpRequest', 'X-Glpi-Csrf-Token: ' . ($m[1] ?? ''));
            } else {
                $post['_glpi_csrf_token'] = $m[1] ?? '';
            }
        }
        curl_reset($c); // the cookies stay
        curl_setopt_array($c, [CURLOPT_URL => $base . $path, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 90, CURLOPT_PROXY => '',
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$disposition): int {
                if (stripos($line, 'content-disposition:') === 0) {
                    $disposition = trim(substr($line, 20));
                }
                return strlen($line);
            },
            CURLOPT_HTTPHEADER => $headers] + ($post !== null ? [CURLOPT_POSTFIELDS => http_build_query($post)] : []));
        $body = (string) curl_exec($c);
        return ['code' => curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'body' => $body, 'to' => (string) curl_getinfo($c, CURLINFO_REDIRECT_URL), 'type' => (string) curl_getinfo($c, CURLINFO_CONTENT_TYPE), 'disposition' => $disposition];
    };
};
$p     = '/plugins/order';
$admin = $browser();
$login = static function (Closure $http, string $name, string $password): void {
    $http('/index.php');
    $res = $http('/front/login.php', ['login_name' => $name, 'login_password' => $password, 'submit' => '1']);
    ok($res['code'] === 302 && !str_contains($res['to'], 'error'), "login of {$name}", $res['code'] . ' ' . $res['to']);
};
$login($admin, 'glpi', 'glpi');

$res = $admin("{$p}/front/order.form.php", ['add' => '1', 'num_order' => 'PO-3001', 'name' => 'QA over HTTP', 'entities_id' => 0, 'suppliers_id' => $supplier->getID(), 'order_date' => date('Y-m-d'),
    'plugin_order_ordertaxes_id' => $tax20, 'plugin_order_accountsections_id' => 0, 'budgets_id' => $budget->getID()]);
$web = row(PluginOrderOrder::class, ['num_order' => 'PO-3001']);
ok($res['code'] === 302 && str_contains($res['to'], 'order.form.php?id=' . $web->getID()), 'POST: order created', $res['to']);
$res = $admin("{$p}/front/order.form.php", ['add_item' => '1', 'plugin_order_orders_id' => $web->getID(), 'plugin_order_references_id' => $reference->getID(), 'itemtype' => 'Computer', 'quantity' => 2,
    'price' => '999.90', 'discount' => 0, 'plugin_order_ordertaxes_id' => $tax8, 'plugin_order_analyticnatures_id' => 0]);
same([302, 2], [$res['code'], count(lines($web->getID()))], 'POST: reference added');
$admin("{$p}/front/order.form.php", ['add_itemfree' => '1', 'plugin_order_orders_id' => $web->getID(), 'name' => 'QA free', 'manufacturers_id' => 0, 'entities_id' => 0, 'quantity' => 1, 'price' => '5', 'discount' => 0,
    'plugin_order_ordertaxes_id' => $tax8, 'plugin_order_analyticnatures_id' => 0]);
same(1, count(lines($web->getID(), ['itemtype' => 'PluginOrderReferenceFree'])), 'POST: free reference added');
$admin("{$p}/front/order.form.php", ['update_item' => '1', 'plugin_order_orders_id' => $web->getID(), 'old_plugin_order_references_id' => $reference->getID(), 'old_price_taxfree' => '999.900000', 'old_discount' => '0.000000',
    'price_taxfree' => '900', 'discount' => '10']);
same(['810.000000', '810.000000'], array_column(lines($web->getID(), ['itemtype' => 'Computer']), 'price_discounted'), 'POST: price and discount changed');
$one = lines($web->getID(), ['itemtype' => 'Computer'])[0]['id'];
$admin("{$p}/front/order.form.php", ['update_detail_item' => '1', 'plugin_order_orders_id' => $web->getID(), 'detail_price_taxfree' => [$one => '800'], 'detail_old_price_taxfree' => [$one => '900']]);
same(['800.000000', '900.000000'], array_column(lines($web->getID(), ['itemtype' => 'Computer']), 'price_taxfree'), 'POST: price of one line changed');
$admin("{$p}/front/order.form.php", ['waiting_for_approval' => '1', 'id' => $web->getID(), 'comment' => 'x']);
$admin("{$p}/front/order.form.php", ['validate' => '1', 'id' => $web->getID(), 'comment' => 'x']);
$web->getFromDB($web->getID());
ok($web->isApproved(), 'POST: order validated');
$admin("{$p}/front/reception.form.php", ['bulk_reception' => '1', 'plugin_order_orders_id' => $web->getID(), 'plugin_order_references_id' => $reference->getID(), 'number_reception' => 1,
    'delivery_date' => date('Y-m-d'), 'delivery_number' => 'DN-H', 'plugin_order_deliverystates_id' => $dstate]);
same(1, count(lines($web->getID(), ['states_id' => 1])), 'POST: one item delivered');
$line = lines($web->getID(), ['states_id' => 1])[0];
$items = [PluginOrderLink::class => [$line['id'] => $line['id']]];
$res = $admin('/ajax/dropdownMassiveAction.php', ['action' => PluginOrderLink::class . ':generation', 'items' => $items, 'initial_items' => $items, 'plugin_order_orders_id' => $web->getID(), 'is_deleted' => 0, 'container' => 'x', 'actions' => [PluginOrderLink::class . ':generation' => 'Generate item']]);
ok($res['code'] === 200 && str_contains($res['body'], "id[0][serial]"), 'popup: generation form', $res['code'] . ' ' . substr($res['body'], 0, 300));
$res = $admin('/front/massiveaction.php', ['action' => 'generation', 'action_name' => 'Generate item', 'processor' => PluginOrderLink::class, 'items' => $items, 'initial_items' => $items, 'plugin_order_orders_id' => $web->getID(),
    'id' => [['id' => $line['id'], 'itemtype' => 'Computer', 'entities_id' => 0, 'name' => 'QA-HTTP', 'serial' => 'SER-HTTP', 'otherserial' => '', 'locations_id' => 0, 'groups_id' => 0, 'states_id' => 0, 'immo_number' => '', 'plugin_order_references_id' => $reference->getID(), 'extra' => ['contact' => 'http-user']]], 'massiveaction' => 'Post']);
$pc = new Computer();
ok($pc->getFromDBByCrit(['serial' => 'SER-HTTP']) && $pc->fields['contact'] === 'http-user', 'POST: computer generated with its mapped field', $res['code']);

$res = $admin("{$p}/front/bill.form.php", ['add' => '1', 'name' => 'QA web bill', 'number' => 'FV/HTTP', 'entities_id' => 0, 'plugin_order_orders_id' => $web->getID(), 'suppliers_id' => $supplier->getID(), 'plugin_order_billstates_id' => 1, 'value' => 10]);
$web_bill = row(PluginOrderBill::class, ['number' => 'FV/HTTP']);
$admin("{$p}/front/bill.form.php", ['action' => '1', 'chooseAction' => 'bill', 'item' => [$line['id'] => 1], 'plugin_order_orders_id' => $web->getID(), 'plugin_order_bills_id' => $web_bill->getID(), 'plugin_order_billstates_id' => 1]);
same($web_bill->getID(), lines($web->getID(), ['id' => $line['id']])[0]['plugin_order_bills_id'], 'POST: bill set on a line');
$infocom->getFromDBforDevice('Computer', $pc->getID());
same('FV/HTTP', $infocom->fields['bill'], 'and in the infocom of its asset');

// The two forms that need the id of an existing row.
$res = $admin("{$p}/front/reception.form.php?id={$line['id']}");
ok($res['code'] === 200 && str_contains($res['body'], 'DN-H'), 'form of a delivery', $res['code']);
$res = $admin("{$p}/front/preference.form.php?id=" . row(PluginOrderPreference::class, ['users_id' => $me])->getID());
ok($res['code'] === 200 && str_contains($res['body'], 'example.odt'), 'form of the preferences', $res['code']);

// ODT export, OT download, signature, header image.
$res = $admin("{$p}/front/export.php?id={$draft->getID()}&template=example.odt&sign=glpi.png");
ok($res['code'] === 200 && str_starts_with($res['body'], 'PK') && str_contains($res['type'], 'opendocument'), 'order exported as ODT', $res['code'] . ' ' . $res['type'] . ' ' . substr($res['body'], 0, 200));
$odt = tempnam(sys_get_temp_dir(), 'qa-odt');
file_put_contents($odt, $res['body']);
$zip = new ZipArchive();
ok($zip->open($odt) === true && str_contains((string) $zip->getFromName('content.xml'), 'PO-1001'), 'the ODT names the order');
@$zip->close();
unlink($odt);
$ot_id = (int) $ot_docs[0]['id'];
$other = (int) $config->getMailHeaderDocumentId(); // a document of no order
$res   = $admin("{$p}/front/ot.form.php?download=1&doc_id={$ot_id}");
ok($res['code'] === 200 && strlen($res['body']) > 1000 && (str_starts_with($res['body'], '%PDF') || str_contains($res['type'], 'html')), 'OT document downloaded', $res['code'] . ' ' . $res['type']);
ok(str_starts_with($res['disposition'], 'attachment;'), 'as a download', $res['disposition']);
same(404, $admin("{$p}/front/ot.form.php?download=1&doc_id={$other}")['code'], 'OT download refuses a document of no order');
same(404, $admin("{$p}/front/ot.form.php?download=1&doc_id=999999")['code'], 'and answers an unknown id the same way');
$res = $admin("{$p}/front/signature.php?sign=glpi.png");
ok($res['code'] === 200 && $res['type'] === 'image/png' && str_starts_with($res['body'], "\x89PNG"), 'signature image', $res['code'] . ' ' . $res['type']);
same(404, $admin("{$p}/front/signature.php?sign=..%2Fconfig.png")['code'], 'signature: no other path');
$anonymous = $browser();
$res = $anonymous("{$p}/front/mailheader.php");
ok($res['code'] === 200 && $res['type'] === 'image/png' && str_starts_with($res['body'], "\x89PNG"), 'mail header image without a session', $res['code'] . ' ' . $res['type']);

// Budget: the link of its tab.
$admin("{$p}/front/order.form.php?unlink_order=unlink_order&id={$web->getID()}");
$web->getFromDB($web->getID());
same(0, $web->fields['budgets_id'], 'budget unlinked');

// Settings.
$res = $admin("{$p}/front/config.form.php", ['update' => '1', 'id' => 1, 'generated_name' => 'QA-HTTP-', 'not_invoiced_reminder_days' => '10,5']);
same(['QA-HTTP-', '5,10'], array_values($DB->request(['SELECT' => ['generated_name', 'not_invoiced_reminder_days'], 'FROM' => 'glpi_plugin_order_configs'])->current()), 'POST: configuration saved', $res['code']);
$admin("{$p}/front/generationfield.form.php", ['add' => '1', 'itemtype' => 'Computer', 'field' => 'otherserial_x']);
$admin("{$p}/front/generationfield.form.php", ['add' => '1', 'itemtype' => 'Monitor', 'field' => 'contact']);
same(1, countElementsInTable('glpi_plugin_order_generationfields', ['itemtype' => 'Monitor', 'field' => 'contact']), 'POST: mapped field added');
$admin("{$p}/front/preference.form.php", ['update' => '1', 'id' => row(PluginOrderPreference::class, ['users_id' => $me])->getID(), 'users_id' => $me, 'template' => 'other.odt', 'sign' => '']);
same('other.odt', PluginOrderPreference::checkPreferenceTemplateValue($me), 'POST: own preferences saved');
$admin("{$p}/front/surveysupplier.form.php", ['add' => '1', 'plugin_order_orders_id' => $web->getID(), 'suppliers_id' => $supplier->getID(), 'answer1' => 5, 'answer2' => 5, 'answer3' => 5, 'answer4' => 5, 'answer5' => 5, 'comment' => 'web', 'entities_id' => 0]);
same(5.0, (float) $survey->getTotalNotation($web->getID()), 'POST: survey saved');
$admin("{$p}/front/order.form.php", ['purge' => '1', 'id' => $web->getID()]);
same([0, 0], [countElementsInTable('glpi_plugin_order_orders', ['id' => $web->getID()]), count(lines($web->getID()))], 'POST: order purged with its lines');

// Fragments the forms load.
$ajax = [
    ['dropdownReference.php', ['itemtype' => 'Computer', 'fieldname' => 'plugin_order_references_id', 'suppliers_id' => $supplier->getID(), 'entities_id' => 0, 'is_recursive' => 1, 'rand' => 7], 'QA-OR Ref laptop'],
    ['dropdownReference.php', ['reference_id' => $reference->getID(), 'suppliers_id' => $supplier->getID()], '1000.00'],
    ['dropdownSupplier.php', ['suppliers_id' => $supplier->getID(), 'fieldname' => 'contacts_id'], 'QA-OR Contact'],
    ['billactions.php', ['action' => 'bill', 'plugin_order_orders_id' => $part->getID()], 'plugin_order_bills_id'],
    ['inputnumber.php', ['name' => 'quantity', 'data' => '3'], "value='3'"],
    ['linkactions.php', ['action' => 'show_location_by_entity', 'id' => 1, 'entities' => 0], 'id[1][locations_id]'],
    ['linkactions.php', ['action' => 'show_group_by_entity', 'id' => 1, 'entities' => 0, 'multiple' => 1], 'id[1][groups_id]'],
    ['linkactions.php', ['action' => 'show_state_by_entity', 'id' => 1, 'entities' => 0, 'itemtype' => $tablet], 'id[1][states_id]'],
    ['massreception.php', ['plugin_order_orders_id' => $wait->getID(), 'plugin_order_references_id' => 2], 'bulk_reception'],
    ['referencespecifications.php', ['itemtype' => $tablet, 'field' => 'types_id', 'entity_restrict' => 0], 'types_id'],
    ['referencespecifications.php', ['itemtype' => 'Computer', 'field' => 'models_id', 'entity_restrict' => 0], 'models_id'],
    ['referencespecifications.php', ['itemtype' => 'Monitor', 'field' => 'templates_id', 'entity_restrict' => 0], 'templates_id'],
];
foreach ($ajax as [$file, $post, $needle]) {
    $res = $admin("{$p}/ajax/{$file}", $post);
    ok($res['code'] === 200 && str_contains($res['body'], $needle), "ajax/{$file} " . json_encode($post), $res['code'] . ' ' . substr($res['body'], 0, 300));
}
$res = $admin("{$p}/ajax/generationfields.php?itemtype=" . urlencode($tablet));
ok($res['code'] === 200 && str_contains($res['body'], 'custom_imei'), 'ajax/generationfields.php', $res['code']);

// Refusals: another site, and a user without rights on orders.
$n = countElementsInTable('glpi_plugin_order_orders');
if ($glpi12) {
    same(403, $admin("{$p}/front/order.form.php", ['add' => '1', 'num_order' => 'PO-EVIL', 'entities_id' => 0, 'plugin_order_accountsections_id' => 0], 'cross-site')['code'], 'a form posted from another site is refused');
    same($n, countElementsInTable('glpi_plugin_order_orders'), 'and creates nothing');
}
$guest_id = mk(User::class, ['name' => 'qa-or-guest', 'password' => 'Qa-0rder!pass', 'password2' => 'Qa-0rder!pass', '_profiles_id' => 5, '_entities_id' => 0, '_is_recursive' => 1]);
$guest = $browser();
$login($guest, 'qa-or-guest', 'Qa-0rder!pass');
same(403, $guest("{$p}/front/ot.form.php?download=1&doc_id={$ot_id}")['code'], 'OT download needs the order right');
same(403, $guest("{$p}/front/export.php?id={$draft->getID()}&template=example.odt&sign=")['code'], 'ODT export needs its right');
ok(!str_contains($guest("{$p}/front/order.php")['body'], 'PO-1001'), 'no order list without the right');
$tech = $browser();
$login($tech, 'qa-or-recipient', 'Qa-0rder!pass');
same(200, $tech("{$p}/front/order.form.php?id={$draft->getID()}")['code'], 'second profile opens an order');
same(403, $tech("{$p}/front/export.php?id={$draft->getID()}&template=example.odt&sign=")['code'], 'but may not export it');

// Without a header image the public address is a plain "not found".
rename($config->getMailHeaderPath(), $config->getMailHeaderPath() . '.off');
same(404, $anonymous("{$p}/front/mailheader.php")['code'], 'no mail header image: 404');
rename(PluginOrderConfig::getMailHeaderDir() . '/header.png.off', PluginOrderConfig::getMailHeaderDir() . '/header.png');

// ═════════════════════════════════════════════════════════════════════════
section('logs');
// ═════════════════════════════════════════════════════════════════════════
$restore();
foreach ($log_size as $name => $size) {
    clearstatcache();
    $added   = is_file(GLPI_LOG_DIR . "/{$name}") ? (string) file_get_contents(GLPI_LOG_DIR . "/{$name}", false, null, $size) : '';
    $entries = [];
    foreach (preg_split('/^(?=\[\d{4}-\d\d-\d\d)/m', $added, -1, PREG_SPLIT_NO_EMPTY) as $entry) {
        // Two warnings the GLPI 11 line is known for: a relation GLPI skips, and the way it sends the signature.
        if (preg_match('#plugins/order/|plugin_order_|PluginOrder#', $entry) && ($glpi12 || !preg_match('#ecotax_id|front/signature\.php#', $entry))) {
            $entries[preg_replace('/^\[[^\]]+\] /', '', strtok($entry, "\n"))] = true;
        }
    }
    ok($entries === [], "{$name}: nothing about the plugin", array_keys($entries));
}

$n = count($failures);
echo $n === 0 ? "  {$passed} checks passed\n" : "  {$n} of " . ($passed + $n) . " checks failed:\n    - " . implode("\n    - ", $failures) . "\n";
exit($n === 0 ? 0 : 1);

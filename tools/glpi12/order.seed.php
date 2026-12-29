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
 * Fills a GLPI 11 with the GLPI 11 line of the order plugin the way a site
 * would after some months of use. Run by tools/glpi12/upgrade-path.sh before
 * the core upgrade; order.verify.php finds everything again by name.
 *
 *   GLPI_APP=/path/to/glpi-11 php tools/glpi12/order.seed.php
 */

$app = getenv('GLPI_APP') ?: '';
if ($app === '' || !is_file($app . '/vendor/autoload.php')) {
    fwrite(STDERR, "Set GLPI_APP=/path/to/glpi (a GLPI 11 with the plugin installed and active).\n");
    exit(2);
}
chdir($app);
require_once $app . '/vendor/autoload.php';
$kernel = new \Glpi\Kernel\Kernel();
$kernel->boot();
$GLOBALS['kernel'] = $kernel;

use Glpi\Asset\AssetDefinition;
use Glpi\Asset\Capacity\HasDocumentsCapacity;
use Glpi\Asset\Capacity\HasHistoryCapacity;
use Glpi\Asset\Capacity\HasInfocomCapacity;
use Glpi\Asset\CustomFieldDefinition;
use Glpi\Asset\CustomFieldType\StringType;

/** @var DBmysql $DB */
global $DB, $CFG_GLPI;

if (!(new Auth())->login('glpi', 'glpi', true)) {
    fwrite(STDERR, "Cannot log in as glpi/glpi.\n");
    exit(2);
}
Session::changeActiveEntities(0, true);

/** Creates one object and returns its id; anything else ends the seed. */
function mk(string $class, array $input): int
{
    $item = new $class();
    $id   = (int) $item->add($input);
    if ($id <= 0) {
        fwrite(STDERR, "seed: {$class} not created: " . json_encode($input) . "\n"
            . json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? []) . "\n");
        exit(1);
    }
    return $id;
}
function must(mixed $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "seed: {$what}\n" . json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? []) . "\n");
        exit(1);
    }
}
$me  = (int) Session::getLoginUserID();
$day = static fn(int $days): string => date('Y-m-d', strtotime(sprintf('%+d days', $days)));

// ── core objects an order refers to ──────────────────────────────────────
$sub      = mk(Entity::class, ['name' => 'QA-OR Branch', 'entities_id' => 0]);
Session::changeActiveEntities(0, true);
$root     = ['entities_id' => 0, 'is_recursive' => 1];
$supplier = mk(Supplier::class, ['is_active' => 1, 'name' => 'QA-OR Supplier A', 'email' => 'supplier-a@example.org'] + $root);
$supplier2 = mk(Supplier::class, ['is_active' => 1, 'name' => 'QA-OR Supplier B'] + $root);
$contact  = mk(Contact::class, ['name' => 'QA-OR Contact', 'firstname' => 'Ann', 'email' => 'contact@example.org'] + $root);
mk(Contact_Supplier::class, ['contacts_id' => $contact, 'suppliers_id' => $supplier]);
$location = mk(Location::class, ['name' => 'QA-OR Warehouse'] + $root);
$budget   = mk(Budget::class, ['name' => 'QA-OR Budget', 'value' => 5000, 'begin_date' => $day(-300), 'end_date' => $day(300)] + $root);
$budget2  = mk(Budget::class, ['name' => 'QA-OR Budget small', 'value' => 10, 'begin_date' => $day(-300), 'end_date' => $day(300)] + $root);
$group    = mk(Group::class, ['name' => 'QA-OR Buyers', 'is_requester' => 1, 'is_itemgroup' => 1, 'is_manager' => 1] + $root);
$recipient = mk(User::class, ['name' => 'qa-or-recipient', 'realname' => 'Recipient', 'firstname' => 'Ron', 'password' => 'Qa-0rder!pass', 'password2' => 'Qa-0rder!pass',
    '_useremails' => [-1 => 'recipient@example.org'], '_is_default_email' => -1, '_profiles_id' => 6, '_entities_id' => 0, '_is_recursive' => 1]);
mk(Group_User::class, ['groups_id' => $group, 'users_id' => $recipient, 'is_manager' => 1]);
mk(Group_User::class, ['groups_id' => $group, 'users_id' => $me]);
mk(UserEmail::class, ['users_id' => $me, 'email' => 'glpi@example.org', 'is_default' => 1]);
$maker    = mk(Manufacturer::class, ['name' => 'QA-OR Maker']);
$ctype    = mk(ComputerType::class, ['name' => 'QA-OR Laptop']);
$cmodel   = mk(ComputerModel::class, ['name' => 'QA-OR L-1000']);
$mtype    = mk(MonitorType::class, ['name' => 'QA-OR 27 inch']);
$state    = mk(State::class, ['name' => 'QA-OR In stock', 'is_visible_computer' => 1, 'is_visible_monitor' => 1] + $root);
$doccat   = mk(DocumentCategory::class, ['name' => 'QA-OR Purchase documents']);
$tpl      = mk(TicketTemplate::class, ['name' => 'QA-OR Delivery ticket'] + $root);
mk(TicketTemplatePredefinedField::class, ['tickettemplates_id' => $tpl, 'num' => 1, 'value' => 'QA-OR delivered item']);
mk(TicketTemplatePredefinedField::class, ['tickettemplates_id' => $tpl, 'num' => 21, 'value' => 'Prepare the delivered item']);
$monitor_template = mk(Monitor::class, ['name' => 'QA-OR monitor template', 'is_template' => 1, 'template_name' => 'QA-OR monitor template', 'entities_id' => 0,
    'is_recursive' => 1, 'comment' => 'from template', 'monitortypes_id' => $mtype]);
(new Monitor())->update(['id' => $monitor_template, 'name' => '<QA-MON-####>']);

// A custom asset with the plugin's capacity and a custom field.
$definition_id = mk(AssetDefinition::class, [
    'system_name' => 'QaTablet', 'label' => 'QA-OR Tablet', 'is_active' => 1,
    'capacities'  => [
        ['name' => PluginOrderOrderableCapacity::class], ['name' => HasInfocomCapacity::class],
        ['name' => HasDocumentsCapacity::class], ['name' => HasHistoryCapacity::class],
    ],
    'profiles'       => [4 => ALLSTANDARDRIGHT, 6 => READ | UPDATE | CREATE],
    'fields_display' => [],
]);
mk(CustomFieldDefinition::class, ['assets_assetdefinitions_id' => $definition_id, 'system_name' => 'imei', 'label' => 'IMEI', 'type' => StringType::class]);
$definition = new AssetDefinition();
$definition->getFromDB($definition_id);
$tablet = $definition->getAssetClassName();
$_SESSION['glpiactiveprofile'][$tablet::$rightname] = ALLSTANDARDRIGHT;
$ttype  = mk($definition->getAssetTypeClassName(), ['name' => 'QA-OR Rugged']);
$tmodel = mk($definition->getAssetModelClassName(), ['name' => 'QA-OR T-10']);
// The itemtypes of a running GLPI are fixed at boot: say what a new request would.
global $ORDER_TYPES;
in_array($tablet, $ORDER_TYPES, true) || $ORDER_TYPES[] = $tablet;
foreach (['infocom_types', 'document_types', 'asset_types', 'state_types'] as $types) {
    in_array($tablet, $CFG_GLPI[$types], true) || $CFG_GLPI[$types][] = $tablet;
}

// Notifications on, with recipients of every kind the plugin offers.
Config::setConfigurationValues('core', ['use_notifications' => 1, 'notifications_mailing' => 1, 'admin_email' => 'admin@example.org']);
$CFG_GLPI = array_merge($CFG_GLPI, ['use_notifications' => 1, 'notifications_mailing' => 1, 'admin_email' => 'admin@example.org']);
foreach ($DB->request(['FROM' => 'glpi_notifications', 'WHERE' => ['itemtype' => 'PluginOrderOrder']]) as $n) {
    foreach ([30, 31, 32, 33, 34, 36, 37] as $target) { // author, group, recipient, …, supplier, contact
        if (countElementsInTable('glpi_notificationtargets', ['notifications_id' => $n['id'], 'type' => 1, 'items_id' => $target]) === 0) {
            mk(NotificationTarget::class, ['notifications_id' => $n['id'], 'type' => 1, 'items_id' => $target]);
        }
    }
}

// ── the plugin's dropdowns ───────────────────────────────────────────────
$tax      = new PluginOrderOrderTax();
must($tax->getFromDBByCrit(['name' => '20']), 'the 20 % tax of the install');
$tax20    = $tax->getID();
$tax8     = mk(PluginOrderOrderTax::class, ['name' => '8', 'comment' => 'reduced rate']);
$payment  = mk(PluginOrderOrderPayment::class, ['name' => 'QA-OR 30 days net']);
$section  = mk(PluginOrderAccountsection::class, ['name' => 'QA-OR 215000', 'comment' => 'fixed assets']);
$nature   = mk(PluginOrderAnalyticnature::class, ['name' => 'QA-OR Store IT']);
$btype    = mk(PluginOrderBillType::class, ['name' => 'QA-OR Purchase invoice']);
$otype    = mk(PluginOrderOrdertype::class, ['name' => 'QA-OR Hardware']);
$dstate   = mk(PluginOrderDeliverystate::class, ['name' => 'QA-OR Complete']);
$othertype = mk(PluginOrderOthertype::class, ['name' => 'QA-OR Accessory']);
$other    = mk(PluginOrderOther::class, ['name' => 'QA-OR Bag', 'entities_id' => 0, 'plugin_order_othertypes_id' => $othertype]);
mk(PluginOrderBillState::class, ['name' => 'QA-OR Disputed']);
mk(PluginOrderOrderState::class, ['name' => 'QA-OR On hold']);

// ── configuration, away from its defaults ────────────────────────────────
$config = new PluginOrderConfig();
must($config->update([
    'id' => 1, 'use_validation' => 1, 'use_supplier_satisfaction' => 1, 'use_supplier_informations' => 1, 'use_supplier_infos' => 1,
    'generate_order_pdf' => 1, 'copy_documents' => 1, 'default_taxes' => $tax20, 'generate_assets' => 0,
    'generated_name' => 'QA-OR-', 'generated_serial' => 'QASN-', 'generated_otherserial' => 'QAINV-', 'default_asset_states_id' => $state,
    'tickettemplates_id_delivery' => $tpl, 'order_analyticnature_display' => 1, 'order_analyticnature_mandatory' => 0,
    'order_accountsection_display' => 1, 'order_accountsection_mandatory' => 0, 'shoudbedelivered_color' => '#ff9900',
    'documentcategories_id' => $doccat, 'groups_id_author' => $group, 'groups_id_recipient' => $group, 'users_id_recipient' => $recipient,
    'add_location' => 1, 'add_bill_details' => 1, 'add_immobilization_number' => 1, 'hide_inactive_budgets' => 1, 'rename_documents' => 1,
    'transmit_budget_change' => 1, 'use_free_reference' => 1, 'not_invoiced_reminder_days' => '30, 60', 'not_invoiced_reminder_emails' => 'buyers@example.org',
]), 'configuration');
$png = GLPI_TMP_DIR . '/qa-order-header.png';
$img = imagecreatetruecolor(120, 30);
imagefilledrectangle($img, 0, 0, 119, 29, imagecolorallocate($img, 0, 90, 160));
imagepng($img, $png);
$_FILES['mail_header_file'] = ['name' => 'header.png', 'tmp_name' => $png, 'error' => UPLOAD_ERR_OK, 'size' => filesize($png), 'type' => 'image/png'];
must($config->update(['id' => 1]), 'mail header');
unset($_FILES['mail_header_file']);
PluginOrderConfig::getConfig(true);
$prefix_input = ['documentcategories_id' => $doccat, 'documentcategories_prefix' => 'ZAK'];
$prefix = new PluginOrderDocumentCategory();
must($prefix->getFromDBByCrit(['documentcategories_id' => $doccat]) ? $prefix->update($prefix_input + ['id' => $prefix->getID()]) : $prefix->add($prefix_input), 'document prefix');
mk(PluginOrderGenerationField::class, ['itemtype' => $tablet, 'field' => 'custom_imei']);
mk(PluginOrderGenerationField::class, ['itemtype' => 'Computer', 'field' => 'contact']);

// Rights on a second profile (Technician), ODT model and signature of the user.
$right = new ProfileRight();
foreach (['plugin_order_order' => READ | CREATE | UPDATE | PluginOrderOrder::RIGHT_DELIVERY, 'plugin_order_reference' => READ, 'plugin_order_bill' => READ | UPDATE] as $name => $value) {
    if ($right->getFromDBByCrit(['profiles_id' => 6, 'name' => $name])) {
        $right->update(['id' => $right->getID(), 'rights' => $value]);
    } else {
        mk(ProfileRight::class, ['profiles_id' => 6, 'name' => $name, 'rights' => $value]);
    }
}
copy(PLUGIN_ORDER_DIR . '/templates/example.odt', PLUGIN_ORDER_TEMPLATE_DIR . 'example.odt');
copy(GLPI_DOC_DIR . '/_plugins/order/mailheader/header.png', PLUGIN_ORDER_SIGNATURE_DIR . 'glpi.png');
mk(PluginOrderPreference::class, ['users_id' => $me, 'template' => 'example.odt', 'sign' => 'glpi.png']);

// ── product references with their suppliers ───────────────────────────────
$reference = static function (string $name, string $itemtype, array $more, float $price) use ($root, $maker, $supplier, $supplier2): int {
    $id = mk(PluginOrderReference::class, $more + ['name' => $name, 'itemtype' => $itemtype, 'manufacturers_id' => $maker, 'is_active' => 1,
        'manufacturers_reference' => 'MF-' . substr(md5($name), 0, 6)] + $root);
    mk(PluginOrderReference_Supplier::class, ['plugin_order_references_id' => $id, 'suppliers_id' => $supplier, 'price_taxfree' => $price, 'reference_code' => 'A-' . $id] + $root);
    mk(PluginOrderReference_Supplier::class, ['plugin_order_references_id' => $id, 'suppliers_id' => $supplier2, 'price_taxfree' => $price * 1.1, 'reference_code' => 'B-' . $id] + $root);
    return $id;
};
$r_pc    = $reference('QA-OR Ref laptop', 'Computer', ['types_id' => $ctype, 'models_id' => $cmodel, 'ecotax_price' => 1.25, 'comment' => 'standard laptop'], 1000);
$r_mon   = $reference('QA-OR Ref monitor', 'Monitor', ['types_id' => $mtype, 'templates_id' => $monitor_template], 199.99);
$r_tab   = $reference('QA-OR Ref tablet', $tablet, ['types_id' => $ttype, 'models_id' => $tmodel], 450.5);
$r_other = $reference('QA-OR Ref bag', 'PluginOrderOther', ['types_id' => $othertype], 25);
$r_lic   = $reference('QA-OR Ref licence', 'SoftwareLicense', [], 80);
$r_cons  = $reference('QA-OR Ref paper', 'ConsumableItem', [], 4.2);
$r_cart  = $reference('QA-OR Ref toner', 'CartridgeItem', [], 60);
$r_contr = $reference('QA-OR Ref contract', 'Contract', [], 300);
$r_trash = $reference('QA-OR Ref withdrawn', 'Computer', ['types_id' => $ctype, 'is_active' => 0], 1);
(new PluginOrderReference())->delete(['id' => $r_trash]);

// ── orders in every state ────────────────────────────────────────────────
$states = new PluginOrderConfig();
$order  = static function (string $num, array $more = []) use ($root, $supplier, $contact, $location, $budget, $payment, $section, $otype, $tax20, $tax8, $group, $recipient, $me, $day): int {
    return mk(PluginOrderOrder::class, $more + ['name' => "QA-OR {$num}", 'num_order' => $num, 'suppliers_id' => $supplier, 'contacts_id' => $contact,
        'locations_id' => $location, 'budgets_id' => $budget, 'plugin_order_orderpayments_id' => $payment, 'plugin_order_accountsections_id' => $section,
        'plugin_order_ordertypes_id' => $otype, 'plugin_order_ordertaxes_id' => $tax20, 'plugin_order_ordertaxes_ecotax_id' => $tax8, 'ecotax_price' => 1.5,
        'port_price' => 12.5, 'order_date' => $day(-10), 'duedate' => $day(20), 'users_id' => $me, 'groups_id' => $group, 'users_id_delivery' => $recipient,
        'groups_id_delivery' => $group, 'comment' => "comment <b>of</b> {$num}", 'plugin_order_orderstates_id' => PluginOrderOrderState::DRAFT] + $root);
};
$lines = static function (int $orders_id, int $ref, string $itemtype, int $quantity, float $price, float $discount, int $tax) use ($nature): void {
    $before = countElementsInTable('glpi_plugin_order_orders_items', ['plugin_order_orders_id' => $orders_id]);
    (new PluginOrderOrder_Item())->addDetails($ref, $itemtype, $orders_id, $quantity, $price, $discount, $tax, $nature);
    must(countElementsInTable('glpi_plugin_order_orders_items', ['plugin_order_orders_id' => $orders_id]) === $before + $quantity, "lines of {$itemtype}");
};
$status = static function (int $orders_id, int $status, string $comment = ''): void {
    $o = new PluginOrderOrder();
    must($o->getFromDB($orders_id) && $o->updateOrderStatus($orders_id, $status, $comment), "status {$status}");
};
$items = static function (int $orders_id, string $itemtype) use ($DB): array {
    return array_values(array_map('intval', array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_plugin_order_orders_items',
        'WHERE' => ['plugin_order_orders_id' => $orders_id, 'itemtype' => $itemtype], 'ORDER' => 'id'])), 'id')));
};
$receive = static function (int $orders_id, int $ref, int $number) use ($dstate, $day): void {
    (new PluginOrderReception())->updateBulkReceptionStatus(['plugin_order_orders_id' => $orders_id, 'plugin_order_references_id' => $ref, 'number_reception' => $number,
        'delivery_date' => $day(-2), 'delivery_number' => 'DN-' . $orders_id, 'plugin_order_deliverystates_id' => $dstate]);
};
$generate = static function (int $orders_id, int $ref, string $itemtype, array $ids, array $extra = []) use ($location, $group, $state): array {
    $rows = [];
    foreach ($ids as $n => $id) {
        $rows[] = ['id' => $id, 'itemtype' => $itemtype, 'entities_id' => 0, 'name' => "QA-OR-{$itemtype}-{$n}", 'serial' => "QASN-{$orders_id}-{$id}",
            'otherserial' => "QAINV-{$id}", 'locations_id' => $location, 'groups_id' => $group, 'states_id' => $state, 'immo_number' => "IMMO-{$id}",
            'extra' => array_map(static fn($v) => sprintf($v, $id), $extra)];
    }
    $new = (new PluginOrderLink())->generateNewItem(['plugin_order_orders_id' => $orders_id, 'plugin_order_references_id' => $ref, 'id' => $rows]);
    must(count(array_filter($new)) === count($ids), "assets of {$itemtype}");
    return $new;
};

// 1: a draft with a free reference, quotes of two suppliers and a line without VAT.
$o_draft = $order('PO-1001');
$lines($o_draft, $r_pc, 'Computer', 3, 1000, 10, $tax20);
$lines($o_draft, $r_other, 'PluginOrderOther', 2, 25, 0, $tax8);
$free = mk(PluginOrderReferenceFree::class, ['name' => 'QA-OR Free desk <b>oak</b>', 'plugin_order_orders_id' => $o_draft, 'manufacturers_id' => $maker, 'itemtype' => 'PluginOrderReferenceFree', 'entities_id' => 0]);
$lines($o_draft, $free, 'PluginOrderReferenceFree', 1, 77.7, 0, $tax8);
mk(PluginOrderOrder_Supplier::class, ['plugin_order_orders_id' => $o_draft, 'suppliers_id' => $supplier, 'num_quote' => 'Q-77', 'num_order' => 'SO-77', 'entities_id' => 0, 'is_recursive' => 1]);

// 2: waiting for approval.
$o_wait = $order('PO-1002');
$lines($o_wait, $r_mon, 'Monitor', 2, 199.99, 0, $tax20);
$status($o_wait, PluginOrderOrderState::WAITING_FOR_APPROVAL, 'please approve');
// One line belongs to the branch (massive action "transfer" of a line).
must((new PluginOrderOrder_Item())->update(['id' => $items($o_wait, 'Monitor')[1], 'entities_id' => $sub]), 'line of the branch');

// 3: approved and partly delivered, with generated assets (one custom asset,
//    one from a template) and a second bill still to come.
$o_part = $order('PO-1003', ['port_price' => 0]);
$lines($o_part, $r_pc, 'Computer', 3, 1000, 5, $tax20);
$lines($o_part, $r_mon, 'Monitor', 2, 199.99, 0, $tax8);
$lines($o_part, $r_tab, $tablet, 2, 450.5, 0, $tax20);
$status($o_part, PluginOrderOrderState::VALIDATED, 'go');
$receive($o_part, $r_pc, 2);
$receive($o_part, $r_mon, 1);
$receive($o_part, $r_tab, 1);
$generate($o_part, $r_pc, 'Computer', array_slice($items($o_part, 'Computer'), 0, 1), ['contact' => 'pc-user-%d']);
$generate($o_part, $r_mon, 'Monitor', array_slice($items($o_part, 'Monitor'), 0, 1));
$generate($o_part, $r_tab, $tablet, array_slice($items($o_part, $tablet), 0, 1), ['custom_imei' => '3569000%d']);

// 4: licence, consumables, cartridges and a contract: linked, not generated.
$o_stock = $order('PO-1004', ['suppliers_id' => $supplier2]);
$lines($o_stock, $r_lic, 'SoftwareLicense', 3, 80, 0, $tax20);
$lines($o_stock, $r_cons, 'ConsumableItem', 2, 4.2, 0, $tax20);
$lines($o_stock, $r_cart, 'CartridgeItem', 1, 60, 0, $tax20);
$lines($o_stock, $r_contr, 'Contract', 1, 300, 0, $tax20);
$status($o_stock, PluginOrderOrderState::VALIDATED, 'go');
foreach ([[$r_lic, 3], [$r_cons, 2], [$r_cart, 1], [$r_contr, 1]] as [$ref, $n]) {
    $receive($o_stock, $ref, $n);
}
$software   = mk(Software::class, ['name' => 'QA-OR Software'] + $root);
$licence    = mk(SoftwareLicense::class, ['name' => 'QA-OR Licence', 'softwares_id' => $software, 'number' => 0] + $root);
$consumable = mk(ConsumableItem::class, ['name' => 'QA-OR Paper A4'] + $root);
$cartridge  = mk(CartridgeItem::class, ['name' => 'QA-OR Toner'] + $root);
$contract   = mk(Contract::class, ['name' => 'QA-OR Service contract', 'num' => 'C-1'] + $root);
$link       = new PluginOrderLink();
$link->createLinkWithItem($items($o_stock, 'SoftwareLicense')[0], $licence, 'SoftwareLicense', $o_stock);
$link->createLinkWithItem($items($o_stock, 'ConsumableItem')[0], $consumable, 'ConsumableItem', $o_stock);
$link->createLinkWithItem($items($o_stock, 'CartridgeItem')[0], $cartridge, 'CartridgeItem', $o_stock);
$link->createLinkWithItem($items($o_stock, 'Contract')[0], $contract, 'Contract', $o_stock);
mk(PluginOrderSurveySupplier::class, ['plugin_order_orders_id' => $o_stock, 'suppliers_id' => $supplier2, 'answer1' => 4, 'answer2' => 3, 'answer3' => 5, 'answer4' => 1, 'answer5' => 2,
    'comment' => 'late but friendly', 'entities_id' => 0, 'is_recursive' => 1]);

// 5: delivered and invoiced, with an OT document, an archived bill and a survey.
$o_paid = $order('PO-1005');
$lines($o_paid, $r_pc, 'Computer', 2, 950, 0, $tax20);
$lines($o_paid, $r_other, 'PluginOrderOther', 1, 25, 0, $tax8);
$status($o_paid, PluginOrderOrderState::VALIDATED, 'go');
$receive($o_paid, $r_pc, 2);
$receive($o_paid, $r_other, 1);
$generate($o_paid, $r_pc, 'Computer', $items($o_paid, 'Computer'), ['contact' => 'paid-%d']);
$ot  = new PluginOrderOt();
$old = $ot->processAction($o_paid, PluginOrderOt::extractParams(['invoice_number' => 'FV/1/2026', 'cost_center' => 'MPK-1']));
must($old && $old['doc_id'] && $old['bill_id'], 'first OT document');
$new = $ot->processAction($o_paid, PluginOrderOt::extractParams(['invoice_number' => 'FV/2/2026', 'cost_center' => 'MPK-2', 'ot_num_order' => 'OT-5', 'date_usage' => $day(-1), 'ot_serial_source' => 'contact']));
must($new && $new['doc_id'] && $new['bill_id'], 'second OT document');
mk(PluginOrderSurveySupplier::class, ['plugin_order_orders_id' => $o_paid, 'suppliers_id' => $supplier, 'answer1' => 5, 'answer2' => 4, 'answer3' => 4, 'answer4' => 3, 'answer5' => 4, 'entities_id' => 0, 'is_recursive' => 1]);

// A bill entered by hand on part of order 3.
$bill = mk(PluginOrderBill::class, ['name' => 'QA-OR Bill', 'number' => 'FV/3/2026', 'billdate' => $day(-1) . ' 00:00:00', 'value' => 950, 'plugin_order_billtypes_id' => $btype,
    'plugin_order_billstates_id' => PluginOrderBillState::NOTPAID, 'suppliers_id' => $supplier, 'plugin_order_orders_id' => $o_part, 'comment' => 'partial'] + $root);
(new PluginOrderOrder_Item())->update(['id' => $items($o_part, 'Computer')[0], 'plugin_order_bills_id' => $bill, 'plugin_order_billstates_id' => PluginOrderBillState::NOTPAID]);

// 6: overdue and old enough for both reminders, over a small budget; 7: cancelled;
// 8: in the trash; 9: a template; 10: in the other entity.
$o_late = $order('PO-1006', ['order_date' => $day(-70), 'duedate' => $day(-20), 'budgets_id' => $budget2]);
$lines($o_late, $r_pc, 'Computer', 1, 1000, 0, $tax20);
$status($o_late, PluginOrderOrderState::VALIDATED, 'go');
$o_cancel = $order('PO-1007');
$lines($o_cancel, $r_pc, 'Computer', 1, 1000, 0, $tax20);
$status($o_cancel, PluginOrderOrderState::CANCELED, 'not needed any more');
$o_trash = $order('PO-1008');
(new PluginOrderOrder())->delete(['id' => $o_trash]);
$order('PO-TPL', ['is_template' => 1, 'template_name' => 'QA-OR order template', 'order_date' => null, 'duedate' => null]);
$o_sub = $order('PO-1010', ['entities_id' => $sub, 'is_recursive' => 0]);
$lines($o_sub, $r_mon, 'Monitor', 1, 199.99, 0, $tax20);

// A document, a note and history on an order.
$file = GLPI_TMP_DIR . '/qa-order-offer.txt';
file_put_contents($file, "Offer Q-77\n");
$doc = mk(Document::class, ['name' => 'QA-OR Offer', '_filename' => ['qa-order-offer.txt'], 'documentcategories_id' => $doccat, 'itemtype' => 'PluginOrderOrder', 'items_id' => $o_draft, 'entities_id' => 0, 'is_recursive' => 1]);
mk(Notepad::class, ['itemtype' => 'PluginOrderOrder', 'items_id' => $o_draft, 'content' => 'QA-OR note']);
(new PluginOrderOrder())->update(['id' => $o_draft, 'comment' => 'changed <b>comment</b>']);
// A ticket about an order (the plugin puts orders into a ticket's item list).
$ticket = mk(Ticket::class, ['name' => 'QA-OR Where is my order?', 'content' => 'PO-1003', 'entities_id' => 0, '_users_id_requester' => $me]);
mk(Item_Ticket::class, ['tickets_id' => $ticket, 'itemtype' => 'PluginOrderOrder', 'items_id' => $o_part]);

// The automatic actions as on a running site, with settings of the administrator.
$cron = new CronTask();
foreach (['notInvoicedReminder' => ['frequency' => 43200], 'computeLateOrders' => ['frequency' => 3600, 'mode' => CronTask::MODE_INTERNAL]] as $name => $input) {
    must($cron->getFromDBbyName('PluginOrderOrder', $name) && $cron->update($input + ['id' => $cron->getID()]), "automatic action {$name}");
}
must($cron->getFromDBbyName('PluginOrderOrder', 'notInvoicedReminder') && PluginOrderOrder::cronNotInvoicedReminder($cron) === 1, 'reminders of the overdue order');
foreach ([['PluginOrderOrder', 3], ['PluginOrderReference', 3], ['PluginOrderBill', 3]] as [$itemtype, $num]) {
    if (countElementsInTable('glpi_displaypreferences', ['itemtype' => $itemtype, 'num' => $num, 'users_id' => $me]) === 0) {
        mk(DisplayPreference::class, ['itemtype' => $itemtype, 'num' => $num, 'rank' => 1, 'users_id' => $me]);
    }
}

$count = static fn(string $table): int => countElementsInTable($table);
printf(
    "seeded: %d orders, %d order lines, %d references, %d bills, %d reminders, %d queued mails\n",
    $count('glpi_plugin_order_orders'),
    $count('glpi_plugin_order_orders_items'),
    $count('glpi_plugin_order_references'),
    $count('glpi_plugin_order_bills'),
    $count('glpi_plugin_order_orders_reminders'),
    $count('glpi_queuednotifications'),
);

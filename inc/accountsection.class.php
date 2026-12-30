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



class PluginOrderAccountsection extends CommonDropdown
{
    public static string $rightname   = 'plugin_order_order';

    public static function getTypeName($nb = 0)
    {

        return __s("Account section", "order");
    }

    /**
     * Is an account section required on every order?
     *
     * Then a section in use may only be replaced, never blanked: the order refuses
     * an empty section (PluginOrderOrder::prepareInputForUpdate()) and would keep
     * the id of the deleted one.
     */
    private function isMandatoryOnOrders(): bool
    {
        $config = PluginOrderConfig::getConfig();

        return $config->isAccountSectionDisplayed() && $config->isAccountSectionMandatory();
    }

    public function showDeleteConfirmForm()
    {
        // Leaves out GLPI's choice to blank all uses of the section
        $this->must_be_replace = $this->isMandatoryOnOrders();

        return parent::showDeleteConfirmForm();
    }

    public function pre_deleteItem()
    {
        // Also covers the massive action, which never asks for a replacement
        if (
            (int) ($this->input['_replace_by'] ?? 0) <= 0
            && $this->isMandatoryOnOrders()
            && $this->isUsed()
        ) {
            Session::addMessageAfterRedirect(__s("An account section is mandatory !", "order"), false, ERROR);
            return false;
        }

        return parent::pre_deleteItem();
    }

    public static function install(Migration $migration)
    {
        /** @var DBmysql $DB */
        global $DB;

        $default_charset = DBConnection::getDefaultCharset();
        $default_collation = DBConnection::getDefaultCollation();
        $default_key_sign = DBConnection::getDefaultPrimaryKeySignOption();

        $table = getTableForItemType(self::class);
        if (!$DB->tableExists($table)) {
            $migration->displayMessage('Installing ' . $table);

            $query = "CREATE TABLE IF NOT EXISTS `glpi_plugin_order_accountsections` (
                    `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
                    `name` varchar(255) DEFAULT NULL,
                    `comment` text,
                    PRIMARY KEY (`id`),
                    KEY `name` (`name`)
                  ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC;";
            $DB->doQuery($query);
        }
    }

    public static function uninstall()
    {
        /** @var DBmysql $DB */
        global $DB;

        $DB->doQuery("DROP TABLE IF EXISTS `" . getTableForItemType(self::class) . "`");
    }
}

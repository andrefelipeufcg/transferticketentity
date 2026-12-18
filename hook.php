<?php

/**
 -------------------------------------------------------------------------
 LICENSE

 This file is part of Transferticketentity plugin for GLPI.

 Transferticketentity is free software: you can redistribute it and/or modify
 it under the terms of the GNU Affero General Public License as published by
 the Free Software Foundation, either version 3 of the License, or
 (at your option) any later version.

 Transferticketentity is distributed in the hope that it will be useful,
 but WITHOUT ANY WARRANTY; without even the implied warranty of
 MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 GNU Affero General Public License for more details.

 You should have received a copy of the GNU Affero General Public License
 along with Reports. If not, see <http://www.gnu.org/licenses/>.

 @category  Ticket
 @package   Transferticketentity
 @author    Yannick Comba <y.comba@maine-et-loire.fr>
 @copyright 2015-2023 Département de Maine et Loire plugin team
 @license   AGPL License 3.0 or (at your option) any later version
            https://www.gnu.org/licenses/gpl-3.0.html
 @link      https://github.com/departement-maine-et-loire/
 --------------------------------------------------------------------------
*/

use GlpiPlugin\Transferticketentity\Profile;

function plugin_transferticketentity_profile_right_saved($item): void
{
    static $messageAdded = false;
    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);

    if (
        $messageAdded
        || str_ends_with((string) $requestPath, '/config.ajax.php')
        || !($item instanceof ProfileRight)
        || !in_array($item->fields['name'] ?? '', [
            'plugin_transferticketentity_use',
            'plugin_transferticketentity_bypass',
        ], true)
    ) {
        return;
    }

    $messageAdded = true;
    Session::addMessageAfterRedirect(
        __('Profile permissions successfully updated.', 'transferticketentity'),
        true,
        INFO
    );
}

/**
 * Install hook
 *
 * @return boolean
 */
function plugin_transferticketentity_install()
{
    global $DB;

    $default_charset = DBConnection::getDefaultCharset();
    $default_collation = DBConnection::getDefaultCollation();
    $default_key_sign = DBConnection::getDefaultPrimaryKeySignOption();

    if (!$DB->TableExists("glpi_plugin_transferticketentity_entities_settings")) {
        $query = "CREATE TABLE `glpi_plugin_transferticketentity_entities_settings` (
            `id` int {$default_key_sign} NOT NULL auto_increment,
            `entities_id` int {$default_key_sign} NOT NULL,
            `allow_entity_only_transfer` BOOLEAN NOT NULL DEFAULT 0,
            `justification_transfer` BOOLEAN NOT NULL DEFAULT 0,
            `allow_transfer` BOOLEAN NOT NULL DEFAULT 0,
            `keep_category` BOOLEAN NOT NULL DEFAULT 0,
            `itilcategories_id` INT {$default_key_sign},
            `groups_id` INT {$default_key_sign} NOT NULL DEFAULT 0,
            `keep_sla` BOOLEAN NOT NULL DEFAULT 1,
            `allow_category` BOOLEAN NOT NULL DEFAULT 0,
            `allow_group` BOOLEAN NOT NULL DEFAULT 0,
            PRIMARY KEY  (`id`),
            UNIQUE KEY `unicity` (`entities_id`),
            KEY `itilcategories_id` (`itilcategories_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC;";

        $DB->doQuery($query);
    }

    // Uma linha de configuração por entidade: mantém a mais antiga, que é a lida na transferência.
    $seenEntities = [];
    foreach ($DB->request([
        'SELECT' => ['id', 'entities_id'],
        'FROM' => 'glpi_plugin_transferticketentity_entities_settings',
        'ORDER' => 'id',
    ]) as $row) {
        if (isset($seenEntities[$row['entities_id']])) {
            $DB->delete('glpi_plugin_transferticketentity_entities_settings', ['id' => $row['id']]);
        }
        $seenEntities[$row['entities_id']] = true;
    }

    $migration = new Migration(PLUGIN_TRANSFERTICKETENTITY_VERSION);
    $migration->dropKey('glpi_plugin_transferticketentity_entities_settings', 'entities_id');
    $migration->addKey('glpi_plugin_transferticketentity_entities_settings', 'entities_id', 'unicity', 'UNIQUE');

    foreach (['allow_category', 'allow_group'] as $field) {
        $migration->addField('glpi_plugin_transferticketentity_entities_settings', $field, 'bool', ['value' => 0]);
    }

    // Default group assigned to transferred tickets, 0 means no default group
    $migration->addField(
        'glpi_plugin_transferticketentity_entities_settings',
        'groups_id',
        'fkey',
        ['after' => 'itilcategories_id']
    );

    $migration->addField(
        'glpi_plugin_transferticketentity_entities_settings',
        'keep_sla',
        'bool',
        ['after' => 'groups_id', 'value' => 1]
    );

    // GLPI does not use foreign keys, they were preventing entities and categories deletion
    $migration->dropForeignKeyContraint(
        'glpi_plugin_transferticketentity_entities_settings',
        'glpi_plugin_transferticketentity_entities_settings_ibfk_1'
    );
    $migration->dropForeignKeyContraint(
        'glpi_plugin_transferticketentity_entities_settings',
        'glpi_plugin_transferticketentity_entities_settings_ibfk_2'
    );

    foreach (Profile::getAllRights() as $right) {
        $migration->addRight($right['field'], key($right['rights']), [Config::$rightname => UPDATE]);
    }

    $migration->executeMigration();

    return true;
}

/**
 * Uninstall hook
 *
 * @return boolean
 */
function plugin_transferticketentity_uninstall()
{
    global $DB;

    ProfileRight::deleteProfileRights(array_map(fn($right) => $right['field'], Profile::getAllRights()));

    $DB->dropTable('glpi_plugin_transferticketentity_entities_settings', true);
    Config::deleteConfigurationValues('transferticketentity', [
        'assigned_group_id',
        'last_applied_entities',
        'last_applied_profiles',
        'last_applied_groups',
        'transfer_display_mode',
    ]);

    return true;
}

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

namespace GlpiPlugin\Transferticketentity;

use CommonDBTM;
use CommonGLPI;
use Dropdown;
use Entity as GlpiEntity;
use Glpi\Application\View\TemplateRenderer;
use Html;
use ITILCategory;
use Session;
use Ticket as GlpiTicket;

class Ticket extends CommonDBTM
{
    public static function getIcon(): string
    {
        return 'ti ti-transfer';
    }

    /**
     * If the profile is authorised, add an extra tab
     *
     * @param CommonGLPI $item Ticket
     * @param int $withtemplate 0
     *
     * @return "Entity ticket transfer"
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof GlpiTicket
            && $item->getField('id')
            && Settings::getTransferDisplayMode() === 'tab'
            && Profile::hasTransferRight('plugin_transferticketentity_use')) {
            return self::createTabEntry(__s("Transfer Ticket Entity", "transferticketentity"));
        }

        return '';
    }

    /**
     * If we are on tickets, an additional tab is displayed
     *
     * @param CommonGLPI $item Ticket
     * @param int $tabnum 1
     * @param int $withtemplate 0
     *
     * @return true
     */
    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof GlpiTicket && Settings::getTransferDisplayMode() === 'tab') {
            self::showFormTicket($item->getID());
        }

        return true;
    }

    public static function getTimelineActions(array $params): array
    {
        $ticket = $params['item'] ?? null;
        if (!$ticket instanceof GlpiTicket
            || $ticket->isNewItem()
            || Settings::getTransferDisplayMode() !== 'timeline'
            || !Profile::hasTransferRight('plugin_transferticketentity_use')) {
            return [];
        }

        $followup = new \ITILFollowup();
        $followup->getEmpty();
        $followup->fields['itemtype'] = $ticket->getType();
        $followup->fields['items_id'] = $ticket->getID();
        $followupInput = [$ticket::getForeignKeyField() => $ticket->getID()];

        // Mirror GLPI's Answer availability without recursively calling getTimelineItemtypes().
        $canAnswer = ($followup->can(-1, CREATE, $followupInput)
            && !in_array($ticket->fields['status'], array_merge(
                $ticket::getSolvedStatusArray(),
                $ticket::getClosedStatusArray()
            ), true)) || isset($_GET['_openfollowup']);

        if (!$canAnswer) {
            return [];
        }

        return [
            'transferticketentity' => [
                'type' => 'TransferticketentityTransfer',
                'class' => 'TransferticketentityTransfer',
                'icon' => self::getIcon(),
                'label' => __('Transfer'),
                'short_label' => __('Transfer'),
                'template' => '@transferticketentity/timeline_transfer.html.twig',
                'item' => new self(),
                'hide_in_menu' => false,
            ],
        ];
    }

    /**
     * Get all the entities which aren't the current entity with their rights
     *
     * @param $ticket
     * @return array
     */
    public static function getEntitiesRights($ticket): array
    {
        global $DB;

        $result = $DB->request([
            'SELECT' => ['E.id', 'E.entities_id', 'E.name', 'TES.allow_entity_only_transfer', 'TES.justification_transfer', 'TES.allow_transfer'],
            'FROM' => 'glpi_entities AS E',
            'LEFT JOIN' => ['glpi_plugin_transferticketentity_entities_settings AS TES' => ['FKEY' => ['E' => 'id', 'TES' => 'entities_id']]],
            'WHERE' => ['NOT' => ['E.id' => $ticket->getEntityID()]],
            'GROUPBY' => 'E.id',
            'ORDER' => 'E.name ASC',
        ]);

        return iterator_to_array($result, false);
    }

    /**
     * Return parent's entity name
     *
     * @param $parent_id
     * @return string
     */
    public static function searchParentEntityName($parent_id): string
    {
        $parent_entity = new GlpiEntity();
        $parent_entity->getFromDB($parent_id);

        return $parent_entity->fields['completename'];
    }

    public static function addStyleSheetAndScript()
    {
        echo Html::css("/plugins/transferticketentity/css/style.css");
        echo Html::script("/plugins/transferticketentity/js/script.js");
    }

    /**
     * Display the ticket transfer form
     *
     * @param $ticket_id
     * @return void
     */
    public static function showFormTicket($ticket_id): void
    {
        if (!Profile::hasTransferRight('plugin_transferticketentity_use')) {
            return;
        }

        $ticket = new GlpiTicket();
        if (!$ticket->getFromDB($ticket_id) || !$ticket->canViewItem()) {
            return;
        }

        $entitiesRights = self::getEntitiesRights($ticket);

        if (!Session::haveRight('ticket', UPDATE)) {
            echo '<div class="alert alert-warning">' . htmlspecialchars(
                __("You don't have right to update tickets. Please contact your administrator.", 'transferticketentity'),
                ENT_QUOTES,
                'UTF-8'
            ) . '</div>';
            return;
        }
        if (array_filter($entitiesRights, fn($entityRight) => $entityRight['allow_transfer'] == 1) === []) {
            echo '<div class="alert alert-warning">' . htmlspecialchars(
                __('No entity available found, transfer impossible.', 'transferticketentity'),
                ENT_QUOTES,
                'UTF-8'
            ) . '</div>';
            return;
        }

        // Check if ticket is solved or closed
        if ($ticket->isSolved(true)) {
            echo '<div class="alert alert-warning">' . htmlspecialchars(
                __('Unauthorized transfer on solved or closed ticket.', 'transferticketentity'),
                ENT_QUOTES,
                'UTF-8'
            ) . '</div>';
            return;
        }

        $entityGroups = [];
        $parentNames = [];
        foreach ($entitiesRights as $entityRight) {
            if ($entityRight['allow_transfer']) {
                if ($entityRight['entities_id'] === null) {
                    $entityGroups[__('No previous entity', 'transferticketentity')][$entityRight['id']] = $entityRight['name'];
                } else {
                    $searchParentEntityName = $parentNames[$entityRight['entities_id']] ??= self::searchParentEntityName($entityRight['entities_id']);
                    $entityGroups[$searchParentEntityName][$entityRight['id']] = $entityRight['name'];
                }
            }
        }
        ksort($entityGroups, SORT_NATURAL | SORT_FLAG_CASE);
        $entityDropdownValues = ['-1' => Dropdown::EMPTY_VALUE] + $entityGroups;

        $category = new ITILCategory();
        $categoryId = (int) $ticket->fields['itilcategories_id'];
        $currentCategoryName = $categoryId > 0 && $category->getFromDB($categoryId)
            ? ($category->fields['completename'] ?: $category->fields['name'])
            : ($categoryId > 0 ? '#' . $categoryId : '');

        $scriptVersion = hash_file('sha256', dirname(__DIR__) . '/public/js/ticketTransfer.js');
        if ($scriptVersion === false) {
            throw new \RuntimeException('Unable to read the ticket transfer script.');
        }

        TemplateRenderer::getInstance()->display('@transferticketentity/ticket_transfer.html.twig', [
            'item' => $ticket,
            'form_path' => self::getFormURL(),
            'entityDropdownValues' => $entityDropdownValues,
            'currentCategoryName' => $currentCategoryName,
            'ticketTransferScriptVersion' => $scriptVersion,
            'canedit' => true,
        ]);
    }
}

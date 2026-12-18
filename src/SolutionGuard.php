<?php

namespace GlpiPlugin\Transferticketentity;

use ITILSolution;
use Session;
use Ticket;

final class SolutionGuard
{
    public static function warnings(Ticket $ticket, array $input = []): array
    {
        return array_map(static fn($check) => sprintf($check['message'], $check['name']), self::checks($ticket, $input));
    }

    /**
     * Pending items that block solving, each with the steps to resolve it in the ticket form.
     */
    private static function checks(Ticket $ticket, array $input = []): array
    {
        global $DB;

        $entityId = (int) ($input['entities_id'] ?? $ticket->getEntityID());
        $settings = $DB->request([
            'SELECT' => ['itilcategories_id', 'groups_id', 'allow_category', 'allow_group'],
            'FROM' => 'glpi_plugin_transferticketentity_entities_settings',
            'WHERE' => ['entities_id' => $entityId],
            'LIMIT' => 1,
        ])->current();
        if (!$settings) {
            return [];
        }

        $warnings = [];
        $categoryId = (int) ($settings['itilcategories_id'] ?? 0);
        if (!(int) ($settings['allow_category'] ?? 0)
            && $categoryId > 0
            && (int) ($input['itilcategories_id'] ?? $ticket->fields['itilcategories_id'] ?? 0) === $categoryId) {
            $category = new \ITILCategory();
            $name = $category->getFromDB($categoryId) ? $category->getName() : '#' . $categoryId;
            $warnings[] = [
                'message' => __('It is not possible to solve a ticket with the category %s. Please select a different category before solving.', 'transferticketentity'),
                'hint' => __('Close this solution form with the X so the ticket\'s Save button shows again. Choose another category, click Save, then open the solution form again.', 'transferticketentity'),
                'name' => $name,
            ];
        }

        $groupId = (int) ($settings['groups_id'] ?? 0);
        if (!(int) ($settings['allow_group'] ?? 0) && $groupId > 0) {
            $assigned = $DB->request([
                'SELECT' => ['id'],
                'FROM' => 'glpi_groups_tickets',
                'WHERE' => ['tickets_id' => $ticket->getID(), 'groups_id' => $groupId, 'type' => \CommonITILActor::ASSIGN],
                'LIMIT' => 1,
            ])->current();
            if ($assigned) {
                $group = new \Group();
                $name = $group->getFromDB($groupId) ? $group->getName() : '#' . $groupId;
                $warnings[] = [
                    'message' => __('It is not possible to solve a ticket with the assigned group %s. Please assign a different group to the ticket before solving.', 'transferticketentity'),
                    'hint' => __('Close this solution form with the X so the ticket\'s Save button shows again. Under Assigned to, remove the group %s and add another group, click Save, then open the solution form again.', 'transferticketentity'),
                    'name' => $name,
                ];
            }
        }
        return $warnings;
    }

    public static function showWarning(array $params): void
    {
        $item = $params['item'] ?? null;
        $ticket = $params['options']['item'] ?? null;
        if (!$item instanceof ITILSolution || !$ticket instanceof Ticket || !$ticket->getID()) {
            return;
        }
        // O GLPI esconde o botão Salvar do chamado enquanto o formulário de solução está aberto.
        $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        foreach (self::checks($ticket) as $check) {
            $name = '<strong>' . $escape($check['name']) . '</strong>';
            echo '<div class="alert alert-warning" role="alert"><i class="ti ti-alert-triangle me-2" aria-hidden="true"></i><div>'
                . '<div>' . sprintf($escape($check['message']), $name) . '</div>'
                . '<div class="mt-2"><strong>' . $escape(__('How to fix it:', 'transferticketentity')) . '</strong> '
                . sprintf($escape($check['hint']), $name) . '</div>'
                . '</div></div>';
        }
    }

    public static function checkSolution(ITILSolution $solution): void
    {
        $input = $solution->input;
        if (!is_array($input) || !is_a($input['itemtype'] ?? '', Ticket::class, true) || empty($input['items_id'])) {
            return;
        }
        $ticket = new Ticket();
        if ($ticket->getFromDB((int) $input['items_id'])) {
            self::block($solution, self::warnings($ticket));
        }
    }

    public static function checkTicket(Ticket $ticket): void
    {
        $input = $ticket->input;
        if (!is_array($input) || !isset($input['status']) || empty($input['id'])) {
            return;
        }
        $target = (int) $input['status'];
        if (!in_array($target, array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()), true)) {
            return;
        }
        $existing = new Ticket();
        if (!$existing->getFromDB((int) $input['id'])
            || in_array((int) $existing->fields['status'], array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()), true)) {
            return;
        }
        self::block($ticket, self::warnings($existing, $input));
    }

    private static function block($item, array $warnings): void
    {
        if (!$warnings) {
            return;
        }
        foreach ($warnings as $warning) {
            Session::addMessageAfterRedirect(htmlspecialchars($warning, ENT_QUOTES, 'UTF-8'), false, ERROR);
        }
        $item->input = false;
    }
}
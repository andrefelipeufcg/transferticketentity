<?php

namespace GlpiPlugin\Transferticketentity\Controller;

use CommonITILActor;
use CommonITILObject;
use Entity as GlpiEntity;
use Glpi\Controller\AbstractController;
use Glpi\Event;
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Http\RedirectResponse;
use GlpiPlugin\Transferticketentity\Entity;
use GlpiPlugin\Transferticketentity\Profile;
use Group;
use Group_Ticket;
use Html;
use Planning;
use Session;
use SlaLevel_Ticket;
use SLM;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Ticket as GlpiTicket;
use Ticket_User;
use TicketTask;
use Toolbox;

final class TicketController extends AbstractController
{
    private static ?GlpiTicket $transferTicket = null;
    private static bool $keepTransferSla = true;
    private static int $transferCategory = 0;
    private static array $originalTransferFields = [];

    private static function getTransferFields(array $originalFields): array
    {
        return [
            'itilcategories_id' => self::$transferCategory,
            'slas_id_tto' => self::$keepTransferSla ? $originalFields['slas_id_tto'] : 0,
            'slas_id_ttr' => self::$keepTransferSla ? $originalFields['slas_id_ttr'] : 0,
            'time_to_own' => $originalFields['time_to_own'],
            'time_to_resolve' => $originalFields['time_to_resolve'],
            'slalevels_id_ttr' => self::$keepTransferSla ? $originalFields['slalevels_id_ttr'] : 0,
            'sla_waiting_duration' => self::$keepTransferSla ? $originalFields['sla_waiting_duration'] : 0,
        ];
    }

    public static function applyTransferSlaSetting(GlpiTicket $ticket): void
    {
        if ($ticket !== self::$transferTicket || !is_array($ticket->input)) {
            return;
        }

        // GLPI strips SLA input without SLM rights and business rules can change it.
        foreach (self::getTransferFields($ticket->fields) as $field => $value) {
            $ticket->input[$field] = $value;
        }
    }

    public static function applyTransferSettingsAfterUpdate(GlpiTicket $ticket): void
    {
        if ($ticket !== self::$transferTicket || !is_array($ticket->input)) {
            return;
        }

        // GLPI before 11.0.9 has no hook between input preparation and the database update.
        $desiredFields = self::getTransferFields(self::$originalTransferFields);
        $correctedFields = [];
        $previousValues = [];
        foreach ($desiredFields as $field => $value) {
            if ($ticket->fields[$field] != $value) {
                $previousValues[$field] = $ticket->fields[$field];
                $ticket->fields[$field] = $value;
                $correctedFields[] = $field;
            }
        }
        if ($correctedFields && !$ticket->updateInDB($correctedFields, $previousValues)) {
            throw new \RuntimeException('Unable to apply ticket transfer settings.');
        }

        foreach ($desiredFields as $field => $value) {
            $ticket->input[$field] = $value;
            $index = array_search($field, $ticket->updates, true);
            if ($value == self::$originalTransferFields[$field]) {
                if ($index !== false) {
                    unset($ticket->updates[$index]);
                }
                unset($ticket->oldvalues[$field]);
            } else {
                if ($index === false) {
                    $ticket->updates[] = $field;
                }
                $ticket->oldvalues[$field] = self::$originalTransferFields[$field];
            }
        }
    }

    #[Route("/ajax/get_entities_rights.php", name: "transferticketentity_entity_rights")]
    public function getEntity(Request $request): Response
    {
        Profile::checkTransferRight('plugin_transferticketentity_use');

        $entity_id = $request->query->getInt('entity_id', -1);
        $response = [];
        if ($entity_id >= 0) {
            $rights = self::getEntityRights($entity_id);
            if (!$rights['allow_transfer']) {
                return new JsonResponse(['rights' => ['entities_id' => $entity_id, 'allow_transfer' => 0], 'groups' => [], 'categories' => []]);
            }
            $response['rights'] = $rights;
            // The form only displays the configured group.
            $response['groups'] = array_values(array_filter(
                self::getEntityGroups($entity_id),
                static fn($group) => (int) $group['id'] === (int) $rights['groups_id']
            ));
            $response['categories'] = Entity::getEntityCategories($entity_id);
        }

        return new JsonResponse($response);
    }

    private static function getEntityRights(int $entity_id): array
    {
        global $DB;

        $rights = $DB->request([
            'SELECT' => ['entities_id', 'allow_entity_only_transfer', 'justification_transfer', 'allow_transfer', 'keep_category', 'itilcategories_id', 'groups_id', 'keep_sla'],
            'FROM' => 'glpi_plugin_transferticketentity_entities_settings',
            'WHERE' => ['entities_id' => $entity_id],
        ])->current();

        return $rights ?? [
            'entities_id' => $entity_id,
            'allow_entity_only_transfer' => 0,
            'justification_transfer' => 0,
            'allow_transfer' => 0,
            'keep_category' => 0,
            'itilcategories_id' => null,
            'groups_id' => 0,
            'keep_sla' => 1,
        ];
    }

    private static function getEntityGroups(int $entity_id): array
    {
        return Entity::getEntityGroups($entity_id);
    }

    private static function redirectWithError(string $message): RedirectResponse
    {
        Session::addMessageAfterRedirect($message, true, ERROR);

        return new RedirectResponse(Html::getBackUrl());
    }

    #[Route("/front/ticket.form.php", name: "transferticketentity_ticket")]
    public function transferTicket(Request $request): Response
    {
        global $DB;

        Profile::checkTransferRight('plugin_transferticketentity_use');

        $ticket = new GlpiTicket();
        $ticket_id = $request->request->getInt('ticket_id');
        if (!$ticket->getFromDB($ticket_id)) {
            throw new NotFoundHttpException();
        }
        $ticket->check($ticket_id, UPDATE);

        if ($ticket->isClosed()) {
            return self::redirectWithError(__("Unauthorized transfer on closed ticket.", "transferticketentity"));
        }

        $isAssigned = $ticket->isUser(CommonITILActor::ASSIGN, Session::getLoginUserID())
            || $ticket->haveAGroup(CommonITILActor::ASSIGN, $_SESSION['glpigroups'] ?? []);
        if (!$isAssigned && !Profile::hasTransferRight('plugin_transferticketentity_bypass')) {
            return self::redirectWithError(__(
                "You must be assigned to the ticket to be able to transfer it",
                'transferticketentity'
            ));
        }

        $entity = new GlpiEntity();
        $entity_id = $request->request->getInt('entity_choice', -1);
        $entityRights = self::getEntityRights($entity_id);
        if (
            $entity_id == $ticket->getEntityID()
            || !$entity->getFromDB($entity_id)
            || !$entityRights['allow_transfer']
        ) {
            return self::redirectWithError(__("No entity available found, transfer impossible.", "transferticketentity"));
        }

        $group = null;
        $group_id = $entityRights['allow_entity_only_transfer']
            ? (int) $entityRights['groups_id']
            : 0;
        $availableGroupIds = array_map('intval', array_column(self::getEntityGroups($entity_id), 'id'));

        if ($entityRights['allow_entity_only_transfer'] && $group_id <= 0) {
            return self::redirectWithError(__(
                "No assigned group is configured for this entity. Contact an administrator.",
                "transferticketentity"
            ));
        }

        if ($group_id > 0) {
            if (!in_array($group_id, $availableGroupIds, true)) {
                return self::redirectWithError(__("No group found with « Assigned to » right while a group is required. Transfer impossible.", "transferticketentity"));
            }
            $group = new Group();
            $group->getFromDB($group_id);
        }

        $submittedJustification = $request->request->getString('justification');
        $justification = trim($submittedJustification);
        if ($entityRights['justification_transfer'] && $justification === '') {
            return self::redirectWithError(__("Justification required", "transferticketentity"));
        }

        $sourceEntityId = $ticket->getEntityID();
        $sourceEntity = new GlpiEntity();
        $sourceEntityName = $sourceEntity->getFromDB($sourceEntityId)
            ? $sourceEntity->getName()
            : '#' . $sourceEntityId;

        $ticketUpdate = [
            'id' => $ticket->getId(),
            'entities_id' => $entity->getId(),
            'status' => $group ? CommonITILObject::ASSIGNED : CommonITILObject::INCOMING,
        ];

        $categoryIds = array_map('intval', array_column(Entity::getEntityCategories($entity_id), 'id'));
        $defaultCategory = !$entityRights['keep_category'] ? (int) $entityRights['itilcategories_id'] : 0;
        if ($defaultCategory > 0 && !in_array($defaultCategory, $categoryIds, true)) {
            return self::redirectWithError(__("The default category is not available in the destination entity. Contact an administrator.", "transferticketentity"));
        }
        $ticketCategory = $defaultCategory > 0 ? $defaultCategory : $request->request->getInt('category_choice', -1);
        $currentCategory = (int) $ticket->fields['itilcategories_id'];
        if (
            $ticketCategory < 0
            || ($ticketCategory > 0 && !in_array($ticketCategory, $categoryIds, true))
            || ($defaultCategory === 0 && $ticketCategory === 0 && $currentCategory > 0 && !in_array($currentCategory, $categoryIds, true))
        ) {
            return self::redirectWithError(__("The current category is not available in the destination entity. Select another category.", "transferticketentity"));
        }
        $ticketUpdate['itilcategories_id'] = $ticketCategory;

        // If category is mandatory with GLPIs template and category will be null
        if ($ticketCategory == 0 && self::checkMandatoryCategory($ticket, $entity)) {
            return self::redirectWithError(__(
                "Category will be set to null but its configured as mandatory in GLPIs template, please contact your administrator.",
                'transferticketentity'
            ));
        }

        $assignCriteria = [
            'tickets_id' => $ticket->getId(),
            'type' => CommonITILActor::ASSIGN,
        ];

        $DB->beginTransaction();
        $committed = false;
        try {
            $ticketUser = new Ticket_User();
            foreach (array_keys($ticketUser->find($assignCriteria)) as $id) {
                if (!$ticketUser->delete(['id' => $id])) {
                    return self::redirectWithError(__("Unable to transfer the ticket.", "transferticketentity"));
                }
            }

            $groupTicket = new Group_Ticket();
            foreach (array_keys($groupTicket->find($assignCriteria)) as $id) {
                if (!$groupTicket->delete(['id' => $id])) {
                    return self::redirectWithError(__("Unable to transfer the ticket.", "transferticketentity"));
                }
            }

            self::$transferTicket = $ticket;
            self::$keepTransferSla = (bool) $entityRights['keep_sla'];
            self::$transferCategory = $ticketCategory;
            self::$originalTransferFields = $ticket->fields;
            $expectedTransferFields = self::getTransferFields(self::$originalTransferFields);
            try {
                $updated = $ticket->update($ticketUpdate);
            } finally {
                self::$transferTicket = null;
                self::$originalTransferFields = [];
            }

            if (!$updated || !$ticket->getFromDB($ticket->getId()) || (int) $ticket->getEntityID() !== $entity_id) {
                return self::redirectWithError(__("Unable to transfer the ticket.", "transferticketentity"));
            }
            if ((int) $ticket->fields['itilcategories_id'] !== $ticketCategory) {
                return self::redirectWithError(__("Unable to transfer the ticket.", "transferticketentity"));
            }

            if ($group) {
                $assignedGroups = $groupTicket->find($assignCriteria);
                $defaultGroupAssigned = false;
                foreach ($assignedGroups as $assignedGroup) {
                    if ((int) $assignedGroup['groups_id'] === $group_id) {
                        $defaultGroupAssigned = true;
                        break;
                    }
                }
                if (!$defaultGroupAssigned && !$groupTicket->add($assignCriteria + ['groups_id' => $group_id])) {
                    return self::redirectWithError(__("Unable to transfer the ticket.", "transferticketentity"));
                }

                foreach ($groupTicket->find($assignCriteria) as $id => $assignedGroup) {
                    if ((int) $assignedGroup['groups_id'] !== $group_id && !$groupTicket->delete(['id' => $id])) {
                        return self::redirectWithError(__("Unable to transfer the ticket.", "transferticketentity"));
                    }
                }

                $assignedGroups = $groupTicket->find($assignCriteria);
                if (count($assignedGroups) !== 1 || (int) reset($assignedGroups)['groups_id'] !== $group_id) {
                    return self::redirectWithError(__("Unable to transfer the ticket.", "transferticketentity"));
                }
                if (!$ticket->getFromDB($ticket->getId())) {
                    return self::redirectWithError(__("Unable to transfer the ticket.", "transferticketentity"));
                }
            }

            foreach ($expectedTransferFields as $field => $expectedValue) {
                if ($ticket->fields[$field] != $expectedValue) {
                    return self::redirectWithError(__("Unable to transfer the ticket.", "transferticketentity"));
                }
            }

            if (!$entityRights['keep_sla']) {
                $slaLevelTicket = new SlaLevel_Ticket();
                $slaLevelTicket->deleteForTicket($ticket->getId(), SLM::TTO);
                $slaLevelTicket->deleteForTicket($ticket->getId(), SLM::TTR);
            }
            $DB->commit();
            $committed = true;
        } finally {
            if (!$committed) {
                $DB->rollBack();
            }
        }

        self::logTransfer($ticket->getId(), $sourceEntityId, $entity, $submittedJustification);

        $justificationText = '';
        if ($justification !== '') {
            $justificationText = "<br> <br>" . htmlescape(__('Justification', 'transferticketentity')) . ': ' . htmlescape($justification);
        }
        $groupText = '';
        if ($group) {
            $groupText = " " . __("in the group", "transferticketentity") . " " . htmlescape($group->getName());
        }

        // Log the transfer in a task
        $task = new TicketTask();
        $task->add([
            'tickets_id' => $ticket->getId(),
            'is_private' => true,
            'state'      => Planning::INFO,
            'content'    => sprintf(
                __('Transferred from entity %1$s to entity %2$s', 'transferticketentity'),
                htmlescape($sourceEntityName),
                htmlescape($entity->getName())
            ) . $groupText . $justificationText,
        ]);

        Session::addMessageAfterRedirect(
            __(
                "Successful transfer for ticket n° : ",
                "transferticketentity"
            ) . $ticket->getId(),
            true,
            INFO
        );
        return new RedirectResponse(
            sprintf(
                '%s/front/ticket.php',
                $request->getBasePath()
            )
        );
    }

    private static function logTransfer(int $ticketId, int $sourceEntityId, GlpiEntity $destination, string $justification): void
    {
        global $DB;

        try {
            $source = new GlpiEntity();
            if (!$source->getFromDB($sourceEntityId)) {
                throw new \RuntimeException('Source entity not found.');
            }
            $message = sprintf(
                __('%1$s (user ID %2$d) transferred ticket %3$d from %4$s (entity ID %5$d) to %6$s (entity ID %7$d). Justification: %8$s', 'transferticketentity'),
                $_SESSION['glpiname'] ?? '',
                Session::getLoginUserID(),
                $ticketId,
                $source->getName(['complete' => true]),
                $sourceEntityId,
                $destination->getName(['complete' => true]),
                $destination->getId(),
                $justification
            );
        } catch (\Throwable $e) {
            error_log('[transferticketentity] Unable to prepare transfer log for ticket ' . $ticketId . ': ' . get_class($e));
            return;
        }

        if (strlen($message) > 65535) {
            error_log('[transferticketentity] Transfer event exceeds the database message limit for ticket ' . $ticketId);
        } else {
            try {
                // Event::log() filters by GLPI's log level.
                if (!$DB->insert(Event::getTable(), [
                    'items_id' => $ticketId,
                    'type' => GlpiTicket::class,
                    'date' => $_SESSION['glpi_currenttime'],
                    'service' => 'tracking',
                    'level' => 4,
                    'message' => $message,
                ])) {
                    throw new \RuntimeException('Unable to insert transfer event.');
                }
            } catch (\Throwable $e) {
                error_log('[transferticketentity] Unable to record transfer event for ticket ' . $ticketId . ': ' . get_class($e));
            }
        }

        try {
            // Mantém os caracteres de controle escapados, sem as aspas externas da string JSON.
            $fileMessage = substr(json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 1, -1);
            if (!Toolbox::logInFile('transferticketentity', $fileMessage . "\n", true, false)) {
                throw new \RuntimeException('Unable to write transfer log file.');
            }
        } catch (\Throwable $e) {
            error_log('[transferticketentity] Unable to write transfer log file for ticket ' . $ticketId . ': ' . get_class($e));
        }
    }

    /**
     * Check if category is mandatory in the ticket template used by target entity
     */
    private static function checkMandatoryCategory(GlpiTicket $ticket, GlpiEntity $entity): bool
    {
        $template = $ticket->getITILTemplateToUse(0, $ticket->fields['type'], 0, $entity->getId());

        return $template->isMandatoryField('itilcategories_id');
    }
}

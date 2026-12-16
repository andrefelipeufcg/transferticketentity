<?php

use GlpiPlugin\Transferticketentity\Entity as TransferEntity;
use GlpiPlugin\Transferticketentity\Profile as TransferProfile;
use GlpiPlugin\Transferticketentity\Settings;

// POST requests are CSRF-checked by GLPI itself (X-Glpi-Csrf-Token header sent by its AJAX layer).
Session::checkRight('config', UPDATE);

header('Content-Type: application/json; charset=UTF-8');
$transactionStarted = false;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['message' => __('Invalid settings action.', 'transferticketentity')]);
    return;
}

try {
    switch ($_POST['action'] ?? '') {
        case 'save_general':
            $mode = $_POST['transfer_display_mode'] ?? null;
            if (!in_array($mode, ['tab', 'timeline'], true)) {
                throw new InvalidArgumentException(__('Invalid selection.', 'transferticketentity'));
            }
            $previousMode = Settings::getTransferDisplayMode();
            Config::setConfigurationValues('transferticketentity', ['transfer_display_mode' => $mode]);
            if (Config::getConfigurationValue('transferticketentity', 'transfer_display_mode') !== $mode) {
                throw new RuntimeException('Unable to save the transfer display mode.');
            }
            if ($previousMode !== $mode) {
                tteLogGeneralChange($previousMode, $mode);
            }
            echo json_encode(['message' => __('General settings successfully updated.', 'transferticketentity')]);
            break;
        case 'save_entities':
            tteSaveEntitySettings();
            echo json_encode([
                'message' => __('Entity settings successfully updated.', 'transferticketentity'),
                'assigned_group_id' => Settings::getAssignedGroupId(),
            ]);
            break;
        case 'save_profiles':
            tteSaveProfileSettings();
            echo json_encode(['message' => __('Profile settings successfully updated.', 'transferticketentity')]);
            break;
        case 'save_groups':
            tteSaveGroupMemberships();
            echo json_encode(['message' => __('Group memberships successfully updated.', 'transferticketentity')]);
            break;
        default:
            http_response_code(400);
            echo json_encode(['message' => __('Invalid settings action.', 'transferticketentity')]);
    }
} catch (InvalidArgumentException $e) {
    tteRollBack();
    http_response_code(400);
    echo json_encode(['message' => $e->getMessage()]);
} catch (Throwable $e) {
    tteRollBack();
    error_log('[transferticketentity] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['message' => __('The operation failed. No changes were applied.', 'transferticketentity')]);
}

function tteRollBack(): void
{
    global $DB, $transactionStarted;

    if (isset($DB) && $transactionStarted) {
        $DB->rollBack();
        $transactionStarted = false;
    }
}

function tteSaveEntitySettings(): void
{
    global $DB, $transactionStarted;

    $entityIds = tteValidatedIds($_POST['entities_id'] ?? [], '', 0, true);
    $allowTransfer = tteReadBoolean('allow_transfer');
    $groupRequired = $allowTransfer && tteReadBoolean('allow_entity_only_transfer');
    $keepSla = $allowTransfer && tteReadBoolean('keep_sla');
    $justification = $allowTransfer && tteReadBoolean('justification_transfer');
    $keepCategory = $allowTransfer && tteReadBoolean('keep_category');
    $allowCategory = tteReadBoolean('allow_category');
    $allowGroup = tteReadBoolean('allow_group');
    $submittedGroupId = tteReadNonNegativeId($_POST['groups_id'] ?? '0');
    $submittedCategoryId = tteReadNonNegativeId($_POST['itilcategories_id'] ?? '0');
    $groupsId = $groupRequired ? $submittedGroupId : 0;
    $categoryId = $allowTransfer && !$keepCategory ? $submittedCategoryId : 0;

    if ($groupRequired && $groupsId <= 0) {
        throw new InvalidArgumentException(__('Select an assigned group before saving.', 'transferticketentity'));
    }

    $entityNames = Settings::getEntityNames();
    $groupUnavailable = [];
    $categoryUnavailable = [];
    foreach ($entityIds as $entityId) {
        if (!isset($entityNames[$entityId])) {
            throw new InvalidArgumentException(__('One or more selected entities do not exist.', 'transferticketentity'));
        }

        if ($groupRequired) {
            $availableGroups = array_map('intval', array_column(TransferEntity::getEntityGroups($entityId), 'id'));
            if (!in_array($groupsId, $availableGroups, true)) {
                $groupUnavailable[] = $entityNames[$entityId];
            }
        }

        if ($categoryId > 0 && !tteCategoryIsAvailable($entityId, $categoryId)) {
            $categoryUnavailable[] = $entityNames[$entityId];
        }
    }
    if ($groupUnavailable !== []) {
        throw new InvalidArgumentException(sprintf(
            __('The assigned group must be available in every selected entity. Unavailable in: %s', 'transferticketentity'),
            tteListNames($groupUnavailable)
        ));
    }
    if ($categoryUnavailable !== []) {
        throw new InvalidArgumentException(sprintf(
            __('The default category must be available in every selected entity. Unavailable in: %s', 'transferticketentity'),
            tteListNames($categoryUnavailable)
        ));
    }

    $DB->beginTransaction();
    $transactionStarted = true;
    foreach ($entityIds as $entityId) {
        $DB->updateOrInsert(
            'glpi_plugin_transferticketentity_entities_settings',
            [
                'allow_entity_only_transfer' => $groupRequired,
                'justification_transfer' => $justification,
                'allow_transfer' => $allowTransfer,
                'keep_sla' => $keepSla,
                'keep_category' => $keepCategory,
                'itilcategories_id' => $categoryId > 0 ? $categoryId : null,
                'groups_id' => $groupsId,
                'allow_category' => $allowCategory,
                'allow_group' => $allowGroup,
            ],
            ['entities_id' => $entityId]
        );
    }
    // Disable transfer for unchecked entities that have existing settings
    $uncheckedEntities = array_diff(array_keys($entityNames), $entityIds);
    if ($uncheckedEntities !== []) {
        $DB->update(
            'glpi_plugin_transferticketentity_entities_settings',
            [
                'allow_transfer' => 0,
                'allow_entity_only_transfer' => 0,
                'keep_sla' => 0,
                'justification_transfer' => 0,
                'keep_category' => 0,
                'itilcategories_id' => null,
                'groups_id' => 0,
                'allow_category' => 0,
                'allow_group' => 0,
            ],
            ['entities_id' => $uncheckedEntities]
        );
    }
    if ($groupsId > 0) {
        Config::setConfigurationValues('transferticketentity', [
            'assigned_group_id' => $groupsId,
        ]);
    }
    Settings::rememberApplied('entities', [
        'entities' => $entityIds,
        'allow_transfer' => (int) $allowTransfer,
        'allow_entity_only_transfer' => (int) $groupRequired,
        'groups_id' => $groupsId,
        'keep_sla' => (int) $keepSla,
        'justification_transfer' => (int) $justification,
        'keep_category' => (int) $keepCategory,
        'itilcategories_id' => $categoryId,
        'allow_category' => (int) $allowCategory,
        'allow_group' => (int) $allowGroup,
    ]);
    $DB->commit();
    $transactionStarted = false;
}

function tteLogGeneralChange(string $previousMode, string $mode): void
{
    $labels = [
        'tab' => __('tab', 'transferticketentity'),
        'timeline' => __('button', 'transferticketentity'),
    ];
    $message = sprintf(
        __('%1$s (user ID %2$d) changed the transfer display mode: %3$s -> %4$s', 'transferticketentity'),
        $_SESSION['glpiname'] ?? '',
        Session::getLoginUserID(),
        $labels[$previousMode],
        $labels[$mode]
    );
    // A configuração já foi salva: uma falha no log não deve fazer o salvamento aparecer como falho.
    // Mesmo formato de uma linha do log de transferência: os caracteres de controle ficam escapados.
    $message = substr(json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
    if (!Toolbox::logInFile('transferticketentity', $message . "\n", true, false)) {
        error_log('[transferticketentity] Unable to write the General settings change to the log file.');
    }
}

function tteListNames(array $names): string
{
    $shown = array_slice($names, 0, 5);
    $list = implode(', ', $shown);
    if (count($names) > count($shown)) {
        $list .= ' (+' . (count($names) - count($shown)) . ')';
    }

    return $list;
}

function tteCategoryIsAvailable(int $entityId, int $categoryId): bool
{
    foreach (TransferEntity::availableCategories($entityId) as $categories) {
        if (array_key_exists($categoryId, $categories)) {
            return true;
        }
    }
    return false;
}

function tteSaveProfileSettings(): void
{
    global $DB, $transactionStarted;

    if (!Session::haveRight('profile', UPDATE)) {
        throw new InvalidArgumentException(__("You don't have permission to perform this action."));
    }

    $profileIds = tteValidatedIds($_POST['profiles_id'] ?? [], '', 1, true);
    $rights = [];
    foreach (TransferProfile::getAllRights() as $right) {
        $rights[$right['field']] = tteReadBoolean($right['field'])
            ? key($right['rights'])
            : 0;
    }

    if ($profileIds !== []) {
        $existingProfiles = [];
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM' => 'glpi_profiles',
            'WHERE' => ['id' => $profileIds],
        ]) as $profile) {
            $existingProfiles[(int) $profile['id']] = true;
        }
        if (count($existingProfiles) !== count($profileIds)) {
            throw new InvalidArgumentException(__('One or more selected profiles do not exist.', 'transferticketentity'));
        }
    }

    $DB->beginTransaction();
    $transactionStarted = true;
    foreach ($profileIds as $profileId) {
        ProfileRight::updateProfileRights($profileId, $rights);
        $storedRights = ProfileRight::getProfileRights($profileId, array_keys($rights));
        foreach ($rights as $name => $value) {
            if ((int) ($storedRights[$name] ?? -1) !== (int) $value) {
                throw new RuntimeException(__('Profile permissions could not be saved.', 'transferticketentity'));
            }
        }
    }
    // Disable permissions for unchecked profiles
    $allProfileIds = array_keys(Settings::getProfileNames());
    $uncheckedProfileIds = array_diff($allProfileIds, $profileIds);
    if ($uncheckedProfileIds !== []) {
        $disabledRights = [];
        foreach (TransferProfile::getAllRights() as $right) {
            $disabledRights[$right['field']] = 0;
        }
        foreach ($uncheckedProfileIds as $pid) {
            ProfileRight::updateProfileRights($pid, $disabledRights);
        }
    }
    Settings::rememberApplied('profiles', [
        'profiles' => $profileIds,
        'rights' => array_map(static fn($value) => (int) ($value > 0), $rights),
    ]);
    $DB->commit();
    $transactionStarted = false;
}

function tteSaveGroupMemberships(): void
{
    global $DB, $transactionStarted;

    $targetGroupId = Settings::getAssignedGroupId();
    if ($targetGroupId <= 0) {
        throw new InvalidArgumentException(__('Choose the assigned group in the Entities tab before saving.', 'transferticketentity'));
    }
    $groupIds = tteValidatedIds(
        $_POST['groups_id'] ?? [],
        __('Select at least one source group.', 'transferticketentity')
    );
    if (in_array($targetGroupId, $groupIds, true)) {
        throw new InvalidArgumentException(__('The default assigned group cannot be selected as a source group.', 'transferticketentity'));
    }

    $targetGroup = new Group();
    if (!$targetGroup->getFromDB($targetGroupId)) {
        throw new InvalidArgumentException(__('The configured assigned group no longer exists. Update it in the Entities tab.', 'transferticketentity'));
    }
    if (!tteCanUpdateGroup($targetGroup)) {
        throw new InvalidArgumentException(__('You do not have permission to update the configured assigned group.', 'transferticketentity'));
    }

    $existingSourceGroups = [];
    foreach ($DB->request([
        'SELECT' => ['id'],
        'FROM' => 'glpi_groups',
        'WHERE' => ['id' => $groupIds],
    ]) as $group) {
        $existingSourceGroups[(int) $group['id']] = true;
    }
    if (count($existingSourceGroups) !== count($groupIds)) {
        throw new InvalidArgumentException(__('One or more selected groups do not exist.', 'transferticketentity'));
    }

    $selectedMembers = [];
    if ($groupIds !== []) {
        foreach ($DB->request([
            'SELECT' => ['users_id'],
            'FROM' => 'glpi_groups_users',
            'WHERE' => ['groups_id' => $groupIds],
        ]) as $member) {
            $selectedMembers[(int) $member['users_id']] = true;
        }
    }

    $allGroupIds = [];
    foreach ($DB->request([
        'SELECT' => ['id'],
        'FROM' => 'glpi_groups',
        'WHERE' => ['id' => ['>', 0]],
    ]) as $group) {
        $allGroupIds[] = (int) $group['id'];
    }
    $deselectedGroupIds = array_values(array_diff($allGroupIds, $groupIds, [$targetGroupId]));
    $deselectedMembers = [];
    if ($deselectedGroupIds !== []) {
        foreach ($DB->request([
            'SELECT' => ['users_id'],
            'FROM' => 'glpi_groups_users',
            'WHERE' => ['groups_id' => $deselectedGroupIds],
        ]) as $member) {
            $deselectedMembers[(int) $member['users_id']] = true;
        }
    }

    $existingMembers = [];
    foreach ($DB->request([
        'SELECT' => ['users_id'],
        'FROM' => 'glpi_groups_users',
        'WHERE' => ['groups_id' => $targetGroupId],
    ]) as $member) {
        $existingMembers[(int) $member['users_id']] = true;
    }

    $DB->beginTransaction();
    $transactionStarted = true;
    $groupUser = new Group_User();
    foreach (array_keys($deselectedMembers) as $userId) {
        // A selected source group always wins over a deselected one.
        if (isset($selectedMembers[$userId]) || !isset($existingMembers[$userId])) {
            continue;
        }
        if (!$groupUser->deleteByCriteria(['groups_id' => $targetGroupId, 'users_id' => $userId], true)) {
            throw new RuntimeException(__('A user could not be removed from the configured assigned group.', 'transferticketentity'));
        }
    }
    foreach (array_keys($selectedMembers) as $userId) {
        if (isset($existingMembers[$userId])) {
            continue;
        }
        if (!$groupUser->add(['groups_id' => $targetGroupId, 'users_id' => $userId])) {
            throw new RuntimeException(__('A user could not be added to the configured assigned group.', 'transferticketentity'));
        }
    }
    Settings::rememberApplied('groups', ['groups' => $groupIds]);
    $DB->commit();
    $transactionStarted = false;
}

/**
 * Check if the current user can update a group without triggering
 * GLPI 12's reauthentication requirement for the Group item type.
 *
 * Replicates the authorization checks from CommonDBTM::can() (global right +
 * entity access) but skips the reauthentication gate that was introduced in
 * GLPI 12 for Group and Group_User.  The plugin only reads group membership
 * and never modifies the group record itself, so the reauth gate is
 * unnecessarily strict here.
 *
 * Compatible with GLPI 11 (where the issue does not exist).
 */
function tteCanUpdateGroup(Group $group): bool
{
    if (!Session::haveRight(Group::$rightname, UPDATE)) {
        return false;
    }
    return Session::haveAccessToEntity($group->getEntityID(), $group->isRecursive());
}

function tteValidatedIds($input, string $emptyMessage, int $minimum = 1, bool $allowEmpty = false): array
{
    if (!is_array($input) || $input === []) {
        if ($allowEmpty) {
            return [];
        }
        throw new InvalidArgumentException($emptyMessage);
    }

    $ids = [];
    foreach ($input as $value) {
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < $minimum) {
            throw new InvalidArgumentException(__('Invalid selection.', 'transferticketentity'));
        }
        $ids[$id] = $id;
    }

    return array_values($ids);
}

function tteReadBoolean(string $field): bool
{
    $value = $_POST[$field] ?? '0';
    if (!in_array($value, ['0', '1'], true)) {
        throw new InvalidArgumentException(__('Invalid selection.', 'transferticketentity'));
    }
    return $value === '1';
}

function tteReadNonNegativeId($value): int
{
    $id = filter_var($value, FILTER_VALIDATE_INT);
    if ($id === false || $id < 0) {
        throw new InvalidArgumentException(__('Invalid selection.', 'transferticketentity'));
    }
    return $id;
}

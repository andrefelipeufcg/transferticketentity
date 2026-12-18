<?php

define('ALLSTANDARDRIGHT', 1);
define('CREATE', 4);

function __($message, $domain = null) { return $message; }

class CommonGLPI
{
    public static function createTabEntry($label, ...$options) { return $label; }
}
class CommonDBTM extends CommonGLPI {}
class Config
{
    public static ?string $mode = null;
    public static function getConfigurationValue($context, $key) { return self::$mode; }
}
function __s($message, $domain = null) { return $message; }

class Profile
{
    public static function getSuperAdminProfilesId(): array { return [4, '9']; }
}

class Session
{
    public static bool $transferAllowed = true;
    public static function haveRight($name, $right): bool { return self::$transferAllowed; }
    public static function checkRight($name, $right): void { throw new RuntimeException('Access denied'); }
}

class Ticket extends CommonGLPI
{
    public array $fields = ['id' => 42, 'status' => 2];
    public function getField($key) { return $this->fields[$key]; }
    public function isNewItem(): bool { return $this->fields['id'] === 0; }
    public function getID(): int { return $this->fields['id']; }
    public function getType(): string { return self::class; }
    public static function getForeignKeyField(): string { return 'tickets_id'; }
    public static function getSolvedStatusArray(): array { return [5]; }
    public static function getClosedStatusArray(): array { return [6]; }
}

class ITILFollowup
{
    public array $fields = [];
    public static bool $allowed = true;
    public function getEmpty(): void {}
    public function can($id, $right, &$input): bool
    {
        if ($id !== -1 || $right !== CREATE || $input !== ['tickets_id' => 42]
            || $this->fields !== ['itemtype' => 'Ticket', 'items_id' => 42]) {
            throw new RuntimeException('Unexpected followup permission check.');
        }
        return self::$allowed;
    }
}

require dirname(__DIR__) . '/src/Profile.php';
require dirname(__DIR__) . '/src/Settings.php';
require dirname(__DIR__) . '/src/Ticket.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

use GlpiPlugin\Transferticketentity\Ticket as TransferTicket;

$ticket = new Ticket();
$tab = new TransferTicket();
foreach ([null, 'tab', 'unrecognized'] as $mode) {
    Config::$mode = $mode;
    expect($tab->getTabNameForItem($ticket) !== '', 'Tab must be visible by default.');
    expect(TransferTicket::getTimelineActions(['item' => $ticket]) === [], 'Tab mode must hide the timeline action.');
}
Config::$mode = 'timeline';
expect($tab->getTabNameForItem($ticket) === '', 'Timeline mode must hide the tab.');
$actions = TransferTicket::getTimelineActions(['item' => $ticket]);
expect(isset($actions['transferticketentity']), 'Open ticket with Answer must offer Transfer.');
expect($actions['transferticketentity']['class'] === 'TransferticketentityTransfer', 'Collapse ID must not contain namespace separators.');
expect($actions['transferticketentity']['template'] === '@transferticketentity/timeline_transfer.html.twig', 'Transfer must use its timeline template.');

foreach ([1, 2, 3, 4, 5, 6] as $status) {
    $ticket->fields['status'] = $status;
    expect((TransferTicket::getTimelineActions(['item' => $ticket]) !== []) === ($status < 5), 'Transfer must follow Answer status rules.');
}

$_GET['_openfollowup'] = 1;
expect(TransferTicket::getTimelineActions(['item' => $ticket]) !== [], 'Explicit followup opening must match Answer.');
unset($_GET['_openfollowup']);
$ticket->fields['status'] = 2;
ITILFollowup::$allowed = false;
expect(TransferTicket::getTimelineActions(['item' => $ticket]) === [], 'No Answer permission must hide Transfer.');
ITILFollowup::$allowed = true;
Session::$transferAllowed = false;
expect(TransferTicket::getTimelineActions(['item' => $ticket]) === [], 'Plugin permission must remain required.');
$_SESSION['glpiactiveprofile']['id'] = 4;
expect(TransferTicket::getTimelineActions(['item' => $ticket]) !== [], 'Super-admin must see Transfer without a stored plugin right.');
\GlpiPlugin\Transferticketentity\Profile::checkTransferRight('plugin_transferticketentity_use');
expect(\GlpiPlugin\Transferticketentity\Profile::hasTransferRight('plugin_transferticketentity_bypass'), 'Super-admin must have bypass permission.');
$_SESSION['glpiactiveprofile']['id'] = 9;
expect(\GlpiPlugin\Transferticketentity\Profile::hasTransferRight('plugin_transferticketentity_use'), 'Super-admin IDs returned as strings must be accepted.');
$_SESSION['glpiactiveprofile']['id'] = 8;
expect(!\GlpiPlugin\Transferticketentity\Profile::hasTransferRight('plugin_transferticketentity_use'), 'Other profiles must not inherit super-admin rights.');
try {
    \GlpiPlugin\Transferticketentity\Profile::checkTransferRight('plugin_transferticketentity_use');
    throw new RuntimeException('Missing permission was accepted.');
} catch (RuntimeException $e) {
    expect($e->getMessage() === 'Access denied', 'Missing permission must invoke GLPI access denial.');
}
unset($_SESSION['glpiactiveprofile']);
Session::$transferAllowed = true;
$ticket->fields['id'] = 0;
expect(TransferTicket::getTimelineActions(['item' => $ticket]) === [], 'New tickets must not offer Transfer.');
expect(TransferTicket::getTimelineActions(['item' => new stdClass()]) === [], 'Non-ticket objects must not offer Transfer.');
expect(TransferTicket::getTimelineActions([]) === [], 'Missing ticket must not offer Transfer.');

echo "Timeline action tests passed.\n";
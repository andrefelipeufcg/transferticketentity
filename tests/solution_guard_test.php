<?php

define('ERROR', 3);
function __($text, $domain = null) { return $text; }
class Session
{
    public static array $messages = [];
    public static function addMessageAfterRedirect($message, ...$args): void { self::$messages[] = $message; }
}
class CommonITILActor { public const ASSIGN = 2; }
class FakeDB
{
    public bool $configured = true;
    public array $optionsByEntity = [];
    public bool $assigned = true;
    public function request($query): ArrayIterator
    {
        $rows = $query['FROM'] === 'glpi_groups_tickets'
            ? ($this->assigned ? [['id' => 1]] : [])
            : ($this->configured ? [['itilcategories_id' => 7, 'groups_id' => 8] + ($this->optionsByEntity[$query['WHERE']['entities_id']] ?? [])] : []);
        return new ArrayIterator($rows);
    }
}
class Ticket
{
    public array $fields = ['id' => 10, 'entities_id' => 2, 'itilcategories_id' => 7, 'status' => 2];
    public $input;
    public function getID() { return $this->fields['id']; }
    public function getEntityID() { return $this->fields['entities_id']; }
    public function getFromDB($id) { return $id === 10; }
    public static function getSolvedStatusArray() { return [5]; }
    public static function getClosedStatusArray() { return [6]; }
}
class ITILSolution { public $input; }
class ITILCategory
{
    public function getFromDB($id) { return true; }
    public function getName() { return 'Default <category>'; }
}
class Group
{
    public function getFromDB($id) { return true; }
    public function getName() { return 'Default group'; }
}
require __DIR__ . '/../src/SolutionGuard.php';
use GlpiPlugin\Transferticketentity\SolutionGuard;
function expect($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }
$DB = new FakeDB();
$ticket = new Ticket();
expect(count(SolutionGuard::warnings($ticket)) === 2, 'Both restrictions default to blocked');
ob_start(); SolutionGuard::showWarning(['item' => new ITILSolution(), 'options' => ['item' => $ticket]]); $html = ob_get_clean();
expect(str_contains($html, '&lt;category&gt;') && str_contains($html, 'Default group'), 'Warning must be escaped and visible');
$solution = new ITILSolution();
$solution->input = ['itemtype' => 'Ticket', 'items_id' => 10];
SolutionGuard::checkSolution($solution);
expect($solution->input === false && count(Session::$messages) === 2, 'Solution must be blocked');
$ticket->input = ['id' => 10, 'status' => 5];
SolutionGuard::checkTicket($ticket);
expect($ticket->input === false, 'Direct solved status must be blocked');
$ticket->input = ['id' => 10, 'status' => 6];
SolutionGuard::checkTicket($ticket);
expect($ticket->input === false, 'Direct closed status must be blocked');
$DB->optionsByEntity[2] = ['allow_category' => 1, 'allow_group' => 1];
expect(SolutionGuard::warnings($ticket) === [], 'Allowed options must bypass restrictions');
$DB->optionsByEntity = [
    2 => ['allow_category' => 1, 'allow_group' => 0],
    3 => ['allow_category' => 0, 'allow_group' => 1],
];
expect(count(SolutionGuard::warnings($ticket)) === 1 && str_contains(SolutionGuard::warnings($ticket)[0], 'assigned group'), 'Entity 2 must enforce only its group restriction');
$ticket->fields['entities_id'] = 3;
expect(count(SolutionGuard::warnings($ticket)) === 1 && str_contains(SolutionGuard::warnings($ticket)[0], 'category'), 'Entity 3 must enforce only its category restriction');
$ticket->fields['entities_id'] = 2;
$DB->optionsByEntity = [];
$DB->assigned = false;
expect(SolutionGuard::warnings($ticket, ['itilcategories_id' => 9]) === [], 'Changed classification must be allowed');
$DB->configured = false;
expect(SolutionGuard::warnings($ticket) === [], 'Unconfigured entity must not be restricted');
echo "Solution guard tests passed.\n";
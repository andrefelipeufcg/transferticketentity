<?php

namespace Glpi\Controller {
    class AbstractController {}
}

namespace Glpi\Http {
    class RedirectResponse extends \Symfony\Component\HttpFoundation\Response
    {
        public function __construct(public string $url) {}
    }
}

namespace Symfony\Component\HttpFoundation {
    class Response {}
    class ParameterBag
    {
        public function __construct(private array $values) {}
        public function getInt(string $key, int $default = 0): int { return (int) ($this->values[$key] ?? $default); }
        public function getString(string $key): string { return (string) ($this->values[$key] ?? ''); }
    }
    class Request
    {
        public ParameterBag $request;
        public function __construct(array $values) { $this->request = new ParameterBag($values); }
        public function getBasePath(): string { return ''; }
    }
}

namespace Glpi {
    class Event
    {
        public static function getTable(): string { return 'glpi_events'; }
    }
}

namespace GlpiPlugin\Transferticketentity {
    class Profile
    {
        public static function checkTransferRight(string $right): void { \Session::checkRight($right, ALLSTANDARDRIGHT); }
        public static function hasTransferRight(string $right): bool { return \Session::haveRight($right, ALLSTANDARDRIGHT); }
    }
    class Entity
    {
        public static function getEntityGroups(int $id): array { return [['id' => 7]]; }
        public static function getEntityCategories(int $id): array { return []; }
    }
}

namespace {
    use GlpiPlugin\Transferticketentity\Controller\TicketController;
    use Symfony\Component\HttpFoundation\Request;

    define('ALLSTANDARDRIGHT', 1);
    define('UPDATE', 2);
    define('ERROR', 3);
    define('INFO', 4);

    function __($message, $domain = null) { return $message; }
    function htmlescape($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }

    class Session
    {
        public static array $messages = [];
        public static function checkRight(...$args): void {}
        public static function haveRight(...$args): bool { return true; }
        public static function getLoginUserID(): int { return 12; }
        public static function addMessageAfterRedirect($message, ...$args): void { self::$messages[] = $message; }
    }
    class Html { public static function getBackUrl(): string { return '/back'; } }
    class CommonITILObject { public const ASSIGNED = 2; public const INCOMING = 1; }
    class CommonITILActor { public const ASSIGN = 2; }
    class Planning { public const INFO = 0; }
    class SLM { public const TTO = 1; public const TTR = 2; }

    class FakeDB
    {
        public array $events = [];
        public array $ticketFields;
        public bool $failInsert = false;
        public bool $throwInsert = false;
        public bool $wrongEntity = false;
        public bool $failUpdate = false;
        public bool $requireGroup = false;
        public bool $solved = false;
        private array $snapshot;
        public function __construct()
        {
            $this->ticketFields = [
                'id' => 42, 'entities_id' => 1, 'itilcategories_id' => 0,
                'slas_id_tto' => 0, 'slas_id_ttr' => 0, 'time_to_own' => null,
                'time_to_resolve' => null, 'slalevels_id_ttr' => 0, 'sla_waiting_duration' => 0,
                'type' => 1,
            ];
        }
        public function request(array $query): \ArrayIterator
        {
            return new \ArrayIterator([[
                'allow_transfer' => 1, 'allow_entity_only_transfer' => (int) $this->requireGroup,
                'groups_id' => 7, 'justification_transfer' => 0,
                'keep_category' => 1, 'itilcategories_id' => 0, 'keep_sla' => 1,
            ]]);
        }
        public function beginTransaction(): void { $this->snapshot = [$this->ticketFields, $this->events]; }
        public function commit(): void {}
        public function rollBack(): void { [$this->ticketFields, $this->events] = $this->snapshot; }
        public function insert($table, $values): bool
        {
            if ($this->throwInsert) { throw new \RuntimeException('simulated database failure'); }
            if ($this->failInsert) { return false; }
            if ($table !== 'glpi_events') { throw new \RuntimeException('Unexpected table'); }
            $this->events[] = $values;
            return true;
        }
    }

    class Entity
    {
        private int $id;
        public function getFromDB($id): bool { $this->id = $id; return in_array($id, [1, 2], true); }
        public function getId(): int { return $this->id; }
        public function getName($options = []): string { return $this->id === 1 ? 'Root > Source' : 'Root > Destination'; }
    }
    class Ticket extends CommonITILObject
    {
        public array $fields;
        public function check($id, $right): void { $this->getFromDB($id); }
        public function getFromDB($id): bool { global $DB; $this->fields = $DB->ticketFields; return true; }
        public function getId(): int { return $this->fields['id']; }
        public function getEntityID(): int { return $this->fields['entities_id']; }
        public function isSolved(bool $includeClosed = false): bool { global $DB; return $DB->solved; }
        public function isUser($type, $userId): bool { return true; }
        public function haveAGroup($type, $groups): bool { return false; }
        public function update(array $input): bool
        {
            global $DB;
            if ($DB->failUpdate) { return false; }
            $DB->ticketFields['entities_id'] = $DB->wrongEntity ? 1 : $input['entities_id'];
            return true;
        }
        public function getITILTemplateToUse(...$args): object
        {
            return new class { public function isMandatoryField($field): bool { return false; } };
        }
    }
    class Ticket_User
    {
        public function find($criteria): array { return []; }
    }
    class Group
    {
        public function getFromDB($id): bool { return true; }
        public function getName(): string { return 'Default'; }
    }
    class Group_Ticket
    {
        private array $groups = [];
        public function find($criteria): array { return $this->groups; }
        public function add($input): bool { $this->groups[1] = ['groups_id' => $input['groups_id']]; return true; }
    }
    class TicketTask
    {
        public static array $tasks = [];
        public function add($input): bool { self::$tasks[] = $input; return true; }
    }
    class Toolbox
    {
        public static array $logs = [];
        public static bool $fail = false;
        public static bool $throw = false;
        public static function logInFile($name, $message, $force = false, $output = true): bool
        {
            if (self::$throw) { throw new \RuntimeException('simulated file failure'); }
            if (self::$fail) { return false; }
            self::$logs[] = [$name, $message, $force, $output];
            return true;
        }
    }

    require __DIR__ . '/../src/Controller/TicketController.php';

    function expect(bool $condition, string $message): void
    {
        if (!$condition) { throw new \RuntimeException($message); }
    }

    function transfer(array $values = []): void
    {
        (new TicketController())->transferTicket(new Request($values + [
            'ticket_id' => 42, 'entity_choice' => 2, 'category_choice' => 0, 'justification' => 'Necessário <teste>',
        ]));
    }

    $_SESSION = ['glpiname' => 'tech', 'glpi_currenttime' => '2026-11-06 12:00:00'];
    foreach ([false, true] as $requiredGroup) {
        $DB = new FakeDB();
        Toolbox::$logs = [];
        TicketTask::$tasks = [];
        $DB->requireGroup = $requiredGroup;
        transfer();
        expect($DB->ticketFields['entities_id'] === 2, 'Ticket was not transferred');
        $content = TicketTask::$tasks[0]['content'] ?? '';
        expect(str_contains($content, 'Transferred from entity Root &gt; Source to entity Root &gt; Destination'), 'Task must contain escaped source and destination.');
        expect(str_contains($content, 'Justification: Necessário &lt;teste&gt;'), 'Task must label and escape the justification.');
        expect(str_contains($content, 'in the group Default') === $requiredGroup, 'Task group must reflect the transfer.');
        expect(count($DB->events) === 1, 'Expected exactly one event');
        $event = $DB->events[0];
        expect($event['items_id'] === 42 && $event['type'] === 'Ticket' && $event['service'] === 'tracking' && $event['level'] === 4, 'Incorrect event metadata');
        foreach (['tech (user ID 12)', 'ticket 42', 'Root > Source (entity ID 1)', 'Root > Destination (entity ID 2)', 'Necessário <teste>'] as $part) {
            expect(str_contains($event['message'], $part), 'Missing event detail: ' . $part);
        }
        expect(count(Toolbox::$logs) === 1, 'Expected one file log');
        expect(Toolbox::$logs[0][0] === 'transferticketentity' && Toolbox::$logs[0][2] === true && Toolbox::$logs[0][3] === false, 'Incorrect file log options');
        $fileMessage = substr(Toolbox::$logs[0][1], 0, -1);
        expect(!str_starts_with($fileMessage, '"') && !str_ends_with($fileMessage, '"'), 'Unexpected surrounding quotes');
        expect(json_decode('"' . $fileMessage . '"', true, 512, JSON_THROW_ON_ERROR) === $event['message'], 'File log contents differ from event');
    }

    $DB = new FakeDB();
    transfer(['justification' => '']);
    expect(count($DB->events) === 1 && str_ends_with($DB->events[0]['message'], 'Justification: '), 'Empty justification was not logged');
    $baseLength = strlen($DB->events[0]['message']);

    $DB = new FakeDB();
    transfer(['justification' => "  first \"line\"\nsecond \\ line  "]);
    expect(str_ends_with($DB->events[0]['message'], "  first \"line\"\nsecond \\ line  "), 'Justification was not preserved');
    $fileMessage = substr(end(Toolbox::$logs)[1], 0, -1);
    expect(!str_contains($fileMessage, "\n"), 'Multiline justification created a new log entry');
    expect(json_decode('"' . $fileMessage . '"', true, 512, JSON_THROW_ON_ERROR) === $DB->events[0]['message'], 'Multiline justification not preserved in file log');

    $DB = new FakeDB();
    transfer(['justification' => str_repeat('x', 16383 - $baseLength)]);
    expect(count($DB->events) === 1 && mb_strlen($DB->events[0]['message']) === 16383 && str_ends_with($DB->events[0]['message'], 'x'), 'Maximum-size event was not kept whole');

    // Events are cut by characters (multibyte here), the file log keeps the whole message.
    $DB = new FakeDB();
    Toolbox::$logs = [];
    Session::$messages = [];
    transfer(['justification' => str_repeat('é', 20000)]);
    expect($DB->ticketFields['entities_id'] === 2, 'Oversized event blocked transfer');
    expect(count($DB->events) === 1 && mb_strlen($DB->events[0]['message']) === 16383, 'Oversized event was not shortened');
    expect(count(Toolbox::$logs) === 1 && count(Session::$messages) === 1, 'Oversized event changed the file log or the user message');
    $fileMessage = substr(Toolbox::$logs[0][1], 0, -1);
    expect(mb_strlen(json_decode('"' . $fileMessage . '"', true, 512, JSON_THROW_ON_ERROR)) === $baseLength + 20000, 'File log was shortened');

    foreach (['failUpdate', 'wrongEntity'] as $failure) {
        $DB = new FakeDB();
        Toolbox::$logs = [];
        $DB->$failure = true;
        transfer();
        expect($DB->ticketFields['entities_id'] === 1 && $DB->events === [], "$failure was not rolled back");
        expect(Toolbox::$logs === [], "$failure created a file log");
    }

    foreach (['failInsert', 'throwInsert'] as $failure) {
        $DB = new FakeDB();
        Toolbox::$logs = [];
        Session::$messages = [];
        $DB->$failure = true;
        transfer();
        expect($DB->ticketFields['entities_id'] === 2 && $DB->events === [], "$failure blocked transfer");
        expect(count(Toolbox::$logs) === 1 && count(Session::$messages) === 1, "$failure did not log to file silently");
    }

    foreach (['fail', 'throw'] as $failure) {
        $DB = new FakeDB();
        Toolbox::$$failure = true;
        Session::$messages = [];
        transfer();
        Toolbox::$$failure = false;
        expect($DB->ticketFields['entities_id'] === 2 && count($DB->events) === 1, 'File failure changed committed transfer');
        expect(count(Session::$messages) === 1 && str_contains(Session::$messages[0], 'Successful transfer'), 'File failure notified the user');
    }

    $DB = new FakeDB();
    $DB->solved = true;
    Session::$messages = [];
    transfer();
    expect($DB->ticketFields['entities_id'] === 1 && $DB->events === [], 'Solved ticket was transferred');
    expect(Session::$messages === ['Unauthorized transfer on solved or closed ticket.'], 'Solved ticket message missing');

    echo "Transfer event tests passed.\n";
}

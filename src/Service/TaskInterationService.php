<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Connection;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Messages\MessageInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;

class TaskInterationService
{

  private bool $notify = true;

  public function __construct(
    private EntityManagerInterface $manager,
    private Security $security,
    private StatusService $statusService,
    private DomainService $domainService,
    private PeopleService $peopleService,
    private FileService $fileService,
    private IntegrationService $integrationService,
    private AutomationMessagesService $automationMessagesService,
    private ?TicketRulesService $ticketRules = null,
    private ?TicketAttendanceService $attendance = null,
    private ?ConversationContextService $contexts = null,
    private ?PeopleRoleService $roles = null,
    private ?ConversationClassifierInterface $classifier = null,
    private ?ConfigService $configs = null,
  ) {}

  /** Days a closed request is reopened when the customer writes again (app-community#1813); 0 = never. */
  public const REOPEN_DAYS = 'ticket-reopen-days';
  public const DEFAULT_REOPEN_DAYS = 7;
  /** Requests that are reopened: AI and support conversations (a won/lost CRM deal keeps its result). */
  public const REOPEN_TYPES = ['ia', 'support'];

  public function addClientInteration(MessageInterface $message, Connection $connection, string $type): TaskInteration
  {

    $this->notify = false;
    $number = preg_replace('/\D/', '', $message->getOriginNumber());
    $name = '';
    $phone = [
      'ddi' => substr($number, 0, 2),
      'ddd' => substr($number, 2, 2),
      'phone' => substr($number, 4)
    ];
    $registredBy = $this->peopleService->discoveryPeople(null,  null,  $phone,  $name, null);
    $task = $this->discoveryOpenTask($connection->getPeople(), $registredBy, $registredBy, $type, $number);

    $this->automationMessagesService->receiveMessage($message, $connection, $task);

    return $this->addInteration($registredBy, $message, $task, $type, 'public');
  }

  /**
   * Every inbound customer message (WhatsApp official/QR or e-mail) enters here.
   *
   * - joins the customer's open conversation in ia|relationship|support, if any;
   * - otherwise opens one: "ia" with an AI assigned when the company has an AI configured;
   *   for humans, in the company's attendance context (app-community#1764). With more than one
   *   context enabled the request is born without context and answers with a simple menu (no AI);
   *   once the customer picks it, the same request gets the context and follows the normal flow
   *   (open status, responsible by the distribution rules or AI first, context welcome);
   * - remembers the destination and the connection it came through ("conn:{id}"),
   *   so every reply leaves through the same number/mailbox.
   */
  /**
   * @param array{thread?: list<string>, participants?: list<string>} $email e-mail only (app-community#1799):
   *        thread = Message-IDs this e-mail answers (In-Reply-To + References), so a reply of any participant
   *        lands on the request of that thread; participants = the other addresses in To/Cc, who get the answers.
   */
  public function receiveCustomerMessage(MessageInterface $message, Connection $connection, string $name, bool $aiAvailable, array $email = []): TaskInteration
  {
    $this->notify = false;
    try {
      $isEmail = method_exists($connection, 'isEmail') && $connection->isEmail();
      $origin = trim($message->getOriginNumber());
      if ($isEmail) {
        $destination = strtolower($origin);
        $client = $this->peopleService->discoveryPeople(null, $destination, [], $name ?: $destination, null);
      } else {
        $destination = preg_replace('/\D/', '', $origin);
        $phone = ['ddi' => substr($destination, 0, 2), 'ddd' => substr($destination, 2, 2), 'phone' => substr($destination, 4)];
        $client = $this->peopleService->discoveryPeople(null, null, $phone, $name, null);
      }
      $provider = $connection->getPeople();

      // E-mail reply: the request of the thread, whoever of the participants answered (app-community#1799).
      $task = $isEmail ? $this->findThreadTask($provider, (array) ($email['thread'] ?? [])) : null;
      $task = $task ?: $this->findOpenConversationTask($provider, $client);
      // A request of the last days comes back instead of a new one, without the menu (app-community#1813).
      $task = $task ?: $this->reopenRecent($provider, $client, $aiAvailable);
      $triage = null;
      if (!$task) {
        $type = 'ia';
        if (!$aiAvailable) {
          $contexts = $this->contexts ? $this->contexts->enabledContexts($provider) : [TicketRulesService::SUPPORT];
          $type = $contexts[0];
          // The department menu is for customers; the super admin goes straight to the first context (app-community#1812).
          if (count($contexts) > 1 && !$this->isSuperAdmin($client)) {
            $triage = $this->findOpenConversationTask($provider, $client, [ConversationContextService::TRIAGE_TYPE]);
            $body = (string) $message->getMessageContent()->getBody();
            // A menu option, else the AI reads the message: the menu only when the department is not clear (#1813).
            $choice = ($triage ? $this->contexts->resolveChoice($body, $contexts) : null) ?: $this->classify($provider, $body, $contexts);
            if (!$choice) {
              // First message, or a reply that is not an option: (re)send the menu.
              $menu = $this->contexts->menuText($contexts, (bool) $triage);
              $triage = $triage ?: $this->openConversation($provider, $client, ConversationContextService::TRIAGE_TYPE, $destination, $name, $isEmail);
              $this->rememberChannel($triage, $destination, $connection);
              $menuFor = $triage;
              return $this->addInteration($client, $message, $triage, 'comment', 'public');
            }
            $task = $triage
              ? $this->fillContext($triage, $choice)
              : $this->openConversation($provider, $client, $choice, $destination, $name, $isEmail);
            $welcomeFor = $task;
          }
        }
        if (!$task) {
          $task = $this->openConversation($provider, $client, $type, $destination, $name, $isEmail);
          if ($aiAvailable) $task->setAiAgent('auto');
        }
      }
      $this->rememberChannel($task, $destination, $connection);
      if ($isEmail) {
        foreach (array_slice(self::emailList((array) ($email['participants'] ?? [])), 0, 20) as $participant) {
          if ($participant !== $destination) $task->addAnnounce($participant);
        }
      }

      $interaction = $this->addInteration($client, $message, $task, 'comment', 'public');
      // The e-mail's Message-ID: the answer goes in the same thread and replies to it find this request.
      if ($isEmail && method_exists($message, 'getMessageId') && ($id = self::messageId((string) $message->getMessageId())) !== null) {
        $interaction->setExternalId($id);
        $this->manager->flush();
      }

      return $interaction;
    } finally {
      $this->notify = true;
      if (isset($menuFor, $menu)) $this->sendCompanyMessage($menuFor, $menu);
      if (isset($welcomeFor)) $this->sendContextWelcome($welcomeFor);
    }
  }

  private function isSuperAdmin(People $client): bool
  {
    try {
      return $this->roles !== null && $this->roles->isSuperAdmin($client);
    } catch (\Throwable) {
      return false;
    }
  }

  /** Department picked by the AI, if any; any failure just means "ask with the menu". */
  private function classify(People $provider, string $body, array $contexts): ?string
  {
    if (!$this->classifier || trim($body) === '') return null;
    try {
      $choice = $this->classifier->classify($provider, $body, $contexts);
    } catch (\Throwable) {
      return null;
    }

    return in_array($choice, $contexts, true) ? $choice : null;
  }

  public function reopenDays(People $provider): int
  {
    $value = $this->configs?->getConfig($provider, self::REOPEN_DAYS);
    if ($value === null || $value === '') return self::DEFAULT_REOPEN_DAYS;

    return max(0, min(90, (int) $value));
  }

  /**
   * The client's last AI/support request closed in the last days (ticket-reopen-days, default 7) is reopened,
   * so the conversation goes on there; the AI takes it back when it is the one attending.
   */
  private function reopenRecent(People $provider, People $client, bool $aiAvailable): ?Task
  {
    $days = $this->reopenDays($provider);
    if ($days <= 0) return null;

    $tasks = $this->manager->getRepository(Task::class)->createQueryBuilder('t')
      ->innerJoin('t.taskStatus', 's')
      ->where('t.provider = :provider AND t.client = :client')
      ->andWhere('t.type IN (:types) AND s.realStatus = :closed AND t.alterDate >= :since')
      ->setParameter('provider', $provider)->setParameter('client', $client)
      ->setParameter('types', self::REOPEN_TYPES)->setParameter('closed', 'closed')
      ->setParameter('since', new \DateTime("-{$days} days"))
      ->orderBy('t.alterDate', 'DESC')->setMaxResults(5)
      ->getQuery()->getResult();
    foreach ($tasks as $task) {
      if (!$task instanceof Task || self::isInternalChat($task)) continue;
      $task->setTaskStatus($this->statusService->discoveryStatus('open', 'open', (string) $task->getType()));
      $task->setAlterDate(new \DateTime('now'));
      // The AI triages the return (same subject continues here, a new one becomes its own
      // request, a confirmation closes it): also for support, and also on the official
      // channel where $aiAvailable is false but the company attends AI-first (#214).
      if ($aiAvailable || ($this->attendance && $task->getProvider()
        && $this->attendance->first($task->getProvider(), (string) $task->getType()) === 'ai'
        && $this->attendance->companyHasAi($task->getProvider()))) $task->setAiAgent('auto');
      $this->manager->flush();

      return $task;
    }

    return null;
  }

  private function openConversation(People $provider, People $client, string $type, string $destination, string $name, bool $isEmail): Task
  {
    $task = $this->discoveryOpenTask($provider, $client, $client, $type, $destination);
    if (!$task->getName())
      $task->setName(mb_substr(($isEmail ? 'E-mail ' : 'WhatsApp ') . ($name ?: $destination), 0, 50));

    return $task;
  }

  /** Destination and the connection it came through, so replies leave through the same number/mailbox. */
  private function rememberChannel(Task $task, string $destination, Connection $connection): void
  {
    $task->addAnnounce($destination);
    $task->addAnnounce(self::CONNECTION_MARKER . $connection->getId());
    $task->setAlterDate(new \DateTime('now'));
  }

  /**
   * The request born without context gets one and starts like a new request of that context:
   * open status, AI first or a responsible picked by the distribution rules (same as TaskService::prePersist).
   */
  public function fillContext(Task $task, string $type): Task
  {
    $task->setType($type);
    $task->setTaskStatus($this->statusService->discoveryStatus('open', 'open', $type));
    if (TicketRulesService::isTicket($task) && !$task->getTaskFor() && !$task->getAiAgent() && $task->getProvider()) {
      if ($this->attendance?->aiFirst($task)) {
        $task->setAiAgent('auto');
      } elseif ($responsible = $this->ticketRules?->pickResponsible($task)) {
        $task->setTaskFor($responsible);
      }
    }
    $this->manager->flush();

    return $task;
  }

  /** Human-first requests: the context's welcome (AI-first ones get it from McpChat before the first answer). */
  private function sendContextWelcome(Task $task): void
  {
    if (!$this->attendance || $task->getAiAgent() || !$task->getProvider()) return;
    $text = $this->attendance->welcome($task->getProvider(), (string) $task->getType());
    if ($text === null) return;
    $author = $this->attendance->aiPeople($task->getProvider(), (string) $task->getType());
    if ($this->manager->getRepository(TaskInteration::class)->count(['task' => $task, 'registeredBy' => $author]) > 0) return;

    $row = new TaskInteration();
    $row->setTask($task);
    $row->setRegisteredBy($author);
    $row->setType('comment');
    $row->setBody($text);
    $row->setVisibility('public');
    $this->manager->persist($row);
    $this->manager->flush();
  }

  /** Public message from the company itself (no AI involved); notifyClient delivers it. */
  private function sendCompanyMessage(Task $task, string $body): TaskInteration
  {
    $row = new TaskInteration();
    $row->setTask($task);
    $row->setRegisteredBy($task->getProvider());
    $row->setType('comment');
    $row->setBody($body);
    $row->setVisibility('public');
    $this->manager->persist($row);
    $this->manager->flush();

    return $row;
  }

  public function addInteration(People $registredBy, MessageInterface $message, Task $task, string $type, ?string $visibility = 'private'): TaskInteration
  {

    $file = null;
    $media = $message->getMessageContent()->getMedia();
    if ($media)
      $file = $this->fileService->addFile(
        $registredBy,
        pack("C*", ...$media->getData()),
        $type
      );

    $taskInteration = new TaskInteration();
    $taskInteration->setTask($task);
    $taskInteration->setType($type);
    $taskInteration->setVisibility($visibility);
    $taskInteration->setBody($message->getMessageContent()->getBody());
    $taskInteration->setRegisteredBy($registredBy);
    if ($file)
      $taskInteration->setFile($file);

    $this->manager->persist($taskInteration);
    $this->manager->flush();

    return $taskInteration;
  }

  public function discoveryOpenTask(People $provider, People $client, People $registredBy, string $type, ?string $announce = null): Task
  {

    $openStatus = $this->statusService->discoveryStatus('open', 'open', $type);
    $pendingStatus = $this->statusService->discoveryStatus('pending', 'pending', $type);

    $task = null;
    foreach ($this->manager->getRepository(Task::class)->findBy([
      'taskStatus' => [$openStatus, $pendingStatus],
      'provider' => $provider,
      'client' => $client,
      'registeredBy' => $registredBy,
      'type' => $type
    ], ['id' => 'DESC'], 20) as $candidate) {
      if (!self::isInternalChat($candidate)) {
        $task = $candidate;
        break;
      }
    }

    if (!$task) {
      $task = new Task();
      $task->setRegisteredBy($registredBy);
      $task->setProvider($provider);
      $task->setClient($client);
      $task->settype($type);
    }

    if ($announce) $task->addAnnounce($announce);
    $task->setTaskStatus($openStatus);
    $this->manager->persist($task);
    $this->manager->flush();

    return $task;
  }

  /** A WhatsApp connection of the company (any context: one number serves them all, app-community#1764). */
  public function searchConnectionFromPeople(People $people, $mainConnection = false): ?Connection
  {
    $channels = [Connection::CHANNEL_WHATSAPP_OFFICIAL, Connection::CHANNEL_WHATSAPP];
    $connection = $this->manager->getRepository(Connection::class)->findOneBy(['channel' => $channels, 'people' => $people]);
    if (!$connection && $mainConnection)
      $connection = $this->manager->getRepository(Connection::class)->findOneBy(['channel' => $channels, 'people' => $this->domainService->getPeopleDomain()->getPeople()]);

    return $connection;
  }

  /**
   * Conversation types that may receive a customer channel message (WhatsApp).
   * "ia" is the AI front door; relationship/support are human handoff targets.
   */
  public const CONVERSATION_TYPES = ['ia', 'relationship', 'support'];

  /** Announce marker "conn:{id}": the connection the conversation came through (replies use it). */
  public const CONNECTION_MARKER = 'conn:';

  /**
   * Finds the open/pending conversation of a customer with a company in any
   * conversation type, so a task handed off from the AI keeps receiving messages.
   */
  public function findOpenConversationTask(People $provider, People $client, array $types = self::CONVERSATION_TYPES): ?Task
  {
    $statuses = [];
    foreach ($types as $type) {
      $statuses[] = $this->statusService->discoveryStatus('open', 'open', $type);
      $statuses[] = $this->statusService->discoveryStatus('pending', 'pending', $type);
    }

    $tasks = $this->manager->getRepository(Task::class)->findBy([
      'taskStatus' => $statuses,
      'provider' => $provider,
      'client' => $client,
      'type' => $types,
    ], ['id' => 'DESC'], 20);
    $tasks = array_values(array_filter($tasks, static fn ($task): bool => $task instanceof Task && !self::isInternalChat($task)));
    if (count($tasks) < 2) return $tasks[0] ?? null;

    // Where the conversation is happening: the request with the latest public message. A request the AI just
    // opened apart (open_separate_request) must not take the customer's answer to the question asked here
    // (app-community#1826). Requests without public messages keep the newest-first order.
    $latest = $this->latestPublicInteractionIds($tasks);
    usort($tasks, static fn (Task $a, Task $b): int => [$latest[$b->getId()] ?? 0, $b->getId()] <=> [$latest[$a->getId()] ?? 0, $a->getId()]);

    return $tasks[0];
  }

  /**
   * @param list<Task> $tasks
   * @return array<int, int> task id => id of its latest public interaction
   */
  protected function latestPublicInteractionIds(array $tasks): array
  {
    $rows = $this->manager->getRepository(TaskInteration::class)->createQueryBuilder('i')
      ->select('IDENTITY(i.task) AS task, MAX(i.id) AS latest')
      ->where('i.task IN (:tasks) AND i.visibility = :public')
      ->setParameter('tasks', $tasks)->setParameter('public', 'public')
      ->groupBy('i.task')
      ->getQuery()->getScalarResult();
    $out = [];
    foreach ($rows as $row) {
      $out[(int) $row['task']] = (int) $row['latest'];
    }

    return $out;
  }

  /**
   * An employee's own /ai chat (announce {"channel":"mcp"}) is never a customer conversation: when the
   * employee also writes to the company's WhatsApp, the message opens/joins a real request instead.
   */
  public static function isInternalChat(Task $task): bool
  {
    $announce = $task->getAnnounce(true);

    return is_array($announce) && ($announce['channel'] ?? null) === 'mcp';
  }

  /**
   * Customer-channel reply for the task. Rules:
   * - only public interactions leave the system (private notes and the internal /ai chat never do);
   * - destinations come from announce (phones for WhatsApp, addresses for e-mail);
   * - the reply leaves through the connection the conversation came in ("conn:{id}"), else
   *   one of the company's connections (task type, then any), else the main domain.
   */
  public function notifyClient(TaskInteration $taskInteration): TaskInteration
  {
    if (!$this->notify) return $taskInteration;
    if ($taskInteration->getVisibility() !== 'public') return $taskInteration;

    $task = $taskInteration->getTask();
    $author = $taskInteration->getRegisteredBy();
    // The customer's own message is never echoed back to them.
    if ($author && $author->getId() === $task->getClient()?->getId()) return $taskInteration;

    // An employee answering the customer takes the conversation from the AI.
    // An employee answering the customer takes the conversation from the AI and becomes the responsible
    // (the AI person's own replies keep it attending).
    $provider = $task->getProvider();
    if ($author && $provider && $author->getId() !== $provider->getId() && $task->getAiAgent()
      && !$this->attendance?->isAiPeople($provider, $author)) {
      $task->setAiAgent(null);
      if (!$task->getTaskFor()) {
        $task->setTaskFor($author);
      }
      $this->manager->flush();
    }

    $announce = $task->getAnnounce(true);
    if (!array_is_list($announce)) return $taskInteration;

    $connection = $this->resolveNotifyConnection($task, $announce);
    if (!$connection) return $taskInteration;
    // Who answered, when the company shows it (app-community#1810).
    $label = $provider && $this->attendance ? $this->attendance->replyLabel($provider, $author) : null;

    if (method_exists($connection, 'isEmail') && $connection->isEmail()) {
      // One e-mail to everyone of the conversation, in the same thread (app-community#1799): the customer in
      // To, the other participants in Cc; In-Reply-To/References point to the last e-mails of the request.
      $destinations = $this->emailDestinations($announce);
      if ($destinations === []) return $taskInteration;
      $references = $this->threadIds($task);
      $from = (string) ($connection->getChannelConfigArray()['from_address'] ?? '');
      $domain = str_contains($from, '@') ? substr($from, strrpos($from, '@') + 1) : 'controleonline.com';
      $messageId = '<task-' . $task->getId() . '.' . $taskInteration->getId() . '.' . bin2hex(random_bytes(4)) . '@' . $domain . '>';
      $taskInteration->setExternalId($messageId);
      $this->manager->flush();
      $this->integrationService->addIntegration((string) json_encode([
        'connection_id' => $connection->getId(),
        'task_id' => $task->getId(),
        'to' => $destinations[0],
        'cc' => array_slice($destinations, 1),
        'subject' => 'Re: ' . $task->getName(),
        'message' => TicketAttendanceService::withLabel($label, (string) $taskInteration->getBody(), true),
        'message_id' => $messageId,
        'in_reply_to' => $references === [] ? null : end($references),
        'references' => $references,
      ], JSON_UNESCAPED_UNICODE), 'EmailOutbound', null, null, $task->getProvider());

      return $taskInteration;
    }

    $phone = $connection->getPhone();
    if (!$phone) return $taskInteration;
    $origin = $phone->getDdi() . $phone->getDdd() . $phone->getPhone();

    // task_id lets the sender report failures (e.g. outside Meta's 24h window) back to the team;
    // file_id sends the attachment (the official API uploads it as media).
    $file = $taskInteration->getFile();
    foreach ($this->phoneDestinations($announce) as $destination) {
      if ($origin == $destination) continue;
      $this->integrationService->addIntegration((string) json_encode([
        "action" => "sendMessage",
        "origin" => $origin,
        "destination" => $destination,
        "message" => TicketAttendanceService::withLabel($label, (string) $taskInteration->getBody()),
        "task_id" => $task->getId(),
        "file_id" => $file?->getId(),
        // The sender stores the WhatsApp message id here, for the delivery ticks (app-community#1783).
        "interaction_id" => $taskInteration->getId(),
      ]), 'WhatsApp', null, null, $task->getProvider());
    }

    return $taskInteration;
  }

  /**
   * The request of an e-mail thread: the one with an e-mail (received or sent) whose Message-ID is among the
   * ids this e-mail answers. Only the company's own requests; an AI/support request closed is reopened.
   *
   * @param list<string> $ids
   */
  public function findThreadTask(People $provider, array $ids): ?Task
  {
    $ids = array_values(array_filter(array_map(static fn ($id): ?string => self::messageId((string) $id), $ids)));
    if ($ids === []) return null;

    $interaction = $this->latestInteractionWithExternalId($provider, array_slice($ids, -50));
    $task = $interaction instanceof TaskInteration ? $interaction->getTask() : null;
    if (!$task instanceof Task || self::isInternalChat($task)) return null;

    $real = (string) $task->getTaskStatus()?->getRealStatus();
    if (!in_array($real, ['open', 'pending'], true) && in_array($task->getType(), self::REOPEN_TYPES, true)) {
      $task->setTaskStatus($this->statusService->discoveryStatus('open', 'open', (string) $task->getType()));
      $this->manager->flush();
    }

    return $task;
  }

  /** @param list<string> $ids */
  protected function latestInteractionWithExternalId(People $provider, array $ids): ?TaskInteration
  {
    return $this->manager->getRepository(TaskInteration::class)->createQueryBuilder('i')
      ->innerJoin('i.task', 't')
      ->where('i.externalId IN (:ids) AND t.provider = :provider')
      ->setParameter('ids', $ids)->setParameter('provider', $provider)
      ->orderBy('i.id', 'DESC')->setMaxResults(1)
      ->getQuery()->getOneOrNullResult();
  }

  /** Message-IDs of the request's e-mails, oldest first (last 10), for In-Reply-To / References. */
  private function threadIds(Task $task): array
  {
    $rows = $this->manager->getRepository(TaskInteration::class)->createQueryBuilder('i')
      ->select('i.externalId')
      ->where('i.task = :task AND i.externalId LIKE :mail')
      ->setParameter('task', $task)->setParameter('mail', '<%@%>')
      ->orderBy('i.id', 'DESC')->setMaxResults(10)
      ->getQuery()->getScalarResult();

    return array_reverse(array_values(array_filter(array_map(static fn (array $r): ?string => self::messageId((string) ($r['externalId'] ?? '')), $rows))));
  }

  /** "<id@host>" (angle brackets added when missing), or null when it is not a Message-ID. */
  public static function messageId(string $value): ?string
  {
    $value = trim($value, " \t\r\n<>");
    if ($value === '' || !str_contains($value, '@') || preg_match('/[\s<>]/', $value) || strlen($value) > 189) return null;

    return '<' . $value . '>';
  }

  /** @return list<string> valid, lowercase, unique e-mail addresses */
  public static function emailList(array $values): array
  {
    $out = [];
    foreach ($values as $value) {
      $value = strtolower(trim((string) $value));
      if (filter_var($value, FILTER_VALIDATE_EMAIL)) $out[] = $value;
    }

    return array_values(array_unique($out));
  }

  private function resolveNotifyConnection(Task $task, array $announce): ?Connection
  {
    $provider = $task->getProvider();
    foreach ($announce as $value) {
      if (is_string($value) && str_starts_with($value, self::CONNECTION_MARKER)) {
        $connection = $this->manager->getRepository(Connection::class)->find((int) substr($value, strlen(self::CONNECTION_MARKER)));
        if ($connection && $connection->getPeople()?->getId() === $provider?->getId()) return $connection;
      }
    }

    $wantsEmail = $this->phoneDestinations($announce) === [] && $this->emailDestinations($announce) !== [];
    foreach ($this->manager->getRepository(Connection::class)->findBy(['people' => $provider]) as $connection) {
      $isEmail = method_exists($connection, 'isEmail') && $connection->isEmail();
      if ($isEmail === $wantsEmail) return $connection;
    }

    return $wantsEmail ? null : $this->searchConnectionFromPeople($provider, true);
  }

  /** @return list<string> */
  public function phoneDestinations(array $announce): array
  {
    $out = [];
    foreach ($announce as $value) {
      if (is_scalar($value) && preg_match('/^\d{10,15}$/', (string) $value)) $out[] = (string) $value;
    }
    return array_values(array_unique($out));
  }

  /** @return list<string> */
  public function emailDestinations(array $announce): array
  {
    $out = [];
    foreach ($announce as $value) {
      if (is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL)) $out[] = strtolower($value);
    }
    return array_values(array_unique($out));
  }

  /**
   * API reads (FilterCollectionByExtension): private interactions (internal notes, internal /ai chats)
   * are visible only to their author and to employees of the task's provider. A customer reading
   * their own ticket never sees the provider's internal notes. Contexts without a user (workers) are untouched.
   */
  public function securityFilter(QueryBuilder $queryBuilder, $resourceClass = null, $applyTo = null, $rootAlias = null): void
  {
    $me = $this->peopleService->getMyPeople();
    if (!$me) return;
    $companies = $this->peopleService->getMyCompanies();

    $queryBuilder
      ->leftJoin(sprintf('%s.task', $rootAlias), 'tiSecurityTask')
      ->andWhere(sprintf(
        "%s.visibility <> 'private' OR %s.registeredBy = :tiSecurityMe OR tiSecurityTask.provider IN (:tiSecurityCompanies)",
        $rootAlias,
        $rootAlias
      ))
      // Only interactions of tasks the user can see (same rule as TaskService::securityFilter).
      ->andWhere(sprintf(
        'tiSecurityTask.provider IN (:tiSecurityCompanies) OR tiSecurityTask.client IN (:tiSecurityCompanies)'
          . ' OR tiSecurityTask.taskFor IN (:tiSecurityCompanies) OR tiSecurityTask.client = :tiSecurityMe'
          . ' OR tiSecurityTask.taskFor = :tiSecurityMe OR tiSecurityTask.registeredBy = :tiSecurityMe OR %s.registeredBy = :tiSecurityMe',
        $rootAlias
      ))
      ->setParameter('tiSecurityMe', $me)
      ->setParameter('tiSecurityCompanies', $companies ?: [0]);
  }

  public function prePersist(TaskInteration $taskInteration): TaskInteration
  {
    if (!$taskInteration->getRegisteredBy())
      $taskInteration->setRegisteredBy($this->security->getToken()->getUser()->getPeople());

    // Requests (relationship/support): on the company side only the context's responders (or the
    // company itself, i.e. its AI) may write; the customer side always may. Background jobs pass.
    $task = $taskInteration->getTask();
    $author = $taskInteration->getRegisteredBy();
    $user = $this->security->getToken()?->getUser();
    if ($this->ticketRules && is_object($user) && TicketRulesService::isTicket($task) && $author
      && !$this->ticketRules->canReply($task, $author)) {
      throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('Você não pode responder este chamado.');
    }

    return  $taskInteration;
  }

  public function postPersist(TaskInteration $taskInteration): TaskInteration
  {
    return $this->notifyClient($taskInteration);
  }
}

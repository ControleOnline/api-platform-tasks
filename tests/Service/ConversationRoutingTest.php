<?php

namespace ControleOnline\Tasks\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Status;
use ControleOnline\Entity\Task;
use ControleOnline\Service\AutomationMessagesService;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\FileService;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\StatusService;
use ControleOnline\Service\TaskInterationService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * A customer message joins the open request where the conversation is happening, not the newest one: a request
 * the AI opened apart must not take the answer to the question asked in the conversation (app-community#1826).
 */
final class ConversationRoutingTest extends TestCase
{
    public function testTheMessageJoinsTheRequestWithTheLatestPublicMessage(): void
    {
        $conversation = $this->task(76);
        $separate = $this->task(77);

        $service = $this->service([$separate, $conversation], [76 => 509, 77 => 0]);

        self::assertSame($conversation, $service->findOpenConversationTask($this->createStub(People::class), $this->createStub(People::class)));
    }

    public function testWhenTheTeamAnswersInTheSeparateRequestTheCustomerFollowsIt(): void
    {
        $conversation = $this->task(76);
        $separate = $this->task(77);

        $service = $this->service([$separate, $conversation], [76 => 509, 77 => 520]);

        self::assertSame($separate, $service->findOpenConversationTask($this->createStub(People::class), $this->createStub(People::class)));
    }

    public function testWithoutPublicMessagesTheNewestRequestWinsAndInternalChatsAreSkipped(): void
    {
        $internal = $this->task(90);
        $internal->setAnnounce(['channel' => 'mcp']);
        $newest = $this->task(80);
        $older = $this->task(70);

        $service = $this->service([$internal, $newest, $older], []);
        self::assertSame($newest, $service->findOpenConversationTask($this->createStub(People::class), $this->createStub(People::class)));

        $single = $this->service([$internal, $older], ['fail' => true]);
        self::assertSame($older, $single->findOpenConversationTask($this->createStub(People::class), $this->createStub(People::class)), 'one candidate: no extra query');
        self::assertNull($this->service([$internal], [])->findOpenConversationTask($this->createStub(People::class), $this->createStub(People::class)));
    }

    private function task(int $id): Task
    {
        $task = new Task();
        $task->setType('support');
        $task->setAnnounce(['5511999999999']);
        $property = new \ReflectionProperty(Task::class, 'id');
        $property->setValue($task, $id);

        return $task;
    }

    /** @param list<Task> $found newest first, as findBy returns them */
    private function service(array $found, array $latest): TaskInterationService
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn($found);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $statuses = $this->createStub(StatusService::class);
        $statuses->method('discoveryStatus')->willReturn(new Status());
        $deps = [
            $manager,
            $this->createStub(TokenStorageInterface::class),
            $statuses,
            $this->createStub(DomainService::class),
            $this->createStub(PeopleService::class),
            $this->createStub(FileService::class),
            $this->createStub(IntegrationService::class),
            $this->createStub(AutomationMessagesService::class),
        ];

        return new class ($latest, $deps) extends TaskInterationService {
            public function __construct(private array $latest, array $deps)
            {
                parent::__construct(...$deps);
            }

            protected function latestPublicInteractionIds(array $tasks): array
            {
                if (isset($this->latest['fail'])) {
                    throw new \LogicException('not expected');
                }

                return $this->latest;
            }
        };
    }
}

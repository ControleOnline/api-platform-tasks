<?php

namespace ControleOnline\Tasks\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Status;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Service\AutomationMessagesService;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\FileService;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\StatusService;
use ControleOnline\Service\TaskInterationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** E-mail conversations grouped by thread, with every participant (app-community#1799). */
final class EmailThreadTest extends TestCase
{
    public function testMessageIdsAreNormalizedWithAngleBrackets(): void
    {
        self::assertSame('<abc.123@mail.example.com>', TaskInterationService::messageId(' <abc.123@mail.example.com> '));
        self::assertSame('<abc@x.com>', TaskInterationService::messageId('abc@x.com'));
        self::assertNull(TaskInterationService::messageId('wamid.HBgM'), 'WhatsApp ids are not e-mail ids');
        self::assertNull(TaskInterationService::messageId(''));
        self::assertNull(TaskInterationService::messageId('<a b@x.com>'));
    }

    public function testParticipantsAreValidUniqueAddresses(): void
    {
        self::assertSame(['ana@x.com', 'bia@y.com'], TaskInterationService::emailList(['Ana@X.com', 'bia@y.com', 'ana@x.com', 'nao-e-email', '']));
    }

    public function testAReplyOfAnyParticipantFindsTheRequestOfTheThreadAndReopensIt(): void
    {
        $status = new Status();
        $status->setRealStatus('closed');
        $task = new Task();
        $task->setType('support');
        $task->setTaskStatus($status);
        $interaction = new TaskInteration();
        $interaction->setTask($task);

        $statuses = $this->createMock(StatusService::class);
        $statuses->expects(self::once())->method('discoveryStatus')->with('open', 'open', 'support')->willReturn(new Status());
        $service = $this->service($interaction, $statuses);

        self::assertSame($task, $service->findThreadTask($this->createStub(People::class), ['<first@x.com>', 'reply@y.com']));
        self::assertNull($service->findThreadTask($this->createStub(People::class), ['wamid.1', '']), 'no e-mail id: no lookup');
    }

    private function service(?TaskInteration $found, StatusService $statuses): TaskInterationService
    {
        $deps = [
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(TokenStorageInterface::class),
            $statuses,
            $this->createStub(DomainService::class),
            $this->createStub(PeopleService::class),
            $this->createStub(FileService::class),
            $this->createStub(IntegrationService::class),
            $this->createStub(AutomationMessagesService::class),
        ];

        return new class ($found, $deps) extends TaskInterationService {
            public function __construct(private ?TaskInteration $found, array $deps)
            {
                parent::__construct(...$deps);
            }

            protected function latestInteractionWithExternalId(People $provider, array $ids): ?TaskInteration
            {
                return $this->found;
            }
        };
    }
}

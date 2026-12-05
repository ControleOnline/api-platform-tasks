<?php

namespace ControleOnline\Tasks\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\AutomationMessagesService;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\FileService;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\PeopleService;
use ControleOnline\Service\StatusService;
use ControleOnline\Service\TaskInterationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** A closed AI/support request comes back when the customer writes within these days (app-community#1813). */
final class TicketReopenDaysTest extends TestCase
{
    public function testSevenDaysByDefaultAndTheConfiguredValueWithinLimits(): void
    {
        $company = $this->createStub(People::class);

        self::assertSame(7, $this->service(null)->reopenDays($company));
        self::assertSame(7, $this->service('')->reopenDays($company));
        self::assertSame(3, $this->service('3')->reopenDays($company));
        self::assertSame(0, $this->service('0')->reopenDays($company), '0 turns it off');
        self::assertSame(90, $this->service('500')->reopenDays($company));
        self::assertSame(0, $this->service('-2')->reopenDays($company));
    }

    public function testOnlyAiAndSupportRequestsAreReopened(): void
    {
        self::assertSame(['ia', 'support'], TaskInterationService::REOPEN_TYPES);
    }

    private function service(?string $value): TaskInterationService
    {
        $configs = $this->createStub(ConfigService::class);
        $configs->method('getConfig')->willReturn($value);

        return new TaskInterationService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(TokenStorageInterface::class),
            $this->createStub(StatusService::class),
            $this->createStub(DomainService::class),
            $this->createStub(PeopleService::class),
            $this->createStub(FileService::class),
            $this->createStub(IntegrationService::class),
            $this->createStub(AutomationMessagesService::class),
            configs: $configs,
        );
    }
}

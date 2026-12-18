<?php

namespace ControleOnline\Tasks\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\TicketAttendanceService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** AI resumes a human-pending request (api-platform-mcp#214): settings + pure decision. */
final class TicketAiResumeSettingsTest extends TestCase
{
    public function testDefaultsAreThirtyMinutesAndTwoMessages(): void
    {
        self::assertSame(
            ['minutes' => 30, 'messages' => 2, 'escalation_people' => []],
            $this->service(null)->resumeSettings(new People()),
        );
    }

    public function testReadsConfiguredValuesAndRejectsInvalidOnes(): void
    {
        $service = $this->service(['minutes' => 10, 'messages' => 3, 'escalation_people' => [7, 10, 7, 0]]);
        self::assertSame(
            ['minutes' => 10, 'messages' => 3, 'escalation_people' => [7, 10]],
            $service->resumeSettings(new People()),
        );
        $invalid = $this->service(['minutes' => 45, 'messages' => 9]);
        self::assertSame(30, $invalid->resumeSettings(new People())['minutes']);
        self::assertSame(2, $invalid->resumeSettings(new People())['messages']);
    }

    public function testResumesByMessageCountImmediately(): void
    {
        $now = new \DateTime('2026-12-18 10:00:00');
        $settings = ['minutes' => 30, 'messages' => 2];
        self::assertFalse(TicketAttendanceService::shouldResume(1, $now, $settings, $now));
        self::assertTrue(TicketAttendanceService::shouldResume(2, $now, $settings, $now));
        self::assertTrue(TicketAttendanceService::shouldResume(1, $now, ['minutes' => 30, 'messages' => 1], $now));
    }

    public function testResumesByWaitingTimeAndNeverWithoutUnansweredMessage(): void
    {
        $now = new \DateTime('2026-12-18 10:30:00');
        $settings = ['minutes' => 30, 'messages' => 3];
        self::assertTrue(TicketAttendanceService::shouldResume(1, new \DateTime('2026-12-18 10:00:00'), $settings, $now));
        self::assertFalse(TicketAttendanceService::shouldResume(1, new \DateTime('2026-12-18 10:01:00'), $settings, $now));
        self::assertFalse(TicketAttendanceService::shouldResume(0, new \DateTime('2026-12-18 09:00:00'), $settings, $now));
        self::assertFalse(TicketAttendanceService::shouldResume(1, new \DateTime('2026-12-18 09:00:00'), ['minutes' => 0, 'messages' => 3], $now));
    }

    private function service(?array $config): TicketAttendanceService
    {
        $configService = $this->createStub(ConfigService::class);
        $configService->method('getConfig')->willReturn($config);

        return new TicketAttendanceService($this->createStub(EntityManagerInterface::class), $configService);
    }
}

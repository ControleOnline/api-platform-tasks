<?php

namespace ControleOnline\Tasks\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\TicketAttendanceService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** Who answered, on top of the replies sent to the customer (app-community#1810). */
final class TicketReplyIdentificationTest extends TestCase
{
    public function testOffByDefault(): void
    {
        $service = $this->service([]);

        self::assertNull($service->replyLabel($this->people(1, 'Empresa', ''), $this->people(7, 'Ana Souza', 'Ana')));
        self::assertSame(['ai' => false, 'ai_label' => '', 'analyst' => false, 'analyst_show' => 'name'], $service->identification($this->people(1, 'Empresa', '')));
    }

    public function testAiUsesTheLabelOrItsNameAndAnalystsTheChosenForm(): void
    {
        $company = $this->people(1, 'Empresa', '');
        $ai = $this->people(50, 'Tião IA', '');
        $analyst = $this->people(7, 'Ana Souza', 'Ana');

        self::assertSame('Assistente', $this->service(['ai' => true, 'ai_label' => 'Assistente'])->replyLabel($company, $ai));
        self::assertSame('Tião IA', $this->service(['ai' => true])->replyLabel($company, $ai));
        self::assertNull($this->service(['analyst' => true])->replyLabel($company, $ai));
        self::assertSame('Ana Souza', $this->service(['analyst' => true])->replyLabel($company, $analyst));
        self::assertSame('Ana', $this->service(['analyst' => true, 'analyst_show' => 'alias'])->replyLabel($company, $analyst));
        self::assertSame('Ana Souza (Ana)', $this->service(['analyst' => true, 'analyst_show' => 'both'])->replyLabel($company, $analyst));
        // The company's own (automatic) messages never get a label.
        self::assertNull($this->service(['analyst' => true, 'ai' => true])->replyLabel($company, $company));
    }

    public function testLabelOnTop(): void
    {
        self::assertSame("*[Ana]*\nOlá", TicketAttendanceService::withLabel('Ana', 'Olá'));
        self::assertSame("[Ana]\nOlá", TicketAttendanceService::withLabel('Ana', 'Olá', true));
        self::assertSame('Olá', TicketAttendanceService::withLabel(null, 'Olá'));
    }

    private function service(array $identification): TicketAttendanceService
    {
        $config = $this->createStub(ConfigService::class);
        $config->method('getConfig')->willReturnCallback(static fn ($people, string $key) => match ($key) {
            TicketAttendanceService::IDENTIFICATION => $identification,
            TicketAttendanceService::CONFIG => ['support' => ['ai_people' => 50]],
            default => null,
        });

        return new TicketAttendanceService($this->createStub(EntityManagerInterface::class), $config);
    }

    private function people(int $id, string $name, string $alias): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);
        $people->method('getName')->willReturn($name);
        $people->method('getAlias')->willReturn($alias);

        return $people;
    }
}

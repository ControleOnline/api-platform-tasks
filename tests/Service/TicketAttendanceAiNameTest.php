<?php

namespace ControleOnline\Tasks\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\TicketAttendanceService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

/** Without a name configured in the MANAGER, the AI is called by the company's name (app-community#1771). */
final class TicketAttendanceAiNameTest extends TestCase
{
    public function testCompanyNamePrefersTheAlias(): void
    {
        self::assertSame('Controle Online', TicketAttendanceService::companyName($this->company('CONTROLE ONLINE LTDA', 'Controle Online')));
        self::assertSame('CONTROLE ONLINE LTDA', TicketAttendanceService::companyName($this->company('CONTROLE ONLINE LTDA', '')));
    }

    public function testOldGenericNameTakesTheCompanyName(): void
    {
        $ai = new People();
        $ai->setName('Assistente de Suporte IA');

        self::assertSame('Controle Online', $this->service($ai)->aiPeople($this->company('X', 'Controle Online'), 'support')->getName());
    }

    public function testConfiguredNameIsKept(): void
    {
        $ai = new People();
        $ai->setName('Tião');

        self::assertSame('Tião', $this->service($ai)->aiPeople($this->company('X', 'Controle Online'), 'support')->getName());
    }

    private function service(People $ai): TicketAttendanceService
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn($ai);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $config = $this->createStub(ConfigService::class);
        $config->method('getConfig')->willReturn(['support' => ['ai_people' => 106477]]);

        return new TicketAttendanceService($em, $config);
    }

    private function company(string $name, string $alias): People
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn(1);
        $company->method('getName')->willReturn($name);
        $company->method('getAlias')->willReturn($alias);

        return $company;
    }
}

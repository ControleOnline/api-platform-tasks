<?php

namespace ControleOnline\Tasks\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\ConversationContextService;
use PHPUnit\Framework\TestCase;

final class ConversationContextServiceTest extends TestCase
{
    private function service(?string $config): ConversationContextService
    {
        $configService = $this->createMock(ConfigService::class);
        $configService->method('getConfig')->willReturn($config);

        return new ConversationContextService($configService);
    }

    public function testDefaultsToSupportOnly(): void
    {
        self::assertSame(['support'], $this->service(null)->enabledContexts(new People()));
        self::assertSame(['support'], $this->service('["unknown"]')->enabledContexts(new People()));
    }

    public function testReadsEnabledContextsInOrder(): void
    {
        self::assertSame(['relationship', 'support'], $this->service('["relationship","support","support"]')->enabledContexts(new People()));
        self::assertSame(['support', 'relationship'], $this->service('support, relationship')->enabledContexts(new People()));
    }

    public function testMenuListsTheOptions(): void
    {
        $menu = $this->service(null)->menuText(['support', 'relationship']);

        self::assertStringContainsString("1 - Suporte\n2 - Comercial", $menu);
        self::assertStringStartsWith('Não entendi', $this->service(null)->menuText(['support', 'relationship'], true));
    }

    public function testResolvesTheCustomerChoice(): void
    {
        $service = $this->service(null);
        $contexts = ['support', 'relationship'];

        self::assertSame('support', $service->resolveChoice('1', $contexts));
        self::assertSame('relationship', $service->resolveChoice(' 2 ', $contexts));
        self::assertSame('relationship', $service->resolveChoice('Quero falar com o comercial', $contexts));
        self::assertSame('support', $service->resolveChoice('SUPORTE por favor', $contexts));
        self::assertNull($service->resolveChoice('3', $contexts));
        self::assertNull($service->resolveChoice('oi, bom dia', $contexts));
        self::assertNull($service->resolveChoice('', $contexts));
    }
}

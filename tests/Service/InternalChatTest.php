<?php

namespace ControleOnline\Tasks\Tests\Service;

use ControleOnline\Entity\Task;
use ControleOnline\Service\TaskInterationService;
use PHPUnit\Framework\TestCase;

final class InternalChatTest extends TestCase
{
    public function testOnlyTheEmployeeAiChatIsInternal(): void
    {
        $chat = (new Task())->setAnnounce(['channel' => 'mcp', 'ai_provider' => 'gemini', '5511971140832', 'conn:1']);
        self::assertTrue(TaskInterationService::isInternalChat($chat));

        self::assertFalse(TaskInterationService::isInternalChat((new Task())->setAnnounce(['5511971140832', 'conn:1'])));
        self::assertFalse(TaskInterationService::isInternalChat(new Task()));
    }
}

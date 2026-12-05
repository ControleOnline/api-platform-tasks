<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\People;

/**
 * Smart triage (app-community#1813): picks the department of a customer's message so the menu is only
 * sent when it is not clear. Implemented by the AI package (api-platform-mcp); without it, the menu is used.
 */
interface ConversationClassifierInterface
{
    /**
     * @param list<string> $contexts enabled contexts of the company (e.g. support, relationship)
     * @return string|null one of $contexts, or null when the message does not make the department clear
     */
    public function classify(People $company, string $message, array $contexts): ?string;
}

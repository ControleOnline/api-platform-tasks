<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\People;

/**
 * Attendance contexts a company serves on its customer channels (app-community#1764).
 *
 * The same number/mailbox serves every enabled context. When more than one is enabled, the
 * first message of a customer without an open conversation gets a simple menu (no AI) and the
 * reply decides where the request opens. Config `conversation-contexts` on the company:
 * a list of context keys, e.g. ["support", "relationship"]. Not configured: support only.
 */
class ConversationContextService
{
    public const CONFIG_KEY = 'conversation-contexts';
    public const TRIAGE_TYPE = 'triage';
    public const LABELS = [
        TicketRulesService::SUPPORT => 'Suporte',
        TicketRulesService::RELATIONSHIP => 'Comercial',
    ];
    public const DEFAULT_CONTEXTS = [TicketRulesService::SUPPORT];

    public function __construct(private ConfigService $configService) {}

    /** @return list<string> enabled context keys, in menu order */
    public function enabledContexts(?People $company): array
    {
        $value = $company ? $this->configService->getConfig($company, self::CONFIG_KEY) : null;
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : array_map('trim', explode(',', $value));
        }
        $contexts = [];
        foreach ((array) $value as $key) {
            if (is_string($key) && isset(self::LABELS[$key]) && !in_array($key, $contexts, true)) {
                $contexts[] = $key;
            }
        }

        return $contexts ?: self::DEFAULT_CONTEXTS;
    }

    /** @param list<string> $contexts */
    public function menuText(array $contexts, bool $invalidReply = false): string
    {
        $lines = [$invalidReply
            ? 'Não entendi a opção. Responda só com o número:'
            : 'Olá! Para agilizar seu atendimento, responda com o número da opção:'];
        foreach (array_values($contexts) as $i => $context) {
            $lines[] = ($i + 1) . ' - ' . self::LABELS[$context];
        }

        return implode("\n", $lines);
    }

    /**
     * The context the customer picked: the option number, or the option name.
     *
     * @param list<string> $contexts
     */
    public function resolveChoice(?string $reply, array $contexts): ?string
    {
        $reply = $this->normalize((string) $reply);
        if ($reply === '') {
            return null;
        }
        $contexts = array_values($contexts);
        if (preg_match('/^(\d{1,2})\b/', $reply, $m)) {
            return $contexts[(int) $m[1] - 1] ?? null;
        }
        foreach ($contexts as $context) {
            if (str_contains($reply, $this->normalize(self::LABELS[$context])) || str_contains($reply, $context)) {
                return $context;
            }
        }

        return null;
    }

    private function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);

        return $ascii !== false ? $ascii : $text;
    }
}

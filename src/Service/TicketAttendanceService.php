<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * How each kind of request (support, relationship) is attended, per company (config ticket-attendance):
 * - first: "ai" (default) — the company AI attends first (task.aiAgent, no responsible person) and hands
 *   off to a person when needed; "human" — straight to the responsible rule (TicketRulesService);
 * - welcome: message sent in the AI's name when the request starts;
 * - ai_people: the AI is a person of the company (employee link + bot user, like SkyNetService's bots),
 *   so its messages have an author with a name (renamable, e.g. "Tião IA") and a photo.
 */
class TicketAttendanceService
{
    use UserTimezoneResolverTrait;

    public const CONFIG = 'ticket-attendance';
    public const AI_PROVIDERS = 'ai-providers';
    /** Who answered, at the top of the replies sent to the customer (app-community#1810). */
    public const IDENTIFICATION = 'reply-identification';
    public const ANALYST_SHOW = ['name', 'alias', 'both'];
    private const DEFAULT_NAMES = [TicketRulesService::SUPPORT => 'Assistente de Suporte IA', TicketRulesService::RELATIONSHIP => 'Assistente Comercial IA'];

    public function __construct(
        private EntityManagerInterface $manager,
        private ConfigService $configService,
    ) {}

    public function first(People $company, string $type): string
    {
        return ($this->all($company)[$type]['first'] ?? 'ai') === 'human' ? 'human' : 'ai';
    }

    public function welcome(People $company, string $type): ?string
    {
        $text = trim((string) ($this->all($company)[$type]['welcome'] ?? ''));

        return $text !== '' ? $text : null;
    }

    /** True when the AI attends this request first (needs an AI configured for the company). */
    public function aiFirst(Task $task): bool
    {
        $company = $task->getProvider();

        return $company instanceof People && $this->first($company, (string) $task->getType()) === 'ai' && $this->companyHasAi($company);
    }

    /**
     * The AI person of this kind of request (created on first use). Its name is the one configured in the
     * MANAGER; without one, the company's name (app-community#1771). AI people still carrying the old
     * generic names ("Assistente de Suporte IA") take the company's name.
     */
    public function aiPeople(People $company, string $type): People
    {
        $id = (int) ($this->all($company)[$type]['ai_people'] ?? 0);
        $people = $id ? $this->manager->getRepository(People::class)->find($id) : null;
        if ($people instanceof People) {
            if (in_array(trim((string) $people->getName()), self::DEFAULT_NAMES, true)) {
                $people->setName(self::companyName($company));
                $this->manager->flush();
            }

            return $people;
        }

        $people = new People();
        $people->setName(self::companyName($company));
        $people->setPeopleType('F');
        $this->manager->persist($people);
        $link = new PeopleLink();
        $link->setCompany($company);
        $link->setPeople($people);
        $link->setLinkType('employee'); // EMPLOYEE_LINK is the list used in searches, not a value
        $this->manager->persist($link);
        $user = new User();
        $user->setUsername(mb_substr(sprintf('ia-%s-%d', $type, $company->getId()), 0, 50));
        $user->setHash(bin2hex(random_bytes(24)));
        $user->setPeople($people);
        $user->setTimezone($this->resolveDefaultTimezone());
        $this->manager->persist($user);
        $this->manager->flush();
        $this->store($company, [$type => ['ai_people' => $people->getId()]]);

        return $people;
    }

    public function isAiPeople(People $company, ?People $people): bool
    {
        if (!$people instanceof People) {
            return false;
        }
        foreach ($this->all($company) as $settings) {
            if ((int) ($settings['ai_people'] ?? 0) === (int) $people->getId()) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, array{first: string, welcome: ?string, ai_name: string, ai_people: int}> */
    public function settings(People $company): array
    {
        $out = [];
        foreach (TicketRulesService::TYPES as $type) {
            $out[$type] = [
                'first' => $this->first($company, $type),
                'welcome' => $this->welcome($company, $type),
                'ai_name' => $this->aiPeople($company, $type)->getName(),
                'ai_people' => $this->aiPeople($company, $type)->getId(),
            ];
        }

        return $out;
    }

    /** @param array<string, array{first?: string, welcome?: ?string, ai_name?: string}> $input */
    public function save(People $company, array $input): array
    {
        $changes = [];
        foreach (TicketRulesService::TYPES as $type) {
            $row = (array) ($input[$type] ?? []);
            if (array_key_exists('first', $row)) {
                $changes[$type]['first'] = $row['first'] === 'human' ? 'human' : 'ai';
            }
            if (array_key_exists('welcome', $row)) {
                $changes[$type]['welcome'] = mb_substr(trim((string) $row['welcome']), 0, 2000);
            }
            // Cleared name: back to the company's name.
            if (array_key_exists('ai_name', $row)) {
                $name = trim((string) $row['ai_name']);
                $this->aiPeople($company, $type)->setName(mb_substr($name !== '' ? $name : self::companyName($company), 0, 60));
                $this->manager->flush();
            }
        }
        $this->store($company, $changes);

        return $this->settings($company);
    }

    /** @return array{ai: bool, ai_label: string, analyst: bool, analyst_show: string} */
    public function identification(People $company): array
    {
        $value = $this->configService->getConfig($company, self::IDENTIFICATION, true);
        $value = is_array($value) ? $value : [];
        $show = (string) ($value['analyst_show'] ?? 'name');

        return [
            'ai' => (bool) ($value['ai'] ?? false),
            'ai_label' => mb_substr(trim((string) ($value['ai_label'] ?? '')), 0, 60),
            'analyst' => (bool) ($value['analyst'] ?? false),
            'analyst_show' => in_array($show, self::ANALYST_SHOW, true) ? $show : 'name',
        ];
    }

    /** @param array<string, mixed> $input */
    public function saveIdentification(People $company, array $input): array
    {
        $current = $this->identification($company);
        foreach (['ai', 'analyst'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $current[$flag] = (bool) $input[$flag];
            }
        }
        if (array_key_exists('ai_label', $input)) {
            $current['ai_label'] = mb_substr(trim((string) $input['ai_label']), 0, 60);
        }
        if (array_key_exists('analyst_show', $input) && in_array($input['analyst_show'], self::ANALYST_SHOW, true)) {
            $current['analyst_show'] = (string) $input['analyst_show'];
        }
        $this->configService->addConfig($company, self::IDENTIFICATION, (string) json_encode($current, JSON_UNESCAPED_UNICODE), $this->configService->discoveryModule('ui-crm'));

        return $current;
    }

    /**
     * Label of who answered (AI or analyst), or null when the company does not show it. The company itself
     * (automatic messages) and the customer never get a label.
     */
    public function replyLabel(People $company, ?People $author): ?string
    {
        if (!$author instanceof People || $author->getId() === $company->getId()) {
            return null;
        }
        $settings = $this->identification($company);
        if ($this->isAiPeople($company, $author)) {
            $label = $settings['ai'] ? ($settings['ai_label'] !== '' ? $settings['ai_label'] : trim((string) $author->getName())) : '';
        } else {
            $label = $settings['analyst'] ? self::analystLabel($author, $settings['analyst_show']) : '';
        }

        return $label !== '' ? $label : null;
    }

    public static function analystLabel(People $analyst, string $show): string
    {
        $name = trim((string) $analyst->getName());
        $alias = trim((string) $analyst->getAlias());

        return match ($show) {
            'alias' => $alias !== '' ? $alias : $name,
            'both' => $alias !== '' && $alias !== $name ? "{$name} ({$alias})" : $name,
            default => $name,
        };
    }

    /** The message with the label on top: bold on WhatsApp, plain on e-mail. */
    public static function withLabel(?string $label, string $body, bool $email = false): string
    {
        if ($label === null || $label === '' || trim($body) === '') {
            return $body;
        }

        return ($email ? "[{$label}]" : "*[{$label}]*") . "\n" . $body;
    }

    public static function companyName(People $company): string
    {
        $name = trim((string) ($company->getAlias() ?: $company->getName()));

        return mb_substr($name !== '' ? $name : 'Assistente', 0, 60);
    }

    /** An enabled provider with an API key in the company's ai-providers config. */
    public function companyHasAi(People $company): bool
    {
        $row = $this->manager->getRepository(Config::class)->findOneBy(['people' => $company, 'configKey' => self::AI_PROVIDERS]);
        $providers = $row ? json_decode((string) $row->getConfigValue(), true) : null;
        foreach (is_array($providers) ? $providers : [] as $config) {
            if (is_array($config) && !empty($config['enabled']) && !empty($config['api_key'])) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, array<string, mixed>> */
    private function all(People $company): array
    {
        $value = $this->configService->getConfig($company, self::CONFIG, true);

        return is_array($value) ? $value : [];
    }

    private function store(People $company, array $changes): void
    {
        $all = $this->all($company);
        foreach ($changes as $type => $values) {
            $all[$type] = array_merge((array) ($all[$type] ?? []), $values);
        }
        $this->configService->addConfig($company, self::CONFIG, (string) json_encode($all, JSON_UNESCAPED_UNICODE), $this->configService->discoveryModule('ui-crm'));
    }
}

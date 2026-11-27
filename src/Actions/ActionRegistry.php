<?php

declare(strict_types=1);

namespace FlowDesigner\Actions;

use Psr\Log\LoggerInterface;
use Throwable;

/** The system actions your application offers to processes. */
final class ActionRegistry
{
    public const KEY = '/^[a-z][a-z0-9_]{1,30}\.[a-z][a-z0-9_]{1,40}$/';

    /** @var array<string, Action> */
    private array $actions = [];

    public function __construct(private readonly ?LoggerInterface $logger = null)
    {
    }

    public function register(Action $action): void
    {
        $key = $action->key();
        if (!preg_match(self::KEY, $key)) {
            throw new \InvalidArgumentException('Action key must look like "module.action": ' . $key);
        }
        $this->actions[$key] = $action;
    }

    public function get(string $key): ?Action
    {
        return $this->actions[$key] ?? null;
    }

    /** @return array<string, Action> */
    public function all(): array
    {
        ksort($this->actions);

        return $this->actions;
    }

    /**
     * For the designer: every action with its title, description, outcomes and fields.
     *
     * @return list<array{key: string, module: string, title: string, description: string, outcomes: array<string, string>, params: list<array<string, mixed>>}>
     */
    public function catalog(string $tenant, string $locale): array
    {
        $out = [];
        foreach ($this->all() as $key => $action) {
            try {
                $about = $action->describe($locale);
                $out[] = ['key' => $key, 'module' => (string) strstr($key, '.', true), 'title' => (string) $about['title'],
                    'description' => (string) ($about['description'] ?? ''), 'outcomes' => (array) ($about['outcomes'] ?? []),
                    'params' => array_values($action->params($tenant, $locale))];
            } catch (Throwable $e) {
                $this->logger?->warning('flow-designer: action describe failed', ['action' => $key, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        return $out;
    }

    /** Outcomes of the action (without "failed"). @return list<string> */
    public function outcomes(string $key, string $locale = 'en'): array
    {
        $action = $this->get($key);

        return $action === null ? [] : array_keys((array) ($action->describe($locale)['outcomes'] ?? []));
    }

    /** Label of an outcome declared by any action, or null. */
    public function outcomeLabel(string $outcome, string $locale = 'en'): ?string
    {
        foreach ($this->actions as $action) {
            try {
                $label = $action->describe($locale)['outcomes'][$outcome] ?? null;
            } catch (Throwable) {
                $label = null;
            }
            if (is_string($label) && $label !== '') {
                return $label;
            }
        }

        return null;
    }
}

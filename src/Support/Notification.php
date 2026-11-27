<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

/**
 * A message for people: from a "notification" step or a reminder about an overdue task (type "escalation").
 * Texts are given in every configured locale ($titles['en'], $titles['uk'] …).
 */
final class Notification
{
    /**
     * @param list<string> $users
     * @param array<string, string> $titles
     * @param array<string, string> $bodies
     * @param array<string, string> $linkLabels
     * @param list<string> $channels Channel keys you declared in the Catalog (e.g. inbox, email)
     */
    public function __construct(
        public readonly string $tenant,
        public readonly array $users,
        public readonly array $titles,
        public readonly array $bodies,
        public readonly ?string $url = null,
        public readonly array $linkLabels = [],
        public readonly array $channels = [],
        public readonly string $type = 'notify',
        public readonly string $instanceId = '',
        public readonly string $node = '',
    ) {
    }

    public function title(string $locale, string $fallback = 'en'): string
    {
        return (string) ($this->titles[$locale] ?? $this->titles[$fallback] ?? reset($this->titles) ?: '');
    }

    public function body(string $locale, string $fallback = 'en'): string
    {
        return (string) ($this->bodies[$locale] ?? $this->bodies[$fallback] ?? reset($this->bodies) ?: '');
    }
}

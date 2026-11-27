<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

use FlowDesigner\Catalog;
use FlowDesigner\Config;

/**
 * Words for people: results of steps, events, states, log lines.
 *
 *   $labels = new Labels($catalog, $config, $translator);
 *   $labels->outcome('approved', 'uk');   // "погоджено"
 *   $labels->logLine($entry, 'uk');        // "Задачу завершено: погоджено"
 */
final class Labels
{
    private Texts $texts;

    public function __construct(private readonly Catalog $catalog, private readonly Config $config, private readonly Translator $translator = new Translator())
    {
        $this->texts = new Texts($config, $translator);
    }

    public function texts(): Texts
    {
        return $this->texts;
    }

    /** Label of a result: built-in, declared in the catalog, an event name, an action result, or the key itself. */
    public function outcome(string $outcome, ?string $locale = null): string
    {
        $locale ??= $this->config->locale;
        if ($outcome === '' || $outcome === '*') {
            return $this->translator->get('outcome.default', [], $locale);
        }
        $declared = $this->catalog->outcomes()[$outcome] ?? null;
        if ($declared !== null) {
            return $this->texts->of($declared, [], $locale);
        }
        if ($this->translator->has('outcome.' . $outcome, $locale) || $this->translator->has('outcome.' . $outcome)) {
            return $this->translator->get('outcome.' . $outcome, [], $locale);
        }
        $events = $this->catalog->events();
        if (isset($events[$outcome])) {
            return $this->texts->of($events[$outcome]['label'], [], $locale);
        }

        return $this->catalog->actions()->outcomeLabel($outcome, $locale) ?? $outcome;
    }

    public function event(string $event, ?string $locale = null): string
    {
        $events = $this->catalog->events();

        return isset($events[$event]) ? $this->texts->of($events[$event]['label'], [], $locale) : $event;
    }

    /** running, completed, cancelled, failed, paused */
    public function status(string $status, ?string $locale = null): string
    {
        return $this->translator->get('status.' . $status, [], $locale ?? $this->config->locale);
    }

    /** todo, active, done, cancelled, failed */
    public function stepStatus(string $status, ?string $locale = null): string
    {
        return $this->translator->get('step_status.' . $status, [], $locale ?? $this->config->locale);
    }

    public function failReason(string $reason, ?string $locale = null): string
    {
        $locale ??= $this->config->locale;

        return $this->translator->has('fail.' . $reason) ? $this->translator->get('fail.' . $reason, [], $locale) : $reason;
    }

    /** A history line in words. */
    public function logLine(\FlowDesigner\Model\LogEntry $entry, ?string $locale = null): string
    {
        $locale ??= $this->config->locale;
        $d = $entry->data;
        $replace = [
            'count' => (int) ($d['count'] ?? $d['recipients'] ?? $d['deferred'] ?? 0),
            'outcome' => isset($d['outcome']) ? $this->outcome((string) $d['outcome'], $locale) : '',
            'event' => isset($d['event']) ? $this->event((string) $d['event'], $locale) : '',
            'reason' => isset($d['reason']) ? $this->failReason((string) $d['reason'], $locale) : '',
            'name' => isset($d['name']) ? $this->texts()->of($d['name'], [], $locale) : (string) ($d['process'] ?? ''),
            'attempt' => (int) ($d['attempt'] ?? 0),
            'minutes' => (int) ($d['minutes'] ?? 0),
            'error' => (string) ($d['error'] ?? ''),
        ];
        $type = $entry->type;
        if ($type === 'step') {
            $replace['name'] = (string) ($d['type'] ?? '');
        }
        if (!$this->translator->has('log.' . $type)) {
            return $type;
        }

        return $this->translator->get('log.' . $type, $replace, $locale);
    }

    /** A date in the configured time zone and format. */
    public function date(?\DateTimeInterface $date): string
    {
        if ($date === null) {
            return '';
        }

        return \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone($this->config->timezone))->format($this->config->dateFormat);
    }
}

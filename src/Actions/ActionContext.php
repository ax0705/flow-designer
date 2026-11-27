<?php

declare(strict_types=1);

namespace FlowDesigner\Actions;

use FlowDesigner\Model\Subject;

/**
 * What an action gets: the tenant, the process and step, the attempt number, the subject, the start data,
 * the parameters from the designer (text placeholders already filled), who acted last.
 */
final class ActionContext
{
    /**
     * @param array<string, mixed> $data Data of the event that started the process
     * @param array<string, mixed> $params Values of the action fields
     */
    public function __construct(
        public readonly string $tenant,
        public readonly string $instanceId,
        public readonly string $node,
        public readonly int $visit,
        public readonly int $attempt,
        public readonly Subject $subject,
        public readonly array $data,
        public readonly array $params,
        public readonly ?string $actorId = null,
        public readonly ?string $actorName = null,
        public readonly ?string $runUrl = null,
        public readonly string $keyPrefix = 'flow',
        public readonly string $locale = 'en',
    ) {
    }

    /** Idempotency key of this step pass: "{prefix}:{instance}:{node}" (+ "~{visit}" when the process comes back to the step). */
    public function key(): string
    {
        return $this->keyPrefix . ':' . $this->instanceId . ':' . $this->node . ($this->visit > 1 ? '~' . $this->visit : '');
    }

    public function param(string $name, mixed $default = null): mixed
    {
        $value = $this->params[$name] ?? null;

        return $value === null || $value === '' ? $default : $value;
    }
}

<?php

declare(strict_types=1);

namespace FlowDesigner\Model;

/**
 * Whom or what a process is about: a person, a deal, an order… `type` + `ref` identify it in your application,
 * `label` is shown to people ({subject} in texts), `user` is the user id when the subject is a person
 * (then a step can be assigned to "the person the process is about").
 */
final class Subject
{
    public function __construct(
        public readonly string $type,
        public readonly string $ref,
        public readonly string $label = '',
        public readonly ?string $user = null,
    ) {
    }

    /** @param array{type?: mixed, ref?: mixed, label?: mixed, user?: mixed} $data */
    public static function fromArray(array $data): self
    {
        $user = $data['user'] ?? null;

        return new self(
            mb_substr(trim((string) ($data['type'] ?? '')), 0, 32),
            mb_substr(trim((string) ($data['ref'] ?? '')), 0, 64),
            mb_substr((string) ($data['label'] ?? ''), 0, 250),
            $user === null || $user === '' || $user === 0 || $user === '0' ? null : mb_substr((string) $user, 0, 64),
        );
    }

    /** @return array{type: string, ref: string, label: string, user: ?string} */
    public function toArray(): array
    {
        return ['type' => $this->type, 'ref' => $this->ref, 'label' => $this->label, 'user' => $this->user];
    }

    public function isValid(): bool
    {
        return $this->type !== '' && $this->ref !== '';
    }
}

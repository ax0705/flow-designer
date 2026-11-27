<?php

declare(strict_types=1);

namespace FlowDesigner\Actions;

/**
 * A "system action": something your application does by itself as a step of a process
 * (send a document, create a deal, add a number to a call list…). Register it in the ActionRegistry —
 * it appears in the designer palette under "System action" with its own fields.
 *
 * Make run() idempotent: the same step may be run again after a failure or a retry. Use $context->key()
 * as an idempotency key ("did I already create a ticket for this key?").
 */
interface Action
{
    /** "module.action": lowercase latin letters, digits, underscore; e.g. "crm.create_deal". */
    public function key(): string;

    /**
     * @return array{title: string, description: string, outcomes: array<string, string>}
     *         outcomes: results the action may return (besides "failed", which every action has) => label
     */
    public function describe(string $locale): array;

    /**
     * Fields shown in the designer for this action.
     *
     * @return list<array{name: string, type: string, label: string, help?: string, required?: bool,
     *              options?: list<array{value: string, label: string}>, default?: string|int|float|bool|null, placeholder?: string}>
     *         type: select | text | textarea | number | bool. Text fields support {placeholders}.
     */
    public function params(string $tenant, string $locale): array;

    public function run(ActionContext $context): ActionResult;
}

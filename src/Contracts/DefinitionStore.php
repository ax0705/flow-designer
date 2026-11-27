<?php

declare(strict_types=1);

namespace FlowDesigner\Contracts;

use FlowDesigner\Model\Definition;

/**
 * Authoring definitions in the designer: a draft per tenant and key, publishing creates a new version.
 * Used by FlowDesigner\Designer\Definitions. PdoStore and MemoryStore implement it.
 */
interface DefinitionStore
{
    public function draft(string $tenant, string $key): ?Definition;

    /** Insert or update the draft (status "draft"). Sets $id when inserted. */
    public function saveDraft(Definition $draft): void;

    public function deleteDraft(string $tenant, string $key): void;

    /** The tenant's latest published version (own, not a shared template). */
    public function latestPublished(string $tenant, string $key): ?Definition;

    /** Archive the previous published version and save $definition as published with the next version number. */
    public function publish(Definition $definition): Definition;

    /**
     * Current definitions of the tenant: the latest published version of each key plus drafts never published.
     *
     * @return list<Definition>
     */
    public function definitions(string $tenant): array;

    public function setEnabled(string $tenant, string $key, bool $enabled): void;

    /** Delete all versions and the draft (running processes keep their copy of the graph only if your store keeps old rows). */
    public function deleteDefinition(string $tenant, string $key): void;
}

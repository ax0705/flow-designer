<?php

declare(strict_types=1);

namespace FlowDesigner\Contracts;

use FlowDesigner\Model\Instance;
use FlowDesigner\Support\Assignment;

/**
 * Your people directory: turns the selectors of a "who" field into user ids.
 *
 * A "who" field in a schema looks like ['role' => 'manager', 'owner' => true, 'users' => ['15'], 'actor' => true].
 * The engine handles the built-in keys itself (actor, subject, users); everything else — the selectors you declared
 * in the Catalog — comes here. Return the users, or a queue (a group/position) to get one task for the whole group.
 */
interface Directory
{
    /**
     * @param array<string, string|bool> $selectors Only the keys you declared in Catalog::selector()/flag()
     */
    public function resolve(string $tenant, array $selectors, Instance $instance, int $limit): Assignment;
}

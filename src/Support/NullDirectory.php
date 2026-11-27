<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

use FlowDesigner\Contracts\Directory;
use FlowDesigner\Model\Instance;

/** Default directory: nobody is found by selectors (only actor / subject / users work). */
final class NullDirectory implements Directory
{
    public function resolve(string $tenant, array $selectors, Instance $instance, int $limit): Assignment
    {
        return Assignment::nobody();
    }
}

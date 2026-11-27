<?php

declare(strict_types=1);

namespace FlowDesigner\Contracts;

/** Ids of new process instances (shown in links, so keep them short and not guessable). Default: Support\RandomIdGenerator. */
interface IdGenerator
{
    public function next(): string;
}

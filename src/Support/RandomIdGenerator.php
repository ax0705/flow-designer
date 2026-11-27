<?php

declare(strict_types=1);

namespace FlowDesigner\Support;

use FlowDesigner\Contracts\IdGenerator;

final class RandomIdGenerator implements IdGenerator
{
    private const ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';

    public function next(): string
    {
        $out = '';
        for ($i = 0; $i < 10; $i++) {
            $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $out;
    }
}

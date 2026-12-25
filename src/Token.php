<?php

namespace Ruleforge;

class Token
{
    public function __construct(
        public readonly string $type,
        public readonly mixed $value,
        public readonly int $start,
        public readonly int $end
    ) {
    }

    public function is(string $type, ?string $value = null): bool
    {
        return $this->type === $type && ($value === null || $this->value === $value);
    }
}

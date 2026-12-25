<?php

namespace Ruleforge;

class SyntaxError extends \Exception
{
    public function __construct(
        public readonly string $key,
        public readonly int $pos,
        public readonly array $params = [],
        public readonly ?Token $token = null
    ) {
        parent::__construct($key);
    }
}

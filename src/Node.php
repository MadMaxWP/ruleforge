<?php

namespace Ruleforge;

/**
 * Types: atom, array, call, index, unary, keyword, not, pow, mul, sum,
 * compare, logic, if, assign, assignindex, append, statements
 */
class Node
{
    /** how many pairs of brackets are around it */
    public int $brackets = 0;
    /** the place without those brackets */
    public int $innerStart;
    public int $innerEnd;

    /** @param (Node|null)[] $children */
    public function __construct(
        public readonly string $type,
        public array $children,
        public int $start,
        public int $end,
        public readonly string $op = '',
        public readonly ?Token $token = null
    ) {
        $this->innerStart = $start;
        $this->innerEnd = $end;
    }

    public function isVar(?string $name = null): bool
    {
        return $this->token?->type === 'id' && ($name === null || $this->name() === $name);
    }

    public function isString(): bool
    {
        return $this->token?->type === 'string';
    }

    public function isNumber(): bool
    {
        return $this->token?->type === 'int' || $this->token?->type === 'float'
            || $this->type === 'unary' && $this->children[0]->isNumber();
    }

    /** name of a variable, always small letters */
    public function name(): string
    {
        return strtolower((string)$this->token?->value);
    }

    /** plain value of a string, number, true, false or null */
    public function value(): mixed
    {
        if ($this->type === 'unary') {
            $value = $this->children[0]->value();
            return $this->op === '-' ? -(is_string($value) ? (float)$value : $value) : $value;
        }
        return match ($this->token?->type) {
            'string', 'int', 'float' => $this->token->value,
            'keyword' => ['true' => true, 'false' => false][$this->token->value] ?? null,
            default => null,
        };
    }

    public function isLiteral(): bool
    {
        return $this->isString() || $this->isNumber() || $this->token?->type === 'keyword';
    }

    /** @return \Generator<Node> this node and everything under it */
    public function walk(): \Generator
    {
        yield $this;
        foreach ($this->children as $child) {
            if ($child) {
                yield from $child->walk();
            }
        }
    }

    public function source(string $code): string
    {
        return substr($code, $this->start, $this->end - $this->start);
    }

    /** to compare two pieces, spacing and comments don't matter */
    public function shape(): string
    {
        $value = $this->token ? $this->token->type . ':' . ($this->isVar() ? $this->name() : var_export($this->token->value, true)) : '';
        $op = $this->op === '=' ? '==' : $this->op;
        return $this->type . $op . $value . '(' . implode(',', array_map(static fn ($c) => $c?->shape() ?? '', $this->children)) . ')';
    }

    /** operands of a chain like a & b & c, in order. @return Node[] */
    public function chain(): array
    {
        if ($this->type !== 'logic' || $this->op === '^') {
            return [$this];
        }
        [$left, $right] = $this->children;
        $same = $left->type === 'logic' && $left->op === $this->op && !$left->brackets;
        return [...($same ? $left->chain() : [$left]), $right];
    }
}

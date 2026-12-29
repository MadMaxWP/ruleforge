<?php

namespace Ruleforge;

/** A value inside a running filter. Types: string, int, float, bool, null, array, undefined */
class Value
{
    public function __construct(public readonly string $type, public readonly mixed $data = null)
    {
    }

    public static function from(mixed $value): self
    {
        return match (true) {
            is_string($value) => new self('string', $value),
            is_int($value) => new self('int', $value),
            is_float($value) => new self('float', $value),
            is_bool($value) => new self('bool', $value),
            is_array($value) => new self('array', array_map(self::from(...), array_values($value))),
            default => new self('null'),
        };
    }

    public function bool(): bool
    {
        return $this->type === 'array' ? $this->data !== [] : (bool)$this->data;
    }

    public function string(): string
    {
        if ($this->type === 'array') {
            return implode('', array_map(static fn (self $item) => $item->string() . "\n", $this->data));
        }
        return (string)$this->data;
    }

    public function int(): int
    {
        return $this->type === 'array' ? count($this->data) : (int)$this->data;
    }

    public function number(): int|float
    {
        return in_array($this->type, ['int', 'bool', 'null'], true)
            ? $this->int()
            : ($this->type === 'array' ? (float)count($this->data) : (float)$this->data);
    }

    /** the extension keeps the type, so -"5" + 3 is "-53" */
    public function minus(): self
    {
        return match ($this->type) {
            'undefined' => $this,
            'int' => self::from(-$this->data),
            'array' => new self('array', []),
            default => new self($this->type, -(float)$this->data),
        };
    }

    public function native(): mixed
    {
        return match ($this->type) {
            'array' => array_map(static fn (self $item) => $item->native(), $this->data),
            'string' => $this->string(),
            'bool' => $this->bool(),
            'null', 'undefined' => null,
            default => $this->data,
        };
    }

    public function undefined(): bool
    {
        if ($this->type === 'array') {
            foreach ($this->data as $item) {
                if ($item->undefined()) {
                    return true;
                }
            }
        }
        return $this->type === 'undefined';
    }

    public function equals(self $other, bool $strict = false): bool
    {
        if ($this->type === 'array' && $other->type === 'array') {
            if (count($this->data) !== count($other->data)) {
                return false;
            }
            foreach ($this->data as $i => $item) {
                if (!$item->equals($other->data[$i], $strict)) {
                    return false;
                }
            }
            return true;
        }
        if ($this->type === 'array' || $other->type === 'array') {
            // only an empty list can equal something else, and only false or null
            [$list, $single] = $this->type === 'array' ? [$this, $other] : [$other, $this];
            return !$strict && $list->data === [] && ($single->type === 'null' || $single->data === false);
        }
        // the extension compares a text after a minus as the number it now is, so -"5" == "-5" is false
        $text = static fn (self $value) => $value->type === 'string' ? $value->data : $value->string();
        return (!$strict || $this->type === $other->type) && $text($this) === $text($other);
    }
}

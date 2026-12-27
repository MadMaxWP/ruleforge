<?php

namespace Ruleforge;

/** Turns the rules into a tree. Follows AFPTreeParser of the extension level by level. */
class Parser
{
    private const EQUALITY = ['==', '===', '!=', '!==', '='];
    private const ORDER = ['<', '>', '<=', '>='];
    private const MAX_DEPTH = 300;

    /** @var Token[] */
    private array $tokens;
    private int $i;
    private Token $cur;
    private int $depth;
    private string $code;
    /** @var Token[] */
    public array $comments = [];

    public function parse(string $code): ?Node
    {
        $tokenizer = new Tokenizer();
        $this->tokens = $tokenizer->tokenize($code);
        $this->comments = $tokenizer->comments;
        $this->code = $code;
        $this->i = 0;
        $this->depth = 0;
        $this->cur = $this->tokens[0];

        $root = $this->statements();
        if ($this->cur->type !== 'end') {
            throw $this->error('error-unexpected');
        }
        return $root;
    }

    private function move(): void
    {
        $this->cur = $this->tokens[min(++$this->i, count($this->tokens) - 1)];
    }

    private function peek(): Token
    {
        return $this->tokens[min($this->i + 1, count($this->tokens) - 1)];
    }

    private function prevEnd(): int
    {
        return $this->tokens[max(0, $this->i - 1)]->end;
    }

    private function error(string $key, array $params = []): SyntaxError
    {
        if ($this->cur->type === 'end' && $key === 'error-unexpected') {
            $key = 'error-ends-early';
        }
        return new SyntaxError($key, $this->cur->start, [...$params, (string)$this->cur->value], $this->cur);
    }

    private function expect(string $type, string $value): void
    {
        if (!$this->cur->is($type, $value)) {
            throw $this->error($this->cur->type === 'end' ? 'error-expected-end' : 'error-expected', [$value]);
        }
        $this->move();
    }

    private function statements(): ?Node
    {
        if (++$this->depth > self::MAX_DEPTH) {
            throw $this->error('error-too-deep');
        }
        $list = [];
        while (true) {
            if ($this->cur->is('punct', ';')) {
                $this->move();
                continue;
            }
            if ($this->cur->type === 'end' || $this->cur->is('punct', ')')) {
                break;
            }
            $list[] = $this->assignment();
            if (!$this->cur->is('punct', ';')) {
                break;
            }
        }
        $this->depth--;
        if (count($list) < 2) {
            return $list[0] ?? null;
        }
        return new Node('statements', $list, $list[0]->start, end($list)->end);
    }

    private function assignment(): Node
    {
        if ($this->cur->type === 'id') {
            $name = $this->cur;
            $state = $this->i;
            $this->move();
            if ($this->cur->is('op', ':=')) {
                $this->move();
                $value = $this->assignment();
                return new Node('assign', [$value], $name->start, $value->end, '', $name);
            }
            if ($this->cur->is('punct', '[')) {
                $this->move();
                $index = $this->cur->is('punct', ']') ? null : $this->statements();
                if (!$this->cur->is('punct', ']')) {
                    throw $this->error('error-expected', [']']);
                }
                $this->move();
                if ($this->cur->is('op', ':=')) {
                    $this->move();
                    $value = $this->assignment();
                    return $index
                        ? new Node('assignindex', [$index, $value], $name->start, $value->end, '', $name)
                        : new Node('append', [$value], $name->start, $value->end, '', $name);
                }
            }
            $this->i = $state;
            $this->cur = $this->tokens[$state];
        }
        return $this->conditional();
    }

    private function conditional(): Node
    {
        $start = $this->cur->start;
        if ($this->cur->is('keyword', 'if')) {
            $this->move();
            $if = $this->logic();
            $this->expect('keyword', 'then');
            $then = $this->conditional();
            $else = null;
            if ($this->cur->is('keyword', 'else')) {
                $this->move();
                $else = $this->conditional();
            }
            $this->expect('keyword', 'end');
            return new Node('if', [$if, $then, $else], $start, $this->prevEnd(), 'if');
        }

        $if = $this->logic();
        if ($this->cur->is('op', '?')) {
            $this->move();
            $then = $this->conditional();
            $this->expect('op', ':');
            $else = $this->conditional();
            return new Node('if', [$if, $then, $else], $start, $else->end, '?');
        }
        return $if;
    }

    private function logic(): Node
    {
        return $this->leftToRight('logic', ['&', '|', '^'], fn () => $this->compare());
    }

    private function compare(): Node
    {
        $left = $this->sum();
        $allowed = [...self::EQUALITY, ...self::ORDER];
        while ($this->cur->type === 'op' && in_array($this->cur->value, $allowed, true)) {
            $op = $this->cur->value;
            // a < b == c is fine, a < b < c is not
            $allowed = array_diff($allowed, in_array($op, self::EQUALITY, true) ? self::EQUALITY : self::ORDER);
            $this->move();
            $right = $this->sum();
            $left = new Node('compare', [$left, $right], $left->start, $right->end, $op);
        }
        return $left;
    }

    private function sum(): Node
    {
        return $this->leftToRight('sum', ['+', '-'], fn () => $this->multiply());
    }

    private function multiply(): Node
    {
        return $this->leftToRight('mul', ['*', '/', '%'], fn () => $this->leftToRight('pow', ['**'], fn () => $this->not()));
    }

    private function leftToRight(string $type, array $ops, callable $next): Node
    {
        $left = $next();
        while ($this->cur->type === 'op' && in_array($this->cur->value, $ops, true)) {
            $op = $this->cur->value;
            $this->move();
            $right = $next();
            $left = new Node($type, [$left, $right], $left->start, $right->end, $op);
        }
        return $left;
    }

    private function not(): Node
    {
        if ($this->cur->is('op', '!')) {
            $start = $this->cur->start;
            $this->move();
            $child = $this->keyword();
            return new Node('not', [$child], $start, $child->end);
        }
        return $this->keyword();
    }

    private function keyword(): Node
    {
        $left = $this->unary();
        if ($this->cur->type === 'keyword' && isset(Evaluator::KEYWORDS[$this->cur->value])) {
            $op = $this->cur->value;
            $this->move();
            $right = $this->unary();
            return new Node('keyword', [$left, $right], $left->start, $right->end, $op);
        }
        return $left;
    }

    private function unary(): Node
    {
        if ($this->cur->is('op', '+') || $this->cur->is('op', '-')) {
            $op = $this->cur;
            $this->move();
            $child = $this->index();
            return new Node('unary', [$child], $op->start, $child->end, $op->value);
        }
        return $this->index();
    }

    private function index(): Node
    {
        $node = $this->brackets();
        while ($this->cur->is('punct', '[')) {
            $this->move();
            $index = $this->statements();
            if (!$index) {
                throw $this->error('error-unexpected');
            }
            $this->expect('punct', ']');
            $node = new Node('index', [$node, $index], $node->start, $this->prevEnd());
        }
        return $node;
    }

    private function brackets(): Node
    {
        if (!$this->cur->is('punct', '(')) {
            return $this->call();
        }
        $start = $this->cur->start;
        $this->move();
        $node = $this->statements();
        if (!$node) {
            throw $this->error('error-unexpected');
        }
        $this->expect('punct', ')');
        $node->brackets++;
        $node->start = $start;
        $node->end = $this->prevEnd();
        return $node;
    }

    private function call(): Node
    {
        if ($this->cur->type !== 'id' || !$this->peek()->is('punct', '(')) {
            return $this->atom();
        }
        // return (a) looks like one, and nothing with this name can be saved
        if (Extra::isCall($this->cur->value)) {
            throw $this->error('error-unexpected');
        }
        $name = $this->cur;
        $this->move();
        $args = [];
        do {
            $this->move();
            $arg = $this->statements();
            if ($arg) {
                $args[] = $arg;
            } elseif ($args && (Evaluator::ARGS[$name->value][1] ?? null) !== INF) {
                throw $this->error('error-unexpected');
            }
        } while ($this->cur->is('punct', ','));
        $this->expect('punct', ')');
        return new Node('call', $args, $name->start, $this->prevEnd(), $name->value, new Token('function', $name->value, $name->start, $name->end));
    }

    private function atom(): Node
    {
        $token = $this->cur;
        if ($token->is('punct', '[')) {
            $items = [];
            $this->move();
            while (!$this->cur->is('punct', ']')) {
                $items[] = $this->assignment();
                if ($this->cur->is('punct', ',')) {
                    $this->move();
                } elseif (!$this->cur->is('punct', ']')) {
                    throw $this->error('error-expected', [']']);
                }
            }
            $this->move();
            return new Node('array', $items, $token->start, $this->prevEnd());
        }
        $fine = in_array($token->type, ['id', 'string', 'int', 'float'], true)
            || $token->type === 'keyword' && in_array($token->value, ['true', 'false', 'null'], true);
        if (!$fine) {
            throw $this->error('error-unexpected');
        }
        $this->move();
        if ($token->type === 'id' && strtolower($token->value) === 'return' && $this->cur->is('punct', '[') && !preg_match('/\breturn\s*:=/i', $this->code)) {
            // return ["a"] is not a part of a variable
            throw $this->error('error-unexpected');
        }
        return new Node('atom', [], $token->start, $token->end, '', $token);
    }
}

<?php

namespace Ruleforge;

/** Lays the rules out the same way every time. Comments are kept. */
class Formatter
{
    private const WIDTH = 100;

    private Filter $filter;
    private int $comment = 0;

    public static function run(string $code): string
    {
        // a comment can move out of brackets, then they fit on one line
        for ($round = 0; $round < 3; $round++) {
            $out = self::once($code);
            if ($out === $code) {
                break;
            }
            $code = $out;
        }
        return $code;
    }

    private static function once(string $code): string
    {
        $formatter = new self();
        $formatter->filter = new Filter($code);
        $root = $formatter->filter->root;
        if (!$root) {
            return trim($code);
        }
        $out = $formatter->statement($root, 0) . $formatter->comments(PHP_INT_MAX, 0, false);
        $out = trim(preg_replace('/[ \t]+$/m', '', $out));
        // never hand out something that means something else
        try {
            return (new Filter($out))->root?->shape() === $root->shape() ? $out : $code;
        } catch (SyntaxError) {
            return $code;
        }
    }

    /** brackets around one simple check do nothing */
    private static function bare(Node $node): void
    {
        if (in_array($node->type, ['call', 'atom', 'compare', 'keyword', 'not'], true)) {
            $node->brackets = 0;
        }
    }

    private function comments(int $before, int $depth, bool $after = true): string
    {
        $out = '';
        while (isset($this->filter->comments[$this->comment]) && $this->filter->comments[$this->comment]->start < $before) {
            $text = $this->filter->comments[$this->comment++]->value;
            $out .= $after ? $text . "\n" . $this->tabs($depth) : "\n" . $text;
        }
        return $out;
    }

    private function tabs(int $depth): string
    {
        return str_repeat("\t", $depth);
    }

    private function statement(Node $node, int $depth): string
    {
        if ($node->type !== 'statements') {
            self::bare($node);
            return $this->block($node, $depth);
        }
        $lines = [];
        foreach ($node->children as $child) {
            self::bare($child);
            $lines[] = $this->block($child, $depth);
        }
        return implode(";\n" . $this->tabs($depth), $lines);
    }

    /** a piece on its own line(s) */
    private function block(Node $node, int $depth): string
    {
        $comments = $this->comments($node->type === 'logic' || $node->type === 'statements' || $node->type === 'if' || $node->brackets ? $node->start : $node->end, $depth);
        if ($node->brackets) {
            $inner = $this->inline($node, false);
            $broken = in_array($node->type, ['logic', 'statements', 'if'], true) && (strlen($inner) > self::WIDTH - $depth * 4 || $this->hasComment($node));
            if ($broken) {
                $brackets = $node->brackets;
                $node->brackets = 0;
                $inside = $this->statement($node, $depth + 1);
                $node->brackets = $brackets;
                return "$comments(\n" . $this->tabs($depth + 1) . $inside . "\n" . $this->tabs($depth) . ')';
            }
            return "$comments($inner)";
        }
        if ($node->type === 'logic' && $node->op !== '^') {
            $out = '';
            foreach ($node->chain() as $i => $part) {
                self::bare($part);
                $operand = $part->type === 'logic' && !$part->brackets && $part->op !== $node->op && $node->op === '|'
                    ? $this->inline($part)
                    : $this->block($part, $depth);
                $out .= ($i ? " {$node->op}\n" . $this->tabs($depth) : '') . $operand;
            }
            return $comments . $out;
        }
        if ($node->type === 'not' && ($node->children[0]->brackets || $node->children[0]->type === 'call')) {
            if (in_array($node->children[0]->type, ['call', 'atom'], true)) {
                self::bare($node->children[0]);
            }
            return $comments . '!' . $this->block($node->children[0], $depth);
        }
        if ($node->type === 'assign') {
            return $comments . $node->token->value . ' := ' . $this->block($node->children[0], $depth);
        }
        if ($node->type === 'if' && ($node->op === 'if' || strlen($this->inline($node)) > self::WIDTH)) {
            [$if, $then, $else] = $node->children;
            if ($node->op === 'if') {
                $tab = $this->tabs($depth);
                return $comments . 'if ' . $this->inline($if) . " then\n$tab\t" . $this->block($then, $depth + 1)
                    . ($else ? "\n{$tab}else\n$tab\t" . $this->block($else, $depth + 1) : '') . "\n{$tab}end";
            }
        }
        $text = $this->inline($node);
        if (strlen($text) > self::WIDTH && in_array($node->type, ['call', 'array'], true) && count($node->children) > 1) {
            [$open, $close] = $node->type === 'call' ? [$node->op . '(', ')'] : ['[', ']'];
            $tab = $this->tabs($depth);
            $items = array_map(fn ($child) => $this->inline($child), $node->children);
            return "$comments$open\n$tab\t" . implode(",\n$tab\t", $items) . "\n$tab$close";
        }
        return $comments . $text;
    }

    private function hasComment(Node $node): bool
    {
        foreach ($this->filter->comments as $comment) {
            if ($comment->start > $node->start && $comment->end < $node->end) {
                return true;
            }
        }
        return false;
    }

    private function inline(Node $node, bool $brackets = true): string
    {
        $kids = $node->children;
        if ($node->type === 'logic') {
            array_walk($kids, self::bare(...));
        }
        $in = fn (?Node $child) => $child ? $this->inline($child) : '';
        $text = match ($node->type) {
            'atom' => $this->atom($node),
            'array' => '[' . implode(', ', array_map($in, $kids)) . ']',
            'call' => $node->op . '(' . implode(', ', array_map($in, $kids)) . ')',
            'index' => $in($kids[0]) . '[' . $in($kids[1]) . ']',
            'unary' => $node->op . $in($kids[0]),
            'not' => '!' . $in($kids[0]),
            'statements' => implode('; ', array_map($in, $kids)),
            'assign' => $node->token->value . ' := ' . $in($kids[0]),
            'assignindex' => $node->token->value . '[' . $in($kids[0]) . '] := ' . $in($kids[1]),
            'append' => $node->token->value . '[] := ' . $in($kids[0]),
            'if' => $node->op === '?'
                ? $in($kids[0]) . ' ? ' . $in($kids[1]) . ' : ' . $in($kids[2])
                : 'if ' . $in($kids[0]) . ' then ' . $in($kids[1]) . ($kids[2] ? ' else ' . $in($kids[2]) : '') . ' end',
            default => $in($kids[0]) . ' ' . ($node->op === '=' ? '==' : $node->op) . ' ' . $in($kids[1]),
        };
        return $brackets && $node->brackets ? "($text)" : $text;
    }

    private function atom(Node $node): string
    {
        return substr($this->filter->code, $node->innerStart, $node->innerEnd - $node->innerStart);
    }
}

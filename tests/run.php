<?php

// php tests/run.php [file with a reply of list=abusefilters]

require __DIR__ . '/../vendor/autoload.php';

use Ruleforge\{Builder, Diff, Evaluator, Explain, Filter, Formatter, I18n, Lint, Opener, Optimizer, Regex, Repair, SyntaxError, Tester, Wiki, WikiError};

mb_internal_encoding('UTF-8');
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if (error_reporting() & $level) {
        throw new ErrorException($message, 0, $level, $file, $line);
    }
    return false;
});

$done = $failed = 0;
function same(mixed $expected, mixed $actual, string $what): void
{
    global $done, $failed;
    $done++;
    if ($expected !== $actual) {
        $failed++;
        echo "$what\n  expected " . var_export($expected, true) . "\n  got      " . var_export($actual, true) . "\n";
    }
}

function keys(string $code): array
{
    $keys = array_values(array_unique(array_column(Lint::check($code), 'key')));
    // the names used in these tests can get old, that's fine
    return str_contains($code, 'article_') ? $keys : array_values(array_diff($keys, ['warning-deprecated']));
}

// the tests of the extension itself, all of them have to match
foreach (glob(__DIR__ . '/parser/*.t') as $file) {
    $code = trim(file_get_contents($file));
    $filter = new Filter($code);
    same(true, (new Evaluator([]))->matches($filter->root), basename($file));
    same($filter->root->shape(), (new Filter(Formatter::run($code)))->root->shape(), 'format ' . basename($file));
    same(true, (new Evaluator([]))->matches((new Filter(Optimizer::run($code)['code']))->root), 'optimize ' . basename($file));
}

// conditions are counted like the extension does
foreach (
    [
        '((("a" == "b")))' => 1, 'contains_any("a", "b", "c")' => 1, '"a" == "b" & "b" == "c"' => 1, '"a" == "b" | "b" == "c"' => 2,
        '"a" in "b" + "c" in "d" + "e" in "f"' => 3, 'true' => 0, '1 = 0 & 2 * 3 * 4 <= 560 & "a" = "b"' => 1,
        '1 = 1 & 2 * 3 * 4 <= 560 & "a" = "b"' => 3, '1 = 0 | 2 * 3 * 4 <= 560 | "a" = "b"' => 2,
    ] as $code => $count
) {
    $evaluator = new Evaluator([]);
    $evaluator->matches((new Filter($code))->root);
    same($count, $evaluator->conditions, "conditions of $code");
}

// the extension refuses these, so they have to be errors here
foreach (
    [
        'a:= [1,2,3]; a[1 = 4', "if 1 = 1 'foo'", "if 1 = 1 then 'foo'", "a := 1 = 1 ? 'foo'", '(1 = 1', 'lcase( 3 = 1', 'a := [1,2', 'if[3] := 1',
        "'a' = 1 )", 'a[1] := 5', 'a[] := 5', 'a = 5', 'x := []; x[a] := 1', '5 = rlike', 'then := 45', '1 =? 1', 'old_text = 1', "set( 'x' + 'y', 1 )",
        'added_lines := 1', 'added_lines[] := 1', 'page_id[3] := 1', 'length := 45', 'set("length", 45)', 'contains_any[1] := "foo"', '1 + lcase + 2', 'f(1)',
        "rcount('(','a')", "'a' rlike '('", "ip_in_range('0.0.0.0', 'lol')", 'lcase()', 'lcase("a", "b")', '()', '1 < 2 < 3', '"open', '/* open',
    ] as $code
) {
    same('error', Lint::check($code)[0]['level'] ?? null, "error in $code");
}

// what the checks find
foreach (
    [
        'article_text == "a"' => ['warning-deprecated'],
        'action == "edit" & page_namespace in [14, 15]' => ['warning-number-in-list'],
        'action == "edit" & (page_id == 1 | page_id == 2 & summary == "a")' => ['warning-mixed-logic'],
        'edit_delta < -500' => ['warning-no-action'],
        'edit_delta < -500 & page_namespace == 0' => [],
        'ccnorm(summary) contains "spam"' => ['warning-never-same'],
        'ccnorm(summary) rlike "spam"' => ['warning-regex-small'],
        'ccnorm(summary) rlike "S[a-zA-Z]\w\p{Lu}"' => [],
        'action == "move" & added_lines contains "a"' => ['warning-wrong-action'],
        'action == "create"' => ['warning-unknown-action'],
        'user_groups == "sysop"' => ['warning-list-equals'],
        'timestamp === 5' => ['warning-other-type'],
        'ip_in_range(user_name, "1.2.3.0/24")' => ['warning-ip-name'],
        'user_age == 0' => ['warning-logged-out'],
        'length(added_lines) > 500' => ['warning-length-lines'],
        'summary rlike "a*"' => ['warning-regex-empty'],
        'summary rlike "^$|b"' => [],
        'summary rlike "(a+)+$"' => ['warning-regex-slow'],
        'summary rlike "example.com"' => ['hint-regex-dot'],
        'summary rlike "a+" + "b+"' => ['warning-plus-after-search'],
        '!action == "edit"' => ['warning-not-first'],
        'added_links contains "a"' => ['hint-heavy-instead'],
        'user_unnamed_ip == "1.2.3.4"' => ['hint-protected'],
        'x := 1; action == "edit"' => ['hint-unused'],
        'action == "edit" & !("autoconfirmed" in user_groups) & added_lines rlike "\d{5}"' => [],
        'summary contains "a" | "b"' => ['warning-value-true'],
        'page_namespace == 1 | 0' => ['warning-value-false'],
        'summary == ("a" | "b")' => ['warning-value-or'],
        'contains_any(summary, ["a", "b"])' => ['warning-list-in-call'],
        'summary contains ["a", "b"]' => ['warning-list-contains'],
        'added_lines == ""' => ['warning-list-empty'],
        'user_mobile == "true"' => ['warning-bool-text'],
        'summary contains ""' => ['warning-empty-text'],
        'summary in "spam"' => ['warning-other-way'],
        'user_type in "ip|temp"' => [],
        'user_name == "*bot"' => ['warning-star'],
        'added_lines contains "* [["' => [],
        '"admin" in user_groups' => ['warning-admin'],
        '"confirmed" in user_groups' => [],
        'page_title == "User:Example"' => ['warning-title-namespace'],
        'page_prefixedtitle == "User:Example"' => [],
        'page_title == "Main_Page"' => ['warning-underscore'],
        'summary rlike "/spam/i"' => ['warning-regex-slashes'],
        'summary rlike "\d{3,"' => ['warning-regex-braces'],
        'summary rlike "\x{005c}a{2,}"' => [],
        'summary rlike "a{,3}b"' => ['hint-regex-upto'],
        'summary rlike "\bगाली\b"' => ['warning-regex-edge'],
        'summary rlike "\bस्पैम\b"' => [],
        'page_namespace == 0 & page_namespace == 1' => ['warning-never-both'],
        'page_namespace != 0 | page_namespace != 1' => ['warning-always-one'],
        'page_namespace != 0 & page_namespace != 1' => [],
        'count(added_lines, "a") > 2' => ['warning-count-order'],
        'summary contains "a|b"' => ['hint-pipe'],
        'summary contains "[[a|b]]"' => [],
        'summary like "abc"' => ['hint-like-plain'],
        'summary like "*abc*"' => [],
        'user_age < 7' => ['hint-seconds'],
        'user_age < 7200' => [],
        'added_lines rlike "^a"' => ['hint-lines'],
        'added_lines rlike "(?m)^a"' => [],
        'added_lines rlike "(^|\n)a"' => [],
        'summary rlike "^a+"' => [],
        'edit_diff contains "a"' => ['hint-diff'],
        'edit_diff rlike "\n\+.*a"' => [],
    ] as $code => $expected
) {
    $found = keys($code);
    sort($expected);
    sort($found);
    same($expected, $found, "check $code");
}

$edge = 'summary rlike "\bगाली\b"';
$fixed = Lint::apply($edge, Lint::check($edge)[0]['fix']['edits']);
same([false, true, false], [(new Evaluator(['summary' => 'यह गाली है']))->matches((new Filter($edge))->root), (new Evaluator(['summary' => 'यह गाली है']))->matches((new Filter($fixed))->root),
    (new Evaluator(['summary' => 'यह गालीगलौज है']))->matches((new Filter($fixed))->root)], 'word edge after a vowel sign');

// repairs
foreach (
    [
        'page_id == 1 && user_age < 5' => 'page_id == 1 & user_age < 5',
        'page_id == 1 AND not user_blocked' => 'page_id == 1 & ! user_blocked',
        '(page_id == 1' => '(page_id == 1)',
        'page_id == 1)' => 'page_id == 1',
        'summary == “a "b" c”' => 'summary == "a \"b\" c"',
        'user_age =< 5' => 'user_age <= 5',
        '"a" IN summary' => '"a" in summary',
        'page_id ≥ 1' => 'page_id >= 1',
        'user_age < 1 day' => 'user_age < 86400',
        'user_age < 10,000' => 'user_age < 10000',
        'summary contans "a"' => 'summary contains "a"',
        'contains_any(summary, "a" "b")' => 'contains_any(summary, "a", "b")',
        'summary in ("a", "b")' => 'equals_to_any(summary, "a", "b")',
        "# note\npage_id == 1" => "/* note */\npage_id == 1",
        "page_id == 1\n// it's a note\n& user_age < 5" => "page_id == 1\n/* it's a note */\n& user_age < 5",
        'summary rlike /spam/i' => 'summary irlike "spam"',
        '!!user_blocked' => 'user_blocked',
        '& page_id == 1' => 'page_id == 1',
        "page_id == 1\nuser_age < 5" => '',
        'page_id == 1 &' => 'page_id == 1',
        'contains_any(summary, "a", "b"' => 'contains_any(summary, "a", "b")',
        'if page_id == 1 then true else false' => 'if page_id == 1 then true else false end',
        'summary !rlike "a" & "b" !in summary' => '!(summary rlike "a") & !("b" in summary)',
        'lcase(summary) not contains "a"' => '!(lcase(summary) contains "a")',
        '!summary !rlike "a"' => '(summary rlike "a")',
        'length(user_groups[0] !in "a") > 1' => 'length(!(user_groups[0] in "a")) > 1',
        'page_id in [1] !in summary' => '',
        'return false if page_id == 1; page_id < 5' => "!(page_id == 1) &\npage_id < 5",
        'if (page_id == 1) return false; page_id < 5' => "!(page_id == 1) &\npage_id < 5",
        'if page_id == 1 then return true end; page_id < 5' => "page_id == 1 |\npage_id < 5",
        'return false if page_id !in [0, 2]; summary contains "a" | user_blocked' => "page_id in [0, 2] &\n(summary contains \"a\" | user_blocked)",
        'return false if !user_blocked; return false if user_mobile; x := 1; x == page_id' => "user_blocked &\n!user_mobile &\n(\nx := 1; x == page_id\n)",
        'return false unless user_blocked; page_id == 1' => "user_blocked &\npage_id == 1",
        'return true if page_id == 1; false' => 'page_id == 1',
        'return false if page_id == 1; true' => '!(page_id == 1)',
        'return page_id if user_blocked; user_mobile | user_app;' => "if user_blocked then page_id else\nuser_mobile | user_app\nend",
        'return ["a"] == user_groups' => '["a"] == user_groups',
        'return true if user_blocked ? user_mobile : user_app; page_id == 1' => "(user_blocked ? user_mobile : user_app) |\npage_id == 1",
        'if user_blocked then x := 1; x += 1 else x := 3 end; x' => 'if user_blocked then (x := 1; x := x + 1) else (x := 3) end; x',
        'x := 0; if user_blocked then x := 1; return x == 1 end; page_id == 1' => "x := 0; if user_blocked then (x := 1; x == 1) else\npage_id == 1\nend",
        'x := 0; x++; x--; x' => 'x := 0; x := x + 1; x := x - 1; x',
        'for a in 1..3 do x := a end; x' => "x := 1;\nx := 2;\nx := 3; x",
        'for a in ("b", "c") do x := a end; x' => "x := \"b\";\nx := \"c\"; x",
        'function new() := page_id == 0; new() & user_blocked' => '(page_id == 0) & user_blocked',
        'summary NOT IN "abc" && user_name !Contains "b"' => '!(summary in "abc") & !(user_name contains "b")',
        'return (page_id == 1);' => 'page_id == 1',
        'return page_id == 1; page_id < 5' => '',
        "return false if page_id == 1\npage_id < 5" => '',
        'return false if page_id == 1;' => '',
        'x := (return false if page_id == 1; true); x' => '',
        'return := 1; return == 1' => 'return := 1; return == 1',
        'function low(a) := lcase(rmwhitespace(a)); low(summary + "b") contains "x"' => 'lcase(rmwhitespace(summary + "b")) contains "x"',
        'function both(a, b) := a contains b & b != ""; function deep(a) := both(a, "x") | both("x", a); deep(summary)' => '((summary contains "x" & "x" != "") | ("x" contains summary & summary != ""))',
        "/* top */\nfunction low(a) := lcase(a);\n/* why */\nlow(summary)in \"a\"" => "/* top */\n/* why */\nlcase(summary)in \"a\"",
        'function id(a) := a; (id(page_title))in summary | id(page_title)in summary' => '(page_title)in summary | page_title in summary',
        "x := 0;\nfor a in [\"b\", \"c\"] do\n  x += count(a, summary);\nend\nx > 3" => "x := 0;\nx := x + count(\"b\", summary);\nx := x + count(\"c\", summary);\nx > 3",
        'w := ["b", "c"]; for a in w do return true if summary contains a end; false' => "w := [\"b\", \"c\"]; summary contains \"b\" |\nsummary contains \"c\"",
        'x := 1; for a in [x, 2] do x := x + a end; x' => "x := 1; a_1 := x;\nx := x + a_1;\nx := x + 2; x",
        'x := 1; x -= 2 + page_id; x |= user_blocked; x' => 'x := 1; x := x - (2 + page_id); x := x | user_blocked; x',
        'x := if page_id > 5 then 1 elseif page_id > 3 then 2 elif page_id > 1 then 3 else 4 end; x' => 'x := if page_id > 5 then 1 else if page_id > 3 then 2 else if page_id > 1 then 3 else 4 end end end; x',
        'true - 1 !in summary' => 'true - !(1 in summary)',
        '-1 !in summary & user_blocked !in "1"' => '!(-1 in summary) & !(user_blocked in "1")',
        'bit_and(page_id, 12) > 0' => '(page_id % 16 - page_id % 4) > 0',
        'bit_or(1.23, 0) == 1' => '(int(1.23) + 0 - (0)) == 1',
        'bit_or(edit_delta + 1, 0) == 1' => '((edit_delta + 1) + 0 - (0)) == 1',
        'shift_left(edit_delta / 2, 1) == 1' => '(int(edit_delta / 2) * 2) == 1',
        'bit_and(edit_delta, 1) == 1' => '((edit_delta % 2 + 2) % 2) == 1',
    ] as $code => $expected
) {
    same($expected, trim(Repair::all($code) ?? ''), "repair $code");
}
// early returns give the same answer as real ones
$early = [
    'return false if user_mobile; return true if user_blocked; user_app' => static fn ($a, $b, $c) => $a ? false : ($b ? true : $c),
    'x := user_app; return x if user_mobile & user_blocked; if user_mobile return !x; x | user_blocked' => static fn ($a, $b, $c) => $a && $b ? $c : ($a ? !$c : $c || $b),
    'return true if user_mobile | user_blocked; return false if !user_app; x := user_mobile; return x' => static fn ($a, $b, $c) => $a || $b,
    'return user_blocked if user_mobile; return user_app' => static fn ($a, $b, $c) => $a ? $b : $c,
    'return true if user_mobile; return true if user_blocked & user_app' => static fn ($a, $b, $c) => $a || $b && $c,
    'return if user_mobile then user_blocked else user_app end if user_blocked | user_app; user_mobile' => static fn ($a, $b, $c) => $b || $c ? ($a ? $b : $c) : $a,
];
foreach ($early as $code => $answer) {
    $root = (new Filter(Repair::all($code)))->root;
    for ($i = 0; $i < 8; $i++) {
        [$a, $b, $c] = [(bool)($i & 1), (bool)($i & 2), (bool)($i & 4)];
        same($answer($a, $b, $c), (new Evaluator(['user_mobile' => $a, 'user_blocked' => $b, 'user_app' => $c]))->matches($root), "$code with $i");
    }
}
// loops, functions and bits give what php gives
foreach ([-2000, -7, -1, 0, 1, 5, 12, 255, 1025] as $x) {
    foreach ([0, 1, 4, 5, 12, 255] as $y) {
        $code = "function f(a) := bit_and(a, $y) + 1000 * bit_or(a, $y); x := 0; for i in [0, 1] do x += f(edit_delta + i); x -= bit_xor(edit_delta, $y) end; x += shift_left(edit_delta, 3); x += shift_right(edit_delta, 3); x";
        $want = ($x << 3) + ($x >> 3);
        foreach ([0, 1] as $i) {
            $want += (($x + $i) & $y) + 1000 * (($x + $i) | $y) - ($x ^ $y);
        }
        same($want, (new Evaluator(['edit_delta' => $x]))->run((new Filter(Repair::all($code)))->root)->native(), "bits of $x and $y");
    }
}
// like takes a new line at the end and == doesn't
same('page_title == "abc"', Lint::fix('page_title like "abc"')['code'], 'like in a title');
same('new_wikitext like "abc"', Lint::fix('new_wikitext like "abc"')['code'], 'like in a text');
// minus keeps the type of what is after it
foreach (['-"5" + 3' => '-53', '-"5" - 3' => -8.0, '-"5" * 2' => -10.0, '-true' => true, '-true + 0' => -1, '-false == 0' => false, '-null' => null, '-3 + 1' => -2, '-1.5 + 1' => -0.5, '-"a" + "b"' => '-0b', '-true + "a"' => '-1a', '-"5" == "-5"' => false, '-"5" == -"5"' => true, '-"5" + "" == "-5"' => true] as $code => $want) {
    same($want, (new Evaluator([]))->run((new Filter($code))->root)->native(), $code);
}
foreach (['user_age == -("a")', 'equals_to_any(page_namespace, -"a", 2)'] as $code) {
    same(true, is_array(Lint::check($code)), "$code can be checked");
}
// a function without its values is an error, not a crash
foreach (['length() < 5', 'contains_any() | contains_any()', 'strpos("a") > 1', 'page_id != rcount()', 'summary == "a" & equals_to_any()', 'str_replace("a", "b") == ""'] as $code) {
    $seen = [array_column(Lint::check($code), 'key'), Explain::run($code), Optimizer::run($code), Builder::rules(Opener::form($code)), Tester::one($code, Tester::own([]))];
    same(true, in_array('error-few-arguments', $seen[0], true) && count($seen) === 5, "$code without values");
}
same(['error-unknown-function', []], [Lint::check('nothing() > 1')[0]['key'], Optimizer::run('nothing() > 1')['notes']], 'unknown function without values');
// & and | are read from the left, so the last line needs its brackets
foreach (['page_id | user_blocked & edit_delta', 'page_id & user_blocked | edit_delta', 'page_id ^ user_blocked & edit_delta', '(page_id | user_blocked & edit_delta)', '!page_id | user_blocked & edit_delta | page_namespace'] as $last) {
    foreach (['false', 'true'] as $value) {
        $fixed = new Filter(Repair::all("return $value if user_age > 5; $last"));
        for ($i = 0; $i < 32; $i++) {
            $vars = ['user_age' => $i & 1 ? 9 : 1, 'page_id' => $i >> 1 & 1, 'user_blocked' => (bool) ($i >> 2 & 1), 'edit_delta' => $i >> 3 & 1, 'page_namespace' => $i >> 4 & 1];
            $want = $i & 1 ? $value === 'true' : (new Evaluator($vars))->run((new Filter($last))->root)->bool();
            same($want, (new Evaluator($vars))->run($fixed->root)->bool(), "return $value if user_age > 5; $last");
        }
    }
}
// a value with a point or a text becomes a whole number first
$values = ['1.23' => 1, '-1.23' => -1, '1.99' => 1, '7 / 2' => 3, '"5"' => 5, '"5.7"' => 5, 'true' => 1, 'null' => 0, 'edit_delta / 4' => -2, 'edit_delta * 1.5' => -13, 'int(9.9)' => 9, 'page_title' => 12];
foreach ($values as $value => $x) {
    foreach ([0, 1, 4, 12, 255] as $y) {
        foreach (["bit_and($value, $y)" => $x & $y, "bit_or($value, $y)" => $x | $y, "bit_or($y, $value)" => $x | $y, "bit_xor($value, $y)" => $x ^ $y, 'shift_left(' . $value . ', 3)' => $x << 3, 'shift_right(' . $value . ', 1)' => $x >> 1] as $code => $want) {
            $got = (new Evaluator(['edit_delta' => -9, 'page_title' => '12']))->run((new Filter(Repair::all("v := $code; v")))->root)->native();
            same($want, $got, $code);
        }
    }
}
// a filter that a wiki can save stays as it is
foreach (['for := 1; for == 1', 'function := 1; function == 1', 'elseif := 1; elseif == 1', 'do := [1]; do[0] == 1', 'return := [1]; return[0] == 1'] as $code) {
    same($code, Repair::all($code), "names: $code");
}
foreach ([
    'error-extra-return' => ['x := (return false if page_id == 1; true); x', 'return page_id == 1; page_id < 5', 'return false if page_id == 1', "return false if page_id == 1\npage_id < 5", 'if page_id == 1 then return true else x := 1 end; x', 'if page_id == 1 then x := 1; return false if x == 2 end; x'],
    'error-extra-function' => ['function f(a) := f(a) + 1; f(1)', 'function f(a, b) := a + b; f(1)', 'function lcase(a) := a; lcase(1)', 'function f(a) := a;', 'function f(a) := b := a; f(1)', 'function f(a, a) := a; f(1, 2)'],
    'error-extra-loop' => ['for a in user_groups do x := a end; x', 'for a in [1] do a := 2 end; 1', 'for a in [] do x := a end; 1', 'for a in [1, 2] do for a in [3] do x := a end end; x'],
    'error-extra-bits' => ['bit_and(page_id, user_age) == 1', 'bit_or(page_id) == 1', 'shift_left(1, page_id) == 2'],
    'error-extra-long' => ['x := 0; for a in [' . implode(', ', range(1, 200)) . '] do for b in [' . implode(', ', range(1, 200)) . '] do x += a * b end end; x'],
] as $key => $codes) {
    foreach ($codes as $code) {
        same([$key, null, null], [Lint::check($code)[0]['key'], Lint::check($code)[0]['fix'], Repair::all($code)], substr("$key: $code", 0, 100));
    }
}
same('length(page_title) > 5', Lint::fix('lenght(article_text) > 5')['code'], 'fix');

// comments stay next to their check
same(
    '/* cheap */ action == "edit" & /* heavy */ added_links contains "a"',
    Optimizer::run('/* heavy */ added_links contains "a" & /* cheap */ action == "edit"')['code'],
    'comments'
);
// one about the whole filter stays on top
same("/* about it */\naction == \"edit\" &\nadded_links contains \"a\"", Optimizer::run("/* about it */\nadded_links contains \"a\" &\naction == \"edit\"")['code'], 'comment on top');
same(
    "/* cheap */\naction == \"edit\" &\n/* heavy */\nadded_links contains \"a\"",
    Optimizer::run("/* heavy */\nadded_links contains \"a\" &\n/* cheap */\naction == \"edit\"")['code'],
    'a comment above every check'
);
same(
    'page_namespace == 3 & !("autoconfirmed" in user_rights) & user_name != page_title',
    Optimizer::run('!("autoconfirmed" in user_rights) & page_namespace == 3 & user_name != page_title')['code'],
    'almost always true goes last'
);
foreach ([
    // nearly every edit is smaller than 1000, so it stops nobody
    '!("autoconfirmed" in user_rights) & "x" in added_lines & edit_delta < 1000',
    'user_type != "named" & page_namespace == 0 & added_lines rlike "a+b"',
    // a title can be a broken pattern, nothing moves over it
    'added_lines rlike page_title & page_namespace == 3',
] as $code) {
    same($code, Optimizer::run($code)['code'], 'order that is good already');
}
same('!("a" in removed_lines) & !(user_name in page_recent_contributors)', Optimizer::run('!(user_name in page_recent_contributors) & !("a" in removed_lines)')['code'], 'heavy goes last');
same('page_namespace == 0 & new_wikitext rlike "a+b"', Optimizer::run('page_namespace == 0 & new_wikitext rlike "a+b"')['code'], 'a pattern over the page waits');
$unclear = 'summary contains "a" | user_editcount < 5 & "x" in user_name';
same($unclear, Optimizer::run($unclear)['code'], 'unclear logic stays as it is');
$broken = 'added_lines rlike "\\mw" & action == "move"';
same($broken, Optimizer::run($broken)['code'], 'a broken pattern stays where it is');
same('page_namespace == 3 & added_lines rlike rescape(page_title)', Optimizer::run('added_lines rlike rescape(page_title) & page_namespace == 3')['code'], 'escaped title');
$long = '!(contains_any(added_lines, "' . implode('", "', range(1000, 1030)) . '"))';
same(Formatter::run($long), Formatter::run(Formatter::run($long)), 'tidy twice');
$both = Formatter::run("action == \"edit\" & (page_id == 1 & page_namespace == 0 /* a */)");
same($both, Formatter::run($both), 'tidy twice with a comment');
same(false, str_contains(json_encode(Explain::run('count(removed_lines) == 0')), '$2'), 'count of a list');
$list = static fn ($code) => in_array('warning-matches-list', array_column(Lint::check($code), 'key'), true);
same(true, $list('m := get_matches("^[^/]+", page_title); user_name != m'), 'list from get_matches');
same(false, $list('m := get_matches("^[^/]+", page_title); user_name != m[0]'), 'item from get_matches');
// a tip and rules that need it, then rules that look like it and are fine
foreach ([
    'warning-not-set' => ['t := summary; t = lcase(t); t rlike "a+b"', 't := summary; t := lcase(t); t rlike "a+b"'],
    'warning-thrown-away' => ['user_editcount < 5; action == "edit"', 'user_editcount; action == "edit"'],
    'warning-from-zero' => ['rcount("a", summary) >= 0', 'strpos(summary, "a") >= 0'],
    'warning-below-zero' => ['length(summary) < 0', 'edit_delta < 0'],
    'warning-bool-search' => ['new_wikitext contains ("a" in new_wikitext)', '"a" in new_wikitext'],
    'warning-lines-in' => ['added_lines in summary', 'added_lines in old_wikitext'],
    'warning-lines-equal' => ['lcase(added_lines) == "a"', 'rmwhitespace(added_lines) == "a"'],
    'warning-number-parts' => ['contains_any(page_id, "12", "34")', 'equals_to_any(page_id, 12, 34)'],
    'warning-number-text' => ['page_namespace == "User"', 'page_namespace == "2"'],
    'warning-list-number' => ['added_links == 0', 'length(added_links) == 0'],
    'warning-list-equals' => ['user_name != page_recent_contributors', 'user_name != page_first_contributor'],
    'warning-text-zero' => ['user_emailconfirm == 0', 'page_title == 0'],
    'warning-empty-text' => ['contains_any(summary, "")', 'summary == ""'],
    'warning-no-number' => ['edit_delta > 500 & edit_delta < 100', 'edit_delta > 100 & edit_delta < 500'],
    'warning-any-number' => ['edit_delta > 100 | edit_delta < 500', 'edit_delta > 500 | edit_delta < 100'],
    'hint-no-variable' => ['1 == 1', 'page_id == 1'],
] as $key => [$wrong, $fine]) {
    same([true, false], [in_array($key, array_column(Lint::check($wrong), 'key'), true), in_array($key, array_column(Lint::check($fine), 'key'), true)], $key);
}
$title = static fn ($code) => in_array('warning-title-namespace', array_column(Lint::check($code), 'key'), true);
same([true, true, false], array_map($title, ['page_title rlike "^User:."', 'page_namespace == 2 & page_title rlike "^User:."', 'page_namespace == 14 & !(page_title rlike "^User:.")']), 'a namespace in a title');
// tips that were wrong on real filters
foreach ([
    'warning-regex-empty' => ['new_wikitext rlike "\A[^\p{Lao}]*\Z"', 'new_wikitext rlike "a*"'],
    'warning-unknown-action' => ['action == "edit-header"', 'action == "create"'],
    'hint-lines' => ['added_lines rlike "(^|[^=])==a==($|[^=])"', 'added_lines rlike "^[a-z]{4}"'],
    'hint-both-zero' => ['!(count("a", added_lines) >= count("a", removed_lines))', '!(count("a", added_lines) == count("a", removed_lines))'],
    'hint-diff' => ['length(edit_diff) > 100', '"a" in edit_diff'],
    'hint-seconds' => ['page_age > 60', 'user_age < 7'],
    'warning-value-true' => ['x := "a"; 1 & x in summary', '"a" in summary | "b"'],
] as $key => [$fine, $wrong]) {
    same([false, true], [in_array($key, array_column(Lint::check($fine), 'key'), true), in_array($key, array_column(Lint::check($wrong), 'key'), true)], "$key only where it is right");
}
same(false, in_array('hint-lines', array_column(Lint::check('added_lines irlike "^#(?:виж|redirect)\s*\[\["'), 'key'), true), 'redirect in another language');
foreach ([
    'https://meta.wikimedia.org/wiki/Special:AbuseFilter/history/79/diff/prev/13354' => 79,
    'https://en.wikipedia.org/w/index.php?title=Special%3AAbuseFilter%2F79&uselang=hi' => 79,
    'https://hi.wikipedia.org/wiki/विशेष:दुरुपयोग_फ़िल्टर/29#rules' => 29,
    'https://test2.wikipedia.org/wiki/Special:AbuseFilter' => 0,
    '#79' => 79,
] as $link => $id) {
    same($id, Wiki::filterId($link), "number in $link");
}
foreach (['be_x_oldwiki' => 'be-tarask.wikipedia.org', 'brwikimedia' => 'br.wikimedia.org', 'wikidatawiki' => 'www.wikidata.org', 'https://en.wikipedia.org?x' => 'en.wikipedia.org'] as $name => $host) {
    same($host, Wiki::find($name)->host, "wiki $name");
}
// a wiki knows the names it saved, not the ones typed after that
same(['error-unknown-variable-close'], array_column(Lint::check('user_agee == 1', 'brand_new_thing == 1'), 'key'), 'typo in a saved filter');
same('brand_new_thing == 1', Lint::fix('brand_new_thing == 1', 'brand_new_thing == 1')['code'], 'fix all leaves new names alone');
$like = static fn ($code) => Lint::apply($code, Lint::check($code)[0]['fix']['edits'] ?? []);
same('page_prefixedtitle rlike "^User:A/"', $like('page_prefixedtitle like "User:A/*"'), 'like with a colon');
same('added_lines rlike "\\{\\{subst:[a-z]\\}\\}$"', $like('added_lines like "*{{subst:[a-z]}}"'), 'like with brackets');
same('summary rlike "^/\\*.*\\*/$"', $like('summary like "/\**\*/"'), 'like with a real star');
same([], Lint::check('summary like "*[(]a[)]*"'), 'like with signs inside [ ]');
same('!(user_name == "a")', Lint::fix('!user_name like "a"')['code'], 'fix after a !');
same('page_id == 1 & user_name == "a"', Lint::fix('page_id == 1 & user_name like "a"')['code'], 'no brackets without a reason');
same('equals_to_any(page_namespace, null, 0)', Builder::rules(Opener::form('equals_to_any(page_namespace, null, 0)'))['rules'], 'null in a list');
same('["a", "b"]', str_replace("\n", ' ', Ruleforge\Repair::all("[\"a\"\n\"b\"]")), 'comma in a list');
same(true, in_array('editsemiprotected', Tester::own(['groups' => '*, user, autoconfirmed'])['user_rights'], true), 'rights of a made up user');
$pages = Wiki::$fake;
Wiki::$fake = static fn ($host, $params) => match (true) {
    isset($params['revids']) => ['query' => ['pages' => [['pageid' => 1, 'ns' => 0, 'title' => 'A', 'revisions' => [['revid' => 5, 'parentid' => 0, 'user' => 'A', 'timestamp' => '2026-01-01T00:00:00Z', 'slots' => ['main' => ['texthidden' => true]]]]]]]],
    default => [],
};
try {
    Wiki::find('enwiki')->edit(5);
    same(true, false, 'hidden edit');
} catch (WikiError $error) {
    same(I18n::t('wiki-hidden-edit', '5'), $error->getMessage(), 'hidden edit');
}
Wiki::$fake = $pages;
same('equals_to_any(page_id, 12, 34)', Lint::apply('contains_any(page_id, "12", "34")', Lint::check('contains_any(page_id, "12", "34")')[0]['fix']['edits']), 'fix for a part of a number');
same(true, Opener::form('/* nothing */')['notes'], 'only a comment');
same('contains_any(summary, "a", "b")', Optimizer::run('"a" in summary | summary contains "b"')['code'], 'join');
same('m := get_matches("a", summary); length(m) > 0 & m[0] == "a"', Optimizer::run('m := get_matches("a", summary); length(m) > 0 & m[0] == "a"')['code'], 'guards stay in front');

// patterns
foreach (['\bspam\d{2,4}\b', '[^\s]{5}(?:a|b)+', '(.)\1{4,}', '\p{Cyrillic}+', 'https?://[^\s\]]+', '(?<!x)y(?=z)|[[:alpha:]]{3}', '\x{200B}', '[\/\-\]]', '(?i)ab(?:c)?'] as $regex) {
    $reader = new Regex();
    same(true, $reader->explain($reader->parse($regex)) !== [], "explain $regex");
    $example = $reader->example($regex);
    same(1, $example === null ? null : preg_match(Regex::delimit($regex), $example), "example of $regex");
}

// the lines on the variables page have to work too
foreach (Ruleforge\Catalog::variables() as $name => $variable) {
    $example = Ruleforge\Catalog::example($name);
    same(true, isset((new Filter($example))->variables()[$name]), "example of $name has it");
    same([], array_filter(Lint::check($example), static fn ($problem) => $problem['level'] !== 'hint' && !in_array($problem['key'], ['warning-no-action'], true)), "example of $name");
}
$calls = json_decode(file_get_contents(__DIR__ . '/../data/examples.json'), true)['functions'];
same([], array_diff_key(Evaluator::ARGS, $calls), 'every function has an example');
foreach ($calls as $name => $example) {
    same([], array_filter(Lint::check($example), static fn ($problem) => $problem['level'] === 'error'), "example of $name");
    same(false, (new Evaluator([]))->run((new Filter($example))->root)->native() === false && $name !== 'contains_all', "result of $name");
}

// everything the form can make has to be fine
$templates = json_decode(file_get_contents(__DIR__ . '/../data/templates.json'), true);
foreach ($templates as $name => $form) {
    $built = Builder::rules($form);
    same(0, $built['empty'], "template $name is filled in");
    same([], array_diff(keys($built['rules']), ['hint-protected']), "template $name");
    foreach (['yes' => true, 'no' => false] as $side => $expected) {
        if (isset($form[$side])) {
            $one = Tester::one($built['rules'], Tester::own($form[$side]));
            same([$expected, null], [$one['matched'], $one['error']], "template $name, $side");
        }
    }
    foreach (['template-', 'examples-'] as $prefix) {
        same(true, isset(I18n::all()[$prefix . ($prefix === 'template-' ? $name : $form['group'])]), "text for template $name");
    }
}
$quotes = 'a"b\\c' . "\t";
$rules = Builder::rules(['match' => 'all', 'items' => [['subject' => 'summary', 'op' => 'is', 'value' => [$quotes], 'loose' => 'exact']]])['rules'];
same(true, (new Evaluator(['action' => 'edit', 'summary' => trim($quotes)]))->matches((new Filter($rules))->root), 'quotes in the form');
$import = json_decode(Builder::import('true', 'a', '', ['tag' => true, 'tags' => 'b']), true);
same(['rules', 'name', 'comments', 'group', 'actions', 'enabled', 'deleted', 'privacylevel', 'global'], array_keys($import['data']), 'import');

// a filter that is opened in the form comes out the same
foreach ($templates as $name => $form) {
    $rules = Builder::rules($form)['rules'];
    $opened = Opener::form($rules);
    same($rules, Builder::rules($opened)['rules'], "open $name");
    same($name === 'otheruser', str_contains(json_encode($opened), '"code"'), "open $name without own rules");
}
$opened = Opener::form('x := "a"; !(summary rlike x | page_age < 7200) & user_age ** 2 > 5');
$items = Opener::form('action == "edit" & equals_to_any(user_name, "A", "B") & equals_to_any(page_namespace, 0, 100)')['items'];
same([['edit'], "A\nB", [0, 100]], array_column($items, 'value'), 'values fit the form');
same('x := "a";', $opened['setup'], 'setup is kept');
same(['none', 'code'], [$opened['items'][0]['match'], $opened['items'][1]['subject']], 'groups and own rules');
same(2, $opened['items'][0]['items'][1]['value'], 'hours');

// a filter that is saved on a wiki can be ahead of us
same(['hint-unknown-variable'], array_column(Lint::check('brand_new_thing == 1', 'brand_new_thing == 2'), 'key'), 'unknown variable');

// diff and variables
same([[' ', 'a'], ['-', 'b'], ['+', 'c'], [' ', 'd']], Diff::lines("a\nb\nd", "a\nc\nd"), 'diff');
same([[[true, 'old'], [false, ' == 1 & x']], [[true, 'new'], [false, ' == 1 & x']]], Diff::words('old == 1 & x', 'new == 1 & x'), 'words of a diff');
same([[[false, 'a '], [true, '< 1']], [[false, 'a '], [true, '>= 2']]], Diff::words('a < 1', 'a >= 2'), 'a space between two changes');
same([[null, 0, false], [0, 1, true]], Diff::pairs(['user_age == 0 &'], ['action == "edit" &', 'user_age == 5 &']), 'like lines next to each other');
same([[0, 0, true], [1, null, false]], Diff::pairs(['a b c', 'x'], ['a b d']), 'a removed line');
same([[0, null, false]], Diff::pairs(['a'], []), 'only removed');
// every tip, alone and in the shapes real filters have
$shapes = [
    'and' => static fn ($code) => "page_id == 77 &\n($code)",
    'or not' => static fn ($code) => "page_id == 77 | !($code)",
    'brackets' => static fn ($code) => "(($code))",
    'if' => static fn ($code) => "(if page_id == 77 then ($code) else false end)",
    'sign' => static fn ($code) => "page_id == 77 ? ($code) : false",
    'notes' => static fn ($code) => "/* \"a */ ( /* & */ $code\n/* ) */ )",
    'own name' => static fn ($code) => "z1 := ($code);\nz1 & page_id == 77",
    'deep' => static fn ($code) => "action == \"edit\" & (page_id == 77 | (user_mobile & ($code)))",
    'later line' => static fn ($code) => "z1 := page_id;\n/* é 😀 */\nz1 == 77 & ($code)",
];
// what comes before changes these, so they are only tried alone
$alone = ['warning-no-action', 'warning-logged-out', 'hint-heavy-first', 'warning-wrong-action', 'warning-no-value', 'hint-both-zero', 'warning-mixed-logic', 'hint-repeated'];
foreach (require __DIR__ . '/tips.php' as $key => $rules) {
    foreach ([true, false] as $side => $expected) {
        foreach ($rules[$side] as $code) {
            $tries = ['alone' => $code];
            if (empty($rules[2]) && !in_array($key, $alone, true) && !str_contains($code, ';')) {
                $tries += array_map(static fn ($shape) => $shape($code), $shapes);
                $tries['capitals'] = preg_replace_callback('/"(?:\\\\.|[^"\\\\])*"|\b(?!z1)[a-z]+(?:_[a-z]+)+\b(?!\s*\()/', static fn ($m) => $m[0][0] === '"' ? $m[0] : strtoupper($m[0]), $code);
                if (!str_contains($code, "'") && !str_contains($code, '\\')) {
                    $tries['quotes'] = str_replace('"', "'", $code);
                }
            }
            foreach ($tries as $shape => $try) {
                same($expected, in_array($key, array_column(Lint::check($try), 'key'), true), "$key $shape: $try");
            }
        }
    }
}
// groups and namespaces of the wiki the filter is on
$setup = ['host' => 'xx.wikipedia.org', 'groups' => ['*', 'user', 'sysop', 'autopatrolled'], 'namespaces' => [-1, 0, 1, 2, 3, 4, 10, 100]];
foreach ([
    'hint-no-namespace' => [['page_namespace == 104', 'equals_to_any(page_namespace, 0, 118)', 'page_namespace in [2, 118]', 'article_namespace != 104', 'moved_to_namespace == 118'], ['page_namespace == 100', 'equals_to_any(page_namespace, 0, 2)', 'page_namespace > 0', 'page_id == 104']],
    'hint-no-group' => [['"editor" in user_groups', 'contains_any(user_groups, "sysop", "extendedconfirmed")'], ['"sysop" in user_groups', '"autopatrol" in user_groups', '"editor" in global_user_groups', '"editor" in user_rights']],
] as $key => $sides) {
    foreach ($sides as $side => $rules) {
        foreach ($rules as $code) {
            same(!$side, in_array($key, array_column(Lint::check($code, '', $setup), 'key'), true), "$key: $code");
            same(false, in_array($key, array_column(Lint::check($code), 'key'), true), "$key only when the wiki is known: $code");
        }
    }
}
$before = Wiki::$fake;
$asked = 0;
Wiki::$fake = static function () use (&$asked) {
    $asked++;
    throw new WikiError('down');
};
$wiki = Wiki::find('hi.wikipedia.org');
same([null, null, null], [$wiki->known('page_namespace == 1'), $wiki->known('page_namespace == 2'), $wiki->known('page_id == 1')], 'no tips about the wiki when it does not answer');
same(1, $asked, 'the wiki is asked once');
Wiki::$fake = $before;
// ^ is right for a new page, there all of it is added
same(false, in_array('hint-lines', array_column(Lint::check('old_size == 0 & added_lines rlike "^\{\{a"'), 'key'), true), 'no line tip for new pages');
same(true, in_array('hint-lines', array_column(Lint::check('old_size > 0 & added_lines rlike "^\{\{a"'), 'key'), true), 'line tip for other edits');
// a fix on some edits
$edit = static fn ($lines, $space = 0) => ['id' => 1, 'title' => 'A', 'user' => 'B', 'summary' => '', 'time' => '', 'size' => 1, 'undone' => false, 'url' => '', 'vars' => ['added_lines' => $lines, 'page_namespace' => $space]];
$tried = Tester::fix('page_namespace == 0 & added_lines rlike "^\*"', 'page_namespace == 0 & added_lines rlike "(?m)^\*"', [$edit(['* a']), $edit(['b', '* a']), $edit(['b', '* a'], 2), $edit(['b'])]);
same([4, [1, 2], 1, 0, 1], [$tried['tested'], $tried['whole'], count($tried['new']), count($tried['lost']), count($tried['only'])], 'edits a fix changes');
same([[1, 3]], array_column($tried['checks'], 'counts'), 'only the changed check is counted');
$tried = Tester::fix('p := "^\*"; added_lines rlike p', 'p := "(?m)^\*"; added_lines rlike p', [$edit(['b', '* a'])]);
same([[0, 1]], array_column($tried['checks'], 'counts'), 'a changed pattern in a variable');
$tried = Tester::fix('page_namespace == 2 | page_namespace == 3 & added_lines rlike "a"', '(page_namespace == 2 | page_namespace == 3) & added_lines rlike "a"', [$edit(['a'], 2)]);
same([[1, 1], []], [$tried['whole'], $tried['new']], 'brackets change nothing');
// a tip about a pattern in a variable is where the pattern is written
$marked = static fn ($code, $key) => array_values(array_map(static fn ($problem) => [$problem['line'], mb_substr(explode("\n", $code)[$problem['line'] - 1], $problem['column'] - 1, $problem['length'])], array_filter(Lint::check($code), static fn ($problem) => $problem['key'] === $key)));
same([[2, '.com']], $marked("/* links */\nsites := \"a|b.com\";\nadded_lines rlike sites", 'hint-regex-dot'), 'dot in a variable');
same([[2, '{,3}']], $marked("x := \"a\" +\n\"b{,3}c\";\nadded_lines rlike x", 'hint-regex-upto'), 'repeat in a second line');
same([[1, '^']], $marked("x := \"^a\";\nadded_lines rlike x", 'hint-lines'), 'start of a line in a variable');
same([[1, 'user_age == 0']], $marked('"😀" in summary & user_age == 0', 'warning-ip-name') ?: $marked('"😀" in summary & user_age == 0', 'warning-logged-out'), 'length after an emoji');
same([[2, '{0,80']], $marked("x := \"a.{0,80}b|\" +\n\"c.{0,80)?d\";\nadded_lines rlike x", 'warning-regex-braces'), 'the broken repeat and not a fine one before it');
same([[1, '^']], $marked("a := \"^b\"; c := \"d|\" +\na;\nadded_lines rlike c", 'hint-lines'), 'start of a line in the second variable');
// no line may get lost in the two columns
foreach ([[['a b', 'c d', 'e'], ['c d x', 'f', 'g', 'e e']], [array_map(strval(...), range(1, 150)), array_map(strval(...), range(100, 260))]] as [$old, $new]) {
    $pairs = Diff::pairs($old, $new);
    same([array_keys($old), array_keys($new)], [array_values(array_filter(array_column($pairs, 0), is_int(...))), array_values(array_filter(array_column($pairs, 1), is_int(...)))], 'all lines of both sides');
}
$vars = Tester::text("one\ntwo", "one\ntwo\nsee https://example.org.");
same(['see https://example.org.'], $vars['added_lines'], 'added lines');
same(['https://example.org/'], $vars['added_links'], 'added links');

// wikis
foreach (['enwiki' => 'en.wikipedia.org', 'https://hi.m.wikipedia.org/wiki/A' => 'hi.wikipedia.org', 'commonswiki' => 'commons.wikimedia.org', 'frwiktionary' => 'fr.wiktionary.org', 'zh_yuewiki' => 'zh-yue.wikipedia.org'] as $name => $host) {
    same($host, Wiki::find($name)->host, $name);
}
foreach (['example.com', 'https://en.wikipedia.org.example.com/', '127.0.0.1', 'a@b'] as $name) {
    try {
        same('refused', Wiki::find($name)->host, $name);
    } catch (WikiError) {
        same(true, true, $name);
    }
}
same(79, Wiki::filterId('https://en.wikipedia.org/wiki/Special:AbuseFilter/history/79/item/13354'), 'filter number');

$old = Wiki::$fake;
Wiki::$fake = static fn ($host, $params) => ['html' => match ($params['page'] ?? '') {
    'Special:AbuseFilter/history/2' => implode('', array_map(static fn ($id, $flags) => "<tr class=\"mw-abusefilter-history-id-$id\"><td class=\"TablePager_col_afh_timestamp\"><a href=\"/x\">17:0$id, 1 May 2026</a></td><td class=\"TablePager_col_afh_user_text\"><bdi>A</bdi></td><td class=\"TablePager_col_afh_public_comments\">Hidden</td><td class=\"TablePager_col_afh_flags mw-abusefilter-history-changed\">$flags</td></tr>", [5, 4, 3], ['Enabled', 'Hidden, Enabled', 'Enabled'])),
    'Special:AbuseFilter/history/2/item/4' => 'You do not have permission to view abuse filters marked as private.',
    default => '<textarea name="wpFilterRules">a &amp; b</textarea>',
}];
$wiki = Wiki::find('en.wikipedia.org');
same([false, true, false], array_column($wiki->versions(2), 'private'), 'private versions');
same('a & b', $wiki->version(2, 5), 'rules of a version');
try {
    $wiki->version(2, 4);
    same(true, false, 'private version');
} catch (WikiError $error) {
    same(I18n::t('wiki-private-version', '4', '2'), $error->getMessage(), 'private version');
}
Wiki::$fake = $old;
same('meta.wikimedia.org', Wiki::find('global')->host, 'global is meta');
same([false, true], [Wiki::find('enwiki')->runsGlobals(), Wiki::find('hiwiki')->runsGlobals()], 'where global filters run');
same(2, count(Ruleforge\Move::everywhere('"extendedconfirmed" in user_groups & page_namespace == 118 & "sysop" in user_groups & page_namespace == 0')), 'global filter notes');

// the filters on the help page have no mistakes
preg_match_all('~<pre>(.*?)</pre>|<td><code>([^<]*)</code></td></tr>~s', file_get_contents(__DIR__ . '/../views/help.php'), $m, PREG_SET_ORDER);
foreach ($m as $one) {
    $code = html_entity_decode($one[1] !== '' ? $one[1] : $one[2]);
    if (!str_starts_with($code, '/*')) {
        same([], array_filter(Ruleforge\Lint::check($code), static fn ($problem) => $problem['level'] !== 'hint'), "help: $code");
    }
}

foreach (['added_lines irlike "^#\s*redirect\s*\[\["' => 0, 'added_lines irlike "^spam"' => 1, 'added_lines irlike "^#redirect|^spam"' => 1] as $code => $tips) {
    same($tips, count(array_filter(Ruleforge\Lint::check($code), static fn ($problem) => $problem['key'] === 'hint-lines')), "line tip: $code");
}

// things that real filters do and that are fine
foreach (
    [
        'action == "edit" & page_namespace in [2, 3]' => 'warning-number-in-list',
        'action == "edit" & (user_age == 0 | user_type == "temp")' => 'warning-logged-out',
        'lcase(added_lines) rlike "(A|a)bc"' => 'warning-regex-capitals',
        'added_lines rlike "^\s+$|^$"' => 'hint-lines',
        'action == "edit" & added_lines rlike "^[A-Z0-9\s]*?[A-Z]{5}[A-Z\s]*$"' => 'hint-lines',
        '(action == "move" | "a" in new_pst)' => 'hint-heavy-instead',
        '/* later */' => 'error-empty',
    ] as $code => $key
) {
    same(false, in_array($key, keys($code), true), "$key for $code");
}
foreach (['page_namespace in [0, 12]' => 'warning-number-in-list', 'summary rlike "[(\A|b]x"' => 'error-regex-set', '/* later */' => 'hint-empty', 'added_lines rlike "^a$|b$"' => 'hint-lines'] as $code => $key) {
    same(true, in_array($key, keys($code), true), "$key for $code");
}

// what a test shows
$one = Tester::one('page_namespace == 1 & added_lines irlike "BUY\s+now" & rcount("a", summary) > 1', Tester::own(['new' => "x\nplease buy  now ok", 'summary' => 'aaa']));
same([false, true, true], array_column($one['parts'], 'result'), 'checks that were not needed');
same([true, false, false], array_column($one['parts'], 'needed'), 'needed checks');
same([true, false, false], array_column($one['parts'], 'decided'), 'checks that decided');
same(1, $one['conditions'], 'conditions without the extra checks');
same('buy  now', $one['parts'][1]['found'][0][1], 'found text');
same([[null, '3 > 1']], $one['parts'][2]['values'], 'value of a count');
same([['page_namespace', '0']], $one['parts'][0]['values'], 'value of a variable');
same(['summary'], array_values(array_intersect(['summary', 'action'], Tester::one('true', Tester::own([]))['vars']['change']['empty'])), 'empty variables');
same('गाली', Tester::one('added_lines contains "गाली"', Tester::own(['new' => str_repeat('यह ', 40) . 'गाली' . str_repeat(' है', 40)]))['parts'][0]['found'][0][1], 'found text in hindi');
$log = Tester::pasted('{"query":{"abuselog":[{"id":7,"title":"T","details":{"action":"move","moved_from_title":"A","oops<":"x","user_groups":[["x"]]}}]}}', Wiki::find('hiwiki'));
same([['action' => 'move', 'moved_from_title' => 'A'], 'T'], [$log['vars'], $log['title']], 'pasted log entry');
same([null, null, null], [Tester::pasted('{x', Wiki::find('hiwiki')), Tester::pasted('{"details":5}', Wiki::find('hiwiki')), Tester::pasted('{"a":1}', Wiki::find('hiwiki'))], 'pasted nonsense');
$edits = array_map(static fn ($n) => ['id' => $n, 'vars' => Tester::own(['summary' => $n % 2 ? 'spam' : 'scam'])], range(1, 4));
$many = Tester::many('x := "spam"; summary contains x & action == "edit"', $edits, 'summary contains "scam"');
same([[1, 3], [2, 4], [true, true]], [array_column($many['matched'], 'id'), array_column($many['lost'], 'id'), array_column($many['matched'], 'new')], 'new and lost matches');
same(['summary contains x', null], [$many['lost'][0]['stopped'], $many['matched'][0]['stopped']], 'the check that stopped it');
same(['3', '""', true], [Tester::one('x := "abc"; x == "abc"', Tester::own([]), 'length(x)')['also'], Tester::one('true', Tester::own([]), 'summary')['also'] ?: '""', Tester::one('true', Tester::own([]), 'foo(')['also'] !== null], 'something to work out besides');
same([[2, 4], [4, 4]], array_map(static fn ($rate) => [$rate['true'], $rate['known']], $many['rates']), 'how often checks are true');

// every text that is asked for exists
foreach ([...glob(__DIR__ . '/../src/*.php'), ...glob(__DIR__ . '/../views/*.php'), ...glob(__DIR__ . '/../public_html/*.*')] as $file) {
    preg_match_all('/(?:I18n::[th]|\bt)\(\s*\'([a-z][\w-]*[a-z\d])\'/', file_get_contents($file), $m);
    preg_match_all('/\'((?:error|warning|hint|note)-[a-z-]+)\'/', file_get_contents($file), $n);
    foreach ([...$m[1], ...$n[1]] as $key) {
        same(true, isset(I18n::all()[$key]), basename($file) . " needs the text $key");
    }
}
foreach (Ruleforge\Catalog::variables() as $name => $variable) {
    same(false, str_contains(Explain::variable($name), '(var-'), "text for $name");
}

// an exception that is also true without any reference
$zero = static fn ($code) => in_array('hint-both-zero', array_column(Lint::check($code), 'key'), true);
same(true, $zero('!(count("<ref>", removed_lines) == rcount("<ref name", added_lines))'), 'both zero');
same(false, $zero('!(count("<ref>", added_lines) > 0 & count("<ref>", removed_lines) == count("<ref>", added_lines))'), 'both zero with a guard');
same(false, $zero('count("<ref>", removed_lines) > count("<ref>", added_lines)'), 'more than');

// translations use the same $1, $2 and have no unknown keys
$english = json_decode(file_get_contents(__DIR__ . '/../i18n/en.json'), true);
foreach (array_diff(I18n::languages(), ['en']) as $language) {
    foreach (json_decode(file_get_contents(__DIR__ . "/../i18n/$language.json"), true) as $key => $text) {
        if ($key !== '@metadata') {
            preg_match_all('/\$\d/', $english[$key] ?? '', $m);
            preg_match_all('/\$\d/', $text, $n);
            same([true, []], [isset($english[$key]), array_merge(array_diff($m[0], $n[0]), array_diff($n[0], $m[0]))], "$language $key");
        }
    }
}

// real filters: nothing may crash, and the lighter version has to match the same
if (isset($argv[1])) {
    mt_srand(1);
    foreach (json_decode(file_get_contents($argv[1]), true)['query']['abusefilters'] as $row) {
        try {
            $code = str_replace("\r\n", "\n", $row['pattern'] ?? '');
            $filter = new Filter($code);
            Explain::run($code);
            $others = [new Filter(Optimizer::run($code)['code']), new Filter(Formatter::run($code)), new Filter(Lint::fix($code)['code']), new Filter(Builder::rules(Opener::form($code))['rules'])];
        } catch (SyntaxError) {
            continue;
        }
        $values = [];
        foreach ($filter->nodes() as $node) {
            if ($node->isLiteral() && $node->value() !== null) {
                $values[] = $node->value();
            }
        }
        $any = static fn () => $values ? $values[array_rand($values)] : 'x';
        for ($i = 0; $i < 40; $i++) {
            $vars = [];
            foreach (array_keys($filter->variables()) as $name) {
                $vars[$name] = match (Ruleforge\Catalog::variable($name)['type']) {
                    'int' => (int)$any() + mt_rand(-1, 1),
                    'bool' => (bool)mt_rand(0, 1),
                    'array' => [(string)$any(), (string)$any()],
                    default => $name === 'action' && mt_rand(0, 3) ? 'edit' : (string)$any(),
                };
            }
            try {
                $result = (new Evaluator($vars))->matches($filter->root);
                foreach ($others as $other) {
                    same($result, (new Evaluator($vars))->matches($other->root), "filter $row[id]");
                }
            } catch (SyntaxError) {
            }
        }
    }
}

echo "$done checks, $failed failed\n";
exit($failed ? 1 : 0);

<?php

use Ruleforge\Diff;
use Ruleforge\Explain;
use Ruleforge\I18n;
use Ruleforge\Regex;

/** the box that loads a filter from a wiki */
function loader(string $action, string $wiki, string $id): void
{
    ?>
    <form action="<?= $action ?>" method="get" class="loader">
        <div class="row">
            <div class="form-group col-sm-5">
                <label for="wiki"><?= I18n::h('wiki') ?></label>
                <input type="text" class="form-control" id="wiki" name="wiki" value="<?= e($wiki) ?>" placeholder="<?= I18n::h('wiki-placeholder') ?>" autocapitalize="off" autocorrect="off" spellcheck="false">
            </div>
            <div class="form-group col-sm-5">
                <label for="id"><?= I18n::h('filter-number') ?></label>
                <input type="text" class="form-control" id="id" name="id" value="<?= e($id) ?>" placeholder="<?= I18n::h('filter-number-placeholder') ?>" autocapitalize="off" required>
            </div>
            <div class="form-group col-sm-2">
                <button type="submit" class="btn btn-default btn-block"><?= I18n::h('load') ?></button>
            </div>
        </div>
    </form>
    <?php
}

/** which filter the rules came from. @param ?array $source from Load::source() */
function source(?array $source, ?string $last = null): void
{
    if (!$source) {
        return;
    }
    $filter = $source['filter'];
    $more = [];
    if (isset($filter['hits'])) {
        $more[] = I18n::h('check-hits', number_format($filter['hits']));
    }
    if ($last) {
        $more[] = I18n::h('check-last-hit', substr($last, 0, 10));
    }
    if (!($filter['enabled'] ?? true)) {
        $more[] = I18n::h('check-disabled');
    }
    if (!empty($filter['actions'])) {
        $more[] = e(implode(', ', $filter['actions']));
    }
    if ($source['global']) {
        $more[] = I18n::h($source['filter']['enabled'] ?? true ? 'global-runs' : 'global');
    }
    if ($source['changed']) {
        $more[] = I18n::h('source-changed');
    }
    $text = trim(I18n::t('check-loaded', $source['id'], $source['host'], $filter['description'] ?? ''), ': ');
    echo '<p id="source"><a href="' . e($source['url']) . '">' . I18n::html($text) . '</a>'
        . ($more ? ' <span class="text-muted">&middot; ' . implode(' &middot; ', $more) . '</span>' : '')
        . ' &middot; <a href="compare.php?history=' . e("$source[host]/$source[id]") . '">' . I18n::h('source-history') . '</a>'
        . ' &middot; <a href="?">' . I18n::h('source-clear') . "</a></p>\n";
}

/** goes into every form that sends the rules on */
function keep(?array $source): void
{
    if ($source) {
        echo '<input type="hidden" name="source" value="' . e("$source[host]/$source[id]") . "\">\n";
    }
}

function alert(string $kind, string $html): void
{
    echo "<div class=\"alert alert-$kind\">$html</div>\n";
}

/** a box with code and a copy button */
function code(string $code, string $id): void
{
    ?>
    <div class="code">
        <button type="button" class="btn btn-default btn-sm copy" data-copy="<?= $id ?>"><?= I18n::h('copy') ?></button>
        <pre id="<?= $id ?>" dir="ltr"><?= e($code) ?></pre>
    </div>
    <?php
}

/**
 * @param array[] $lines from Diff::lines()
 * @param bool $short leaves out the lines that are far from a change
 * @param bool $numbers with line numbers, and the far lines are only folded
 */
function difference(array $lines, bool $short = false, bool $numbers = false): void
{
    $near = [];
    // whole paragraphs are one line in wikitext, too long when they didn't change
    $html = array_map(static fn ($line) => e($short && $line[0] === ' ' ? mb_strimwidth($line[1], 0, 150, '…') : $line[1]), $lines);
    $mark = static fn ($pieces) => implode('', array_map(static fn ($piece) => $piece[0] ? '<b>' . e($piece[1]) . '</b>' : e($piece[1]), $pieces));
    for ($i = 0; $i < count($lines); $i++) {
        if ($lines[$i][0] === ' ') {
            continue;
        }
        $sides = ['-' => [], '+' => []];
        for ($start = $i; isset($lines[$i]) && $lines[$i][0] !== ' '; $i++) {
            $sides[$lines[$i][0]][] = $i;
        }
        $near += array_fill_keys(range($start - 2, $i + 1), true);
        if (count($sides['-']) === count($sides['+'])) {
            foreach ($sides['-'] as $n => $old) {
                $new = $sides['+'][$n];
                [$html[$old], $html[$new]] = array_map($mark, Diff::words($lines[$old][1], $lines[$new][1]));
            }
        }
    }
    $folds = $numbers && count(array_diff_key($lines, $near)) > 0;
    if ($folds) {
        echo '<p><button type="button" class="btn btn-default btn-sm unfold">' . I18n::h('compare-all') . "</button></p>\n";
    }
    echo '<pre class="diff' . ($numbers ? ' numbers' : '') . '" dir="ltr">';
    $gap = false;
    $count = ['-' => 0, '+' => 0];
    foreach ($lines as $i => [$sign]) {
        $far = !isset($near[$i]);
        $count['-'] += $sign === '+' ? 0 : 1;
        $count['+'] += $sign === '-' ? 0 : 1;
        if (($short || $numbers) && $far && !$gap) {
            echo "<span class=\"text-muted gap\">&hellip;\n</span>";
        }
        $gap = $far;
        if ($short && $far) {
            continue;
        }
        $class = ['+' => 'added', '-' => 'removed', ' ' => ''][$sign] . ($numbers && $far ? 'far' : '');
        echo "<span class=\"$class\"" . ($numbers ? ' data-line="' . $count[$sign === '-' ? '-' : '+'] . '"' : '') . ">$sign $html[$i]\n</span>";
    }
    echo "</pre>\n";
}

/** what a fix changes, with a bit of the text around it. @param array[] $edits [start, end, new text] */
function edits(string $code, array $edits): void
{
    usort($edits, static fn ($a, $b) => $a[0] <=> $b[0]);
    $clean = static fn ($text) => e(preg_replace('/\s+/', ' ', mb_scrub($text)));
    $length = strlen($code);
    // the start of a letter, not the middle of one
    $whole = static function (int $at) use ($code): int {
        while ($at > 0 && isset($code[$at]) && (ord($code[$at]) & 0xC0) === 0x80) {
            $at--;
        }
        return $at;
    };
    $at = $whole(max(0, $edits[0][0] - 25));
    echo '<code class="edits" dir="ltr">' . ($at > 0 ? '&hellip;' : '');
    foreach ($edits as [$start, $end, $text]) {
        if ($start - $at > 60) {
            echo $clean(mb_strcut($code, $at, 25)) . ' &hellip; ';
            $at = $whole($start - 25);
        }
        echo $clean(substr($code, $at, $start - $at));
        echo $end > $start ? '<del>' . $clean(substr($code, $start, $end - $start)) . '</del>' : '';
        echo $end > $start && $text !== '' ? ' ' : '';
        echo $text !== '' ? '<ins>' . $clean($text) . '</ins>' : '';
        $at = $end;
    }
    echo $clean(mb_strcut($code, $at, 25)) . ($at + 25 < $length ? '&hellip;' : '') . "</code>\n";
}

/** @param array[] $lines from Explain or Regex */
function lines(array $lines): void
{
    if (!$lines) {
        return;
    }
    echo '<ul class="words">';
    foreach ($lines as $line) {
        echo '<li>';
        if (!empty($line['label'])) {
            echo '<span class="label label-default">' . I18n::h('label-' . $line['label']) . '</span> ';
        }
        echo '<bdi>' . I18n::html($line['text']) . '</bdi>';
        if (isset($line['regex']) && !Regex::plain($line['regex']) && Regex::problem($line['regex']) === null) {
            $regex = new Regex();
            echo '<details><summary>' . I18n::h('words-pattern') . '</summary>';
            lines($regex->explain($regex->parse($line['regex'])));
            $example = $regex->example($line['regex']);
            if ($example !== null) {
                echo '<p>' . I18n::h('pieces-example') . ' <code>' . e($example) . '</code></p>';
            }
            echo '</details>';
        }
        lines($line['items']);
        echo "</li>\n";
    }
    echo '</ul>';
}

function words(string $code): void
{
    $words = Explain::run($code);
    if ($words['setup']) {
        echo '<p>' . I18n::h('explain-setup') . '</p>';
        lines($words['setup']);
    }
    echo '<p>' . e($words['head']) . '</p>';
    lines($words['lines']);
}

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
 * two columns like a diff on a wiki, one below the other on a phone
 *
 * @param array[] $lines from Diff::lines()
 * @param bool $fold keeps the lines far from a change behind a button, without it they are left out
 */
function difference(array $lines, bool $fold = false): void
{
    $rows = [];
    $near = [];
    $number = [1, 1];
    for ($i = 0; $i < count($lines); $i++) {
        if ($lines[$i][0] === ' ') {
            $rows[] = [' ', $number[0]++, $number[1]++, $lines[$i][1], $lines[$i][1]];
            continue;
        }
        $sides = ['-' => [], '+' => []];
        for (; isset($lines[$i]) && $lines[$i][0] !== ' '; $i++) {
            $sides[$lines[$i][0]][] = $lines[$i][1];
        }
        $i--;
        $first = count($rows);
        foreach (Diff::pairs($sides['-'], $sides['+']) as [$old, $new, $alike]) {
            $rows[] = ['*', $number[0], $number[1], $old === null ? null : $sides['-'][$old], $new === null ? null : $sides['+'][$new], $alike];
            $number[0] += $old === null ? 0 : 1;
            $number[1] += $new === null ? 0 : 1;
        }
        $near += array_fill_keys(range($first - 2, count($rows) + 1), true);
    }
    $far = array_diff_key($rows, $near);
    if ($fold && $far) {
        echo '<p><button type="button" class="btn btn-default btn-sm unfold">' . I18n::h('compare-all') . "</button></p>\n";
    }
    $marked = static fn ($pieces) => implode('', array_map(static fn ($piece) => $piece[0] ? '<b>' . e($piece[1]) . '</b>' : e($piece[1]), $pieces));
    // an empty cell has nothing to show on a phone
    $cell = static fn (string $class, ?string $html) => $html === null ? '<td class="none"></td><td class="none"></td>' : "<td class=\"sign $class\"></td><td class=\"$class\">$html</td>";
    echo '<table class="diff" dir="ltr"><colgroup><col class="sign"><col><col class="sign"><col></colgroup><tbody>';
    $hidden = true;
    foreach ($rows as $i => $row) {
        if (isset($far[$i])) {
            $hidden = true;
            if (!$fold) {
                continue;
            }
        } elseif ($hidden) {
            $hidden = false;
            echo '<tr class="gap"><td colspan="2">' . I18n::h('line', $row[1]) . '</td><td colspan="2" class="again">' . I18n::h('line', $row[2]) . "</td></tr>\n";
        }
        if ($row[0] === ' ') {
            // whole paragraphs are one line in wikitext, too long when they didn't change
            $text = e($fold ? $row[3] : mb_strimwidth($row[3], 0, 150, '…'));
            echo '<tr' . (isset($far[$i]) ? ' class="far"' : '') . "><td class=\"sign\"></td><td>$text</td><td class=\"sign again\"></td><td class=\"again\">$text</td></tr>\n";
            continue;
        }
        [$old, $new] = $row[5] ? array_map($marked, Diff::words($row[3], $row[4])) : [$row[3] === null ? null : e($row[3]), $row[4] === null ? null : e($row[4])];
        echo '<tr>' . $cell('removed', $old) . $cell('added', $new) . "</tr>\n";
    }
    echo "</tbody></table>\n";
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

/** the text a check found, with a bit around it */
function found(array $rows, bool $label = true): void
{
    foreach ($rows as [$before, $match, $after]) {
        echo '<small class="found">' . ($label ? '<span class="text-muted">' . I18n::h('test-found') . '</span> ' : '') . '<bdi>' . e($before) . '<mark>' . e($match) . '</mark>' . e($after) . '</bdi></small>';
    }
}

/** a list of tested edits. @param bool $open a button that shows every check, only on the test page */
function matches(array $rows, bool $open = true): void
{
    echo '<ul class="list-group">';
    foreach ($rows as $edit) { ?>
        <li class="list-group-item">
<?php if ($open) : ?>
            <button type="submit" form="test" name="open" value="<?= isset($edit['log']) ? 'log' : 'edit' ?>:<?= $edit['id'] ?>" class="btn btn-default btn-xs pull-right"><?= I18n::h('test-open') ?></button>
<?php endif ?>
            <a href="<?= e($edit['url']) ?>"><?= e($edit['title']) ?></a>
            <span class="<?= $edit['size'] < 0 ? 'text-danger' : 'text-success' ?>"><?= $edit['size'] > 0 ? '+' : '' ?><?= number_format($edit['size']) ?></span>
<?php if ($edit['new']) : ?>
            <span class="label label-info"><?= I18n::h('test-now') ?></span>
<?php endif ?>
<?php if ($edit['undone']) : ?>
            <span class="label label-default"><?= I18n::h('undone') ?></span>
<?php endif ?>
            <br><small class="text-muted"><bdi><?= e($edit['user']) ?></bdi> &middot; <bdi><?= e(mb_strimwidth($edit['summary'], 0, 140, '…')) ?></bdi></small>
<?php found($edit['found']) ?>
<?php if ($edit['stopped'] !== null) : ?>
            <br><small><span class="text-muted"><?= I18n::h('test-stopped') ?></span> <code dir="ltr"><?= e(mb_strimwidth($edit['stopped'], 0, 200, '…')) ?></code></small>
<?php endif ?>
        </li>
<?php }
    echo '</ul>';
}

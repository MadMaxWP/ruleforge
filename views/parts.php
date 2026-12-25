<?php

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
                <button type="submit" class="btn btn-default btn-block loader-button"><?= I18n::h('load') ?></button>
            </div>
        </div>
    </form>
    <?php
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
        <button type="button" class="btn btn-default btn-xs copy" data-copy="<?= $id ?>"><?= I18n::h('copy') ?></button>
        <pre id="<?= $id ?>" dir="ltr"><?= e($code) ?></pre>
    </div>
    <?php
}

/** @param array[] $lines from Diff::lines() */
function difference(array $lines): void
{
    echo '<pre class="diff" dir="ltr">';
    foreach ($lines as [$sign, $line]) {
        $class = ['+' => 'added', '-' => 'removed', ' ' => ''][$sign];
        echo "<span class=\"$class\">$sign " . e($line) . "</span>\n";
    }
    echo "</pre>\n";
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
            echo '<span class="label label-default label-' . $line['label'] . '">' . I18n::h('label-' . $line['label']) . '</span> ';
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

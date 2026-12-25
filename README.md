# ruleforge

Make, check and test MediaWiki abuse filters: https://ruleforge.toolforge.org/

* **Make**: fill in a form and get the rules, with the text for `Special:AbuseFilter/import`. Existing filters can be opened in it.
* **Check**: find mistakes and old variables, fix them, make a filter lighter, read it in plain words.
* **Test**: run a filter on your own text, on one edit or on the latest edits of a wiki.
* **Scan**: check every public filter of up to five wikis, with CSV and wikitext export.
* **Patterns**: build a regex from blocks and try it.
* **Compare**: see what changed between two filters, or what to look at before copying one to another wiki.

Only public filters are loaded. Rules that are pasted are not stored.

## Layout

```
public_html/   pages, scripts and styles
src/           parser, checks, optimizer, explanations, form, tests on edits, wiki api
views/         templates
data/          variables, form templates, look-alike letters
bin/           weekly update
i18n/          texts
tests/         run with php tests/run.php
```

## New variables

GitHub runs `bin/update.php` every Monday. It reads the code of AbuseFilter and the extensions that add variables to it, updates `data/` and deploys when something changed. Nothing to do by hand.

For a new variable it guesses the type and how heavy it is from the name, so have a look at that commit. When a function was added, changed or removed, the run fails and GitHub sends a mail, because that needs a change in `src/Evaluator.php`.

## Setup

Runs on the Toolforge build service. Pushing to `main` deploys it. Needs PHP 8.4 and no settings.

To run it locally:

    composer install
    php -S localhost:8000 -t public_html

## API

Send JSON or form fields to `/api.php`. Rules come from `rules`, or from `wiki` and `id`.

| `action` | Gives |
| --- | --- |
| `check` | `problems` |
| `fix`, `format` | `rules` |
| `optimize` | `rules`, `notes`, `before`, `after` |
| `explain` | `head`, `setup`, `lines` |
| `regex` | explanation, example and matches for `pattern` and `text` |

## License

GPL-2.0-or-later. The rules are read the way the [AbuseFilter](https://www.mediawiki.org/wiki/Extension:AbuseFilter) extension does it, `tests/parser` has its test cases. `data/equivset.json` is from [Equivset](https://github.com/wikimedia/Equivset).

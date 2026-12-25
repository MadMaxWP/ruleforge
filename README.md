# ruleforge

Make, check and test MediaWiki abuse filters.

https://ruleforge.toolforge.org/

It can also scan the public filters of a wiki, compare two filters and build regex patterns. Private filters can't be loaded, and pasted rules are not stored.

## Development

Needs PHP 8.4.

    composer install
    php -S localhost:8000 -t public_html
    php tests/run.php

Pushing to `main` deploys to Toolforge. The repo needs the secret `TOOLS_DEPLOY_TOKEN`, from `toolforge components deploy-token create`.

## Variables

`bin/update.php` runs every Monday on GitHub and updates `data/` from the AbuseFilter code. The type and cost of a new variable are guessed, so check that commit. The run fails if a function changed, fix that in `src/Evaluator.php`.

## API

Send `action` to `/api.php` with `rules`, or with `wiki` and `id`.

| Action | Returns |
| --- | --- |
| `check` | `problems` |
| `fix`, `format` | `rules` |
| `optimize` | `rules`, `notes`, `before`, `after` |
| `explain` | `head`, `setup`, `lines` |

`regex` takes `pattern` and `text`, and returns what the pattern means and what it matches.

## License

GPL-2.0-or-later. The tests in `tests/parser` are from [AbuseFilter](https://www.mediawiki.org/wiki/Extension:AbuseFilter), `data/equivset.json` is from [Equivset](https://github.com/wikimedia/Equivset).

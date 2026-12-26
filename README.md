# ruleforge

Make, check and test MediaWiki abuse filters.

https://ruleforge.toolforge.org/

It can also scan the public filters of a wiki, compare two filters and build regex patterns. Private filters can't be loaded.

Test a filter before you change it on a wiki.

## Privacy

What you paste is only used to answer that request. The tool doesn't save it or write it to its logs. Your browser keeps the language and the light or dark theme.

## Development

Needs PHP 8.4.

    composer install
    php -S localhost:8000 -t public_html
    php tests/run.php

Pushing to `main` deploys to Toolforge. The repo needs the secret `TOOLS_DEPLOY_TOKEN`, from `toolforge components deploy-token create`.

## Variables

`bin/update.php` runs every Monday on GitHub and updates `data/` from the AbuseFilter code. The type and cost of a new variable are guessed, so check that commit. The run fails if a function changed, fix that in `src/Evaluator.php`.

## API

Send `action` to `/api.php` with `rules`, or with `wiki` and `id`. Use POST for `rules`, because addresses can end up in the server log.

| Action | Returns |
| --- | --- |
| `check` | `problems` |
| `fix`, `format` | `rules` |
| `optimize` | `rules`, `notes`, `before`, `after` |
| `explain` | `head`, `setup`, `lines` |

`regex` takes `pattern` and `text`, and returns what the pattern means and what it matches.

## On the wiki

`gadget/ruleforge.js` adds a button with the tips next to the syntax check on Special:AbuseFilter. Copy it to a page like `User:Example/ruleforge.js` on Meta and add this to your `global.js`:

    mw.loader.load( 'https://meta.wikimedia.org/w/index.php?title=User:Example/ruleforge.js&action=raw&ctype=text/javascript' );

For a public filter it sends only the wiki and the number. Rules that you changed or that are not saved yet are sent when you press the button. For private and protected filters nothing is sent.

## Contributing

Pull requests and [issues](https://github.com/MadMaxWP/ruleforge/issues) are welcome. Run the tests before you send one.

To add a language:

1. Copy `i18n/en.json` to `i18n/<code>.json`, like `i18n/mr.json`.
2. Put your username in `authors` and translate the texts.
3. Keep `$1`, `$2` and everything between backticks as it is. `{{PLURAL:$1|one|many}}` takes two forms.
4. Send a pull request.

The language shows up in the menu by itself. Delete the lines you don't translate, they stay in English. Add `?uselang=qqx` to an address to see which text is where. The help page is only in English.

## License

GPL-2.0-or-later. The tests in `tests/parser` are from [AbuseFilter](https://www.mediawiki.org/wiki/Extension:AbuseFilter), `data/equivset.json` is from [Equivset](https://github.com/wikimedia/Equivset).

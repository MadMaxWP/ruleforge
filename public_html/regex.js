/* builds a pattern from blocks. used on the pattern page and inside the filter form */
(function () {
    'use strict';

    var data = JSON.parse(document.getElementById('data').textContent);

    function t(key) {
        var text = data.texts[key] || '(' + key + ')';
        var params = Array.prototype.slice.call(arguments, 1);
        text = text.replace(/\{\{PLURAL:\$(\d)\|([^{}]*)\}\}/g, function (all, number, forms) {
            forms = forms.split('|');
            return Number(params[number - 1]) === 1 ? forms[0] : forms[forms.length - 1];
        });
        return text.replace(/\$(\d)/g, function (all, number) {
            return params[number - 1];
        });
    }

    // el('div', {class: 'x', onclick: f}, child, 'text')
    function el(tag, attributes) {
        var node = document.createElement(tag);
        Object.keys(attributes || {}).forEach(function (name) {
            var value = attributes[name];
            if (name.indexOf('on') === 0) {
                node.addEventListener(name.slice(2), value);
            } else if (typeof value === 'boolean' || name === 'value') {
                node[name] = value;
            } else if (value !== null && value !== undefined) {
                node.setAttribute(name, value);
            }
        });
        Array.prototype.slice.call(arguments, 2).forEach(function (child) {
            if (child !== null && child !== undefined) {
                node.append(child);
            }
        });
        return node;
    }

    // `code` in a text becomes a code tag
    function rich(text) {
        var span = el('span');
        text.split('`').forEach(function (part, i) {
            span.append(i % 2 ? el('code', { dir: 'ltr' }, part) : part);
        });
        return span;
    }

    function select(options, value, change, label) {
        var box = el('select', { class: 'form-control', 'aria-label': label || null, onchange: function () { change(box.value); } });
        options.forEach(function (option) {
            box.append(el('option', { value: option[0], selected: String(option[0]) === String(value) }, option[1]));
        });
        return box;
    }

    // same as the lists the server draws
    function lines(items) {
        var list = el('ul', { class: 'words' });
        items.forEach(function (item) {
            var line = el('li', {});
            if (item.label) {
                line.append(el('span', { class: 'label label-default' }, t('label-' + item.label)), ' ');
            }
            line.append(rich(item.text));
            if (item.pattern && item.pattern.length) {
                line.append(el('details', {}, el('summary', {}, t('words-pattern')), lines(item.pattern)));
            }
            if (item.items.length) {
                line.append(lines(item.items));
            }
            list.append(line);
        });
        return list;
    }

    function ask(body) {
        return fetch('api.php' + location.search.replace(/^.*?(uselang=[\w-]+).*$|^.*$/, function (all, language) { return language ? '?' + language : ''; }), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        }).then(function (response) {
            return response.json();
        });
    }

    // waits until typing stops, and drops answers that come too late
    function later(send, show) {
        var timer = null;
        var turn = 0;
        return function () {
            clearTimeout(timer);
            timer = setTimeout(function () {
                var mine = ++turn;
                send().then(function (answer) {
                    if (mine === turn) {
                        show(answer);
                    }
                }, function () {});
            }, 300);
        };
    }

    var READY = {
        link: 'https?://[^\\s\\]|<>"]+',
        email: '[\\w.+-]+@[\\w-]+(?:\\.[\\w-]+)+',
        phone: '\\+?\\d[\\d\\s().-]{7,}\\d',
        ip: '\\b(?:\\d{1,3}\\.){3}\\d{1,3}\\b',
        date: '\\b\\d{4}-\\d{2}-\\d{2}\\b',
        caps: '(?:\\p{Lu}[\\s!]*){10,}',
        repeat: '([^\\s])\\1{4,}',
        marks: '[!?]{3,}',
        ref: '<ref[^>]*>',
        wikilink: '\\[\\[[^\\]|]+(?:\\|[^\\]]*)?\\]\\]',
        template: '\\{\\{[^{}]+\\}\\}',
        heading: '(?:^|\\n)={2,6}[^=\\n]+={2,6}',
        html: '</?[a-zA-Z][^>]*>',
        emoji: '[\\x{1F300}-\\x{1FAFF}\\x{2600}-\\x{27BF}]',
        invisible: '[\\x{200B}-\\x{200F}\\x{202A}-\\x{202E}\\x{2060}\\x{FEFF}]'
    };
    var SCRIPTS = ['Arabic', 'Armenian', 'Bengali', 'Cyrillic', 'Devanagari', 'Ethiopic', 'Georgian', 'Greek', 'Gujarati', 'Gurmukhi', 'Han', 'Hangul', 'Hebrew', 'Hiragana', 'Kannada', 'Katakana', 'Khmer', 'Lao', 'Latin', 'Malayalam', 'Myanmar', 'Ol_Chiki', 'Oriya', 'Sinhala', 'Tamil', 'Telugu', 'Thaana', 'Thai', 'Tibetan'];
    var KINDS = ['text', 'oneof', 'stretched', 'spaced', 'digit', 'letter', 'capital', 'space', 'any', 'notspace', 'chars', 'notchars', 'same', 'link', 'emoji', 'script', 'own'];
    // blocks that say themselves how often
    var FIXED = ['same', 'link'];
    var WITH_VALUE = ['text', 'oneof', 'stretched', 'spaced', 'chars', 'notchars', 'script', 'own'];

    var LETTER = '[\\p{L}\\p{M}\\p{N}_]';

    function escape(text) {
        return text.replace(/[\\^$.*+?()[\]{}|#]/g, '\\$&');
    }

    function letters(word) {
        return Array.from(word);
    }

    function piece(part, groups) {
        var value = part.value || '';
        var single = false;
        var out;
        switch (part.kind) {
            case 'text':
                out = escape(value);
                single = letters(value).length === 1;
                break;
            case 'oneof':
                out = value.split('\n').map(function (word) { return escape(word.trim()); }).filter(Boolean).join('|');
                out = out && '(?:' + out + ')';
                single = true;
                break;
            case 'stretched':
                out = letters(value.trim()).map(function (letter) { return letter === ' ' ? '\\s+' : escape(letter) + '+'; }).join('');
                break;
            case 'spaced':
                out = letters(value.replace(/\s/g, '')).map(escape).join('[\\W_]*');
                break;
            case 'chars':
            case 'notchars':
                out = value && '[' + (part.kind === 'chars' ? '' : '^') + value.replace(/[\\\]^[-]/g, '\\$&') + ']';
                single = true;
                break;
            case 'same':
                groups.count++;
                return '(\\S)\\' + groups.count + '{' + Math.max(1, (Number(part.min) || 5) - 1) + ',}';
            case 'own':
                // \1 means the first group of this block, not of the whole pattern
                out = value.replace(/\\(\\|[1-9]\d?)/g, function (all, number) {
                    return number === '\\' ? all : '\\' + (Number(number) + groups.count);
                });
                break;
            case 'link':
                return READY.link;
            case 'script':
                out = '\\p{' + (value || SCRIPTS[0]) + '}';
                single = true;
                break;
            default:
                out = { digit: '\\d', letter: '\\p{L}', capital: '\\p{Lu}', space: '\\s', any: '.', notspace: '\\S', emoji: READY.emoji }[part.kind];
                single = true;
        }
        if (!out) {
            return '';
        }
        var min = Math.max(0, Number(part.min) || 0);
        var max = Math.max(min, Number(part.max) || 0);
        var times = {
            one: '', maybe: '?', some: '+', many: '*', exact: '{' + Math.max(1, min) + '}', least: '{' + min + ',}', between: '{' + min + ',' + Math.max(1, max) + '}'
        }[part.times || 'one'];
        groups.count += (out.match(/(^|[^\\])\((?!\?)/g) || []).length;
        return times && !single ? '(?:' + out + ')' + times : out + times;
    }

    function build(state) {
        var groups = { count: 0 };
        var out = state.pieces.map(function (part) { return piece(part, groups); }).join('');
        if (!out) {
            return '';
        }
        if ((state.word || state.start || state.end) && out.indexOf('|') !== -1) {
            out = '(?:' + out + ')';
        }
        if (state.word) {
            // \b stops working next to signs like ी, so other scripts need the long way
            out = /[^\x00-\x7f]/.test(out) ? '(?<!' + LETTER + ')' + out + '(?!' + LETTER + ')' : '\\b' + out + '\\b';
        }
        return (state.start ? '^' : '') + out + (state.end ? '$' : '');
    }

    /**
     * draws the builder into a box
     * options: pattern, ignore, change(pattern, ignore), full (with the test box)
     */
    function RegexMaker(box, options) {
        var state = { pieces: [], start: false, end: false, word: false };
        var pattern = options.pattern || '';
        var ignore = options.ignore !== false;
        var sample = '';
        if (pattern) {
            state.pieces.push({ kind: 'own', value: pattern, times: 'one' });
        }

        var blocks = el('div', { class: 'pieces' });
        var field = el('input', { type: 'text', class: 'form-control rules', dir: 'ltr', value: pattern, spellcheck: 'false', autocapitalize: 'off', autocorrect: 'off', 'aria-label': t('pieces-pattern') });
        var status = el('div', { class: 'status', 'aria-live': 'polite' });
        var meaning = el('div', {});
        var marked = el('div', { class: 'marked', dir: 'auto' });
        var found = el('p', { class: 'text-muted' });

        var refresh = later(function () {
            return ask({ action: 'regex', pattern: pattern, ignore: ignore, text: sample });
        }, function (answer) {
            status.replaceChildren();
            meaning.replaceChildren();
            marked.replaceChildren();
            found.textContent = '';
            field.parentNode.classList.toggle('has-error', Boolean(answer.problem));
            if (!pattern) {
                return;
            }
            if (answer.problem || answer.error) {
                status.append(el('p', { class: 'text-danger' }, rich(answer.problem || answer.error)));
                return;
            }
            status.append(el('p', { class: 'text-success' }, t('regex-ok')));
            answer.warnings.forEach(function (warning) {
                status.append(el('p', { class: 'text-warning' }, rich(warning)));
            });
            meaning.append(el('strong', { class: 'title' }, t('pieces-explain')), lines(answer.explain));
            if (answer.example !== null) {
                meaning.append(el('p', {}, t('pieces-example') + ' ', el('code', { dir: 'auto' }, answer.example)));
            }
            answer.parts.forEach(function (part) {
                marked.append(part[1] ? el('mark', {}, part[0]) : part[0]);
            });
            if (sample) {
                found.textContent = answer.count ? t('pieces-found', answer.count) : t('pieces-not-found');
            }
        });

        function changed(fromField) {
            if (!fromField) {
                pattern = build(state);
                field.value = pattern;
            }
            if (options.change) {
                options.change(pattern, ignore);
            }
            refresh();
        }

        function row(part, index) {
            function set(name) {
                return function (value) {
                    part[name] = value;
                    changed();
                };
            }
            function number(name) {
                return el('input', { type: 'number', class: 'form-control number', min: '0', max: '1000', value: part[name] === undefined ? '' : part[name], 'aria-label': t('pieces-times'), oninput: function (event) { set(name)(event.target.value); } });
            }
            var line = el('div', { class: 'piece' });
            line.append(select(KINDS.map(function (kind) { return [kind, t('piece-' + kind)]; }), part.kind, function (kind) {
                part.kind = kind;
                part.value = kind === 'script' ? SCRIPTS[0] : (WITH_VALUE.indexOf(kind) === -1 || SCRIPTS.indexOf(part.value) !== -1 ? '' : part.value);
                if (kind === 'same') {
                    part.min = 5;
                }
                draw();
                changed();
            }));
            if (part.kind === 'script') {
                line.append(select(SCRIPTS.map(function (script) { return [script, script.replace('_', ' ')]; }), part.value, set('value'), t('piece-script')));
            } else if (part.kind === 'oneof') {
                line.append(el('textarea', { class: 'form-control', rows: '3', placeholder: t('make-lines'), 'aria-label': t('piece-oneof'), value: part.value || '', oninput: function (event) { set('value')(event.target.value); } }));
            } else if (WITH_VALUE.indexOf(part.kind) !== -1) {
                line.append(el('input', { type: 'text', class: 'form-control', 'aria-label': t('piece-' + part.kind), value: part.value || '', autocapitalize: 'off', oninput: function (event) { set('value')(event.target.value); } }));
            }
            if (part.kind === 'same') {
                line.append(number('min'));
            } else if (FIXED.indexOf(part.kind) === -1) {
                line.append(select(['one', 'maybe', 'some', 'many', 'exact', 'least', 'between'].map(function (times) { return [times, t('times-' + times)]; }), part.times, function (times) {
                    part.times = times;
                    part.min = part.min || 2;
                    part.max = part.max || 5;
                    draw();
                    changed();
                }, t('pieces-times')));
                if (['exact', 'least', 'between'].indexOf(part.times) !== -1) {
                    line.append(number('min'));
                }
                if (part.times === 'between') {
                    line.append(number('max'));
                }
            }
            line.append(el('button', { type: 'button', class: 'btn btn-default remove', title: t('make-remove'), 'aria-label': t('make-remove'), onclick: function () {
                state.pieces.splice(index, 1);
                draw();
                changed();
            } }, '×'));
            return line;
        }

        function draw() {
            blocks.replaceChildren.apply(blocks, state.pieces.map(row));
        }

        function check(name, label) {
            return el('label', { class: 'checkbox-inline' }, el('input', { type: 'checkbox', checked: name === 'ignore' ? ignore : state[name], onchange: function (event) {
                if (name === 'ignore') {
                    ignore = event.target.checked;
                    changed(true);
                } else {
                    state[name] = event.target.checked;
                    changed();
                }
            } }), ' ' + label);
        }

        field.addEventListener('input', function () {
            pattern = field.value;
            // typed by hand, so it becomes one block
            state = { pieces: pattern ? [{ kind: 'own', value: pattern, times: 'one' }] : [], start: false, end: false, word: false };
            box.querySelectorAll('.anchors input').forEach(function (input) { input.checked = false; });
            draw();
            changed(true);
        });

        var ready = select([['', t('pieces-ready')]].concat(Object.keys(READY).map(function (name) { return [name, t('ready-' + name)]; })), '', function (name) {
            if (name) {
                state.pieces.push({ kind: 'own', value: READY[name], times: 'one' });
                ready.value = '';
                draw();
                changed();
            }
        }, t('pieces-ready'));

        box.replaceChildren(
            el('div', { class: options.full ? 'maker' : 'maker well well-sm' },
                el('strong', { class: 'title' }, t('pieces-title')),
                blocks,
                el('div', { class: 'row' },
                    el('div', { class: 'col-sm-6 form-group' }, el('button', { type: 'button', class: 'btn btn-default btn-block', onclick: function () {
                        state.pieces.push({ kind: 'text', value: '', times: 'one' });
                        draw();
                        blocks.lastChild.querySelector('input').focus();
                    } }, '+ ' + t('pieces-add'))),
                    el('div', { class: 'col-sm-6 form-group' }, ready)
                ),
                el('div', { class: 'form-group anchors' }, check('start', t('pieces-start')), check('end', t('pieces-end')), check('word', t('pieces-word'))),
                options.full ? el('div', { class: 'form-group' }, check('ignore', t('pieces-case'))) : null,
                el('div', { class: 'form-group' }, el('strong', { class: 'title' }, t('pieces-pattern')), field),
                status,
                meaning,
                el('div', { class: 'form-group' },
                    el('strong', { class: 'title' }, t('pieces-try')),
                    el('textarea', { class: 'form-control', rows: '3', placeholder: t('pieces-try-placeholder'), 'aria-label': t('pieces-try'), oninput: function (event) {
                        sample = event.target.value;
                        refresh();
                    } })
                ),
                marked,
                found
            )
        );
        draw();
        refresh();

        this.ignore = function (value) {
            ignore = value;
            refresh();
        };
    }

    window.ruleforge = { t: t, el: el, rich: rich, select: select, lines: lines, ask: ask, later: later, data: data, RegexMaker: RegexMaker };
}());

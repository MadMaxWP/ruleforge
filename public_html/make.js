(function () {
    'use strict';

    var rf = window.ruleforge;
    var t = rf.t;
    var el = rf.el;
    var opened = rf.data.form;
    var form = opened || { match: 'all', items: [] };
    var then = { by: ['user'], times: 3, seconds: 60 };

    var OPS = {
        text: ['any', 'all', 'none', 'is', 'isnot', 'starts', 'ends', 'regex', 'not_regex', 'times', 'longer', 'shorter'],
        number: ['less', 'more', 'is', 'not'],
        time: ['less', 'more', 'is', 'not'],
        choice: ['is', 'not'],
        group: ['in', 'not'],
        ip: ['in', 'not'],
        yesno: ['yes', 'no'],
        delta: ['grew', 'shrank', 'under'],
        pattern: [],
        code: []
    };
    var UNITS = [[60, 'minutes'], [3600, 'hours'], [86400, 'days'], [2592000, 'months'], [31536000, 'years']];

    function kind(name) {
        return Object.keys(rf.data.subjects).reduce(function (found, group) {
            return found || rf.data.subjects[group][name];
        }, null);
    }

    function groupOf(name) {
        return Object.keys(rf.data.subjects).filter(function (group) {
            return rf.data.subjects[group][name];
        })[0];
    }

    function fresh(subject) {
        var item = { subject: subject, op: OPS[kind(subject).kind][0] || '', value: '', loose: 'case' };
        if (kind(subject).kind === 'choice') {
            item.value = [];
        }
        if (kind(subject).kind === 'group') {
            item.op = 'not';
            item.value = 'autoconfirmed';
        }
        if (kind(subject).kind === 'time') {
            item.unit = 86400;
        }
        return item;
    }

    var update = rf.later(function () {
        then.global = document.getElementById('global').checked;
        return rf.ask({ action: 'build', form: form, then: then, name: document.getElementById('name').value });
    }, function (answer) {
        var has = Boolean(answer.rules);
        document.getElementById('empty').classList.toggle('hidden', has);
        document.getElementById('output').classList.toggle('hidden', !has);
        if (!has) {
            return;
        }
        var notes = document.getElementById('notes');
        notes.replaceChildren();
        if (answer.empty) {
            notes.append(el('div', { class: 'alert alert-warning' }, t('make-unfinished', answer.empty)));
        }
        answer.problems.forEach(function (problem) {
            notes.append(el('div', { class: 'alert alert-' + { error: 'danger', warning: 'warning', hint: 'info' }[problem.level] }, rf.rich(problem.text)));
        });
        var everywhere = document.getElementById('everywhere');
        everywhere.replaceChildren.apply(everywhere, answer.everywhere.map(function (note) {
            return el('li', {}, rf.rich(note));
        }));
        var words = document.getElementById('words');
        words.replaceChildren();
        if (answer.explain.setup.length) {
            words.append(el('p', {}, t('explain-setup')), rf.lines(answer.explain.setup));
        }
        words.append(el('p', {}, answer.explain.head), rf.lines(answer.explain.lines));
        document.getElementById('code').textContent = answer.rules;
        document.getElementById('rules').value = answer.rules;
        document.getElementById('import').value = answer.import;
    });

    function patternBox(item, name) {
        var wrap = el('div', { class: 'wide' });
        var input = el('input', { type: 'text', class: 'form-control rules', dir: 'ltr', placeholder: t('make-pattern'), 'aria-label': t('make-pattern'), value: item[name] || '', spellcheck: 'false', autocapitalize: 'off', autocorrect: 'off', oninput: function () {
            item[name] = input.value;
            update();
        } });
        var maker = el('div', { class: 'hidden' });
        var button = el('button', { type: 'button', class: 'btn btn-default', onclick: function () {
            var open = maker.classList.toggle('hidden');
            button.textContent = t(open ? 'make-pattern-build' : 'make-pattern-close');
            if (!open) {
                new rf.RegexMaker(maker, { pattern: input.value, ignore: item.loose !== 'exact', change: function (pattern) {
                    input.value = pattern;
                    item[name] = pattern;
                    update();
                } });
            }
        } }, t('make-pattern-build'));
        wrap.append(el('div', { class: 'input-group' }, input, el('span', { class: 'input-group-btn' }, button)), maker);
        return wrap;
    }

    function area(item, placeholder, code) {
        return el('textarea', { class: 'form-control wide' + (code ? ' rules' : ''), dir: code ? 'ltr' : null, spellcheck: code ? 'false' : null, rows: String(Math.min(code ? 14 : 6, Math.max(2, String(item.value || '').split('\n').length))), placeholder: t(placeholder), 'aria-label': t(placeholder), autocapitalize: 'off', value: item.value || '', oninput: function (event) {
            item.value = event.target.value;
            update();
        } });
    }

    function number(item, name, unit) {
        var input = el('input', { type: 'number', class: 'form-control number', min: '0', value: item[name] === undefined ? '' : item[name], oninput: function () {
            item[name] = input.value;
            update();
        } });
        return unit ? el('span', { class: 'with-unit' }, input, ' ' + t(unit)) : input;
    }

    function valueBoxes(item, redraw) {
        var type = kind(item.subject);
        var boxes = [];
        function choose(name) {
            return function (value) {
                item[name] = value;
                update();
            };
        }
        switch (type.kind) {
            case 'choice':
                // a wiki can have more namespaces than the usual ones
                return [el('div', { class: 'wide' }, type.values.concat(item.value.filter(function (value) { return type.values.indexOf(value) === -1; })).map(function (value) {
                    return el('label', { class: 'checkbox-inline' }, el('input', { type: 'checkbox', checked: item.value.indexOf(value) !== -1, onchange: function (event) {
                        item.value = item.value.filter(function (other) { return other !== value; });
                        if (event.target.checked) {
                            item.value.push(value);
                        }
                        update();
                    } }), ' ' + (rf.data.texts[type.choices + '-' + value] ? t(type.choices + '-' + value) : t(type.choices + '-other', value)));
                }).reduce(function (all, label) {
                    all.append(label);
                    return all;
                }, document.createDocumentFragment()))];
            case 'group':
                return [area(item, 'make-groups')];
            case 'ip':
                return [area(item, 'make-ranges')];
            case 'number':
                return [number(item, 'value')];
            case 'time':
                return [number(item, 'value'), rf.select(UNITS.map(function (unit) { return [unit[0], t('unit-' + unit[1])]; }), item.unit, choose('unit'))];
            case 'delta':
                return [number(item, 'value', 'unit-bytes')];
            case 'pattern':
                return [patternBox(item, 'value')];
            case 'code':
                return [area(item, 'make-code-placeholder', true)];
            case 'yesno':
                return [];
        }
        if (item.op === 'longer' || item.op === 'shorter') {
            return [number(item, 'value', 'unit-characters')];
        }
        if (['regex', 'not_regex', 'times'].indexOf(item.op) !== -1) {
            if (item.op === 'times') {
                boxes.push(number(item, 'number', 'unit-times'));
            }
            boxes.push(patternBox(item, 'value'));
            boxes.push(rf.select([['case', t('loose-case')], ['exact', t('loose-exact')]], item.loose === 'exact' ? 'exact' : 'case', function (value) {
                item.loose = value;
                redraw();
                update();
            }, t('make-loose')));
        } else {
            boxes.push(area(item, 'make-lines'));
            boxes.push(rf.select(['case', 'lookalike', 'spaced', 'exact'].map(function (loose) { return [loose, t('loose-' + loose)]; }), item.loose, choose('loose'), t('make-loose')));
        }
        if (item.subject === 'added_lines' && (item.op === 'any' || item.op === 'regex')) {
            boxes.push(el('label', { class: 'checkbox-inline wide' }, el('input', { type: 'checkbox', checked: Boolean(item.fresh), onchange: function (event) {
                choose('fresh')(event.target.checked);
            } }), ' ' + t('make-fresh')));
        }
        return boxes;
    }

    function row(item, parent, redraw) {
        var group = groupOf(item.subject);
        var ops = OPS[kind(item.subject).kind];
        var type = kind(item.subject).kind;
        var line = el('li', { class: 'list-group-item check' });
        line.append(el('span', { class: 'label label-default' }, t('label-' + group)));
        // own rules have nothing to choose
        if (type !== 'code') {
            line.append(rf.select(Object.keys(rf.data.subjects[group]).map(function (name) { return [name, t('subject-' + name)]; }), item.subject, function (name) {
                var next = fresh(name);
                // keep what was typed when the new one works the same way
                if (kind(name).kind === type) {
                    next.op = item.op;
                    next.value = type === 'choice' ? [] : item.value;
                    next.loose = item.loose;
                }
                parent.items[parent.items.indexOf(item)] = next;
                redraw();
                update();
            }, t('make-when')));
        }
        if (ops.length) {
            line.append(rf.select(ops.map(function (op) {
                var name = op === 'not' && (type === 'group' || type === 'ip') ? 'notin' : op;
                return [op, t('op-' + name)];
            }), item.op, function (op) {
                var patterns = ['regex', 'not_regex', 'times'];
                // a list of words is no pattern and the other way round
                if (type === 'text' && (patterns.indexOf(op) === -1) !== (patterns.indexOf(item.op) === -1)) {
                    item.value = '';
                }
                item.op = op;
                redraw();
                update();
            }));
        }
        valueBoxes(item, redraw).forEach(function (box) {
            line.append(box);
        });
        line.append(remove(item, parent, redraw));
        return line;
    }

    function remove(item, parent, redraw) {
        return el('button', { type: 'button', class: 'btn btn-default remove', title: t('make-remove'), 'aria-label': t('make-remove'), onclick: function () {
            parent.items.splice(parent.items.indexOf(item), 1);
            redraw();
            update();
        } }, '×');
    }

    function drawGroup(group, box, parent, redrawParent) {
        function redraw() {
            var head = el('div', { class: 'panel-heading' }, el('span', {}, t('make-match')), rf.select([['all', t('make-all')], ['any', t('make-any')], ['none', t('make-none')]], group.match, function (value) {
                group.match = value;
                update();
            }));
            if (parent) {
                head.append(remove(group, parent, redrawParent));
            }
            var list = el('ul', { class: 'list-group' });
            group.items.forEach(function (item) {
                if (item.items) {
                    var inner = el('div', {});
                    drawGroup(item, inner, group, redraw);
                    list.append(el('li', { class: 'list-group-item' }, inner));
                } else {
                    list.append(row(item, group, redraw));
                }
            });
            var add = el('div', { class: 'panel-footer buttons' }, el('span', {}, t('make-add')));
            [['user', 'user_groups'], ['page', 'page_namespace'], ['change', 'added_lines'], ['code', 'code']].forEach(function (button) {
                add.append(el('button', { type: 'button', class: 'btn btn-default', onclick: function () {
                    group.items.push(fresh(button[1]));
                    redraw();
                    update();
                } }, t('make-add-' + button[0])));
            });
            add.append(el('button', { type: 'button', class: 'btn btn-default', onclick: function () {
                group.items.push({ match: group.match === 'any' ? 'all' : 'any', items: [] });
                redraw();
                update();
            } }, t('make-add-group')));
            box.className = 'panel panel-default';
            box.replaceChildren(head, list, add);
        }
        redraw();
    }

    function drawThen() {
        var box = document.getElementById('then');
        function choice(name, extra) {
            var more = el('div', { class: 'more' + (then[name] ? '' : ' hidden') }, extra || null);
            return el('li', { class: 'list-group-item' },
                el('div', { class: 'checkbox' }, el('label', {}, el('input', { type: 'checkbox', checked: Boolean(then[name]), onchange: function (event) {
                    then[name] = event.target.checked;
                    more.classList.toggle('hidden', !then[name]);
                    update();
                } }), el('strong', {}, ' ' + t('make-' + name)), el('br'), el('span', { class: 'text-muted' }, t('make-' + name + '-help')))),
                more
            );
        }
        var tags = el('input', { type: 'text', class: 'form-control', placeholder: t('make-tags'), 'aria-label': t('make-tags'), value: then.tags || '', oninput: function () {
            then.tags = tags.value;
            update();
        } });
        var by = el('div', { class: 'form-group' }, el('strong', {}, t('make-by')), ' ');
        ['user', 'ip', 'page', 'site'].forEach(function (name) {
            by.append(el('label', { class: 'checkbox-inline' }, el('input', { type: 'checkbox', checked: then.by.indexOf(name) !== -1, onchange: function (event) {
                then.by = then.by.filter(function (other) { return other !== name; });
                if (event.target.checked) {
                    then.by.push(name);
                }
                update();
            } }), ' ' + t('make-by-' + name)));
        });
        var limits = el('div', {},
            el('div', { class: 'form-group limits' }, el('label', {}, t('make-times') + ' ', number(then, 'times')), el('label', {}, t('make-seconds') + ' ', number(then, 'seconds'))),
            by
        );
        box.replaceChildren(
            el('li', { class: 'list-group-item' }, el('strong', {}, t('make-log')), el('br'), el('span', { class: 'text-muted' }, t('make-log-help'))),
            choice('tag', tags), choice('warn'), choice('disallow'), choice('block'), choice('throttle', limits)
        );
    }

    // what an opened filter works out before its checks
    function drawSetup() {
        var box = document.getElementById('setup');
        box.replaceChildren();
        if (form.setup) {
            var field = el('textarea', { class: 'form-control rules', id: 'setup-rules', dir: 'ltr', spellcheck: 'false', rows: String(Math.min(12, form.setup.split('\n').length + 1)), value: form.setup, oninput: function () {
                form.setup = field.value;
                update();
            } });
            box.append(el('div', { class: 'form-group' }, el('label', { for: 'setup-rules' }, t('make-setup')), field));
        }
    }

    function start() {
        drawSetup();
        drawGroup(form, document.getElementById('form'), null, null);
        drawThen();
        update();
    }

    var templates = document.getElementById('template');
    if (templates) {
        var groups = {};
        Object.keys(rf.data.templates).forEach(function (name) {
            var group = rf.data.templates[name].group;
            if (!groups[group]) {
                groups[group] = el('optgroup', { label: t('examples-' + group) });
                templates.append(groups[group]);
            }
            groups[group].append(el('option', { value: name }, t('template-' + name)));
        });
        var pick = function () {
            var picked = rf.data.templates[templates.value];
            form = picked ? JSON.parse(JSON.stringify({ match: picked.match, items: picked.items })) : { match: 'all', items: [] };
            then = Object.assign({ by: ['user'], times: 3, seconds: 60 }, picked && picked.then ? JSON.parse(JSON.stringify(picked.then)) : {});
            document.getElementById('name').value = picked ? t('template-' + templates.value) : '';
            start();
        };
        templates.addEventListener('change', pick);
        var wanted = new URLSearchParams(location.search).get('template');
        if (rf.data.templates[wanted]) {
            templates.value = wanted;
            pick();
        }
    }
    document.getElementById('name').addEventListener('input', update);
    document.getElementById('global').addEventListener('change', update);
    start();
}());

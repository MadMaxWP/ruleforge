(function () {
    'use strict';

    document.addEventListener('click', function (event) {
        var button = event.target.closest('button, a');
        if (!button) {
            return;
        }
        if (button.classList.contains('theme-button')) {
            window.switchTheme();
        } else if (button.classList.contains('copy')) {
            copy(button);
        } else if (button.classList.contains('goto')) {
            event.preventDefault();
            goToLine(document.getElementById('rules'), Number(button.dataset.line));
        } else if (button.classList.contains('unfold')) {
            button.parentNode.nextElementSibling.classList.add('show-far');
            button.parentNode.remove();
        } else if (button.dataset.show) {
            document.querySelectorAll('[data-show]').forEach(function (other) {
                other.classList.toggle('active', other === button);
            });
            document.querySelectorAll('.scan').forEach(function (list) {
                list.classList.toggle('show-all', button.dataset.show === 'all');
            });
        }
    });

    function copy(button) {
        var source = document.getElementById(button.dataset.copy);
        var text = 'value' in source ? source.value : source.textContent;
        var label = button.textContent;
        function done() {
            button.textContent = '✓';
            setTimeout(function () {
                button.textContent = label;
            }, 1200);
        }
        if (navigator.clipboard) {
            navigator.clipboard.writeText(text).then(done);
        } else if (source.select) {
            source.select();
            document.execCommand('copy');
            done();
        }
    }

    function goToLine(area, line) {
        var lines = area.value.split('\n');
        var start = lines.slice(0, line - 1).join('\n').length + (line > 1 ? 1 : 0);
        area.focus();
        area.setSelectionRange(start, start + lines[line - 1].length);
        area.scrollTop = Math.max(0, (line - 3) * 20);
        area.scrollIntoView({ block: 'center' });
    }

    // another wiki or filter number replaces what was in the box
    document.querySelectorAll('.clears').forEach(function (input) {
        input.addEventListener('change', function () {
            if (!input.dataset.with || document.getElementById(input.dataset.with).value) {
                document.getElementById(input.dataset.clears).value = '';
            }
        });
    });

    // another language keeps what is on the page
    document.querySelectorAll('.navbar-tools a[lang]').forEach(function (link) {
        link.addEventListener('click', function (event) {
            var boxes = document.querySelectorAll('form[method="post"] [name^="rules"]');
            var filled = Array.prototype.filter.call(boxes, function (box) {
                return box.value;
            })[0];
            if (!filled) {
                return;
            }
            event.preventDefault();
            var form = filled.form;
            if (form.elements.run && !document.getElementById('result').children.length) {
                form.elements.run.disabled = true;
            }
            form.action = location.pathname + '?uselang=' + link.lang;
            form.submit();
        });
    });

    // tab makes a tab in the rules, escape and then tab leaves the box
    document.querySelectorAll('textarea.rules').forEach(function (area) {
        var leave = false;
        area.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                leave = true;
            } else if (event.key === 'Tab' && !event.shiftKey && !leave && !area.readOnly) {
                event.preventDefault();
                area.setRangeText('\t', area.selectionStart, area.selectionEnd, 'end');
            } else if (event.key !== 'Shift') {
                leave = false;
            }
        });
    });

    var search = document.getElementById('search');
    if (search) {
        search.addEventListener('input', function () {
            var words = search.value.toLowerCase().trim();
            var found = 0;
            document.querySelectorAll('.searchable').forEach(function (list) {
                var here = 0;
                Array.prototype.forEach.call(list.children, function (item) {
                    var show = item.textContent.toLowerCase().indexOf(words) !== -1;
                    item.classList.toggle('hidden', !show);
                    here += show ? 1 : 0;
                });
                list.previousElementSibling.classList.toggle('hidden', !here);
                found += here;
            });
            document.getElementById('nothing').classList.toggle('hidden', found > 0);
        });
    }

    // these forms wait for a wiki, so show that something happens
    document.querySelectorAll('form.busy, form.loader, #test').forEach(function (form) {
        form.addEventListener('submit', function () {
            form.classList.add('waiting');
        });
    });
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('.waiting').forEach(function (form) {
            form.classList.remove('waiting');
        });
    });
}());

(function () {
    'use strict';

    var box = document.getElementById('pattern');
    new window.ruleforge.RegexMaker(box, { pattern: box.dataset.pattern, full: true });
}());

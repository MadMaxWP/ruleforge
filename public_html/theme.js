// runs before the page is drawn, so it doesn't flash white
(function () {
    var root = document.documentElement;
    var dark = window.matchMedia('(prefers-color-scheme: dark)');
    var saved = null;
    try {
        saved = localStorage.getItem('theme');
    } catch (e) {
        // storage can be switched off
    }
    function show(theme) {
        root.setAttribute('data-theme', theme);
    }
    show(saved || (dark.matches ? 'dark' : 'light'));
    dark.addEventListener('change', function (event) {
        if (!saved) {
            show(event.matches ? 'dark' : 'light');
        }
    });
    window.switchTheme = function () {
        saved = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
        show(saved);
        try {
            localStorage.setItem('theme', saved);
        } catch (e) {
            // fine, it just won't be remembered
        }
    };
}());

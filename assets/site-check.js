/* Site Check page: the Copy button under "Ask Claude to fix". */
document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-smcpc-copy]');
    if (!button) {
        return;
    }
    var text = button.parentNode.querySelector('textarea');
    text.select();
    var done = function () {
        button.textContent = 'Copied';
        setTimeout(function () { button.textContent = 'Copy'; }, 2000);
    };
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text.value).then(done);
    } else if (document.execCommand('copy')) {
        done();
    }
});

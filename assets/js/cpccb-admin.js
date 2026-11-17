// Name greeting help box: copy an example to the clipboard.
document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('.cpccb-greet-copy') : null;
    if (!btn) return;
    var text = btn.getAttribute('data-copy') || '';
    var done = function () {
        var original = btn.textContent;
        btn.textContent = 'Copied!';
        btn.disabled = true;
        setTimeout(function () { btn.textContent = original; btn.disabled = false; }, 1500);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done, function () {});
    } else {
        var field = btn.parentNode && btn.parentNode.querySelector('input');
        if (field) { field.select(); try { document.execCommand('copy'); done(); } catch (err) {} }
    }
});

document.addEventListener('DOMContentLoaded', function () {

    const wrapper = document.getElementById('cpccb-products-wrapper');

    if (!wrapper) return;

    wrapper.addEventListener('click', function (e) {
        // Copy link
        if (e.target.classList.contains('cpccb-copy-btn')) {
            const url = e.target.dataset.url;

            navigator.clipboard.writeText(url).then(() => {
                const original = e.target.innerText;
                e.target.innerText = 'Copied!';
                e.target.disabled = true;

                setTimeout(() => {
                    e.target.innerText = original;
                    e.target.disabled = false;
                }, 1500);
            });
        }

    });

});
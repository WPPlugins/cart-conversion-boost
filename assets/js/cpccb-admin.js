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
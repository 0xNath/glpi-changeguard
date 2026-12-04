/* ChangeGuard — Strict-CSP UI helper (no inline scripts or eval) */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var buttons = document.querySelectorAll('[data-cg-copy-target]');
        buttons.forEach(function (btn) {
            btn.addEventListener('click', function () {
                var targetId = btn.getAttribute('data-cg-copy-target');
                if (!targetId) {
                    return;
                }
                var source = document.getElementById(targetId);
                if (!source) {
                    return;
                }
                var text = source.value || source.textContent || '';
                if (!navigator.clipboard || !navigator.clipboard.writeText) {
                    return;
                }
                navigator.clipboard.writeText(text).then(function () {
                    btn.classList.add('cg-copied-feedback');
                    var original = btn.innerHTML;
                    btn.textContent = 'Copied';
                    window.setTimeout(function () {
                        btn.innerHTML = original;
                        btn.classList.remove('cg-copied-feedback');
                    }, 1500);
                }).catch(function () {
                    // Fail-open: clipboard denied by browser policy.
                });
            });
        });
    });
})();

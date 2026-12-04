/* ChangeGuard — Strict-CSP UI helper (no inline scripts or eval) */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var copyButtons = document.querySelectorAll('[data-cg-copy-target]');
        copyButtons.forEach(function (btn) {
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
                    var originalNodes = Array.prototype.slice.call(btn.childNodes);
                    btn.textContent = 'Copied';
                    window.setTimeout(function () {
                        while (btn.firstChild) {
                            btn.removeChild(btn.firstChild);
                        }
                        originalNodes.forEach(function (node) {
                            btn.appendChild(node);
                        });
                        btn.classList.remove('cg-copied-feedback');
                    }, 1500);
                }).catch(function () {
                    // Fail-open: clipboard denied by browser policy.
                });
            });
        });

        var downloadLinks = document.querySelectorAll('[data-cg-download]');
        downloadLinks.forEach(function (link) {
            link.addEventListener('click', function () {
                link.classList.add('cg-copied-feedback');
                window.setTimeout(function () {
                    link.classList.remove('cg-copied-feedback');
                }, 1200);
            });
        });
    });
})();

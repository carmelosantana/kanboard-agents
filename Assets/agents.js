// Agents: a harness icon that fails to load (dead favicon, an .ico the browser can't draw) swaps to its monogram.
// Capture phase, because an <img> error does not bubble; inline onerror would be blocked by Kanboard's CSP.
document.addEventListener('error', function (e) {
    var img = e.target;
    if (img && img.classList && img.classList.contains('agents-kind-icon') && img.dataset.fallback && !img.dataset.fellBack) {
        img.dataset.fellBack = '1';
        img.src = img.dataset.fallback;
    }
}, true);

// Agents: the "All my projects" switch and its role save as soon as they change (no Save button with JS on).
document.addEventListener('change', function (e) {
    var form = e.target && e.target.form;
    if (form && form.classList.contains('js-agents-access')) {
        form.classList.add('agents-access-saving');
        form.submit();
    }
});

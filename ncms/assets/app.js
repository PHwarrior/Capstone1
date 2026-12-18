// Tiny helpers (kept external so the Content-Security-Policy can forbid inline scripts).
document.addEventListener('submit', function (e) {
  var msg = e.target.getAttribute('data-confirm');
  if (msg && !window.confirm(msg)) {
    e.preventDefault();
  }
});

// Disable the submit button after the first click to stop double-submits.
document.addEventListener('submit', function (e) {
  if (e.defaultPrevented) return;
  var btn = e.target.querySelector('button[type=submit][data-once]');
  if (btn) {
    setTimeout(function () { btn.disabled = true; }, 0);
  }
});

// Print buttons (inline onclick is blocked by the Content-Security-Policy).
document.addEventListener('click', function (e) {
  if (e.target && e.target.matches('[data-print]')) {
    window.print();
  }
});

// Show/hide helper: show/hide the sanction fields when "no sanction required" is ticked.
document.addEventListener('change', function (e) {
  if (e.target && e.target.matches('input[data-toggle-sanction]')) {
    var box = e.target.closest('form').querySelector('[data-sanction-fields]');
    if (box) box.style.display = e.target.checked ? 'none' : '';
  }
});

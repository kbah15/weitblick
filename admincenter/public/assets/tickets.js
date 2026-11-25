// Tickets: Farbpunkt je System (ohne Inline-Styles wegen CSP)
document.querySelectorAll('[data-dot]').forEach(function (el) {
  var c = el.getAttribute('data-dot');
  if (/^#[0-9a-f]{6}$/i.test(c)) {
    el.style.backgroundColor = c;
  }
});
// Schlüssel kopieren
document.querySelectorAll('[data-copy]').forEach(function (btn) {
  btn.addEventListener('click', function () {
    var el = document.getElementById(btn.getAttribute('data-copy'));
    if (!el || !navigator.clipboard) return;
    navigator.clipboard.writeText(el.textContent.trim()).then(function () {
      btn.textContent = 'Kopiert';
    });
  });
});

// Kalender: Farben der verbundenen Kalender (ohne Inline-Styles wegen CSP) und Formular „Ganztägig“
document.querySelectorAll('[data-color]').forEach(function (el) {
  var c = el.getAttribute('data-color');
  if (/^#[0-9a-f]{6}$/i.test(c)) {
    el.style.borderLeftColor = c;
    el.style.backgroundColor = c + '22';
  }
});
(function () {
  var box = document.getElementById('all_day');
  if (!box) return;
  function update() {
    document.querySelectorAll('.time-only').forEach(function (el) { el.hidden = box.checked; });
    document.querySelectorAll('.day-only').forEach(function (el) { el.hidden = !box.checked; });
  }
  box.addEventListener('change', update);
  update();
})();

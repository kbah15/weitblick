// Rückfrage vor Aktionen, die sich nicht rückgängig machen lassen (data-confirm am Formular)
document.addEventListener('submit', function (ev) {
  var msg = ev.target.getAttribute('data-confirm');
  if (msg && !window.confirm(msg)) {
    ev.preventDefault();
  }
});

// 1.6.0: Im neuen Lizenzpaket nur die Module des gewählten Produkts zeigen
(function () {
  var sel = document.querySelector('select[name=product_id]');
  var sets = document.querySelectorAll('[data-modules-for]');
  if (!sel || !sets.length) return;
  var sync = function () {
    sets.forEach(function (f) { f.hidden = f.getAttribute('data-modules-for') !== sel.value; });
  };
  sel.addEventListener('change', sync);
  sync();
})();

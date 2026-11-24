// Rückfrage vor Aktionen, die sich nicht rückgängig machen lassen (data-confirm am Formular)
document.addEventListener('submit', function (ev) {
  var msg = ev.target.getAttribute('data-confirm');
  if (msg && !window.confirm(msg)) {
    ev.preventDefault();
  }
});

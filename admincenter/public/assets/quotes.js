// Angebot bearbeiten: Zeilen hinzufügen/entfernen, Produkt übernehmen, Summen live rechnen
(function () {
  var form = document.getElementById('quote-form');
  if (!form) return;
  var box = document.getElementById('items');
  var small = form.getAttribute('data-small') === '1';
  var next = box.querySelectorAll('.item-row').length;

  function num(v) {
    v = String(v || '').replace(/[\s€]/g, '');
    if (v.indexOf(',') >= 0) v = v.replace(/\./g, '').replace(',', '.');
    var n = parseFloat(v);
    return isNaN(n) ? 0 : n;
  }
  function money(n) {
    return '€ ' + n.toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  }
  function update() {
    var net = 0, tax = 0;
    box.querySelectorAll('.item-row').forEach(function (row) {
      var line = Math.round(num(row.querySelector('.qty').value) * num(row.querySelector('.price').value) * (1 - Math.min(100, num(row.querySelector('.disc').value)) / 100) * 100) / 100;
      row.querySelector('.line').textContent = line ? money(line) : '–';
      net += line;
      tax += small ? 0 : line * num(row.querySelector('.tax').value) / 100;
    });
    tax = Math.round(tax * 100) / 100;
    document.getElementById('t-net').textContent = money(net);
    document.getElementById('t-tax').textContent = money(tax);
    document.getElementById('t-gross').textContent = money(net + tax);
  }
  var optEl = document.getElementById('price-options');
  var options = optEl ? JSON.parse(optEl.textContent || '[]') : [];
  function fmt(n) {
    return n.toFixed(2).replace('.', ',');
  }
  // Staffelpreis: höchste Staffel, die bei der Menge erreicht ist
  function tierPrice(tiers, qty) {
    var best = null;
    tiers.forEach(function (t) { if (qty >= t[0] && (!best || t[0] >= best[0])) best = t; });
    return best ? best[1] : null;
  }
  function applyTier(row) {
    if (!row.tiers || row.getAttribute('data-manual') === '1') return;
    var p = tierPrice(row.tiers, num(row.querySelector('.qty').value) || 1);
    if (p !== null) row.querySelector('.price').value = fmt(p);
  }
  function addRow() {
    var rows = box.querySelectorAll('.item-row');
    var clone = rows[rows.length - 1].cloneNode(true);
    clone.removeAttribute('data-manual');
    clone.removeAttribute('data-opt');
    clone.tiers = null;
    clone.querySelectorAll('[name]').forEach(function (el) {
      el.name = el.name.replace(/items\[\d+\]/, 'items[' + next + ']');
      if (el.classList.contains('qty')) el.value = '1';
      else if (el.getAttribute('list') === 'units') el.value = 'Stk.';
      else if (!el.classList.contains('tax')) el.value = '';
    });
    next++;
    box.appendChild(clone);
    return clone;
  }
  function emptyRow() {
    var found = null;
    box.querySelectorAll('.item-row').forEach(function (row) {
      if (!found && !row.querySelector('textarea').value.trim() && !row.querySelector('.price').value.trim()) found = row;
    });
    return found || addRow();
  }
  box.querySelectorAll('.item-row[data-opt]').forEach(function (row) {
    var o = options[parseInt(row.getAttribute('data-opt'), 10)];
    if (!o) return;
    row.tiers = o.tiers;
    var p = tierPrice(o.tiers, num(row.querySelector('.qty').value) || 1);
    // nur automatisch weiterrechnen, wenn der Preis noch dem Listenpreis entspricht
    if (p === null || Math.abs(p - num(row.querySelector('.price').value)) > 0.001) row.setAttribute('data-manual', '1');
  });
  box.addEventListener('input', function (ev) {
    var row = ev.target.closest('.item-row');
    if (row && ev.target.classList.contains('price')) row.setAttribute('data-manual', '1');
    if (row && ev.target.classList.contains('qty')) applyTier(row);
    update();
  });
  box.addEventListener('change', function (ev) {
    if (ev.target.classList.contains('product-pick')) {
      var o = options[parseInt(ev.target.value, 10)];
      var row = ev.target.closest('.item-row');
      if (o) {
        row.querySelector('.pid').value = o.product_id;
        var ta = row.querySelector('textarea');
        if (!ta.value.trim()) ta.value = o.name;
        row.querySelector('[list=units]').value = o.unit;
        if (o.tiers.length) {
          row.tiers = o.tiers;
          row.removeAttribute('data-manual');
          applyTier(row);
        }
        if (o.setup_fee > 0) {
          var fee = emptyRow();
          fee.querySelector('textarea').value = 'Einrichtung ' + o.product;
          fee.querySelector('.qty').value = '1';
          fee.querySelector('[list=units]').value = 'Pauschale';
          fee.querySelector('.price').value = fmt(o.setup_fee);
        }
      }
      ev.target.value = '';
    }
    update();
  });
  box.addEventListener('click', function (ev) {
    if (ev.target.classList.contains('remove')) {
      var rows = box.querySelectorAll('.item-row');
      var row = ev.target.closest('.item-row');
      if (rows.length > 1) {
        row.remove();
      } else {
        row.querySelectorAll('input:not(.tax), textarea').forEach(function (el) { el.value = el.classList.contains('qty') ? '1' : ''; });
      }
      update();
    }
  });
  document.getElementById('add-row').addEventListener('click', function () {
    addRow().querySelector('textarea').focus();
    update();
  });
  update();
})();

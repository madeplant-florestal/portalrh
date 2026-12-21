/*
 * Banco de Talentos (RH) — "Gestão do processo seletivo" e botão de copiar CPF. Só conveniência de tela: toda regra
 * (elegibilidade, vaga aberta, metadados da etapa, uma candidatura por CPF e vaga) é validada no servidor.
 */
(function () {
  'use strict';
  function semAcento(v) { return String(v || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim(); }

  // pesquisa dentro de um <select>: esconde as opções que não combinam (a selecionada e a primeira ficam)
  document.querySelectorAll('[data-bt-filtro-select]').forEach(function (inp) {
    var sel = document.querySelector(inp.getAttribute('data-bt-filtro-select'));
    if (!sel) return;
    inp.addEventListener('input', function () {
      var t = semAcento(inp.value);
      Array.prototype.forEach.call(sel.options, function (o, i) {
        var ok = i === 0 || o.selected || t === '' || semAcento(o.textContent).indexOf(t) !== -1;
        o.hidden = !ok; o.disabled = !ok && !o.selected;
      });
      var visiveis = Array.prototype.filter.call(sel.options, function (o, i) { return i > 0 && !o.hidden; });
      if (t !== '' && visiveis.length === 1 && !visiveis[0].selected) { visiveis[0].selected = true; sel.dispatchEvent(new Event('change', { bubbles: true })); }
    });
  });

  // campos da etapa escolhida
  var etapa = document.querySelector('[data-bt-etapa]');
  function mostrarCampos() {
    var slug = etapa && etapa.selectedOptions[0] ? (etapa.selectedOptions[0].getAttribute('data-slug') || '') : '';
    document.querySelectorAll('[data-bt-etapa-campos] [data-etapa-grupo]').forEach(function (g) {
      var ativo = g.getAttribute('data-etapa-grupo') === (slug === 'entrevista-rh' || slug === 'entrevista-gestor' ? 'entrevista' : slug);
      g.classList.toggle('hidden', !ativo);
      g.querySelectorAll('input,textarea').forEach(function (i) { i.disabled = !ativo; }); // campo de grupo oculto não é enviado
    });
  }
  if (etapa) { etapa.addEventListener('change', mostrarCampos); mostrarCampos(); }

  document.querySelectorAll('[data-bt-usar-vaga]').forEach(function (b) {
    b.addEventListener('click', function () {
      var v = document.querySelector('#bt-vaga'); if (!v) return;
      v.value = b.getAttribute('data-bt-usar-vaga'); v.dispatchEvent(new Event('change', { bubbles: true }));
      if (etapa) etapa.focus();
    });
  });

  // máscara DD/MM/AAAA
  document.querySelectorAll('[data-bt-processo] [data-mask-date], [data-talento-modal] [data-mask-date]').forEach(function (i) {
    i.addEventListener('input', function () {
      var d = i.value.replace(/\D/g, '').slice(0, 8);
      i.value = d.length > 4 ? d.slice(0, 2) + '/' + d.slice(2, 4) + '/' + d.slice(4) : d.length > 2 ? d.slice(0, 2) + '/' + d.slice(2) : d;
    });
  });

  // copiar texto visível (CPF completo só existe no HTML de Admin/RH)
  document.querySelectorAll('[data-copiar-texto]').forEach(function (b) {
    b.addEventListener('click', function () {
      var alvo = document.querySelector(b.getAttribute('data-copiar-texto'));
      if (!alvo) return;
      var txt = alvo.textContent.trim();
      var ok = function () { var o = b.textContent; b.textContent = 'Copiado'; setTimeout(function () { b.textContent = o; }, 1500); };
      if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(txt).then(ok, function () {}); return; }
      var ta = document.createElement('textarea'); ta.value = txt; document.body.appendChild(ta); ta.select();
      try { document.execCommand('copy'); ok(); } catch (e) { /* sem clipboard: o texto continua selecionável */ }
      document.body.removeChild(ta);
    });
  });
})();

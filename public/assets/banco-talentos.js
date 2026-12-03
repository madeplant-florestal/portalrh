/*
 * Banco de Talentos (público) — só CONVENIÊNCIA de interface: máscara de CPF/telefone, pesquisa e contador de funções/cargos.
 * Toda validação de verdade é do servidor (BancoTalentosService::validar). Sem rede, sem armazenamento, sem dados enviados daqui.
 */
(function () {
  'use strict';
  var MAX_CARGOS = 10;

  function digitos(v) { return String(v || '').replace(/\D/g, ''); }

  document.querySelectorAll('[data-bt-cpf]').forEach(function (el) {
    el.addEventListener('input', function () {
      var d = digitos(el.value).slice(0, 11);
      var out = d;
      if (d.length > 9) out = d.slice(0, 3) + '.' + d.slice(3, 6) + '.' + d.slice(6, 9) + '-' + d.slice(9);
      else if (d.length > 6) out = d.slice(0, 3) + '.' + d.slice(3, 6) + '.' + d.slice(6);
      else if (d.length > 3) out = d.slice(0, 3) + '.' + d.slice(3);
      el.value = out;
    });
  });

  document.querySelectorAll('[data-bt-telefone]').forEach(function (el) {
    el.addEventListener('input', function () {
      var d = digitos(el.value).slice(0, 11);
      var out = d;
      if (d.length > 7) out = '(' + d.slice(0, 2) + ') ' + d.slice(2, 7) + '-' + d.slice(7);
      else if (d.length > 2) out = '(' + d.slice(0, 2) + ') ' + d.slice(2);
      el.value = out;
    });
  });

  function semAcento(v) { return String(v || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim(); }

  // Funções: sem pesquisa aparecem as primeiras; escolhidas viram etiquetas removíveis. Sem JavaScript a lista completa funciona.
  document.querySelectorAll('[data-bt-funcoes]').forEach(function (grupo) {
    var INICIAIS = 12;
    var filtro = grupo.querySelector('[data-bt-funcao-filtro]');
    var itens = Array.prototype.slice.call(grupo.querySelectorAll('[data-bt-funcao-item]'));
    var vazio = grupo.querySelector('[data-bt-funcao-vazio]');
    var contagem = grupo.querySelector('[data-bt-funcao-contagem]');
    var escolhidas = grupo.querySelector('[data-bt-funcao-escolhidas]');
    var todas = grupo.querySelector('[data-bt-funcao-todas]');
    var expandida = false;

    function caixa(item) { return item.querySelector('input'); }

    function listar() {
      var termo = semAcento(filtro.value);
      var visiveis = 0;
      itens.forEach(function (item, i) {
        var mostrar = termo !== '' ? semAcento(item.getAttribute('data-bt-funcao-item')).indexOf(termo) !== -1 : (expandida || i < INICIAIS);
        item.style.display = mostrar ? '' : 'none';
        if (mostrar) visiveis++;
      });
      vazio.classList.toggle('hidden', visiveis > 0);
      todas.classList.toggle('hidden', expandida || termo !== '' || itens.length <= INICIAIS);
    }

    function atualizar() {
      var marcadas = itens.filter(function (item) { return caixa(item).checked; });
      contagem.textContent = marcadas.length + ' de ' + MAX_CARGOS + ' selecionadas';
      itens.forEach(function (item) { caixa(item).disabled = !caixa(item).checked && marcadas.length >= MAX_CARGOS; });
      escolhidas.textContent = '';
      escolhidas.classList.toggle('hidden', marcadas.length === 0);
      escolhidas.classList.toggle('flex', marcadas.length > 0);
      marcadas.forEach(function (item) {
        var nome = item.getAttribute('data-bt-funcao-item');
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'rounded-full bg-primary-50 px-3 py-1.5 text-xs font-semibold text-primary-800 ring-1 ring-primary-200';
        b.textContent = nome + ' ×';
        b.setAttribute('aria-label', 'Remover ' + nome);
        b.addEventListener('click', function () { caixa(item).checked = false; atualizar(); });
        escolhidas.appendChild(b);
      });
    }

    filtro.classList.remove('hidden');
    filtro.addEventListener('input', listar);
    filtro.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') ev.preventDefault(); });
    todas.addEventListener('click', function () { expandida = true; listar(); });
    itens.forEach(function (item) { caixa(item).addEventListener('change', atualizar); });
    listar();
    atualizar();
  });

  document.querySelectorAll('[data-bt-cargos]').forEach(function (grupo) {
    var filtro = grupo.querySelector('[data-bt-cargo-filtro]');
    var itens = grupo.querySelectorAll('[data-bt-cargo-item]');
    var caixas = grupo.querySelectorAll('input[type="checkbox"]');
    var contagem = grupo.querySelector('[data-bt-cargo-contagem]');

    function atualizar() {
      var marcados = Array.prototype.filter.call(caixas, function (c) { return c.checked; }).length;
      if (contagem) contagem.textContent = marcados + ' de ' + MAX_CARGOS + ' selecionados';
      Array.prototype.forEach.call(caixas, function (c) { c.disabled = !c.checked && marcados >= MAX_CARGOS; });
    }
    if (filtro) {
      filtro.classList.remove('hidden'); // sem JavaScript a lista completa continua utilizável
      filtro.addEventListener('input', function () {
        var termo = filtro.value.trim().toLowerCase();
        Array.prototype.forEach.call(itens, function (li) {
          li.style.display = termo !== '' && li.getAttribute('data-bt-cargo-item').indexOf(termo) === -1 ? 'none' : '';
        });
      });
    }
    Array.prototype.forEach.call(caixas, function (c) { c.addEventListener('change', atualizar); });
    atualizar();
  });
})();

/*
 * Banco de Talentos (público) — só CONVENIÊNCIA de interface: máscara de CPF/telefone, filtro e contador da lista de cargos.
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

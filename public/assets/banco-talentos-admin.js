/*
 * Banco de Talentos (RH) — pesquisa e seleção em massa nas listas de funções/cargos. Só conveniência: nada é enviado daqui, e as ações
 * continuam validadas (e, quando necessário, confirmadas) no servidor.
 * "Selecionar/Desmarcar visíveis" agem apenas sobre o que o filtro mostra; "Limpar seleção" desmarca tudo.
 */
(function () {
  'use strict';
  function semAcento(v) { return String(v || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim(); }

  document.querySelectorAll('[data-selecao]').forEach(function (grupo) {
    var filtro = grupo.querySelector('[data-selecao-filtro]');
    var itens = Array.prototype.slice.call(grupo.querySelectorAll('[data-selecao-item]'));
    var contagem = grupo.querySelector('[data-selecao-contagem]');
    var vazio = grupo.querySelector('[data-selecao-vazio]');

    function caixa(item) { return item.querySelector('input[type="checkbox"]'); }
    function visivel(item) { return item.style.display !== 'none'; }

    function contar() {
      if (!contagem) return;
      var marcados = itens.filter(function (i) { return caixa(i) && caixa(i).checked; });
      var fora = marcados.filter(function (i) { return !visivel(i); }).length;
      contagem.textContent = marcados.length + ' selecionado(s)' + (fora ? ' — ' + fora + ' fora do filtro' : '');
    }

    function filtrar() {
      var termo = filtro ? semAcento(filtro.value) : '';
      var n = 0;
      itens.forEach(function (i) {
        var mostrar = termo === '' || semAcento(i.getAttribute('data-selecao-item')).indexOf(termo) !== -1;
        i.style.display = mostrar ? '' : 'none';
        if (mostrar) n++;
      });
      if (vazio) vazio.classList.toggle('hidden', n > 0);
      contar();
    }

    function marcar(valor, somenteVisiveis) {
      itens.forEach(function (i) {
        if (caixa(i) && (!somenteVisiveis || visivel(i))) caixa(i).checked = valor;
      });
      contar();
    }

    if (filtro) {
      filtro.addEventListener('input', filtrar);
      filtro.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') ev.preventDefault(); });
    }
    [['[data-selecao-todos]', true, true], ['[data-selecao-nenhum]', false, true], ['[data-selecao-limpar]', false, false]].forEach(function (a) {
      var botao = grupo.querySelector(a[0]);
      if (botao) botao.addEventListener('click', function () { marcar(a[1], a[2]); });
    });
    grupo.addEventListener('change', contar);
    Array.prototype.forEach.call(grupo.querySelectorAll('[data-selecao-controles]'), function (el) { el.classList.remove('hidden'); });
    filtrar();
  });
})();

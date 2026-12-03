/*
 * Banco de Talentos (público) — só CONVENIÊNCIA de interface: máscara de CPF/telefone e busca com seleção múltipla de funções/cargos.
 * Toda validação de verdade é do servidor (BancoTalentosService::validar). Sem rede, sem armazenamento: a busca usa as opções já
 * presentes na página (as caixas de seleção, que continuam sendo os campos enviados e funcionam sem JavaScript).
 */
(function () {
  'use strict';
  var MAXIMO = 10;
  var MINIMO_LETRAS = 3;
  var MAX_RESULTADOS = 8;

  function digitos(v) { return String(v || '').replace(/\D/g, ''); }
  function semAcento(v) { return String(v || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/\s+/g, ' ').trim(); }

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

  document.querySelectorAll('[data-bt-busca]').forEach(function (grupo) {
    var campo = grupo.querySelector('[data-bt-busca-campo]');
    var lista = grupo.querySelector('[role="listbox"]');
    var aviso = grupo.querySelector('[data-bt-busca-aviso]');
    var contagem = grupo.querySelector('[data-bt-contagem]');
    var escolhidas = grupo.querySelector('[data-bt-escolhidas]');
    var opcoes = Array.prototype.map.call(grupo.querySelectorAll('[data-bt-opcao]'), function (item) {
      var nome = item.getAttribute('data-bt-opcao');
      return { nome: nome, chave: semAcento(nome), caixa: item.querySelector('input') };
    });
    var resultados = [];
    var ativo = -1;

    function marcadas() { return opcoes.filter(function (o) { return o.caixa.checked; }); }

    function fechar() {
      lista.textContent = '';
      lista.style.display = 'none';
      resultados = [];
      ativo = -1;
      campo.setAttribute('aria-expanded', 'false');
      campo.removeAttribute('aria-activedescendant');
    }

    function destacar(indice) {
      ativo = indice;
      Array.prototype.forEach.call(lista.children, function (li, i) {
        li.setAttribute('aria-selected', i === ativo ? 'true' : 'false');
        li.classList.toggle('bg-primary-50', i === ativo);
        if (i === ativo) {
          campo.setAttribute('aria-activedescendant', li.id);
          li.scrollIntoView({ block: 'nearest' });
        }
      });
    }

    function buscar() {
      var termo = semAcento(campo.value);
      fechar();
      if (marcadas().length >= MAXIMO) {
        aviso.textContent = 'Você já escolheu ' + MAXIMO + '. Remova uma etiqueta para trocar.';
        return;
      }
      if (termo.length < MINIMO_LETRAS) {
        aviso.textContent = termo === '' ? '' : 'Digite ao menos ' + MINIMO_LETRAS + ' letras.';
        return;
      }
      // Já escolhidas não voltam; nomes iguais aparecem uma vez só.
      var vistos = {};
      marcadas().forEach(function (o) { vistos[o.chave] = true; });
      var achados = opcoes.filter(function (o) {
        if (vistos[o.chave] || o.chave.indexOf(termo) === -1) return false;
        vistos[o.chave] = true;
        return true;
      });
      achados.sort(function (a, b) { return (b.chave.indexOf(termo) === 0) - (a.chave.indexOf(termo) === 0); });
      resultados = achados.slice(0, MAX_RESULTADOS);
      if (resultados.length === 0) {
        aviso.textContent = 'Nenhum resultado encontrado. Tente outra palavra.';
        return;
      }
      resultados.forEach(function (o, i) {
        var li = document.createElement('li');
        li.id = lista.id + '-' + i;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', 'false');
        li.className = 'cursor-pointer px-3 py-3 text-[14px] text-text-primary hover:bg-primary-50';
        li.textContent = o.nome;
        li.addEventListener('mousedown', function (ev) { ev.preventDefault(); }); // não tira o foco do campo antes do clique
        li.addEventListener('click', function () { escolher(o); });
        lista.appendChild(li);
      });
      lista.style.display = '';
      campo.setAttribute('aria-expanded', 'true');
      aviso.textContent = achados.length > resultados.length
        ? 'Mostrando ' + resultados.length + ' de ' + achados.length + '. Continue digitando para refinar.'
        : resultados.length + (resultados.length === 1 ? ' resultado.' : ' resultados.');
    }

    function atualizar() {
      var lidas = marcadas();
      contagem.textContent = lidas.length + ' de ' + MAXIMO + (lidas.length === 1 ? ' selecionada' : ' selecionadas');
      escolhidas.textContent = '';
      escolhidas.style.display = lidas.length ? '' : 'none';
      lidas.forEach(function (o) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'rounded-full bg-primary-50 px-3 py-2 text-xs font-semibold text-primary-800 ring-1 ring-primary-200';
        b.textContent = o.nome + ' ×';
        b.setAttribute('aria-label', 'Remover ' + o.nome);
        b.addEventListener('click', function () {
          o.caixa.checked = false;
          atualizar();
          campo.focus();
          buscar();
        });
        escolhidas.appendChild(b);
      });
    }

    function escolher(o) {
      if (marcadas().length >= MAXIMO) return;
      o.caixa.checked = true;
      campo.value = '';
      fechar();
      atualizar();
      aviso.textContent = o.nome + ' adicionada.';
      campo.focus();
    }

    campo.addEventListener('input', buscar);
    campo.addEventListener('blur', fechar);
    campo.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') {
        ev.preventDefault(); // Enter nunca envia o formulário a partir da busca
        if (resultados.length) escolher(resultados[ativo < 0 ? 0 : ativo]);
      } else if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
        ev.preventDefault();
        if (!resultados.length) { buscar(); return; }
        var passo = ev.key === 'ArrowDown' ? 1 : -1;
        destacar(ativo < 0 ? (passo > 0 ? 0 : resultados.length - 1) : (ativo + passo + resultados.length) % resultados.length);
      } else if (ev.key === 'Escape') {
        ev.preventDefault();
        fechar();
        aviso.textContent = '';
      }
    });

    grupo.querySelector('[data-bt-busca-lista]').style.display = 'none';
    grupo.querySelector('[data-bt-busca-caixa]').classList.remove('hidden');
    fechar();
    atualizar();
  });
})();

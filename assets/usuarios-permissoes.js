/*
 * Usuários — (1) permissões em três estados: mostra o efeito de cada escolha antes de salvar; (2) cadastro: campos exclusivos do
 * Gestor aparecem só com o perfil Gestor. Só apresentação: o servidor valida e decide tudo.
 */
(function () {
  'use strict';

  var raiz = document.querySelector('[data-excecoes="1"]');
  if (raiz) {
    var selects = Array.prototype.slice.call(raiz.querySelectorAll('select[data-padrao]'));
    var contEfetivas = raiz.querySelector('[data-excecoes-efetivas]');
    var contExcecoes = raiz.querySelector('[data-excecoes-excecoes]');
    var atualizar = function () {
      var efetivas = 0, excecoes = 0;
      selects.forEach(function (s) {
        var ok = s.value === 'permitir' || (s.value === 'herdar' && s.getAttribute('data-padrao') === '1');
        var selo = s.parentNode.querySelector('[data-efetiva]');
        selo.setAttribute('data-efetiva', ok ? '1' : '0');
        selo.textContent = ok ? 'Efetiva: sim' : 'Efetiva: não';
        selo.className = 'rounded px-2 py-0.5 text-[11px] font-semibold ' + (ok ? 'bg-success/10 text-success' : 'bg-surface-secondary text-text-muted');
        efetivas += ok ? 1 : 0;
        excecoes += s.value === 'herdar' ? 0 : 1;
      });
      contEfetivas.textContent = String(efetivas);
      contExcecoes.textContent = String(excecoes);
    };
    raiz.addEventListener('change', atualizar);
  }

  var perfil = document.querySelector('[data-perfil-cadastro="1"]');
  var blocos = Array.prototype.slice.call(document.querySelectorAll('[data-somente-perfil]'));
  if (perfil && blocos.length) {
    var mostrar = function () {
      blocos.forEach(function (b) { b.classList.toggle('hidden', b.getAttribute('data-somente-perfil') !== perfil.value); });
    };
    // A matriz pode desfazer a troca (confirmação recusada): reavalia depois dos outros ouvintes.
    perfil.addEventListener('change', function () { setTimeout(mostrar, 0); });
    mostrar();
  }
})();

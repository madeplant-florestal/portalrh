/**
 * VC-01 — ações das vagas confidenciais na tela de Vagas do RH: copiar o link exclusivo (com confirmação visual) e a confirmação
 * de troca de visibilidade no formulário. O link só trafega sob demanda (POST + CSRF, sem cache); nunca fica no HTML da listagem.
 */
(function () {
  'use strict';

  function mostrar(botao, texto, ok) {
    var alvo = botao.querySelector('[data-copiar-rotulo]') || botao;
    if (!botao.dataset.rotuloOriginal) botao.dataset.rotuloOriginal = alvo.textContent;
    alvo.textContent = texto;
    botao.classList.toggle('text-danger', !ok);
    window.setTimeout(function () {
      alvo.textContent = botao.dataset.rotuloOriginal;
      botao.classList.remove('text-danger');
    }, 4000);
  }

  function copiarTexto(texto) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(texto);
    }
    return new Promise(function (resolve, reject) {
      var ta = document.createElement('textarea');
      ta.value = texto;
      ta.setAttribute('readonly', '');
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
      document.body.removeChild(ta);
      ok ? resolve() : reject(new Error('copy'));
    });
  }

  document.addEventListener('click', function (ev) {
    var botao = ev.target.closest('[data-copiar-link]');
    if (!botao) return;
    ev.preventDefault();
    var corpo = new URLSearchParams();
    corpo.set('csrf', botao.getAttribute('data-csrf') || '');
    fetch(botao.getAttribute('data-copiar-link'), {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      referrerPolicy: 'no-referrer',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
      body: corpo.toString()
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d || !d.ok) { mostrar(botao, (d && d.erro) || 'Não foi possível copiar', false); return; }
      return copiarTexto(d.url).then(function () {
        mostrar(botao, 'Link copiado!', true);
      }, function () {
        window.prompt('Copie o link exclusivo (Ctrl+C):', d.url);
      });
    }).catch(function () { mostrar(botao, 'Não foi possível copiar', false); });
  });

  // Formulário da vaga: a confirmação de troca de visibilidade só aparece quando o valor muda.
  var sel = document.querySelector('[data-visibilidade-select]');
  var caixa = document.querySelector('[data-visibilidade-confirmar]');
  if (sel && caixa) {
    var original = sel.getAttribute('data-visibilidade-original') || sel.value;
    var aviso = document.querySelector('[data-visibilidade-aviso]');
    var atualizar = function () {
      var mudou = sel.value !== original;
      caixa.classList.toggle('hidden', !mudou);
      if (aviso) aviso.classList.toggle('hidden', sel.value !== 'confidencial');
      var texto = caixa.querySelector('[data-confirmar-texto]');
      if (texto) texto.textContent = sel.value === 'publica' ? texto.getAttribute('data-texto-publica') : texto.getAttribute('data-texto-confidencial');
      var origem = sel.value === 'confidencial' && original !== 'confidencial';
      document.querySelectorAll('[data-visibilidade-origem],[data-visibilidade-confirmar-origem]').forEach(function (el) { el.classList.toggle('hidden', !origem); });
    };
    sel.addEventListener('change', atualizar);
    atualizar();
  }
})();

/* Notas de versão: registra, UMA vez, que o usuário abriu as notas da versão instalada (marcador de novidades). O servidor valida a versão
   contra o manifesto instalado e o usuário vem da sessão; aqui só se envia o token CSRF e a versão que a própria página declarou. */
(function () {
  'use strict';
  var alvo = document.querySelector('[data-marcar-lida]');
  if (!alvo) { return; }
  var csrf = document.querySelector('meta[name="csrf-token"]');
  var corpo = new URLSearchParams();
  corpo.set('csrf', csrf ? csrf.getAttribute('content') : '');
  corpo.set('versao', alvo.getAttribute('data-marcar-lida') || '');
  fetch(alvo.getAttribute('data-url-marcar'), { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' }, body: corpo.toString() })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (j) {
      if (!j || !j.ok) { return; }
      document.querySelectorAll('[data-rodape-novidade]').forEach(function (el) { var n = el.nextElementSibling; el.remove(); if (n && n.classList.contains('sr-only')) { n.remove(); } });
    })
    .catch(function () { /* silencioso: o marcador simplesmente continua até a próxima abertura */ });
})();

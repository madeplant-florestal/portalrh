/* Rodapé fixo do Portal: publica a altura real em --rodape-app-h (o conteúdo reserva esse espaço) e, para Admin, renova o estado da
   atualização em segundo plano (nunca bloqueia a página; o servidor protege com cache + limite de frequência). Sem polling. */
(function () {
  'use strict';
  var rodape = document.querySelector('[data-app-rodape]');
  if (!rodape) { return; }
  var raizDoc = document.documentElement;

  function medir() {
    var h = Math.ceil(rodape.getBoundingClientRect().height);
    raizDoc.style.setProperty('--rodape-app-h', h + 'px');
  }
  medir();
  if (typeof ResizeObserver === 'function') { new ResizeObserver(medir).observe(rodape); }
  window.addEventListener('resize', medir);
  window.addEventListener('orientationchange', medir);

  function aplicarEstado(r) {
    var alvo = rodape.querySelector('[data-rodape-estado]');
    if (alvo && r && r.estado_html) { alvo.innerHTML = r.estado_html; medir(); }
  }
  document.addEventListener('portalrh:estado-versao', function (e) { aplicarEstado(e.detail); });

  var url = rodape.getAttribute('data-url-verificar');
  if (url && rodape.getAttribute('data-renovar') === '1' && !document.querySelector('[data-sobre-sistema]')) {
    var csrf = document.querySelector('meta[name="csrf-token"]');
    var corpo = new URLSearchParams();
    corpo.set('csrf', csrf ? csrf.getAttribute('content') : '');
    corpo.set('forcar', '0');
    var iniciar = function () {
      fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' }, body: corpo.toString() })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) { if (j && j.ok) { aplicarEstado(j); } })
        .catch(function () { /* silencioso: o rodapé continua com o estado em cache */ });
    };
    if ('requestIdleCallback' in window) { window.requestIdleCallback(iniciar, { timeout: 4000 }); } else { window.setTimeout(iniciar, 1500); }
  }
})();

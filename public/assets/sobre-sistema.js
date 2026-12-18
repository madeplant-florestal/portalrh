/* Sobre o sistema (Admin): verificar atualizações, copiar informações técnicas e alternar o hash completo.
   Somente informativo — nenhuma ação altera código, faz deploy ou executa comandos. CSP: sem inline. */
(function () {
  'use strict';
  var raiz = document.querySelector('[data-sobre-sistema]');
  if (!raiz) { return; }

  function campo(nome) { return raiz.querySelector('[data-campo="' + nome + '"]'); }
  function texto(nome, valor) { var el = campo(nome); if (el) { el.textContent = valor; } }
  function dataHora(iso) {
    if (!iso) { return 'Não disponível'; }
    var d = new Date(iso);
    if (isNaN(d.getTime())) { return 'Não disponível'; }
    var f = new Intl.DateTimeFormat('pt-BR', { timeZone: 'America/Campo_Grande', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: false }).formatToParts(d);
    var p = {}; f.forEach(function (x) { p[x.type] = x.value; });
    return p.day + '/' + p.month + '/' + p.year + ' às ' + p.hour + ':' + p.minute;
  }

  function aplicar(r) {
    if (!r || !r.estado) { return; }
    var bloco = raiz.querySelector('[data-estado-bloco]');
    if (bloco && r.estado_html_grande) { bloco.innerHTML = r.estado_html_grande; }
    var desc = raiz.querySelector('[data-estado-descricao]');
    if (desc) { desc.textContent = r.estado.descricao; }
    var rem = r.remoto || {};
    texto('hash-remoto', rem.hash ? rem.hash.slice(0, 7) : 'Não disponível');
    texto('data-commit-remoto', dataHora(rem.data_commit));
    texto('tentativa', dataHora(rem.tentativa_em));
    texto('ultima-verificacao', dataHora(rem.verificado_em));
    texto('pendente-desde', dataHora(r.primeira_deteccao_remota) + ' (primeira detecção)');
    var s = rem.idade_s;
    texto('idade', (s === null || s === undefined) ? 'Não disponível' : (s < 60 ? 'há menos de 1 min' : (s < 3600 ? 'há ' + Math.floor(s / 60) + ' min' : 'há ' + Math.floor(s / 3600) + ' h')) + (rem.desatualizada ? ' — desatualizada' : ''));
    texto('detectada-em', dataHora(r.detectada_em));
    var disp = (rem.versao && rem.versao.versao) || (r.estado.chave === 'verde' ? (r.instalada && r.instalada.versao_funcional) : null);
    texto('versao-disponivel', disp || 'Não disponível');
    document.dispatchEvent(new CustomEvent('portalrh:estado-versao', { detail: r }));
  }

  var botao = raiz.querySelector('[data-verificar-atualizacoes]');
  var status = raiz.querySelector('[data-verificacao-status]');
  var emAndamento = false;

  function verificar(forcar) {
    if (emAndamento) { return; }
    emAndamento = true;
    if (botao && forcar) { botao.disabled = true; botao.setAttribute('aria-busy', 'true'); }
    if (status && forcar) { status.textContent = 'Verificando…'; }
    var corpo = new URLSearchParams();
    corpo.set('csrf', raiz.getAttribute('data-csrf') || '');
    corpo.set('forcar', forcar ? '1' : '0');
    fetch(raiz.getAttribute('data-url-verificar'), {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' }, body: corpo.toString()
    }).then(function (res) {
      return res.json().then(function (j) { return { http: res.status, json: j }; });
    }).then(function (x) {
      if (x.json && x.json.ok) {
        aplicar(x.json);
        if (status && forcar) { status.textContent = 'Verificação concluída.'; }
      } else if (status && forcar) {
        status.textContent = (x.json && x.json.mensagem) || 'Não foi possível verificar agora.';
      }
    }).catch(function () {
      if (status && forcar) { status.textContent = 'Não foi possível verificar agora.'; }
    }).then(function () {
      emAndamento = false;
      if (botao) { botao.disabled = false; botao.removeAttribute('aria-busy'); }
    });
  }

  if (botao) { botao.addEventListener('click', function () { verificar(true); }); }
  if (raiz.getAttribute('data-renovar') === '1') { verificar(false); }

  var alternar = raiz.querySelector('[data-alternar-hash]');
  if (alternar) {
    alternar.addEventListener('click', function () {
      var alvo = raiz.querySelector('[data-hash-completo]');
      var aberto = alternar.getAttribute('aria-expanded') === 'true';
      alternar.setAttribute('aria-expanded', aberto ? 'false' : 'true');
      alternar.textContent = aberto ? 'Ver completo' : 'Ocultar';
      if (alvo) { alvo.classList.toggle('hidden', aberto); alvo.classList.toggle('block', !aberto); }
    });
  }

  var copiar = raiz.querySelector('[data-copiar-tecnico]');
  if (copiar) {
    copiar.addEventListener('click', function () {
      var area = raiz.querySelector('[data-texto-copia]');
      var msg = raiz.querySelector('[data-copia-status]');
      var t = area ? area.value : '';
      function ok() { if (msg) { msg.textContent = 'Informações técnicas copiadas.'; } }
      function falha() { if (msg) { msg.textContent = 'Não foi possível copiar automaticamente. Selecione e copie o texto manualmente.'; } }
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(t).then(ok, falha);
      } else if (area) {
        try { area.classList.remove('sr-only'); area.select(); var c = document.execCommand('copy'); area.classList.add('sr-only'); c ? ok() : falha(); } catch (e) { falha(); }
      }
    });
  }
})();

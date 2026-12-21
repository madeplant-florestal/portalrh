/*
 * Kanban de Recrutamento — coluna "Talentos disponíveis" (Banco de Talentos): arrastar o cartão para uma etapa ou usar "Movimentar".
 * Independente do arraste das candidaturas (admin.js). Abre o modal, pede só o necessário (vaga, etapa e os campos que a etapa exige),
 * e SÓ depois da confirmação do servidor o cartão sai da coluna. Cancelar não grava nada. Toda regra é validada no backend
 * (POST /admin/banco-de-talentos/{id}/processo-json): elegibilidade do cadastro, vaga aberta, metadados, uma candidatura por CPF e vaga.
 * Também: pesquisa (nome, cargo/função, CPF exato p/ Admin/RH) e "Carregar mais" da coluna, com paginação NO SERVIDOR (GET /admin/pipeline/talentos);
 * os cartões novos vêm prontos do servidor (mesma partial da página) e os eventos são delegados.
 */
(function () {
  'use strict';
  var baseUrl = (function () {
    var s = document.querySelector('script[src*="kanban-talentos.js"]');
    var m = s ? s.getAttribute('src').match(/^(.*)\/assets\/kanban-talentos\.js/) : null;
    return m ? m[1] : '';
  })();

  // ---- coluna: pesquisa + carregar mais -------------------------------------------------------------------------------------
  var coluna = document.querySelector('[data-talentos-column="1"]');
  if (coluna) {
    var busca = coluna.querySelector('[data-talentos-busca]');
    var lista = coluna.querySelector('[data-talentos-lista]');
    var maisBtn = coluna.querySelector('[data-talentos-mais]');
    var vazio = coluna.querySelector('[data-talentos-vazio]');
    var mostradosEl = coluna.querySelector('[data-talentos-mostrados]');
    var totalEl = coluna.querySelector('[data-talentos-total]');
    var rolagem = coluna.querySelector('[data-talentos-rolagem]');
    var vagaFiltro = busca ? busca.getAttribute('data-talentos-vaga') || '' : '';
    var pagina = 1, termo = '', carregando = false, seq = 0, timer = null;

    var carregar = function (nova) {
      if (carregando && !nova) return;
      var minha = ++seq; carregando = true;
      var alvo = nova ? 1 : pagina + 1;
      var qs = 'pagina=' + alvo + '&q=' + encodeURIComponent(termo) + (vagaFiltro && vagaFiltro !== '0' ? '&vaga_id=' + encodeURIComponent(vagaFiltro) : '');
      var topo = rolagem ? rolagem.scrollTop : 0;
      fetch(baseUrl + '/admin/pipeline/talentos?' + qs, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
        .then(function (x) {
          if (minha !== seq) return; // resposta de busca antiga
          if (!x.ok || !x.d || typeof x.d.html !== 'string') throw new Error('falha');
          if (nova) lista.innerHTML = '';
          lista.insertAdjacentHTML('beforeend', x.d.html); // HTML gerado no servidor, já escapado
          pagina = alvo;
          if (mostradosEl) mostradosEl.textContent = String(x.d.mostrados);
          if (totalEl) totalEl.textContent = String(x.d.total);
          if (maisBtn) maisBtn.classList.toggle('hidden', !x.d.tem_mais);
          if (vazio) vazio.classList.toggle('hidden', x.d.total > 0);
          if (rolagem && !nova) rolagem.scrollTop = topo; // preserva a posição ao carregar mais
        })
        .catch(function () { if (maisBtn) { maisBtn.textContent = 'Falha ao carregar — tentar de novo'; maisBtn.classList.remove('hidden'); } })
        .then(function () { if (minha === seq) carregando = false; });
    };
    if (maisBtn) maisBtn.addEventListener('click', function () { maisBtn.textContent = 'Carregar mais'; carregar(false); });
    if (busca) busca.addEventListener('input', function () {
      clearTimeout(timer);
      timer = setTimeout(function () { termo = busca.value.trim(); carregar(true); }, 300);
    });
  }

  var modal = document.querySelector('[data-talento-modal="1"]');
  if (!modal) return; // CSP: sem script inline — vaga do filtro vem de data-vaga-selecionada e o CSRF da meta csrf-token (como o admin.js)
  var meta = document.querySelector('meta[name="csrf-token"]');
  var cfg = { csrf: meta ? meta.getAttribute('content') : '', selectedVaga: parseInt(modal.getAttribute('data-vaga-selecionada') || '0', 10) || 0 };

  var base = baseUrl;
  var nomeEl = modal.querySelector('[data-talento-modal-nome]');
  var erroEl = modal.querySelector('[data-talento-modal-erro]');
  var btnOk = modal.querySelector('[data-talento-modal-confirmar]');
  var btnCancel = modal.querySelector('[data-talento-modal-cancelar]');
  var campo = function (n) { return modal.querySelector('[data-talento-campo="' + n + '"]'); };
  var etapa = campo('stage_id');
  var atual = null; // cartão em movimentação
  var ocupado = false;

  function slugDaEtapa() { return etapa.selectedOptions[0] ? (etapa.selectedOptions[0].getAttribute('data-slug') || '') : ''; }

  function mostrarGrupos() {
    var slug = slugDaEtapa();
    var grupo = slug === 'entrevista-rh' || slug === 'entrevista-gestor' ? 'entrevista' : slug;
    modal.querySelectorAll('[data-talento-modal-campos] [data-etapa-grupo]').forEach(function (g) {
      var ativo = g.getAttribute('data-etapa-grupo') === grupo;
      g.classList.toggle('hidden', !ativo);
      g.querySelectorAll('input,textarea').forEach(function (i) { i.disabled = !ativo; });
    });
  }
  etapa.addEventListener('change', mostrarGrupos);

  function erro(msg) { erroEl.textContent = msg || ''; erroEl.classList.toggle('hidden', !msg); }

  function abrir(card, etapaId) {
    atual = card; erro('');
    nomeEl.textContent = card.getAttribute('data-talento-nome') || '';
    var vaga = campo('vaga_id'); vaga.value = cfg.selectedVaga ? String(cfg.selectedVaga) : ''; // filtro de vaga do Kanban preenche a vaga
    if (vaga.value !== String(cfg.selectedVaga || '') && cfg.selectedVaga) vaga.value = '';
    etapa.value = etapaId ? String(etapaId) : '';
    var cargo = campo('cargo_id'); cargo.value = card.getAttribute('data-talento-cargo') !== '0' ? card.getAttribute('data-talento-cargo') : '';
    modal.querySelectorAll('[data-talento-modal-campos] input,[data-talento-modal-campos] textarea').forEach(function (i) {
      if (i.type === 'checkbox') i.checked = false; else i.value = '';
    });
    mostrarGrupos();
    modal.classList.remove('hidden');
    (vaga.value ? etapa : vaga).focus();
  }

  function fechar() { modal.classList.add('hidden'); atual = null; }

  function coletar() {
    var corpo = { csrf: cfg.csrf };
    ['vaga_id', 'stage_id', 'cargo_id'].forEach(function (n) { corpo[n] = campo(n).value; });
    modal.querySelectorAll('[data-talento-modal-campos] [data-etapa-campo]').forEach(function (i) {
      if (i.disabled) return;
      corpo[i.getAttribute('data-etapa-campo')] = i.type === 'checkbox' ? (i.checked ? '1' : '') : i.value;
    });
    return corpo;
  }

  btnCancel.addEventListener('click', fechar);
  modal.addEventListener('keydown', function (e) { if (e.key === 'Escape') fechar(); });
  btnOk.addEventListener('click', function () {
    if (ocupado || !atual) return;
    var corpo = coletar();
    if (!corpo.vaga_id) { erro('Escolha a vaga.'); return; }
    if (!corpo.stage_id) { erro('Escolha a etapa.'); return; }
    ocupado = true; btnOk.disabled = true; btnOk.classList.add('opacity-60'); erro('');
    var id = atual.getAttribute('data-talento-id');
    fetch(base + '/admin/banco-de-talentos/' + encodeURIComponent(id) + '/processo-json', {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify(corpo)
    }).then(function (r) { return r.json().catch(function () { return null; }).then(function (d) { return { ok: r.ok, d: d }; }); })
      .then(function (x) {
        if (!x.ok || !x.d || !x.d.success) throw new Error((x.d && x.d.error) || 'Falha ao movimentar.');
        fechar();
        // o talento CONTINUA disponível para outras vagas: a página recarrega (mantendo filtros na URL) e mostra a candidatura na etapa e "Já em N vaga(s)" no cartão;
        // com filtro de vaga, ele só some da coluna porque agora já está naquela vaga
        window.location.reload();
      })
      .catch(function (e) { erro(e && e.message ? e.message : 'Falha ao movimentar.'); })
      .then(function () { ocupado = false; btnOk.disabled = false; btnOk.classList.remove('opacity-60'); });
  });

  // botão "Movimentar" (teclado/celular) — delegado: vale também para cartões carregados depois
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-talento-card] [data-talento-movimentar]') : null;
    if (b) abrir(b.closest('[data-talento-card]'), null);
  });

  // arrastar o cartão do talento para uma coluna de etapa (delegado)
  var arrastado = null;
  document.addEventListener('dragstart', function (ev) {
    var card = ev.target.closest ? ev.target.closest('[data-talento-card][draggable="true"]') : null;
    if (!card) return;
    arrastado = card; card.classList.add('opacity-50');
    if (ev.dataTransfer) { ev.dataTransfer.setData('text/plain', 'talento:' + card.getAttribute('data-talento-id')); ev.dataTransfer.effectAllowed = 'move'; }
  });
  document.addEventListener('dragend', function () { if (arrastado) arrastado.classList.remove('opacity-50'); arrastado = null; });
  document.querySelectorAll('[data-kanban-column="1"]').forEach(function (col) {
    col.addEventListener('drop', function (ev) {
      if (!arrastado) return;
      ev.preventDefault();
      var stageId = col.getAttribute('data-stage-id');
      var card = arrastado;
      abrir(card, stageId); // o cartão NÃO se move: o modal decide; cancelar não grava
    });
  });
})();

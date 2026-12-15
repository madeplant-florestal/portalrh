/**
 * People Analytics — interatividade da Etapa 2 (click-to-filter, filtros acumulativos, listagem
 * contextual), correção de 2026-09. Vanilla JS, sem framework/bundler — mesma stack do projeto.
 *
 * Nunca recalcula Turnover/Headcount/Admissões/Desligamentos aqui (§9 da correção): só lê os
 * atributos data-pa-* já renderizados pelo backend (chart-helpers.php::dashboard_clique_attrs()),
 * monta a query string e busca o HTML pronto em GET /admin/dashboard/dados
 * (AdminController::dadosDashboard(), que reaproveita o MESMO partial
 * admin/partials/dashboard/resultado.php usado no carregamento normal da página — nunca uma
 * segunda implementação da tela).
 *
 * Estado: vive inteiramente nos atributos data-pa-* do próprio #pa-resultado, renderizados pelo
 * servidor a cada resposta — nunca um objeto JS paralelo que possa dessincronizar do que a tela
 * mostra (§8 da correção: fonte única de verdade). Sem localStorage (§7).
 *
 * URL (correção 2026-12): depois de cada atualização AJAX CONCLUÍDA, a URL passa a espelhar o estado
 * devolvido pelo servidor (os data-pa-* do novo #pa-resultado, já validados) — recarregar mostra o mesmo
 * resultado e Voltar/Avançar restauram os filtros (popstate busca o estado da URL pelo mesmo atualizar()).
 * A URL é DERIVADA desse estado, nunca um segundo gerenciamento. Respostas antigas são descartadas.
 */
(function () {
  'use strict';

  function getContainer() {
    return document.getElementById('pa-resultado');
  }

  function readState(container) {
    var d = container.dataset;
    return {
      aba: d.paAba || 'visao-geral',
      gestor: d.paGestor || '',
      ano_acumulado: d.paAnoAcumulado || '',
      dimensao_quadro: d.paDimensaoQuadro || '',
      unidade: d.paUnidade || '',
      cargo: d.paCargo || '',
      centro_custo: d.paCentroCusto || '',
      periodo: d.paPeriodo || '12m',
      mes: d.paMes || '',
      ano: d.paAno || '',
      data_inicio: d.paDataInicio || '',
      data_fim: d.paDataFim || '',
      comparativo: d.paComparativo || 'ano_anterior',
      empresa: d.paEmpresa || '',
      setor: d.paSetor || '',
      sexo: d.paSexo || '',
      motivo: d.paMotivo || '',
      contexto_lista: d.paContextoLista || 'ativos',
      mes_evento: d.paMesEvento || '',
      pagina: d.paPagina || '1',
      por_pagina: d.paPorPagina || '20',
    };
  }

  // ---- Colunas da listagem de Colaboradores (Etapa E — 2026-12) ---------------------------------------------------
  // Escolhas explícitas do usuário ({coluna: visível}), SÓ em memória: sobrevivem às trocas via AJAX e voltam ao padrão
  // ao recarregar (sem localStorage, sem URL). Sem escolha explícita vale o padrão do servidor (checkbox defaultChecked),
  // que muda com o contexto (Data de Desligamento é padrão em "desligados"). Ocultar coluna é só apresentação.
  var colunasEscolhidas = {};

  function aplicarColunas(container) {
    if (!container) return;
    var seletor = container.querySelector('[data-pa-colunas]');
    if (!seletor) return;
    seletor.hidden = false;
    var visiveis = 0;
    seletor.querySelectorAll('input[data-pa-coluna-opcao]').forEach(function (opcao) {
      var coluna = opcao.value;
      var visivel = Object.prototype.hasOwnProperty.call(colunasEscolhidas, coluna) ? colunasEscolhidas[coluna] : opcao.defaultChecked;
      opcao.checked = visivel;
      if (visivel) visiveis++;
      container.querySelectorAll('[data-pa-col="' + coluna + '"]').forEach(function (celula) {
        celula.hidden = !visivel;
      });
    });
    var contagem = seletor.querySelector('[data-pa-colunas-contagem]');
    if (contagem) {
      contagem.textContent = visiveis ? '+' + visiveis : '';
      contagem.hidden = visiveis === 0;
    }
  }

  function fecharSeletoresDeColunas(exceto) {
    document.querySelectorAll('[data-pa-colunas][open]').forEach(function (seletor) {
      if (!exceto || !seletor.contains(exceto)) seletor.removeAttribute('open');
    });
  }

  function buildQuery(state) {
    var params = new URLSearchParams();
    Object.keys(state).forEach(function (key) {
      var value = state[key];
      if (value !== '' && value !== null && typeof value !== 'undefined') {
        params.set(key, value);
      }
    });
    return params.toString();
  }

  // ---- Estado <-> URL (correção 2026-12) ---------------------------------------------------------------------------
  // Mesmos nomes de parâmetro que AdminController::index()/dadosDashboard() leem. Valores iguais ao padrão do servidor
  // ficam fora da URL (nada de parâmetro desnecessário); vazios também.
  var PADROES_URL = { periodo: '12m', comparativo: 'ano_anterior', contexto_lista: 'ativos', pagina: '1', por_pagina: '20', aba: 'visao-geral' };
  var ORDEM_URL = ['periodo', 'mes', 'ano', 'data_inicio', 'data_fim', 'comparativo', 'empresa', 'setor', 'gestor', 'sexo', 'motivo',
    'contexto_lista', 'mes_evento', 'ano_acumulado', 'dimensao_quadro', 'unidade', 'cargo', 'centro_custo', 'pagina', 'por_pagina', 'aba'];

  function urlDoEstado(state) {
    var params = new URLSearchParams();
    ORDEM_URL.forEach(function (chave) {
      var valor = state[chave];
      if (valor === '' || valor === null || typeof valor === 'undefined') return;
      if (PADROES_URL[chave] === String(valor)) return;
      params.set(chave, valor);
    });
    var busca = params.toString();
    return window.location.pathname + (busca ? '?' + busca : '') + window.location.hash;
  }

  // Estado pedido pela URL atual, com os mesmos padrões de readState().
  function estadoDaUrl() {
    var params = new URLSearchParams(window.location.search);
    var state = {};
    ORDEM_URL.forEach(function (chave) {
      state[chave] = params.get(chave) || PADROES_URL[chave] || '';
    });
    return state;
  }

  // Filtros iguais (tudo menos a aba, que é só visibilidade local)?
  function mesmosFiltros(a, b) {
    return ORDEM_URL.every(function (chave) {
      return chave === 'aba' || String(a[chave] || '') === String(b[chave] || '');
    });
  }

  function sincronizarUrl(state, modo) {
    var destino = urlDoEstado(state);
    if (destino === window.location.pathname + window.location.search + window.location.hash) return;
    if (modo === 'push') {
      window.history.pushState({ paAba: state.aba || ABA_PADRAO }, '', destino);
    } else {
      window.history.replaceState(window.history.state, '', destino);
    }
  }

  // Mantém os <select> do formulário de filtros do topo (Empresa/Setor) sincronizados com o
  // valor EFETIVO depois de um clique — a mesma dimensão é compartilhada de propósito (§21 da
  // correção): clique substitui temporariamente o valor do dropdown, nunca os dois coexistem.
  function sincronizarFormularioTopo(state) {
    var form = document.querySelector('[data-pa-form-filtros]') || document;
    var empresaSel = form.querySelector('select[name="empresa"]');
    var setorSel = form.querySelector('select[name="setor"]');
    var gestorCampo = form.querySelector('input[data-pa-campo-gestor]');
    var anoAcumuladoCampo = form.querySelector('input[data-pa-campo-ano-acumulado]');
    var dimensaoQuadroCampo = form.querySelector('input[data-pa-campo-dimensao-quadro]');
    var camposDimensao = { unidade: 'input[data-pa-campo-unidade]', cargo: 'input[data-pa-campo-cargo]', centro_custo: 'input[data-pa-campo-centro-custo]' };
    if (empresaSel && empresaSel.value !== state.empresa) empresaSel.value = state.empresa;
    if (setorSel && setorSel.value !== state.setor) setorSel.value = state.setor;
    // Gestor (Etapa B): escolhido na aba Integração, mas a barra global o leva junto ao trocar período/filtros.
    if (gestorCampo && gestorCampo.value !== state.gestor) gestorCampo.value = state.gestor;
    // Contexto da aba Turnover (ano do acumulado e dimensão do quadro): a barra global o leva junto ao trocar período/filtros.
    if (anoAcumuladoCampo && anoAcumuladoCampo.value !== state.ano_acumulado) anoAcumuladoCampo.value = state.ano_acumulado;
    if (dimensaoQuadroCampo && dimensaoQuadroCampo.value !== state.dimensao_quadro) dimensaoQuadroCampo.value = state.dimensao_quadro;
    Object.keys(camposDimensao).forEach(function (chave) {
      var campo = form.querySelector(camposDimensao[chave]);
      if (campo && campo.value !== state[chave]) campo.value = state[chave];
    });
  }

  function mostrarErro(mensagem) {
    var container = getContainer();
    if (!container || !container.parentNode) return;
    var el = document.getElementById('pa-erro-interativo');
    if (!el) {
      el = document.createElement('div');
      el.id = 'pa-erro-interativo';
      el.className = 'mb-3 rounded-ds-md border border-danger/30 bg-danger/10 px-3 py-2 text-[12px] font-medium text-danger';
      container.parentNode.insertBefore(el, container);
    }
    el.textContent = mensagem;
    el.style.display = '';
  }

  function limparErro() {
    var el = document.getElementById('pa-erro-interativo');
    if (el) el.style.display = 'none';
  }

  // ---- Abas (readequação de UI, Etapa A — 2026-11) -------------------------------------------------------------
  // O servidor renderiza todos os painéis e marca o ativo (?aba=, com whitelist e permissão). Aqui só se alterna
  // a visibilidade. Troca feita pelo usuário = history.pushState (Voltar/Avançar funcionam); restauração via
  // popstate não cria entrada. Os filtros também vão para a URL (ver "Estado <-> URL"), sempre após o sucesso do AJAX.
  var ABA_PADRAO = 'visao-geral';

  function abaExiste(slug) {
    return !!document.getElementById('pa-aba-' + slug);
  }

  function abaDaUrl() {
    var slug = new URLSearchParams(window.location.search).get('aba') || ABA_PADRAO;
    return abaExiste(slug) ? slug : ABA_PADRAO;
  }

  function urlComAba(slug) {
    var url = new URL(window.location.href);
    if (slug === ABA_PADRAO) {
      url.searchParams.delete('aba');
    } else {
      url.searchParams.set('aba', slug);
    }
    return url.pathname + url.search + url.hash;
  }

  function registrarHistorico(slug) {
    if (abaDaUrl() === slug) return; // sem entrada duplicada
    window.history.pushState({ paAba: slug }, '', urlComAba(slug));
  }

  // Formulários do topo (dashboard.php) levam a aba atual ao recarregar a página com outro período/filtro.
  function sincronizarCamposAba(slug) {
    document.querySelectorAll('input[data-pa-campo-aba]').forEach(function (campo) {
      campo.value = slug;
    });
  }

  // Celular: a faixa de abas rola sozinha; a aba ativa fica visível sem mover a página na vertical.
  function centralizarAba(aba) {
    var faixa = aba.closest('.pa-abas-rolagem');
    if (!faixa || faixa.scrollWidth <= faixa.clientWidth) return;
    var deslocamento = aba.getBoundingClientRect().left - faixa.getBoundingClientRect().left;
    faixa.scrollLeft = Math.max(0, faixa.scrollLeft + deslocamento - (faixa.clientWidth - aba.offsetWidth) / 2);
  }

  // Leva a faixa de abas para o topo visível — descontando o cabeçalho do AppShell e a barra de filtros quando ela está
  // fixa (desktop) — e põe o foco na aba aberta (leitor de tela anuncia a troca).
  function rolarParaAbas(slug) {
    var faixa = document.querySelector('.pa-abas-rolagem');
    var aba = document.getElementById('pa-aba-' + slug);
    if (!faixa) return;
    var desconto = 16;
    var cabecalho = document.querySelector('[data-app-header]');
    var barra = document.querySelector('[data-pa-filtros]');
    if (cabecalho) desconto += cabecalho.offsetHeight;
    if (barra && window.getComputedStyle(barra).position === 'sticky') desconto += barra.offsetHeight + 8;
    window.scrollTo({ top: Math.max(0, faixa.getBoundingClientRect().top + window.pageYOffset - desconto), behavior: 'smooth' });
    if (aba) aba.focus({ preventScroll: true });
  }

  function ativarAba(slug, modoHistorico) {
    var container = getContainer();
    if (!container || !abaExiste(slug)) slug = ABA_PADRAO;
    if (!container) return;
    container.querySelectorAll('[data-pa-aba-link]').forEach(function (aba) {
      var ativa = aba.getAttribute('data-pa-aba-link') === slug;
      aba.setAttribute('aria-selected', ativa ? 'true' : 'false');
      aba.setAttribute('tabindex', ativa ? '0' : '-1');
      if (ativa) centralizarAba(aba);
    });
    container.querySelectorAll('[data-pa-painel]').forEach(function (painel) {
      painel.hidden = painel.getAttribute('data-pa-painel') !== slug;
    });
    container.dataset.paAba = slug;
    sincronizarCamposAba(slug);
    prepararRolagens(container);
    if (modoHistorico === 'push') registrarHistorico(slug);
  }

  // Gráficos fluidos com rolagem horizontal (celular): a primeira vez que ficam visíveis, vão ao fim (meses mais
  // recentes) e o fade da borda esquerda indica conteúdo à esquerda. Painéis ocultos têm largura 0 — só
  // posicionam quando visíveis. Sem JavaScript, o gráfico simplesmente abre no início (comportamento anterior).
  function prepararRolagens(container) {
    if (!container) return;
    container.querySelectorAll('[data-pa-rolagem]').forEach(function (area) {
      if (!area.clientWidth) return; // painel oculto
      var moldura = area.parentNode;
      if (!area.dataset.paRolagemPronta) {
        area.dataset.paRolagemPronta = '1';
        area.addEventListener('scroll', function () {
          moldura.classList.toggle('pa-rolagem--esq', area.scrollLeft > 1);
        }, { passive: true });
        if (area.scrollWidth > area.clientWidth) area.scrollLeft = area.scrollWidth;
      }
      moldura.classList.toggle('pa-rolagem--esq', area.scrollLeft > 1);
    });
  }

  // Uma única chamada por interação (§42): o backend devolve o bloco de resultado inteiro já
  // renderizado (mesmo partial da carga normal da página), o front só troca o innerHTML.
  // opcoes.historico (correção 2026-12) — como a URL acompanha o estado DEPOIS do sucesso:
  //   'push' (padrão): ação do usuário — nova entrada no histórico (Voltar desfaz o filtro);
  //   'replace': ajusta a entrada atual (Gestor, que nunca criou entrada; restauração via Voltar/Avançar).
  // Só a resposta da ÚLTIMA requisição é aplicada: uma resposta antiga que chegue depois é descartada.
  var ultimaRequisicao = 0;

  function atualizar(patch, opcoes) {
    var container = getContainer();
    if (!container) return;
    var state = readState(container);
    Object.keys(patch).forEach(function (chave) {
      state[chave] = patch[chave];
    });
    var modoHistorico = opcoes && opcoes.historico ? opcoes.historico : 'push';
    var requisicao = ++ultimaRequisicao;
    var vigente = function () { return requisicao === ultimaRequisicao; };

    container.classList.add('pa-atualizando');

    fetch('/admin/dashboard/dados?' + buildQuery(state), {
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
    })
      .then(function (resposta) {
        if (!resposta.ok) {
          throw new Error('http-' + resposta.status);
        }
        return resposta.json();
      })
      .then(function (dados) {
        if (!vigente()) return; // resposta antiga: o estado mais recente já foi (ou será) aplicado
        if (!dados || dados.ok !== true || typeof dados.html !== 'string') {
          throw new Error(dados && dados.mensagem ? dados.mensagem : 'Resposta inválida');
        }
        var atual = getContainer();
        if (!atual || !atual.parentNode) return;
        var temp = document.createElement('div');
        temp.innerHTML = dados.html;
        var novoContainer = temp.firstElementChild;
        if (!novoContainer) return;
        atual.parentNode.replaceChild(novoContainer, atual);
        aplicarColunas(novoContainer);
        limparErro();
        sincronizarFormularioTopo(readState(novoContainer));
        var abaNova = novoContainer.dataset.paAba || ABA_PADRAO;
        sincronizarCamposAba(abaNova);
        var abaNovaEl = novoContainer.querySelector('[data-pa-aba-link][aria-selected="true"]');
        if (abaNovaEl) centralizarAba(abaNovaEl);
        prepararRolagens(novoContainer);
        // URL = estado que o servidor efetivamente devolveu (valores já validados), só depois do sucesso.
        sincronizarUrl(readState(novoContainer), modoHistorico);
      })
      .catch(function () {
        if (!vigente()) return;
        // Restauração via Voltar/Avançar que falhou: a URL já é a do estado pedido — recarrega a página inteira para
        // a tela nunca ficar com dados diferentes da URL.
        if (opcoes && opcoes.recarregarSeFalhar) {
          window.location.reload();
          return;
        }
        // Preserva o estado visual anterior (§41) — nunca zera KPIs nem limpa a página. A URL não muda.
        container.classList.remove('pa-atualizando');
        mostrarErro('Não foi possível atualizar o painel agora. Os dados exibidos podem estar desatualizados — tente novamente.');
      });
  }

  function alternarFiltro(dimensao, valor, mesEvento) {
    var container = getContainer();
    if (!container) return;
    var state = readState(container);

    // contexto_lista (Admissões/Desligamentos por mês) tem semântica própria: clicar de novo na
    // MESMA barra volta para o modo padrão "ativos" — nunca fica sem um contexto válido.
    if (dimensao === 'contexto_lista') {
      var mesAlvo = mesEvento || '';
      var jaAtivo = state.contexto_lista === valor && state.mes_evento === mesAlvo;
      if (jaAtivo) {
        atualizar({ contexto_lista: 'ativos', mes_evento: '', pagina: '1' });
        return;
      }
      // Admissões/Desligamentos de um mês abrem a aba Colaboradores já filtrada — só quando ela existe
      // (admin/RH). Viewer não tem a aba nem a lista nominal: o filtro é aplicado e ele fica onde está.
      var patchLista = { contexto_lista: valor, mes_evento: mesAlvo, pagina: '1' };
      if (abaExiste('colaboradores')) {
        patchLista.aba = 'colaboradores';
        atualizar(patchLista, { historico: 'push' });
      } else {
        atualizar(patchLista);
      }
      return;
    }

    var jaSelecionado = state[dimensao] === valor;
    var patch = { pagina: '1' };
    patch[dimensao] = jaSelecionado ? '' : valor;
    atualizar(patch);
  }

  document.addEventListener('click', function (evento) {
    fecharSeletoresDeColunas(evento.target); // clique fora do seletor "Colunas" fecha o painel
    if (evento.target.closest('[data-pa-colunas-restaurar]')) {
      evento.preventDefault();
      colunasEscolhidas = {};
      aplicarColunas(getContainer());
      return;
    }

    var linkAba = evento.target.closest('[data-pa-aba-link]');
    if (linkAba) {
      // Ctrl/Cmd/Shift/botão do meio: deixa o navegador abrir o link real (?aba=...) em outra aba/janela.
      if (evento.button !== 0 || evento.ctrlKey || evento.metaKey || evento.shiftKey || evento.altKey) return;
      evento.preventDefault();
      ativarAba(linkAba.getAttribute('data-pa-aba-link'), 'push');
      return;
    }

    // Etapa D: KPIs, Pontos de Atenção e atalhos levam à aba do assunto (link real ?aba= sem JS / com modificadores).
    var irAba = evento.target.closest('[data-pa-ir-aba]');
    if (irAba) {
      var destinoAba = irAba.getAttribute('data-pa-ir-aba');
      if (evento.button !== 0 || evento.ctrlKey || evento.metaKey || evento.shiftKey || evento.altKey || !abaExiste(destinoAba)) return;
      evento.preventDefault();
      ativarAba(destinoAba, 'push');
      rolarParaAbas(destinoAba);
      return;
    }

    var elementoClique = evento.target.closest('[data-pa-dimensao]');
    if (elementoClique) {
      evento.preventDefault();
      alternarFiltro(
        elementoClique.getAttribute('data-pa-dimensao'),
        elementoClique.getAttribute('data-pa-valor'),
        elementoClique.getAttribute('data-pa-mes-evento')
      );
      return;
    }

    var chipRemover = evento.target.closest('[data-pa-remover-chip]');
    if (chipRemover) {
      evento.preventDefault();
      var dimensaoChip = chipRemover.getAttribute('data-pa-remover-chip');
      if (dimensaoChip === 'contexto_lista' || dimensaoChip === 'mes_evento') {
        atualizar({ contexto_lista: 'ativos', mes_evento: '', pagina: '1' });
      } else {
        var patchChip = { pagina: '1' };
        patchChip[dimensaoChip] = '';
        atualizar(patchChip);
      }
      return;
    }

    if (evento.target.closest('[data-pa-limpar-filtros]')) {
      evento.preventDefault();
      atualizar({ empresa: '', setor: '', sexo: '', motivo: '', unidade: '', cargo: '', centro_custo: '', contexto_lista: 'ativos', mes_evento: '', pagina: '1' });
      return;
    }

    // Só links REAIS de paginação: o próprio #pa-resultado também carrega data-pa-pagina (estado), e o seletor antigo
    // `[data-pa-pagina]` capturava qualquer clique dentro dele (inclusive "Exportar CSV") — correção 2026-11.
    var linkPagina = evento.target.closest('[data-pa-paginacao] a[data-pa-pagina]');
    if (linkPagina && !linkPagina.classList.contains('pointer-events-none')) {
      evento.preventDefault();
      atualizar({ pagina: linkPagina.getAttribute('data-pa-pagina') });
    }
  });

  // Ativação por teclado (Enter/Espaço) para os elementos de gráfico clicáveis — role="button" +
  // tabindex="0" já dão foco (§24); navegador não ativa esses elementos sozinho com Enter/Espaço
  // por não serem <button>/<a> nativos.
  // Teclado nas abas (padrão WAI-ARIA, ativação manual): setas/Home/End movem o foco; Enter (nativo do link) ou
  // Espaço ativam. Assim navegar com as setas não enche o histórico do navegador.
  document.addEventListener('keydown', function (evento) {
    var aba = evento.target.closest ? evento.target.closest('[data-pa-aba-link]') : null;
    if (!aba) return;
    var abas = Array.prototype.slice.call(aba.parentNode.querySelectorAll('[data-pa-aba-link]'));
    var i = abas.indexOf(aba);
    var destino = null;
    if (evento.key === 'ArrowRight') destino = abas[(i + 1) % abas.length];
    else if (evento.key === 'ArrowLeft') destino = abas[(i - 1 + abas.length) % abas.length];
    else if (evento.key === 'Home') destino = abas[0];
    else if (evento.key === 'End') destino = abas[abas.length - 1];
    else if (evento.key === ' ') {
      evento.preventDefault();
      ativarAba(aba.getAttribute('data-pa-aba-link'), 'push');
      return;
    }
    if (destino) {
      evento.preventDefault();
      destino.focus();
    }
  });

  // Voltar/Avançar: com os mesmos filtros, só alterna a aba (local, sem requisição); com filtros diferentes, busca o
  // estado da URL pelo MESMO atualizar() — sem criar entrada nova (replace) e, se falhar, recarrega a página.
  window.addEventListener('popstate', function () {
    var container = getContainer();
    if (!container) return;
    var pedido = estadoDaUrl();
    if (mesmosFiltros(pedido, readState(container))) {
      ativarAba(abaDaUrl(), 'nenhum');
      return;
    }
    pedido.aba = abaDaUrl();
    atualizar(pedido, { historico: 'replace', recarregarSeFalhar: true });
  });

  // Na carga: se a URL pede uma aba que o servidor não abriu (inexistente, ou "colaboradores" para quem não tem a
  // lista nominal), alinha a URL à aba realmente exibida — replaceState, sem criar entrada no histórico.
  aplicarColunas(getContainer());

  (function normalizarUrlDaAba() {
    var container = getContainer();
    var ativaNaCarga = container ? container.querySelector('[data-pa-aba-link][aria-selected="true"]') : null;
    if (ativaNaCarga) centralizarAba(ativaNaCarga);
    var pedida = new URLSearchParams(window.location.search).get('aba');
    if (!container || pedida === null) return;
    var exibida = container.dataset.paAba || ABA_PADRAO;
    if (pedida !== exibida) window.history.replaceState(window.history.state, '', urlComAba(exibida));
  })();

  document.addEventListener('keydown', function (evento) {
    if (evento.key !== 'Enter' && evento.key !== ' ') return;
    var elementoClique = evento.target.closest('[data-pa-dimensao]');
    if (!elementoClique) return;
    evento.preventDefault();
    alternarFiltro(
      elementoClique.getAttribute('data-pa-dimensao'),
      elementoClique.getAttribute('data-pa-valor'),
      elementoClique.getAttribute('data-pa-mes-evento')
    );
  });

  // Esc fecha o seletor "Colunas" e devolve o foco ao botão.
  document.addEventListener('keydown', function (evento) {
    if (evento.key !== 'Escape') return;
    var aberto = document.querySelector('[data-pa-colunas][open]');
    if (!aberto) return;
    aberto.removeAttribute('open');
    var botao = aberto.querySelector('summary');
    if (botao) botao.focus();
  });

  document.addEventListener('change', function (evento) {
    if (evento.target && evento.target.matches && evento.target.matches('input[data-pa-coluna-opcao]')) {
      colunasEscolhidas[evento.target.value] = evento.target.checked;
      aplicarColunas(getContainer());
      return;
    }
    if (evento.target && evento.target.name === 'por_pagina' && evento.target.closest('[data-pa-form-por-pagina]')) {
      evento.preventDefault();
      atualizar({ por_pagina: evento.target.value, pagina: '1' });
      return;
    }
    // Gestor (aba Integração): mesma atualização AJAX dos demais filtros; só o bloco Integração usa o valor.
    if (evento.target && evento.target.matches && evento.target.matches('[data-pa-gestor-select]')) {
      evento.preventDefault();
      // Gestor na URL sem nova entrada de histórico (comportamento homologado na Etapa B).
      atualizar({ gestor: evento.target.value }, { historico: 'replace' });
      return;
    }
    // Aba Turnover — filtros CONTEXTUAIS (ano de referência do Turnover Acumulado; dimensão do quadro): mesma atualização AJAX,
    // com entrada no histórico (Voltar desfaz a troca). Só o bloco correspondente muda; nada é recalculado no cliente.
    if (evento.target && evento.target.matches && evento.target.matches('[data-pa-ano-acumulado-select]')) {
      evento.preventDefault();
      atualizar({ ano_acumulado: evento.target.value });
      return;
    }
    // Unidade / Cargo / Centro de custo (filtros contextuais herdados da tela antiga): valem só para os blocos migrados.
    if (evento.target && evento.target.matches && evento.target.matches('[data-pa-filtro-dimensao-select]')) {
      evento.preventDefault();
      var patchDimensao = {};
      patchDimensao[evento.target.name] = evento.target.value;
      atualizar(patchDimensao);
      return;
    }
    if (evento.target && evento.target.matches && evento.target.matches('[data-pa-dimensao-quadro-select]')) {
      evento.preventDefault();
      atualizar({ dimensao_quadro: evento.target.value });
    }
  });

  // ---- Barra global de filtros (Etapa B — 2026-11) -----------------------------------------------------------
  // Período: modalidades simples continuam enviando na hora; "Mês específico", "Ano específico" e "Intervalo
  // personalizado" mostram só os próprios campos + Aplicar. Campos de modalidades inativas ficam `disabled` (não vão
  // para a URL). Nenhuma data é calculada aqui — o servidor (resolverPeriodo) continua sendo a única fonte.
  (function configurarBarraDeFiltros() {
    var form = document.querySelector('[data-pa-form-filtros]');
    if (!form) return;
    var seletor = form.querySelector('[data-pa-periodo-select]');
    var aplicar = form.querySelector('[data-pa-aplicar]');
    if (!seletor) return;
    var comCampos = (seletor.getAttribute('data-pa-modalidades-com-campos') || '').split(' ');

    function aplicarModalidade(valor, focar) {
      form.querySelectorAll('[data-pa-periodo-extra]').forEach(function (grupo) {
        var ativo = grupo.getAttribute('data-pa-periodo-extra').split(' ').indexOf(valor) !== -1;
        grupo.hidden = !ativo;
        grupo.querySelectorAll('input, select').forEach(function (campo) {
          campo.disabled = !ativo;
          campo.required = ativo;
        });
      });
      if (aplicar) aplicar.hidden = comCampos.indexOf(valor) === -1;
      if (focar) {
        var primeiro = form.querySelector('[data-pa-periodo-extra]:not([hidden]) select, [data-pa-periodo-extra]:not([hidden]) input');
        if (primeiro) primeiro.focus();
      }
    }

    aplicarModalidade(seletor.value, false);

    // Voltar/Avançar: o navegador restaura a página do cache (bfcache) com os controles no ÚLTIMO valor escolhido —
    // não no estado que a página mostra. reset() devolve os valores renderizados pelo servidor (os mesmos da URL e
    // dos dados); Empresa/Setor/Gestor são então alinhados ao estado do resultado (que pode ter mudado por AJAX).
    window.addEventListener('pageshow', function () {
      form.reset();
      var container = getContainer();
      if (container) {
        sincronizarFormularioTopo(readState(container));
        sincronizarCamposAba(container.dataset.paAba || ABA_PADRAO);
      }
      aplicarModalidade(seletor.value, false);
    });

    seletor.addEventListener('change', function () {
      var precisaCampos = comCampos.indexOf(seletor.value) !== -1;
      aplicarModalidade(seletor.value, precisaCampos);
      if (!precisaCampos) form.submit();
    });
  })();

  // Barra fixa (desktop): o topo acompanha a altura REAL do cabeçalho do AppShell, nunca um valor fixo arbitrário.
  (function medirCabecalho() {
    var cabecalho = document.querySelector('[data-app-header]');
    if (!cabecalho) return;
    var aplicarAltura = function () {
      document.documentElement.style.setProperty('--pa-topo-cabecalho', cabecalho.offsetHeight + 'px');
    };
    aplicarAltura();
    window.addEventListener('resize', aplicarAltura);
  })();

  // Carga inicial: gráficos rolláveis da aba visível vão ao fim.
  (function iniciarRolagens() {
    var iniciar = function () { prepararRolagens(getContainer()); };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', iniciar);
    else iniciar();
  })();
})();

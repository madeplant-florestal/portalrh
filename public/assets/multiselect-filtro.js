/*
 * Filtro de múltipla seleção (markup: ui_multiselect_filtro(), app/views/partials/multiselect-filtro.php).
 * Pesquisa sem diferenciar caixa/acentos, marcar/desmarcar APENAS os visíveis, limpar, contador, resumo compacto e teclado.
 * Os checkboxes continuam sendo o estado real (enviados no GET como campo[]); este script só os organiza. JS vanilla, sem dependências.
 */
(() => {
  const normalizar = (texto) => String(texto || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
  const componentes = Array.from(document.querySelectorAll('[data-ms="1"]'));
  if (componentes.length === 0) return;

  const fecharTodos = (exceto) => {
    componentes.forEach((c) => {
      const d = c.querySelector('[data-ms-details="1"]');
      if (d && d !== exceto && d.open) d.open = false;
    });
  };

  componentes.forEach((raiz) => {
    const detalhes = raiz.querySelector('[data-ms-details="1"]');
    const caixa = detalhes.querySelector('summary');
    const busca = raiz.querySelector('[data-ms-busca="1"]');
    const resumo = raiz.querySelector('[data-ms-resumo="1"]');
    const contador = raiz.querySelector('[data-ms-contador="1"]');
    const status = raiz.querySelector('[data-ms-status="1"]');
    const vazio = raiz.querySelector('[data-ms-vazio="1"]');
    const todos = raiz.getAttribute('data-ms-todos') || 'Todos';
    const itens = Array.from(raiz.querySelectorAll('[data-ms-item="1"]')).map((li) => ({
      li,
      caixa: li.querySelector('input[type="checkbox"]'),
      rotulo: (li.querySelector('[data-ms-texto="1"]') || li).textContent.trim(),
      chave: normalizar((li.querySelector('[data-ms-texto="1"]') || li).textContent),
    }));

    const visiveis = () => itens.filter((i) => !i.li.hidden);

    const atualizar = () => {
      const marcados = itens.filter((i) => i.caixa.checked);
      const n = marcados.length;
      resumo.textContent = n === 0 ? todos : (n === 1 ? marcados[0].rotulo : `${n} selecionados`);
      caixa.title = marcados.map((i) => i.rotulo).join(', ');
      contador.textContent = String(n);
      contador.classList.toggle('hidden', n === 0);
      const v = visiveis().length;
      status.textContent = `${n} de ${itens.length} selecionados` + (v !== itens.length ? ` • ${v} visíveis` : '');
    };

    const filtrar = () => {
      const termo = normalizar(busca.value);
      itens.forEach((i) => { i.li.hidden = termo !== '' && !i.chave.includes(termo); });
      vazio.classList.toggle('hidden', visiveis().length !== 0);
      atualizar();
    };

    busca.addEventListener('input', filtrar);
    busca.addEventListener('keydown', (ev) => {
      if (ev.key === 'Enter') { ev.preventDefault(); return; } // Enter na pesquisa não envia o formulário
      if (ev.key === 'ArrowDown') {
        const primeiro = visiveis()[0];
        if (primeiro) { ev.preventDefault(); primeiro.caixa.focus(); }
      }
    });

    raiz.querySelectorAll('[data-ms-acao]').forEach((botao) => {
      botao.addEventListener('click', () => {
        const acao = botao.getAttribute('data-ms-acao');
        if (acao === 'limpar') {
          itens.forEach((i) => { i.caixa.checked = false; });
        } else {
          // Só os itens visíveis (resultado da pesquisa) — o que está oculto pela pesquisa não é tocado.
          visiveis().forEach((i) => { i.caixa.checked = acao === 'marcar'; });
        }
        atualizar();
      });
    });

    itens.forEach((i) => {
      i.caixa.addEventListener('change', atualizar);
      i.caixa.addEventListener('keydown', (ev) => {
        if (ev.key !== 'ArrowDown' && ev.key !== 'ArrowUp') return;
        const lista = visiveis();
        const pos = lista.indexOf(i);
        ev.preventDefault();
        if (ev.key === 'ArrowDown') {
          if (lista[pos + 1]) lista[pos + 1].caixa.focus();
        } else if (pos > 0) {
          lista[pos - 1].caixa.focus();
        } else {
          busca.focus();
        }
      });
    });

    detalhes.addEventListener('toggle', () => {
      if (!detalhes.open) return;
      fecharTodos(detalhes);
      // Em telas com ponteiro fino já abre pronto para digitar; em toque não força o teclado virtual.
      if (window.matchMedia && window.matchMedia('(hover: hover)').matches) busca.focus();
    });

    detalhes.addEventListener('keydown', (ev) => {
      if (ev.key === 'Escape' && detalhes.open) {
        detalhes.open = false;
        caixa.focus();
      }
    });

    atualizar();
  });

  // Clique fora fecha o painel aberto.
  document.addEventListener('click', (ev) => {
    componentes.forEach((c) => {
      const d = c.querySelector('[data-ms-details="1"]');
      if (d && d.open && !c.contains(ev.target)) d.open = false;
    });
  });
})();

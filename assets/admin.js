// Sprint Solicitação de Vaga — matriz oficial Cargo x Setor (espelho técnico do METADADOS,
// `cargo_setores_metadados`): Setor selecionado -> só os Cargos oficialmente vinculados àquele
// Setor na matriz aparecem no select. O Setor da vaga vem do contexto de Setores do Usuário
// solicitante (`usuario_setores`), nunca de uma lista global.
const resolveSolicitanteSetorState = (setores) => {
  const lista = Array.isArray(setores) ? setores : [];
  if (lista.length === 0) {
    return { bloqueado: true, opcoes: [], valorInicial: '' };
  }
  if (lista.length === 1) {
    return { bloqueado: false, opcoes: lista, valorInicial: String(lista[0].id) };
  }
  return { bloqueado: false, opcoes: lista, valorInicial: '' };
};

// Centro de Custo depende só do Setor resolvido (não do Cargo): opcional quando o Setor não tem
// nenhum cadastrado, obrigatório e restrito àquele Setor quando tiver.
const resolveCentrosCustoParaSetor = (centrosPorSetor, setorId) => {
  const mapa = centrosPorSetor && typeof centrosPorSetor === 'object' ? centrosPorSetor : {};
  const lista = mapa[setorId] ?? mapa[String(setorId)];
  return Array.isArray(lista) ? lista : [];
};

// Cargo agora depende do Setor via a matriz oficial (cargo_setores_metadados): lista vazia =
// nenhum Cargo oficial associado àquele Setor no METADADOS (bloqueio, nunca fallback pra todos).
const resolveCargosParaSetor = (cargosPorSetor, setorId) => {
  const mapa = cargosPorSetor && typeof cargosPorSetor === 'object' ? cargosPorSetor : {};
  const lista = mapa[setorId] ?? mapa[String(setorId)];
  return Array.isArray(lista) ? lista : [];
};

// Fallback administrativo (correção 2026-09-14, §3): ausência de relação na matriz não significa
// incompatibilidade — só que o METADADOS ainda não tem a informação (ex.: MANUTENÇÃO,
// RHQUADROLOTCARGO vazia). Setor sem NENHUMA relação -> Admin/RH/supervisor master ATOR pode
// escolher qualquer Cargo oficial do catálogo (nunca cria vínculo); usuário comum continua
// bloqueado (podeFallback=false ou catálogo de fallback vazio).
const resolveCargosComFallback = (cargosPorSetor, setorId, podeFallback, cargosFallback, setoresSemMatriz) => {
  const doSetor = resolveCargosParaSetor(cargosPorSetor, setorId);
  // Setor sem matriz oficial do METADADOS: quem tem fallback continua vendo o catálogo, mesmo com vínculo complementar aprovado.
  const semMatriz = Array.isArray(setoresSemMatriz) && setoresSemMatriz.map(String).includes(String(setorId));
  if (doSetor.length > 0 && !(podeFallback && semMatriz)) {
    return { cargos: doSetor, usaFallback: false };
  }
  const fallback = Array.isArray(cargosFallback) ? cargosFallback : [];
  if (podeFallback && (fallback.length > 0 || doSetor.length > 0)) {
    // Fallback administrativo = Cargos oficiais do catálogo + Cargos (inclusive locais, sem código oficial) explicitamente autorizados para o Setor.
    const ids = new Set(fallback.map((c) => String(c.id)));
    const extras = doSetor.filter((c) => !ids.has(String(c.id)));
    const cargos = extras.length === 0 ? fallback : [...fallback, ...extras].sort((a, b) => String(a.nome).localeCompare(String(b.nome), 'pt-BR'));
    return { cargos, usaFallback: fallback.length > 0 };
  }
  return { cargos: [], usaFallback: false };
};

// Cadastro direto de vaga: cargos LOCAIS autorizados pelo RH só valem para o setor selecionado. Pura (sem DOM) para ser testável.
// `mapa` = { setor_id: [{id, nome}] } embutido pelo servidor; sem setor -> nenhum cargo local; a validação final é do servidor.
const resolveCargosLocaisVaga = (mapa, setorId) => {
  const origem = mapa && typeof mapa === 'object' ? mapa : {};
  const lista = origem[setorId] ?? origem[String(setorId)];
  return Array.isArray(lista) ? lista : [];
};
// Módulo de Mensagens do processo seletivo — placeholders são texto legível `[Nome]` dentro do
// próprio conteúdo do template (nenhuma coluna de banco por variável, ver
// app/services/MensagemService.php, cuja lógica de detecção/substituição é espelhada aqui só para
// a pré-visualização client-side; a fonte de verdade da renderização operacional é o backend).
//
// Catálogo OFICIAL de variáveis: nunca duplicado aqui — a página embute o catálogo do backend
// (MensagemService::catalogoVariaveis()) como JSON e initMensagemForm() lê esse payload, então
// estas funções recebem `catalogoNomes` de fora em vez de conhecer a lista sozinhas.
const detectarPlaceholdersMensagem = (conteudo) => {
  const texto = String(conteudo || '');
  const regex = /\[([^[\]]+)\]/g;
  const vistos = new Set();
  const ordenados = [];
  let match = regex.exec(texto);
  while (match !== null) {
    const nome = match[1].trim();
    if (nome && !vistos.has(nome)) {
      vistos.add(nome);
      ordenados.push(nome);
    }
    match = regex.exec(texto);
  }
  return ordenados;
};

// Separa os placeholders encontrados em RECONHECIDOS (existem no catálogo oficial) e
// DESCONHECIDOS (texto arbitrário entre colchetes) — espelha MensagemService::analisarConteudo().
// São situações diferentes e nunca devem ser misturadas numa lista só.
const analisarPlaceholdersMensagem = (conteudo, catalogoNomes = []) => {
  const todos = detectarPlaceholdersMensagem(conteudo);
  const catalogoSet = new Set(Array.isArray(catalogoNomes) ? catalogoNomes : []);
  const reconhecidas = [];
  const desconhecidas = [];
  todos.forEach((nome) => {
    (catalogoSet.has(nome) ? reconhecidas : desconhecidas).push(nome);
  });
  return { reconhecidas, desconhecidas };
};

const renderizarPreviaMensagem = (conteudo, valores = {}, catalogoNomes = []) => {
  const { reconhecidas, desconhecidas } = analisarPlaceholdersMensagem(conteudo, catalogoNomes);
  let texto = String(conteudo || '');
  const pendentes = [];
  reconhecidas.forEach((nome) => {
    const valor = valores[nome];
    if (valor === undefined || valor === null || String(valor).trim() === '') {
      pendentes.push(nome);
      return;
    }
    texto = texto.split(`[${nome}]`).join(String(valor));
  });
  return { texto, placeholders: reconhecidas, pendentes, desconhecidas };
};

// Insere `placeholder` em `conteudo` na posição [inicio, fim) — substitui só o texto
// efetivamente selecionado (se houver), nunca o restante do conteúdo. Posições inválidas/ausentes
// (cursor nunca posicionado, foco perdido) caem para o final do texto — nunca apagam nada.
// Função pura (sem DOM) para ser testável isoladamente; initMensagemForm() aplica o resultado
// no <textarea> real (value + seleção do cursor).
const inserirPlaceholderNoTexto = (conteudo, inicio, fim, placeholder) => {
  const texto = String(conteudo || '');
  const valido = (n) => Number.isInteger(n) && n >= 0 && n <= texto.length;
  const from = valido(inicio) ? inicio : texto.length;
  const to = valido(fim) && fim >= from ? fim : from;
  const novoTexto = texto.slice(0, from) + placeholder + texto.slice(to);
  return { texto: novoTexto, cursor: from + placeholder.length };
};

const validateCollaboratorImportFile = (file) => {
  const fileName = String(file?.name || '').trim();
  if (!fileName) {
    return {
      ok: false,
      extension: '',
      fileName: '',
      error: 'Selecione um arquivo .xlsx ou .csv para iniciar a importacao.',
    };
  }

  const parts = fileName.split('.');
  const extension = parts.length > 1 ? parts.pop().toLowerCase() : '';
  if (!['xlsx', 'csv'].includes(extension)) {
    return {
      ok: false,
      extension,
      fileName,
      error: 'Formato invalido. Utilize um arquivo .xlsx ou .csv.',
    };
  }

  return {
    ok: true,
    extension,
    fileName,
    error: '',
  };
};

const summarizeCollaboratorImportResult = (payload = {}) => {
  const summary = payload.summary || {};
  const processed = Number(summary.processed || 0);
  const inserted = Number(summary.inserted || 0);
  const updated = Number(summary.updated || 0);
  const rejected = Number(summary.rejected || 0);
  const ignoredBlankRows = Number(summary.ignored_blank_rows || 0);
  const companyCatalogs = Number(summary.catalog_companies_created || 0);
  const roleCatalogs = Number(summary.catalog_roles_created || 0);
  const warnings = Array.isArray(payload.warnings) ? payload.warnings : [];
  const errors = Array.isArray(payload.errors) ? payload.errors : [];
  const rejectedRecords = Array.isArray(payload.rejected_records) ? payload.rejected_records : [];
  const message = String(payload.message || payload.error || '');
  const ok = !!payload.ok;
  const tone = ok ? ((rejected > 0 || warnings.length > 0) ? 'warning' : 'success') : 'error';
  const badge = ok ? 'Processado' : 'Falha';
  const details = [
    `Processados: ${processed}`,
    `Inseridos: ${inserted}`,
    `Atualizados: ${updated}`,
    `Rejeitados: ${rejected}`,
  ];

  if (ignoredBlankRows > 0) {
    details.push(`Linhas em branco ignoradas: ${ignoredBlankRows}`);
  }
  if (companyCatalogs > 0) {
    details.push(`Empresas criadas automaticamente: ${companyCatalogs}`);
  }
  if (roleCatalogs > 0) {
    details.push(`Cargos criados automaticamente: ${roleCatalogs}`);
  }
  warnings.slice(0, 3).forEach((warning) => details.push(`Aviso: ${warning}`));
  errors.slice(0, 3).forEach((error) => details.push(`Erro: ${error}`));
  rejectedRecords.slice(0, 3).forEach((item) => {
    const causes = Array.isArray(item.causes) ? item.causes.join('; ') : 'Registro rejeitado.';
    details.push(`Linha ${item.row_number || '?'}: ${causes}`);
  });
  if (ok) {
    details.push('Atualize a pagina para refletir os novos totais da listagem.');
  }

  return {
    tone,
    badge,
    title: 'Importacao de colaboradores',
    message: message || (ok ? 'Importacao concluida.' : 'Nao foi possivel concluir a importacao.'),
    details,
  };
};

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {
    resolveSolicitanteSetorState,
    resolveCentrosCustoParaSetor,
    resolveCargosParaSetor,
    resolveCargosComFallback,
    resolveCargosLocaisVaga,
    validateCollaboratorImportFile,
    summarizeCollaboratorImportResult,
    detectarPlaceholdersMensagem,
    analisarPlaceholdersMensagem,
    renderizarPreviaMensagem,
    inserirPlaceholderNoTexto,
  };
}

(() => {
  if (typeof document === 'undefined') {
    return;
  }
  const getMeta = (name) => {
    const el = document.querySelector(`meta[name="${name}"]`);
    return el ? el.getAttribute('content') || '' : '';
  };

  const base = getMeta('app-base').replace(/\/$/, '');
  const csrf = getMeta('csrf-token');

  const buildUrl = (path) => {
    if (!path.startsWith('/')) return base ? `${base}/${path}` : `/${path}`;
    return base ? `${base}${path}` : path;
  };

  const initAutoSubmit = () => {
    document.querySelectorAll('select[data-autosubmit="1"]').forEach((select) => {
      select.addEventListener('change', () => {
        if (select.form) {
          select.form.submit();
        }
      });
    });
  };

  const initConfirmations = () => {
    document.querySelectorAll('[data-confirm-message]').forEach((el) => {
      const handler = (ev) => {
        const msg = el.getAttribute('data-confirm-message') || 'Confirmar ação?';
        if (!window.confirm(msg)) {
          ev.preventDefault();
          ev.stopPropagation();
          return false;
        }
        return true;
      };

      if (el.tagName === 'FORM') {
        el.addEventListener('submit', handler);
      } else {
        el.addEventListener('click', handler);
      }
    });
  };

  const initAiAnalyze = () => {
    const btn = document.querySelector('[data-ai-analyze="1"]');
    if (!btn) return;
    btn.addEventListener('click', (ev) => {
      ev.preventDefault();
      window.alert('Funcionalidade de IA simulada: Candidato tem 85% de compatibilidade com a vaga.');
    });
  };

  const initKanban = () => {
    const columns = Array.from(document.querySelectorAll('[data-kanban-column="1"]'));
    if (columns.length === 0) return;
    // Somente visualização (permissão pipeline.visualizar sem admin/rh): não habilita arrastar; o backend já negaria o move.
    if (document.querySelector('[data-kanban-readonly="1"]')) return;

    const cards = Array.from(document.querySelectorAll('[data-kanban-card="1"]'));

    // Etapas cujo destino exige preenchimento de dados adicionais antes de confirmar a movimentação.
    // Mantido em sincronia com RecruitmentStageMetadataValidator (fonte de verdade no backend).
    const STAGE_FIELD_GROUPS = {
      'entrevista-rh': 'entrevista',
      'entrevista-gestor': 'entrevista',
      testes: 'testes',
      admissao: 'admissao',
      reprovado: 'reprovado',
      'banco-de-talentos': 'banco-de-talentos',
    };

    const FIELD_TO_DATASET_KEY = {
      interview_date: 'interviewDate',
      interview_time: 'interviewTime',
      interview_location: 'interviewLocation',
      interview_link: 'interviewLink',
      test_name: 'testName',
      deadline: 'deadline',
      admission_date: 'admissionDate',
      admission_notes: 'admissionNotes',
    };

    let draggedCard = null;
    let sourceColumn = null;

    const updateCounts = () => {
      columns.forEach((col) => {
        const counter = col.closest('[data-kanban-board-column="1"]')?.querySelector('[data-kanban-count="1"]');
        if (counter) {
          counter.textContent = String(col.querySelectorAll('[data-kanban-card="1"]').length);
        }
      });
    };

    const sendMove = async (candidaturaId, stageId, expectedCurrentStageId, metadata) => {
      const res = await fetch(buildUrl('/api/pipeline/move'), {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify({
          csrf,
          candidatura_id: candidaturaId,
          stage_id: stageId,
          expected_current_stage_id: expectedCurrentStageId,
          metadata: metadata || {},
        }),
      });

      let data = null;
      try {
        data = await res.json();
      } catch {
        data = null;
      }

      if (!res.ok || !data || !data.success) {
        throw new Error((data && data.error) || 'Falha ao mover');
      }
    };

    // Modal de confirmação contextual (uma etapa por vez, campos condicionais).
    const modal = document.querySelector('[data-stage-modal="1"]');
    const modalErrorBox = modal ? modal.querySelector('[data-stage-modal-error="1"]') : null;
    const modalErrorText = modal ? modal.querySelector('[data-stage-modal-error-text="1"]') : null;
    const modalCandidateName = modal ? modal.querySelector('[data-stage-modal-candidate-name="1"]') : null;
    const modalTargetName = modal ? modal.querySelector('[data-stage-modal-target-name="1"]') : null;
    const modalConfirmBtn = modal ? modal.querySelector('[data-stage-modal-confirm="1"]') : null;
    const modalCancelBtn = modal ? modal.querySelector('[data-stage-modal-cancel="1"]') : null;
    const modalGroups = modal ? Array.from(modal.querySelectorAll('[data-stage-modal-group]')) : [];
    let modalBusy = false;

    const setModalBusy = (busy) => {
      modalBusy = busy;
      if (modalConfirmBtn) {
        modalConfirmBtn.disabled = busy;
        modalConfirmBtn.classList.toggle('opacity-60', busy);
      }
    };

    const hideModalError = () => {
      if (modalErrorBox) modalErrorBox.classList.add('hidden');
    };

    const showModalError = (message) => {
      if (!modalErrorBox || !modalErrorText) return;
      modalErrorText.textContent = message;
      modalErrorBox.classList.remove('hidden');
    };

    const collectModalMetadata = (groupKey) => {
      const metadata = {};
      const group = modal.querySelector(`[data-stage-modal-group="${groupKey}"]`);
      if (!group) return metadata;
      group.querySelectorAll('[data-stage-modal-field]').forEach((field) => {
        const key = field.getAttribute('data-stage-modal-field');
        metadata[key] = field.type === 'checkbox' ? (field.checked ? '1' : '') : (field.value || '');
      });
      return metadata;
    };

    const prefillModal = (groupKey, card) => {
      const group = modal.querySelector(`[data-stage-modal-group="${groupKey}"]`);
      if (!group) return;
      group.querySelectorAll('[data-stage-modal-field]').forEach((field) => {
        const key = field.getAttribute('data-stage-modal-field');
        if (field.type === 'checkbox') {
          field.checked = false;
          return;
        }
        const datasetKey = FIELD_TO_DATASET_KEY[key];
        field.value = datasetKey ? (card.dataset[datasetKey] || '') : '';
      });
    };

    const openStageModal = (groupKey, card, col, stageId, candId, expectedCurrentStageId) => {
      if (!modal) {
        window.alert('Não foi possível abrir o formulário desta etapa.');
        return;
      }

      modalGroups.forEach((g) => g.classList.add('hidden'));
      const activeGroup = modal.querySelector(`[data-stage-modal-group="${groupKey}"]`);
      if (activeGroup) activeGroup.classList.remove('hidden');
      hideModalError();
      if (modalCandidateName) modalCandidateName.textContent = card.getAttribute('data-cand-name') || '';
      if (modalTargetName) {
        // O <h3> com o nome da etapa fica no card do cabeçalho da coluna (elemento irmão de
        // [data-kanban-column]), não dentro dele — por isso a busca sobe até o container comum.
        const stageLabel = col.closest('[data-kanban-board-column="1"]')?.querySelector('h3');
        modalTargetName.textContent = stageLabel ? stageLabel.textContent.trim() : '';
      }
      prefillModal(groupKey, card);
      setModalBusy(false);
      modal.classList.remove('hidden');

      const onCancel = () => {
        // O cartão nunca saiu da coluna de origem — não há nada a reverter visualmente.
        modal.classList.add('hidden');
        detachHandlers();
      };

      const onConfirm = async () => {
        if (modalBusy) return; // trava duplo clique/duplo envio
        const metadata = collectModalMetadata(groupKey);
        setModalBusy(true);
        try {
          await sendMove(candId, stageId, expectedCurrentStageId, metadata);
          modal.classList.add('hidden');
          detachHandlers();
          col.appendChild(card);
          updateCounts();
        } catch (err) {
          setModalBusy(false);
          showModalError((err && err.message) || 'Falha ao mover candidato.');
        }
      };

      const detachHandlers = () => {
        if (modalConfirmBtn) modalConfirmBtn.removeEventListener('click', onConfirm);
        if (modalCancelBtn) modalCancelBtn.removeEventListener('click', onCancel);
      };

      if (modalConfirmBtn) modalConfirmBtn.addEventListener('click', onConfirm);
      if (modalCancelBtn) modalCancelBtn.addEventListener('click', onCancel);
    };

    cards.forEach((card) => {
      card.setAttribute('draggable', 'true');

      card.addEventListener('dragstart', (ev) => {
        draggedCard = card;
        sourceColumn = card.closest('[data-kanban-column="1"]');
        card.classList.add('opacity-50');
        const candId = card.getAttribute('data-cand-id') || '';
        ev.dataTransfer?.setData('text/plain', candId);
        if (ev.dataTransfer) {
          ev.dataTransfer.effectAllowed = 'move';
        }
      });

      card.addEventListener('dragend', () => {
        card.classList.remove('opacity-50');
        columns.forEach((c) => c.classList.remove('bg-gray-200'));
        draggedCard = null;
        sourceColumn = null;
      });
    });

    columns.forEach((col) => {
      col.addEventListener('dragover', (ev) => {
        ev.preventDefault();
        col.classList.add('bg-gray-200');
      });

      col.addEventListener('dragleave', (ev) => {
        if (ev.target === col) {
          col.classList.remove('bg-gray-200');
        }
      });

      col.addEventListener('drop', async (ev) => {
        ev.preventDefault();
        col.classList.remove('bg-gray-200');

        const stageId = parseInt(col.getAttribute('data-stage-id') || '0', 10);
        const stageSlug = col.getAttribute('data-stage-slug') || '';
        const candId = (ev.dataTransfer?.getData('text/plain') || '').trim() || (draggedCard?.getAttribute('data-cand-id') || '').trim();

        // Captura em variáveis locais antes de qualquer await: o navegador dispara "dragend"
        // (que zera draggedCard/sourceColumn) assim que este handler assíncrono cede o controle,
        // independentemente de quanto tempo o modal fica aberto aguardando o usuário.
        const card = draggedCard;
        const originColumn = sourceColumn;

        if (!card || !stageId || !candId || originColumn === col) {
          return;
        }

        const expectedCurrentStageId = parseInt(originColumn?.getAttribute('data-stage-id') || '0', 10) || null;
        const groupKey = STAGE_FIELD_GROUPS[stageSlug];

        if (!groupKey) {
          // Etapa sem formulário obrigatório: comportamento direto (nova-inscricao, triagem-rh, aprovado...).
          col.appendChild(card);
          updateCounts();
          try {
            await sendMove(candId, stageId, expectedCurrentStageId, {});
          } catch (err) {
            originColumn.appendChild(card);
            updateCounts();
            window.alert((err && err.message) || 'Falha ao mover candidato.');
          }
          return;
        }

        // Etapa com formulário obrigatório: NÃO move visualmente ainda — abre o modal contextual.
        // O cartão só entra na coluna de destino após confirmação bem-sucedida do backend.
        openStageModal(groupKey, card, col, stageId, candId, expectedCurrentStageId);
      });
    });

    updateCounts();

    const board = document.querySelector('.overflow-x-auto');
    if (board) {
      board.classList.add('snap-x');
      columns.forEach((col) => col.classList.add('snap-start'));
    }
  };

  // Kanban de Solicitações de Vaga (situação operacional da vaga) — independente do Kanban de
  // candidatos acima (initKanban). Mesmo padrão visual/de eventos, endpoint e payload próprios;
  // não compartilha seletores nem estado com initKanban para não arriscar regressão ali.
  const initSolicitacaoVagaKanban = () => {
    const columns = Array.from(document.querySelectorAll('[data-sv-kanban-column="1"]'));
    if (columns.length === 0) return;

    const cards = Array.from(document.querySelectorAll('[data-sv-kanban-card="1"]'));
    let draggedCard = null;
    let sourceColumn = null;

    const updateCounts = () => {
      columns.forEach((col) => {
        const counter = col.closest('[data-sv-kanban-board-column="1"]')?.querySelector('[data-sv-kanban-count="1"]');
        if (counter) {
          counter.textContent = String(col.querySelectorAll('[data-sv-kanban-card="1"]').length);
        }
      });
    };

    const sendMove = async (solicitacaoId, stageId, expectedCurrentStageId, metadata) => {
      const res = await fetch(buildUrl('/api/solicitacoes-vaga/move'), {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify({
          csrf,
          solicitacao_id: solicitacaoId,
          stage_id: stageId,
          expected_current_stage_id: expectedCurrentStageId,
          metadata: metadata || {},
        }),
      });

      let data = null;
      try {
        data = await res.json();
      } catch {
        data = null;
      }

      if (!res.ok || !data || !data.success) {
        throw new Error((data && data.error) || 'Falha ao mover solicitação');
      }
    };

    const modal = document.querySelector('[data-sv-stage-modal="1"]');
    const modalErrorBox = modal ? modal.querySelector('[data-sv-stage-modal-error="1"]') : null;
    const modalErrorText = modal ? modal.querySelector('[data-sv-stage-modal-error-text="1"]') : null;
    const modalCargo = modal ? modal.querySelector('[data-sv-stage-modal-cargo="1"]') : null;
    const modalConfirmBtn = modal ? modal.querySelector('[data-sv-stage-modal-confirm="1"]') : null;
    const modalCancelBtn = modal ? modal.querySelector('[data-sv-stage-modal-cancel="1"]') : null;
    const modalFields = modal ? Array.from(modal.querySelectorAll('[data-sv-stage-modal-field]')) : [];
    let modalBusy = false;

    const setModalBusy = (busy) => {
      modalBusy = busy;
      if (modalConfirmBtn) {
        modalConfirmBtn.disabled = busy;
        modalConfirmBtn.classList.toggle('opacity-60', busy);
      }
    };

    const hideModalError = () => {
      if (modalErrorBox) modalErrorBox.classList.add('hidden');
    };

    const showModalError = (message) => {
      if (!modalErrorBox || !modalErrorText) return;
      modalErrorText.textContent = message;
      modalErrorBox.classList.remove('hidden');
    };

    const collectModalMetadata = () => {
      const metadata = {};
      modalFields.forEach((field) => {
        metadata[field.getAttribute('data-sv-stage-modal-field')] = field.value || '';
      });
      return metadata;
    };

    const openCancelModal = (card, col, stageId, solId, expectedCurrentStageId) => {
      if (!modal) {
        window.alert('Não foi possível abrir o formulário de cancelamento.');
        return;
      }

      hideModalError();
      modalFields.forEach((field) => { field.value = ''; });
      if (modalCargo) modalCargo.textContent = card.querySelector('h4')?.textContent?.trim() || '';
      setModalBusy(false);
      modal.classList.remove('hidden');

      const onCancel = () => {
        modal.classList.add('hidden');
        detachHandlers();
      };

      const onConfirm = async () => {
        if (modalBusy) return;
        const metadata = collectModalMetadata();
        if (!metadata.motivo_cancelamento || !metadata.motivo_cancelamento.trim()) {
          showModalError('Informe o motivo do cancelamento.');
          return;
        }
        setModalBusy(true);
        try {
          await sendMove(solId, stageId, expectedCurrentStageId, metadata);
          modal.classList.add('hidden');
          detachHandlers();
          col.appendChild(card);
          updateCounts();
        } catch (err) {
          setModalBusy(false);
          showModalError((err && err.message) || 'Falha ao cancelar a solicitação.');
        }
      };

      const detachHandlers = () => {
        if (modalConfirmBtn) modalConfirmBtn.removeEventListener('click', onConfirm);
        if (modalCancelBtn) modalCancelBtn.removeEventListener('click', onCancel);
      };

      if (modalConfirmBtn) modalConfirmBtn.addEventListener('click', onConfirm);
      if (modalCancelBtn) modalCancelBtn.addEventListener('click', onCancel);
    };

    cards.forEach((card) => {
      card.addEventListener('dragstart', () => {
        draggedCard = card;
        sourceColumn = card.closest('[data-sv-kanban-column="1"]');
        card.classList.add('opacity-50');
      });

      card.addEventListener('dragend', () => {
        card.classList.remove('opacity-50');
        columns.forEach((c) => c.classList.remove('bg-gray-200'));
        draggedCard = null;
        sourceColumn = null;
      });
    });

    columns.forEach((col) => {
      col.addEventListener('dragover', (ev) => {
        ev.preventDefault();
        col.classList.add('bg-gray-200');
      });

      col.addEventListener('dragleave', (ev) => {
        if (ev.target === col) {
          col.classList.remove('bg-gray-200');
        }
      });

      col.addEventListener('drop', async (ev) => {
        ev.preventDefault();
        col.classList.remove('bg-gray-200');

        const stageId = parseInt(col.getAttribute('data-stage-id') || '0', 10);
        const stageSlug = col.getAttribute('data-stage-slug') || '';

        const card = draggedCard;
        const originColumn = sourceColumn;
        const solId = card ? parseInt(card.getAttribute('data-sol-id') || '0', 10) : 0;

        if (!card || !stageId || !solId || originColumn === col) {
          return;
        }

        const expectedCurrentStageId = parseInt(originColumn?.getAttribute('data-stage-id') || '0', 10) || null;

        if (stageSlug === 'cancelada') {
          // Cancelamento sempre exige motivo — não move visualmente até confirmar no modal.
          openCancelModal(card, col, stageId, solId, expectedCurrentStageId);
          return;
        }

        if (stageSlug === 'fechada') {
          if (!window.confirm('Confirma o fechamento desta solicitação de vaga?')) {
            return;
          }
        }

        col.appendChild(card);
        updateCounts();
        try {
          await sendMove(solId, stageId, expectedCurrentStageId, {});
        } catch (err) {
          originColumn.appendChild(card);
          updateCounts();
          window.alert((err && err.message) || 'Falha ao mover a solicitação.');
        }
      });
    });

    updateCounts();
  };

  const initInputMasks = () => {
    document.querySelectorAll('[data-mask-date="1"]').forEach((input) => {
      input.addEventListener('input', () => {
        const digits = input.value.replace(/\D/g, '').slice(0, 8);
        const parts = [];
        if (digits.length > 0) parts.push(digits.slice(0, 2));
        if (digits.length > 2) parts.push(digits.slice(2, 4));
        if (digits.length > 4) parts.push(digits.slice(4, 8));
        input.value = parts.join('/');
      });
    });

    document.querySelectorAll('[data-mask-money="1"]').forEach((input) => {
      input.addEventListener('input', () => {
        const digits = input.value.replace(/\D/g, '');
        if (!digits) {
          input.value = '';
          return;
        }
        const cents = parseInt(digits, 10) / 100;
        input.value = new Intl.NumberFormat('pt-BR', {
          style: 'currency',
          currency: 'BRL',
          minimumFractionDigits: 2,
        }).format(Number.isFinite(cents) ? cents : 0);
      });
    });
  };

  const initCollaboratorImport = () => {
    const root = document.querySelector('[data-colaboradores-import="1"]');
    if (!root) return;

    const trigger = root.querySelector('[data-colaboradores-import-trigger="1"]');
    const defaultIcon = root.querySelector('[data-colaboradores-import-icon-default="1"]');
    const loadingIcon = root.querySelector('[data-colaboradores-import-icon-loading="1"]');
    const input = root.querySelector('[data-colaboradores-import-input="1"]');
    const csrfInput = root.querySelector('[data-colaboradores-import-csrf="1"]');
    const feedback = document.querySelector('[data-colaboradores-import-feedback="1"]');
    const feedbackTitle = feedback?.querySelector('[data-colaboradores-import-feedback-title="1"]');
    const feedbackMessage = feedback?.querySelector('[data-colaboradores-import-feedback-message="1"]');
    const feedbackBadge = feedback?.querySelector('[data-colaboradores-import-feedback-badge="1"]');
    const feedbackList = feedback?.querySelector('[data-colaboradores-import-feedback-list="1"]');
    const endpoint = root.getAttribute('data-import-endpoint') || buildUrl('/admin/colaboradores/importar');

    if (!trigger || !input || !feedback || !feedbackTitle || !feedbackMessage || !feedbackBadge || !feedbackList) {
      return;
    }

    const renderFeedback = (payload) => {
      const model = summarizeCollaboratorImportResult(payload);
      feedback.classList.remove('hidden', 'border-green-200', 'bg-green-50', 'text-green-700', 'border-amber-200', 'bg-amber-50', 'text-amber-800', 'border-red-200', 'bg-red-50', 'text-red-700');
      feedbackBadge.classList.remove('bg-green-100', 'text-green-700', 'bg-amber-100', 'text-amber-800', 'bg-red-100', 'text-red-700');

      if (model.tone === 'success') {
        feedback.classList.add('border-green-200', 'bg-green-50', 'text-green-700');
        feedbackBadge.classList.add('bg-green-100', 'text-green-700');
      } else if (model.tone === 'warning') {
        feedback.classList.add('border-amber-200', 'bg-amber-50', 'text-amber-800');
        feedbackBadge.classList.add('bg-amber-100', 'text-amber-800');
      } else {
        feedback.classList.add('border-red-200', 'bg-red-50', 'text-red-700');
        feedbackBadge.classList.add('bg-red-100', 'text-red-700');
      }

      feedbackTitle.textContent = model.title;
      feedbackMessage.textContent = model.message;
      feedbackBadge.textContent = model.badge;
      feedbackList.innerHTML = '';
      model.details.forEach((detail) => {
        const item = document.createElement('li');
        item.textContent = detail;
        feedbackList.appendChild(item);
      });
    };

    const setLoading = (loading, fileName = '') => {
      trigger.disabled = loading;
      input.disabled = loading;
      trigger.setAttribute('aria-busy', loading ? 'true' : 'false');
      trigger.setAttribute('aria-label', loading ? `Importando ${fileName || 'arquivo selecionado'}` : 'Importar colaboradores');
      trigger.setAttribute('title', loading ? `Importando ${fileName || 'arquivo selecionado'}` : 'Importar colaboradores');
      if (defaultIcon) {
        defaultIcon.classList.toggle('hidden', loading);
      }
      if (loadingIcon) {
        loadingIcon.classList.toggle('hidden', !loading);
      }
    };

    trigger.addEventListener('click', () => {
      if (!trigger.disabled) {
        input.click();
      }
    });

    input.addEventListener('change', async () => {
      const file = input.files && input.files[0] ? input.files[0] : null;
      if (!file) {
        return;
      }

      const fileState = validateCollaboratorImportFile(file);
      if (!fileState.ok) {
        renderFeedback({ ok: false, error: fileState.error, errors: [fileState.error] });
        input.value = '';
        return;
      }

      setLoading(true, fileState.fileName);
      const formData = new FormData();
      formData.append('csrf', csrfInput?.value || csrf || '');
      formData.append('import_file', file);

      try {
        const response = await fetch(endpoint, {
          method: 'POST',
          headers: {
            'X-Requested-With': 'XMLHttpRequest',
          },
          body: formData,
        });

        let payload = null;
        try {
          payload = await response.json();
        } catch {
          payload = null;
        }

        if (!payload) {
          renderFeedback({
            ok: false,
            error: 'Falha ao comunicar com a API de importacao. Tente novamente.',
            errors: ['Resposta invalida recebida do servidor.'],
          });
          return;
        }

        renderFeedback(payload);
      } catch {
        renderFeedback({
          ok: false,
          error: 'Falha ao comunicar com a API de importacao. Tente novamente.',
          errors: ['Nao foi possivel concluir a requisicao de upload/importacao.'],
        });
      } finally {
        setLoading(false);
        input.value = '';
      }
    });
  };

  // Seletor pesquisável do colaborador substituído (Solicitação de Vaga): usado na criação e na retificação pelo RH.
  const ROTULOS_DATA_SAIDA = { DESLIGADO: 'Data de desligamento', ATIVO: 'Data prevista de desligamento', TRANSFERIDO: 'Data de transferência' };
  const criarSeletorSubstituido = ({ select, busca, info, nota, data, setor, rotuloData, motivos }) => {
    let seq = 0;
    let timer = null;
    const atualizarNota = () => {
      if (!nota) return;
      const transferido = select?.selectedOptions[0]?.getAttribute('data-situacao') === 'TRANSFERIDO';
      nota.classList.toggle('hidden', !transferido);
      nota.textContent = transferido ? 'Situação: Transferido. A saída é por transferência, não por desligamento — informe a data prevista da saída do Setor.' : '';
    };
    let motivoAutomatico = false;
    const situacaoAtual = () => select?.selectedOptions[0]?.getAttribute('data-situacao') || '';
    // O rótulo da data e o motivo da saída acompanham a situação do contrato escolhido (nada da seleção anterior sobrevive).
    const aplicarSituacao = () => {
      const situacao = situacaoAtual();
      if (rotuloData) rotuloData.textContent = ROTULOS_DATA_SAIDA[situacao] || 'Data de desligamento';
      if (!motivos || motivos.length === 0) return;
      const fixo = situacao === 'DESLIGADO' ? 'desligamento' : (situacao === 'TRANSFERIDO' ? 'transferencia' : '');
      const eraAutomatico = motivoAutomatico;
      motivoAutomatico = fixo !== '';
      motivos.forEach((r) => {
        if (fixo) {
          r.disabled = r.value !== fixo;
          r.checked = r.value === fixo;
        } else {
          if (eraAutomatico) r.checked = false; // a marcação veio da situação anterior (não de uma escolha do usuário)
          r.disabled = false;
        }
        r.closest('label')?.classList.toggle('is-disabled', r.disabled);
      });
      (Array.from(motivos).find((r) => r.checked) || motivos[0]).dispatchEvent(new Event('change', { bubbles: true }));
    };
    const aplicarData = () => {
      atualizarNota();
      aplicarSituacao();
      if (!select || !data) return;
      const demissao = select.selectedOptions[0]?.getAttribute('data-demissao-br') || '';
      if (demissao) {
        data.value = demissao;
        data.readOnly = true;
        data.dataset.auto = '1';
      } else {
        data.readOnly = false;
        if (data.dataset.auto === '1') data.value = '';
        data.dataset.auto = '0';
      }
    };
    const limpar = () => {
      if (!select) return;
      seq += 1; // descarta respostas em andamento
      select.innerHTML = '';
      select.appendChild(new Option('Selecione', ''));
      select.value = '';
      if (busca) busca.value = '';
      if (info) info.textContent = '';
      if (data) {
        data.readOnly = false;
        data.value = '';
        data.dataset.auto = '0';
      }
      motivoAutomatico = false;
      if (motivos) motivos.forEach((r) => { r.disabled = false; r.checked = false; r.closest('label')?.classList.remove('is-disabled'); });
      atualizarNota();
      aplicarSituacao();
    };
    const rotulo = (i) => `${i.nome} · Matrícula ${i.matricula || '—'} · ${i.cargo || 'Cargo não informado'} · ${i.situacao_rotulo}`;
    const carregar = () => {
      if (!select || select.disabled) return;
      const setorId = String(setor() || '');
      const atual = select.value;
      const atualOpt = select.selectedOptions[0];
      if (!setorId) {
        select.innerHTML = '';
        select.appendChild(new Option('Selecione o Setor da vaga primeiro', ''));
        if (info) info.textContent = '';
        return;
      }
      const minha = ++seq;
      const q = busca ? busca.value.trim() : '';
      fetch(buildUrl(`/admin/solicitacoes-vaga/substituicao/colaboradores?setor_id=${encodeURIComponent(setorId)}&q=${encodeURIComponent(q)}`), { credentials: 'same-origin' })
        .then((r) => r.json().then((d) => ({ ok: r.ok, d })))
        .then((x) => {
          if (minha !== seq) return;
          if (!x.ok || !x.d || !x.d.ok) throw new Error('falha');
          select.innerHTML = '';
          select.appendChild(new Option('Selecione', ''));
          let achouAtual = false;
          x.d.itens.forEach((i) => {
            const opt = new Option(rotulo(i), String(i.metadados_id));
            opt.setAttribute('data-demissao-br', i.demissao_br || '');
            opt.setAttribute('data-situacao', i.situacao || '');
            if (String(i.metadados_id) === atual) { opt.selected = true; achouAtual = true; }
            select.appendChild(opt);
          });
          if (atual && !achouAtual && atualOpt) { // mantém a escolha já feita mesmo que a busca atual não a mostre
            const manter = new Option(atualOpt.textContent, atual);
            manter.setAttribute('data-demissao-br', atualOpt.getAttribute('data-demissao-br') || '');
            manter.setAttribute('data-situacao', atualOpt.getAttribute('data-situacao') || '');
            manter.selected = true;
            select.appendChild(manter);
          }
          if (!atual) select.value = ''; // nunca seleciona o primeiro registro
          if (info) {
            info.textContent = x.d.setor_sem_codigo
              ? 'Este Setor ainda não possui vínculo oficial com o METADADOS; procure o RH.'
              : (x.d.itens.length === 0 ? 'Nenhum colaborador encontrado neste Setor.' : (x.d.total > x.d.itens.length ? `Mostrando ${x.d.itens.length} de ${x.d.total}. Refine a pesquisa por nome ou matrícula.` : `${x.d.itens.length} colaborador(es) neste Setor.`));
          }
          atualizarNota();
        })
        .catch(() => {
          if (minha === seq && info) info.textContent = 'Não foi possível carregar os colaboradores agora. Tente novamente em instantes.';
        });
    };
    if (select && busca) {
      busca.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(carregar, 300); });
      select.addEventListener('change', aplicarData);
    }
    return { limpar, carregar };
  };

  const initCorrecaoSubstituidoForm = () => {
    const secao = document.querySelector('[data-solicitacao-correcao-substituido="1"]');
    if (!secao) return;
    const select = secao.querySelector('[data-solicitacao-substituido="1"]');
    const seletor = criarSeletorSubstituido({
      select,
      busca: secao.querySelector('[data-solicitacao-substituido-busca="1"]'),
      info: secao.querySelector('[data-solicitacao-substituido-info="1"]'),
      nota: secao.querySelector('[data-solicitacao-substituido-nota="1"]'),
      data: secao.querySelector('[data-solicitacao-data-desligamento="1"]'),
      rotuloData: secao.querySelector('[data-solicitacao-data-rotulo="1"]'),
      motivos: secao.querySelectorAll('[data-solicitacao-motivo-saida="1"]'),
      setor: () => secao.getAttribute('data-setor-id') || '',
    });
    const outrosCampo = secao.querySelector('[data-solicitacao-motivo-outros="1"]');
    secao.querySelectorAll('[data-solicitacao-motivo-saida="1"]').forEach((r) => r.addEventListener('change', () => {
      const outros = secao.querySelector('[data-solicitacao-motivo-saida="1"]:checked')?.value === 'outros';
      if (outrosCampo) { outrosCampo.classList.toggle('hidden', !outros); if (!outros) outrosCampo.value = ''; }
    }));
    const detalhes = secao.querySelector('details');
    let carregado = false;
    const abrir = () => { if (!carregado) { carregado = true; seletor.carregar(); } };
    if (detalhes) detalhes.addEventListener('toggle', () => { if (detalhes.open) abrir(); });
    if (window.location.hash === '#correcao-substituido' && detalhes) { detalhes.open = true; abrir(); }
  };

  const initSolicitacaoVagaForm = () => {
    const root = document.querySelector('[data-solicitacao-vaga-form="1"]');
    const payloadNode = document.querySelector('[data-solicitacao-payload="1"]');
    if (!root) return;

    const form = root.querySelector('form[data-solicitacao-form-element="1"]');
    const solicitanteSelect = root.querySelector('[data-solicitacao-solicitante="1"]');
    const cargoSolicitanteLabel = root.querySelector('[data-solicitacao-cargo-solicitante="1"]');
    const setorSelect = root.querySelector('[data-solicitacao-setor="1"]');
    const setorBloqueioWrap = root.querySelector('[data-solicitacao-setor-bloqueio="1"]');
    const cargoSelect = root.querySelector('[data-solicitacao-cargo="1"]');
    const cargoBloqueioWrap = root.querySelector('[data-solicitacao-cargo-bloqueio="1"]');
    const cargoFallbackAvisoWrap = root.querySelector('[data-solicitacao-cargo-fallback-aviso="1"]');
    const gestorSelect = root.querySelector('[data-solicitacao-gestor="1"]');
    const aprovadorLabel = root.querySelector('[data-solicitacao-aprovador-label="1"]');
    const centroSelect = root.querySelector('[data-solicitacao-centro-custo="1"]');
    const centroLabel = root.querySelector('[data-solicitacao-centro-label="1"]');
    const centroVazioMsg = root.querySelector('[data-solicitacao-centro-vazio="1"]');
    const faixaLabel = root.querySelector('[data-solicitacao-faixa-label="1"]');
    const maquinaWrap = root.querySelector('[data-solicitacao-maquina-wrap="1"]');
    const maquinaInput = root.querySelector('[data-solicitacao-maquina-input="1"]');
    const substituicaoWrap = root.querySelector('[data-solicitacao-substituicao-wrap="1"]');
    const justificativaWrap = root.querySelector('[data-solicitacao-justificativa-wrap="1"]');
    const justificativaInput = root.querySelector('[data-solicitacao-justificativa="1"]');
    const motivoOutrosWrap = root.querySelector('[data-solicitacao-motivo-outros-wrap="1"]');
    const motivoOutrosInput = root.querySelector('[data-solicitacao-motivo-outros="1"]');
    const beneficioWrap = root.querySelector('[data-solicitacao-beneficios-wrap="1"]');
    // gestorSelect é opcional (só aparece para RH/Admin) — não bloquear o form por ele.
    if (!payloadNode || !cargoSelect || !setorSelect) {
      return;
    }

    let payload = null;
    try {
      payload = JSON.parse(payloadNode.textContent || '{}');
    } catch {
      payload = null;
    }
    if (!payload) return;

    let cargosAtuais = [];
    const gestores = Array.isArray(payload.gestores) ? payload.gestores : [];
    const beneficiosByCargo = payload.beneficios_by_cargo || {};
    // Fallback administrativo (correção 2026-09-14, §3): fixo por carregamento de página — depende
    // do ATOR autenticado, nunca do solicitante escolhido, então não muda ao trocar de solicitante.
    const podeFallbackCargoAdministrativo = !!payload.pode_fallback_cargo_administrativo;
    const cargosFallbackAdministrativo = Array.isArray(payload.cargos_fallback_administrativo) ? payload.cargos_fallback_administrativo : [];
    const contextoVazio = { usuario_id: 0, nome: null, cargo_rotulo: null, setores: [], centros_custo_by_setor: {}, bloqueado_sem_setor: true };
    let contexto = payload.solicitante_contexto && typeof payload.solicitante_contexto === 'object' ? payload.solicitante_contexto : contextoVazio;
    const setorValueInicial = String(setorSelect.value || '');

    const renderOptions = (select, items, selectedValue, labelBuilder, options = {}) => {
      if (!select) return;
      const previous = String(selectedValue || '');
      const emptyLabel = options.emptyLabel || 'Selecione';
      const keepPlaceholderEnabled = !!options.keepPlaceholderEnabled;
      const fragment = document.createDocumentFragment();
      const first = document.createElement('option');
      first.value = '';
      first.textContent = emptyLabel;
      if (!keepPlaceholderEnabled) {
        first.disabled = !!options.disablePlaceholder;
      }
      fragment.appendChild(first);

      items.forEach((item) => {
        const option = document.createElement('option');
        option.value = String(item.id ?? item.colaborador_id ?? '');
        option.textContent = labelBuilder(item);
        if (String(option.value) === previous) {
          option.selected = true;
        }
        fragment.appendChild(option);
      });

      select.innerHTML = '';
      select.appendChild(fragment);
      if (previous && !Array.from(select.options).some((option) => option.value === previous)) {
        select.value = '';
      }
    };

    const toggleBooleanSection = (wrap, input, enabled) => {
      if (!wrap || !input) return;
      wrap.classList.toggle('hidden', !enabled);
      input.disabled = !enabled;
      if (!enabled) {
        input.value = '';
      }
    };

    const toggleFieldset = (wrap, enabled) => {
      if (!wrap) return;
      wrap.classList.toggle('hidden', !enabled);
      wrap.querySelectorAll('input, select, textarea').forEach((field) => {
        if (!field.hasAttribute('data-preserve-disabled')) {
          field.disabled = !enabled;
        }
        if (!enabled && (field.type === 'radio' || field.type === 'checkbox')) {
          field.checked = false;
        }
        if (!enabled && field.tagName !== 'SELECT' && field.type !== 'radio' && field.type !== 'checkbox') {
          field.value = '';
        }
      });
    };

    const updateBenefits = () => {
      if (!beneficioWrap) return;
      const cargoId = cargoSelect.value;
      const allowed = new Set(((beneficiosByCargo[cargoId] || []).map((item) => String(item.id))));
      beneficioWrap.querySelectorAll('[data-beneficio-item="1"]').forEach((item) => {
        const checkbox = item.querySelector('[data-beneficio-id]');
        if (!checkbox) return;
        const enabled = allowed.size === 0 || allowed.has(String(checkbox.value));
        item.classList.toggle('hidden', !enabled);
        checkbox.disabled = !enabled;
        if (!enabled) checkbox.checked = false;
      });
    };

    // Cargo agora é restrito ao Setor pela matriz oficial (cargo_setores_metadados) — a lista
    // disponível é sempre a do Setor atualmente selecionado (cargosAtuais), nunca um catálogo
    // global de Cargos.
    const updateMachineRequirement = () => {
      const selectedCargo = cargosAtuais.find((item) => String(item.id) === String(cargoSelect.value));
      const requiresMachine = !!selectedCargo?.requires_machine_description;
      toggleBooleanSection(maquinaWrap, maquinaInput, requiresMachine);
      if (faixaLabel) {
        if (selectedCargo && Number(selectedCargo.salario_max || 0) > 0) {
          faixaLabel.textContent = `Faixa salarial de referência: ${new Intl.NumberFormat('pt-BR', {
            style: 'currency',
            currency: 'BRL',
          }).format(Number(selectedCargo.salario_min || 0))} a ${new Intl.NumberFormat('pt-BR', {
            style: 'currency',
            currency: 'BRL',
          }).format(Number(selectedCargo.salario_max || 0))}`;
        } else {
          faixaLabel.textContent = '';
        }
      }
      updateBenefits();
    };

    // Centro de Custo depende só do Setor resolvido (nunca do Cargo): opcional quando o Setor não
    // tem nenhum cadastrado, obrigatório e restrito àquele Setor quando tiver.
    const renderCentroOptions = (setorId) => {
      if (!centroSelect) return;
      const lista = resolveCentrosCustoParaSetor(contexto.centros_custo_by_setor, setorId);
      if (lista.length === 0) {
        centroSelect.innerHTML = '<option value="">Selecione</option>';
        centroSelect.classList.add('hidden');
        centroSelect.required = false;
        centroSelect.value = '';
        if (centroVazioMsg) centroVazioMsg.hidden = false;
        if (centroLabel) centroLabel.textContent = 'Centro de custo';
        return;
      }
      if (centroVazioMsg) centroVazioMsg.hidden = true;
      if (centroLabel) centroLabel.textContent = 'Centro de custo *';
      centroSelect.classList.remove('hidden');
      centroSelect.required = true;
      renderOptions(centroSelect, lista, centroSelect.value, (item) => `${item.codigo} - ${item.nome}`);
    };

    // Cargo depende do Setor pela matriz oficial (cargo_setores_metadados). Setor sem nenhuma
    // relação: fallback administrativo (§3) libera o catálogo completo de Cargos oficiais só para
    // Admin/RH/supervisor master ATOR (nunca cria vínculo); usuário comum continua bloqueado.
    const renderCargoOptions = (setorId) => {
      if (!cargoSelect) return;
      const resolvido = resolveCargosComFallback(contexto.cargos_por_setor, setorId, podeFallbackCargoAdministrativo, cargosFallbackAdministrativo, contexto.setores_sem_matriz_oficial);
      cargosAtuais = resolvido.cargos;
      if (cargosAtuais.length === 0) {
        cargoSelect.innerHTML = '<option value="">Selecione</option>';
        cargoSelect.classList.add('hidden');
        cargoSelect.required = false;
        cargoSelect.disabled = true;
        cargoSelect.value = '';
        if (cargoBloqueioWrap) cargoBloqueioWrap.classList.remove('hidden');
        if (cargoFallbackAvisoWrap) cargoFallbackAvisoWrap.classList.add('hidden');
        updateMachineRequirement();
        return;
      }
      if (cargoBloqueioWrap) cargoBloqueioWrap.classList.add('hidden');
      if (cargoFallbackAvisoWrap) cargoFallbackAvisoWrap.classList.toggle('hidden', !resolvido.usaFallback);
      cargoSelect.classList.remove('hidden');
      cargoSelect.required = true;
      cargoSelect.disabled = false;
      renderOptions(cargoSelect, cargosAtuais, cargoSelect.value, (item) => item.nome);
      updateMachineRequirement();
    };

    // Setor vem do contexto de Setores do Usuário SOLICITANTE (usuario_setores) — nunca de uma
    // lista global. 0 -> bloqueia; 1 -> automático; vários -> o usuário escolhe entre os seus.
    const renderSetorOptions = (preferredValue = '') => {
      const estado = resolveSolicitanteSetorState(contexto.setores);
      if (setorBloqueioWrap) setorBloqueioWrap.classList.toggle('hidden', !estado.bloqueado);
      setorSelect.disabled = estado.bloqueado;

      if (estado.bloqueado) {
        setorSelect.innerHTML = '<option value="">Nenhum Setor configurado</option>';
        renderCentroOptions('');
        renderCargoOptions('');
        return;
      }

      if (estado.opcoes.length === 1) {
        setorSelect.innerHTML = '';
        const unico = document.createElement('option');
        unico.value = String(estado.opcoes[0].id);
        unico.textContent = estado.opcoes[0].nome;
        unico.selected = true;
        setorSelect.appendChild(unico);
      } else {
        const previous = String(preferredValue || setorSelect.value || '');
        renderOptions(
          setorSelect,
          estado.opcoes,
          estado.opcoes.some((item) => String(item.id) === previous) ? previous : '',
          (item) => `${item.nome}${item.principal ? ' — principal' : ''}`
        );
      }
      renderCentroOptions(setorSelect.value);
      renderCargoOptions(setorSelect.value);
    };

    const updateGestorOptions = () => {
      // Gestor solicitante (legado) continua filtrado pelo Setor DA VAGA já escolhido — não
      // depende do contexto do solicitante, só do valor atual do select de Setor.
      if (!gestorSelect) return;
      const setorId = String(setorSelect.value || '');
      renderOptions(
        gestorSelect,
        gestores.filter((item) => String(item.setor_id) === setorId),
        gestorSelect.value,
        (item) => `${item.nome} - ${item.cargo_nome}`
      );
    };

    const aplicarContexto = (novoContexto) => {
      contexto = novoContexto && typeof novoContexto === 'object' ? novoContexto : contextoVazio;
      if (cargoSolicitanteLabel) {
        cargoSolicitanteLabel.textContent = contexto.cargo_rotulo ? `Cargo do solicitante: ${contexto.cargo_rotulo}` : '';
      }
      if (aprovadorLabel) {
        if (contexto.aprovador_nome) {
          aprovadorLabel.textContent = contexto.aprovador_nome;
        } else if (contexto.etapa_lider_dispensada) {
          aprovadorLabel.textContent = 'Etapa de líder dispensada — vai direto para o RH';
        } else {
          aprovadorLabel.textContent = 'Nenhum aprovador configurado';
        }
      }
      // Trocar de solicitante troca o contexto de Setores/Cargos disponíveis — nunca preservar um
      // Cargo selecionado sob o contexto anterior.
      cargoSelect.value = '';
      renderSetorOptions();
      updateGestorOptions();
    };

    // Colaborador substituído: lista vinda do servidor (contratos do METADADOS no Setor da vaga, escopo validado no backend), pesquisa por nome/matrícula.
    const substSelect = root.querySelector('[data-solicitacao-substituido="1"]');
    const substBusca = root.querySelector('[data-solicitacao-substituido-busca="1"]');
    const subst = criarSeletorSubstituido({
      select: substSelect,
      busca: substBusca,
      info: root.querySelector('[data-solicitacao-substituido-info="1"]'),
      nota: root.querySelector('[data-solicitacao-substituido-nota="1"]'),
      data: root.querySelector('[data-solicitacao-data-desligamento="1"]'),
      rotuloData: root.querySelector('[data-solicitacao-data-rotulo="1"]'),
      motivos: root.querySelectorAll('[data-solicitacao-motivo-saida="1"]'),
      setor: () => String(setorSelect.value || ''),
    });
    const limparSubstituido = subst.limpar;
    const carregarSubstituidos = subst.carregar;

    const updateTipoVaga = (evento) => {
      const selected = root.querySelector('[data-solicitacao-tipo-vaga="1"]:checked')?.value || '';
      toggleFieldset(substituicaoWrap, selected === 'substituicao');
      if (evento && evento.type === 'change') { // troca do tipo de vaga: nada do colaborador anterior sobrevive
        limparSubstituido();
        if (selected === 'substituicao') carregarSubstituidos();
      }
    };

    const updateOrcamento = () => {
      const selected = root.querySelector('[data-solicitacao-orcamento="1"]:checked')?.value || '';
      toggleBooleanSection(justificativaWrap, justificativaInput, selected === '0');
    };

    const updateMotivoSaida = () => {
      const selected = root.querySelector('[data-solicitacao-motivo-saida="1"]:checked')?.value || '';
      toggleBooleanSection(motivoOutrosWrap, motivoOutrosInput, selected === 'outros');
    };

    setorSelect.addEventListener('change', () => {
      // O colaborador substituído pertence ao Setor da vaga: trocar o Setor limpa a escolha e a data dependente.
      if (substSelect && !substSelect.disabled) { limparSubstituido(); carregarSubstituidos(); }
      // Troca de Setor sempre limpa o Cargo previamente selecionado — a matriz é por Setor, um
      // Cargo válido no Setor anterior pode não existir (ou existir por coincidência) no novo.
      cargoSelect.value = '';
      renderCentroOptions(setorSelect.value);
      renderCargoOptions(setorSelect.value);
      updateGestorOptions();
    });
    cargoSelect.addEventListener('change', updateMachineRequirement);
    root.querySelectorAll('[data-solicitacao-tipo-vaga="1"]').forEach((radio) => radio.addEventListener('change', updateTipoVaga));
    root.querySelectorAll('[data-solicitacao-orcamento="1"]').forEach((radio) => radio.addEventListener('change', updateOrcamento));
    root.querySelectorAll('[data-solicitacao-motivo-saida="1"]').forEach((radio) => radio.addEventListener('change', updateMotivoSaida));

    // Correção definitiva (2026-09-14): `solicitante_usuario_id` (o valor ATUAL do <select>) é a
    // ÚNICA identidade operacional do Solicitante — Cargo/Setores SEMPRE vêm de uma busca a este
    // endpoint, nunca do `solicitante_contexto` embutido no payload inicial (que passou a ser só
    // informativo/compatibilidade). Elimina a tentativa de reconciliar duas fontes de estado
    // (a causa raiz de toda a investigação anterior de timing/pageshow/setTimeout).
    //
    // Proteções mantidas:
    //   - token de sequência: ignora qualquer resposta que não seja mais a mais recente pedida;
    //   - validação de identidade: só aplica a resposta se `resposta.usuario_id` ainda corresponder
    //     ao valor ATUAL do <select> (segunda barreira, independente do token);
    //   - retry automático (1x) em falha de rede/parse;
    //   - falha persistente NUNCA restaura o contexto anterior — bloqueia explicitamente e avisa.
    let solicitanteContextoSequencia = 0;
    const carregarContextoDoSolicitante = (usuarioId) => {
      const sequenciaDestaChamada = ++solicitanteContextoSequencia;
      const tentar = (tentativa) => {
        fetch(buildUrl(`/admin/solicitacoes-vaga/solicitante-contexto/${encodeURIComponent(usuarioId)}`), { credentials: 'same-origin' })
          .then((response) => {
            if (!response.ok) throw new Error(`http-${response.status}`);
            return response.json();
          })
          .then((data) => {
            if (sequenciaDestaChamada !== solicitanteContextoSequencia) return;
            if (!data || !data.ok || !data.contexto) throw new Error('resposta-invalida');
            const selecaoAtual = solicitanteSelect ? String(solicitanteSelect.value || '') : '';
            if (selecaoAtual && String(data.contexto.usuario_id) !== selecaoAtual) return;
            aplicarContexto(data.contexto);
          })
          .catch(() => {
            if (sequenciaDestaChamada !== solicitanteContextoSequencia) return;
            if (tentativa < 2) {
              tentar(tentativa + 1);
              return;
            }
            aplicarContexto(contextoVazio);
            window.alert('Não foi possível carregar o contexto organizacional deste usuário. Selecione-o novamente.');
          });
      };
      tentar(1);
    };

    if (solicitanteSelect) {
      solicitanteSelect.addEventListener('change', () => {
        const usuarioId = solicitanteSelect.value;
        // Bloqueia campos dependentes IMEDIATAMENTE — nunca deixa Cargo/Setor do solicitante
        // anterior visível enquanto a busca do novo estiver em andamento.
        aplicarContexto(contextoVazio);
        if (!usuarioId) return;
        carregarContextoDoSolicitante(usuarioId);
      });
    }

    form?.addEventListener('submit', (event) => {
      const estado = resolveSolicitanteSetorState(contexto.setores);
      if (estado.bloqueado) {
        event.preventDefault();
        event.stopPropagation();
        window.alert('O usuário solicitante ainda não possui Setor configurado. Peça ao administrador para ajustar o cadastro do usuário antes de enviar.');
        return;
      }
      if (cargosAtuais.length === 0) {
        event.preventDefault();
        event.stopPropagation();
        window.alert('Não encontramos cargos vinculados oficialmente a este setor. O RH foi orientado a revisar a matriz Cargo × Setor.');
      }
    });

    if (solicitanteSelect && solicitanteSelect.value) {
      // Nova Solicitação com Solicitante escolhível (Admin/RH/supervisor master): o carregamento
      // inicial SEMPRE busca o contexto do usuário atualmente selecionado no <select> — nunca
      // assume que o `solicitante_contexto` embutido no payload já corresponde a ele. Uma
      // requisição inicial é aceitável e preferível a manter duas fontes de estado concorrentes.
      aplicarContexto(contextoVazio);
      carregarContextoDoSolicitante(solicitanteSelect.value);
    } else {
      // Sem <select> de Solicitante (usuário comum, autosserviço): ator e solicitante são sempre
      // o mesmo, sem ambiguidade de identidade — e o endpoint é bloqueado (403) para quem não
      // pode escolher outro solicitante. O contexto embutido é a única fonte possível aqui.
      renderSetorOptions(setorValueInicial);
      updateGestorOptions();
      updateMachineRequirement();
    }
    updateTipoVaga();
    if (substSelect && !substSelect.disabled && substBusca) carregarSubstituidos();
    updateOrcamento();
    updateMotivoSaida();
  };

  const initMovimentacaoPessoalForm = () => {
    const root = document.querySelector('[data-movimentacao-pessoal-form="1"]');
    const payloadNode = document.querySelector('[data-movimentacao-payload="1"]');
    if (!root || !payloadNode) return;

    let payload = null;
    try {
      payload = JSON.parse(payloadNode.textContent || '{}');
    } catch {
      payload = null;
    }
    if (!payload) return;

    // P0-INT-A: o payload NÃO traz colaboradores, salários nem avaliações. O colaborador é buscado sob demanda (autorizado no servidor)
    // e o salário só chega, por colaborador, a quem tem escopo global.
    const podeVerSalario = payload.pode_ver_salario === true;
    const tipoInputs = root.querySelectorAll('[data-movimentacao-tipo="1"]');
    const posicaoInputs = root.querySelectorAll('[data-movimentacao-posicao="1"]');
    const riscoInputs = root.querySelectorAll('[data-movimentacao-risco="1"]');
    const colaboradorSelect = root.querySelector('[data-movimentacao-colaborador="1"]');
    const colaboradorBusca = root.querySelector('[data-movimentacao-colaborador-busca="1"]');
    const colaboradorAviso = root.querySelector('[data-movimentacao-colaborador-aviso="1"]');
    const matriculaInput = root.querySelector('[data-movimentacao-matricula="1"]');
    const setorLabel = root.querySelector('[data-movimentacao-setor-label="1"]');
    const cargoAtualLabel = root.querySelector('[data-movimentacao-cargo-atual-label="1"]');
    const tempoCargo = root.querySelector('[data-movimentacao-tempo-cargo="1"]');
    const tempoEmpresa = root.querySelector('[data-movimentacao-tempo-empresa="1"]');
    const salarioAtualLabel = root.querySelector('[data-movimentacao-salario-atual-label="1"]');
    const avaliacaoSelect = root.querySelector('[data-movimentacao-avaliacao="1"]');
    const novoSalarioInput = root.querySelector('[data-movimentacao-novo-salario="1"]');
    const percentualField = root.querySelector('[data-movimentacao-percentual="1"]');
    const aumentoMensalField = root.querySelector('[data-movimentacao-aumento-mensal="1"]');
    const impactoAnualField = root.querySelector('[data-movimentacao-impacto-anual="1"]');
    const novoCargoWrap = root.querySelector('[data-movimentacao-novo-cargo-wrap="1"]');
    const novaAreaWrap = root.querySelector('[data-movimentacao-nova-area-wrap="1"]');
    const substituidaWrap = root.querySelector('[data-movimentacao-substituida-wrap="1"]');
    const impactoWrap = root.querySelector('[data-movimentacao-impacto-wrap="1"]');

    const NAO_INFORMADO = 'Salário não informado';
    const moneyFormatter = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
    // Salário oficial do colaborador selecionado: só em memória, só quando o servidor o enviou (escopo global); nunca em campo oculto.
    let salarioOficial = null;
    // Espelha AvaliacaoDesempenhoService::RESULTADO_OPCOES (Etapa 6) — só para rótulo do <select>.
    const avaliacaoResultadoLabels = {
      supera_expectativas: 'Supera expectativas',
      atende_expectativas: 'Atende expectativas',
      atende_parcialmente: 'Atende parcialmente',
      nao_atende: 'Não atende',
    };
    const avaliacaoOptionLabel = (item) => {
      const partes = [String(item.ciclo || '')];
      if (item.resultado_final) partes.push(avaliacaoResultadoLabels[item.resultado_final] || item.resultado_final);
      if (item.media_nota_atual !== null && item.media_nota_atual !== undefined) {
        partes.push('média ' + Number(item.media_nota_atual).toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 }));
      }
      return partes.join(' — ');
    };

    const renderSelectOptions = (select, items, selectedValue, placeholder, labelBuilder) => {
      if (!select) return;
      const previous = String(selectedValue || '');
      const frag = document.createDocumentFragment();
      const empty = document.createElement('option');
      empty.value = '';
      empty.textContent = placeholder;
      frag.appendChild(empty);
      items.forEach((item) => {
        const option = document.createElement('option');
        option.value = String(item.id);
        option.textContent = labelBuilder(item);
        if (option.value === previous) option.selected = true;
        frag.appendChild(option);
      });
      select.innerHTML = '';
      select.appendChild(frag);
      if (previous && !Array.from(select.options).some((option) => option.value === previous)) {
        select.value = '';
      }
    };

    const parseMoney = (value) => {
      const normalized = String(value || '').replace(/[^\d,.-]/g, '');
      if (!normalized) return 0;
      const valueWithDot = normalized.includes(',') ? normalized.replace(/\./g, '').replace(',', '.') : normalized;
      const parsed = Number.parseFloat(valueWithDot);
      return Number.isFinite(parsed) ? parsed : 0;
    };

    const toggleWrap = (wrap, enabled) => {
      if (!wrap) return;
      wrap.classList.toggle('hidden', !enabled);
    };

    const setCalculados = (percent, mensal, anual) => {
      if (percentualField) percentualField.value = percent;
      if (aumentoMensalField) aumentoMensalField.value = mensal;
      if (impactoAnualField) impactoAnualField.value = anual;
    };

    // Percentual/aumento/impacto só existem para o escopo global e com salário oficial conhecido; sem base, nunca se calcula.
    const updateCalculatedValues = () => {
      if (!podeVerSalario) return;
      const newSalary = parseMoney(novoSalarioInput?.value || '0');
      if (!colaboradorSelect?.value) {
        setCalculados('', '', '');
        return;
      }
      if (!salarioOficial) {
        setCalculados(NAO_INFORMADO, NAO_INFORMADO, NAO_INFORMADO);
        return;
      }
      if (!newSalary) {
        setCalculados('', '', '');
        return;
      }
      const increase = newSalary - salarioOficial;
      const percent = (increase / salarioOficial) * 100;
      setCalculados(
        percent.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '%',
        moneyFormatter.format(increase),
        moneyFormatter.format(increase * 12)
      );
    };

    const limparColaborador = () => {
      salarioOficial = null;
      [matriculaInput, setorLabel, cargoAtualLabel, tempoCargo, tempoEmpresa, salarioAtualLabel].forEach((el) => { if (el) el.value = ''; });
      renderSelectOptions(avaliacaoSelect, [], '', 'Selecione', avaliacaoOptionLabel);
      updateCalculatedValues();
    };

    const aviso = (texto) => { if (colaboradorAviso) colaboradorAviso.textContent = texto; };

    const aplicarDetalhe = (c) => {
      if (matriculaInput) matriculaInput.value = c.matricula || '';
      if (setorLabel) setorLabel.value = c.setor || '';
      if (cargoAtualLabel) cargoAtualLabel.value = c.cargo || '';
      if (tempoCargo) tempoCargo.value = c.tempo_cargo_label || '';
      if (tempoEmpresa) tempoEmpresa.value = c.tempo_empresa_label || '';
      salarioOficial = (podeVerSalario && c.pode_ver_salario === true && typeof c.salario_atual === 'number') ? c.salario_atual : null;
      if (salarioAtualLabel) salarioAtualLabel.value = c.salario_informado ? (salarioOficial ? moneyFormatter.format(salarioOficial) : '') : NAO_INFORMADO;
      renderSelectOptions(
        avaliacaoSelect,
        Array.isArray(c.avaliacoes) ? c.avaliacoes : [],
        avaliacaoSelect?.dataset.selected || avaliacaoSelect?.value || c.avaliacoes?.[0]?.id || '',
        'Selecione',
        avaliacaoOptionLabel
      );
      if (avaliacaoSelect) avaliacaoSelect.dataset.selected = '';
      updateCalculatedValues();
    };

    let detalheSeq = 0;
    const carregarDetalhe = async () => {
      const id = colaboradorSelect?.value || '';
      if (!id) {
        limparColaborador();
        return;
      }
      const seq = ++detalheSeq;
      try {
        const res = await fetch(buildUrl('/admin/movimentacoes-pessoal/colaboradores/' + encodeURIComponent(id)), { credentials: 'same-origin' });
        const data = await res.json().catch(() => null);
        if (seq !== detalheSeq) return;
        if (!res.ok || !data || !data.ok) {
          limparColaborador();
          aviso((data && data.error) || 'Não foi possível carregar os dados oficiais do colaborador.');
          return;
        }
        aviso('Dados do cadastro oficial (METADADOS).');
        aplicarDetalhe(data.colaborador);
      } catch {
        if (seq !== detalheSeq) return;
        limparColaborador();
        aviso('Não foi possível carregar os dados oficiais do colaborador.');
      }
    };

    let buscaTimer = null;
    let buscaSeq = 0;
    const buscarColaboradores = async () => {
      const q = (colaboradorBusca?.value || '').trim();
      if (q.length < 2) return;
      const seq = ++buscaSeq;
      try {
        const res = await fetch(buildUrl('/admin/movimentacoes-pessoal/colaboradores?q=' + encodeURIComponent(q)), { credentials: 'same-origin' });
        const data = await res.json().catch(() => null);
        if (seq !== buscaSeq) return;
        if (!res.ok || !data || !data.ok) {
          aviso((data && data.error) || 'Lista de colaboradores indisponível.');
          return;
        }
        const atual = colaboradorSelect.value;
        const frag = document.createDocumentFragment();
        const vazio = document.createElement('option');
        vazio.value = '';
        vazio.textContent = 'Selecione';
        frag.appendChild(vazio);
        (data.itens || []).forEach((item) => {
          const opt = document.createElement('option');
          opt.value = String(item.metadados_id);
          opt.textContent = [item.nome, item.matricula, item.cargo].filter(Boolean).join(' — ');
          if (opt.value === atual) opt.selected = true;
          frag.appendChild(opt);
        });
        colaboradorSelect.innerHTML = '';
        colaboradorSelect.appendChild(frag);
        aviso(data.total > (data.itens || []).length
          ? 'Mostrando ' + data.itens.length + ' de ' + data.total + ' — refine a busca.'
          : ((data.itens || []).length ? (data.total + ' colaborador(es) encontrado(s).') : 'Nenhum colaborador elegível encontrado nos seus setores.'));
      } catch {
        if (seq === buscaSeq) aviso('Lista de colaboradores indisponível.');
      }
    };

    const updateTipoMovimentacao = () => {
      const selected = root.querySelector('[data-movimentacao-tipo="1"]:checked')?.value || '';
      toggleWrap(novoCargoWrap, ['promocao', 'alteracao_funcao'].includes(selected));
      toggleWrap(novaAreaWrap, selected === 'transferencia');
    };

    const updatePosicao = () => {
      const selected = root.querySelector('[data-movimentacao-posicao="1"]:checked')?.value || '';
      if (substituidaWrap) substituidaWrap.classList.toggle('hidden', selected !== 'substituida');
    };

    const updateRisco = () => {
      const selected = root.querySelector('[data-movimentacao-risco="1"]:checked')?.value || '';
      if (impactoWrap) impactoWrap.classList.toggle('hidden', selected !== '1');
    };

    tipoInputs.forEach((input) => input.addEventListener('change', updateTipoMovimentacao));
    posicaoInputs.forEach((input) => input.addEventListener('change', updatePosicao));
    riscoInputs.forEach((input) => input.addEventListener('change', updateRisco));
    colaboradorSelect?.addEventListener('change', carregarDetalhe);
    colaboradorBusca?.addEventListener('input', () => {
      window.clearTimeout(buscaTimer);
      buscaTimer = window.setTimeout(buscarColaboradores, 300);
    });
    novoSalarioInput?.addEventListener('input', updateCalculatedValues);

    updateTipoMovimentacao();
    updatePosicao();
    updateRisco();
    // Só no modo editável: na leitura valem os valores gravados (renderizados no servidor).
    if (colaboradorSelect?.value && colaboradorBusca) carregarDetalhe();
  };

  // Módulo de Mensagens — detecta `[Placeholder]` no textarea em tempo real e oferece uma
  // pré-visualização opcional (valores de exemplo digitados aqui não são enviados/salvos; o
  // <textarea> `conteudo` continua sendo o único dado submetido no POST).
  const initMensagemForm = () => {
    const textarea = document.querySelector('[data-mensagem-conteudo="1"]');
    if (!textarea) return;

    const placeholdersEl = document.querySelector('[data-mensagem-placeholders="1"]');
    const previewWrap = document.querySelector('[data-mensagem-preview-wrap="1"]');
    const previewInputsEl = document.querySelector('[data-mensagem-preview-inputs="1"]');
    const previewTextEl = document.querySelector('[data-mensagem-preview-text="1"]');
    const catalogoNode = document.querySelector('[data-mensagem-catalogo="1"]');
    const inserirBotoes = Array.from(document.querySelectorAll('[data-mensagem-var-insert="1"]'));
    const valoresExemplo = {};

    // Catálogo oficial embutido pelo backend (MensagemService::catalogoVariaveis()) — nunca uma
    // lista própria do JS; se o payload não existir/parsear, trata tudo como desconhecido (mesma
    // postura defensiva do backend: nunca fingir que reconhece uma variável).
    let catalogo = [];
    try {
      catalogo = catalogoNode ? JSON.parse(catalogoNode.textContent || '[]') : [];
    } catch {
      catalogo = [];
    }
    if (!Array.isArray(catalogo)) catalogo = [];
    const catalogoNomes = catalogo.map((item) => item.chave);
    const rotuloPorChave = {};
    catalogo.forEach((item) => { rotuloPorChave[item.chave] = item.nome; });

    const atualizarPreviewTexto = () => {
      if (!previewTextEl) return;
      previewTextEl.textContent = renderizarPreviaMensagem(textarea.value, valoresExemplo, catalogoNomes).texto;
    };

    const atualizar = () => {
      const { reconhecidas, desconhecidas } = analisarPlaceholdersMensagem(textarea.value, catalogoNomes);

      if (placeholdersEl) {
        placeholdersEl.innerHTML = '';
        if (reconhecidas.length === 0 && desconhecidas.length === 0) {
          const vazio = document.createElement('span');
          vazio.className = 'text-sm text-gray-400';
          vazio.textContent = 'Nenhuma variável utilizada.';
          placeholdersEl.appendChild(vazio);
        }
        reconhecidas.forEach((nome) => {
          const badge = document.createElement('span');
          badge.className = 'inline-flex items-center rounded-full border border-green-200 bg-green-50 px-3 py-1 text-xs font-medium text-green-700';
          badge.textContent = `${rotuloPorChave[nome] || nome} — [${nome}]`;
          placeholdersEl.appendChild(badge);
        });
        desconhecidas.forEach((nome) => {
          const badge = document.createElement('span');
          badge.className = 'inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-3 py-1 text-xs font-medium text-amber-800';
          badge.textContent = `Variável não reconhecida: [${nome}]`;
          placeholdersEl.appendChild(badge);
        });
      }

      if (previewWrap) {
        previewWrap.hidden = reconhecidas.length === 0;
      }

      if (previewInputsEl) {
        previewInputsEl.innerHTML = '';
        reconhecidas.forEach((nome) => {
          const label = document.createElement('label');
          label.className = 'block text-xs text-gray-600';
          const span = document.createElement('span');
          span.textContent = rotuloPorChave[nome] || nome;
          const input = document.createElement('input');
          input.type = 'text';
          input.className = 'mt-1 w-full rounded border px-2 py-1 text-sm';
          input.placeholder = `Valor de exemplo para ${nome}`;
          input.value = valoresExemplo[nome] || '';
          input.addEventListener('input', () => {
            valoresExemplo[nome] = input.value;
            atualizarPreviewTexto();
          });
          label.appendChild(span);
          label.appendChild(input);
          previewInputsEl.appendChild(label);
        });
      }

      atualizarPreviewTexto();
    };

    // Inserção assistida: insere `[Placeholder]` na posição do cursor (ou ao final, se o cursor
    // nunca foi posicionado no textarea), mantém foco e reposiciona o cursor logo após o
    // placeholder inserido, então atualiza badges + pré-visualização imediatamente.
    inserirBotoes.forEach((botao) => {
      botao.addEventListener('click', () => {
        const placeholder = botao.getAttribute('data-placeholder') || '';
        if (!placeholder) return;
        const temSelecao = document.activeElement === textarea
          && typeof textarea.selectionStart === 'number'
          && typeof textarea.selectionEnd === 'number';
        const inicio = temSelecao ? textarea.selectionStart : textarea.value.length;
        const fim = temSelecao ? textarea.selectionEnd : textarea.value.length;
        const resultado = inserirPlaceholderNoTexto(textarea.value, inicio, fim, placeholder);
        textarea.value = resultado.texto;
        textarea.focus();
        textarea.setSelectionRange(resultado.cursor, resultado.cursor);
        atualizar();
      });
    });

    textarea.addEventListener('input', atualizar);
    atualizar();
  };

  const initVagaCargoForm = () => {
    const cargoSelect = document.querySelector('[data-vaga-cargo-select]');
    const setorSelect = document.getElementById('setor_id');
    if (!cargoSelect || !setorSelect) return;
    let mapa = {};
    try { mapa = JSON.parse(cargoSelect.dataset.cargosLocais || '{}'); } catch (e) { mapa = {}; }
    const atualizar = () => {
      cargoSelect.querySelectorAll('option[data-cargo-local]').forEach((o) => o.remove());
      const idsOficiais = new Set(Array.from(cargoSelect.options).map((o) => o.value));
      resolveCargosLocaisVaga(mapa, setorSelect.value).forEach((c) => {
        if (idsOficiais.has(String(c.id))) return;
        const o = document.createElement('option');
        o.value = String(c.id);
        o.textContent = c.nome;
        o.dataset.cargoLocal = '1';
        cargoSelect.appendChild(o);
      });
      // o cargo escolhido deixou de ser elegível para o novo setor: limpa a seleção
      if (cargoSelect.value !== '' && !Array.from(cargoSelect.options).some((o) => o.value === cargoSelect.value)) {
        cargoSelect.value = '';
      }
    };
    let anterior = cargoSelect.value;
    setorSelect.addEventListener('change', () => {
      anterior = cargoSelect.value;
      atualizar();
      if (anterior !== '' && cargoSelect.value === '') cargoSelect.dispatchEvent(new Event('change'));
    });
  };
  document.addEventListener('DOMContentLoaded', () => {
    initAutoSubmit();
    initConfirmations();
    initInputMasks();
    initCollaboratorImport();
    initSolicitacaoVagaForm();
    initCorrecaoSubstituidoForm();
    initVagaCargoForm();
    initMovimentacaoPessoalForm();
    initMensagemForm();
    initAiAnalyze();
    initKanban();
    initSolicitacaoVagaKanban();
  });
})();

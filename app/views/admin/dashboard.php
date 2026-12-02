<?php
/**
 * People Analytics — Dashboard Executivo Central do RH (Etapa 1: 2026-09; Etapa 2 — People
 * Analytics interativo (click-to-filter, filtros acumulativos, listagem contextual), 2026-09).
 * Consolida Headcount/Turnover/Admissões/Desligamentos/Vagas com comparativos de período e os
 * principais gráficos do Dashboard de Turnover, sob a fórmula oficial de Turnover
 * (PeopleAnalyticsService::montarPainel() / RhIndicadoresService::taxaTurnoverPeriodo()) —
 * Turnover = desligados do período ÷ colaboradores no período × 100 (população = colaboradores
 * que estiveram ativos em algum momento do período — nunca confundir com Headcount Atual, a
 * fotografia de agora; correção de nomenclatura de 2026-09). Nenhum cálculo é feito aqui: a view
 * só formata o que o Service já entregou pronto.
 *
 * Narrativa visual: resumo executivo (KPIs) → protagonista (Turnover Geral) → tendência
 * (evolução/admissões×desligamentos) → visão comparativa (empresa/setor) → visão segmentada
 * (setor/sexo/motivo) → complementares → listagem contextual de Colaboradores.
 *
 * Bloco de resultado (tudo abaixo da área de filtros do topo) mora em
 * partials/dashboard/resultado.php — mesmo partial usado por
 * AdminController::dadosDashboard() (endpoint JSON da interatividade, §25 da correção de 2026-09)
 * via `include`, para o front trocar via fetch sem duplicar nenhuma regra/cálculo em JavaScript
 * (§9). Gráficos: SVG/HTML puro via partials/chart-helpers.php — sem biblioteca externa.
 * Clique-to-filter: assets/people-analytics-interativo.js.
 */
require_once __DIR__ . '/partials/chart-helpers.php';
require_once APP_PATH . '/views/partials/modulo-topo.php';

$fmtData = static fn(DateTimeImmutable $d): string => $d->format('d/m/Y');
// Classes do botão de sincronização declaradas AQUI (o Tailwind só varre as views): o JS externo alterna entre elas por data-attribute.
$classeSyncBase = ui_btn('secundario');
$classeSyncOk = 'inline-flex h-10 items-center justify-center gap-2 whitespace-nowrap rounded-ds-md bg-success px-4 text-ds-button text-white';
?>
<div class="space-y-5">

  <?= ui_modulo_topo($base, 'indicadores', 'people-analytics', [
      'titulo' => 'People Analytics',
      'descricao' => 'Dashboard executivo do RH — Headcount, Turnover, Admissões, Desligamentos e Vagas',
  ]) ?>

  <?php
    // Etapa B (2026-11): barra GLOBAL única de filtros. Mesmos parâmetros de sempre (periodo, mes, ano, data_inicio,
    // data_fim, comparativo, empresa, setor) e o MESMO AdminController::resolverPeriodo() — só a apresentação muda.
    // Campos extras de período aparecem só na modalidade que os usa; com JavaScript, os inativos ficam `disabled`
    // (não vão para a URL). Sem JavaScript, o botão Aplicar fica sempre visível e o formulário continua funcionando.
    // O Gestor saiu daqui (vale só para Integração): fica na aba Integração e é preservado aqui como campo oculto.
    $modalidadesComCampos = ['mes', 'ano_especifico', 'personalizado'];
    $hojeFiltro = DateHelper::hojeOperacional();
    $mesCampo = $periodoParams['mes'] !== '' ? (int)$periodoParams['mes'] : (int)$hojeFiltro->format('n');
    $anoCampo = $periodoParams['ano'] !== '' ? $periodoParams['ano'] : $hojeFiltro->format('Y');
    $grupoAtivo = static fn(string $grupo): bool => in_array($periodoSelecionado, explode(' ', $grupo), true);
    $nomesMeses = [1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril', 5 => 'Maio', 6 => 'Junho',
        7 => 'Julho', 8 => 'Agosto', 9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro'];
  ?>
  <div class="flex flex-wrap items-center gap-3">
  <p class="pa-sync" data-pa-sync>
    <span class="pa-sync-ponto" aria-hidden="true"></span>
    <?php if (!empty($ultimaSincronizacao)): ?>
      METADADOS atualizado em <strong><?= Security::e($ultimaSincronizacao) ?></strong>
    <?php else: ?>
      Última atualização do METADADOS: <strong>—</strong>
    <?php endif; ?>
  </p>
  <?php if (!empty($podeSincronizar)): ?>
    <?php // "Atualizar dados" (sincronização sob demanda do METADADOS), migrado de Indicadores de RH (2026-12): mesmo botão, mesmos endpoints e
          // mesmo JS externo (CSP: script-src 'self'). Só admin/RH/supervisor; o backend revalida (papel, CSRF, rate limit). ?>
    <button type="button"
            class="<?= $classeSyncBase ?>"
            data-sync-btn
            data-classe-base="<?= Security::e($classeSyncBase) ?>"
            data-classe-ok="<?= Security::e($classeSyncOk) ?>"
            data-endpoint="<?= $base ?>/admin/indicadores-rh/sincronizar"
            data-status-endpoint="<?= $base ?>/admin/indicadores-rh/sincronizar/status"
            <?= empty($orquestradorConfigurado) ? 'disabled title="Sincronização sob demanda ainda não configurada neste ambiente."' : '' ?>>
      <span data-sync-label>Atualizar dados</span>
    </button>
  <?php endif; ?>
  <p class="hidden text-[11px]" data-sync-feedback role="status" aria-live="polite"></p>
  </div>

  <!-- A — Barra global de filtros: período, comparativo, empresa e setor -->
  <section class="pa-filtros" data-pa-filtros aria-label="Filtros do People Analytics">
    <form method="get" class="pa-filtros-form" data-pa-form-filtros>
      <label class="pa-campo">
        <span class="pa-campo-rotulo">Período</span>
        <select name="periodo" class="pa-controle" data-pa-periodo-select
                data-pa-modalidades-com-campos="<?= Security::e(implode(' ', $modalidadesComCampos)) ?>">
          <?php foreach ($periodos as $chave => $label): ?>
            <option value="<?= Security::e($chave) ?>" <?= $periodoSelecionado === $chave ? 'selected' : '' ?>><?= Security::e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>

      <div class="pa-periodo-extra" data-pa-periodo-extra="mes"<?= $grupoAtivo('mes') ? '' : ' hidden' ?>>
        <label class="pa-campo pa-campo--estreito">
          <span class="pa-campo-rotulo">Mês</span>
          <select name="mes" class="pa-controle">
            <?php foreach ($nomesMeses as $m => $nomeMes): ?>
              <option value="<?= $m ?>" <?= $mesCampo === $m ? 'selected' : '' ?>><?= Security::e($nomeMes) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>
      <div class="pa-periodo-extra" data-pa-periodo-extra="mes ano_especifico"<?= $grupoAtivo('mes ano_especifico') ? '' : ' hidden' ?>>
        <label class="pa-campo pa-campo--estreito">
          <span class="pa-campo-rotulo">Ano</span>
          <input type="number" name="ano" min="2015" max="2100" inputmode="numeric" value="<?= Security::e($anoCampo) ?>" class="pa-controle">
        </label>
      </div>
      <div class="pa-periodo-extra" data-pa-periodo-extra="personalizado"<?= $grupoAtivo('personalizado') ? '' : ' hidden' ?>>
        <label class="pa-campo pa-campo--estreito">
          <span class="pa-campo-rotulo">De</span>
          <input type="date" name="data_inicio" value="<?= Security::e($periodoParams['data_inicio']) ?>" class="pa-controle">
        </label>
        <label class="pa-campo pa-campo--estreito">
          <span class="pa-campo-rotulo">Até</span>
          <input type="date" name="data_fim" value="<?= Security::e($periodoParams['data_fim']) ?>" class="pa-controle">
        </label>
      </div>

      <label class="pa-campo pa-campo--largo">
        <span class="pa-campo-rotulo">Comparar com</span>
        <select name="comparativo" data-autosubmit="1" class="pa-controle">
          <?php foreach ($comparativos as $chave => $label): ?>
            <option value="<?= Security::e($chave) ?>" <?= $comparativoSelecionado === $chave ? 'selected' : '' ?>><?= Security::e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="pa-campo">
        <span class="pa-campo-rotulo">Empresa</span>
        <select name="empresa" data-autosubmit="1" class="pa-controle">
          <option value="">Todas as empresas</option>
          <?php foreach ($opcoesFiltro['empresas'] as $empresa): ?>
            <option value="<?= Security::e($empresa['codigo_empresa']) ?>" <?= $filtrosSelecionados['empresa'] === $empresa['codigo_empresa'] ? 'selected' : '' ?>><?= Security::e($empresa['empresa'] ?? $empresa['codigo_empresa']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="pa-campo">
        <span class="pa-campo-rotulo">Setor</span>
        <select name="setor" data-autosubmit="1" class="pa-controle">
          <option value="">Todos os setores</option>
          <?php foreach ($opcoesFiltro['setores'] as $setor): ?>
            <option value="<?= Security::e($setor['codigo_setor']) ?>" <?= $filtrosSelecionados['setor'] === $setor['codigo_setor'] ? 'selected' : '' ?>><?= Security::e($setor['nome'] ?? $setor['codigo_setor']) ?></option>
          <?php endforeach; ?>
          <!-- Sentinela ColaboradorMetadadosConsultaRepository::SETOR_NAO_INFORMADO — "Setor não
               informado" precisa ser selecionável, nunca escondido (§17 da correção de 2026-09). -->
          <option value="__sem_setor__" <?= $filtrosSelecionados['setor'] === '__sem_setor__' ? 'selected' : '' ?>>Setor não informado</option>
        </select>
      </label>

      <button type="submit" class="pa-aplicar" data-pa-aplicar>Aplicar</button>

      <!-- Gestor (só Integração/Onboarding, selecionado na aba Integração) e aba atual: preservados ao trocar período/filtros. -->
      <input type="hidden" name="gestor" value="<?= Security::e($filtrosSelecionados['gestor']) ?>" data-pa-campo-gestor="1">
      <!-- Contexto da aba Turnover (ano de referência do acumulado, dimensão do quadro): só quando escolhidos explicitamente. -->
      <input type="hidden" name="ano_acumulado" value="<?= Security::e(!empty($contextoTurnover['ano_acumulado_explicito']) ? (string)$contextoTurnover['ano_acumulado'] : '') ?>" data-pa-campo-ano-acumulado="1">
      <input type="hidden" name="dimensao_quadro" value="<?= Security::e(!empty($contextoTurnover['dimensao_quadro_explicita']) ? $contextoTurnover['dimensao_quadro'] : '') ?>" data-pa-campo-dimensao-quadro="1">
      <input type="hidden" name="unidade" value="<?= Security::e($contextoTurnover['unidade'] ?? '') ?>" data-pa-campo-unidade="1">
      <input type="hidden" name="cargo" value="<?= Security::e($contextoTurnover['cargo'] ?? '') ?>" data-pa-campo-cargo="1">
      <input type="hidden" name="centro_custo" value="<?= Security::e($contextoTurnover['centro_custo'] ?? '') ?>" data-pa-campo-centro-custo="1">
      <input type="hidden" name="aba" value="<?= Security::e($abaSelecionada ?? 'visao-geral') ?>" data-pa-campo-aba="1">
    </form>
  </section>

  <div class="-mt-2 space-y-1">
    <p class="text-[11px] leading-snug text-text-secondary">
      <strong class="text-text-primary"><?= Security::e($fmtData($periodoInicio)) ?> a <?= Security::e($fmtData($periodoFim)) ?></strong>
      <?php if ($painel !== null): ?>
        · comparando com <strong class="text-text-primary"><?= Security::e($comparativos[$comparativoSelecionado]) ?></strong> (<?= Security::e($fmtData($painel['comparativo']['periodo']['inicio'])) ?> a <?= Security::e($fmtData($painel['comparativo']['periodo']['fim'])) ?>)
      <?php endif; ?>
      · Turnover = desligados ÷ colaboradores no período × 100 · Empresa/Setor usam códigos oficiais do METADADOS
    </p>
    <?php if ($painel !== null && $painel['vagas']['empresa_sem_correspondencia']): ?>
      <p class="text-[11px] font-medium text-warning">A Empresa selecionada ainda não tem correspondência no catálogo local de Empresas — Vagas Abertas fica zerada em vez de mostrar o total geral.</p>
    <?php endif; ?>
  </div>

  <?php include __DIR__ . '/partials/dashboard/resultado.php'; ?>
</div>
<?php ui_script_pagina('indicadores-rh.js'); // botão "Atualizar dados" (sincronização do METADADOS), migrado de Indicadores de RH
ui_script_pagina('people-analytics-interativo.js'); // JS da Etapa 2 (click-to-filter); tag de script real fica a cargo do layout, nunca inline aqui ?>

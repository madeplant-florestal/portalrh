<?php
/**
 * People Analytics — bloco de RESULTADO (Etapa 2, correção de 2026-09: click-to-filter, filtros
 * acumulativos e listagem contextual). Extraído de admin/dashboard.php para ser reutilizado tanto
 * no carregamento normal da página (via `include`, mesmo escopo de variáveis) quanto no endpoint
 * `AdminController::dadosDashboard()` (via `View::renderPartial()`, devolvendo o HTML pronto para
 * o front trocar via fetch) — nunca duas implementações da mesma tela. Espera no escopo: $painel,
 * $erro, $listagem, $opcoesFiltro, $filtrosSelecionados (empresa/setor), $filtrosInterativos
 * (sexo/motivo_categoria/contexto_lista/mes_evento), $comparativos, $comparativoSelecionado.
 *
 * Interatividade: clique em elementos de gráfico (Empresa/Setor/Sexo/Motivo/Admissões/
 * Desligamentos) marcados com data-pa-dimensao/data-pa-valor (ver chart-helpers.php,
 * dashboard_clique_attrs()) — o JavaScript (assets/people-analytics-interativo.js) só lê esses
 * atributos, monta a query string e busca o HTML atualizado; nenhum cálculo de indicador
 * acontece no cliente (§9 da correção).
 */
require_once __DIR__ . '/../chart-helpers.php';
// Nota para o Tailwind JIT (content só varre *.php, não assets/*.js): a classe "pa-atualizando"
// é adicionada/removida via JS (people-analytics-interativo.js) durante o fetch — precisa
// aparecer aqui, literalmente, para o build não descartar a regra de assets/tailwind-input.css.

$pa = [
    'brand50' => '#F2F4EC', 'brand100' => '#E4E9D6', 'brand200' => '#A9B885', 'brand300' => '#819158',
    'brand400' => '#566B41', 'brand500' => '#3B4822', 'brand600' => '#2E3919', 'brand700' => '#232B13',
    'ink' => '#2B2E22', 'inkSoft' => '#5B5F4E', 'border' => '#E2DFD0', 'danger' => '#B23B3B',
    // Etapa D: semânticos do Design System (success/warning/danger do tailwind.config.js) para o NPS.
    'success' => '#2F7D5C', 'warning' => '#8A6A3F',
];

$fmtN = static fn($v): string => number_format((float)$v, 0, ',', '.');
$fmtPct1 = static fn($v): string => number_format((float)$v, 1, ',', '.') . '%';

$fmtVariacao = static function (int $variacaoAbsoluta, ?float $variacaoPercentual, string $unidade = ''): string {
    $seta = $variacaoAbsoluta > 0 ? '↑' : ($variacaoAbsoluta < 0 ? '↓' : '→');
    $abs = ($variacaoAbsoluta > 0 ? '+' : '') . number_format($variacaoAbsoluta, 0, ',', '.') . $unidade;
    $pct = $variacaoPercentual === null ? '' : ' (' . ($variacaoPercentual > 0 ? '+' : '') . number_format($variacaoPercentual, 1, ',', '.') . '%)';
    return $seta . ' ' . $abs . $pct;
};
$fmtVariacaoPP = static function (float $pp): string {
    $seta = $pp > 0 ? '↑' : ($pp < 0 ? '↓' : '→');
    return $seta . ' ' . ($pp > 0 ? '+' : '') . number_format($pp, 1, ',', '.') . ' p.p.';
};

$secaoDivisor = static function (string $rotulo) use ($pa): string {
    return '<div class="flex items-center gap-3 pt-1">'
        . '<span class="text-[11px] font-bold uppercase tracking-wider" style="color:' . Security::e($pa['brand600']) . '">' . Security::e($rotulo) . '</span>'
        . '<span class="h-px flex-1 bg-border"></span>'
        . '</div>';
};

$estadoVazio = static function (string $mensagem, string $icone = 'users', bool $preencher = false): string {
    // $preencher: dentro de um card flex-col, ocupa a altura restante e centraliza o conteúdo na vertical.
    return '<div class="mt-3 flex flex-col items-center justify-center gap-2 rounded-ds-md border border-dashed border-border bg-background py-7 text-center' . ($preencher ? ' flex-1' : '') . '">'
        . '<svg class="h-7 w-7 text-text-muted" viewBox="0 0 24 24" fill="none" stroke="currentColor">' . dashboard_icon($icone) . '</svg>'
        . '<p class="max-w-[220px] text-[12px] text-text-secondary">' . Security::e($mensagem) . '</p>'
        . '</div>';
};

$filtrosInterativos = $filtrosInterativos ?? ['sexo' => '', 'motivo_categoria' => '', 'contexto_lista' => 'ativos', 'mes_evento' => ''];
$opcoesFiltro = $opcoesFiltro ?? ['empresas' => [], 'setores' => []];

// Abas (readequação de UI, Etapa A — 2026-11): só navegação. TODOS os painéis são renderizados (o painel já é
// calculado inteiro pelo service); o ativo vem do controller (?aba=, whitelist + permissão de lista nominal) e os
// demais ficam com `hidden`. Os links funcionam sem JavaScript (recarregam com ?aba=); com JavaScript, a troca é
// local + history.pushState (assets/people-analytics-interativo.js).
$abas = $abas ?? ['visao-geral' => 'Visão geral'];
$abaSelecionada = isset($abas[$abaSelecionada ?? '']) ? $abaSelecionada : 'visao-geral';
$abrirPainelAba = static function (string $slug) use ($abaSelecionada): string {
    return '<div role="tabpanel" id="pa-painel-' . Security::e($slug) . '" aria-labelledby="pa-aba-' . Security::e($slug) . '"'
        . ' data-pa-painel="' . Security::e($slug) . '" tabindex="0" class="space-y-5"' . ($slug === $abaSelecionada ? '' : ' hidden') . '>';
};
// Contexto PRÓPRIO da aba Turnover (ano de referência do Turnover Acumulado e dimensão do quadro — AdminController::
// contextoTurnoverDoRequest()). Só os valores EXPLÍCITOS vão para os links/URL; os padrões ficam fora (como Gestor).
$ctxTurnover = ($contextoTurnover ?? []) + [
    'ano_acumulado' => (int)DateHelper::hojeOperacional()->format('Y'), 'anos_acumulado' => [], 'ano_acumulado_explicito' => false,
    'dimensao_quadro' => 'unidade', 'dimensao_quadro_explicita' => false,
    'unidade' => '', 'cargo' => '', 'centro_custo' => '', 'opcoes_dimensao' => ['unidades' => [], 'cargos' => [], 'centrosCusto' => []],
];

// Estado completo da tela nos links das abas (sem JavaScript, a troca de aba recarrega sem perder filtro nenhum).
$estadoLinksAba = array_filter([
    'periodo' => $periodoSelecionado ?? '', 'mes' => $periodoParams['mes'] ?? '', 'ano' => $periodoParams['ano'] ?? '',
    'data_inicio' => $periodoParams['data_inicio'] ?? '', 'data_fim' => $periodoParams['data_fim'] ?? '',
    'comparativo' => $comparativoSelecionado ?? '', 'empresa' => $filtrosSelecionados['empresa'] ?? '',
    'setor' => $filtrosSelecionados['setor'] ?? '', 'gestor' => $filtrosSelecionados['gestor'] ?? '',
    'sexo' => $filtrosInterativos['sexo'] ?? '', 'motivo' => $filtrosInterativos['motivo_categoria'] ?? '',
    'contexto_lista' => ($filtrosInterativos['contexto_lista'] ?? 'ativos') === 'ativos' ? '' : $filtrosInterativos['contexto_lista'],
    'mes_evento' => $filtrosInterativos['mes_evento'] ?? '',
    'ano_acumulado' => !empty($ctxTurnover['ano_acumulado_explicito']) ? (string)$ctxTurnover['ano_acumulado'] : '',
    'dimensao_quadro' => !empty($ctxTurnover['dimensao_quadro_explicita']) ? $ctxTurnover['dimensao_quadro'] : '',
    'unidade' => $ctxTurnover['unidade'], 'cargo' => $ctxTurnover['cargo'], 'centro_custo' => $ctxTurnover['centro_custo'],
    'por_pagina' => is_array($listagem ?? null) && (int)$listagem['per_page'] !== 20 ? (string)$listagem['per_page'] : '',
], static fn($v) => $v !== '' && $v !== null);
?>
<div id="pa-resultado" class="space-y-5" data-pa-container="1"
     data-pa-aba="<?= Security::e($abaSelecionada) ?>"
     data-pa-gestor="<?= Security::e($filtrosSelecionados['gestor'] ?? '') ?>"
     data-pa-periodo="<?= Security::e($periodoSelecionado ?? '12m') ?>"
     data-pa-mes="<?= Security::e($periodoParams['mes'] ?? '') ?>"
     data-pa-ano="<?= Security::e($periodoParams['ano'] ?? '') ?>"
     data-pa-data-inicio="<?= Security::e($periodoParams['data_inicio'] ?? '') ?>"
     data-pa-data-fim="<?= Security::e($periodoParams['data_fim'] ?? '') ?>"
     data-pa-comparativo="<?= Security::e($comparativoSelecionado ?? 'ano_anterior') ?>"
     data-pa-empresa="<?= Security::e($filtrosSelecionados['empresa'] ?? '') ?>"
     data-pa-setor="<?= Security::e($filtrosSelecionados['setor'] ?? '') ?>"
     data-pa-sexo="<?= Security::e($filtrosInterativos['sexo'] ?? '') ?>"
     data-pa-motivo="<?= Security::e($filtrosInterativos['motivo_categoria'] ?? '') ?>"
     data-pa-contexto-lista="<?= Security::e($filtrosInterativos['contexto_lista'] ?? 'ativos') ?>"
     data-pa-mes-evento="<?= Security::e($filtrosInterativos['mes_evento'] ?? '') ?>"
     data-pa-ano-acumulado="<?= Security::e(!empty($ctxTurnover['ano_acumulado_explicito']) ? (string)$ctxTurnover['ano_acumulado'] : '') ?>"
     data-pa-dimensao-quadro="<?= Security::e(!empty($ctxTurnover['dimensao_quadro_explicita']) ? $ctxTurnover['dimensao_quadro'] : '') ?>"
     data-pa-unidade="<?= Security::e($ctxTurnover['unidade']) ?>"
     data-pa-cargo="<?= Security::e($ctxTurnover['cargo']) ?>"
     data-pa-centro-custo="<?= Security::e($ctxTurnover['centro_custo']) ?>"
     data-pa-pagina="<?= Security::e((string)($listagem['page'] ?? 1)) ?>"
     data-pa-por-pagina="<?= Security::e((string)($listagem['per_page'] ?? 20)) ?>">

  <!-- Chips de filtros interativos ativos (§5) + Limpar filtros (§6) -->
  <?php
    $chipsAtivos = [];
    if (($filtrosSelecionados['empresa'] ?? '') !== '') {
        $nomeEmpresa = $filtrosSelecionados['empresa'];
        foreach ($opcoesFiltro['empresas'] as $e) {
            if ($e['codigo_empresa'] === $filtrosSelecionados['empresa']) { $nomeEmpresa = $e['empresa'] ?? $nomeEmpresa; break; }
        }
        $chipsAtivos[] = ['dimensao' => 'empresa', 'label' => 'Empresa: ' . $nomeEmpresa];
    }
    if (($filtrosSelecionados['setor'] ?? '') !== '') {
        if ($filtrosSelecionados['setor'] === ColaboradorMetadadosConsultaRepository::SETOR_NAO_INFORMADO) {
            $nomeSetor = 'Setor não informado';
        } else {
            $nomeSetor = $filtrosSelecionados['setor'];
            foreach ($opcoesFiltro['setores'] as $s) {
                if ($s['codigo_setor'] === $filtrosSelecionados['setor']) { $nomeSetor = $s['nome'] ?? $nomeSetor; break; }
            }
        }
        $chipsAtivos[] = ['dimensao' => 'setor', 'label' => 'Setor: ' . $nomeSetor];
    }
    // Filtros contextuais da aba Turnover (Unidade/Cargo/Centro de custo): chips só para quem recebe os blocos migrados (o backend já os zera sem permissão).
    if ($ctxTurnover['unidade'] !== '') {
        $nomeUnidade = $ctxTurnover['unidade'];
        foreach ($ctxTurnover['opcoes_dimensao']['unidades'] as $u) {
            if ((string)$u['codigo_unidade'] === $ctxTurnover['unidade']) { $nomeUnidade = $u['unidade'] ?? $nomeUnidade; break; }
        }
        $chipsAtivos[] = ['dimensao' => 'unidade', 'label' => 'Unidade: ' . $nomeUnidade];
    }
    if ($ctxTurnover['cargo'] !== '') {
        $chipsAtivos[] = ['dimensao' => 'cargo', 'label' => 'Cargo: ' . $ctxTurnover['cargo']];
    }
    if ($ctxTurnover['centro_custo'] !== '') {
        $chipsAtivos[] = ['dimensao' => 'centro_custo', 'label' => 'Centro de custo: ' . $ctxTurnover['centro_custo']];
    }
    if (($filtrosInterativos['sexo'] ?? '') !== '') {
        $nomeSexo = ['M' => 'Masculino', 'F' => 'Feminino', 'nao_informado' => 'Não informado'][$filtrosInterativos['sexo']] ?? $filtrosInterativos['sexo'];
        $chipsAtivos[] = ['dimensao' => 'sexo', 'label' => 'Sexo: ' . $nomeSexo];
    }
    if (($filtrosInterativos['motivo_categoria'] ?? '') !== '') {
        $chipsAtivos[] = ['dimensao' => 'motivo', 'label' => 'Motivo: ' . $filtrosInterativos['motivo_categoria']];
    }
    if (($filtrosInterativos['contexto_lista'] ?? 'ativos') !== 'ativos') {
        $rotuloContexto = $filtrosInterativos['contexto_lista'] === 'desligados' ? 'Desligados no período' : 'Admitidos no período';
        $chipsAtivos[] = ['dimensao' => 'contexto_lista', 'label' => 'Listagem: ' . $rotuloContexto];
    }
    if (($filtrosInterativos['mes_evento'] ?? '') !== '') {
        $chipsAtivos[] = ['dimensao' => 'mes_evento', 'label' => 'Mês: ' . $filtrosInterativos['mes_evento']];
    }
  ?>
  <div class="flex flex-wrap items-center gap-2" data-pa-chips="1">
    <?php foreach ($chipsAtivos as $chip): ?>
      <span class="pa-filtro-chip" data-pa-chip-dimensao="<?= Security::e($chip['dimensao']) ?>">
        <?= Security::e($chip['label']) ?>
        <button type="button" data-pa-remover-chip="<?= Security::e($chip['dimensao']) ?>" aria-label="Remover filtro <?= Security::e($chip['label']) ?>">×</button>
      </span>
    <?php endforeach; ?>
    <?php if ($chipsAtivos !== []): ?>
      <button type="button" data-pa-limpar-filtros="1" class="text-[11px] font-medium text-text-secondary underline decoration-dotted hover:text-text-primary">Limpar filtros</button>
    <?php endif; ?>
  </div>

  <?php if ($erro !== null): ?>
    <section class="rounded-ds-lg border border-danger/30 bg-danger/10 p-4">
      <p class="text-sm font-semibold text-danger"><?= Security::e($erro) ?></p>
    </section>
  <?php else: ?>

  <div class="pa-abas-rolagem">
    <div class="pa-abas" role="tablist" aria-label="Seções do People Analytics">
      <?php foreach ($abas as $slugAba => $rotuloAba): ?>
        <?php $abaAtiva = $slugAba === $abaSelecionada; ?>
        <a href="?<?= Security::e(http_build_query($estadoLinksAba + ['aba' => $slugAba])) ?>"
           role="tab" id="pa-aba-<?= Security::e($slugAba) ?>" aria-controls="pa-painel-<?= Security::e($slugAba) ?>"
           aria-selected="<?= $abaAtiva ? 'true' : 'false' ?>" tabindex="<?= $abaAtiva ? '0' : '-1' ?>"
           class="pa-aba" data-pa-aba-link="<?= Security::e($slugAba) ?>">
          <?php
            // Aba de lista nominal: o rótulo acompanha a população realmente exibida (ativos de HOJE, não do período histórico; ou os eventos do período).
            $rotuloAbaExibido = ($slugAba === 'colaboradores' && is_array($listagem ?? null))
                ? (['ativos' => 'Colaboradores ativos hoje', 'admitidos' => 'Admitidos no período', 'desligados' => 'Desligados no período'][$filtrosInterativos['contexto_lista'] ?? 'ativos'] ?? 'Colaboradores ativos hoje')
                : $rotuloAba;
          ?>
          <?= Security::e($rotuloAbaExibido) ?>
          <?php if ($slugAba === 'colaboradores' && is_array($listagem ?? null)): ?>
            <span class="pa-aba-contagem"><?= $fmtN($listagem['total']) ?></span>
          <?php endif; ?>
        </a>
      <?php endforeach; ?>
    </div>
  </div>

  <?= $abrirPainelAba('visao-geral') ?>
  <?php
    // Etapa D (2026-12): Visão geral em três níveis — (A) resumo executivo, (B) gráficos principais, (C) pontos de
    // atenção e atalhos. Só APRESENTAÇÃO: todos os números vêm prontos de PeopleAnalyticsService::montarPainel().
    // O grande bloco "Turnover mensal" (antes "Turnover Geral") deixou de repetir o KPI: o número fica no KPI (com a competência explícita) e a
    // composição dos desligamentos vira um card próprio, sempre rotulado com a MESMA competência do card de turnover.
    $turnoverCard = $painel['turnover']['card'];
    $mesMaisRecente = $turnoverCard['modo'] === 'mes_mais_recente';
    // Link para outra aba: real (?aba=, funciona sem JS) + data-pa-ir-aba (troca local com histórico, JS). Só quando a aba
    // existe para o usuário (viewer não tem "colaboradores": o card fica sem link, nunca aponta para dado nominal).
    $linkAba = static function (string $slug) use ($abas, $estadoLinksAba): ?string {
        return isset($abas[$slug]) ? '?' . http_build_query($estadoLinksAba + ['aba' => $slug]) : null;
    };
    $classeVariacaoTurnover = $turnoverCard['variacao_pontos_percentuais'] > 0 ? 'pa-variacao--atencao'
        : ($turnoverCard['variacao_pontos_percentuais'] < 0 ? 'pa-variacao--favoravel' : '');

    // Turnover do Período (2026-12): o INTERVALO COMPLETO filtrado, ao lado do Turnover mensal (que segue mostrando a
    // competência mensal mais recente). Só apresentação: os totais já são calculados por PeopleAnalyticsService::
    // montarPainel() para o intervalo inteiro (desligamentos.periodo ÷ turnover.ativos_periodo, mesmas regras de
    // elegibilidade/transferência/exclusão analítica) e o comparativo usa a mesma fórmula (turnover.comparativo).
    // Nunca soma nem média de meses. Sem colaboradores no intervalo, "Sem base" (nunca um 0,0% artificial).
    $fmtIntervalo = static fn(DateTimeInterface $i, DateTimeInterface $f): string => $i->format('d/m/Y') . ' a ' . $f->format('d/m/Y');
    $tpBase = (int)$painel['turnover']['ativos_periodo'];
    $tpDesl = (int)$painel['desligamentos']['periodo'];
    $tpComp = $painel['turnover']['comparativo'];
    $tpCompBase = (int)$tpComp['ativos_periodo'];
    $tpIntervaloComp = $fmtIntervalo($painel['comparativo']['periodo']['inicio'], $painel['comparativo']['periodo']['fim']);
    if ($tpBase <= 0) {
        $tpVariacao = 'sem colaboradores no período';
    } elseif ($tpCompBase <= 0) {
        $tpVariacao = 'comparativo sem base (' . $tpIntervaloComp . ')';
    } else {
        $tpVariacao = $fmtVariacaoPP((float)$tpComp['variacao_pontos_percentuais']) . ' vs. ' . $tpIntervaloComp . ' (' . $fmtPct1($tpComp['percentual']) . ')';
    }
    $tpClasse = $tpBase > 0 && $tpCompBase > 0
        ? ($tpComp['variacao_pontos_percentuais'] > 0 ? 'pa-variacao--atencao' : ($tpComp['variacao_pontos_percentuais'] < 0 ? 'pa-variacao--favoravel' : ''))
        : '';

    // Competência do Turnover mensal (2026-12, referência temporal dinâmica): nome do mês + o trecho REALMENTE usado. Mês incompleto (em andamento
    // ou intervalo que termina antes do último dia do mês) é sinalizado como parcial. Só apresentação: nenhum número novo, nenhuma fórmula alterada.
    $nomesMesPt = ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
    $nomeMesAno = static fn(DateTimeInterface $d): string => $nomesMesPt[(int)$d->format('n') - 1] . ' de ' . $d->format('Y');
    $hojeOperacional = DateHelper::hojeOperacional();
    $fimEfetivo = $painel['periodo']['fim'] > $hojeOperacional ? $hojeOperacional : $painel['periodo']['fim'];
    $inicioCompetencia = $mesMaisRecente ? $fimEfetivo->modify('first day of this month') : $painel['periodo']['inicio'];
    $competenciaCompleta = $inicioCompetencia->format('j') === '1'
        && $fimEfetivo->format('Y-m-d') === $fimEfetivo->modify('last day of this month')->format('Y-m-d');
    if ($competenciaCompleta) {
        $refCompetencia = $nomeMesAno($fimEfetivo);
    } elseif ($inicioCompetencia->format('j') === '1' && $fimEfetivo->format('Y-m-d') === $hojeOperacional->format('Y-m-d')) {
        $refCompetencia = $nomeMesAno($fimEfetivo) . ' — parcial até ' . $fimEfetivo->format('d/m');
    } else {
        $refCompetencia = $nomeMesAno($fimEfetivo) . ' — parcial de ' . $inicioCompetencia->format('d/m') . ' a ' . $fimEfetivo->format('d/m');
    }
    $refMesAnterior = $nomeMesAno($fimEfetivo->modify('first day of this month')->modify('-1 month'));
    $refComparativoTurnover = $mesMaisRecente
        ? $refMesAnterior . ' (' . $fmtPct1($turnoverCard['comparativo_percentual']) . ')'
        : 'período comparativo ' . $tpIntervaloComp . ' (' . $fmtPct1($turnoverCard['comparativo_percentual']) . ')';

    $kpis = [
        [
            'icone' => 'users', 'label' => 'Headcount no fechamento', 'valor' => $fmtN($painel['headcount']['atual']),
            'variacao' => $fmtVariacao($painel['headcount']['variacao_absoluta'], $painel['headcount']['variacao_percentual']) . ' vs. comparativo',
            'apoio' => 'Posição em ' . $painel['periodo']['fim']->format('d/m/Y'), 'classe' => '', 'aba' => 'colaboradores',
        ],
        [
            'icone' => 'refresh', 'label' => 'Turnover mensal', 'valor' => $fmtPct1($turnoverCard['percentual']),
            'variacao' => $fmtVariacaoPP($turnoverCard['variacao_pontos_percentuais']) . ' vs. ' . $refComparativoTurnover,
            'apoio' => 'Competência: ' . $refCompetencia,
            'classe' => $classeVariacaoTurnover, 'aba' => 'turnover', 'destaque' => true,
        ],
        [
            'icone' => 'refresh', 'label' => 'Turnover do Período', 'valor' => $tpBase > 0 ? $fmtPct1($painel['turnover']['geral_percentual']) : 'Sem base',
            'variacao' => $tpVariacao,
            'apoio' => 'intervalo completo · ' . $fmtIntervalo($painel['periodo']['inicio'], $painel['periodo']['fim']),
            'base' => $fmtN($tpDesl) . ' desligamento(s) ÷ ' . $fmtN($tpBase) . ' colaboradores no período',
            'classe' => $tpClasse, 'aba' => 'turnover', 'kpi' => 'turnover-periodo',
        ],
        [
            'icone' => 'calendar', 'label' => 'Admissões', 'valor' => $fmtN($painel['admissoes']['periodo']),
            'variacao' => $fmtVariacao($painel['admissoes']['variacao_absoluta'], $painel['admissoes']['variacao_percentual']) . ' vs. comparativo',
            'apoio' => 'no período', 'classe' => '', 'aba' => 'colaboradores',
        ],
        [
            'icone' => 'exit', 'label' => 'Desligamentos', 'valor' => $fmtN($painel['desligamentos']['periodo']),
            'variacao' => $fmtVariacao($painel['desligamentos']['variacao_absoluta'], $painel['desligamentos']['variacao_percentual']) . ' vs. comparativo',
            'apoio' => 'no período', 'classe' => '', 'aba' => 'turnover',
        ],
        [
            'icone' => 'target', 'label' => 'Anúncios Ativos', 'valor' => $fmtN($painel['vagas']['anuncios_ativos']),
            'variacao' => $painel['vagas']['empresa_sem_correspondencia'] ? 'sem correspondência' : ($fmtN($painel['vagas']['posicoes_solicitadas']) . ' posições solicitadas · ' . $fmtN($painel['vagas']['fechadas_no_periodo']) . ' fechadas no período'),
            'apoio' => 'anúncios de vaga ativos', 'classe' => '', 'aba' => 'recrutamento',
        ],
    ];
  ?>

  <!-- A — Resumo executivo: 6 KPIs (os 5 de antes, intocados, + Turnover do Período ao lado do Turnover mensal); compacto, 6 por linha a partir de 1440 px -->
  <section class="pa-kpis-resumo grid grid-cols-1 gap-3 min-[480px]:grid-cols-2 md:grid-cols-3 min-[1440px]:grid-cols-6" aria-label="Resumo executivo">
    <?php foreach ($kpis as $kpi): ?>
      <?php $hrefKpi = $linkAba($kpi['aba']); ?>
      <?php if ($hrefKpi !== null): ?><a href="<?= Security::e($hrefKpi) ?>" data-pa-ir-aba="<?= Security::e($kpi['aba']) ?>" aria-label="<?= Security::e($kpi['label'] . ': ' . $kpi['valor'] . ' — ver detalhes em ' . $abas[$kpi['aba']]) ?>"<?php else: ?><div<?php endif; ?>
        class="pa-kpi<?= !empty($kpi['destaque']) ? ' pa-kpi--destaque' : '' ?><?= $hrefKpi !== null ? ' pa-kpi--link' : '' ?>"<?= isset($kpi['kpi']) ? ' data-pa-kpi="' . Security::e($kpi['kpi']) . '"' : '' ?>>
        <div class="flex items-center gap-2">
          <span class="flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-ds-md bg-primary-50 text-primary-700" aria-hidden="true">
            <svg class="h-[14px] w-[14px]" viewBox="0 0 24 24" fill="none" stroke="currentColor"><?= dashboard_icon($kpi['icone']) ?></svg>
          </span>
          <p class="pa-kpi-rotulo"><?= Security::e($kpi['label']) ?></p>
        </div>
        <p class="pa-kpi-valor"><?= Security::e($kpi['valor']) ?></p>
        <p class="pa-kpi-apoio"><?= Security::e($kpi['apoio']) ?></p>
        <?php if (isset($kpi['base'])): ?><p class="pa-kpi-apoio" data-pa-kpi-base><?= Security::e($kpi['base']) ?></p><?php endif; ?>
        <p class="pa-kpi-variacao <?= $kpi['classe'] ?>"><?= Security::e($kpi['variacao']) ?></p>
      <?php if ($hrefKpi !== null): ?></a><?php else: ?></div><?php endif; ?>
    <?php endforeach; ?>
  </section>

  <?php
    $serieAtual = $painel['evolucao_mensal']['atual'];
    $serieComp = $painel['evolucao_mensal']['comparativo'];
    $nPontos = max(count($serieAtual), count($serieComp));
    $labelsEvolucao = array_pad(array_column($serieAtual, 'label'), $nPontos, '');
    $pad = static fn(array $col, int $n): array => array_pad($col, $n, null);
    $taxaAtual = $pad(array_column($serieAtual, 'taxa'), $nPontos);
    $taxaComp = $pad(array_column($serieComp, 'taxa'), $nPontos);

    // Tooltip da Evolução Mensal (correção de nomenclatura de 2026-09): nunca "ativos" como
    // denominador — mostra Desligamentos e "Colaboradores no mês" (mesmos números já calculados
    // em $serieAtual/$serieComp, nenhum cálculo novo). "Colaboradores no mês" porque cada ponto É
    // um mês (mais específico que "no período", que descreve o intervalo inteiro).
    $extraTooltipMensal = static fn(array $serie): array => array_map(
        static fn(array $ponto): string => 'Desligamentos: ' . number_format($ponto['desligamentos'], 0, ',', '.') . ' · Colaboradores no mês: ' . number_format($ponto['ativos_periodo'], 0, ',', '.'),
        $serie
    );
    $extraAtual = $extraTooltipMensal($serieAtual);
    $extraComp = $extraTooltipMensal($serieComp);

    // Mês de evento por ponto da série (Etapa 2, §18/§19) — reconstrói a MESMA sequência mês a mês
    // que RhIndicadoresService::serieMensalPeriodo() usa internamente (a partir do 1º dia do mês
    // de início do período, +1 mês por ponto), nunca lida como string a partir do rótulo já
    // formatado ("jan/26"). Clicar numa barra de Admissões/Desligamentos usa esse mês como
    // `mes_evento` da listagem — nunca move o período GLOBAL do dashboard.
    $mesesEventoSerie = [];
    $cursorMesEvento = $painel['periodo']['inicio']->modify('first day of this month');
    for ($k = 0; $k < count($serieAtual); $k++) {
        $mesesEventoSerie[] = $cursorMesEvento->format('Y-m');
        $cursorMesEvento = $cursorMesEvento->modify('+1 month');
    }
    $cliqueSerieAdmDesl = [];
    foreach ($mesesEventoSerie as $i => $mesEv) {
        $cliqueSerieAdmDesl[$i] = [
            0 => ['dimensao' => 'contexto_lista', 'valor' => 'admitidos', 'extra' => ['mes-evento' => $mesEv],
                  'ativo' => $filtrosInterativos['contexto_lista'] === 'admitidos' && $filtrosInterativos['mes_evento'] === $mesEv],
            1 => ['dimensao' => 'contexto_lista', 'valor' => 'desligados', 'extra' => ['mes-evento' => $mesEv],
                  'ativo' => $filtrosInterativos['contexto_lista'] === 'desligados' && $filtrosInterativos['mes_evento'] === $mesEv],
        ];
    }

    // Composição: SEMPRE da mesma competência do card de turnover (nunca o período inteiro) — ver
    // PeopleAnalyticsService::montarPainel(), turnover.card.composicao.
    $totalDeslCompetencia = $turnoverCard['desligamentos'];
    $tv = $turnoverCard['composicao']['voluntario'];
    $ti = $turnoverCard['composicao']['involuntario'];
    $to = $turnoverCard['composicao']['outros'];
      ?>

  <?php
    // Média aritmética dos pontos JÁ exibidos na série do período (nenhum cálculo novo no service) — alimenta a linha
    // pontilhada e o item da legenda.
    $valoresTaxaAtual = array_values(array_filter($taxaAtual, static fn($v): bool => $v !== null));
    $mediaTaxaAtual = $valoresTaxaAtual === [] ? null : array_sum($valoresTaxaAtual) / count($valoresTaxaAtual);

    // Atalhos: um indicador JÁ existente por aba. Só aparece quem tem acesso à aba correspondente ($linkAba devolve null sem acesso).
    $recAtalho = $painel['recrutamento'];
    $adAtalho = $painel['avaliacoes_desenvolvimento'];
    $ioAtalho = $painel['integracao_onboarding'];
    $atalhos = [
        ['aba' => 'recrutamento', 'titulo' => 'Recrutamento',
         'valor' => $recAtalho['disponivel'] ? $fmtN($recAtalho['candidatos_cohort']) : '—',
         'apoio' => $recAtalho['disponivel'] ? 'candidatos no processo (coorte do período)' : 'indisponível para a Empresa selecionada'],
        ['aba' => 'desenvolvimento', 'titulo' => 'Desenvolvimento',
         'valor' => $fmtN($adAtalho['pdi']['ativos']), 'apoio' => 'PDIs ativos (em andamento)'],
        ['aba' => 'integracao', 'titulo' => 'Integração',
         'valor' => $ioAtalho['nps']['valor'] === null ? 'Sem base' : 'NPS ' . (($ioAtalho['nps']['valor'] > 0 ? '+' : '') . number_format($ioAtalho['nps']['valor'], 1, ',', '.')),
         'apoio' => $fmtN($ioAtalho['amostra']) . ' pesquisa(s) respondida(s) no período'],
    ];
    $atalhos = array_values(array_filter($atalhos, static fn(array $a): bool => $linkAba($a['aba']) !== null));
  ?>

  <!-- B — Gráficos principais -->
  <section class="grid grid-cols-1 items-stretch gap-4 lg:grid-cols-3">
    <article class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting lg:col-span-2">
      <h2 class="text-ds-h3 text-text-primary">Evolução Mensal do Turnover</h2>
      <p class="text-[11px] text-text-secondary">Período selecionado × comparativo, por mês</p>
      <div class="mt-2">
        <?= dashboard_chart_legend(array_merge([
            ['label' => 'Período selecionado', 'color' => $pa['brand500']],
            ['label' => 'Comparativo', 'color' => '#9C9E92', 'estilo' => 'traco'],
        ], $mediaTaxaAtual === null ? [] : [
            ['label' => 'Média mensal do turnover (' . $fmtPct1($mediaTaxaAtual) . ')', 'color' => $pa['brand300'], 'estilo' => 'pontilhado'],
        ])) ?>
      </div>
      <div class="mt-1">
        <?= dashboard_multi_line_chart($labelsEvolucao, [
            ['label' => 'Período selecionado', 'color' => $pa['brand500'], 'values' => $taxaAtual, 'extra' => $extraAtual, 'rotulos' => 'extremos'],
            ['label' => 'Comparativo', 'color' => '#9C9E92', 'values' => $taxaComp, 'extra' => $extraComp, 'estilo' => 'tracejado', 'rotulos' => 'nenhum'],
        ], '%', 1, 'Evolução mensal do turnover, período selecionado comparado ao comparativo', [
            'fluido' => true, 'altura' => 260, 'eixo' => 'redondo', 'media' => $mediaTaxaAtual,
        ]) ?>
      </div>
    </article>

    <article class="flex flex-col rounded-ds-lg border border-border bg-surface p-4 shadow-resting" data-pa-composicao>
      <h2 class="text-ds-h3 text-text-primary">Composição dos Desligamentos</h2>
      <p class="text-[11px] text-text-secondary">
        <?= 'Competência: ' . Security::e($refCompetencia) . ' (a mesma do Turnover mensal)' ?>
      </p>
      <?php if ($totalDeslCompetencia === 0): ?>
        <?= $estadoVazio('Sem desligamentos em ' . $refCompetencia . '.', 'exit', true) ?>
      <?php else: ?>
        <?php
          // Cores: Involuntário terracota, Voluntário verde da marca, Outros cinza neutro (só com eventos).
          $categoriasRosca = [
              ['label' => 'Involuntário', 'dados' => $ti, 'color' => '#B07A4A'],
              ['label' => 'Voluntário', 'dados' => $tv, 'color' => $pa['brand500']],
              ['label' => 'Outros', 'dados' => $to, 'color' => '#9C9E92'],
          ];
          $segmentosRosca = [];
          foreach ($categoriasRosca as $categoria) {
              if ($categoria['dados']['eventos'] > 0) {
                  $segmentosRosca[] = ['label' => $categoria['label'], 'value' => $categoria['dados']['participacao_desligamentos'], 'color' => $categoria['color'], 'eventos' => (int)$categoria['dados']['eventos']];
              }
          }
        ?>
        <div class="pa-composicao">
          <ul class="pa-rosca-legenda" aria-label="Legenda da composição">
            <?php foreach ($segmentosRosca as $segmento): ?>
              <li><span class="inline-block h-2.5 w-2.5 flex-shrink-0 rounded-full" style="background:<?= Security::e($segmento['color']) ?>"></span><?= Security::e($segmento['label']) ?> <strong><?= $segmento['eventos'] ?> · <?= number_format($segmento['value'], 0, ',', '.') ?>%</strong></li>
            <?php endforeach; ?>
          </ul>
          <div class="pa-rosca-grande">
            <?= dashboard_donut($segmentosRosca, 220, 26) ?>
            <div class="pa-rosca-centro"><b><?= $fmtN($totalDeslCompetencia) ?></b><span>desligamentos</span></div>
          </div>
          <dl class="pa-rosca-rodape">
            <div><dt>Colaboradores <?= $mesMaisRecente ? 'no mês' : 'no período' ?></dt><dd><?= $fmtN($turnoverCard['ativos_periodo']) ?></dd></div>
            <div class="text-right"><dt>Turnover mensal</dt><dd><?= Security::e($fmtPct1($turnoverCard['percentual'])) ?></dd></div>
          </dl>
        </div>
      <?php endif; ?>
    </article>

    <article class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting <?= $atalhos === [] ? 'lg:col-span-3' : 'lg:col-span-2' ?>">
      <h2 class="text-ds-h3 text-text-primary">Admissões × Desligamentos</h2>
      <p class="text-[11px] text-text-secondary">Contratos por mês, no período selecionado<?= isset($abas['colaboradores']) ? ' · clique numa barra para ver a listagem daquele mês' : '' ?></p>
      <div class="mt-2">
        <?= dashboard_chart_legend([
            ['label' => 'Admissões', 'color' => $pa['brand500']],
            ['label' => 'Desligamentos', 'color' => '#B07A4A'],
            ['label' => '+n / −n = saldo do mês', 'color' => $pa['inkSoft'], 'estilo' => 'texto'],
        ]) ?>
      </div>
      <div class="mt-1">
        <?= dashboard_grouped_columns(array_column($serieAtual, 'label'), [
            ['label' => 'Admissões', 'color' => $pa['brand500'], 'values' => array_column($serieAtual, 'admissoes')],
            ['label' => 'Desligamentos', 'color' => '#B07A4A', 'values' => array_column($serieAtual, 'desligamentos')],
        ], 'Admissões e desligamentos por mês no período selecionado', [
            'clique_serie' => $cliqueSerieAdmDesl, 'fluido' => true, 'altura' => 240, 'eixo' => 'redondo', 'saldo' => true,
        ]) ?>
      </div>
    </article>

    <?php if ($atalhos !== []): ?>
      <section class="pa-atalhos-pilha" aria-label="Atalhos para as demais abas">
        <?php foreach ($atalhos as $atalho): ?>
          <a href="<?= Security::e((string)$linkAba($atalho['aba'])) ?>" data-pa-ir-aba="<?= Security::e($atalho['aba']) ?>" class="pa-atalho">
            <span class="min-w-0">
              <span class="block text-[11px] font-semibold uppercase tracking-wide text-text-secondary"><?= Security::e($atalho['titulo']) ?></span>
              <span class="block text-2xl font-bold text-text-primary"><?= Security::e($atalho['valor']) ?></span>
              <span class="block text-[11px] text-text-secondary"><?= Security::e($atalho['apoio']) ?></span>
            </span>
            <span class="pa-atalho-ir">Ver detalhes <span aria-hidden="true">→</span></span>
          </a>
        <?php endforeach; ?>
      </section>
    <?php endif; ?>
  </section>
  </div>

  <?= $abrirPainelAba('turnover') ?>
  <?php
    // Etapa C (2026-11): consolidação visual da aba Turnover. Só APRESENTAÇÃO — todos os números vêm prontos de
    // PeopleAnalyticsService::montarPainel(); a view apenas junta séries pela CHAVE OFICIAL (código), nunca pela posição
    // nos arrays, e nunca recalcula/soma nada. Sem correspondência segura entre séries, a célula mostra "—" (nunca 0).
    //   - Por empresa: turnover.por_empresa (código, colaboradores no período, desligamentos, taxa — já na ordem do
    //     Headcount por Empresa) + headcount_por_empresa (código -> Headcount atual). `desligamentos_por_empresa` são as
    //     MESMAS linhas reordenadas por eventos: a coluna Desligamentos já as apresenta.
    //   - Por setor: turnover.por_setor (ordem por taxa, como antes) + colaboradores_por_setor_comparativo (código ->
    //     comparativo). "Setor não informado" (código '') é linha própria e clicável pelo sentinela de sempre.
    $vazioTabela = '—';
    $headcountPorCodigoEmpresa = array_column($painel['headcount_por_empresa'], null, 'codigo');
    $linhasEmpresa = [];
    foreach ($painel['turnover']['por_empresa'] as $item) {
        $linhasEmpresa[] = [
            'codigo' => $item['codigo'], 'label' => $item['label'],
            'headcount' => isset($headcountPorCodigoEmpresa[$item['codigo']]) ? $headcountPorCodigoEmpresa[$item['codigo']]['quantidade'] : null,
            'ativos_periodo' => $item['ativos_periodo'], 'desligamentos' => $item['desligamentos'], 'taxa' => $item['taxa'],
        ];
        unset($headcountPorCodigoEmpresa[$item['codigo']]);
    }
    foreach ($headcountPorCodigoEmpresa as $item) { // só no Headcount (sem linha de turnover): aparece, sem valores inventados
        $linhasEmpresa[] = ['codigo' => $item['codigo'], 'label' => $item['label'], 'headcount' => $item['quantidade'], 'ativos_periodo' => null, 'desligamentos' => null, 'taxa' => null];
    }
    $maxTaxaEmpresa = max(array_merge([0], array_map(static fn(array $l) => (float)($l['taxa'] ?? 0), $linhasEmpresa))) ?: 1;

    $comparativoPorCodigoSetor = array_column($painel['colaboradores_por_setor_comparativo'], null, 'codigo');
    $linhasSetor = [];
    foreach ($painel['turnover']['por_setor'] as $item) {
        $comp = $comparativoPorCodigoSetor[$item['codigo']] ?? null;
        $linhasSetor[] = [
            'codigo' => $item['codigo'], 'label' => $item['label'], 'ativos_periodo' => $item['ativos_periodo'],
            'comparativo' => $comp['comparativo'] ?? null,
            // As duas séries contam colaboradores do período pela mesma regra; se um dia divergirem, a tela mostra os dois.
            'atual_serie_comparativa' => $comp !== null && $comp['atual'] !== $item['ativos_periodo'] ? $comp['atual'] : null,
            'desligamentos' => $item['desligamentos'], 'taxa' => $item['taxa'],
        ];
        unset($comparativoPorCodigoSetor[$item['codigo']]);
    }
    foreach ($comparativoPorCodigoSetor as $comp) { // só na série comparativa: aparece, sem turnover inventado
        $linhasSetor[] = ['codigo' => $comp['codigo'], 'label' => $comp['label'], 'ativos_periodo' => $comp['atual'], 'comparativo' => $comp['comparativo'], 'atual_serie_comparativa' => null, 'desligamentos' => null, 'taxa' => null];
    }
    $maxTaxaSetor = max(array_merge([0], array_map(static fn(array $l) => (float)($l['taxa'] ?? 0), $linhasSetor))) ?: 1;

    $celulaTaxa = static function (?float $taxa, float $max, bool $neutro = false): string {
        if ($taxa === null) {
            return '<td class="pa-num">—</td>';
        }
        $largura = $max > 0 ? min(100, ($taxa / $max) * 100) : 0;
        return '<td><div class="pa-tabela-barra"><span class="pa-tabela-barra-trilho" aria-hidden="true"><span class="pa-tabela-barra-valor' . ($neutro ? ' pa-tabela-barra-valor--neutro' : '') . '" style="width: ' . dashboard_fmt($largura) . '%"></span></span>'
            . '<span class="pa-num">' . number_format($taxa, 1, ',', '.') . '%</span></div></td>';
    };
    $num = static fn($v): string => $v === null ? '—' : number_format((float)$v, 0, ',', '.');
  ?>

  <section class="grid grid-cols-1 items-stretch gap-4 min-[1400px]:grid-cols-2" aria-label="Turnover por empresa e por setor">
    <article class="flex flex-col rounded-ds-lg border border-border bg-surface p-4 shadow-resting" data-pa-tabela="empresa">
      <h2 class="text-ds-h3 text-text-primary">Turnover por Empresa</h2>
      <p class="text-[11px] text-text-secondary">O headcount representa os colaboradores ativos no encerramento do período selecionado. A base do turnover inclui todos os colaboradores que estiveram ativos em pelo menos um dia do período. Clique em uma empresa para filtrar o painel.</p>
      <?php if ($linhasEmpresa === []): ?>
        <?= $estadoVazio('Nenhum contrato para os filtros selecionados.', 'refresh') ?>
      <?php else: ?>
        <div class="pa-tabela-rolagem pa-tabela-rolagem--par mt-3">
          <table class="pa-tabela">
            <caption class="sr-only">Turnover por empresa: headcount no fechamento, colaboradores no período, desligamentos e turnover</caption>
            <thead>
              <tr>
                <th scope="col">Empresa</th>
                <th scope="col" class="pa-num">Headcount no fechamento</th>
                <th scope="col" class="pa-num">Colaboradores no período</th>
                <th scope="col" class="pa-num">Desligamentos</th>
                <th scope="col">Turnover</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($linhasEmpresa as $linha): ?>
                <?php $cliqueEmpresa = ['dimensao' => 'empresa', 'valor' => $linha['codigo'], 'ativo' => $filtrosSelecionados['empresa'] === $linha['codigo']]; ?>
                <tr>
                  <th scope="row"><span<?= dashboard_clique_attrs($cliqueEmpresa, $linha['label']) ?> class="pa-tabela-rotulo<?= dashboard_clique_class($cliqueEmpresa) ?>" style="max-width: 12rem; min-width: 6.5rem; white-space: normal; overflow: visible; text-overflow: clip" title="<?= Security::e($linha['label']) ?>"><?= Security::e($linha['label']) ?></span></th>
                  <td class="pa-num"><?= $num($linha['headcount']) ?></td>
                  <td class="pa-num"><?= $num($linha['ativos_periodo']) ?></td>
                  <td class="pa-num"><?= $num($linha['desligamentos']) ?></td>
                  <?= $celulaTaxa($linha['taxa'] === null ? null : (float)$linha['taxa'], $maxTaxaEmpresa) ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </article>

    <article class="flex flex-col rounded-ds-lg border border-border bg-surface p-4 shadow-resting" data-pa-tabela="setor">
      <h2 class="text-ds-h3 text-text-primary">Turnover por Setor</h2>
      <p class="text-[11px] text-text-secondary">Cada setor possui sua própria base de colaboradores. O turnover considera os desligamentos e os colaboradores que estiveram ativos no setor durante o período selecionado. Clique em um setor para filtrar o painel.</p>
      <?php if ($linhasSetor === []): ?>
        <?= $estadoVazio('Nenhum contrato para os filtros selecionados.', 'refresh') ?>
      <?php else: ?>
        <div class="pa-tabela-rolagem pa-tabela-rolagem--par mt-3">
          <table class="pa-tabela">
            <caption class="sr-only">Turnover por setor: colaboradores no período, comparativo (período indicado no cabeçalho), desligamentos e turnover</caption>
            <thead>
              <tr>
                <th scope="col">Setor</th>
                <th scope="col" class="pa-num">Colaboradores no período</th>
                <th scope="col" class="pa-num">Comparativo<span class="block text-[10px] font-normal normal-case text-text-secondary"><?= Security::e($tpIntervaloComp) ?></span></th>
                <th scope="col" class="pa-num">Desligamentos</th>
                <th scope="col">Turnover</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($linhasSetor as $linha): ?>
                <?php
                  $valorSetorClique = $linha['codigo'] === '' ? ColaboradorMetadadosConsultaRepository::SETOR_NAO_INFORMADO : $linha['codigo'];
                  $cliqueSetor = ['dimensao' => 'setor', 'valor' => $valorSetorClique, 'ativo' => $filtrosSelecionados['setor'] === $valorSetorClique];
                ?>
                <tr<?= $linha['codigo'] === '' ? ' class="pa-tabela-linha--neutra"' : '' ?>>
                  <th scope="row"><span<?= dashboard_clique_attrs($cliqueSetor, $linha['label']) ?> class="pa-tabela-rotulo<?= dashboard_clique_class($cliqueSetor) ?>" style="max-width: 12rem; min-width: 6.5rem; white-space: normal; overflow: visible; text-overflow: clip" title="<?= Security::e($linha['label']) ?>"><?= Security::e($linha['label']) ?></span></th>
                  <td class="pa-num"><?= $num($linha['ativos_periodo']) ?><?php if ($linha['atual_serie_comparativa'] !== null): ?> <span class="text-text-muted">(série comparativa: <?= $num($linha['atual_serie_comparativa']) ?>)</span><?php endif; ?></td>
                  <td class="pa-num"><?= $num($linha['comparativo']) ?></td>
                  <td class="pa-num"><?= $num($linha['desligamentos']) ?></td>
                  <?= $celulaTaxa($linha['taxa'] === null ? null : (float)$linha['taxa'], $maxTaxaSetor, $linha['codigo'] === '') ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <p class="mt-1.5 text-[11px] text-text-muted">"—" no comparativo: o setor não teve colaboradores em nenhum dos dois períodos.</p>
      <?php endif; ?>
    </article>
  </section>

  <section class="grid grid-cols-1 items-stretch gap-4 md:grid-cols-2 xl:grid-cols-3" aria-label="Turnover por sexo, desligamentos por faixa etária e por motivo">
    <article class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting">
      <h2 class="text-ds-h3 text-text-primary">Turnover por Sexo</h2>
      <p class="text-[11px] text-text-secondary">Mesma metodologia do Turnover mensal, segmentada pelo sexo oficial do METADADOS · clique para filtrar</p>
      <?php $genero = $painel['turnover']['genero']; ?>
      <div class="mt-3 space-y-2">
        <?php foreach ([['label' => 'Masculino', 'valor' => 'M', 'dado' => $genero['masculino']], ['label' => 'Feminino', 'valor' => 'F', 'dado' => $genero['feminino']]] as $bloco): ?>
          <?php $cliqueSexo = ['dimensao' => 'sexo', 'valor' => $bloco['valor'], 'ativo' => $filtrosInterativos['sexo'] === $bloco['valor']]; ?>
          <div<?= dashboard_clique_attrs($cliqueSexo, $bloco['label']) ?> class="pa-segmento<?= dashboard_clique_class($cliqueSexo) ?>">
            <div class="min-w-0">
              <p class="text-[12px] font-semibold text-text-primary"><?= Security::e($bloco['label']) ?></p>
              <p class="text-[11px] text-text-secondary"><?= (int)$bloco['dado']['desligamentos'] ?> desligamento(s) · <?= (int)$bloco['dado']['ativos_periodo'] ?> colaboradores no período</p>
              <?php if ($bloco['dado']['comparativo_taxa'] !== null): ?>
                <p class="text-[11px] text-text-muted"><?= Security::e($fmtVariacaoPP(round($bloco['dado']['taxa'] - $bloco['dado']['comparativo_taxa'], 1))) ?> vs. <?= number_format($bloco['dado']['comparativo_taxa'], 1, ',', '.') ?>%</p>
              <?php endif; ?>
            </div>
            <p class="pa-segmento-valor"><?= number_format($bloco['dado']['taxa'], 1, ',', '.') ?>%</p>
          </div>
        <?php endforeach; ?>
        <?php if ($genero['nao_informado'] !== null): ?>
          <?php $naoInformado = $genero['nao_informado']; ?>
          <?php $cliqueSexoNI = ['dimensao' => 'sexo', 'valor' => 'nao_informado', 'ativo' => $filtrosInterativos['sexo'] === 'nao_informado']; ?>
          <div<?= dashboard_clique_attrs($cliqueSexoNI, 'Não informado') ?> class="pa-segmento<?= dashboard_clique_class($cliqueSexoNI) ?>">
            <div class="min-w-0">
              <p class="text-[12px] font-semibold text-text-primary">Não informado</p>
              <p class="text-[11px] text-text-secondary"><?= (int)$naoInformado['desligamentos'] ?> desligamento(s) · <?= (int)$naoInformado['ativos_periodo'] ?> colaboradores no período</p>
            </div>
            <p class="pa-segmento-valor"><?= number_format($naoInformado['taxa'], 1, ',', '.') ?>%</p>
          </div>
        <?php endif; ?>
      </div>
    </article>

    <article class="flex flex-col rounded-ds-lg border border-border bg-surface p-4 shadow-resting">
      <h2 class="text-ds-h3 text-text-primary">Desligamentos por Faixa Etária</h2>
      <p class="text-[11px] text-text-secondary">Quantidade de desligamentos do período, por idade na rescisão (não é taxa de turnover)</p>
      <?php if ($painel['turnover']['faixa_etaria'] === null): ?>
        <?= $estadoVazio('Dados insuficientes — nenhum desligamento classificável por idade no período.', 'clock', true) ?>
      <?php else: ?>
        <div class="mt-3 space-y-2">
          <?php $maxFaixa = max(array_column($painel['turnover']['faixa_etaria']['faixas'], 'quantidade')) ?: 1; ?>
          <?php foreach ($painel['turnover']['faixa_etaria']['faixas'] as $faixa): ?>
            <?= dashboard_bar_row($faixa['label'], $faixa['quantidade'], $maxFaixa, $faixa['quantidade'] . ' (' . number_format($faixa['percentual'], 1, ',', '.') . '%)', 'bg-primary-400') ?>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </article>

    <article class="flex flex-col rounded-ds-lg border border-border bg-surface p-4 shadow-resting md:col-span-2 xl:col-span-1">
      <h2 class="text-ds-h3 text-text-primary">Desligamentos por Motivo</h2>
      <p class="text-[11px] text-text-secondary">Motivo formal do cadastro (RHCONTRATOS) · mesma classificação do Dashboard de Turnover · códigos não mapeados entram em Outros · clique para filtrar</p>
      <?php $motivos = $painel['desligamentos_por_motivo']; ?>
      <?php if ($motivos['total'] === 0): ?>
        <?= $estadoVazio('Nenhum desligamento no período.', 'exit', true) ?>
      <?php else: ?>
        <?php $maxMotivo = max(array_column($motivos['categorias'], 'quantidade')) ?: 1; ?>
        <div class="mt-3 space-y-2">
          <?php foreach ($motivos['categorias'] as $c): ?>
            <?= dashboard_bar_row(
                $c['categoria'], $c['quantidade'], $maxMotivo,
                $c['quantidade'] . ' · ' . number_format((float)$c['percentual'], 1, ',', '.') . '%', 'bg-primary-600',
                ['dimensao' => 'motivo', 'valor' => $c['categoria'], 'ativo' => $filtrosInterativos['motivo_categoria'] === $c['categoria']]
            ) ?>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </article>
  </section>

  <?php // Blocos migrados de Indicadores de RH: só com `indicadores_rh.visualizar` (decisão do BACKEND — AdminController::podeVerIndicadoresRh()); sem ela o HTML nem os contém. ?>
  <?php if (!empty($podeVerIndicadoresRh)): ?>
  <?php
    // Consolidação Indicadores de RH → People Analytics (2026-12). Blocos migrados da tela antiga; todos os números vêm
    // prontos de PeopleAnalyticsService::montarPainel() (as fórmulas continuam em RhIndicadoresService) — a view só formata.
    $anoAcumuladoSel = (int)$ctxTurnover['ano_acumulado'];
    $dimensaoQuadro = (string)$ctxTurnover['dimensao_quadro'];
    $rotulosDimensao = PeopleAnalyticsService::DIMENSOES_QUADRO;
    $tp = $painel['turnover_precoce'];
    $permanencia = $painel['permanencia'];
    $fmtPctOuSemBase = static fn(?float $v): string => $v === null ? 'Sem base' : number_format($v, 1, ',', '.') . '%';
  ?>
  <?= $secaoDivisor('Filtros dos indicadores migrados') ?>
  <form method="get" class="pa-filtro-gestor" data-pa-form-contextual="1" data-pa-bloco="filtros-dimensao" aria-label="Filtros de Unidade, Cargo e Centro de custo">
    <?php foreach (array_diff_key($estadoLinksAba, ['unidade' => 1, 'cargo' => 1, 'centro_custo' => 1]) + ['aba' => 'turnover'] as $campoCtx => $valorCtx): ?>
      <input type="hidden" name="<?= Security::e($campoCtx) ?>" value="<?= Security::e((string)$valorCtx) ?>">
    <?php endforeach; ?>
    <label class="pa-campo">
      <span class="pa-campo-rotulo">Unidade</span>
      <select name="unidade" class="pa-controle" data-pa-filtro-dimensao-select="1">
        <option value="">Todas as unidades</option>
        <?php foreach ($ctxTurnover['opcoes_dimensao']['unidades'] as $opUnidade): ?>
          <option value="<?= Security::e($opUnidade['codigo_unidade']) ?>" <?= $ctxTurnover['unidade'] === (string)$opUnidade['codigo_unidade'] ? 'selected' : '' ?>><?= Security::e($opUnidade['unidade'] ?? $opUnidade['codigo_unidade']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="pa-campo">
      <span class="pa-campo-rotulo">Cargo</span>
      <select name="cargo" class="pa-controle" data-pa-filtro-dimensao-select="1">
        <option value="">Todos os cargos</option>
        <?php foreach ($ctxTurnover['opcoes_dimensao']['cargos'] as $opCargo): ?>
          <option value="<?= Security::e($opCargo) ?>" <?= $ctxTurnover['cargo'] === $opCargo ? 'selected' : '' ?>><?= Security::e($opCargo) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="pa-campo">
      <span class="pa-campo-rotulo">Centro de custo</span>
      <select name="centro_custo" class="pa-controle" data-pa-filtro-dimensao-select="1">
        <option value="">Todos os centros de custo</option>
        <?php foreach ($ctxTurnover['opcoes_dimensao']['centrosCusto'] as $opCentro): ?>
          <option value="<?= Security::e($opCentro) ?>" <?= $ctxTurnover['centro_custo'] === $opCentro ? 'selected' : '' ?>><?= Security::e($opCentro) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <noscript><button type="submit" class="pa-aplicar">Aplicar</button></noscript>
    <p class="text-[11px] text-text-muted">Valem só para os blocos abaixo (Turnover Precoce, Motivos, Permanência, Turnover Acumulado e quadro por dimensão), combinados com Empresa, Setor e Sexo; não alteram os KPIs nem as tabelas acima.</p>
  </form>
  <?= $secaoDivisor('Permanência e motivos') ?>
  <section class="grid grid-cols-1 items-stretch gap-4 md:grid-cols-2 xl:grid-cols-3" aria-label="Turnover precoce, motivos de rescisão e tempo de permanência" data-pa-bloco="permanencia">
    <article class="flex flex-col rounded-ds-lg border border-border bg-surface p-4 shadow-resting" data-pa-bloco="turnover-precoce">
      <h2 class="text-ds-h3 text-text-primary">Turnover Precoce</h2>
      <p class="text-[11px] text-text-secondary">Desligamentos do período com até 90 dias de casa, sobre o total de desligamentos do período (não é taxa de turnover) · faixas de permanência na saída</p>
      <?php if ($tp['total_desligamentos'] > 0): ?>
        <p class="mt-3 text-[2rem] font-bold leading-none text-text-primary" data-pa-precoce-percentual><?= $fmtPct1($tp['percentual_precoce']) ?></p>
        <p class="mt-1 text-[11px] text-text-secondary"><?= $fmtN($tp['precoces']) ?> de <?= $fmtN($tp['total_desligamentos']) ?> desligamento(s)</p>
        <div class="mt-3 space-y-2">
          <?php foreach ($tp['faixas'] as $faixa): ?>
            <?= dashboard_bar_row($faixa['label'], $faixa['quantidade'], max(1, max(array_column($tp['faixas'], 'quantidade'))), $faixa['quantidade'] . ' (' . number_format($faixa['percentual'], 1, ',', '.') . '%)', 'bg-primary-400') ?>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <?= $estadoVazio('Nenhum desligamento no período selecionado.', 'exit', true) ?>
      <?php endif; ?>
    </article>

    <article class="flex flex-col rounded-ds-lg border border-border bg-surface p-4 shadow-resting" data-pa-bloco="motivos-rescisao">
      <h2 class="text-ds-h3 text-text-primary">Motivos de Rescisão</h2>
      <p class="text-[11px] text-text-secondary">Descrição oficial do METADADOS, sem renomear (detalha as categorias de "Desligamentos por Motivo") · principais 8</p>
      <?php if ($painel['motivos_rescisao'] === []): ?>
        <?= $estadoVazio('Nenhum desligamento no período selecionado.', 'exit', true) ?>
      <?php else: ?>
        <?php $maxMotivoDescricao = max(array_column($painel['motivos_rescisao'], 'quantidade')); ?>
        <div class="mt-3 space-y-2">
          <?php foreach (array_slice($painel['motivos_rescisao'], 0, 8) as $motivoRescisao): ?>
            <?= dashboard_bar_row($motivoRescisao['motivo'], $motivoRescisao['quantidade'], $maxMotivoDescricao, $motivoRescisao['quantidade'] . ' (' . number_format($motivoRescisao['percentual'], 1, ',', '.') . '%)', 'bg-primary-400') ?>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </article>

    <article class="flex flex-col rounded-ds-lg border border-border bg-surface p-4 shadow-resting md:col-span-2 xl:col-span-1" data-pa-bloco="tempo-permanencia">
      <h2 class="text-ds-h3 text-text-primary">Tempo de Permanência</h2>
      <p class="text-[11px] text-text-secondary">Colaboradores ativos em <?= Security::e($painel['periodo']['fim']->format('d/m/Y')) ?> · mediana ao lado da média (poucos contratos muito antigos distorceriam a média sozinha)</p>
      <?php if ($permanencia['faixas'] === []): ?>
        <?= $estadoVazio('Sem colaboradores ativos para calcular o tempo de permanência.', 'clock', true) ?>
      <?php else: ?>
        <div class="mt-3 flex gap-6">
          <div>
            <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Média</p>
            <p class="text-2xl font-bold text-text-primary"><?= number_format($permanencia['media_dias'] / 30, 1, ',', '.') ?> meses</p>
          </div>
          <div>
            <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Mediana</p>
            <p class="text-2xl font-bold text-text-primary"><?= number_format($permanencia['mediana_dias'] / 30, 1, ',', '.') ?> meses</p>
          </div>
        </div>
        <?php $maxFaixaPermanencia = max(1, max(array_column($permanencia['faixas'], 'quantidade'))); ?>
        <div class="mt-3 space-y-2">
          <?php foreach ($permanencia['faixas'] as $faixaPermanencia): ?>
            <?= dashboard_bar_row($faixaPermanencia['label'], $faixaPermanencia['quantidade'], $maxFaixaPermanencia, $faixaPermanencia['quantidade'] . ' (' . number_format($faixaPermanencia['percentual'], 1, ',', '.') . '%)', 'bg-primary-400') ?>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </article>
  </section>

  <?php
    // Turnover Acumulado no Ano — metodologia PRÓPRIA: desligamentos desde 01/01 ÷ média dos headcounts de fechamento de
    // jan até o mês de referência × 100. Headcount sobre a população consolidada (correção D01); ano de referência próprio.
    $acumulado = $painel['turnover_acumulado_anual'];
  ?>
  <?php if ($acumulado !== null): ?>
    <?= $secaoDivisor('Turnover anual sobre quadro médio') ?>
    <section class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting" aria-labelledby="pa-acumulado-titulo" data-pa-bloco="turnover-acumulado">
      <div class="mb-3 flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0 flex-1">
          <h2 id="pa-acumulado-titulo" class="text-ds-h3 text-text-primary">Turnover anual sobre quadro médio</h2>
          <p class="text-[11px] text-text-secondary">TO acumulado = desligamentos desde janeiro ÷ média dos headcounts de fechamento mensais desde janeiro × 100. Metodologia própria: não é o Turnover do Período (que usa os colaboradores no período) e não muda com o período do filtro geral — só com o ano de referência ao lado; respeita Empresa, Setor e Sexo.</p>
          <p class="text-[11px] text-text-secondary">Os desligamentos aqui são a contagem histórica de contratos do METADADOS (inclui rescisões técnicas de transferência por recontratação), por isso podem diferir do KPI Desligamentos do período.</p>
        </div>
        <form method="get" class="pa-filtro-gestor" data-pa-form-contextual="1">
          <?php foreach (array_diff_key($estadoLinksAba, ['ano_acumulado' => 1]) + ['aba' => 'turnover'] as $campoCtx => $valorCtx): ?>
            <input type="hidden" name="<?= Security::e($campoCtx) ?>" value="<?= Security::e((string)$valorCtx) ?>">
          <?php endforeach; ?>
          <label class="pa-campo">
            <span class="pa-campo-rotulo">Ano de referência</span>
            <select name="ano_acumulado" class="pa-controle" data-pa-ano-acumulado-select="1">
              <?php foreach ($ctxTurnover['anos_acumulado'] as $anoOpcao => $rotuloAno): ?>
                <option value="<?= (int)$anoOpcao ?>" <?= (int)$anoOpcao === $anoAcumuladoSel ? 'selected' : '' ?>><?= Security::e($rotuloAno) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <noscript><button type="submit" class="pa-aplicar">Aplicar</button></noscript>
        </form>
      </div>

      <?php if ($acumulado['resumo'] === null): ?>
        <?= $estadoVazio('Ainda não há meses apurados para o ano de referência.', 'clock') ?>
      <?php else: ?>
        <?php
          $resumoAcumulado = $acumulado['resumo'];
          $pontosComBase = array_values(array_filter($acumulado['meses'], static fn(array $m): bool => $m['taxa'] !== null));
        ?>
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
          <div class="pa-segmento flex-col items-start">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">TO acumulado <?= (int)$acumulado['ano'] ?></p>
            <p class="pa-segmento-valor" data-pa-acumulado-taxa><?= Security::e($fmtPctOuSemBase($resumoAcumulado['taxa'])) ?></p>
            <p class="text-[11px] text-text-secondary">jan a <?= Security::e($resumoAcumulado['competencia']) ?></p>
          </div>
          <div class="pa-segmento flex-col items-start">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Período considerado</p>
            <p class="text-base font-bold text-text-primary"><?= Security::e($acumulado['inicio']->format('d/m/Y') . ' a ' . $acumulado['fim']->format('d/m/Y')) ?></p>
            <p class="text-[11px] text-text-secondary"><?= $acumulado['mes_em_andamento'] ? Security::e($resumoAcumulado['competencia']) . ' em andamento (dados até hoje)' : 'meses completos' ?></p>
          </div>
          <div class="pa-segmento flex-col items-start">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Desligamentos acumulados</p>
            <p class="pa-segmento-valor"><?= $fmtN($resumoAcumulado['desligados_acumulados']) ?></p>
            <p class="text-[11px] text-text-secondary">desde 01/01/<?= (int)$acumulado['ano'] ?></p>
          </div>
          <div class="pa-segmento flex-col items-start">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Média de ativos</p>
            <p class="pa-segmento-valor"><?= number_format($resumoAcumulado['media_ativos'], 1, ',', '.') ?></p>
            <p class="text-[11px] text-text-secondary">média dos headcounts de fechamento</p>
          </div>
        </div>

        <div class="mt-4">
          <?php if (count($pontosComBase) >= 2): ?>
            <?= dashboard_multi_line_chart(
              array_column($pontosComBase, 'competencia'),
              [['label' => 'TO acumulado', 'color' => $pa['brand500'], 'values' => array_column($pontosComBase, 'taxa'), 'rotulos' => 'picos']],
              '%', 1, 'Turnover anual sobre quadro médio ' . $acumulado['ano'] . ', por mês',
              ['fluido' => true, 'altura' => 260, 'eixo' => 'redondo']
          ) ?>
          <?php else: ?>
            <p class="px-4 py-6 text-center text-[12px] text-text-secondary">O gráfico aparece a partir do segundo mês com base de ativos; o demonstrativo abaixo já mostra o acumulado.</p>
          <?php endif; ?>
        </div>

        <details class="pa-demonstrativo mt-4" data-pa-demonstrativo-acumulado>
          <summary class="pa-demonstrativo-resumo">Ver demonstrativo mensal (<?= count($acumulado['meses']) ?> <?= count($acumulado['meses']) === 1 ? 'mês' : 'meses' ?>)</summary>
        <div class="responsive-table-wrap mt-3">
          <table class="min-w-full text-xs" data-pa-tabela-acumulado>
            <caption class="sr-only">Demonstrativo mensal do turnover anual sobre quadro médio <?= (int)$acumulado['ano'] ?></caption>
            <thead>
              <tr class="border-b border-border text-left text-text-secondary">
                <th scope="col" class="whitespace-nowrap px-2 py-1.5 font-semibold">Competência</th>
                <th scope="col" class="whitespace-nowrap px-2 py-1.5 text-right font-semibold">Headcount no fechamento</th>
                <th scope="col" class="whitespace-nowrap px-2 py-1.5 text-right font-semibold">Desligados no mês</th>
                <th scope="col" class="whitespace-nowrap px-2 py-1.5 text-right font-semibold">Desligados acumulados</th>
                <th scope="col" class="whitespace-nowrap px-2 py-1.5 text-right font-semibold">Média de ativos acumulada</th>
                <th scope="col" class="whitespace-nowrap px-2 py-1.5 text-right font-semibold">TO acumulado (%)</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($acumulado['meses'] as $mesAcumulado): ?>
                <tr class="border-b border-border">
                  <th scope="row" class="whitespace-nowrap px-2 py-1.5 text-left font-medium text-text-primary"><?= Security::e($mesAcumulado['competencia']) ?><?= $mesAcumulado['parcial'] ? ' (até ' . Security::e($mesAcumulado['fechamento']->format('d/m')) . ')' : '' ?></th>
                  <td class="px-2 py-1.5 text-right text-text-primary"><?= $fmtN($mesAcumulado['headcount_fechamento']) ?></td>
                  <td class="px-2 py-1.5 text-right text-text-primary"><?= $fmtN($mesAcumulado['desligados_mes']) ?></td>
                  <td class="px-2 py-1.5 text-right text-text-primary"><?= $fmtN($mesAcumulado['desligados_acumulados']) ?></td>
                  <td class="px-2 py-1.5 text-right text-text-primary"><?= number_format($mesAcumulado['media_ativos'], 1, ',', '.') ?></td>
                  <td class="px-2 py-1.5 text-right font-semibold text-text-primary"><?= Security::e($fmtPctOuSemBase($mesAcumulado['taxa'])) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        </details>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <?php
    $quadro = $painel['quadro_dimensoes'][$dimensaoQuadro] ?? ['headcount' => [], 'turnover' => []];
    $turnoverComBase = array_values(array_filter($quadro['turnover'], static fn(array $i): bool => $i['ativos_periodo'] > 0));
  ?>
  <?= $secaoDivisor('Quadro por ' . mb_strtolower($rotulosDimensao[$dimensaoQuadro] ?? 'dimensão')) ?>
  <section class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting" aria-labelledby="pa-quadro-titulo" data-pa-bloco="quadro-dimensao">
    <div class="mb-3 flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0 flex-1">
        <h2 id="pa-quadro-titulo" class="text-ds-h3 text-text-primary">Headcount e Turnover por <?= Security::e(mb_strtolower($rotulosDimensao[$dimensaoQuadro] ?? 'dimensão')) ?></h2>
        <p class="text-[11px] text-text-secondary">Headcount no fechamento = colaboradores ativos em <?= Security::e($painel['periodo']['fim']->format('d/m/Y')) ?> · Turnover = desligamentos do período ÷ colaboradores no período de cada <?= Security::e(mb_strtolower($rotulosDimensao[$dimensaoQuadro] ?? 'grupo')) ?> (mesma fórmula do Turnover do Período) · Empresa e Setor têm cards próprios acima · 10 maiores</p>
      </div>
      <form method="get" class="pa-filtro-gestor" data-pa-form-contextual="1">
        <?php foreach (array_diff_key($estadoLinksAba, ['dimensao_quadro' => 1]) + ['aba' => 'turnover'] as $campoCtx => $valorCtx): ?>
          <input type="hidden" name="<?= Security::e($campoCtx) ?>" value="<?= Security::e((string)$valorCtx) ?>">
        <?php endforeach; ?>
        <label class="pa-campo">
          <span class="pa-campo-rotulo">Dimensão</span>
          <select name="dimensao_quadro" class="pa-controle" data-pa-dimensao-quadro-select="1">
            <?php foreach ($rotulosDimensao as $chaveDim => $rotuloDim): ?>
              <option value="<?= Security::e($chaveDim) ?>" <?= $dimensaoQuadro === $chaveDim ? 'selected' : '' ?>><?= Security::e($rotuloDim) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <noscript><button type="submit" class="pa-aplicar">Aplicar</button></noscript>
      </form>
    </div>
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
      <div data-pa-quadro-headcount>
        <h3 class="mb-3 text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Headcount no fechamento</h3>
        <?php if ($quadro['headcount'] === []): ?>
          <?= $estadoVazio('Sem colaboradores ativos nesta dimensão.', 'users') ?>
        <?php else: ?>
          <?php $maxQuadro = max(array_column($quadro['headcount'], 'quantidade')); ?>
          <div class="space-y-2">
            <?php foreach (array_slice($quadro['headcount'], 0, 10) as $item): ?>
              <?= dashboard_bar_row($item['label'], $item['quantidade'], $maxQuadro, $item['quantidade'] . ' (' . number_format($item['percentual'], 1, ',', '.') . '%)', 'bg-primary-400') ?>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
      <div data-pa-quadro-turnover>
        <h3 class="mb-3 text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Turnover no período (taxa)</h3>
        <?php if ($turnoverComBase === []): ?>
          <?= $estadoVazio('Sem colaboradores no período nesta dimensão.', 'clock') ?>
        <?php else: ?>
          <?php $maxTaxaQuadro = max(1, max(array_column($turnoverComBase, 'taxa'))); ?>
          <div class="space-y-2">
            <?php foreach (array_slice($turnoverComBase, 0, 10) as $item): ?>
              <?= dashboard_bar_row($item['label'] === RhIndicadoresService::NAO_INFORMADO ? 'Não informado' : $item['label'], $item['taxa'], $maxTaxaQuadro, number_format($item['taxa'], 1, ',', '.') . '% (' . $item['desligamentos'] . ' desligamento(s))', 'bg-primary-600') ?>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </section>
  <?php endif; /* podeVerIndicadoresRh */ ?>

  <!-- Entrevistas de Desligamento: visão executiva (Etapa 3, 2026-09) — reaproveita INTEGRALMENTE
       DashboardEntrevistaDesligamentoService::montarPainel(). "Motivo apontado na entrevista" é a
       RESPOSTA do ex-colaborador — nunca confundir com "Desligamentos por Motivo" acima, que é o
       motivo FORMAL do RHCONTRATOS (§16 da Etapa 3). Só o período se aplica: "Unidade" deste
       dashboard é mais fina que o filtro global de Empresa (empresa+unidade física), sem
       correspondência segura — fica sempre consolidado, todas as unidades. Etapa C (2026-11): logo abaixo dos
       desligamentos; a contagem de desligamentos da entrevista (base própria, todas as unidades) virou a legenda
       de "Entrevistas Geradas" em vez de um KPI repetido ao lado do KPI de Desligamentos do painel. -->
  <?php $ed = $painel['entrevista_desligamento']['executivo']; ?>
  <?php $edMotivos = $painel['entrevista_desligamento']['motivos']; ?>
  <section class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting" aria-labelledby="pa-entrevistas-titulo">
    <h2 id="pa-entrevistas-titulo" class="text-ds-h3 text-text-primary">Entrevistas de Desligamento</h2>
    <p class="text-[11px] text-text-secondary">Consolidado de todas as unidades (filtro de Empresa não se aplica aqui — ver Dashboard da Entrevista de Desligamento para o detalhamento por Unidade/Cargo)</p>
    <div class="mt-3 space-y-4">
      <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
        <div class="rounded-ds-md bg-background p-3">
          <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Entrevistas Geradas</p>
          <p class="mt-1 text-xl font-bold text-text-primary"><?= $fmtN($ed['geradas']) ?></p>
          <p class="text-[11px] text-text-secondary">base: <?= $fmtN($ed['desligamentos']) ?> desligamento(s) no período, todas as unidades</p>
        </div>
        <div class="rounded-ds-md bg-background p-3">
          <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Entrevistas Respondidas</p>
          <p class="mt-1 text-xl font-bold text-text-primary"><?= $fmtN($ed['respondidas']) ?></p>
          <p class="text-[11px] text-text-secondary"><?= $ed['taxa_resposta'] === null ? 'Sem base' : number_format($ed['taxa_resposta'], 1, ',', '.') . '% de taxa de resposta' ?></p>
        </div>
        <div class="rounded-ds-md bg-background p-3">
          <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">eNPS</p>
          <p class="mt-1 text-xl font-bold text-text-primary"><?= $ed['enps']['valor'] === null ? 'Sem base' : (($ed['enps']['valor'] > 0 ? '+' : '') . number_format($ed['enps']['valor'], 1, ',', '.')) ?></p>
          <p class="text-[11px] text-text-secondary"><?= (int)$ed['enps']['n'] ?> resposta(s)</p>
        </div>
      </div>
      <div>
        <h3 class="text-sm font-semibold text-text-primary">Motivo apontado na entrevista</h3>
        <p class="text-[11px] text-text-secondary">Resposta do ex-colaborador na Entrevista de Desligamento — diferente do motivo formal da rescisão (ver "Desligamentos por Motivo" acima)</p>
        <?php if ($edMotivos['total'] === 0): ?>
          <?= $estadoVazio('Nenhum motivo declarado no período.', 'exit') ?>
        <?php else: ?>
          <?php $maxMotivoEd = max(array_column($edMotivos['itens'], 'quantidade')) ?: 1; ?>
          <div class="mt-3 space-y-2">
            <?php foreach ($edMotivos['itens'] as $m): ?>
              <?= dashboard_bar_row($m['rotulo'], $m['quantidade'], $maxMotivoEd, $m['quantidade'] . ' · ' . number_format($m['percentual'], 1, ',', '.') . '%', 'bg-primary-500') ?>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </section>
  </div>

  <?= $abrirPainelAba('recrutamento') ?>
  <!-- Recrutamento e Seleção: visão executiva (Etapa 3, 2026-09) — reaproveita INTEGRALMENTE
       RecrutamentoIndicadoresService::montarPainel() via PeopleAnalyticsService::montarRecrutamentoExecutivo();
       nenhum cálculo de Funil/Tempo por Etapa/Vagas é duplicado aqui. Só Empresa e período se
       aplicam (Setor/Sexo/Motivo não têm relação segura com Recrutamento). -->
  <?= $secaoDivisor('Recrutamento e Seleção') ?>

  <?php $rec = $painel['recrutamento']; ?>
  <?php if (!$rec['disponivel']): ?>
    <section class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting">
      <?= $estadoVazio('A Empresa selecionada ainda não tem correspondência no catálogo local de Recrutamento — indicadores de Recrutamento ficam indisponíveis para este filtro.', 'refresh') ?>
    </section>
  <?php else: ?>
    <section class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
      <div class="rounded-ds-lg border border-border bg-surface p-3.5">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Anúncios Ativos</p>
        <p class="mt-1 text-xl font-bold text-text-primary"><?= $fmtN($rec['vagas']['anuncios_ativos']) ?></p>
        <p class="text-[11px] text-text-secondary"><?= $fmtN($rec['vagas']['posicoes_solicitadas']) ?> posições solicitadas</p>
      </div>
      <div class="rounded-ds-lg border border-border bg-surface p-3.5">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Vagas Fechadas</p>
        <p class="mt-1 text-xl font-bold text-text-primary"><?= $fmtN($rec['vagas']['fechadas_no_periodo']) ?></p>
        <p class="text-[11px] text-text-secondary">no período</p>
      </div>
      <div class="rounded-ds-lg border border-border bg-surface p-3.5">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Candidatos no Processo</p>
        <p class="mt-1 text-xl font-bold text-text-primary"><?= $fmtN($rec['candidatos_cohort']) ?></p>
        <p class="text-[11px] text-text-secondary">coorte do período</p>
      </div>
      <div class="rounded-ds-lg border border-border bg-surface p-3.5">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Admitidos via Recrutamento</p>
        <p class="mt-1 text-xl font-bold text-text-primary"><?= $fmtN($rec['admitidos']) ?></p>
      </div>
      <div class="rounded-ds-lg border border-border bg-surface p-3.5">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-text-secondary">Tempo Médio de Contratação</p>
        <p class="mt-1 text-xl font-bold text-text-primary"><?= $rec['tempo_contratacao']['media_dias'] === null ? 'Dados insuficientes' : number_format($rec['tempo_contratacao']['media_dias'], 1, ',', '.') . ' dias' ?></p>
      </div>
    </section>

    <section class="grid grid-cols-1 gap-4 xl:grid-cols-2">
      <article class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting">
        <h2 class="text-ds-h3 text-text-primary">Funil de Recrutamento</h2>
        <p class="text-[11px] text-text-secondary">Candidatos da coorte do período com passagem real por cada etapa</p>
        <?php if ($rec['funil'] === [] || $rec['candidatos_cohort'] === 0): ?>
          <?= $estadoVazio('Nenhuma candidatura no período/filtros selecionados.', 'refresh') ?>
        <?php else: ?>
          <?php $maxFunilPa = $rec['funil'][0]['quantidade'] ?: 1; ?>
          <div class="mt-3 space-y-2.5">
            <?php foreach ($rec['funil'] as $etapa): ?>
              <?= dashboard_bar_row($etapa['label'], $etapa['quantidade'], $maxFunilPa, (string)$etapa['quantidade'], 'bg-primary-600') ?>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </article>

      <article class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting">
        <h2 class="text-ds-h3 text-text-primary">Tempo Médio por Etapa</h2>
        <p class="text-[11px] text-text-secondary">Só passagens concluídas (entrada → próxima movimentação) entram na média</p>
        <?php $mediasEtapaPa = array_map(static fn(array $e): float => $e['media_dias'] ?? 0.0, $rec['tempo_por_etapa']); ?>
        <?php $maxTempoPa = $mediasEtapaPa !== [] ? (max($mediasEtapaPa) ?: 1) : 1; ?>
        <div class="mt-3 space-y-2.5">
          <?php foreach ($rec['tempo_por_etapa'] as $etapa): ?>
            <?= dashboard_bar_row(
                $etapa['label'], $etapa['media_dias'] ?? 0.0, $maxTempoPa,
                $etapa['media_dias'] === null ? 'Dados insuficientes' : number_format($etapa['media_dias'], 1, ',', '.') . ' dias',
                'bg-primary-400'
            ) ?>
          <?php endforeach; ?>
        </div>
      </article>
    </section>
  <?php endif; ?>

  </div>

  <?= $abrirPainelAba('desenvolvimento') ?>
  <!-- Avaliações e Desenvolvimento (Etapa 9, 2026-09): Experiência 45/90, Desempenho, Feedback, PDI
       e Cobertura de Desenvolvimento — fonte real (avaliacoes_experiencia/avaliacoes_desempenho/
       feedbacks/pdis/pdi_origens), nunca o legado solicitacoes_vaga.avaliacao_90_dias. Densidade
       contida (3-5 KPIs/subseção, 1-2 gráficos fortes) — o detalhe operacional completo de cada
       domínio fica nos módulos próprios (/admin/pdis, /admin/avaliacoes-desenvolvimento, etc.). -->
  <?= $secaoDivisor('Avaliações e Desenvolvimento') ?>

  <?php $ad = $painel['avaliacoes_desenvolvimento']; ?>
  <section class="grid grid-cols-1 gap-4 lg:grid-cols-2">
    <article class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting">
      <h2 class="text-ds-h3 text-text-primary">Avaliação de Experiência (45/90 dias)</h2>
      <div class="mt-2.5 grid grid-cols-2 gap-2 text-center sm:grid-cols-4">
        <div class="rounded-ds-md bg-background p-2">
          <p class="text-xl font-bold text-text-primary"><?= $fmtN(($ad['experiencia']['realizadas_por_tipo']['45'] ?? 0) + ($ad['experiencia']['realizadas_por_tipo']['90'] ?? 0)) ?></p>
          <p class="text-[11px] text-text-secondary">Realizadas no período</p>
        </div>
        <div class="rounded-ds-md bg-background p-2">
          <p class="text-xl font-bold text-warning"><?= $fmtN($ad['experiencia']['pendentes']) ?></p>
          <p class="text-[11px] text-text-secondary">Pendentes</p>
        </div>
        <div class="rounded-ds-md bg-background p-2">
          <p class="text-xl font-bold text-danger"><?= $fmtN($ad['experiencia']['vencidas']) ?></p>
          <p class="text-[11px] text-text-secondary">Vencidas</p>
        </div>
        <div class="rounded-ds-md bg-background p-2">
          <p class="text-xl font-bold text-text-primary"><?= $fmtN($ad['experiencia']['aguardando_ciencia']) ?></p>
          <p class="text-[11px] text-text-secondary">Aguardando ciência</p>
        </div>
      </div>
      <p class="mt-2 text-[11px] text-text-secondary">Realizadas no período: <?= $fmtN($ad['experiencia']['realizadas_por_tipo']['45'] ?? 0) ?> do tipo 45 dias · <?= $fmtN($ad['experiencia']['realizadas_por_tipo']['90'] ?? 0) ?> do tipo 90 dias.</p>
      <?php if ($ad['experiencia']['pareceres'] === []): ?>
        <?= $estadoVazio('Nenhuma avaliação de experiência concluída no período.', 'book') ?>
      <?php else: ?>
        <?php $rotulosParecer = ['apto_efetivacao' => 'Apto à efetivação', 'efetivacao_acompanhamento' => 'Efetivação c/ acompanhamento', 'prorrogacao_experiencia' => 'Prorrogação', 'nao_recomendado' => 'Não recomendado']; ?>
        <?php $maxParecer = max($ad['experiencia']['pareceres']) ?: 1; ?>
        <div class="mt-3 space-y-2">
          <?php foreach ($ad['experiencia']['pareceres'] as $parecer => $qtd): ?>
            <?= dashboard_bar_row($rotulosParecer[$parecer] ?? $parecer, $qtd, $maxParecer, (string)$qtd, 'bg-primary-500') ?>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </article>

    <article class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting">
      <h2 class="text-ds-h3 text-text-primary">Avaliação de Desempenho</h2>
      <div class="mt-2.5 grid grid-cols-2 gap-2 text-center sm:grid-cols-4">
        <div class="rounded-ds-md bg-background p-2">
          <p class="text-xl font-bold text-text-primary"><?= $fmtN($ad['desempenho']['concluidas']) ?></p>
          <p class="text-[11px] text-text-secondary">Concluídas no período</p>
        </div>
        <div class="rounded-ds-md bg-background p-2">
          <p class="text-xl font-bold text-text-primary"><?= $ad['desempenho']['media_nota_atual'] === null ? '—' : number_format($ad['desempenho']['media_nota_atual'], 1, ',', '.') ?></p>
          <p class="text-[11px] text-text-secondary">Nota atual média</p>
        </div>
        <div class="rounded-ds-md bg-background p-2">
          <p class="text-xl font-bold text-text-primary"><?= $ad['desempenho']['media_nota_esperada'] === null ? '—' : number_format($ad['desempenho']['media_nota_esperada'], 1, ',', '.') ?></p>
          <p class="text-[11px] text-text-secondary">Nota esperada média</p>
        </div>
        <div class="rounded-ds-md bg-background p-2">
          <p class="text-xl font-bold text-warning"><?= $ad['desempenho']['gap_medio'] === null ? '—' : number_format($ad['desempenho']['gap_medio'], 1, ',', '.') ?></p>
          <p class="text-[11px] text-text-secondary">GAP médio</p>
        </div>
      </div>
      <?php if ($ad['desempenho']['resultados'] === []): ?>
        <?= $estadoVazio('Nenhuma avaliação de desempenho concluída no período.', 'target') ?>
      <?php else: ?>
        <?php $rotulosResultado = ['supera_expectativas' => 'Supera expectativas', 'atende_expectativas' => 'Atende expectativas', 'atende_parcialmente' => 'Atende parcialmente', 'nao_atende' => 'Não atende']; ?>
        <?php $maxResultado = max($ad['desempenho']['resultados']) ?: 1; ?>
        <div class="mt-3 space-y-2">
          <?php foreach ($ad['desempenho']['resultados'] as $resultado => $qtd): ?>
            <?= dashboard_bar_row($rotulosResultado[$resultado] ?? $resultado, $qtd, $maxResultado, (string)$qtd, 'bg-primary-400') ?>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </article>

    <article class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting">
      <h2 class="text-ds-h3 text-text-primary">Feedback</h2>
      <div class="mt-2.5 grid grid-cols-2 gap-2 text-center">
        <div class="rounded-ds-md bg-background p-2">
          <p class="text-xl font-bold text-text-primary"><?= $fmtN(array_sum($ad['feedback']['por_tipo'])) ?></p>
          <p class="text-[11px] text-text-secondary">Concluídos no período</p>
        </div>
        <div class="rounded-ds-md bg-background p-2">
          <p class="text-xl font-bold text-warning"><?= $fmtN($ad['feedback']['desenvolvimento_necessario']) ?></p>
          <p class="text-[11px] text-text-secondary">Com "Desenvolvimento Necessário"</p>
        </div>
      </div>
      <?php if ($ad['feedback']['valores_desenvolvimento_necessario'] === []): ?>
        <?= $estadoVazio('Nenhum valor cultural marcado como "Desenvolvimento Necessário" no período.', 'smile') ?>
      <?php else: ?>
        <?php $rotulosValor = ['respeito' => 'Respeito', 'honestidade' => 'Honestidade', 'lealdade' => 'Lealdade', 'etica' => 'Ética', 'ousadia' => 'Ousadia', 'coragem' => 'Coragem']; ?>
        <?php $maxValor = max(array_column($ad['feedback']['valores_desenvolvimento_necessario'], 'n')) ?: 1; ?>
        <p class="mt-3 text-[11px] text-text-secondary">Valores culturais mais incidentes em "Desenvolvimento Necessário"</p>
        <div class="mt-1.5 space-y-2">
          <?php foreach ($ad['feedback']['valores_desenvolvimento_necessario'] as $v): ?>
            <?= dashboard_bar_row($rotulosValor[$v['valor']] ?? $v['valor'], (int)$v['n'], $maxValor, (string)$v['n'], 'bg-warning') ?>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </article>

    <article class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting">
      <h2 class="text-ds-h3 text-text-primary">PDI — Plano de Desenvolvimento Individual</h2>
      <div class="mt-2.5 grid grid-cols-2 gap-2 text-center">
        <div class="rounded-ds-md bg-background p-2">
          <p class="text-xl font-bold text-text-primary"><?= $fmtN($ad['pdi']['ativos']) ?></p>
          <p class="text-[11px] text-text-secondary">Ativos (em andamento)</p>
        </div>
        <div class="rounded-ds-md bg-background p-2">
          <p class="text-xl font-bold text-success"><?= $fmtN($ad['pdi']['concluidos_periodo']) ?></p>
          <p class="text-[11px] text-text-secondary">Concluídos no período</p>
        </div>
      </div>
      <p class="mt-3 text-[11px] text-text-secondary">Vínculos de origem (um PDI pode ter mais de uma origem — cada vínculo conta na sua própria categoria)</p>
      <?php $vinculos = $ad['pdi']['vinculos_origem']; $totalVinculos = array_sum($vinculos); ?>
      <?php if ($totalVinculos === 0): ?>
        <?= $estadoVazio('Nenhum PDI vinculado a uma Avaliação/Feedback ainda.', 'academic') ?>
      <?php else: ?>
        <?php $rotulosOrigem = ['avaliacao_experiencia' => 'Avaliação de Experiência', 'feedback' => 'Feedback', 'avaliacao_desempenho' => 'Avaliação de Desempenho', 'manual' => 'Manual']; ?>
        <div class="mt-1.5 space-y-2">
          <?php foreach ($vinculos as $origem => $qtd): ?>
            <?php if ($qtd > 0): ?>
              <?= dashboard_bar_row($rotulosOrigem[$origem] ?? $origem, $qtd, max($vinculos), (string)$qtd, 'bg-primary-600') ?>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </article>
  </section>

  <section class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting">
    <h2 class="text-ds-h3 text-text-primary">Cobertura de Desenvolvimento</h2>
    <p class="text-[11px] text-text-secondary">Entre os documentos concluídos no período com sinal real de necessidade de desenvolvimento (parecer/resultado/GAP), quantos já geraram um PDI vinculado — nunca uma taxa sobre toda a população de colaboradores.</p>
    <?php $cob = $ad['cobertura_desenvolvimento']; ?>
    <?php if ($cob['total']['elegiveis'] === 0): ?>
      <?= $estadoVazio('Nenhum documento com sinal de necessidade de desenvolvimento no período.', 'smile') ?>
    <?php else: ?>
      <div class="mt-2.5 grid grid-cols-1 gap-2 sm:grid-cols-4">
        <div class="rounded-ds-md bg-background p-2 text-center sm:col-span-1">
          <p class="text-xl font-bold text-text-primary"><?= $cob['total']['percentual'] === null ? '—' : number_format($cob['total']['percentual'], 1, ',', '.') . '%' ?></p>
          <p class="text-[11px] text-text-secondary"><?= $fmtN($cob['total']['vinculados']) ?> de <?= $fmtN($cob['total']['elegiveis']) ?> documentos elegíveis já viraram PDI</p>
        </div>
        <div class="sm:col-span-3 grid grid-cols-3 gap-2 text-center">
          <div class="rounded-ds-md bg-background p-2">
            <p class="text-sm font-bold text-text-primary"><?= $fmtN($cob['experiencia']['vinculados']) ?>/<?= $fmtN($cob['experiencia']['elegiveis']) ?></p>
            <p class="text-[11px] text-text-secondary">Experiência</p>
          </div>
          <div class="rounded-ds-md bg-background p-2">
            <p class="text-sm font-bold text-text-primary"><?= $fmtN($cob['feedback']['vinculados']) ?>/<?= $fmtN($cob['feedback']['elegiveis']) ?></p>
            <p class="text-[11px] text-text-secondary">Feedback</p>
          </div>
          <div class="rounded-ds-md bg-background p-2">
            <p class="text-sm font-bold text-text-primary"><?= $fmtN($cob['desempenho']['vinculados']) ?>/<?= $fmtN($cob['desempenho']['elegiveis']) ?></p>
            <p class="text-[11px] text-text-secondary">Desempenho</p>
          </div>
        </div>
      </div>
    <?php endif; ?>
  </section>

  </div>

  <?= $abrirPainelAba('integracao') ?>
  <!-- Integração/Onboarding + NPS (Etapa 9, 2026-09): reaproveita INTEGRALMENTE
       DashboardIntegracaoService::montarPainel() — mesma fórmula de NPS do Dashboard de Integração
       próprio, nenhum cálculo paralelo. Sem filtro de Unidade nesta tela (fora do escopo).
       Gestor (Bloco 7, 2026-10, pedido do RH): único bloco do People Analytics que recebe o filtro
       — reaproveita o mesmo mecanismo seguro do Dashboard de Integração (Gestor -> Setores
       gerenciados -> codigo_setor). Headcount/Turnover/Admissões/Desligamentos/Recrutamento/
       Avaliações e os demais blocos desta tela NÃO são afetados — a correspondência deles com a
       dimensão Setor não foi auditada para suportar esse filtro com segurança nesta rodada. -->
  <?= $secaoDivisor('Integração / Onboarding') ?>
  <?php if (!empty($opcoesFiltro['gestores'] ?? [])): ?>
    <?php // Etapa B (2026-11): o Gestor saiu da barra global — só afeta este bloco. Com JavaScript a troca é por AJAX
          // (people-analytics-interativo.js); sem JavaScript, este formulário recarrega com todos os filtros + aba. ?>
    <form method="get" class="pa-filtro-gestor" data-pa-form-gestor="1">
      <?php foreach (array_diff_key($estadoLinksAba, ['gestor' => 1]) + ['aba' => 'integracao'] as $campoGestor => $valorGestor): ?>
        <input type="hidden" name="<?= Security::e($campoGestor) ?>" value="<?= Security::e((string)$valorGestor) ?>">
      <?php endforeach; ?>
      <label class="pa-campo">
        <span class="pa-campo-rotulo">Gestor</span>
        <select name="gestor" class="pa-controle" data-pa-gestor-select="1">
          <option value="">Todos os gestores</option>
          <?php foreach ($opcoesFiltro['gestores'] as $g): ?>
            <option value="<?= (int)$g['id'] ?>" <?= ($filtrosSelecionados['gestor'] ?? '') === (string)$g['id'] ? 'selected' : '' ?>><?= Security::e($g['nome']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <noscript><button type="submit" class="pa-aplicar">Aplicar</button></noscript>
      <?php if (empty($filtrosSelecionados['gestor'])): /* com Gestor escolhido, o aviso abaixo já explica o alcance */ ?>
        <p class="text-[11px] text-text-muted">Vale só para Integração/Onboarding.</p>
      <?php endif; ?>
    </form>
  <?php endif; ?>
  <?php if (!empty($filtrosSelecionados['gestor'])): ?>
    <p class="-mt-2 text-[11px] text-text-muted">Filtro de Gestor aplicado só a este bloco — os demais indicadores da página consideram todos os gestores.</p>
  <?php endif; ?>

  <?php $io = $painel['integracao_onboarding']; ?>
  <?php if ($io['amostra'] === 0 && $io['integracoes_realizadas'] === 0): ?>
    <?= $estadoVazio('Nenhuma integração realizada nem resposta de pesquisa no período/filtros selecionados.', 'users') ?>
  <?php else: ?>
    <?php
      // Etapa D (2026-12): 4 indicadores em cima (conceitos distintos, nunca um no lugar do outro) e, embaixo, a evolução
      // mensal (2/3) ao lado do NPS (1/3, rosca compacta). NPS: escala própria de −100 a +100; promotores/neutros/
      // detratores são CONTAGENS de respostas (nunca exibidas como percentual).
      $npsValor = $io['nps']['valor'];
      $fmtNps = static fn(?float $v): string => $v === null ? '—' : (($v > 0 ? '+' : '') . number_format($v, 1, ',', '.'));
      $indicadoresIntegracao = [
          ['rotulo' => 'Integrações realizadas', 'valor' => $fmtN($io['integracoes_realizadas']), 'apoio' => 'processos de onboarding concluídos'],
          ['rotulo' => 'Pesquisas respondidas', 'valor' => $fmtN($io['amostra']), 'apoio' => 'respostas recebidas no período'],
          ['rotulo' => 'Satisfação geral', 'valor' => $io['satisfacao_geral']['media'] === null ? '—' : number_format($io['satisfacao_geral']['media'], 1, ',', '.'),
           'apoio' => 'escala 1–5 · ' . $fmtN($io['satisfacao_geral']['n']) . ' resposta(s)'],
          ['rotulo' => 'Taxa de resposta', 'valor' => $io['fluxo_individual']['taxa_resposta'] === null ? 'Sem base' : number_format($io['fluxo_individual']['taxa_resposta'], 1, ',', '.') . '%',
           'apoio' => 'fluxo individual: ' . $fmtN($io['fluxo_individual']['respondidas']) . ' de ' . $fmtN($io['fluxo_individual']['geradas']) . ' geradas'],
      ];
    ?>
    <section class="grid grid-cols-2 gap-3 xl:grid-cols-4" aria-label="Indicadores de Integração/Onboarding">
      <?php foreach ($indicadoresIntegracao as $ind): ?>
        <div class="pa-kpi">
          <p class="pa-kpi-rotulo"><?= Security::e($ind['rotulo']) ?></p>
          <p class="pa-kpi-valor"><?= Security::e($ind['valor']) ?></p>
          <p class="pa-kpi-apoio"><?= Security::e($ind['apoio']) ?></p>
        </div>
      <?php endforeach; ?>
    </section>

    <section class="grid grid-cols-1 items-stretch gap-4 lg:grid-cols-3">
      <article class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting lg:col-span-2">
        <h2 class="text-ds-h3 text-text-primary">Evolução Mensal do NPS</h2>
        <p class="text-[11px] text-text-secondary">NPS de cada mês com respostas · escala fixa de −100 a +100</p>
        <?php if (count($io['mensal']['labels']) >= 2): ?>
          <div class="mt-2"><?= dashboard_multi_line_chart(
              $io['mensal']['labels'],
              [['label' => 'NPS', 'color' => $pa['brand500'], 'values' => $io['mensal']['nps']]],
              '', 1, 'NPS de Integração por mês', ['min' => -100, 'max' => 100, 'fluido' => true, 'altura' => 320, 'passo' => 50, 'zero_destacado' => true]
          ) ?></div>
        <?php else: ?>
          <?= $estadoVazio('A evolução aparece quando houver respostas em pelo menos dois meses do período.', 'smile') ?>
        <?php endif; ?>
      </article>

      <article class="flex flex-col rounded-ds-lg border border-border bg-surface p-4 shadow-resting" data-pa-nps>
        <h2 class="text-ds-h3 text-text-primary">NPS de Integração</h2>
        <p class="text-[11px] text-text-secondary">Escala de −100 a +100 · <?= $fmtN($io['amostra']) ?> resposta(s)</p>
        <?php if ($npsValor === null): ?>
          <?= $estadoVazio('Sem respostas de NPS no período/filtros selecionados.', 'smile') ?>
        <?php else: ?>
          <?php
            $totalNps = (int)$io['nps']['promotores'] + (int)$io['nps']['neutros'] + (int)$io['nps']['detratores'];
            $categoriasNps = [
                ['label' => 'Promotores (9–10)', 'rotulo' => 'Promotores', 'n' => (int)$io['nps']['promotores'], 'color' => $pa['brand500']],
                ['label' => 'Neutros (7–8)', 'rotulo' => 'Neutros', 'n' => (int)$io['nps']['neutros'], 'color' => '#9C9E92'],
                ['label' => 'Detratores (0–6)', 'rotulo' => 'Detratores', 'n' => (int)$io['nps']['detratores'], 'color' => '#B07A4A'],
            ];
          ?>
          <div class="pa-composicao">
            <ul class="pa-rosca-legenda" aria-label="Legenda do NPS">
              <?php foreach ($categoriasNps as $categoria): ?>
                <li><span class="inline-block h-2.5 w-2.5 flex-shrink-0 rounded-full" style="background:<?= Security::e($categoria['color']) ?>"></span><?= Security::e($categoria['label']) ?> <strong><?= $categoria['n'] ?> · <?= $totalNps > 0 ? number_format($categoria['n'] / $totalNps * 100, 0, ',', '.') : '0' ?>%</strong></li>
              <?php endforeach; ?>
            </ul>
            <div class="pa-rosca-grande">
              <?= dashboard_donut(array_map(static fn(array $c): array => ['label' => $c['rotulo'], 'value' => $c['n'], 'color' => $c['color']], $categoriasNps), 220, 26, ' resposta(s)', 0) ?>
              <div class="pa-rosca-centro"><b><?= Security::e($fmtNps($npsValor)) ?></b><span>NPS</span></div>
            </div>
            <p class="pa-rosca-rodape justify-center text-center">
              <?php if ($io['nps']['variacao_pontos'] !== null): ?>
                <?= ($io['nps']['variacao_pontos'] >= 0 ? '+' : '') . number_format($io['nps']['variacao_pontos'], 1, ',', '.') ?> pontos vs. comparativo (<?= Security::e($fmtNps($io['nps']['comparativo'])) ?>)
              <?php else: ?>
                sem comparativo disponível
              <?php endif; ?>
            </p>
          </div>
        <?php endif; ?>
      </article>
    </section>
  <?php endif; ?>

  </div>

  <?php if (is_array($listagem ?? null)): /* Lista nominal: só admin/RH (o controller não a consulta para viewer) */ ?>
  <?= $abrirPainelAba('colaboradores') ?>
  <!-- Colaboradores — listagem operacional, agora CONTEXTUAL (Etapa 2, §16/§17): a população
       muda conforme o contexto de interação (Ativos/Admitidos no período/Desligados no período),
       sempre respeitando os filtros interativos acumulados (empresa/setor/sexo/motivo). -->
  <?= $secaoDivisor('Colaboradores') ?>

  <?php
    $contextoLista = $filtrosInterativos['contexto_lista'] ?? 'ativos';
    $rotuloModo = ['ativos' => 'Colaboradores ativos', 'admitidos' => 'Admitidos no período', 'desligados' => 'Desligados no período'][$contextoLista] ?? 'Colaboradores ativos';
    $recapFiltros = [];
    if (($filtrosSelecionados['empresa'] ?? '') !== '' && isset($nomeEmpresa)) { $recapFiltros[] = 'Empresa: ' . $nomeEmpresa; }
    if (($filtrosSelecionados['setor'] ?? '') !== '' && isset($nomeSetor)) { $recapFiltros[] = 'Setor: ' . $nomeSetor; }
    if (($filtrosInterativos['sexo'] ?? '') !== '') {
        $recapFiltros[] = 'Sexo: ' . (['M' => 'Masculino', 'F' => 'Feminino', 'nao_informado' => 'Não informado'][$filtrosInterativos['sexo']] ?? $filtrosInterativos['sexo']);
    }
    if (($filtrosInterativos['motivo_categoria'] ?? '') !== '') { $recapFiltros[] = 'Motivo: ' . $filtrosInterativos['motivo_categoria']; }
    if (($filtrosInterativos['mes_evento'] ?? '') !== '') { $recapFiltros[] = 'Mês: ' . $filtrosInterativos['mes_evento']; }

    // Etapa E (2026-12): 7 colunas padrão + 5 opcionais no seletor "Colunas". Ordem canônica fixa; ocultar coluna é só
    // apresentação (NÃO é controle de acesso — a lista inteira já é exclusiva de Admin/RH). A escolha vive só em memória
    // no JS (sobrevive ao AJAX, volta ao padrão ao recarregar). Data de Desligamento é padrão no contexto "desligados".
    // O CSV continua com as 12 colunas, independentemente desta escolha.
    $listagemColunas = [
        'nome' => ['Nome', false], 'empresa' => ['Empresa', false], 'unidade' => ['Unidade', true],
        'setor' => ['Setor', false], 'cargo' => ['Cargo', false], 'sexo' => ['Sexo', true],
        'admissao' => ['Admissão', false], 'data_desligamento' => ['Data de Desligamento', true],
        'tempo_empresa' => ['Tempo de Empresa', false], 'situacao' => ['Situação', false],
        'centro_custo' => ['Centro de Custo', true], 'gestor_imediato' => ['Gestor Imediato', true],
    ];
    $colunaVisivelPadrao = static fn(string $chave, bool $opcional): bool => !$opcional || ($chave === 'data_desligamento' && $contextoLista === 'desligados');
  ?>

  <section class="rounded-ds-lg border border-border bg-surface p-4 shadow-resting">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="text-ds-h3 text-text-primary"><?= Security::e($rotuloModo) ?></h2>
        <p class="text-[11px] text-text-secondary">
          <?= $fmtN($listagem['total']) ?> colaborador(es)<?= $recapFiltros !== [] ? ' · ' . Security::e(implode(' · ', $recapFiltros)) : '' ?>
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <?php if ($listagem['items'] !== []): ?>
        <!-- Seletor de colunas: depende de JS (fica oculto sem ele; a tabela mostra o padrão). -->
        <details class="pa-colunas" data-pa-colunas hidden>
          <summary class="pa-colunas-botao">Colunas <span class="pa-colunas-contagem" data-pa-colunas-contagem hidden></span></summary>
          <div class="pa-colunas-painel" role="group" aria-labelledby="pa-colunas-titulo">
            <p id="pa-colunas-titulo" class="pa-colunas-titulo">Colunas opcionais</p>
            <?php foreach ($listagemColunas as $chaveColuna => [$rotuloColuna, $colunaOpcional]): ?>
              <?php if (!$colunaOpcional) { continue; } ?>
              <label class="pa-colunas-opcao">
                <input type="checkbox" value="<?= Security::e($chaveColuna) ?>" data-pa-coluna-opcao autocomplete="off"<?= $colunaVisivelPadrao($chaveColuna, true) ? ' checked' : '' ?>>
                <span><?= Security::e($rotuloColuna) ?></span>
              </label>
            <?php endforeach; ?>
            <button type="button" class="pa-colunas-restaurar" data-pa-colunas-restaurar>Restaurar padrão</button>
            <p class="pa-colunas-nota">Vale até recarregar a página. O CSV sempre traz todas as colunas.</p>
          </div>
        </details>
        <?php endif; ?>
        <form method="get" class="flex items-center gap-1.5" data-pa-form-por-pagina="1">
          <?php
          $listagemCamposOcultos = [
              'periodo' => $periodoSelecionado, 'mes' => $periodoParams['mes'], 'ano' => $periodoParams['ano'],
              'data_inicio' => $periodoParams['data_inicio'], 'data_fim' => $periodoParams['data_fim'],
              'comparativo' => $comparativoSelecionado,
              'empresa' => $filtrosSelecionados['empresa'], 'setor' => $filtrosSelecionados['setor'],
              'sexo' => $filtrosInterativos['sexo'], 'motivo' => $filtrosInterativos['motivo_categoria'],
              'contexto_lista' => $filtrosInterativos['contexto_lista'], 'mes_evento' => $filtrosInterativos['mes_evento'],
          ];
          // Navegação da lista (por página/paginação, inclusive sem JavaScript): além dos campos acima, preserva o Gestor
          // (correção 2026-11 — antes ele se perdia aqui) e a aba. A exportação CSV continua usando só $listagemCamposOcultos.
          $listagemCamposNavegacao = $listagemCamposOcultos + ['gestor' => $filtrosSelecionados['gestor'] ?? '', 'aba' => 'colaboradores'];
          ?>
          <?php foreach ($listagemCamposNavegacao as $campo => $valor): ?>
            <input type="hidden" name="<?= Security::e($campo) ?>" value="<?= Security::e($valor) ?>">
          <?php endforeach; ?>
          <label class="text-[11px] text-text-secondary" for="por_pagina">Por página</label>
          <select id="por_pagina" name="por_pagina" class="rounded-ds-md border border-border bg-surface px-2 py-1 text-sm">
            <option value="20" <?= $listagem['per_page'] === 20 ? 'selected' : '' ?>>20</option>
            <option value="50" <?= $listagem['per_page'] === 50 ? 'selected' : '' ?>>50</option>
          </select>
        </form>
        <?php
        $listagemExportParams = array_filter($listagemCamposOcultos, static fn($v) => $v !== '');
        ?>
        <a href="/admin/dashboard/colaboradores/exportar?<?= http_build_query($listagemExportParams) ?>"
           class="inline-flex items-center gap-1.5 rounded-ds-md border border-border bg-surface px-3 py-1.5 text-sm font-medium text-text-secondary transition hover:bg-surface-secondary">
          Exportar CSV
        </a>
      </div>
    </div>

    <?php if ($listagem['items'] === []): ?>
      <?= $estadoVazio('Nenhum colaborador para os filtros selecionados.') ?>
    <?php else: ?>
      <div class="mt-3 overflow-x-auto rounded-ds-md border border-border">
        <table class="w-full min-w-[720px] text-sm" data-pa-tabela-colaboradores>
          <thead class="bg-surface-secondary">
            <tr class="text-left text-[11px] font-semibold uppercase tracking-wide text-text-secondary">
              <?php foreach ($listagemColunas as $chaveColuna => [$rotuloColuna, $colunaOpcional]): ?>
                <th scope="col" class="px-3 py-2<?= $chaveColuna === 'data_desligamento' ? ' whitespace-nowrap' : '' ?>" data-pa-col="<?= Security::e($chaveColuna) ?>"<?= $colunaVisivelPadrao($chaveColuna, $colunaOpcional) ? '' : ' hidden' ?>><?= Security::e($rotuloColuna) ?></th>
              <?php endforeach; ?>
            </tr>
          </thead>
          <tbody class="divide-y divide-border">
            <?php foreach ($listagem['items'] as $colab): ?>
              <?php
              $situacaoClasse = match ($colab['situacao']) {
                  'Ativo' => 'bg-success/10 text-success',
                  'Transferido' => 'bg-primary-100 text-primary-700',
                  default => 'bg-danger/10 text-danger',
              };
              ?>
              <tr class="hover:bg-surface-secondary">
                <?php foreach ($listagemColunas as $chaveColuna => [$rotuloColuna, $colunaOpcional]): ?>
                  <?php
                  $valorColuna = (string)($colab[$chaveColuna] ?? '');
                  $atributosColuna = ' data-pa-col="' . Security::e($chaveColuna) . '"' . ($colunaVisivelPadrao($chaveColuna, $colunaOpcional) ? '' : ' hidden');
                  ?>
                  <?php if ($chaveColuna === 'nome'): ?>
                    <td class="px-3 py-2 font-medium text-text-primary"<?= $atributosColuna ?>><?= Security::e($valorColuna) ?></td>
                  <?php elseif ($chaveColuna === 'situacao'): ?>
                    <td class="px-3 py-2"<?= $atributosColuna ?>><span class="inline-flex rounded-ds-sm px-2 py-0.5 text-[11px] font-semibold <?= $situacaoClasse ?>"><?= Security::e($valorColuna) ?></span></td>
                  <?php else: ?>
                    <td class="px-3 py-2 text-text-secondary<?= in_array($chaveColuna, ['admissao', 'data_desligamento'], true) ? ' whitespace-nowrap' : '' ?>"<?= $chaveColuna === 'setor' ? ' title="' . Security::e($valorColuna) . '"' : '' ?><?= $atributosColuna ?>><?= Security::e($valorColuna) ?></td>
                  <?php endif; ?>
                <?php endforeach; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if ($listagem['pages'] > 1): ?>
        <?php
        $listagemParamsBase = array_filter(array_merge($listagemCamposNavegacao, ['por_pagina' => $listagem['per_page']]), static fn($v) => $v !== '' && $v !== null);
        $listagemPaginaAtual = $listagem['page'];
        $listagemTotalPaginas = $listagem['pages'];
        $listagemPrevParams = array_merge($listagemParamsBase, ['pagina' => max(1, $listagemPaginaAtual - 1)]);
        $listagemNextParams = array_merge($listagemParamsBase, ['pagina' => min($listagemTotalPaginas, $listagemPaginaAtual + 1)]);
        $listagemJanelaInicio = max(1, $listagemPaginaAtual - 2);
        $listagemJanelaFim = min($listagemTotalPaginas, $listagemPaginaAtual + 2);
        ?>
        <div class="mt-3 flex flex-col gap-3 border-t border-dashed border-border pt-3 md:flex-row md:items-center md:justify-between" data-pa-paginacao="1">
          <div class="text-[11px] text-text-secondary">Página <?= $listagemPaginaAtual ?> de <?= $listagemTotalPaginas ?> · <?= $listagem['per_page'] ?> por página</div>
          <div class="flex flex-wrap items-center gap-1.5">
            <a href="?<?= http_build_query($listagemPrevParams) ?>" data-pa-pagina="<?= max(1, $listagemPaginaAtual - 1) ?>" class="inline-flex min-h-[36px] items-center justify-center rounded-ds-md border border-border px-3 py-1.5 text-sm font-medium text-text-secondary transition hover:bg-surface-secondary <?= $listagemPaginaAtual <= 1 ? 'pointer-events-none opacity-50' : '' ?>">Anterior</a>
            <?php for ($p = $listagemJanelaInicio; $p <= $listagemJanelaFim; $p++): ?>
              <?php $listagemNumParams = array_merge($listagemParamsBase, ['pagina' => $p]); ?>
              <a href="?<?= http_build_query($listagemNumParams) ?>" data-pa-pagina="<?= $p ?>" class="inline-flex min-h-[36px] min-w-[36px] items-center justify-center rounded-ds-md border px-2.5 py-1.5 text-sm font-semibold transition <?= $p === $listagemPaginaAtual ? 'border-primary-700 bg-primary-700 text-white' : 'border-border text-text-secondary hover:bg-surface-secondary' ?>"><?= $p ?></a>
            <?php endfor; ?>
            <a href="?<?= http_build_query($listagemNextParams) ?>" data-pa-pagina="<?= min($listagemTotalPaginas, $listagemPaginaAtual + 1) ?>" class="inline-flex min-h-[36px] items-center justify-center rounded-ds-md border border-border px-3 py-1.5 text-sm font-medium text-text-secondary transition hover:bg-surface-secondary <?= $listagemPaginaAtual >= $listagemTotalPaginas ? 'pointer-events-none opacity-50' : '' ?>">Próxima</a>
          </div>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
  </div>

  <?php endif; ?>


  <!-- Como calculamos (Etapa D, 2026-12): metodologia consolidada e recolhível; as notas curtas continuam junto dos
       gráficos. Fórmulas DESTE painel — o Turnover Acumulado de /admin/indicadores-rh tem metodologia própria. -->
  <details class="pa-metodologia" data-pa-metodologia>
    <summary>Como calculamos</summary>
    <dl class="mt-3 grid grid-cols-1 gap-x-8 gap-y-3 md:grid-cols-2">
      <div><dt>Headcount no fechamento</dt><dd>Posição do quadro na data final do período (limitada a hoje; em período em andamento, a data efetiva da posição é a do último dia disponível): contratos vigentes nessa data — admissão até a data e demissão vazia ou a partir dela. Conta contratos, não pessoas. Não é o denominador do turnover.</dd></div>
      <div><dt>Colaboradores no período</dt><dd>Contratos que estiveram ativos em algum momento do período (ou do mês, nos gráficos mensais). É a base do turnover.</dd></div>
      <div><dt>Turnover mensal</dt><dd>Percentual de desligamentos em relação aos colaboradores que estiveram ativos na última competência exibida (a competência, com as datas efetivamente consideradas, aparece no card). Em períodos de mais de um mês, é a taxa do mês mais recente — nunca uma média de meses.</dd></div>
      <div><dt>Turnover do Período</dt><dd>Percentual de desligamentos em relação aos colaboradores que estiveram ativos em algum momento do período selecionado (as datas aparecem no card). Não é soma nem média dos turnovers mensais. Sem colaboradores no intervalo, aparece "Sem base".</dd></div>
      <div><dt>Média mensal do turnover</dt><dd>Média aritmética das taxas mensais de turnover exibidas no gráfico de evolução (linha pontilhada).</dd></div>
      <div><dt>Turnover anual sobre quadro médio</dt><dd>Desligamentos acumulados desde janeiro divididos pela média dos quadros de colaboradores no fechamento de cada mês. Tem fórmula própria: não é comparável ao Turnover mensal nem ao Turnover do período.</dd></div>
      <div><dt>Admissões e desligamentos</dt><dd>Eventos com data dentro do período. Transferências entre empresas do grupo são movimentações internas: não contam como admissão nem como desligamento.</dd></div>
      <div><dt>Composição dos desligamentos</dt><dd>Voluntário, involuntário e outros a partir do motivo formal da rescisão registrado no cadastro, sempre da mesma competência do Turnover mensal.</dd></div>
      <div><dt>Comparativo</dt><dd>O mesmo cálculo no período escolhido em "Comparar com": mesmo período do ano anterior ou período imediatamente anterior. Variações de taxa em pontos percentuais (p.p.).</dd></div>
      <div><dt>NPS de Integração</dt><dd>% de promotores (notas 9–10) menos % de detratores (0–6); neutros têm notas 7–8. Escala de −100 a +100 — não é um percentual. As legendas mostram quantidades de respostas.</dd></div>
      <div><dt>Satisfação geral e taxa de resposta</dt><dd>Satisfação: média das notas de 1 a 5. Taxa de resposta: só do fluxo individual (pesquisas geradas × respondidas). Integrações realizadas (onboarding concluído) e pesquisas respondidas são indicadores diferentes.</dd></div>
      <div><dt>Origem dos dados</dt><dd>Contratos, empresas e setores vêm do METADADOS (códigos oficiais), sincronizados no Portal — a data da última atualização aparece no topo. Contratos excluídos analiticamente pelo RH não entram em nenhum indicador.</dd></div>
    </dl>
  </details>

  <!-- Dados ainda não integrados — rodapé discreto, sem protagonismo visual -->
  <section class="rounded-ds-md border border-dashed border-border/70 bg-surface-secondary/40 px-3.5 py-2.5">
    <p class="text-[10px] font-semibold uppercase tracking-wide text-text-muted">Dados ainda não integrados ao Portal</p>
    <p class="mt-0.5 text-[11px] text-text-muted">Banco de Horas · Horas Extras · Férias Programadas · Férias a Vencer</p>
  </section>

  <?php endif; ?>
</div>

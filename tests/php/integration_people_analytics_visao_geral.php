<?php

/**
 * Integração — People Analytics, readequação de UI, Etapa D (2026-12): Visão geral, Integração/NPS e "Como calculamos".
 * Prova que a VIEW só apresenta o que o painel já entrega (nenhuma consulta, nenhum cálculo de negócio):
 *   A. 5 KPIs com os mesmos valores/comparativos (+ Turnover do Período, 2026-12); competência do Turnover explícita; cor semântica SÓ no turnover;
 *      links para as abas só quando a aba existe (viewer nunca recebe link para Colaboradores);
 *   B. composição dos desligamentos com a MESMA competência do card de turnover; o bloco grande antigo saiu sem perder
 *      dado (desligamentos e colaboradores do mês continuam visíveis); estado vazio;
 *   C. Pontos de Atenção: no máximo 4, "Setor não informado" nunca classificado como setor, nada inventado (sem
 *      comparativo de tempo de contratação, item sem dado é omitido);
 *   D. atalhos: 3 links com os filtros; Desenvolvimento usa "PDIs ativos" (nunca a cobertura como % do quadro);
 *   E. Integração: 4 indicadores, NPS com rosca compacta, legendas em CONTAGEM (nunca %), cores do Design System,
 *      escala fixa −100..+100, estados vazios;
 *   F. "Como calculamos" único, recolhível, fora das abas; JS dos atalhos.
 * Painel real do PeopleAnalyticsService (banco local saneado); os casos de borda são variações do MESMO painel.
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require_once APP_PATH . '/views/partials/modulo-topo.php';

$falhas = [];
$relatorio = [];
$check = static function (bool $cond, string $msg) use (&$falhas, &$relatorio): void {
    if (!$cond) {
        $falhas[] = $msg;
    }
    $relatorio[] = ($cond ? '  [ok] ' : '  [FALHOU] ') . $msg;
};
$xpath = static function (string $html): DOMXPath {
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    return new DOMXPath($dom);
};
$txt = static fn(?DOMNode $n): string => $n === null ? '' : trim(preg_replace('/\s+/u', ' ', $n->textContent));
$n0 = static fn($v): string => number_format((float)$v, 0, ',', '.');
$pct = static fn($v): string => number_format((float)$v, 1, ',', '.') . '%';
$todasAbas = ['visao-geral' => 'Visão geral', 'turnover' => 'Turnover e desligamentos', 'recrutamento' => 'Recrutamento', 'desenvolvimento' => 'Desenvolvimento', 'integracao' => 'Integração', 'colaboradores' => 'Colaboradores'];
$renderizar = static function (array $painel, ?array $abas = null, string $aba = 'visao-geral') use ($todasAbas): string {
    return (new View())->renderPartial('admin/partials/dashboard/resultado', [
        'painel' => $painel, 'erro' => null, 'listagem' => null,
        'opcoesFiltro' => ['empresas' => [], 'setores' => [], 'gestores' => []],
        'filtrosSelecionados' => ['empresa' => 'E01', 'setor' => '', 'gestor' => '77'],
        'filtrosInterativos' => ['sexo' => 'F', 'motivo_categoria' => '', 'contexto_lista' => 'ativos', 'mes_evento' => ''],
        'comparativos' => ['ano_anterior' => 'Mesmo período do ano anterior', 'anterior' => 'Período imediatamente anterior'],
        'comparativoSelecionado' => 'ano_anterior', 'periodoSelecionado' => '6m',
        'periodoParams' => ['mes' => '', 'ano' => '', 'data_inicio' => '', 'data_fim' => ''], 'porPagina' => 20,
        'abas' => $abas ?? $todasAbas, 'abaSelecionada' => $aba,
    ]);
};

$hoje = DateHelper::hojeOperacional();
$inicio = $hoje->modify('first day of this month')->modify('-11 months');
[$ci, $cf] = RhIndicadoresService::periodoMesmoIntervaloAnoAnterior($inicio, $hoje);
$painel = (new PeopleAnalyticsService())->montarPainel([], $inicio, $hoje, $ci, $cf);
$card = $painel['turnover']['card'];

// ---- A. KPIs -----------------------------------------------------------------------------------------------------
$h = $renderizar($painel);
$x = $xpath($h);
$kpis = $x->query("//div[@id='pa-painel-visao-geral']//section[@aria-label='Resumo executivo']/*[contains(concat(' ', @class, ' '), ' pa-kpi ')]");
$rot = [];
$val = [];
foreach ($kpis as $k) {
    $rot[] = $txt($x->query(".//p[contains(@class,'pa-kpi-rotulo')]", $k)->item(0));
    $val[] = $txt($x->query(".//p[contains(@class,'pa-kpi-valor')]", $k)->item(0));
}
// 2026-12: + "Turnover do Período" (intervalo completo) logo após o Turnover Geral; os 5 de antes seguem intocados.
$valorTurnoverPeriodo = $painel['turnover']['ativos_periodo'] > 0 ? $pct($painel['turnover']['geral_percentual']) : 'Sem base';
$check($rot === ['Headcount Atual', 'Turnover Geral', 'Turnover do Período', 'Admissões', 'Desligamentos', 'Anúncios Ativos'], '(A) os 5 KPIs de sempre, na ordem, + Turnover do Período ao lado do Turnover Geral');
$check($val === [$n0($painel['headcount']['atual']), $pct($card['percentual']), $valorTurnoverPeriodo, $n0($painel['admissoes']['periodo']), $n0($painel['desligamentos']['periodo']), $n0($painel['vagas']['anuncios_ativos'])], '(A) valores dos KPIs = painel (sem recálculo)');
$secaoKpis = $x->query("//section[@aria-label='Resumo executivo']")->item(0);
$classesSecao = $secaoKpis === null ? '' : ' ' . $secaoKpis->getAttribute('class') . ' ';
$check(str_contains($classesSecao, ' pa-kpis-resumo ') && str_contains($classesSecao, ' min-[1440px]:grid-cols-6 ') && str_contains($classesSecao, ' md:grid-cols-3 ') && str_contains($classesSecao, ' grid-cols-1 '), '(A) resumo compacto: 6 colunas a partir de 1440 px, 3 no tablet, 1 no celular (classe .pa-kpis-resumo só no resumo)');
$kTurn = $kpis->item(1);
$comp = $card['modo'] === 'mes_mais_recente' && preg_match('/—\s*(.+)$/u', $card['rotulo'], $m) ? trim($m[1]) : null;
$check($comp === null ? str_contains($txt($kTurn), 'no período') : str_contains($txt($kTurn), 'competência ' . $comp . ' · mês mais recente do período') && str_contains($txt($kTurn), 'vs. ' . $card['comparativo_rotulo']), '(A) Turnover Geral identifica a competência e o comparativo (' . ($comp ?? 'período') . ')');
$check(str_contains($txt($kpis->item(0)), 'fotografia em ' . $painel['periodo']['fim']->format('d/m/Y')), '(A) Headcount informa a data da fotografia (fim do período), não "hoje"');
$semantica = static function (float $pp) use ($renderizar, $painel, $xpath): array {
    $p = $painel;
    $p['turnover']['card']['variacao_pontos_percentuais'] = $pp;
    $p['headcount']['variacao_absoluta'] = 9;
    $p['desligamentos']['variacao_absoluta'] = -9;
    $xx = $xpath($renderizar($p));
    $classes = [];
    foreach ($xx->query("//section[@aria-label='Resumo executivo']/*[not(@data-pa-kpi='turnover-periodo')]//p[contains(@class,'pa-kpi-variacao')]") as $v) {
        $classes[] = trim(str_replace('pa-kpi-variacao', '', $v->getAttribute('class')));
    }
    return $classes;
};
$check($semantica(1.5) === ['', 'pa-variacao--atencao', '', '', ''] && $semantica(-1.5) === ['', 'pa-variacao--favoravel', '', '', ''] && $semantica(0.0) === ['', '', '', '', ''], '(A) cor semântica só no Turnover (alta = atenção, queda = favorável, zero = neutro); Headcount/Admissões/Desligamentos/Anúncios sempre neutros');
$hrefs = [];
foreach ($kpis as $k) {
    $hrefs[] = $k->nodeName === 'a' ? $k->getAttribute('data-pa-ir-aba') : null;
}
$check($hrefs === ['colaboradores', 'turnover', 'turnover', 'colaboradores', 'turnover', 'recrutamento'], '(A) admin/RH: cada KPI leva à aba do assunto');
$hv = $renderizar($painel, array_diff_key($todasAbas, ['colaboradores' => 1]));
$xv = $xpath($hv);
$kv = $xv->query("//section[@aria-label='Resumo executivo']/*[contains(concat(' ', @class, ' '), ' pa-kpi ')]");
$check($kv->item(0)->nodeName === 'div' && $kv->item(3)->nodeName === 'div' && !str_contains($hv, 'aba=colaboradores') && !str_contains($hv, 'data-pa-ir-aba="colaboradores"'), '(A) viewer (sem aba Colaboradores): Headcount/Admissões sem link; nenhum link para dado nominal');

// ---- B. composição -----------------------------------------------------------------------------------------------
$compNode = $x->query("//article[@data-pa-composicao]")->item(0);
$check($compNode !== null && str_contains($txt($compNode), $n0($card['desligamentos']) . ' desligamento(s) · ' . $n0($card['ativos_periodo']) . ' colaboradores ' . ($comp !== null ? 'no mês' : 'no período'))
    && ($comp === null || str_contains($txt($compNode), 'Competência ' . $comp . ' (a mesma do Turnover Geral)')), '(B) composição: mesma competência do Turnover Geral, com desligamentos e colaboradores do card antigo');
$check(!str_contains($h, 'Desligados ÷ colaboradores do mês') && !str_contains($h, 'text-[56px]'), '(B) o bloco grande que repetia o KPI saiu (o número fica no KPI)');
$cheio = $painel;
$cheio['turnover']['card']['desligamentos'] = 10;
$cheio['turnover']['card']['composicao'] = ['voluntario' => ['eventos' => 6, 'participacao_desligamentos' => 60.0], 'involuntario' => ['eventos' => 3, 'participacao_desligamentos' => 30.0], 'outros' => ['eventos' => 1, 'participacao_desligamentos' => 10.0]];
$hc = $renderizar($cheio);
$check(preg_match('#<div class="pa-rosca"><svg[^>]*class="dashboard-donut#', $hc) === 1 && str_contains($hc, '<strong>60%</strong> · 6 Voluntário') && str_contains($hc, '<strong>30%</strong> · 3 Involuntário') && str_contains($hc, '<strong>10%</strong> · 1 Outros'), '(B) com desligamentos: rosca compacta (.pa-rosca) e legenda com participação e eventos');
$vazioComp = $painel;
$vazioComp['turnover']['card']['desligamentos'] = 0;
$check(str_contains($renderizar($vazioComp), 'Sem desligamentos em ' . ($comp ?? 'período') . '.'), '(B) sem desligamentos na competência: estado vazio que nomeia a competência');

// ---- C. pontos de atenção ----------------------------------------------------------------------------------------
$pontos = static fn(string $html) => array_map(static fn($li) => trim(preg_replace('/\s+/u', ' ', $li->textContent)), iterator_to_array((new DOMXPath((static function () use ($html) { $d = new DOMDocument(); libxml_use_internal_errors(true); $d->loadHTML('<?xml encoding="UTF-8">' . $html); libxml_clear_errors(); return $d; })()))->query("//article[@data-pa-pontos-atencao]//li")));
$pReal = $pontos($h);
$check(count($pReal) >= 1 && count($pReal) <= 4, '(C) entre 1 e 4 pontos de atenção com os dados reais (' . count($pReal) . ')');
$setores = $painel;
$setores['turnover']['por_setor'] = [
    ['codigo' => '', 'label' => 'Setor não informado', 'desligamentos' => 9, 'ativos_periodo' => 10, 'taxa' => 90.0],
    ['codigo' => 'S1', 'label' => 'ZZ SETOR A', 'desligamentos' => 2, 'ativos_periodo' => 8, 'taxa' => 25.0],
    ['codigo' => 'S2', 'label' => 'ZZ SETOR B', 'desligamentos' => 1, 'ativos_periodo' => 4, 'taxa' => 25.0],
];
$ps = $pontos($renderizar($setores));
$check(str_starts_with($ps[0] ?? '', 'ZZ SETOR A: maior turnover entre os setores identificados') && str_contains($ps[0], '25,0% · 2 desligamento(s) de 8 colaboradores no período · mesma taxa em mais 1 setor(es)'), '(C) maior turnover: ignora "Setor não informado" (mesmo com taxa maior), mostra taxa e base, sinaliza empate sem escolher em silêncio');
$check(count(array_filter($ps, static fn($p) => str_starts_with($p, '10 colaboradores no período sem setor informado'))) === 1, '(C) "Setor não informado" aparece como item próprio, nunca como setor real');
$semDados = $painel;
$semDados['turnover']['por_setor'] = [['codigo' => 'S1', 'label' => 'ZZ SETOR A', 'desligamentos' => 0, 'ativos_periodo' => 8, 'taxa' => 0.0]];
$semDados['entrevista_desligamento']['executivo']['geradas'] = 0;
$semDados['recrutamento']['tempo_contratacao']['media_dias'] = null;
$hs = $renderizar($semDados);
$check($pontos($hs) === [] && str_contains($hs, 'Nenhum destaque disponível para os filtros selecionados.'), '(C) sem dado suficiente: itens omitidos (nada inventado) e estado vazio');
$check(!preg_match('/meta|risco|melhor|pior|crític/iu', implode(' ', $pReal)) && (count(array_filter($pReal, static fn($p) => str_starts_with($p, 'Tempo médio de contratação'))) === 0 || str_contains(implode(' ', $pReal), 'sem comparativo disponível')), '(C) sem metas/juízos; tempo de contratação sem comparativo inventado');

// ---- D. atalhos --------------------------------------------------------------------------------------------------
$atalhos = $x->query("//section[@aria-label='Atalhos para as demais abas']/a[@data-pa-ir-aba]");
$destinos = [];
foreach ($atalhos as $a) {
    $destinos[] = $a->getAttribute('data-pa-ir-aba');
    parse_str(ltrim(html_entity_decode($a->getAttribute('href')), '?'), $q);
    if (($q['empresa'] ?? '') !== 'E01' || ($q['gestor'] ?? '') !== '77' || ($q['sexo'] ?? '') !== 'F' || ($q['periodo'] ?? '') !== '6m') {
        $destinos[] = 'FILTROS-PERDIDOS';
    }
}
$check($destinos === ['recrutamento', 'desenvolvimento', 'integracao'], '(D) 3 atalhos (Recrutamento, Desenvolvimento, Integração) que preservam período e filtros (empresa, gestor, sexo)');
$textoAtalhos = $txt($x->query("//section[@aria-label='Atalhos para as demais abas']")->item(0));
$check(str_contains($textoAtalhos, $n0($painel['avaliacoes_desenvolvimento']['pdi']['ativos']) . ' PDIs ativos (em andamento)') && !preg_match('/cobertura|% do quadro|avaliados/iu', $textoAtalhos), '(D) Desenvolvimento: "PDIs ativos" (nunca a cobertura apresentada como % do quadro)');

// ---- E. Integração / NPS -------------------------------------------------------------------------------------------
$io = $painel['integracao_onboarding'];
$hi = $renderizar($painel, null, 'integracao');
$xi = $xpath($hi);
$ind = [];
foreach ($xi->query("//section[@aria-label='Indicadores de Integração/Onboarding']/div") as $d) {
    $ind[] = $txt($d->getElementsByTagName('p')->item(0)) . '=' . $txt($d->getElementsByTagName('p')->item(1));
}
$check($io['amostra'] === 0 && $io['integracoes_realizadas'] === 0 ? $ind === [] : $ind === [
    'Integrações realizadas=' . $n0($io['integracoes_realizadas']), 'Pesquisas respondidas=' . $n0($io['amostra']),
    'Satisfação geral=' . ($io['satisfacao_geral']['media'] === null ? '—' : number_format($io['satisfacao_geral']['media'], 1, ',', '.')),
    'Taxa de resposta=' . ($io['fluxo_individual']['taxa_resposta'] === null ? 'Sem base' : number_format($io['fluxo_individual']['taxa_resposta'], 1, ',', '.') . '%'),
], '(E) 4 indicadores distintos com os valores do painel');
$npsFake = $painel;
$npsFake['integracao_onboarding'] = array_replace($io, ['amostra' => 9, 'integracoes_realizadas' => 3]);
$npsFake['integracao_onboarding']['nps'] = ['valor' => 55.6, 'promotores' => 5, 'neutros' => 4, 'detratores' => 0, 'comparativo' => 40.0, 'variacao_pontos' => 15.6];
$npsFake['integracao_onboarding']['mensal'] = ['labels' => ['Mai/26', 'Set/26'], 'nps' => [50.0, 100.0], 'volume' => [2, 7]];
$hn = $renderizar($npsFake, null, 'integracao');
$xn = $xpath($hn);
$cardNps = $xn->query("//article[@data-pa-nps]")->item(0);
$check($cardNps !== null && preg_match('#<div class="pa-rosca">\s*<svg viewBox="0 0 104 104"#', $hn) === 1, '(E) NPS: rosca compacta (104 px, dentro de .pa-rosca), não mais a rosca padrão de 148 px que ocupava a coluna');
$check(str_contains($txt($cardNps), '+55,6') && str_contains($txt($cardNps), 'Promotores (9–10): 5') && str_contains($txt($cardNps), 'Neutros (7–8): 4') && str_contains($txt($cardNps), 'Detratores (0–6): 0') && str_contains($txt($cardNps), '+15,6 pontos vs. comparativo (+40,0)'), '(E) NPS: valor na escala −100..+100, contagens por grupo e comparativo do painel');
$check(str_contains($hn, '<title>Promotores: 5 resposta(s)</title>') && !preg_match('#<title>(Promotores|Neutros|Detratores): [\d,]+%</title>#', $hn), '(E) rótulos da rosca em quantidade de respostas (antes mostravam "5,0%" para 5 respostas)');
$check(str_contains($hn, 'stroke="#2F7D5C"') && str_contains($hn, 'stroke="#8A6A3F"') && !str_contains($hn, '#16a34a') && !str_contains($hn, '#2563eb'), '(E) cores semânticas do Design System (success/warning/danger), sem as cores avulsas de antes');
$check(str_contains($hn, 'NPS de Integração por mês') && str_contains($hn, 'Evolução Mensal do NPS') && str_contains($hn, 'escala fixa de −100 a +100'), '(E) evolução mensal com escala fixa −100..+100 (sem exagerar variações)');
$npsNulo = $npsFake;
$npsNulo['integracao_onboarding']['nps']['valor'] = null;
$npsNulo['integracao_onboarding']['mensal'] = ['labels' => ['Mai/26'], 'nps' => [50.0], 'volume' => [2]];
$hz = $renderizar($npsNulo, null, 'integracao');
$check(str_contains($hz, 'Sem respostas de NPS no período/filtros selecionados.') && str_contains($hz, 'A evolução aparece quando houver respostas em pelo menos dois meses do período.') && !str_contains($hz, 'NPS de Integração por mês'), '(E) sem base de NPS e com menos de 2 meses: estados vazios, nenhum mês inventado');

// ---- F. Como calculamos e JS -------------------------------------------------------------------------------------
$met = $x->query("//details[@data-pa-metodologia]");
$dentroDasAbas = $x->query("//div[@role='tabpanel']//details[@data-pa-metodologia]")->length;
$textoMet = $txt($met->item(0));
$check($met->length === 1 && $dentroDasAbas === 0 && !$met->item(0)->hasAttribute('open'), '(F) "Como calculamos" único, recolhido e fora das abas (vale para todas)');
foreach (['Headcount atual', 'Colaboradores no período', 'Turnover', 'Turnover do Período', 'Admissões e desligamentos', 'Comparativo', 'NPS de Integração', 'Satisfação geral e taxa de resposta', 'Origem dos dados'] as $termo) {
    if (!str_contains($textoMet, $termo)) {
        $check(false, "(F) metodologia sem o termo {$termo}");
    }
}
$check(str_contains($textoMet, 'Desligamentos do período ÷ colaboradores no período × 100') && str_contains($textoMet, 'Não é o Turnover Acumulado de Indicadores de RH') && str_contains($textoMet, 'não é um percentual'), '(F) fórmula do People Analytics, distinta do Turnover Acumulado; NPS fora da escala percentual');
$js = (string)file_get_contents(BASE_PATH . '/assets/people-analytics-interativo.js');
$check($js === (string)file_get_contents(BASE_PATH . '/public/assets/people-analytics-interativo.js') && str_contains($js, "closest('[data-pa-ir-aba]')") && str_contains($js, 'function rolarParaAbas') && str_contains($js, "closest('[data-pa-paginacao] a[data-pa-pagina]')"), '(F) JS: atalhos/KPIs trocam de aba (com histórico) e a paginação continua restrita aos links reais');

echo implode("\n", $relatorio) . "\n";
if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nPEOPLE_ANALYTICS_VISAO_GERAL_OK\n";

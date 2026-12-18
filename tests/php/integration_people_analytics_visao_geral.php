<?php

/**
 * Integração — People Analytics, readequação de UI, Etapa D (2026-12): Visão geral, Integração/NPS e "Como calculamos".
 * Prova que a VIEW só apresenta o que o painel já entrega (nenhuma consulta, nenhum cálculo de negócio):
 *   A. 5 KPIs com os mesmos valores/comparativos (+ Turnover do Período, 2026-12); competência do Turnover explícita; cor semântica SÓ no turnover;
 *      links para as abas só quando a aba existe (viewer nunca recebe link para Colaboradores);
 *   B. composição dos desligamentos com a MESMA competência do card de turnover; o bloco grande antigo saiu sem perder
 *      dado (desligamentos e colaboradores do mês continuam visíveis); estado vazio;
 *   C. o card Pontos de Atenção saiu (RH, 2026-12): nada dele resta na tela;
 *   D. atalhos empilhados ao lado de Admissões × Desligamentos: 3 links com os filtros, só para abas com acesso (sem nenhum, o gráfico
 *      ocupa a largura toda); Desenvolvimento usa "PDIs ativos" (nunca a cobertura como % do quadro);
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
$check($rot === ['Headcount no fechamento', 'Turnover mensal', 'Turnover do Período', 'Admissões', 'Desligamentos', 'Anúncios Ativos'], '(A) os 5 KPIs de sempre, na ordem, + Turnover do Período ao lado do Turnover mensal');
$check($val === [$n0($painel['headcount']['atual']), $pct($card['percentual']), $valorTurnoverPeriodo, $n0($painel['admissoes']['periodo']), $n0($painel['desligamentos']['periodo']), $n0($painel['vagas']['anuncios_ativos'])], '(A) valores dos KPIs = painel (sem recálculo)');
$secaoKpis = $x->query("//section[@aria-label='Resumo executivo']")->item(0);
$classesSecao = $secaoKpis === null ? '' : ' ' . $secaoKpis->getAttribute('class') . ' ';
$check(str_contains($classesSecao, ' pa-kpis-resumo ') && str_contains($classesSecao, ' min-[1440px]:grid-cols-6 ') && str_contains($classesSecao, ' md:grid-cols-3 ') && str_contains($classesSecao, ' grid-cols-1 '), '(A) resumo compacto: 6 colunas a partir de 1440 px, 3 no tablet, 1 no celular (classe .pa-kpis-resumo só no resumo)');
$kTurn = $kpis->item(1);
$comp = $card['modo'] === 'mes_mais_recente' && preg_match('/—\s*(.+)$/u', $card['rotulo'], $m) ? trim($m[1]) : null;
// Referência temporal por extenso (2026-12): mês + trecho realmente considerado; aqui o período termina HOJE (data operacional), com início no dia 1.
$nomesMesPt = ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
$nomeMesAno = static fn(DateTimeInterface $d): string => $nomesMesPt[(int)$d->format('n') - 1] . ' de ' . $d->format('Y');
$refEsperada = $nomeMesAno($hoje) . ($hoje->format('Y-m-d') === $hoje->modify('last day of this month')->format('Y-m-d') ? '' : ' — parcial até ' . $hoje->format('d/m'));
$mesAnteriorEsperado = $nomeMesAno($hoje->modify('first day of this month')->modify('-1 month'));
$check(str_contains($txt($kTurn), 'Competência: ' . $refEsperada) && str_contains($txt($kTurn), 'vs. ' . $mesAnteriorEsperado . ' (' . $pct($card['comparativo_percentual']) . ')'), '(A) Turnover mensal identifica a competência por extenso e o comparativo explícito (' . $refEsperada . ' × ' . $mesAnteriorEsperado . ')');
$check(str_contains($txt($kpis->item(0)), 'Posição em ' . $painel['periodo']['fim']->format('d/m/Y')), '(A) Headcount informa a data da fotografia (fim do período), não "hoje"');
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
$check($compNode !== null && ($comp === null || str_contains($txt($compNode), 'Competência: ' . $refEsperada . ' (a mesma do Turnover mensal)'))
    && ((int)$card['desligamentos'] === 0 || (str_contains($txt($compNode), $n0($card['desligamentos']) . ' desligamentos')
        && str_contains($txt($compNode), 'Colaboradores ' . ($comp !== null ? 'no mês' : 'no período') . ' ' . $n0($card['ativos_periodo']))
        && str_contains($txt($compNode), 'Turnover mensal ' . number_format((float)$card['percentual'], 1, ',', '.') . '%'))),
    '(B) composição: mesma competência do Turnover mensal; total no centro e rodapé com colaboradores e turnover do card');
$check(!str_contains($h, 'Desligados ÷ colaboradores do mês') && !str_contains($h, 'text-[56px]'), '(B) o bloco grande que repetia o KPI saiu (o número fica no KPI)');
$cheio = $painel;
$cheio['turnover']['card']['desligamentos'] = 10;
$cheio['turnover']['card']['composicao'] = ['voluntario' => ['eventos' => 6, 'participacao_desligamentos' => 60.0], 'involuntario' => ['eventos' => 3, 'participacao_desligamentos' => 30.0], 'outros' => ['eventos' => 1, 'participacao_desligamentos' => 10.0]];
$hc = $renderizar($cheio);
$check(preg_match('#<div class="pa-rosca-grande">\s*<svg viewBox="0 0 220 220"[^>]*class="dashboard-donut#', $hc) === 1 && str_contains($hc, 'Voluntário <strong>6 · 60%</strong>') && str_contains($hc, 'Involuntário <strong>3 · 30%</strong>') && str_contains($hc, 'Outros <strong>1 · 10%</strong>')
    && str_contains($hc, 'stroke="#B07A4A"') && str_contains($hc, 'stroke="#3B4822"') && str_contains($hc, 'stroke="#9C9E92"') && !str_contains($hc, '<ul class="space-y-2 text-sm'),
    '(B) com desligamentos: rosca de 220 px com legenda acima (quantidade · percentual), Involuntário terracota, Voluntário verde, Outros cinza; lista lateral antiga removida');
$semOutros = $cheio;
$semOutros['turnover']['card']['composicao']['outros'] = ['eventos' => 0, 'participacao_desligamentos' => 0.0];
$check(!str_contains($renderizar($semOutros), 'Outros <strong>'), '(B) "Outros" só aparece quando há eventos');
$vazioComp = $painel;
$vazioComp['turnover']['card']['desligamentos'] = 0;
$check(str_contains($renderizar($vazioComp), 'Sem desligamentos em ' . $refEsperada . '.'), '(B) sem desligamentos na competência: estado vazio que nomeia a competência');

// ---- C. Pontos de Atenção removidos -----------------------------------------------------------------------------------
$check(!str_contains($h, 'data-pa-pontos-atencao') && !str_contains($h, 'Pontos de Atenção') && !str_contains($h, 'pa-ponto'), '(C) o card Pontos de Atenção (e suas classes) não existe mais');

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
$pilha = $x->query("//section[@aria-label='Atalhos para as demais abas'][contains(concat(' ', @class, ' '), ' pa-atalhos-pilha ')]");
$check($pilha->length === 1 && $x->query("//article[contains(., 'Admissões × Desligamentos')][contains(@class, 'lg:col-span-2')]")->length === 1, '(D) atalhos empilhados ao lado de Admissões × Desligamentos (2/3 + 1/3)');
$umAtalho = $xpath($renderizar($painel, array_diff_key($todasAbas, ['recrutamento' => 1, 'desenvolvimento' => 1])));
$check($umAtalho->query("//section[@aria-label='Atalhos para as demais abas']/a")->length === 1, '(D) só aparecem atalhos das abas com acesso (1 aba -> 1 atalho; a pilha continua ao lado do gráfico)');
$hSem = $renderizar($painel, array_diff_key($todasAbas, ['recrutamento' => 1, 'desenvolvimento' => 1, 'integracao' => 1]));
$check(!str_contains($hSem, 'aria-label="Atalhos para as demais abas"') && str_contains($hSem, 'lg:col-span-3'), '(D) sem nenhum atalho disponível, Admissões × Desligamentos ocupa a largura toda');
$evolucao = $x->query("//article[contains(., 'Evolução Mensal do Turnover')]")->item(0);
$htmlEvolucao = $evolucao === null ? '' : $evolucao->ownerDocument->saveHTML($evolucao);
$check($htmlEvolucao !== '' && str_contains($htmlEvolucao, 'class="pa-fluido"') && !str_contains($htmlEvolucao, 'viewBox="0 0 720') && str_contains($htmlEvolucao, 'stroke="#9C9E92"') && str_contains($htmlEvolucao, 'vector-effect="non-scaling-stroke"') && str_contains($htmlEvolucao, 'Média mensal do turnover ('), '(G) Evolução Mensal: gráfico fluido, Comparativo cinza tracejado e média mensal do turnover na legenda');
$check(str_contains($h, 'fill="#B07A4A"') && str_contains($h, '<title>Saldo do mês — '), '(G) Admissões × Desligamentos: Desligamentos em terracota e saldo do mês acima dos pares');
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
$check($cardNps !== null && preg_match('#<div class="pa-rosca-grande">\s*<svg viewBox="0 0 220 220"#', $hn) === 1, '(E) NPS: rosca de 220 px com o NPS no centro (mesmo padrão da Composição)');
$check(str_contains($txt($cardNps), '+55,6') && str_contains($txt($cardNps), 'Promotores (9–10) 5 · 56%') && str_contains($txt($cardNps), 'Neutros (7–8) 4 · 44%') && str_contains($txt($cardNps), 'Detratores (0–6) 0 · 0%') && preg_match('#<div class="pa-rosca-centro"><b>\+55,6</b><span>NPS</span>#', $hn) === 1 && str_contains($txt($cardNps), '+15,6 pontos vs. comparativo (+40,0)'), '(E) NPS: valor na escala −100..+100, contagens por grupo e comparativo do painel');
$check(str_contains($hn, '<title>Promotores: 5 resposta(s)</title>') && !preg_match('#<title>(Promotores|Neutros|Detratores): [\d,]+%</title>#', $hn), '(E) rótulos da rosca em quantidade de respostas (antes mostravam "5,0%" para 5 respostas)');
$check(str_contains($hn, 'stroke="#3B4822"') && str_contains($hn, 'stroke="#9C9E92"') && str_contains($hn, 'stroke="#B07A4A"') && !str_contains($hn, '#16a34a') && !str_contains($hn, '#2563eb'), '(E) NPS: Promotores verde da marca, Neutros cinza, Detratores terracota, sem as cores avulsas de antes');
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
foreach (['Headcount no fechamento', 'Colaboradores no período', 'Turnover mensal', 'Turnover do Período', 'Média mensal do turnover', 'Turnover anual sobre quadro médio', 'Admissões e desligamentos', 'Comparativo', 'NPS de Integração', 'Satisfação geral e taxa de resposta', 'Origem dos dados'] as $termo) {
    if (!str_contains($textoMet, $termo)) {
        $check(false, "(F) metodologia sem o termo {$termo}");
    }
}
$check(str_contains($textoMet, 'Percentual de desligamentos em relação aos colaboradores que estiveram ativos na última competência exibida')
    && str_contains($textoMet, 'Percentual de desligamentos em relação aos colaboradores que estiveram ativos em algum momento do período selecionado')
    && str_contains($textoMet, 'Média aritmética das taxas mensais de turnover exibidas no gráfico')
    && str_contains($textoMet, 'Desligamentos acumulados desde janeiro divididos pela média dos quadros de colaboradores no fechamento de cada mês')
    && str_contains($textoMet, 'não é um percentual'), '(F) explicações dos quatro indicadores de turnover (texto aprovado); NPS fora da escala percentual');
$js = (string)file_get_contents(BASE_PATH . '/assets/people-analytics-interativo.js');
$check($js === (string)file_get_contents(BASE_PATH . '/public/assets/people-analytics-interativo.js') && str_contains($js, "closest('[data-pa-ir-aba]')") && str_contains($js, 'function rolarParaAbas') && str_contains($js, "closest('[data-pa-paginacao] a[data-pa-pagina]')"), '(F) JS: atalhos/KPIs trocam de aba (com histórico) e a paginação continua restrita aos links reais');

echo implode("\n", $relatorio) . "\n";
if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nPEOPLE_ANALYTICS_VISAO_GERAL_OK\n";

<?php

/**
 * Integração — consolidação Indicadores de RH → People Analytics (2026-12).
 *
 * Prova a EQUIVALÊNCIA FUNCIONAL dos indicadores migrados para a aba Turnover (dados, metodologia, filtros e comportamento),
 * não só a aparência:
 *   A. mesma base, mesmos filtros: a saída do People Analytics é IGUAL à da tela antiga (RhIndicadoresService::montarPainel)
 *      para Turnover Precoce (+ faixas), Motivos de rescisão, Tempo de permanência, Headcount por Unidade/Cargo/Centro de custo
 *      e Turnover Acumulado (mês a mês) — base sintética SEM transferências, então não há diferença de população a explicar;
 *   B. valores calculados à mão (precoce, taxas por dimensão, acumulado) — não basta igualar a tela antiga;
 *   C. diferenças de metodologia que PERMANECEM e são intencionais: o quadro por dimensão usa a fórmula do Turnover do Período
 *      (desligamentos ÷ colaboradores no período), não a média de headcount da tela antiga; precoce/motivos usam os desligamentos
 *      do People Analytics (sem a rescisão técnica de transferência), o acumulado mantém o numerador histórico;
 *   D. a soma do quadro por dimensão = Headcount Atual; população consolidada (sem duplicar transferência contínua);
 *   E. a view: blocos só na aba Turnover, controles contextuais (ano de referência / dimensão) com whitelist e estado, nenhum
 *      dado nominal (viewer: sem lista, sem CPF/nome), Visão Geral intacta (6 KPIs, sem blocos migrados);
 *   F. a rota antiga redireciona só para caminho interno fixo, com whitelist de parâmetros; navegação sem Indicadores de RH;
 *      JS/URL de estado (assets idênticos em public/assets); botão de sincronização presente no People Analytics.
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require_once APP_PATH . '/views/partials/modulo-topo.php';

SchemaManager::ensure();
$pdo = Database::conn();
$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};
$fonte = static fn(string $rel): string => (string)file_get_contents(BASE_PATH . '/' . $rel);

$suffix = substr((string)time(), -5) . (string)random_int(10, 99);
$hoje = DateHelper::hojeOperacional();
$ano = (int)$hoje->format('Y');
$inicio = $hoje->modify('first day of this month')->modify('-11 months');
$E = 'ZZCE' . $suffix;
$d = static fn(int $diasAtras): string => $hoje->modify("-{$diasAtras} days")->format('Y-m-d');
$criados = [];
$insert = $pdo->prepare(
    'INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, unidade, cargo, centro_custo, numero_contrato, codigo_pessoa, cpf, nome, empresa,
        admissao, demissao, motivo_rescisao_codigo, motivo_rescisao_descricao, ativo, ausente_na_origem, origem_metadados, codigo_setor, setor)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)'
);
$mk = static function (string $tag, ?string $unidade, ?string $cargo, ?string $cc, string $admissao, ?string $demissao, ?string $motivoCod, ?string $motivoDesc, string $cpf) use ($insert, &$criados, $suffix, $E): void {
    $id = 'ZZCI_' . $suffix . '_' . $tag;
    // codigo_unidade próprio por unidade (filtro por código, como na tela antiga); setor: A,B,C = 1; D,E,F = 2.
    $setorN = in_array($tag, ['A', 'B', 'C'], true) ? 1 : 2;
    $insert->execute([$id, $E, 'U' . ($unidade === null ? '0' : substr($unidade, -1)) . $suffix, $unidade, $cargo, $cc, 'ZZC' . $tag, 'ZZP' . $suffix . $tag, $cpf, 'ZZNOME ' . $tag, 'ZZ Empresa ' . $E,
        $admissao, $demissao, $motivoCod, $motivoDesc, $demissao === null ? 1 : 0, 'zzci-teste', 'ZZS' . $setorN . $suffix, 'ZZ Setor ' . $setorN]);
    $criados[] = $id;
};
$cpf = static fn(int $n): string => substr('8' . $n . $GLOBALS['suffix'] . '0000000000', 0, 11);

try {
    // A,B ativos; C desligado com permanência > 90 dias; D e E desligados com permanência <= 90 dias; F ativo, sem unidade/cargo/centro de custo.
    $mk('A', 'ZZ Unidade 1', 'ZZ Cargo 1', 'ZZ CC 1', $d(400), null, null, null, $cpf(1));
    $mk('B', 'ZZ Unidade 1', 'ZZ Cargo 2', 'ZZ CC 1', $d(300), null, null, null, $cpf(2));
    $mk('C', 'ZZ Unidade 1', 'ZZ Cargo 1', 'ZZ CC 1', $d(250), $d(100), '003', 'PEDIDO DE DEMISSAO', $cpf(3));
    $mk('D', 'ZZ Unidade 2', 'ZZ Cargo 1', 'ZZ CC 2', $d(120), $d(60), '001', 'DISPENSA SEM JUSTA CAUSA', $cpf(4));
    $mk('E', 'ZZ Unidade 2', 'ZZ Cargo 2', 'ZZ CC 2', $d(100), $d(80), '001', 'DISPENSA SEM JUSTA CAUSA', $cpf(5));
    $mk('F', null, null, null, $d(30), null, null, null, $cpf(6));

    $filtro = ['codigo_empresa' => $E];
    $ind = (new RhIndicadoresService())->montarPainel($filtro, $inicio, $hoje, $ano);
    $pa = (new PeopleAnalyticsService())->montarPainel($filtro, $inicio, $hoje, null, null, $ano);

    // ---- A. Equivalência com a tela antiga (mesma base, mesmos filtros) --------------------------------------------------
    $check($pa['turnover_precoce'] === $ind['turnover_precoce'], '(A) Turnover Precoce (total, precoces, %, faixas de permanência) idêntico ao da tela antiga');
    $check($pa['motivos_rescisao'] === $ind['motivos_rescisao'], '(A) Motivos de rescisão (descrição oficial, quantidade, %) idênticos aos da tela antiga');
    $check($pa['permanencia'] === $ind['tempo_permanencia'], '(A) Tempo de permanência (média, mediana, faixas) idêntico ao da tela antiga');
    foreach (['unidade' => 'distribuicao_unidade', 'cargo' => 'distribuicao_cargo', 'centro_custo' => 'distribuicao_centro_custo'] as $campo => $chaveAntiga) {
        $mapa = static fn(array $l): array => array_column($l, 'quantidade', 'label');
        $velho = $mapa($ind[$chaveAntiga]);
        $novo = $mapa($pa['quadro_dimensoes'][$campo]['headcount']);
        ksort($velho);
        ksort($novo);
        $check($novo === $velho, "(A) Headcount por {$campo}: mesmas quantidades da tela antiga (" . json_encode($novo, JSON_UNESCAPED_UNICODE) . ')');
    }
    $acVelho = $ind['turnover_acumulado_anual']['meses'];
    $acNovo = $pa['turnover_acumulado_anual']['meses'];
    $igual = count($acVelho) === count($acNovo);
    foreach ($acVelho as $i => $m) {
        $n = $acNovo[$i] ?? null;
        $igual = $igual && $n !== null && $n['headcount_fechamento'] === $m['headcount_fechamento'] && $n['desligados_mes'] === $m['desligados_mes']
            && $n['desligados_acumulados'] === $m['desligados_acumulados'] && abs($n['media_ativos'] - $m['media_ativos']) < 1e-9 && $n['taxa'] === $m['taxa'];
    }
    $check($igual && $acNovo !== [], '(A) Turnover Acumulado idêntico mês a mês (headcount de fechamento, desligados, média, taxa) — ' . count($acNovo) . ' mês(es)');

    // ---- B. Valores calculados à mão ---------------------------------------------------------------------------------------
    $check($pa['turnover_precoce']['total_desligamentos'] === 3 && $pa['turnover_precoce']['precoces'] === 2 && $pa['turnover_precoce']['percentual_precoce'] === 66.7, '(B) Precoce: 3 desligados (C, D, E), 2 com <= 90 dias (D, E) = 66,7%');
    $motivos = array_column($pa['motivos_rescisao'], 'quantidade', 'motivo');
    $check(($motivos['DISPENSA SEM JUSTA CAUSA'] ?? 0) === 2 && ($motivos['PEDIDO DE DEMISSAO'] ?? 0) === 1 && $pa['motivos_rescisao'][0]['motivo'] === 'DISPENSA SEM JUSTA CAUSA', '(B) Motivos: 2 dispensas e 1 pedido; ranking pela maior quantidade, descrição sem renomear');
    $hcUnidade = array_column($pa['quadro_dimensoes']['unidade']['headcount'], 'quantidade', 'label');
    $check($hcUnidade === ['ZZ Unidade 1' => 2, RhIndicadoresService::NAO_INFORMADO => 1], '(B) Headcount por unidade: 2 (A, B) e 1 sem unidade (F); a unidade só com desligados (U2) não aparece com 0');
    $toUnidade = array_column($pa['quadro_dimensoes']['unidade']['turnover'], null, 'label');
    $check($toUnidade['ZZ Unidade 1']['taxa'] === 33.3 && $toUnidade['ZZ Unidade 1']['ativos_periodo'] === 3 && $toUnidade['ZZ Unidade 1']['desligamentos'] === 1, '(B) Turnover da unidade 1 = 1 desligado ÷ 3 colaboradores no período = 33,3%');
    $check($toUnidade['ZZ Unidade 2']['taxa'] === 100.0 && $toUnidade['ZZ Unidade 2']['ativos_periodo'] === 2, '(B) Turnover da unidade 2 = 2 ÷ 2 = 100,0% (fórmula do Turnover do Período)');
    $check($toUnidade[RhIndicadoresService::NAO_INFORMADO]['taxa'] === 0.0, '(B) "Não informado": nunca descartado, 0,0%');
    $ultimo = $pa['turnover_acumulado_anual']['resumo'];
    $desligadosAno = count(array_filter([$d(100), $d(60), $d(80)], static fn(string $x): bool => str_starts_with($x, (string)$ano)));
    $check($ultimo['desligados_acumulados'] === $desligadosAno, "(B) Acumulado: desligamentos desde 01/01/{$ano} = {$desligadosAno} (contagem independente das datas das fixtures)");

    // ---- C. Diferenças de metodologia que permanecem (intencionais) -----------------------------------------------------
    $toAntigoU2 = array_column($ind['turnover_por_unidade'], null, 'label')['ZZ Unidade 2'] ?? null;
    $check($toAntigoU2 !== null && $toAntigoU2['taxa'] !== $toUnidade['ZZ Unidade 2']['taxa'] && isset($toAntigoU2['headcount_medio']), '(C) A tela antiga dividia pela média dos headcounts (taxa ' . ($toAntigoU2['taxa'] ?? '?') . '%, headcount médio ' . ($toAntigoU2['headcount_medio'] ?? '?') . ' — a unidade nem era listada) — o People Analytics usa os colaboradores no período (100,0%); metodologias distintas, identificadas e documentadas');
    $check($pa['turnover']['geral_percentual'] === RhIndicadoresService::taxaTurnoverPeriodo($pa['desligamentos']['periodo'], $pa['turnover']['ativos_periodo']), '(C) O Turnover do Período do People Analytics segue a sua fórmula (inalterada)');
    $check(abs($ind['turnover_periodo'] - RhIndicadoresService::taxaTurnover(3, $ind['headcount_inicio_periodo'], RhIndicadoresService::headcountEm((new RhIndicadoresRepository())->buscarContratos($filtro), $hoje))) < 1e-9, '(C) O Turnover no período da tela antiga continua calculável pela própria fórmula (média de headcounts) — fórmulas não foram alteradas');

    // ---- D. Soma = Headcount; população consolidada ----------------------------------------------------------------------
    $painelGlobal = (new PeopleAnalyticsService())->montarPainel([], $inicio, $hoje, null, null, $ano);
    foreach (['unidade', 'cargo', 'centro_custo'] as $campo) {
        $soma = array_sum(array_column($painelGlobal['quadro_dimensoes'][$campo]['headcount'], 'quantidade'));
        $check($soma === $painelGlobal['headcount']['atual'], "(D) Soma do quadro por {$campo} (global) = Headcount Atual ({$soma})");
    }
    $semAno = (new PeopleAnalyticsService())->montarPainel($filtro, $inicio, $hoje);
    $check($semAno['turnover_acumulado_anual'] === null, '(D) Sem ano de referência o acumulado não é calculado (compatível com os chamadores antigos)');
    $mesmoGlobal = (new PeopleAnalyticsService())->montarPainel([], $inicio, $hoje);
    $check($mesmoGlobal['headcount'] === $painelGlobal['headcount'] && $mesmoGlobal['turnover']['geral_percentual'] === $painelGlobal['turnover']['geral_percentual'] && $mesmoGlobal['admissoes'] === $painelGlobal['admissoes'] && $mesmoGlobal['desligamentos'] === $painelGlobal['desligamentos'], '(D) Headcount, Turnover do Período, Admissões e Desligamentos não dependem dos blocos migrados');
    $hcAcumuladoGlobal = array_column($painelGlobal['turnover_acumulado_anual']['meses'], 'headcount_fechamento', 'mes');
    $hcPaMes = static function (int $mes) use ($ano): int {
        $fim = (new DateTimeImmutable(sprintf('%04d-%02d-01', $ano, $mes)))->modify('last day of this month');
        return (int)(new PeopleAnalyticsService())->montarPainel([], new DateTimeImmutable("{$ano}-01-01"), $fim)['headcount']['atual'];
    };
    $mesCheio = max(1, (int)$hoje->format('n') - 1);
    $check(($hcAcumuladoGlobal[$mesCheio] ?? -1) === $hcPaMes($mesCheio), "(D) Headcount de fechamento do acumulado (mês {$mesCheio}, global) = Headcount do People Analytics na mesma data — população consolidada (D01)");

    // ---- G. Filtros contextuais Unidade/Cargo/Centro de custo: equivalência com a tela antiga, nos mesmos filtros ----------------
    $codU = static fn(string $n): string => 'U' . $n . $suffix;
    $conjuntos = [
        'unidade 1' => ['unidade' => $codU('1')],
        'unidade 2' => ['unidade' => $codU('2')],
        'cargo 1' => ['cargo' => 'ZZ Cargo 1'],
        'centro de custo 2' => ['centro_custo' => 'ZZ CC 2'],
        'unidade 2 + cargo 1' => ['unidade' => $codU('2'), 'cargo' => 'ZZ Cargo 1'],
        'unidade 1 + cargo 2 + centro de custo 1' => ['unidade' => $codU('1'), 'cargo' => 'ZZ Cargo 2', 'centro_custo' => 'ZZ CC 1'],
    ];
    $mapa = static fn(array $l): array => array_column($l, 'quantidade', 'label');
    $kpisBase = (new PeopleAnalyticsService())->montarPainel($filtro, $inicio, $hoje, null, null, $ano);
    foreach ($conjuntos as $rotulo => $dims) {
        $velho = (new RhIndicadoresService())->montarPainel($filtro + array_filter(['codigo_unidade' => $dims['unidade'] ?? '', 'cargo' => $dims['cargo'] ?? '', 'centro_custo' => $dims['centro_custo'] ?? '']), $inicio, $hoje, $ano);
        $novo = (new PeopleAnalyticsService())->montarPainel($filtro, $inicio, $hoje, null, null, $ano, array_filter(['codigo_unidade' => $dims['unidade'] ?? '', 'cargo' => $dims['cargo'] ?? '', 'centro_custo' => $dims['centro_custo'] ?? '']));
        $mA = $velho['turnover_acumulado_anual']['meses'];
        $mB = $novo['turnover_acumulado_anual']['meses'];
        $igualAc = count($mA) === count($mB);
        foreach ($mA as $i => $m) {
            $igualAc = $igualAc && ($mB[$i]['headcount_fechamento'] ?? -1) === $m['headcount_fechamento'] && $mB[$i]['desligados_acumulados'] === $m['desligados_acumulados'] && $mB[$i]['taxa'] === $m['taxa'];
        }
        $igualHc = true;
        foreach (['unidade' => 'distribuicao_unidade', 'cargo' => 'distribuicao_cargo', 'centro_custo' => 'distribuicao_centro_custo'] as $campo => $chave) {
            $a = $mapa($velho[$chave]);
            $b = $mapa($novo['quadro_dimensoes'][$campo]['headcount']);
            ksort($a);
            ksort($b);
            $igualHc = $igualHc && $a === $b;
        }
        $check($novo['turnover_precoce'] === $velho['turnover_precoce'] && $novo['motivos_rescisao'] === $velho['motivos_rescisao'] && $novo['permanencia'] === $velho['tempo_permanencia'] && $igualAc && $igualHc, "(G) filtro [{$rotulo}]: precoce+faixas, motivos, permanência, quadro por dimensão e acumulado idênticos aos da tela antiga nos mesmos filtros");
        $check($novo['headcount'] === $kpisBase['headcount'] && $novo['turnover']['geral_percentual'] === $kpisBase['turnover']['geral_percentual'] && $novo['admissoes'] === $kpisBase['admissoes'] && $novo['desligamentos'] === $kpisBase['desligamentos'] && $novo['evolucao_mensal'] === $kpisBase['evolucao_mensal'], "(G) filtro [{$rotulo}]: Headcount, Turnover do Período, Admissões, Desligamentos e evolução mensal NÃO mudam (indicadores que não os suportavam)");
    }
    $n2 = (new PeopleAnalyticsService())->montarPainel($filtro, $inicio, $hoje, null, null, $ano, ['codigo_unidade' => $codU('2')]);
    $check($n2['turnover_precoce']['total_desligamentos'] === 2 && $n2['turnover_precoce']['percentual_precoce'] === 100.0 && array_sum(array_column($n2['quadro_dimensoes']['cargo']['headcount'], 'quantidade')) === 0, '(G) à mão: unidade 2 (D, E) = 2 desligados, 100,0% precoce e headcount atual 0');
    $n1 = (new PeopleAnalyticsService())->montarPainel($filtro, $inicio, $hoje, null, null, $ano, ['codigo_unidade' => $codU('1')]);
    $check($n1['turnover_precoce']['total_desligamentos'] === 1 && $n1['turnover_precoce']['percentual_precoce'] === 0.0 && array_sum(array_column($n1['quadro_dimensoes']['unidade']['headcount'], 'quantidade')) === 2, '(G) à mão: unidade 1 (A, B, C) = 1 desligado (C, > 90 dias) = 0,0% precoce e 2 ativos');
    // combinação com Setor (código oficial no People Analytics × texto na tela antiga: mesma dimensão nas fixtures) e com Empresa
    $vS = (new RhIndicadoresService())->montarPainel($filtro + ['setor' => 'ZZ Setor 1', 'codigo_unidade' => $codU('1')], $inicio, $hoje, $ano);
    $nS = (new PeopleAnalyticsService())->montarPainel($filtro + ['codigo_setor' => 'ZZS1' . $suffix], $inicio, $hoje, null, null, $ano, ['codigo_unidade' => $codU('1')]);
    $check($nS['turnover_precoce'] === $vS['turnover_precoce'] && $nS['permanencia'] === $vS['tempo_permanencia'] && $nS['turnover_acumulado_anual']['resumo']['taxa'] === $vS['turnover_acumulado_anual']['resumo']['taxa'], '(G) combinação Empresa + Setor + Unidade idêntica à tela antiga');
    $nVazio = (new PeopleAnalyticsService())->montarPainel($filtro, $inicio, $hoje, null, null, $ano, ['codigo_unidade' => 'NAO-EXISTE']);
    $check($nVazio['turnover_precoce']['total_desligamentos'] === 0 && $nVazio['permanencia']['faixas'] === [] && $nVazio['quadro_dimensoes']['unidade']['headcount'] === [], '(G) combinação sem contratos: estados vazios, nunca zero fabricado');

    // ---- E. View ----------------------------------------------------------------------------------------------------------
    $abasTodas = ['visao-geral' => 'Visão geral', 'turnover' => 'Turnover e desligamentos', 'recrutamento' => 'Recrutamento', 'desenvolvimento' => 'Desenvolvimento', 'integracao' => 'Integração', 'colaboradores' => 'Colaboradores'];
    $abasViewer = array_diff_key($abasTodas, ['colaboradores' => 1]);
    $contexto = static fn(bool $anoExp, bool $dimExp, string $dim = 'unidade', ?int $anoSel = null): array => [
        'ano_acumulado' => $anoSel ?? $ano, 'anos_acumulado' => [$ano => "{$ano} (ano atual)", $ano - 1 => ($ano - 1) . ' (ano anterior)'],
        'ano_acumulado_explicito' => $anoExp, 'dimensao_quadro' => $dim, 'dimensao_quadro_explicita' => $dimExp,
    ];
    $renderizar = static function (array $painel, array $abas, array $ctx, ?array $listagem = null, bool $pode = true) use ($filtro): string {
        return (new View())->renderPartial('admin/partials/dashboard/resultado', [
            'painel' => $painel, 'erro' => null, 'listagem' => $listagem,
            'opcoesFiltro' => ['empresas' => [], 'setores' => [], 'gestores' => []],
            'filtrosSelecionados' => ['empresa' => $filtro['codigo_empresa'], 'setor' => '', 'gestor' => ''],
            'filtrosInterativos' => ['sexo' => '', 'motivo_categoria' => '', 'contexto_lista' => 'ativos', 'mes_evento' => ''],
            'comparativos' => ['ano_anterior' => 'Mesmo período do ano anterior', 'anterior' => 'Período imediatamente anterior'],
            'comparativoSelecionado' => 'ano_anterior', 'periodoSelecionado' => '12m',
            'periodoParams' => ['mes' => '', 'ano' => '', 'data_inicio' => '', 'data_fim' => ''], 'porPagina' => 20,
            'abas' => $abas, 'abaSelecionada' => 'turnover', 'contextoTurnover' => $ctx, 'podeVerIndicadoresRh' => $pode,
        ]);
    };
    $xpath = static function (string $html): DOMXPath {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        return new DOMXPath($dom);
    };
    $html = $renderizar($pa, $abasViewer, $contexto(false, false));
    $x = $xpath($html);
    $painelTurnover = $x->query("//div[@id='pa-painel-turnover']")->item(0);
    $painelVisao = $x->query("//div[@id='pa-painel-visao-geral']")->item(0);
    $check($painelTurnover !== null && $x->query(".//*[@data-pa-bloco='turnover-precoce']", $painelTurnover)->length === 1 && $x->query(".//*[@data-pa-bloco='motivos-rescisao']", $painelTurnover)->length === 1
        && $x->query(".//*[@data-pa-bloco='tempo-permanencia']", $painelTurnover)->length === 1 && $x->query(".//*[@data-pa-bloco='turnover-acumulado']", $painelTurnover)->length === 1
        && $x->query(".//*[@data-pa-bloco='quadro-dimensao']", $painelTurnover)->length === 1, '(E) Os cinco blocos migrados estão na aba Turnover e desligamentos');
    $check($painelVisao !== null && $x->query(".//*[@data-pa-bloco]", $painelVisao)->length === 0 && $x->query(".//section[@aria-label='Resumo executivo']/*[contains(@class,'pa-kpi')]", $painelVisao)->length === 6, '(E) A Visão Geral continua com os 6 KPIs e sem nenhum bloco migrado');
    $texto = static fn(?DOMNode $n): string => $n === null ? '' : trim(preg_replace('/\s+/u', ' ', $n->textContent));
    $check(str_contains($texto($x->query("//*[@data-pa-precoce-percentual]")->item(0)), '66,7%') && str_contains($texto($x->query("//*[@data-pa-acumulado-taxa]")->item(0)), (string)number_format((float)$ultimo['taxa'], 1, ',', '.') . '%'), '(E) A tela exibe os valores do painel (precoce 66,7%, TO acumulado) sem recalcular');
    $selAno = $x->query("//select[@data-pa-ano-acumulado-select]/option");
    $check($selAno->length === 2 && $x->query("//select[@data-pa-ano-acumulado-select]/option[@selected]")->item(0)->getAttribute('value') === (string)$ano, '(E) Ano de referência: só ano atual e anterior (whitelist), atual selecionado');
    $selDim = $x->query("//select[@data-pa-dimensao-quadro-select]/option");
    $valoresDim = [];
    foreach ($selDim as $o) {
        $valoresDim[] = $o->getAttribute('value');
    }
    $check($valoresDim === ['unidade', 'cargo', 'centro_custo'], '(E) Dimensão do quadro: Unidade, Cargo e Centro de custo (Empresa e Setor têm cards próprios)');
    $cont = $x->query("//div[@id='pa-resultado']")->item(0);
    $check($cont->getAttribute('data-pa-ano-acumulado') === '' && $cont->getAttribute('data-pa-dimensao-quadro') === '', '(E) Padrões ficam fora do estado (data-pa-* vazios) — a URL só leva escolhas explícitas');
    $htmlExp = $renderizar($pa, $abasViewer, $contexto(true, true, 'cargo', $ano - 1));
    $xe = $xpath($htmlExp);
    $contE = $xe->query("//div[@id='pa-resultado']")->item(0);
    $check($contE->getAttribute('data-pa-ano-acumulado') === (string)($ano - 1) && $contE->getAttribute('data-pa-dimensao-quadro') === 'cargo', '(E) Escolhas explícitas viram estado (data-pa-ano-acumulado / data-pa-dimensao-quadro)');
    $hrefAba = $xe->query("//a[@data-pa-aba-link='integracao']")->item(0)->getAttribute('href');
    $check(str_contains($hrefAba, 'ano_acumulado=' . ($ano - 1)) && str_contains($hrefAba, 'dimensao_quadro=cargo'), '(E) Os links das abas (sem JavaScript) levam o ano de referência e a dimensão escolhidos');
    $hiddenForm = $xe->query("//form[@data-pa-form-contextual]//input[@name='dimensao_quadro']");
    $check($hiddenForm->length === 2 && $xe->query("//form[@data-pa-form-contextual]//input[@name='aba'][@value='turnover']")->length === 3, '(E) Cada formulário contextual preserva os demais filtros e a aba, e não duplica o próprio campo');
    $check(!str_contains($html, 'ZZNOME') && !str_contains($html, $cpf(1)) && $x->query("//div[@id='pa-painel-colaboradores']")->length === 0 && $x->query("//*[@data-pa-tabela-colaboradores]")->length === 0, '(E) Viewer: nenhum dado nominal (nome/CPF), sem aba nem lista de Colaboradores — os blocos migrados são só agregados');
    $check(str_contains($texto($x->query("//*[@data-pa-bloco='turnover-acumulado']")->item(0)), 'Metodologia própria') && str_contains($texto($x->query("//*[@data-pa-bloco='turnover-acumulado']")->item(0)), 'rescisões técnicas'), '(E) O acumulado se declara de metodologia própria e avisa a diferença para o KPI Desligamentos');
    // Permissão: os blocos migrados continuam atrás de `indicadores_rh.visualizar` (reidentificação alta) — a consolidação não amplia acesso.
    $htmlSemPermissao = $renderizar($pa, $abasViewer, $contexto(false, false), null, false);
    $xs = $xpath($htmlSemPermissao);
    $check($xs->query("//*[@data-pa-bloco]")->length === 0 && !str_contains($htmlSemPermissao, 'TO acumulado') && !str_contains($htmlSemPermissao, 'data-pa-ano-acumulado-select') && !str_contains($htmlSemPermissao, 'data-pa-dimensao-quadro-select') && $xs->query("//div[@id='pa-painel-turnover']//*[@data-pa-tabela='empresa']")->length === 1, '(E) Sem indicadores_rh.visualizar o HTML NÃO contém nenhum bloco migrado (nem valores nem seletores); a aba Turnover segue com o que já tinha');
    $srcAdmin = $fonte('app/controllers/AdminController.php');
    $check(substr_count($srcAdmin, 'podeVerIndicadoresRh()') === 3 && str_contains($srcAdmin, "Authorization::temPermissao('indicadores_rh.visualizar')") && substr_count($srcAdmin, '$podeVerIndicadoresRh ? $contextoTurnover') === 2, '(E) Decisão no BACKEND (index e /dados): sem a permissão o Turnover Acumulado nem é calculado');
    $htmlSemAcumulado = $renderizar(array_replace($pa, ['turnover_acumulado_anual' => null]), $abasViewer, $contexto(false, false));
    $check(!str_contains($htmlSemAcumulado, 'data-pa-bloco="turnover-acumulado"'), '(E) Sem acumulado calculado o bloco não é emitido (nada inventado)');
    $htmlVazio = $renderizar(array_replace($pa, ['turnover_precoce' => RhIndicadoresService::turnoverPrecoce([]), 'motivos_rescisao' => [], 'permanencia' => RhIndicadoresService::tempoPermanencia([], $hoje), 'quadro_dimensoes' => ['unidade' => ['headcount' => [], 'turnover' => []]]]), $abasViewer, $contexto(false, false));
    $check(substr_count($htmlVazio, 'Nenhum desligamento no período selecionado.') >= 2 && str_contains($htmlVazio, 'Sem colaboradores ativos') , '(E) Estados vazios explícitos (sem desligamentos / sem ativos / sem dados na dimensão), nunca zero fabricado');

    // ---- F. Rota antiga, navegação, assets ----------------------------------------------------------------------------------
    $dest = AdminRhIndicadoresController::destinoPeopleAnalytics([
        'periodo' => 'ano_anterior', 'empresa' => '0007', 'unidade' => 'X', 'cargo' => 'Y', 'setor' => 'Z', 'centro_custo' => 'W', 'ano_acumulado' => '2025', 'dimensao' => 'cargo',
    ]);
    parse_str((string)parse_url($dest, PHP_URL_QUERY), $q);
    $check(parse_url($dest, PHP_URL_PATH) === '/admin/dashboard' && $q === ['aba' => 'turnover', 'periodo' => 'ano_anterior', 'empresa' => '0007', 'ano_acumulado' => '2025', 'dimensao_quadro' => 'cargo'], '(F) A rota antiga leva à aba Turnover do People Analytics repassando só período, empresa, ano do acumulado e dimensão');
    $hostil = AdminRhIndicadoresController::destinoPeopleAnalytics(['periodo' => '//evil.example', 'empresa' => 'a b<script>', 'ano_acumulado' => '20x5', 'dimensao' => 'empresa; DROP', 'redirect' => 'http://evil.example']);
    $check($hostil === '/admin/dashboard?aba=turnover', '(F) Valores fora da whitelist (período, empresa, ano, dimensão, parâmetros extras) são descartados — destino sempre fixo e interno: ' . $hostil);
    $check(AdminRhIndicadoresController::destinoPeopleAnalytics(['periodo' => '12m']) === '/admin/dashboard?aba=turnover' && AdminRhIndicadoresController::destinoPeopleAnalytics(['dimensao' => 'unidade']) === '/admin/dashboard?aba=turnover&dimensao_quadro=unidade', '(F) Período padrão (12m) não vai para a URL; dimensão válida vai');
    $srcCtl = $fonte('app/controllers/AdminRhIndicadoresController.php');
    $check(str_contains($srcCtl, "Auth::requireRole(['admin', 'rh', 'viewer'])") && str_contains($srcCtl, "Authorization::requirePermissao('indicadores_rh.visualizar')") && strpos($srcCtl, 'requirePermissao') < strpos($srcCtl, 'redirect(self::'), '(F) A rota antiga continua exigindo papel e a mesma permissão ANTES de redirecionar (nenhum acesso novo); o destino aplica a própria autorização');
    $check(!is_file(BASE_PATH . '/app/views/admin/indicadores-rh.php') && is_file(BASE_PATH . '/app/services/RhIndicadoresService.php') && is_file(BASE_PATH . '/app/repositories/RhIndicadoresRepository.php'), '(F) A view duplicada saiu; service e repository compartilhados permanecem');
    $routes = $fonte('index.php');
    $check(str_contains($routes, "'/admin/indicadores-rh', [AdminRhIndicadoresController::class, 'index']") && str_contains($routes, "'/admin/indicadores-rh/sincronizar'") && str_contains($routes, "'/admin/indicadores-rh/sincronizar/status'"), '(F) Rotas preservadas: a antiga (agora redireciona) e os endpoints de sincronização usados pelo botão');
    $nav = PortalNavegacaoService::definicaoAbas()['indicadores'];
    $card = null;
    foreach (PortalNavegacaoService::definicao() as $c) {
        if ($c['chave'] === 'indicadores') {
            $card = $c;
        }
    }
    $check(array_column($nav['abas'], 'chave') === ['people-analytics'] && $card !== null && array_column($card['itens'], 'href') === ['/admin/dashboard'], '(F) Navegação: Indicadores de RH saiu das abas e do card da Central; People Analytics permanece');
    foreach (['app/services/PortalNavegacaoService.php'] as $arq) {
        $check(!preg_match('#\'href\' => \'/admin/indicadores-rh\'#', $fonte($arq)), "(F) {$arq}: nenhum link de navegação para a tela antiga");
    }
    $js = $fonte('assets/people-analytics-interativo.js');
    $check($js === $fonte('public/assets/people-analytics-interativo.js') && str_contains($js, "ano_acumulado: d.paAnoAcumulado") && str_contains($js, "'ano_acumulado', 'dimensao_quadro'") && str_contains($js, 'data-pa-ano-acumulado-select') && str_contains($js, 'data-pa-dimensao-quadro-select'), '(F) JS: estado, URL e seletores contextuais (cópia idêntica em public/assets) — um único gerenciamento de estado');
    $dash = $fonte('app/views/admin/dashboard.php');
    $check(str_contains($dash, 'data-sync-btn') && str_contains($dash, '/admin/indicadores-rh/sincronizar"') && str_contains($dash, "ui_script_pagina('indicadores-rh.js')") && $fonte('assets/indicadores-rh.js') === $fonte('public/assets/indicadores-rh.js'), '(F) Botão "Atualizar dados" migrado para o People Analytics (mesmos endpoints e JS externo)');
    $check(str_contains($dash, 'data-pa-campo-ano-acumulado') && str_contains($dash, 'data-pa-campo-dimensao-quadro'), '(F) A barra global preserva o ano de referência e a dimensão ao trocar período/filtros');
} finally {
    if ($criados !== []) {
        $ph = implode(',', array_fill(0, count($criados), '?'));
        $pdo->prepare("DELETE FROM colaboradores_metadados WHERE identificador IN ($ph)")->execute($criados);
    }
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nPEOPLE_ANALYTICS_CONSOLIDACAO_INDICADORES_OK\n";

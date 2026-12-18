<?php

/**
 * Integração — People Analytics, readequação de UI, Etapa C (2026-11): tabelas consolidadas da aba Turnover.
 * Prova que a VIEW só apresenta (nunca recalcula) e junta séries pela CHAVE OFICIAL, nunca pela posição:
 *   A. Turnover por Empresa = turnover.por_empresa (mesma ordem, colaboradores no período, desligamentos, taxa) +
 *      headcount_por_empresa por código; empresa sem correspondência aparece com "—" (nunca 0 inventado);
 *   B. Turnover por Setor = turnover.por_setor (mesma ordem, por taxa) + colaboradores_por_setor_comparativo por
 *      código; "Setor não informado" visível e clicável pelo sentinela; setor só na série comparativa aparece;
 *      divergência entre séries fica explícita;
 *   C. Sexo, Desligamentos por Faixa Etária (nome corrigido), Desligamentos por Motivo e Entrevistas de Desligamento
 *      com os mesmos valores do painel; estados vazios;
 *   D. página real (admin e viewer): mesmas tabelas a partir do service, sem os blocos repetidos de antes.
 * Painel real do PeopleAnalyticsService (banco local); os casos de borda são variações do MESMO painel, só neste teste.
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
$texto = static fn(?DOMNode $n): string => $n === null ? '' : trim(preg_replace('/\s+/u', ' ', $n->textContent));
$n0 = static fn($v): string => number_format((float)$v, 0, ',', '.');
$pct = static fn($v): string => number_format((float)$v, 1, ',', '.') . '%';
$renderizar = static function (array $painel, string $empresa = '', string $setor = ''): string {
    return (new View())->renderPartial('admin/partials/dashboard/resultado', [
        'painel' => $painel, 'erro' => null, 'listagem' => null,
        'opcoesFiltro' => ['empresas' => [], 'setores' => [], 'gestores' => []],
        'filtrosSelecionados' => ['empresa' => $empresa, 'setor' => $setor, 'gestor' => ''],
        'filtrosInterativos' => ['sexo' => '', 'motivo_categoria' => '', 'contexto_lista' => 'ativos', 'mes_evento' => ''],
        'comparativos' => ['ano_anterior' => 'Mesmo período do ano anterior', 'anterior' => 'Período imediatamente anterior'],
        'comparativoSelecionado' => 'ano_anterior', 'periodoSelecionado' => '12m',
        'periodoParams' => ['mes' => '', 'ano' => '', 'data_inicio' => '', 'data_fim' => ''], 'porPagina' => 20,
        'abas' => ['visao-geral' => 'Visão geral', 'turnover' => 'Turnover e desligamentos'], 'abaSelecionada' => 'turnover',
    ]);
};
/** @return array<int,array{cells:string[],clique:?string}> */
$linhas = static function (DOMXPath $x, string $tabela): array {
    $out = [];
    foreach ($x->query("//article[@data-pa-tabela='{$tabela}']//tbody/tr") as $tr) {
        $cells = [];
        foreach ($x->query('./th|./td', $tr) as $c) {
            $cells[] = trim(preg_replace('/\s+/u', ' ', $c->textContent));
        }
        $span = $x->query('./th/span', $tr)->item(0);
        $out[] = ['cells' => $cells, 'clique' => $span instanceof DOMElement && $span->hasAttribute('data-pa-dimensao') ? $span->getAttribute('data-pa-dimensao') . '=' . $span->getAttribute('data-pa-valor') : null];
    }
    return $out;
};

$hoje = DateHelper::hojeOperacional();
$inicio = $hoje->modify('first day of this month')->modify('-11 months');
[$compIni, $compFim] = RhIndicadoresService::periodoMesmoIntervaloAnoAnterior($inicio, $hoje);
$painel = (new PeopleAnalyticsService())->montarPainel([], $inicio, $hoje, $compIni, $compFim);

// ---- A. empresa ----------------------------------------------------------------------------------------------------
$x = $xpath($renderizar($painel));
$hcPorCodigo = array_column($painel['headcount_por_empresa'], 'quantidade', 'codigo');
$esperadoEmpresa = [];
foreach ($painel['turnover']['por_empresa'] as $l) {
    $esperadoEmpresa[] = ['cells' => [$l['label'], array_key_exists($l['codigo'], $hcPorCodigo) ? $n0($hcPorCodigo[$l['codigo']]) : '—', $n0($l['ativos_periodo']), $n0($l['desligamentos']), $pct($l['taxa'])], 'clique' => 'empresa=' . $l['codigo']];
}
foreach ($painel['headcount_por_empresa'] as $l) {
    if (!in_array($l['codigo'], array_column($painel['turnover']['por_empresa'], 'codigo'), true)) {
        $esperadoEmpresa[] = ['cells' => [$l['label'], $n0($l['quantidade']), '—', '—', '—'], 'clique' => 'empresa=' . $l['codigo']];
    }
}
$check($esperadoEmpresa !== [] && $linhas($x, 'empresa') === $esperadoEmpresa, '(A) Turnover por Empresa: cada linha = mesma empresa nas duas séries (por código), mesma ordem, valores do painel sem recálculo (' . count($esperadoEmpresa) . ' linhas)');
$check($x->query("//article[@data-pa-tabela='empresa']//thead/tr/th")->length === 5 && str_contains($texto($x->query("//article[@data-pa-tabela='empresa']")->item(0)), 'colaboradores ativos no encerramento do período selecionado'), '(A) colunas Empresa | Headcount no fechamento | Colaboradores no período | Desligamentos | Turnover, com os dois conceitos explicados');

$semHc = $painel;
$removida = array_shift($semHc['headcount_por_empresa']);
$xs = $xpath($renderizar($semHc));
$linhaRemovida = array_values(array_filter($linhas($xs, 'empresa'), static fn($l) => $l['clique'] === 'empresa=' . $removida['codigo']))[0] ?? null;
$check($linhaRemovida !== null && $linhaRemovida['cells'][1] === '—' && $linhaRemovida['cells'][2] !== '—', '(A) empresa sem correspondência no Headcount: continua na tabela, headcount "—" (nunca 0), turnover preservado');
$soHc = $painel;
$soHc['headcount_por_empresa'][] = ['codigo' => 'ZZSOHC', 'label' => 'ZZ Só no Headcount', 'quantidade' => 7];
$linhasSoHc = $linhas($xpath($renderizar($soHc)), 'empresa');
$check(end($linhasSoHc)['cells'] === ['ZZ Só no Headcount', '7', '—', '—', '—'], '(A) empresa só no Headcount: aparece no fim, sem turnover inventado');
$vazio = $painel;
$vazio['headcount_por_empresa'] = [];
$vazio['turnover']['por_empresa'] = [];
$vazio['turnover']['por_setor'] = [];
$vazio['colaboradores_por_setor_comparativo'] = [];
$hv = $renderizar($vazio);
$check(substr_count($hv, 'Nenhum contrato para os filtros selecionados.') >= 2 && !str_contains($hv, '<table class="pa-tabela">'), '(A/B) sem dados: estado vazio nas duas tabelas, nenhuma tabela vazia');

// ---- B. setor --------------------------------------------------------------------------------------------------------
$compPorCodigo = array_column($painel['colaboradores_por_setor_comparativo'], null, 'codigo');
$esperadoSetor = [];
foreach ($painel['turnover']['por_setor'] as $l) {
    $c = $compPorCodigo[$l['codigo']] ?? null;
    $esperadoSetor[] = ['cells' => [$l['label'], $n0($l['ativos_periodo']), $c === null ? '—' : $n0($c['comparativo']), $n0($l['desligamentos']), $pct($l['taxa'])], 'clique' => 'setor=' . ($l['codigo'] === '' ? ColaboradorMetadadosConsultaRepository::SETOR_NAO_INFORMADO : $l['codigo'])];
}
$check($esperadoSetor !== [] && $linhas($x, 'setor') === $esperadoSetor, '(B) Turnover por Setor: mesma ordem (taxa) e valores do painel; comparativo juntado por código (' . count($esperadoSetor) . ' linhas)');
$naoInf = array_values(array_filter($linhas($x, 'setor'), static fn($l) => $l['cells'][0] === 'Setor não informado'));
$check(count($naoInf) === 1 && $naoInf[0]['clique'] === 'setor=__sem_setor__' && $x->query("//article[@data-pa-tabela='setor']//tr[@class='pa-tabela-linha--neutra']")->length === 1, '(B) "Setor não informado": visível, clicável pelo sentinela, destacado como neutro');
$check(!str_contains($renderizar($painel), 'série comparativa:'), '(B) dados reais: as duas séries de setor batem (nenhuma divergência a sinalizar)');
$div = $painel;
$codigoDiv = $div['colaboradores_por_setor_comparativo'][0]['codigo'];
$div['colaboradores_por_setor_comparativo'][0]['atual'] += 5;
$div['colaboradores_por_setor_comparativo'][] = ['codigo' => 'ZZSOCOMP', 'label' => 'ZZ Só no Comparativo', 'atual' => 0, 'comparativo' => 3];
$ld = $linhas($xpath($renderizar($div)), 'setor');
$linhaDiv = array_values(array_filter($ld, static fn($l) => $l['clique'] === 'setor=' . ($codigoDiv === '' ? '__sem_setor__' : $codigoDiv)))[0] ?? null;
$check($linhaDiv !== null && str_contains($linhaDiv['cells'][1], '(série comparativa: '), '(B) divergência entre as séries: os dois números ficam visíveis (nada é escolhido em silêncio)');
$check(end($ld)['cells'] === ['ZZ Só no Comparativo', '0', '3', '—', '—'], '(B) setor só na série comparativa: aparece, sem turnover inventado');

// ---- C. cards e entrevistas ------------------------------------------------------------------------------------------
$h = $renderizar($painel);
$check(str_contains($h, '>Desligamentos por Faixa Etária</h2>') && !str_contains($h, 'Turnover por Faixa Etária') && str_contains($h, '(não é taxa de turnover)'), '(C) "Desligamentos por Faixa Etária": nome corrigido, sem a denominação antiga');
$g = $painel['turnover']['genero'];
$check(str_contains($h, '>Turnover por Sexo</h2>') && str_contains($h, $pct($g['masculino']['taxa'])) && str_contains($h, (int)$g['masculino']['desligamentos'] . ' desligamento(s) · ' . (int)$g['masculino']['ativos_periodo'] . ' colaboradores no período'), '(C) Turnover por Sexo: taxa, desligamentos e colaboradores do painel');
$okMotivo = $painel['desligamentos_por_motivo']['total'] === 0 || array_reduce($painel['desligamentos_por_motivo']['categorias'], static fn($ok, $c) => $ok && str_contains($h, $c['quantidade'] . ' · ' . number_format((float)$c['percentual'], 1, ',', '.') . '%'), true);
$check(str_contains($h, '>Desligamentos por Motivo</h2>') && $okMotivo && str_contains($h, 'data-pa-dimensao="motivo"'), '(C) Desligamentos por Motivo: valores do painel e clique para filtrar');
$ed = $painel['entrevista_desligamento']['executivo'];
$check(str_contains($h, '>Entrevistas de Desligamento</h2>') && str_contains($h, 'base: ' . $n0($ed['desligamentos']) . ' desligamento(s) no período, todas as unidades') && str_contains($h, 'Entrevistas Respondidas') && str_contains($h, 'eNPS'), '(C) Entrevistas: geradas, respondidas/taxa, eNPS e a base de desligamentos da própria entrevista (legenda, não KPI repetido)');
$check(str_contains($h, '>Motivo apontado na entrevista</h3>') && str_contains($h, 'diferente do motivo formal da rescisão') && str_contains($h, 'Motivo formal do cadastro (RHCONTRATOS)'), '(C) motivo da entrevista × motivo formal: as duas fontes continuam separadas e explicadas');
$semFaixa = $painel;
$semFaixa['turnover']['faixa_etaria'] = null;
$check(str_contains($renderizar($semFaixa), 'Dados insuficientes — nenhum desligamento classificável por idade no período.'), '(C) faixa etária sem dados: estado vazio');
$check(!str_contains($h, '>Headcount por Empresa</h2>') && !str_contains($h, '>Desligamentos por Empresa</h2>') && !str_contains($h, 'Colaboradores por Setor — Comparativo') && !str_contains($h, "Visão comparativa"), '(C) blocos repetidos substituídos pelas tabelas (sem gráfico duplicado de empresa/setor)');
$check(preg_match('/(?:bg|text|border)-\[#/', (string)file_get_contents(BASE_PATH . '/app/views/admin/partials/dashboard/resultado.php')) === 0, '(C) sem classes de cor arbitrária (hex) no partial');

// ---- D. página real (admin e viewer) -----------------------------------------------------------------------------
$pdo = Database::conn();
$criados = [];
$perm = (int)$pdo->query("SELECT id FROM permissoes WHERE codigo = 'dashboard.visualizar'")->fetchColumn();
$sessaoOriginal = $_SESSION;
$getOriginal = $_GET;
try {
    foreach (['admin', 'viewer'] as $role) {
        $id = User::create('ZZPAT ' . $role, 'zzpat.' . $role . '.' . substr((string)time(), -6) . random_int(10, 99) . '@teste.local', password_hash('x', PASSWORD_BCRYPT), $role);
        User::setActiveStatus($id, true);
        $criados[] = $id;
        Authorization::sincronizar($id, [$perm]);
        $_SESSION = ['user' => true, 'user_id' => $id, 'user_role' => $role, 'user_name' => 'ZZPAT', 'user_is_supervisor' => 0];
        $_GET = ['aba' => 'turnover'];
        ui_titulo_pagina(null, true);
        ui_script_pagina(null, true);
        ob_start();
        try {
            (new AdminController())->index();
        } finally {
            $pag = (string)ob_get_clean();
        }
        $xp = $xpath($pag);
        $check(!preg_match('/Warning:|Notice:|Deprecated:|Fatal error/', $pag) && $xp->query("//div[@id='pa-painel-turnover']//article[@data-pa-tabela='empresa']//tbody/tr")->length === count($esperadoEmpresa)
            && $xp->query("//div[@id='pa-painel-turnover']//article[@data-pa-tabela='setor']//tbody/tr")->length === count($esperadoSetor), "(D) {$role}: página real com as duas tabelas completas na aba Turnover");
    }
} finally {
    $_SESSION = $sessaoOriginal;
    $_GET = $getOriginal;
    foreach ($criados as $id) {
        $pdo->prepare('DELETE FROM usuario_permissoes WHERE usuario_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
    }
}

echo implode("\n", $relatorio) . "\n";
if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nPEOPLE_ANALYTICS_TABELAS_OK\n";

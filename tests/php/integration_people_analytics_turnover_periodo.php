<?php

/**
 * Integração — People Analytics, KPI "Turnover do Período" (2026-12).
 *
 * O KPI mostra o turnover do INTERVALO COMPLETO selecionado, ao lado do "Turnover Geral" (que continua mostrando a
 * competência mensal mais recente). Não há cálculo novo: a view apresenta os totais que PeopleAnalyticsService::
 * montarPainel() já calcula para o intervalo inteiro (desligamentos.periodo ÷ turnover.ativos_periodo, mesmas regras
 * de elegibilidade) e o comparativo com a mesma fórmula (turnover.comparativo). Prova, com casos conhecidos:
 *   1. numerador, denominador e resultado exatos — nunca soma nem média dos meses;
 *   2. filtros de Empresa, Setor e Empresa+Setor;
 *   3. comparativo com a mesma metodologia (e comparativo sem base);
 *   4. período sem desligamentos (0,0% com base) e denominador zero ("Sem base", nunca 0,0% artificial);
 *   5. modalidades de período resolvidas pelo controller (6m, 12m, mês específico, ano anterior, personalizado) via
 *      o endpoint AJAX real, com as datas do cálculo explícitas; Admin, RH e Viewer;
 *   6. o Turnover Geral continua com o mesmo valor (competência mais recente).
 */

require __DIR__ . '/../../app/core/bootstrap.php';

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
$xpath = static function (string $html): DOMXPath {
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    return new DOMXPath($dom);
};
$txt = static fn(?DOMNode $n): string => $n === null ? '' : trim(preg_replace('/\s+/u', ' ', $n->textContent));

/** Extrai os textos do KPI de um HTML do resultado: [rotulo => [valor, apoio, base, variacao, classe]]. */
$lerKpis = static function (string $html) use ($xpath, $txt): array {
    $x = $xpath($html);
    $saida = [];
    foreach ($x->query("//section[@aria-label='Resumo executivo']/*[contains(concat(' ', @class, ' '), ' pa-kpi ')]") as $k) {
        $rotulo = $txt($x->query(".//p[contains(@class,'pa-kpi-rotulo')]", $k)->item(0));
        $variacao = $x->query(".//p[contains(@class,'pa-kpi-variacao')]", $k)->item(0);
        $saida[$rotulo] = [
            'valor' => $txt($x->query(".//p[contains(@class,'pa-kpi-valor')]", $k)->item(0)),
            'apoio' => $txt($x->query(".//p[contains(@class,'pa-kpi-apoio') and not(@data-pa-kpi-base)]", $k)->item(0)),
            'base' => $txt($x->query(".//p[@data-pa-kpi-base]", $k)->item(0)),
            'variacao' => $txt($variacao),
            'classe' => $variacao === null ? '' : trim(str_replace('pa-kpi-variacao', '', $variacao->getAttribute('class'))),
            'data_kpi' => $k->getAttribute('data-pa-kpi'),
            'aba' => $k->getAttribute('data-pa-ir-aba'),
        ];
    }
    return $saida;
};
$todasAbas = ['visao-geral' => 'Visão geral', 'turnover' => 'Turnover e desligamentos', 'recrutamento' => 'Recrutamento', 'desenvolvimento' => 'Desenvolvimento', 'integracao' => 'Integração', 'colaboradores' => 'Colaboradores'];
$renderizar = static function (array $painel) use ($todasAbas): string {
    return (new View())->renderPartial('admin/partials/dashboard/resultado', [
        'painel' => $painel, 'erro' => null, 'listagem' => null,
        'opcoesFiltro' => ['empresas' => [], 'setores' => [], 'gestores' => []],
        'filtrosSelecionados' => ['empresa' => '', 'setor' => '', 'gestor' => ''],
        'filtrosInterativos' => ['sexo' => '', 'motivo_categoria' => '', 'contexto_lista' => 'ativos', 'mes_evento' => ''],
        'comparativos' => ['ano_anterior' => 'Mesmo período do ano anterior', 'anterior' => 'Período imediatamente anterior'],
        'comparativoSelecionado' => 'ano_anterior', 'periodoSelecionado' => 'personalizado',
        'periodoParams' => ['mes' => '', 'ano' => '', 'data_inicio' => '', 'data_fim' => ''], 'porPagina' => 20,
        'abas' => $todasAbas, 'abaSelecionada' => 'visao-geral',
    ]);
};
$requisitar = static function (int $userId, string $role, array $get): array {
    $cmd = [PHP_BINARY, __DIR__ . '/fixture_requisicao_http.php', (string)$userId, $role, '0', 'AdminController', 'dadosDashboard', json_encode($get), '[]'];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $saida = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    $status = 0;
    if (preg_match('/@@STATUS=(\d+)@@\s*$/', $saida, $m)) {
        $status = (int)$m[1];
        $saida = substr($saida, 0, -strlen($m[0]));
    }
    $json = json_decode($saida, true);
    return [$status, is_array($json) ? (string)($json['html'] ?? '') : ''];
};
$intervalo = static fn(DateTimeInterface $i, DateTimeInterface $f): string => $i->format('d/m/Y') . ' a ' . $f->format('d/m/Y');
$nomeMes = static fn(DateTimeInterface $d): string => ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'][(int)$d->format('n') - 1] . ' de ' . $d->format('Y');

$suffix = substr((string)time(), -5) . (string)random_int(10, 99);
$criados = ['metadados' => [], 'usuarios' => []];
$empFixture = 'ZZTPE' . $suffix;
$setFixture = 'ZZTPS' . $suffix;
$setOutroFixture = 'ZZTPO' . $suffix;

$mkMetadados = static function (string $codigoPessoa, DateTimeImmutable $admissao, ?DateTimeImmutable $demissao, string $codigoSetor, ?string $motivo = null) use ($pdo, &$criados, $suffix, $empFixture): void {
    $identificador = 'ZZTPE_' . $suffix . '_' . $codigoPessoa;
    $pdo->prepare(
        'INSERT INTO colaboradores_metadados (
            identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa,
            nome, admissao, demissao, codigo_setor, ativo, motivo_rescisao_codigo, origem_metadados
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $identificador, $empFixture, 'ZZU' . $suffix, 'ZZC' . $codigoPessoa, $codigoPessoa, 'ZZTPE Fixture ' . $codigoPessoa,
        $admissao->format('Y-m-d'), $demissao?->format('Y-m-d'), $codigoSetor, $demissao === null ? 1 : 0, $motivo, 'zztpe-teste',
    ]);
    $criados['metadados'][] = $identificador;
};

try {
    $hoje = DateHelper::hojeOperacional();
    // Dois meses-calendário completos e passados: mesA (mais antigo) e mesB (mais recente).
    $mesAInicio = $hoje->modify('first day of this month')->modify('-2 months');
    $mesAFim = $mesAInicio->modify('last day of this month');
    $mesBInicio = $mesAInicio->modify('+1 month');
    $mesBFim = $mesBInicio->modify('last day of this month');
    $antigo = $hoje->modify('-800 days');

    // Setor principal: mesA = 4 colaboradores / 2 desligamentos (50,0%); mesB = 5 / 1 (20,0%);
    // intervalo mesA+mesB = 7 colaboradores distintos / 3 desligamentos = 42,9% (≠ média 35,0% ≠ soma 70,0%).
    $mkMetadados('P1' . $suffix, $antigo, null, $setFixture);
    $mkMetadados('P2' . $suffix, $antigo, null, $setFixture);
    $mkMetadados('P3' . $suffix, $antigo, $mesAInicio->modify('+5 days'), $setFixture, '003');
    $mkMetadados('P4' . $suffix, $antigo, $mesAInicio->modify('+10 days'), $setFixture, '003');
    $mkMetadados('P5' . $suffix, $mesBInicio->modify('+1 day'), null, $setFixture);
    $mkMetadados('P6' . $suffix, $mesBInicio->modify('+2 days'), null, $setFixture);
    $mkMetadados('P7' . $suffix, $mesBInicio->modify('+1 day'), $mesBInicio->modify('+15 days'), $setFixture, '001');
    // Outro setor, mesma empresa: 1 colaborador / 1 desligamento no mesB.
    $mkMetadados('P8' . $suffix, $mesBInicio->modify('+1 day'), $mesBInicio->modify('+10 days'), $setOutroFixture, '003');

    $service = new PeopleAnalyticsService();
    $semBaseInicio = new DateTimeImmutable('2016-01-01');
    $semBaseFim = new DateTimeImmutable('2016-12-31');

    // ---- 1. Caso conhecido: setor, intervalo mesA..mesB -------------------------------------------------------------
    $p = $service->montarPainel(['codigo_setor' => $setFixture], $mesAInicio, $mesBFim, $semBaseInicio, $semBaseFim);
    $k = $lerKpis($renderizar($p));
    $tp = $k['Turnover do Período'] ?? null;
    $check($tp !== null && $tp['data_kpi'] === 'turnover-periodo' && $tp['aba'] === 'turnover', '1. KPI "Turnover do Período" existe, identificado e ligado à aba Turnover');
    $check($p['desligamentos']['periodo'] === 3 && $p['turnover']['ativos_periodo'] === 7, '1. numerador = 3 desligamentos (P3, P4, P7) e denominador = 7 colaboradores no intervalo (P1–P7)');
    $check(($tp['valor'] ?? '') === '42,9%', '1. resultado = 3 ÷ 7 × 100 = 42,9% (obtido: ' . ($tp['valor'] ?? '-') . ')');
    $check(($tp['valor'] ?? '') !== '35,0%' && ($tp['valor'] ?? '') !== '70,0%', '1. nunca a média (35,0%) nem a soma (70,0%) dos turnovers mensais (50,0% e 20,0%)');
    $check(($tp['base'] ?? '') === '3 desligamento(s) ÷ 7 colaboradores no período', '1. o card mostra os totais de desligamentos e colaboradores');
    $check(($tp['apoio'] ?? '') === 'intervalo completo · ' . $intervalo($mesAInicio, $mesBFim), '1. o card mostra as datas inicial e final do cálculo');
    $check(($k['Turnover mensal']['valor'] ?? '') === '20,0%' && ($k['Turnover mensal']['apoio'] ?? '') === 'Competência: ' . $nomeMes($mesBInicio), '1. Turnover mensal inalterado: competência mais recente (mesB = 20,0%), com o mês por extenso (sem "parcial": o mês está completo)');
    $check(str_contains($k['Turnover mensal']['variacao'] ?? '', ' vs. ' . $nomeMes($mesAInicio) . ' (50,0%)'), '1. Turnover mensal: comparativo explícito contra o mês anterior da série (mesA = 50,0%)');
    $check(($tp['variacao'] ?? '') === 'comparativo sem base (' . $intervalo($semBaseInicio, $semBaseFim) . ')' && ($tp['classe'] ?? 'x') === '', '1. comparativo sem colaboradores: "comparativo sem base", sem variação inventada nem cor semântica');

    // ---- 2. Filtros Empresa / Empresa+Setor ---------------------------------------------------------------------
    $pe = $service->montarPainel(['codigo_empresa' => $empFixture], $mesAInicio, $mesBFim, $semBaseInicio, $semBaseFim);
    $ke = $lerKpis($renderizar($pe));
    $check(($ke['Turnover do Período']['valor'] ?? '') === '50,0%' && ($ke['Turnover do Período']['base'] ?? '') === '4 desligamento(s) ÷ 8 colaboradores no período', '2. Empresa: 4 ÷ 8 = 50,0% (P8, de outro setor, entra nos dois lados)');
    $pes = $service->montarPainel(['codigo_empresa' => $empFixture, 'codigo_setor' => $setOutroFixture], $mesAInicio, $mesBFim, $semBaseInicio, $semBaseFim);
    $kes = $lerKpis($renderizar($pes));
    $check(($kes['Turnover do Período']['valor'] ?? '') === '100,0%' && ($kes['Turnover do Período']['base'] ?? '') === '1 desligamento(s) ÷ 1 colaboradores no período', '2. Empresa + Setor: 1 ÷ 1 = 100,0% (numerador e denominador com o mesmo filtro)');

    // ---- 3. Comparativo com a mesma metodologia ---------------------------------------------------------------------
    $pc = $service->montarPainel(['codigo_setor' => $setFixture], $mesBInicio, $mesBFim, $mesAInicio, $mesAFim);
    $kc = $lerKpis($renderizar($pc));
    $check(($kc['Turnover do Período']['valor'] ?? '') === '20,0%', '3. intervalo mesB: 1 ÷ 5 = 20,0%');
    $check(($kc['Turnover do Período']['variacao'] ?? '') === '↓ -30,0 p.p. vs. ' . $intervalo($mesAInicio, $mesAFim) . ' (50,0%)' && ($kc['Turnover do Período']['classe'] ?? '') === 'pa-variacao--favoravel', '3. comparativo mesA (2 ÷ 4 = 50,0%): −30,0 p.p., com as datas do comparativo e cor favorável');
    $pc2 = $service->montarPainel(['codigo_setor' => $setFixture], $mesAInicio, $mesAFim, $mesBInicio, $mesBFim);
    $check(($lerKpis($renderizar($pc2))['Turnover do Período']['classe'] ?? '') === 'pa-variacao--atencao', '3. alta de turnover vs. comparativo: cor de atenção (mesma semântica do Turnover mensal)');

    // ---- 4. Sem desligamentos / denominador zero ----------------------------------------------------------------
    $mesAtualInicio = $hoje->modify('first day of this month');
    $p0 = $service->montarPainel(['codigo_setor' => $setFixture], $mesAtualInicio, $hoje, $mesAInicio, $mesAFim);
    $k0 = $lerKpis($renderizar($p0));
    $check(($k0['Turnover do Período']['valor'] ?? '') === '0,0%' && ($k0['Turnover do Período']['base'] ?? '') === '0 desligamento(s) ÷ 4 colaboradores no período', '4. período sem desligamentos (mês atual: P1, P2, P5, P6): 0,0% com base explícita');
    $pz = $service->montarPainel(['codigo_setor' => $setFixture], $semBaseInicio, $semBaseFim, $mesAInicio, $mesAFim);
    $kz = $lerKpis($renderizar($pz));
    $check(($kz['Turnover do Período']['valor'] ?? '') === 'Sem base' && ($kz['Turnover do Período']['base'] ?? '') === '0 desligamento(s) ÷ 0 colaboradores no período', '4. denominador zero: "Sem base" (nunca 0,0% artificial, sem divisão por zero)');
    $check(($kz['Turnover do Período']['variacao'] ?? '') === 'sem colaboradores no período' && ($kz['Turnover do Período']['classe'] ?? 'x') === '', '4. denominador zero: nenhuma variação nem cor semântica');

    // ---- 5. Modalidades de período pelo endpoint real (Admin, RH, Viewer) -------------------------------------
    $senha = password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT);
    $usuarios = [];
    foreach (['admin', 'rh', 'viewer'] as $i => $role) {
        $id = User::create('ZZTPE ' . $role, "zztpe.{$suffix}.{$i}@teste.local", $senha, $role);
        User::setActiveStatus($id, true);
        $criados['usuarios'][] = $id;
        $usuarios[$role] = $id;
    }
    // Viewer acessa o People Analytics só com a permissão individual concedida pelo Admin (como em produção).
    $permDashboard = (int)$pdo->query("SELECT id FROM permissoes WHERE codigo = 'dashboard.visualizar'")->fetchColumn();
    $pdo->prepare('INSERT INTO usuario_permissoes (usuario_id, permissao_id) VALUES (?, ?)')->execute([$usuarios['viewer'], $permDashboard]);
    $anoAnterior = (int)$hoje->format('Y') - 1;
    $modalidades = [
        '6m' => [['periodo' => '6m'], $hoje->modify('first day of this month')->modify('-5 months'), $hoje],
        '12m' => [['periodo' => '12m'], $hoje->modify('first day of this month')->modify('-11 months'), $hoje],
        'mês específico (mesB)' => [['periodo' => 'mes', 'mes' => $mesBInicio->format('n'), 'ano' => $mesBInicio->format('Y')], $mesBInicio, $mesBFim],
        'ano anterior' => [['periodo' => 'ano_anterior'], new DateTimeImmutable("{$anoAnterior}-01-01"), new DateTimeImmutable("{$anoAnterior}-12-31")],
        'personalizado (mesA..mesB)' => [['periodo' => 'personalizado', 'data_inicio' => $mesAInicio->format('Y-m-d'), 'data_fim' => $mesBFim->format('Y-m-d')], $mesAInicio, $mesBFim],
    ];
    foreach ($modalidades as $nome => [$get, $ini, $fim]) {
        [$status, $html] = $requisitar($usuarios['admin'], 'admin', $get + ['setor' => $setFixture, 'comparativo' => 'anterior']);
        [$ci, $cf] = RhIndicadoresService::periodoImediatamenteAnterior($ini, $fim);
        $esperado = $service->montarPainel(['codigo_setor' => $setFixture], $ini, $fim, $ci, $cf);
        $kk = $lerKpis($html)['Turnover do Período'] ?? null;
        $base = (int)$esperado['turnover']['ativos_periodo'];
        $valorEsperado = $base > 0 ? number_format((float)$esperado['turnover']['geral_percentual'], 1, ',', '.') . '%' : 'Sem base';
        $check(
            $status === 200 && $kk !== null
            && $kk['apoio'] === 'intervalo completo · ' . $intervalo($ini, $fim)
            && $kk['valor'] === $valorEsperado
            && $kk['base'] === $esperado['desligamentos']['periodo'] . ' desligamento(s) ÷ ' . $base . ' colaboradores no período',
            "5. {$nome}: datas {$intervalo($ini, $fim)}, {$kk['valor']} = {$esperado['desligamentos']['periodo']} ÷ {$base} (mesmo painel do service)"
        );
    }
    // Casos conhecidos dentro das modalidades: 6m e 12m cobrem P1–P7 inteiros (7 / 3); mês específico mesB = 1 ÷ 5.
    [, $h6] = $requisitar($usuarios['admin'], 'admin', ['periodo' => '6m', 'setor' => $setFixture]);
    [, $h12] = $requisitar($usuarios['admin'], 'admin', ['periodo' => '12m', 'setor' => $setFixture]);
    [, $hMes] = $requisitar($usuarios['admin'], 'admin', ['periodo' => 'mes', 'mes' => $mesBInicio->format('n'), 'ano' => $mesBInicio->format('Y'), 'setor' => $setFixture]);
    $k6 = $lerKpis($h6);
    $k12 = $lerKpis($h12);
    $kMes = $lerKpis($hMes);
    $check(($k6['Turnover do Período']['valor'] ?? '') === '42,9%' && ($k12['Turnover do Período']['valor'] ?? '') === '42,9%', '5. 6 e 12 meses: 3 ÷ 7 = 42,9% (o mês atual não tem desligamentos nem colaboradores novos)');
    $check(($kMes['Turnover do Período']['valor'] ?? '') === '20,0%' && ($kMes['Turnover mensal']['valor'] ?? '') === '20,0%', '5. mês específico: Turnover do Período = Turnover mensal (o intervalo é a própria competência)');
    $check(($kMes['Turnover mensal']['apoio'] ?? '') === 'Competência: ' . $nomeMes($mesBInicio) && str_contains($kMes['Turnover mensal']['variacao'] ?? '', ' vs. período comparativo '), '5. mês específico: competência completa e comparativo identificado como o PERÍODO comparativo escolhido (não um mês)');
    // Referências temporais PARCIAIS (datas dinâmicas): intervalo que termina no meio do mês e mês em andamento até a data operacional.
    $meioIni = $mesBInicio->modify('+4 days');
    $meioFim = $mesBFim->modify('-3 days');
    $kMeio = $lerKpis($renderizar($service->montarPainel(['codigo_setor' => $setFixture], $meioIni, $meioFim, $mesAInicio, $mesAFim)));
    $check(($kMeio['Turnover mensal']['apoio'] ?? '') === 'Competência: ' . $nomeMes($mesBInicio) . ' — parcial de ' . $meioIni->format('d/m') . ' a ' . $meioFim->format('d/m') && ($kMeio['Turnover do Período']['apoio'] ?? '') === 'intervalo completo · ' . $intervalo($meioIni, $meioFim), '5. intervalo parcial no meio do mês: "parcial de dd/mm a dd/mm" no Turnover mensal e o intervalo completo no Turnover do Período');
    $kAndamento = $lerKpis($renderizar($service->montarPainel(['codigo_setor' => $setFixture], $mesAtualInicio, $hoje, $mesAInicio, $mesAFim)));
    $esperadoAndamento = 'Competência: ' . $nomeMes($hoje) . ($hoje->format('Y-m-d') === $hoje->modify('last day of this month')->format('Y-m-d') ? '' : ' — parcial até ' . $hoje->format('d/m'));
    $check(($kAndamento['Turnover mensal']['apoio'] ?? '') === $esperadoAndamento, '5. mês em andamento: competência termina na data operacional ("' . $esperadoAndamento . '")');
    $kMulti = $lerKpis($renderizar($service->montarPainel(['codigo_setor' => $setFixture], $mesAInicio, $hoje, $mesAInicio->modify('-3 months'), $mesAInicio->modify('-1 day'))));
    $check(($kMulti['Turnover mensal']['apoio'] ?? '') === $esperadoAndamento && str_contains($kMulti['Turnover mensal']['variacao'] ?? '', ' vs. ' . $nomeMes($hoje->modify('first day of this month')->modify('-1 month')) . ' ('), '5. vários meses até hoje: competência = mês corrente parcial e comparativo explícito contra o mês anterior');
    [$sz, $hz] = $requisitar($usuarios['admin'], 'admin', ['periodo' => 'personalizado', 'data_inicio' => '2016-01-01', 'data_fim' => '2016-12-31', 'setor' => $setFixture]);
    $check($sz === 200 && ($lerKpis($hz)['Turnover do Período']['valor'] ?? '') === 'Sem base', '5. personalizado sem colaboradores (2016): "Sem base" pelo endpoint');

    foreach (['rh', 'viewer'] as $role) {
        [$st, $hr] = $requisitar($usuarios[$role], $role, ['periodo' => '6m', 'setor' => $setFixture]);
        $check($st === 200 && ($lerKpis($hr)['Turnover do Período']['valor'] ?? '') === '42,9%', "5. {$role}: vê o Turnover do Período com o mesmo valor (42,9%)");
        if ($role === 'viewer') {
            $check(!str_contains($hr, 'data-pa-aba-link="colaboradores"'), '5. viewer: continua sem a aba Colaboradores (política de permissões intocada)');
        }
    }
} finally {
    if ($criados['metadados'] !== []) {
        $ph = implode(',', array_fill(0, count($criados['metadados']), '?'));
        $pdo->prepare("DELETE FROM colaboradores_metadados WHERE identificador IN ($ph)")->execute($criados['metadados']);
    }
    if ($criados['usuarios'] !== []) {
        $ph = implode(',', array_fill(0, count($criados['usuarios']), '?'));
        $pdo->prepare("DELETE FROM usuario_permissoes WHERE usuario_id IN ($ph)")->execute($criados['usuarios']);
        $pdo->prepare("DELETE FROM usuarios WHERE id IN ($ph)")->execute($criados['usuarios']);
    }
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nPEOPLE_ANALYTICS_TURNOVER_PERIODO_OK\n";

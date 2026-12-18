<?php

/**
 * REGRESSÃO P0 (2026-12-17) — denominador do turnover consolidado × transferências contínuas (nível de função, sem banco).
 *
 * `legado` reproduz o cálculo ANTERIOR à correção (vigência analítica + remoção da origem de todo par): serve de CONTROLE NEGATIVO e documenta o
 * defeito (uma trajetória some das competências anteriores à transferência). `corrigido` usa a regra real em produção:
 * MetadadosMovimentacaoService::contratosParaConsolidado(). Os asserts de `corrigido` são a especificação; os de `legado` provam que o teste enxerga o
 * defeito. Dados 100% sintéticos (CPF fictício, sem banco).
 */

require __DIR__ . '/../../app/core/bootstrap.php';

$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};

$d = static fn(string $s): DateTimeImmutable => new DateTimeImmutable($s);
$seq = 0;
/** @param array<string,mixed> $o */
$ct = static function (array $o) use (&$seq): array {
    $seq++;
    return $o + ['identificador' => 'ZZ-' . $seq, 'cpf' => null, 'codigo_empresa' => '0001', 'admissao' => '2020-01-01', 'demissao' => null,
        'ausente_na_origem' => 0, 'data_ultima_transferencia' => null, 'motivo_rescisao_codigo' => null, 'codigo_setor' => 'S1'];
};
/** Mesma montagem de PeopleAnalyticsService::montarPainel(): atual × proposto. @return array<string,mixed> */
$medir = static function (array $contratos, string $ini, string $fim, ?array $globais = null) use ($d): array {
    $I = $d($ini);
    $F = $d($fim);
    // Classificação GLOBAL (como em produção): independe de filtro/escopo/paginação; `$contratos` é só o escopo visível.
    $cls = MetadadosMovimentacaoService::classificarMovimentacoes($globais ?? $contratos);
    $cont = $cls['continuas'];
    $vig = MetadadosMovimentacaoService::aplicarVigenciaAnalitica($contratos, $cont);
    $legado = MetadadosMovimentacaoService::filtrarPorIdentificadoresExcluidos($vig, MetadadosMovimentacaoService::origemContinuaParaExcluir($vig, $cont));
    $corrigido = MetadadosMovimentacaoService::contratosParaConsolidado($contratos, $cont);
    $hc = MetadadosMovimentacaoService::contratosParaHeadcount($vig, $cont);
    $desl = RhIndicadoresService::desligamentosNoPeriodo($contratos, $I, $F, $cls['excluir_demissao_ids']);
    $porEmpresa = [];
    foreach ($vig as $c) {
        if (RhIndicadoresService::contratoSobrepoePeriodo($c, $I, $F)) {
            $porEmpresa[$c['codigo_empresa']] = ($porEmpresa[$c['codigo_empresa']] ?? 0) + 1;
        }
    }
    return [
        'atual' => count(RhIndicadoresService::ativosNoPeriodo($legado, $I, $F)),
        'proposto' => count(RhIndicadoresService::ativosNoPeriodo($corrigido, $I, $F)),
        'soma_empresas' => array_sum($porEmpresa),
        'por_empresa' => $porEmpresa,
        'headcount_fim' => RhIndicadoresService::headcountEm($hc, $F),
        'desligamentos' => count($desl),
        'admissoes' => count(RhIndicadoresService::admissoesReaisNoPeriodo($contratos, $I, $F, $cls['excluir_admissao_ids'], $cls['origem_continua_ids'])),
        'continuas' => count($cont),
    ];
};
/** Par contínuo O→D (origem órfã sem demissão; destino com a admissão original preservada). @return array{0:array,1:array} */
$par = static function (string $cpf, string $transf, string $adm = '2020-01-01', ?string $demDestino = null, array $extra = []) use ($ct): array {
    $o = $ct($extra + ['cpf' => $cpf, 'codigo_empresa' => '0005', 'admissao' => $adm, 'ausente_na_origem' => 1]);
    $dst = $ct($extra + ['cpf' => $cpf, 'codigo_empresa' => '0002', 'admissao' => $adm, 'demissao' => $demDestino, 'data_ultima_transferencia' => $transf]);
    return [$o, $dst];
};

echo "== 1. Período ANTERIOR à transferência (T = 01/09) — mês de agosto ==\n";
$m = $medir($par('11111111111', '2026-09-01'), '2026-08-01', '2026-08-31');
$check($m['continuas'] === 1, 'Par classificado como transferência contínua');
$check($m['atual'] === 0, 'ATUAL (defeito): a trajetória DESAPARECE do consolidado (origem removida + destino só vale a partir de T) → 0');
$check($m['proposto'] === 1 && $m['soma_empresas'] === 1, 'PROPOSTO: 1 trajetória (= soma das empresas, pois não há sobreposição)');
$check($m['headcount_fim'] === 1 && $m['por_empresa'] === ['0005' => 1], 'Headcount de fechamento e análise por empresa corretos hoje (origem vigente até T−1)');

echo "\n== 2. Período POSTERIOR à transferência (outubro) ==\n";
$m = $medir($par('11111111111', '2026-09-01'), '2026-10-01', '2026-10-31');
$check($m['atual'] === 1 && $m['proposto'] === 1, 'Sem divergência: 1 e 1');
$check($m['por_empresa'] === ['0002' => 1], 'Pertence só ao destino');

echo "\n== 3. Transferência no PRIMEIRO dia do mês (T = 01/09), mês de setembro ==\n";
$m = $medir($par('11111111111', '2026-09-01'), '2026-09-01', '2026-09-30');
$check($m['atual'] === 1 && $m['proposto'] === 1 && $m['por_empresa'] === ['0002' => 1], 'Origem vale até 31/08: só o destino aparece em setembro');

echo "\n== 4. Transferência no ÚLTIMO dia do mês (T = 30/09), mês de setembro ==\n";
$m = $medir($par('11111111111', '2026-09-30'), '2026-09-01', '2026-09-30');
$check($m['atual'] === 1 && $m['proposto'] === 1, 'Consolidado conta a trajetória UMA vez (1 e 1)');
$check($m['por_empresa'] === ['0005' => 1, '0002' => 1] && $m['soma_empresas'] === 2, 'Por empresa: a trajetória participa das DUAS (origem até 29/09, destino em 30/09) — comportamento correto');

echo "\n== 5. Transferência no MEIO do mês (T = 15/09) ==\n";
$m = $medir($par('11111111111', '2026-09-15'), '2026-09-01', '2026-09-30');
$check($m['atual'] === 1 && $m['proposto'] === 1 && $m['soma_empresas'] === 2, 'Mês inteiro: 1 consolidado, 2 por empresa');
$m = $medir($par('11111111111', '2026-09-15'), '2026-09-01', '2026-09-14');
$check($m['atual'] === 0 && $m['proposto'] === 1, 'Período 01–14/09 (antes de T): ATUAL 0 (defeito) × PROPOSTO 1');

echo "\n== 6. Período abrangendo origem e destino (trimestre) ==\n";
$m = $medir($par('11111111111', '2026-09-15'), '2026-07-01', '2026-09-30');
$check($m['atual'] === 1 && $m['proposto'] === 1 && $m['soma_empresas'] === 2, 'Trimestre que cruza T: consolidado 1, soma empresarial 2 (não se soma as empresas para obter o consolidado)');

echo "\n== 7. Contrato RENUMERADO (identificadores diferentes entre origem e destino) ==\n";
[$o, $dst] = $par('11111111111', '2026-09-01');
$o['identificador'] = '0005-0005-274';
$dst['identificador'] = '0002-0011-274';
$m = $medir([$o, $dst], '2026-08-01', '2026-08-31');
$check($m['continuas'] === 1 && $m['atual'] === 0 && $m['proposto'] === 1, 'Renumeração não altera a classificação (por CPF/empresa): ATUAL 0 × PROPOSTO 1 em agosto');

echo "\n== 8. Destino posteriormente DESLIGADO (29/10) ==\n";
$cs = $par('11111111111', '2026-09-01', '2020-01-01', '2026-10-29');
$ago = $medir($cs, '2026-08-01', '2026-08-31');
$out = $medir($cs, '2026-10-01', '2026-10-31');
$check($ago['atual'] === 0 && $ago['proposto'] === 1, 'Agosto: ATUAL 0 × PROPOSTO 1');
$check($out['desligamentos'] === 1 && $out['atual'] === 1 && $out['proposto'] === 1, 'Outubro: 1 desligamento real sobre 1 trajetória (turnover do mês 100% nesta amostra de 1)');
$check($ago['desligamentos'] === 0, 'Agosto: a transferência não gera desligamento do grupo');

echo "\n== 9. Contratos SIMULTÂNEOS legítimos (mesmo CPF, duas empresas, ambos vigentes, nenhum órfão) ==\n";
$a = $ct(['cpf' => '22222222222', 'codigo_empresa' => '0001']);
$b = $ct(['cpf' => '22222222222', 'codigo_empresa' => '0003']);
$m = $medir([$a, $b], '2026-08-01', '2026-08-31');
$check($m['continuas'] === 0 && $m['atual'] === 2 && $m['proposto'] === 2, 'Sem par contínuo: 2 contratos preservados (nunca deduplica por CPF)');

echo "\n== 10. Rescisão com RECONTRATAÇÃO (Cenário B, empresas diferentes, gap curto) ==\n";
$o = $ct(['cpf' => '33333333333', 'codigo_empresa' => '0001', 'admissao' => '2020-01-01', 'demissao' => '2026-03-10', 'motivo_rescisao_codigo' => '003']);
$n = $ct(['cpf' => '33333333333', 'codigo_empresa' => '0002', 'admissao' => '2026-03-12']);
$m = $medir([$o, $n], '2026-03-01', '2026-03-31');
$check($m['continuas'] === 0 && $m['desligamentos'] === 0 && $m['admissoes'] === 0, 'Cenário B: nem desligamento nem admissão reais (movimentação interna)');
$check($m['atual'] === 2 && $m['proposto'] === 2, 'Cenário B não é alterado pela proposta (a população já inclui os dois contratos sobrepostos no mês: limitação documentada, fora desta etapa)');

echo "\n== 11. Transferência em CADEIA A→B→C ==\n";
$cpf = '44444444444';
$a = $ct(['cpf' => $cpf, 'codigo_empresa' => '0005', 'ausente_na_origem' => 1]);
$b = $ct(['cpf' => $cpf, 'codigo_empresa' => '0002', 'ausente_na_origem' => 1, 'data_ultima_transferencia' => '2026-06-01']);
$c = $ct(['cpf' => $cpf, 'codigo_empresa' => '0003', 'data_ultima_transferencia' => '2026-09-01']);
$m = $medir([$a, $b, $c], '2026-08-01', '2026-08-31');
echo "     (cadeia: pares contínuos reconhecidos = {$m['continuas']}, atual={$m['atual']}, proposto={$m['proposto']})\n";
$check($m['continuas'] === 0, 'LIMITAÇÃO: com dois órfãos no mesmo CPF a classificação atual NÃO reconhece a cadeia (exige exatamente 1 órfão) — a trajetória fica sem tratamento de par; reportado para a etapa de correção');
$check($m['atual'] === 3 && $m['proposto'] === 3, 'Sem classificação, os 3 contratos entram integralmente (caso a tratar na correção definitiva)');

echo "\n== 12. AUSENTE sem transferência comprovada ==\n";
$aus = $ct(['cpf' => '55555555555', 'ausente_na_origem' => 1]);
$m = $medir([$aus], '2026-08-01', '2026-08-31');
$check($m['continuas'] === 0 && $m['atual'] === 1 && $m['proposto'] === 1, 'Ausente isolado continua contando no histórico; nenhuma transferência é inferida');
$aus2 = $ct(['cpf' => '55555555555', 'codigo_empresa' => '0002', 'ausente_na_origem' => 1, 'ausente_desde' => '2026-09-01']);
$m = $medir([$aus, $aus2], '2026-08-01', '2026-08-31');
$check($m['continuas'] === 0, 'ausente_desde NUNCA vira data de transferência (sem destino ativo não há par)');

echo "\n== 14. COMPARATIVO do ano anterior (mesmo intervalo de 2025, T = 01/09/2026) ==\n";
$cs = $par('11111111111', '2026-09-01');
[$ci, $cf] = RhIndicadoresService::periodoMesmoIntervaloAnoAnterior($d('2026-08-01'), $d('2026-08-31'));
$m = $medir($cs, $ci->format('Y-m-d'), $cf->format('Y-m-d'));
$check($ci->format('Y-m-d') === '2025-08-01' && $m['atual'] === 0 && $m['proposto'] === 1, 'Comparativo 2025: ATUAL 0 × PROPOSTO 1 — o ano anterior inteiro (todos os meses antes de T) perde as trajetórias transferidas');

echo "\n== 17. Caso equivalente ao de Rafael (origem 0005-0005-274 → destino 0002-0011-274, T=01/09, demissão 29/10) ==\n";
$o = $ct(['identificador' => '0005-0005-274', 'cpf' => '66666666666', 'codigo_empresa' => '0005', 'admissao' => '2026-04-22', 'ausente_na_origem' => 1]);
$dst = $ct(['identificador' => '0002-0011-274', 'cpf' => '66666666666', 'codigo_empresa' => '0002', 'admissao' => '2026-04-22', 'demissao' => '2026-10-29', 'data_ultima_transferencia' => '2026-09-01']);
$ago = $medir([$o, $dst], '2026-08-01', '2026-08-31');
$out = $medir([$o, $dst], '2026-10-01', '2026-10-31');
$check($ago['atual'] === 0 && $ago['proposto'] === 1 && $ago['por_empresa'] === ['0005' => 1], 'Agosto: ATUAL 0 × PROPOSTO 1; na análise por empresa pertence à origem (correto)');
$check($out['desligamentos'] === 1 && $out['por_empresa'] === ['0002' => 1], 'Outubro: desligamento real (Rafael) contado no destino');

echo "\n== 15. FILTRO que separa as pontas (só o destino no escopo) — o passado NÃO é atribuído retroativamente ==\n";
$cs = $par('11111111111', '2026-09-01');
$contCls = MetadadosMovimentacaoService::classificarMovimentacoes($cs)['continuas'];   // classificação GLOBAL (como em produção)
$escopo = [$cs[1]];                                                                      // filtro de empresa/setor deixa só o destino
$completas = MetadadosMovimentacaoService::origemContinuaParaExcluir($escopo, $contCls);
$propEscopo = MetadadosMovimentacaoService::filtrarPorIdentificadoresExcluidos(MetadadosMovimentacaoService::aplicarVigenciaAnalitica($escopo, $contCls), $completas);
$check($completas === [] && count(RhIndicadoresService::ativosNoPeriodo($propEscopo, $d('2026-08-01'), $d('2026-08-31'))) === 0, 'Só o destino no escopo: agosto = 0 (vigência analítica preservada; nada é atribuído retroativamente ao destino/setor do filtro)');
$soDestinoPar = $medir($cs, '2026-08-01', '2026-08-31');
$check($soDestinoPar['por_empresa'] === ['0005' => 1], 'Por empresa continua atribuindo agosto à origem (0005), nunca ao destino');

echo "\n== 18. Cenário sintético equivalente a produção: 130 contratos sem transferência + 66 pares contínuos (T = 01/09), 9 desligamentos em agosto ==\n";
$base = [];
for ($i = 0; $i < 130; $i++) {
    $base[] = $ct(['cpf' => sprintf('9%010d', $i), 'codigo_empresa' => '0001', 'demissao' => $i < 9 ? '2026-08-' . sprintf('%02d', 5 + $i) : null]);
}
$tudo = $base;
for ($i = 0; $i < 66; $i++) {
    [$o, $dst] = $par(sprintf('8%010d', $i), '2026-09-01');
    $tudo[] = $o;
    $tudo[] = $dst;
}
$m = $medir($tudo, '2026-08-01', '2026-08-31');
$tAtual = RhIndicadoresService::taxaTurnoverPeriodo($m['desligamentos'], $m['atual']);
$tProp = RhIndicadoresService::taxaTurnoverPeriodo($m['desligamentos'], $m['proposto']);
echo "     atual={$m['atual']} proposto={$m['proposto']} soma_empresas={$m['soma_empresas']} desligamentos={$m['desligamentos']} turnover atual={$tAtual}% proposto={$tProp}%\n";
$check($m['atual'] === 130 && $m['proposto'] === 196 && $m['soma_empresas'] === 196, 'Reprodução do incidente: 130 (atual) × 196 (proposto = soma empresarial)');
$check($tAtual === 6.9 && $tProp === 4.6, 'Turnover de agosto: 6,9% (atual) × 4,6% (proposto) — a diferença vem só do denominador');
$m2 = $medir($tudo, '2026-09-01', '2026-09-30');
$check($m2['proposto'] === $m2['atual'], 'Setembro: as duas estratégias coincidem (T = 01/09: origens deixam de valer em 31/08)');
$check($m['admissoes'] === 0 && $m['continuas'] === 66, 'Eventos de admissão/desligamento não são afetados pela estratégia (66 transferências não geram evento)');

echo "\n== 9/28/31. Transferência e desligamento na MESMA competência; demissão no ÚLTIMO dia do mês; período anual ==\n";
[$o, $dst] = $par('77777777777', '2026-09-10', '2020-01-01', '2026-09-30');
$m = $medir([$o, $dst], '2026-09-01', '2026-09-30');
$check($m['atual'] === 1 && $m['proposto'] === 1 && $m['desligamentos'] === 1 && $m['soma_empresas'] === 2, 'Transferência (10/09) + desligamento do destino (30/09, último dia) no mesmo mês: 1 trajetória, 1 desligamento real');
$check($m['headcount_fim'] === 1, 'Demissão no último dia: o destino ainda conta no headcount de 30/09 (regra cadastral do último dia de vigência preservada)');
$m = $medir([$o, $dst], '2026-10-01', '2026-10-31');
$check($m['headcount_fim'] === 0 && $m['proposto'] === 0, 'Em outubro a trajetória já saiu do headcount e do denominador');
$m = $medir([$o, $dst], '2026-01-01', '2026-12-31');
$check($m['proposto'] === 1 && $m['desligamentos'] === 1, 'Período anual que abrange a transferência: 1 trajetória (nunca 2), 1 desligamento');

echo "\n== 12. Rescisão + recontratação ACIMA de 10 dias NÃO é transferência (Cenário B não se aplica) ==\n";
$o = $ct(['cpf' => '33333333333', 'codigo_empresa' => '0001', 'admissao' => '2020-01-01', 'demissao' => '2026-03-10', 'motivo_rescisao_codigo' => '003']);
$n = $ct(['cpf' => '33333333333', 'codigo_empresa' => '0002', 'admissao' => '2026-03-25']);
$m = $medir([$o, $n], '2026-03-01', '2026-03-31');
$check($m['desligamentos'] === 1 && $m['admissoes'] === 1, 'Gap de 15 dias: desligamento e admissão REAIS (nenhum evento é excluído)');

echo "\n== 14. Transferência SEM data efetiva confiável (data_ultima_transferencia vazia) ==\n";
$cs = $par('11111111111', '2026-09-01');
$cs[1]['data_ultima_transferencia'] = null;
$m = $medir($cs, '2026-08-01', '2026-08-31');
$check($m['continuas'] === 1 && $m['proposto'] === 1 && $m['atual'] === 1, 'Sem data: origem sai, destino com admissão original (1 trajetória); nada é inferido (nem ausente_desde)');
$m = $medir($cs, '2026-10-01', '2026-10-31');
$check($m['proposto'] === 1 && $m['headcount_fim'] === 1, 'Sem data, o headcount também conta uma vez só (origem fora, destino original)');

echo "\n== 15/16/17. Exclusão analítica da origem, do destino e de ambos (a classificação só vê contratos NÃO excluídos) ==\n";
$cs = $par('11111111111', '2026-09-01');
$m = $medir([$cs[1]], '2026-08-01', '2026-08-31');
$check($m['continuas'] === 0 && $m['proposto'] === 1, 'Origem excluída: sem par; o destino (admissão original) continua contando — nunca perde a trajetória');
$m = $medir([$cs[0]], '2026-08-01', '2026-08-31');
$check($m['continuas'] === 0 && $m['proposto'] === 1, 'Destino excluído: sem par; a origem continua contando');
$m = $medir([], '2026-08-01', '2026-08-31');
$check($m['proposto'] === 0, 'Ambos excluídos: nada entra no denominador');

echo "\n== 18/19/20/21. Escopo de gestor ou filtro de empresa limitados a UMA ponta (classificação GLOBAL preservada) ==\n";
$cs = $par('11111111111', '2026-09-01');
$m = $medir([$cs[0]], '2026-08-01', '2026-08-31', $cs);
$check($m['continuas'] === 1 && $m['proposto'] === 1, 'Só a ORIGEM no escopo, agosto: 1 (vigência analítica até 31/08)');
$m = $medir([$cs[0]], '2026-09-01', '2026-09-30', $cs);
$check($m['proposto'] === 0, 'Só a ORIGEM no escopo, setembro: 0 (encerrada em 31/08)');
$m = $medir([$cs[1]], '2026-08-01', '2026-08-31', $cs);
$check($m['proposto'] === 0, 'Só o DESTINO no escopo, agosto: 0 (sem atribuição retroativa, sem revelar o contrato fora do escopo)');
$m = $medir([$cs[1]], '2026-09-01', '2026-09-30', $cs);
$check($m['proposto'] === 1, 'Só o DESTINO no escopo, setembro: 1');

echo "\n== 22/32/33. Setor: o consolidado não depende do setor das pontas (diferente ou igual) ==\n";
foreach ([['S1', 'S2'], ['S1', 'S1'], [null, 'S2']] as [$sO, $sD]) {
    $cs = $par('11111111111', '2026-09-01');
    $cs[0]['codigo_setor'] = $sO;
    $cs[1]['codigo_setor'] = $sD;
    $m = $medir($cs, '2026-08-01', '2026-08-31');
    $check($m['proposto'] === 1, 'Setores ' . json_encode([$sO, $sD]) . ': 1 trajetória em agosto (nenhum setor é copiado do destino para o passado)');
}

echo "\n== 24/25/26/27. Período anterior, personalizado, últimos 12 meses e competência em andamento ==\n";
$cs = $par('11111111111', '2026-09-01');
$m = $medir($cs, '2026-07-01', '2026-07-31');
$check($m['proposto'] === 1, 'Período anterior (julho): 1');
$m = $medir($cs, '2026-08-15', '2026-09-15');
$check($m['proposto'] === 1 && $m['soma_empresas'] === 2, 'Período personalizado 15/08–15/09: 1 no consolidado, 2 somando empresas');
$m = $medir($cs, '2025-12-17', '2026-12-17');
$check($m['proposto'] === 1, 'Últimos 12 meses (até 17/12/2026): 1');
$m = $medir($cs, '2026-12-01', '2026-12-17');
$check($m['proposto'] === 1 && $m['headcount_fim'] === 1, 'Competência em andamento (01–17/12): data de referência = último dia efetivo do período');

echo "\n== 34. Ausência de dupla contagem no consolidado e preservação de contratos simultâneos ==\n";
$todos = [];
foreach (['11111111111', '88888888888'] as $cpf) {
    [$o, $dst] = $par($cpf, '2026-09-15');
    array_push($todos, $o, $dst);
}
$todos[] = $ct(['cpf' => '22222222222', 'codigo_empresa' => '0001']);
$todos[] = $ct(['cpf' => '22222222222', 'codigo_empresa' => '0003']);
$m = $medir($todos, '2026-09-01', '2026-09-30');
$check($m['proposto'] === 4 && $m['soma_empresas'] === 6 && $m['atual'] === 4, 'Consolidado: 2 trajetórias + 2 contratos simultâneos = 4 (soma das empresas = 6: nunca usada como consolidado)');

echo "\n== Complementar: competências ANTERIORES a jan/2025, setor por dimensão e imutabilidade dos arrays de entrada ==\n";
$cs = $par('11111111111', '2026-09-01');
foreach ([['2024-08-01', '2024-08-31'], ['2024-12-01', '2024-12-31'], ['2025-01-01', '2025-01-31']] as [$i, $f]) {
    $m = $medir($cs, $i, $f);
    $check($m['atual'] === 0 && $m['proposto'] === 1, "Competência {$i}..{$f} (T = 2026-09-01, admissão 2020): ATUAL 0 (defeito) × PROPOSTO 1 — vale para qualquer competência, sem constante de data");
}
$m = $medir($cs, '2019-12-01', '2019-12-31');
$check($m['proposto'] === 0, 'Antes da admissão original (12/2019): 0 — a trajetória não é antecipada');
// Setor por dimensão: origem SEM setor, destino com setor — o setor do destino NUNCA é copiado para o passado.
$cs = $par('11111111111', '2026-09-01');
$cs[0]['codigo_setor'] = null;
$cs[1]['codigo_setor'] = 'S2';
$vig = MetadadosMovimentacaoService::aplicarVigenciaAnalitica($cs, MetadadosMovimentacaoService::identificarTransferenciasContinuas($cs));
$porSetor = static function (array $lista, string $i, string $f) use ($d): array {
    $r = [];
    foreach (RhIndicadoresService::ativosNoPeriodo($lista, $d($i), $d($f)) as $c) {
        $k = (string)($c['codigo_setor'] ?? '') === '' ? 'SEM_SETOR' : (string)$c['codigo_setor'];
        $r[$k] = ($r[$k] ?? 0) + 1;
    }
    ksort($r);
    return $r;
};
$check($porSetor($vig, '2026-08-01', '2026-08-31') === ['SEM_SETOR' => 1], 'Agosto, por setor: 1 em "Setor não informado" (origem), 0 em S2 — nenhum setor retroativo');
$check($porSetor($vig, '2026-09-01', '2026-09-30') === ['S2' => 1], 'Setembro, por setor: 1 em S2 (destino)');
// Imutabilidade: o método novo não muta contratos nem pares (reutilizados pelos demais indicadores).
$cls = MetadadosMovimentacaoService::classificarMovimentacoes($cs);
$antesC = serialize($cs);
$antesP = serialize($cls['continuas']);
MetadadosMovimentacaoService::contratosParaConsolidado($cs, $cls['continuas']);
MetadadosMovimentacaoService::contratosParaConsolidado([$cs[1]], $cls['continuas']);
$check(serialize($cs) === $antesC && serialize($cls['continuas']) === $antesP, 'contratosParaConsolidado() não altera os arrays de entrada (contratos e pares) — nem com uma só ponta no escopo');

if ($falhas !== []) {
    fwrite(STDERR, "\nFALHAS (" . count($falhas) . "):\n - " . implode("\n - ", $falhas) . "\n");
    exit(1);
}
echo "\nPEOPLE_ANALYTICS_CONSOLIDADO_TRANSFERENCIAS_CARACTERIZACAO_OK\n";

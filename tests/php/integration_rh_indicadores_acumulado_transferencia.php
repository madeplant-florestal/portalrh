<?php

/**
 * Integração — Turnover Acumulado de Indicadores de RH × transferências contínuas (correção D01, 2026-12).
 *
 * Problema (conciliação com os relatórios do RH): o headcount de FECHAMENTO do acumulado contava, ao mesmo tempo, o
 * contrato de ORIGEM (sem demissão, ausente na origem) e o de DESTINO (com a admissão original) da mesma transferência
 * contínua — headcount inflado e acumulado subestimado. Agora o denominador usa a MESMA população consolidada do People
 * Analytics (MetadadosMovimentacaoService::contratosParaHeadcount). A fórmula do acumulado NÃO mudou:
 *   desligamentos 01/01..M ÷ média(headcount de fechamento jan..M) × 100
 *
 * Fixtures (empresas próprias, CPFs próprios, ano fixo calculado para ter jan..ago encerrados):
 *   P1  transferência contínua COM data (01/06): origem em O até 31/05; destino em D a partir de 01/06;
 *   P2  dois contratos simultâneos LEGÍTIMOS (empresas diferentes, admissões diferentes, nenhum ausente na origem);
 *   P3  transferência contínua SEM data conhecida: a origem sai da visão global; cada empresa filtrada vê o seu;
 *   P4  contrato só em D, desligado em 15/08 (numerador);
 *   P5  contrato em D com EXCLUSÃO ANALÍTICA (nunca conta).
 * Provas: Origem/Destino por competência (anterior, da transferência, posterior), global (delta sobre a base real),
 * igualdade com o Headcount do People Analytics, numerador e média do acumulado calculados à mão.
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

$suffix = substr((string)time(), -5) . (string)random_int(10, 99);
$hoje = DateHelper::hojeOperacional();
$ano = (int)$hoje->format('n') >= 9 ? (int)$hoje->format('Y') : (int)$hoje->format('Y') - 1; // jan..ago sempre encerrados
$O = 'ZZIO' . $suffix;
$D = 'ZZID' . $suffix;
$unidade = 'ZZU' . $suffix;
$criados = [];
$insert = $pdo->prepare(
    'INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, cpf, nome, empresa,
        admissao, demissao, ativo, ausente_na_origem, data_ultima_transferencia, origem_metadados)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$mk = static function (string $tag, string $empresa, string $cpf, string $admissao, ?string $demissao, bool $ausente, ?string $dataTransf) use ($insert, &$criados, $suffix, $unidade): string {
    $id = 'ZZRAT_' . $suffix . '_' . $tag;
    $insert->execute([$id, $empresa, $unidade, 'ZZC' . $tag, 'ZZP' . $suffix . $tag, $cpf, 'ZZRAT ' . $tag, 'ZZ Empresa ' . $empresa, $admissao, $demissao,
        $demissao === null ? 1 : 0, $ausente ? 1 : 0, $dataTransf, 'zzrat-teste']);
    $criados[] = $id;
    return $id;
};
$painelAcum = static function (array $filtro) use ($ano): array {
    $p = (new RhIndicadoresService())->montarPainel($filtro, new DateTimeImmutable("{$ano}-01-01"), new DateTimeImmutable("{$ano}-12-31"), $ano);
    $m = [];
    foreach ($p['turnover_acumulado_anual']['meses'] as $x) {
        $m[$x['mes']] = $x;
    }
    return $m;
};
$hcPa = static function (array $filtro, int $mes) use ($ano): int {
    $fim = (new DateTimeImmutable(sprintf('%04d-%02d-01', $ano, $mes)))->modify('last day of this month');
    return (int)(new PeopleAnalyticsService())->montarPainel($filtro, new DateTimeImmutable("{$ano}-01-01"), $fim)['headcount']['atual'];
};

try {
    // ---- base real (antes das fixtures) para o delta GLOBAL
    $baseGlobal = $painelAcum([]);

    $d = static fn(string $md): string => "{$ano}-{$md}";
    $cpf = static fn(int $n): string => substr('9' . $n . $GLOBALS['suffix'] . '0000000000', 0, 11);
    // P1: transferência contínua com data 01/06
    $mk('P1-O', $O, $cpf(1), $d('01-10'), null, true, null);
    $mk('P1-D', $D, $cpf(1), $d('01-10'), null, false, $d('06-01'));
    // P2: contratos simultâneos legítimos (nenhum ausente na origem)
    $mk('P2-O', $O, $cpf(2), $d('02-01'), null, false, null);
    $mk('P2-D', $D, $cpf(2), $d('03-01'), null, false, null);
    // P3: transferência contínua SEM data conhecida
    $mk('P3-O', $O, $cpf(3), $d('01-10'), null, true, null);
    $mk('P3-D', $D, $cpf(3), $d('01-10'), null, false, null);
    // P4: só em D, desligado em 15/08
    $mk('P4-D', $D, $cpf(4), $d('01-05'), $d('08-15'), false, null);
    // P5: em D, com exclusão analítica
    $mk('P5-D', $D, $cpf(5), $d('01-02'), null, false, null);
    $pdo->prepare('INSERT INTO colaboradores_metadados_exclusoes_analiticas (codigo_empresa, codigo_unidade, numero_contrato, motivo) VALUES (?, ?, ?, ?)')->execute([$D, $unidade, 'ZZCP5-D', 'teste D01']);

    $o = $painelAcum(['codigo_empresa' => $O]);
    $dd = $painelAcum(['codigo_empresa' => $D]);
    $g = $painelAcum([]);

    // ---- Origem (O): P1 até 31/05 (vigência), P2-O desde 01/02, P3-O sempre (visão filtrada). Esperado jan..ago:
    $esperadoO = [1 => 2, 2 => 3, 3 => 3, 4 => 3, 5 => 3, 6 => 2, 7 => 2, 8 => 2];
    // ---- Destino (D): P1-D a partir de 01/06; P2-D desde 01/03; P3-D desde 10/01; P4 até 14/08; P5 excluído. Esperado:
    $esperadoD = [1 => 2, 2 => 2, 3 => 3, 4 => 3, 5 => 3, 6 => 4, 7 => 4, 8 => 3];
    foreach ($esperadoO as $mes => $n) {
        $check($o[$mes]['headcount_fechamento'] === $n, sprintf('(origem) %02d/%d: headcount de fechamento = %d (obtido %d)', $mes, $ano, $n, $o[$mes]['headcount_fechamento']));
    }
    foreach ($esperadoD as $mes => $n) {
        $check($dd[$mes]['headcount_fechamento'] === $n, sprintf('(destino) %02d/%d: headcount de fechamento = %d (obtido %d)', $mes, $ano, $n, $dd[$mes]['headcount_fechamento']));
    }
    $check($o[5]['headcount_fechamento'] === 3 && $o[6]['headcount_fechamento'] === 2, '(origem) competência anterior (mai) conta P1; da transferência (jun) já NÃO conta (origem até 31/05)');
    $check($dd[5]['headcount_fechamento'] === 3 && $dd[6]['headcount_fechamento'] === 4 && $dd[7]['headcount_fechamento'] === 4, '(destino) mai NÃO conta P1; jun (transferência) e jul (posterior) contam — a pessoa nunca está nas duas empresas no mesmo fechamento');

    // ---- Global: delta sobre a base real (a mesma base nas duas medidas). P1 conta 1; P2 conta 2 (legítimos); P3 conta 1 (origem sem data sai);
    //      P4 conta 1 até jul; P5 nunca. Esperado do delta jan..ago: 3,4,5,5,5,5,5,4
    $deltaEsperado = [1 => 3, 2 => 4, 3 => 5, 4 => 5, 5 => 5, 6 => 5, 7 => 5, 8 => 4];
    foreach ($deltaEsperado as $mes => $n) {
        $delta = $g[$mes]['headcount_fechamento'] - $baseGlobal[$mes]['headcount_fechamento'];
        $check($delta === $n, sprintf('(global) %02d/%d: as fixtures acrescentam %d contrato(s) ao headcount (obtido %d) — sem duplicidade de transferência', $mes, $ano, $n, $delta));
    }
    $check($g[6]['headcount_fechamento'] - $baseGlobal[6]['headcount_fechamento'] < 6, '(global) o valor antigo (duplicado) seria 7 em jun; agora é 5');

    // ---- Igualdade com o Headcount do People Analytics (regra única reutilizada)
    foreach ([1, 3, 5, 6, 7, 8] as $mes) {
        $check($hcPa(['codigo_empresa' => $O], $mes) === $o[$mes]['headcount_fechamento'] && $hcPa(['codigo_empresa' => $D], $mes) === $dd[$mes]['headcount_fechamento'], sprintf('(consistência) %02d/%d: headcount de Indicadores de RH = People Analytics em O e em D', $mes, $ano));
    }
    foreach ([2, 5, 6, 8] as $mes) {
        $check($hcPa([], $mes) === $g[$mes]['headcount_fechamento'], sprintf('(consistência) %02d/%d: headcount GLOBAL de Indicadores de RH = People Analytics', $mes, $ano));
    }

    // ---- Turnover Acumulado: numerador e média calculados à mão; fórmula inalterada
    //   D: desligados acumulados até ago = 1 (P4, 15/08); média jan..ago = (2+2+3+3+3+4+4+3)/8 = 24/8 = 3,0 ; taxa = 1/3,0*100 = 33,3
    $check($dd[8]['desligados_acumulados'] === 1 && $dd[7]['desligados_acumulados'] === 0, '(acumulado D) desligamentos acumulados: 0 até jul, 1 em ago (P4) — numerador intacto');
    $check(abs($dd[8]['media_ativos'] - 3.0) < 1e-9 && $dd[8]['taxa'] === 33.3, '(acumulado D) ago: média de fechamento 24 ÷ 8 = 3,0 e taxa 1 ÷ 3,0 × 100 = 33,3%');
    //   O: nenhum desligamento → 0,0%; média jan..ago = (2+3+3+3+3+2+2+2)/8 = 20/8 = 2,5
    $check(abs($o[8]['media_ativos'] - 2.5) < 1e-9 && $o[8]['taxa'] === 0.0, '(acumulado O) ago: média 20 ÷ 8 = 2,5 e taxa 0,0%');
    $check($g[8]['desligados_acumulados'] - $baseGlobal[8]['desligados_acumulados'] === 1, '(acumulado global) o numerador acrescenta só o desligamento de P4');
    // sem duplicidade de pessoa quando origem e destino aparecem no mesmo cálculo global — e P1 nunca em duas empresas no mesmo fechamento
    $check($o[5]['headcount_fechamento'] + $dd[5]['headcount_fechamento'] === 6 && $o[6]['headcount_fechamento'] + $dd[6]['headcount_fechamento'] === 6, '(P1) a soma O+D é a mesma em mai e jun (a pessoa muda de empresa, não é contada duas vezes)');
} finally {
    if ($criados !== []) {
        $ph = implode(',', array_fill(0, count($criados), '?'));
        $pdo->prepare("DELETE FROM colaboradores_metadados WHERE identificador IN ($ph)")->execute($criados);
    }
    $pdo->prepare('DELETE FROM colaboradores_metadados_exclusoes_analiticas WHERE codigo_empresa = ? AND numero_contrato = ?')->execute([$D, 'ZZCP5-D']);
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nRH_INDICADORES_ACUMULADO_TRANSFERENCIA_OK\n";

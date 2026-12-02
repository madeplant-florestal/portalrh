<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/core/bootstrap.php';

/**
 * Turnover Acumulado no Ano — RhIndicadoresService::turnoverAcumuladoAnual() (núcleo puro, sem banco).
 *
 *   TO acumulado(M) = desligamentos 01/01..fechamento(M) ÷ média(headcount de fechamento jan..M) × 100
 *
 * Todos os contratos são FICTÍCIOS. "Hoje" é sempre injetado (nunca o relógio real), exceto no bloco
 * que prova o encaixe em montarPainelComContratos(), que usa DateHelper::hojeOperacional() nos dois lados.
 * Cada resultado esperado foi calculado à mão nos comentários.
 */
$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};
$S = RhIndicadoresService::class;
$quase = static fn(float $a, float $b): bool => abs($a - $b) < 1e-9;

function contratoTo(string $admissao, ?string $demissao = null, array $extra = []): array
{
    return array_merge([
        'codigo_empresa' => '0001', 'empresa' => 'Empresa Teste', 'codigo_unidade' => 'U1', 'unidade' => 'Unidade Teste',
        'cargo' => 'Operador', 'setor' => 'Produção', 'centro_custo' => 'CC1', 'motivo_rescisao_descricao' => null,
        'admissao' => $admissao, 'demissao' => $demissao, 'ativo' => $demissao === null ? 1 : 0, 'ausente_na_origem' => 0,
    ], $extra);
}

// ---- Cenário base: ano 2026, hoje = 15/11/2026 --------------------------------------------------------------------------------
//   A  2024-01-01 → (ativo)                    ativo o ano todo
//   B  2024-01-01 → 2026-01-31  (último dia)   ativo no fechamento de jan; desligado em jan
//   C  2024-01-01 → 2026-02-01  (primeiro dia) ativo no fechamento de jan; desligado em fev
//   D  2026-03-10 → (ativo)                    admitido durante o ano
//   E  2025-06-01 → 2026-11-10                 desligado no mês corrente, ANTES de hoje → conta
//   F  2025-06-01 → 2026-11-20                 desligamento FUTURO (depois de hoje) → não conta; ativo hoje
//   G  2024-01-01 → (ativo)
// Headcount de fechamento: jan 6 (A,B,C,E,F,G) | fev 4 (A,E,F,G) | mar..out 5 (A,D,E,F,G) | nov (15/11) 4 (A,D,F,G)
// Desligados: jan 1 (B) | fev 1 (C) | mar..out 0 | nov 1 (E)
//   jan: 1 / 6            = 16,666… → 16,7
//   fev: 2 / ((6+4)/2=5)  = 40,0
//   mar: 2 / (15/3=5)     = 40,0     … out: 2 / (50/10=5) = 40,0
//   nov: 3 / (54/11=4,9090…) = 61,111… → 61,1
$hoje = new DateTimeImmutable('2026-11-15');
$base = [
    'A' => contratoTo('2024-01-01'),
    'B' => contratoTo('2024-01-01', '2026-01-31'),
    'C' => contratoTo('2024-01-01', '2026-02-01'),
    'D' => contratoTo('2026-03-10'),
    'E' => contratoTo('2025-06-01', '2026-11-10'),
    'F' => contratoTo('2025-06-01', '2026-11-20'),
    'G' => contratoTo('2024-01-01'),
];
$r = $S::turnoverAcumuladoAnual(array_values($base), 2026, $hoje);
$m = $r['meses'];

// 1. Janeiro isolado
$check($m[0]['competencia'] === 'jan/26' && $m[0]['headcount_fechamento'] === 6 && $m[0]['desligados_mes'] === 1 && $m[0]['desligados_acumulados'] === 1 && $quase($m[0]['media_ativos'], 6.0) && $m[0]['taxa'] === 16.7, '(1) janeiro: 1 ÷ 6 × 100 = 16,7%');
$soJan = $S::turnoverAcumuladoAnual(array_values($base), 2026, new DateTimeImmutable('2026-01-20'));
$check(count($soJan['meses']) === 1 && $soJan['meses'][0]['parcial'] && $soJan['meses'][0]['headcount_fechamento'] === 6 && $soJan['meses'][0]['desligados_mes'] === 0 && $soJan['resumo']['taxa'] === 0.0, '(1) janeiro em andamento (hoje 20/01): só jan, fechamento = hoje, B (31/01) ainda não desligado → 0,0%');

// 2. Acumulado jan–fev
$check($m[1]['headcount_fechamento'] === 4 && $m[1]['desligados_acumulados'] === 2 && $quase($m[1]['media_ativos'], 5.0) && $m[1]['taxa'] === 40.0, '(2) fevereiro: (1+1) ÷ ((6+4)/2) × 100 = 40,0%');

// 3. Acumulado jan–nov (mês corrente) e 6. mês corrente incompleto
$nov = $m[10];
$check(count($m) === 11 && $nov['competencia'] === 'nov/26' && $nov['parcial'] === true && $nov['fechamento']->format('Y-m-d') === '2026-11-15', '(6/18) mês corrente: novembro é o último, parcial, fechamento = hoje (15/11)');
$check($nov['headcount_fechamento'] === 4 && $nov['desligados_mes'] === 1 && $nov['desligados_acumulados'] === 3, '(6) novembro: E (10/11) conta; F (20/11, futuro) não conta e segue no headcount');
$check($quase($nov['media_ativos'], 54 / 11) && $nov['taxa'] === 61.1, '(3) jan–nov: 3 ÷ (54/11) × 100 = 61,1%');
$check($r['mes_em_andamento'] === true && $r['resumo'] === $nov && $r['inicio']->format('Y-m-d') === '2026-01-01' && $r['fim']->format('Y-m-d') === '2026-11-15', '(3) resumo = último mês; intervalo 01/01/2026 a 15/11/2026, mês em andamento');

// 19. Sem arredondamento intermediário: média exata 4,9090…; arredondar a média antes (4,9) daria 61,2%
$check(!$quase($nov['media_ativos'], 4.9) && round(3 / 4.9 * 100, 1) === 61.2 && $nov['taxa'] === 61.1, '(19) média não é arredondada antes da divisão (61,1%, não 61,2%)');

// 8. Mês sem desligamentos
$check($m[2]['desligados_mes'] === 0 && $m[2]['desligados_acumulados'] === 2 && $m[2]['taxa'] === 40.0, '(8) março sem desligamentos: acumulado se mantém em 2; taxa 2 ÷ 5 = 40,0%');

// 11. Admitido durante o ano / 12. desligado durante o ano / 17. limites do mês
$check($m[1]['headcount_fechamento'] === 4 && $m[2]['headcount_fechamento'] === 5, '(11) D (admitido 10/03) entra no headcount a partir do fechamento de março');
$check($m[0]['headcount_fechamento'] === 6 && $m[0]['desligados_mes'] === 1, '(17) demissão no último dia (31/01): ativo no fechamento de jan E desligado em jan');
$check($m[1]['desligados_mes'] === 1 && $m[1]['headcount_fechamento'] === 4, '(12/17) demissão no primeiro dia (01/02): desligado em fev, fora do fechamento de fev');
$lim = $S::turnoverAcumuladoAnual([contratoTo('2026-03-31'), contratoTo('2026-01-01', '2026-03-01')], 2026, new DateTimeImmutable('2026-04-30'));
$check($lim['meses'][1]['headcount_fechamento'] === 1 && $lim['meses'][2]['headcount_fechamento'] === 1 && $lim['meses'][2]['desligados_mes'] === 1, '(17) admissão em 31/03 conta no fechamento de março; demissão em 01/03 cai em março');

// 18. Sem meses futuros
$check(array_column($m, 'mes') === range(1, 11), '(18) ano atual: só jan..nov (dezembro futuro não aparece)');
$futuro = $S::turnoverAcumuladoAnual(array_values($base), 2027, $hoje);
$check($futuro['meses'] === [] && $futuro['resumo'] === null && $futuro['fim'] === null && $futuro['mes_em_andamento'] === false, '(18) ano futuro: série vazia, sem resumo');

// 4. Ano completo / 5. Ano anterior / 7. variação do headcount (série que DIMINUI)
//   P1,P2 2020 → ativos | Q 2020 → 2025-01-15 | R1..R8 2025-03-01 → ativos
//   fechamentos 2025: jan 2, fev 2, mar..dez 10; desligados: 1 (jan)
//   jan 1/2 = 50,0 | fev 1/2 = 50,0 | mar 1/(14/3) = 21,428… → 21,4 | dez 1/(104/12) = 11,538… → 11,5
$crescimento = [contratoTo('2020-01-01'), contratoTo('2020-01-01'), contratoTo('2020-01-01', '2025-01-15')];
for ($i = 0; $i < 8; $i++) {
    $crescimento[] = contratoTo('2025-03-01');
}
$ant = $S::turnoverAcumuladoAnual($crescimento, 2025, $hoje);
$check(count($ant['meses']) === 12 && $ant['mes_em_andamento'] === false && $ant['fim']->format('Y-m-d') === '2025-12-31' && !in_array(true, array_column($ant['meses'], 'parcial'), true), '(4/5) ano anterior: 12 meses completos, até 31/12/2025, nenhum parcial');
$taxasAnt = array_column($ant['meses'], 'taxa');
$check($taxasAnt[0] === 50.0 && $taxasAnt[1] === 50.0 && $taxasAnt[2] === 21.4 && $taxasAnt[11] === 11.5 && $quase($ant['resumo']['media_ativos'], 104 / 12), '(4/5) jan 50,0 | fev 50,0 | mar 21,4 | dez 1 ÷ (104/12) = 11,5%');
$check($taxasAnt[2] < $taxasAnt[1] && $ant['meses'][2]['headcount_fechamento'] === 10, '(7) headcount sobe de 2 para 10 em março: a taxa acumulada CAI (série não é sempre crescente)');

// 9. Período inteiro sem desligamentos
$semDeslig = $S::turnoverAcumuladoAnual([contratoTo('2024-01-01'), contratoTo('2024-01-01')], 2026, $hoje);
$check(array_unique(array_column($semDeslig['meses'], 'taxa')) === [0.0] && $semDeslig['resumo']['desligados_acumulados'] === 0, '(9) com base e sem desligamentos: 0,0% em todos os meses');

// 10. Média de ativos zero → "Sem base" (null), nunca divisão por zero / NaN / INF
$vazio = $S::turnoverAcumuladoAnual([], 2026, $hoje);
$check(count($vazio['meses']) === 11 && array_unique(array_column($vazio['meses'], 'taxa'), SORT_REGULAR) === [null], '(10) nenhum contrato: todos os meses "Sem base" (taxa null)');
$semBaseComDeslig = $S::turnoverAcumuladoAnual([contratoTo('2026-01-05', '2026-01-20')], 2026, new DateTimeImmutable('2026-01-31'));
$check($semBaseComDeslig['resumo']['desligados_acumulados'] === 1 && $semBaseComDeslig['resumo']['media_ativos'] === 0.0 && $semBaseComDeslig['resumo']['taxa'] === null, '(10) desligamento com média 0 (admitido e desligado dentro de jan): "Sem base", sem divisão por zero');
$tardio = $S::turnoverAcumuladoAnual([contratoTo('2026-03-01')], 2026, $hoje);
$check($tardio['meses'][0]['taxa'] === null && $tardio['meses'][1]['taxa'] === null && $tardio['meses'][2]['taxa'] === 0.0, '(10) base só a partir de março: jan/fev "Sem base", março em diante 0,0%');
foreach ([$r, $ant, $vazio, $semBaseComDeslig, $tardio] as $res) {
    foreach ($res['meses'] as $mes) {
        if ($mes['taxa'] !== null && (is_nan($mes['taxa']) || is_infinite($mes['taxa']))) {
            $check(false, '(10) taxa NaN/INF encontrada');
        }
    }
}

// 13. Readmissão = contratos distintos (mesma pessoa, sem deduplicar)
$readm = [
    contratoTo('2024-01-01', '2026-02-10', ['codigo_pessoa' => 'P1']),
    contratoTo('2026-04-01', null, ['codigo_pessoa' => 'P1']),
    contratoTo('2024-01-01'),
];
$rr = $S::turnoverAcumuladoAnual($readm, 2026, new DateTimeImmutable('2026-04-30'));
//   fechamentos: jan 2 | fev 1 | mar 1 | abr 2 ; desligados 1 (fev). abr: 1 ÷ (6/4 = 1,5) = 66,666… → 66,7
$check(array_column($rr['meses'], 'headcount_fechamento') === [2, 1, 1, 2] && $rr['resumo']['desligados_acumulados'] === 1 && $rr['resumo']['taxa'] === 66.7, '(13) readmissão: o 1º contrato sai em fev, o 2º entra em abr; 1 ÷ 1,5 = 66,7%');

// 14. Contrato historicamente ativo, hoje ausente da origem (ausente_na_origem = 1, ativo = 0): continua no histórico
$ausente = contratoTo('2024-01-01', null, ['ausente_na_origem' => 1, 'ativo' => 0]);
$ra = $S::turnoverAcumuladoAnual([$ausente, contratoTo('2024-01-01', '2026-02-15')], 2026, new DateTimeImmutable('2026-02-28'));
$check(array_column($ra['meses'], 'headcount_fechamento') === [2, 1], '(14) ausente_na_origem/ativo=0 não exclui retroativamente: conta nos fechamentos');

// Encaixe no painel: mesma lista completa de contratos (inclusive ausentes), sem alterar o restante
$hojeReal = DateHelper::hojeOperacional();
$anoReal = (int)$hojeReal->format('Y');
$lista = array_merge(array_values($base), [$ausente]);
$inicioP = new DateTimeImmutable($anoReal . '-01-01');
$semAno = $S::montarPainelComContratos($lista, $inicioP, $hojeReal);
$comAno = $S::montarPainelComContratos($lista, $inicioP, $hojeReal, $anoReal);
$check($semAno['turnover_acumulado_anual'] === null, '(painel) sem ano de referência: bloco não é calculado (null)');
$check($comAno['turnover_acumulado_anual'] == $S::turnoverAcumuladoAnual($lista, $anoReal, $hojeReal), '(14/painel) o painel usa a lista COMPLETA de contratos (ausentes inclusos), igual à função pura');
unset($semAno['turnover_acumulado_anual'], $comAno['turnover_acumulado_anual']);
$check($semAno == $comAno, '(20) KPI "Turnover no período", turnover mensal e demais chaves idênticos com e sem o acumulado');

// 20. Independência entre turnover mensal e acumulado
//   turnoverMensal fev/26 = 1 ÷ ((hc 31/01=6 + hc 28/02=4)/2) = 20,0 ; acumulado fev = 40,0
$mensal = $S::turnoverMensal(array_values($base), new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-10-31'));
$check($mensal['valores'][1] === 20.0 && $m[1]['taxa'] === 40.0, '(20) fevereiro: mensal 20,0% (fórmula existente, intacta) × acumulado 40,0%');
$somaMensal = round(array_sum(array_slice($mensal['valores'], 0, 10)), 1);
$mediaMensal = round(array_sum(array_slice($mensal['valores'], 0, 10)) / 10, 1);
$check($m[9]['taxa'] === 40.0 && $somaMensal !== 40.0 && $mediaMensal !== 40.0, "(20) out: acumulado 40,0% ≠ soma dos mensais ({$somaMensal}%) ≠ média dos mensais ({$mediaMensal}%)");

// 16. Filtros: o service recebe o conjunto já filtrado pelo repository; recorte → mesmo cálculo só sobre ele
$soOutroSetor = array_values(array_filter(array_merge(array_values($base), [contratoTo('2024-01-01', '2026-01-10', ['setor' => 'Outro'])]), static fn(array $c): bool => $c['setor'] === 'Outro'));
$rf = $S::turnoverAcumuladoAnual($soOutroSetor, 2026, $hoje);
$check($rf['meses'][0]['headcount_fechamento'] === 0 && $rf['meses'][0]['taxa'] === null && $rf['resumo']['desligados_acumulados'] === 1, '(16) recorte por dimensão alimenta desligamentos, headcount e média com o MESMO conjunto (filtros reais no teste de integração)');

// 21. População consolidada do headcount (correção D01, 2026-12): `$contratosHeadcount` troca SÓ o denominador.
//   contratos = A (ativo o ano todo), DUP (duplicata de transferência, ativo o ano todo), F (desligado em 10/01/2026).
//   Sem a consolidada, o fechamento de jan conta A + DUP = 2 (F já saiu em 10/01) → taxa 1 ÷ 2 × 100 = 50,0%.
//   Com a consolidada [A, F] (sem DUP), conta só A = 1; o numerador continua vindo de `contratos` (1: F) → 1 ÷ 1 × 100 = 100,0%.
$cA = contratoTo('2024-01-01');
$cDup = contratoTo('2024-01-01');
$cF = contratoTo('2024-01-01', '2026-01-10');
$todos = [$cA, $cDup, $cF];
$semConsolidar = $S::turnoverAcumuladoAnual($todos, 2026, $hoje);
$comConsolidada = $S::turnoverAcumuladoAnual($todos, 2026, $hoje, [$cA, $cF]);
$check($semConsolidar['meses'][0]['headcount_fechamento'] === 2 && $semConsolidar['meses'][0]['taxa'] === 50.0, '(21) sem a população consolidada: comportamento de sempre (headcount 2, taxa 50,0%)');
$check($comConsolidada['meses'][0]['headcount_fechamento'] === 1 && $comConsolidada['meses'][0]['desligados_mes'] === 1 && $comConsolidada['meses'][0]['taxa'] === 100.0, '(21) com a consolidada: headcount 1 (sem a duplicata), numerador 1 (de `contratos`), taxa 100,0%');
$check($S::turnoverAcumuladoAnual($todos, 2026, $hoje, null) == $semConsolidar, '(21) parâmetro null = chamada antiga (nenhuma mudança para quem não informa a população)');

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nTURNOVER_ACUMULADO_UNIT_OK\n";

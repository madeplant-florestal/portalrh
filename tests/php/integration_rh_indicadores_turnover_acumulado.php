<?php
declare(strict_types=1);
if (@fsockopen('127.0.0.1', 3306, $errno, $errstr, 1) === false) {
    echo "SKIP integration_rh_indicadores_turnover_acumulado (MySQL indisponivel)\n";
    exit(0);
}
require_once __DIR__ . '/../../app/core/bootstrap.php';
require_once APP_PATH . '/views/partials/modulo-topo.php';

/**
 * Integração — Turnover Acumulado no Ano (consolidado no People Analytics, aba Turnover, em 2026-12; antes em /admin/indicadores-rh), ponta a ponta sobre o banco LOCAL de desenvolvimento:
 *   A. filtros organizacionais reais (SQL do RhIndicadoresRepository): empresa, unidade, cargo, setor e centro de custo
 *      alimentam desligamentos, headcount, média e taxa com o MESMO conjunto;
 *   B. exclusão analítica global (chave natural) remove o contrato do numerador E do denominador, em todos os meses;
 *   C. controller (AdminController::index) + view: ano de referência (padrão, "Ano anterior", seleção explícita, valor inválido), indicador,
 *      gráfico SVG, demonstrativo e metodologia renderizados sem Warning/Notice e sem script/style inline.
 * Contratos FICTÍCIOS (origem "zzto-teste", valores de dimensão exclusivos deste teste); tudo é removido no final.
 * Ano de referência = ano ANTERIOR ao atual (12 meses completos — resultado independente da data de execução).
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

$pdo = Database::conn();
$suf = substr((string)time(), -6) . (string)random_int(10, 99);
$ano = (int)DateHelper::hojeOperacional()->format('Y') - 1;
$aa = substr((string)$ano, -2);
$ids = [];
$usuarios = [];
$excluido = null;
$sessaoOriginal = $_SESSION;
$getOriginal = $_GET;

// Grupo 1 (E1/U1/C1/S1/CC1): T1 sai em 10/03, T2 fica.  fechamentos: jan 2, fev 2, mar..dez 1 → soma 14, média 14/12
//   TO dez = 1 ÷ (14/12 = 1,1666…) × 100 = 85,714… → 85,7%
// Grupo 2 (E2/U2/C2/S2/CC2): T3 fica, T4 sai em 30/06 (ativo no fechamento de jun). jan..jun 2, jul..dez 1 → soma 18, média 1,5
//   TO dez = 1 ÷ 1,5 × 100 = 66,666… → 66,7%
$g = static fn(int $n): array => [
    'codigo_empresa' => "ZE{$n}{$suf}", 'codigo_unidade' => "ZU{$n}{$suf}", 'cargo' => "ZZCARGO{$n} {$suf}",
    'setor' => "ZZSETOR{$n} {$suf}", 'centro_custo' => "ZZCC{$n} {$suf}",
];
$linhas = [
    'T1' => $g(1) + ['admissao' => ($ano - 2) . '-01-01', 'demissao' => "{$ano}-03-10"],
    'T2' => $g(1) + ['admissao' => ($ano - 2) . '-01-01', 'demissao' => null],
    'T3' => $g(2) + ['admissao' => ($ano - 2) . '-01-01', 'demissao' => null],
    'T4' => $g(2) + ['admissao' => ($ano - 2) . '-01-01', 'demissao' => "{$ano}-06-30"],
];

try {
    $ins = $pdo->prepare(
        'INSERT INTO colaboradores_metadados
            (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, nome, empresa, unidade,
             cargo, setor, centro_custo, admissao, demissao, motivo_rescisao_descricao, ativo, origem_metadados)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    foreach ($linhas as $k => $l) {
        $ins->execute([
            "ZZTO{$suf}-{$k}", $l['codigo_empresa'], $l['codigo_unidade'], $k, "ZZP{$suf}{$k}", "ZZ Contrato {$k}",
            'ZZ Empresa ' . $l['codigo_empresa'], 'ZZ Unidade ' . $l['codigo_unidade'], $l['cargo'], $l['setor'], $l['centro_custo'],
            $l['admissao'], $l['demissao'], $l['demissao'] !== null ? 'Motivo Teste' : null, $l['demissao'] === null ? 1 : 0, 'zzto-teste',
        ]);
        $ids[] = (int)$pdo->lastInsertId();
    }

    // ---- A. filtros reais --------------------------------------------------------------------------------------------
    $service = new RhIndicadoresService($pdo);
    $inicio = new DateTimeImmutable("{$ano}-01-01");
    $fim = new DateTimeImmutable("{$ano}-12-31");
    $dims = ['codigo_empresa' => 'codigo_empresa', 'codigo_unidade' => 'codigo_unidade', 'cargo' => 'cargo', 'setor' => 'setor', 'centro_custo' => 'centro_custo'];
    foreach ($dims as $filtro => $campo) {
        foreach ([1 => [85.7, 14 / 12, [2, 2, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1]], 2 => [66.7, 1.5, [2, 2, 2, 2, 2, 2, 1, 1, 1, 1, 1, 1]]] as $n => [$taxa, $media, $hcs]) {
            $acc = $service->montarPainel([$filtro => $g($n)[$campo]], $inicio, $fim, $ano)['turnover_acumulado_anual'];
            $ok = count($acc['meses']) === 12 && $acc['resumo']['taxa'] === $taxa && abs($acc['resumo']['media_ativos'] - $media) < 1e-9
                && $acc['resumo']['desligados_acumulados'] === 1 && array_column($acc['meses'], 'headcount_fechamento') === $hcs;
            $check($ok, "(A) filtro {$filtro} = grupo {$n}: headcounts, média e desligamentos do mesmo recorte → TO dez = " . number_format($taxa, 1, ',', '.') . '%');
        }
    }

    // ---- B. exclusão analítica global (chave natural) -----------------------------------------------------------------
    $r = ColaboradorMetadadosElegibilidadeService::excluirPorVinculo($g(2)['codigo_empresa'], $g(2)['codigo_unidade'], 'T4', 'ZZ teste turnover acumulado', null);
    $check($r['ok'] === true, '(B) exclusão analítica do contrato T4 registrada pela API oficial');
    $excluido = [$g(2)['codigo_empresa'], $g(2)['codigo_unidade'], 'T4'];
    $acc = $service->montarPainel(['codigo_empresa' => $g(2)['codigo_empresa']], $inicio, $fim, $ano)['turnover_acumulado_anual'];
    $check(array_unique(array_column($acc['meses'], 'headcount_fechamento')) === [1] && $acc['resumo']['desligados_acumulados'] === 0 && $acc['resumo']['taxa'] === 0.0, '(B) contrato excluído some do headcount de TODOS os meses e do numerador: grupo 2 vira 0 ÷ 1 = 0,0%');
    ColaboradorMetadadosElegibilidadeService::incluirPorVinculo(...$excluido);
    $excluido = null;
    $acc = $service->montarPainel(['codigo_empresa' => $g(2)['codigo_empresa']], $inicio, $fim, $ano)['turnover_acumulado_anual'];
    $check($acc['resumo']['taxa'] === 66.7, '(B) exclusão revertida: grupo 2 volta a 66,7%');

    // ---- C. controller + view ------------------------------------------------------------------------------------------
    $id = User::create('ZZTO Admin', 'zzto.admin.' . $suf . '@teste.local', password_hash('irrelevante', PASSWORD_BCRYPT), 'admin');
    User::setActiveStatus($id, true);
    $usuarios[] = $id;
    $renderizar = static function (array $get) use ($id): string {
        $_SESSION['user'] = true;
        $_SESSION['user_id'] = $id;
        $_SESSION['user_role'] = 'admin';
        $_SESSION['user_name'] = 'ZZTO Admin';
        $_SESSION['user_is_supervisor'] = 0;
        $_GET = $get;
        ui_titulo_pagina(null, true);
        ui_script_pagina(null, true);
        ob_start();
        try {
            (new AdminController())->index();
        } finally {
            $html = (string)ob_get_clean();
        }
        return $html;
    };
    $selecionado = static fn(string $html): ?int => preg_match('#<select[^>]*data-pa-ano-acumulado-select[^>]*>.*?<option value="(\d{4})" selected#s', $html, $mm) ? (int)$mm[1] : null;
    $anoAtual = $ano + 1;

    $html = $renderizar(['periodo' => '12m', 'empresa' => $g(1)['codigo_empresa'], 'ano_acumulado' => (string)$ano]);
    $check(!preg_match('/Warning:|Notice:|Deprecated:|Fatal error/i', $html), '(C) render sem Warning/Notice/Fatal');
    $check(str_contains($html, 'Turnover anual sobre quadro médio') && str_contains($html, 'TO acumulado = desligamentos desde janeiro ÷ média dos headcounts de fechamento mensais desde janeiro × 100.'), '(C) título e metodologia visíveis');
    $check(str_contains($html, '85,7%') && str_contains($html, "01/01/{$ano} a 31/12/{$ano}") && str_contains($html, 'meses completos') && str_contains($html, '1,2'), '(C) indicador: 85,7%, intervalo do ano anterior completo, média 1,2 (formato brasileiro)');
    $check(str_contains($html, 'aria-label="Turnover anual sobre quadro médio ' . $ano . ', por mês"') && str_contains($html, "jan/{$aa}") && str_contains($html, "dez/{$aa}"), '(C) gráfico SVG com rótulo acessível e eixo jan..dez');
    foreach (['Competência', 'Headcount no fechamento', 'Desligados no mês', 'Desligados acumulados', 'Média de ativos acumulada', 'TO acumulado (%)'] as $col) {
        $check(str_contains($html, '>' . $col . '</th>'), "(C) demonstrativo: coluna \"{$col}\"");
    }
    $check(substr_count($html, '<th scope="row"') >= 12 && str_contains($html, 'responsive-table-wrap'), '(C) 12 linhas mensais, tabela com rolagem horizontal no mobile');
    $check(!preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $html) && !preg_match('/<style\b/i', $html), '(C) sem <script>/<style> inline');
    $check($selecionado($html) === $ano && substr_count($html, 'name="ano_acumulado" value="' . $ano . '"') >= 2, '(C) seleção explícita: ano anterior selecionado e preservado nos outros formulários (barra global e quadro por dimensão)');

    $check($selecionado($renderizar(['periodo' => '12m'])) === $anoAtual, '(C) padrão ("Últimos 12 meses"): ano atual');
    $check($selecionado($renderizar(['periodo' => '6m'])) === $anoAtual, '(C) "Últimos 6 meses": ano atual (acumulado nunca começa no meio do ano)');
    $check($selecionado($renderizar(['periodo' => 'ano_anterior'])) === $ano, '(C) filtro geral "Ano anterior" sem seleção no bloco: ano anterior');
    $check($selecionado($renderizar(['periodo' => 'ano_anterior', 'ano_acumulado' => (string)$anoAtual])) === $anoAtual, '(C) seleção explícita no bloco prevalece sobre o filtro geral');
    $check($selecionado($renderizar(['periodo' => '12m', 'ano_acumulado' => '1999'])) === $anoAtual && $selecionado($renderizar(['periodo' => '12m', 'ano_acumulado' => ['x']])) === $anoAtual, '(C) ano fora da whitelist ou não escalar: ignorado (ano atual)');
    $atual = $renderizar(['periodo' => '12m', 'empresa' => $g(1)['codigo_empresa']]);
    $check(str_contains($atual, 'em andamento (dados até hoje)') || str_contains($atual, 'meses completos'), '(C) ano atual: informa mês em andamento (ou meses completos no último dia do ano)');
} catch (Throwable $e) {
    $falhas[] = get_class($e) . ': ' . $e->getMessage();
    fwrite(STDERR, '  [ERRO] ' . $e->getMessage() . "\n");
} finally {
    $_SESSION = $sessaoOriginal;
    $_GET = $getOriginal;
    if ($excluido !== null) {
        ColaboradorMetadadosElegibilidadeService::incluirPorVinculo(...$excluido);
    }
    foreach ($ids as $idC) {
        $pdo->prepare('DELETE FROM colaboradores_metadados WHERE id = ?')->execute([$idC]);
    }
    foreach ($usuarios as $idU) {
        $pdo->prepare('DELETE FROM usuario_permissoes WHERE usuario_id = ?')->execute([$idU]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$idU]);
    }
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nTURNOVER_ACUMULADO_INTEGRACAO_OK\n";

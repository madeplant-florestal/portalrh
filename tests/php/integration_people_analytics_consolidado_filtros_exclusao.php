<?php

/**
 * Diagnóstico P0 (2026-12-17), cenários 13/15/16 — exclusão analítica, filtros individuais de empresa/setor e escopo (por setor) sobre o conjunto
 * usado pelo turnover consolidado. BANCO ISOLADO (schema temporário `rhm_zzcon_*`), dados fictícios. Só leitura do código de produção.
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

$cfg = Config::app()['database'];
$dsnSemBanco = preg_replace('/;?dbname=[^;]+/', '', (string)$cfg['dsn']);
$appPdo = Database::conn();
$bancoApp = (string)$appPdo->query('SELECT DATABASE()')->fetchColumn();
$op = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$trocar = static function (PDO $pdo): void {
    (new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $pdo);
};
$admin = new PDO($dsnSemBanco, $cfg['user'], $cfg['pass'], $op);
$banco = 'rhm_zzcon_' . substr((string)time(), -5) . random_int(10, 99);
$admin->exec("CREATE DATABASE `{$banco}` CHARACTER SET utf8mb4");

try {
    $db = new PDO($dsnSemBanco . ';dbname=' . $banco, $cfg['user'], $cfg['pass'], $op);
    foreach ($appPdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $db->exec("CREATE TABLE `{$t}` LIKE `{$bancoApp}`.`{$t}`");
    }
    $trocar($db);
    (new ReflectionProperty(ColaboradorMetadadosElegibilidadeService::class, 'modoCache'))->setValue(null, null);
    ContratoSituacaoService::reiniciarMemoria();

    $ins = $db->prepare('INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, cpf, nascimento, nome,
        empresa, unidade, codigo_setor, setor, cargo, codigo_cargo, admissao, data_inicio_cargo, demissao, ativo, origem_metadados, ausente_na_origem, data_ultima_transferencia)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $mk = static function (string $emp, string $ctr, string $setor, ?string $cpf, ?string $dem, int $aus, ?string $transf) use ($ins, $db): void {
        $ins->execute([$emp . '-0001-' . $ctr, $emp, '0001', $ctr, 'P' . $ctr, $cpf, '1990-01-01', 'ZZCON ' . $ctr, 'Emp ' . $emp, 'Un', $setor, 'Setor ' . $setor,
            'Cargo', 'CG', '2020-01-01', '2020-01-01', $dem, $dem === null ? 1 : 0, 'zzcon', $aus, $transf]);
    };
    $mk('0005', '1', 'S1', '11111111111', null, 1, null);          // origem
    $mk('0002', '1', 'S2', '11111111111', null, 0, '2026-09-01');  // destino
    $mk('0001', '2', 'S1', '22222222222', null, 0, null);
    $mk('0001', '3', 'S2', '33333333333', null, 0, null);          // alvo da exclusão analítica
    $repo = new PeopleAnalyticsRepository($db);

    $todos = $repo->buscarContratos([]);
    $check(count($todos) === 4, '13. Sem exclusão: 4 contratos');
    $db->exec("INSERT INTO colaboradores_metadados_exclusoes_analiticas (codigo_empresa, codigo_unidade, numero_contrato, motivo) VALUES ('0001', '0001', '3', 'zzcon')");
    (new ReflectionProperty(ColaboradorMetadadosElegibilidadeService::class, 'modoCache'))->setValue(null, null);
    $check(count($repo->buscarContratos([])) === 3, '13. Exclusão analítica remove o contrato do conjunto-base (3) — antes de qualquer decisão de consolidado');
    $check(count($repo->buscarContratos(['codigo_empresa' => '0005'])) === 1, '15. Filtro de empresa 0005: só a origem (1) — a decisão de remover a origem NÃO ocorre sem o destino no escopo');
    $check(count($repo->buscarContratos(['codigo_empresa' => '0002'])) === 1, '15. Filtro de empresa 0002: só o destino (1)');
    $check(count($repo->buscarContratos(['codigo_setor' => 'S2'])) === 1, '15/16. Filtro/escopo por setor S2 (destino; o alvo excluído não aparece): 1');
    $cls = MetadadosMovimentacaoService::classificarMovimentacoes($repo->buscarContratosParaMovimentacao());
    $check(count($cls['continuas']) === 1, 'A classificação é global (par detectado mesmo sob filtro)');
    $contratosEmpresa5 = $repo->buscarContratos(['codigo_empresa' => '0005']);
    $vig = MetadadosMovimentacaoService::aplicarVigenciaAnalitica($contratosEmpresa5, $cls['continuas']);
    $cons = MetadadosMovimentacaoService::filtrarPorIdentificadoresExcluidos($vig, MetadadosMovimentacaoService::origemContinuaParaExcluir($vig, $cls['continuas']));
    $check(count($cons) === 1, '15. Filtrado só pela origem, o consolidado mantém o contrato (origem até T−1) — regra atual correta para visão de uma empresa');
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `{$banco}`");
    $trocar($appPdo);
}

if ($falhas !== []) {
    fwrite(STDERR, "\nFALHAS (" . count($falhas) . "):\n - " . implode("\n - ", $falhas) . "\n");
    exit(1);
}
echo "\nPEOPLE_ANALYTICS_CONSOLIDADO_FILTROS_EXCLUSAO_OK\n";

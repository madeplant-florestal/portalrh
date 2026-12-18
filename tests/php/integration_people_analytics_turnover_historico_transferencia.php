<?php

/**
 * Regressão P0 (2026-12-17) — denominador do Turnover consolidado × transferências contínuas, através de PeopleAnalyticsService::montarPainel().
 *
 * Defeito: o consolidado removia a ORIGEM de todo par contínuo depois de a vigência analítica ter empurrado a admissão do DESTINO para a data da
 * transferência — nas competências anteriores a ela a trajetória sumia do denominador (produção: 130 × 196 em agosto/2026, turnover 6,9% × 4,6%).
 * Correção: MetadadosMovimentacaoService::contratosParaConsolidado(). BANCO ISOLADO (schema `rhm_zzthi_*`), dados fictícios, nenhuma constante de
 * mês/empresa/quantidade na regra: o teste cria N pares sintéticos e confere o efeito em qualquer competência.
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
$resetar = static function (): void {
    (new ReflectionProperty(ColaboradorMetadadosElegibilidadeService::class, 'modoCache'))->setValue(null, null);
    ContratoSituacaoService::reiniciarMemoria();
};
$admin = new PDO($dsnSemBanco, $cfg['user'], $cfg['pass'], $op);
$banco = 'rhm_zzthi_' . substr((string)time(), -5) . random_int(10, 99);
$admin->exec("CREATE DATABASE `{$banco}` CHARACTER SET utf8mb4");

try {
    $db = new PDO($dsnSemBanco . ';dbname=' . $banco, $cfg['user'], $cfg['pass'], $op);
    $db->exec("SET time_zone = '+00:00'");
    foreach ($appPdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $db->exec("CREATE TABLE `{$t}` LIKE `{$bancoApp}`.`{$t}`");
    }
    $trocar($db);
    $resetar();

    $seq = 0;
    $gerarCpf = static function (int $n): string {
        $d = [];
        for ($i = 0; $i < 9; $i++) {
            $d[] = hexdec(md5('zzthi-' . $n)[$i]) % 10;
        }
        if (count(array_unique($d)) === 1) {
            $d[0] = ($d[0] + 1) % 10;
        }
        foreach ([10, 11] as $p) {
            $soma = 0;
            foreach ($d as $i => $v) {
                $soma += $v * ($p - $i);
            }
            $r = $soma % 11;
            $d[] = $r < 2 ? 0 : 11 - $r;
        }
        return implode('', $d);
    };
    $ins = $db->prepare('INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, cpf, nascimento, nome,
        empresa, unidade, codigo_setor, setor, cargo, codigo_cargo, admissao, data_inicio_cargo, demissao, motivo_rescisao_codigo, ativo, origem_metadados, ausente_na_origem, data_ultima_transferencia)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    /** @param array<string,mixed> $o */
    $mk = static function (array $o) use ($ins, &$seq, $db): int {
        $seq++;
        $v = $o + ['emp' => '0007', 'cpf' => null, 'adm' => '2020-01-01', 'dem' => null, 'aus' => 0, 'transf' => null, 'setor' => 'S1', 'ctr' => (string)(5000 + $seq)];
        $ins->execute([$v['emp'] . '-0001-' . $v['ctr'], $v['emp'], '0001', $v['ctr'], 'P' . $seq, $v['cpf'], '1990-01-01', 'ZZTHI ' . $seq, 'Emp ' . $v['emp'], 'Un',
            $v['setor'], 'Setor ' . $v['setor'], 'Cargo', 'CG', $v['adm'], $v['adm'], $v['dem'], $v['dem'] === null ? null : '003', $v['dem'] === null ? 1 : 0, 'zzthi', $v['aus'], $v['transf']]);
        return (int)$db->lastInsertId();
    };

    // População sintética: 10 contratos sem transferência (2 desligados em agosto: um no meio, um no ÚLTIMO dia) + 3 pares contínuos 0005→0002 em 01/09/2026
    // (um deles desligado definitivamente em 29/10) + 1 contrato com exclusão analítica.
    for ($i = 1; $i <= 10; $i++) {
        $mk(['cpf' => $gerarCpf($i), 'dem' => $i === 1 ? '2026-08-10' : ($i === 2 ? '2026-08-31' : null)]);
    }
    $idOrigem = [];
    for ($i = 1; $i <= 3; $i++) {
        $cpf = $gerarCpf(100 + $i);
        $idOrigem[$i] = $mk(['cpf' => $cpf, 'emp' => '0005', 'aus' => 1, 'setor' => 'S1']);
        $mk(['cpf' => $cpf, 'emp' => '0002', 'transf' => '2026-09-01', 'dem' => $i === 3 ? '2026-10-29' : null, 'setor' => 'S2']);
    }
    $alvoExclusao = $mk(['cpf' => $gerarCpf(200)]);
    $db->exec("INSERT INTO colaboradores_metadados_exclusoes_analiticas (codigo_empresa, codigo_unidade, numero_contrato, motivo)
               SELECT codigo_empresa, codigo_unidade, numero_contrato, 'zzthi' FROM colaboradores_metadados WHERE id = {$alvoExclusao}");

    $svc = new PeopleAnalyticsService();
    $d = static fn(string $s): DateTimeImmutable => new DateTimeImmutable($s);
    $painel = static function (array $filtros, string $ini, string $fim, ?string $ci = null, ?string $cf = null) use ($svc, $d, $resetar): array {
        $resetar();
        return $svc->montarPainel($filtros, $d($ini), $d($fim), $ci ? $d($ci) : null, $cf ? $d($cf) : null);
    };

    echo "== Agosto/2026 (competência ANTERIOR à transferência de 01/09), sem filtros ==\n";
    $p = $painel([], '2026-08-01', '2026-08-31', '2025-08-01', '2025-08-31');
    $check($p['turnover']['ativos_periodo'] === 13, 'Denominador consolidado = 10 contratos + 3 trajetórias = 13 (o defeito dava 10: as 3 trajetórias sumiam)');
    $check($p['desligamentos']['periodo'] === 2, 'Numerador inalterado: 2 desligamentos reais (meio e último dia do mês)');
    $check($p['turnover']['geral_percentual'] === round(2 / 13 * 100, 1), 'Turnover = desligamentos ÷ ativos do período (fórmula aprovada), ' . $p['turnover']['geral_percentual'] . '%');
    $check($p['turnover']['headcount_fim'] === 12, 'Headcount de fechamento inalterado: 9 sem transferência (inclui o desligado no último dia) + 3 origens vigentes = 12');
    $check($p['admissoes']['periodo'] === 0, 'Admissões inalteradas: transferência contínua nunca é admissão');
    $check($p['turnover']['comparativo']['ativos_periodo'] === 13, 'Comparativo do ano anterior (08/2025) usa a MESMA regra: 13');

    echo "\n== Setembro/2026 (transferência no PRIMEIRO dia do mês) ==\n";
    $p = $painel([], '2026-09-01', '2026-09-30', '2025-09-01', '2025-09-30');
    $check($p['turnover']['ativos_periodo'] === 11 && $p['turnover']['comparativo']['ativos_periodo'] === 13, 'Setembro: 8 contratos (2 desligados em agosto já saíram) + 3 trajetórias = 11; comparativo 2025 = 13');
    $check($p['turnover']['headcount_fim'] === 11, 'Headcount de fechamento: 8 + 3 destinos = 11');

    echo "\n== Outubro/2026 (destino desligado definitivamente em 29/10) ==\n";
    $p = $painel([], '2026-10-01', '2026-10-31');
    $check($p['desligamentos']['periodo'] === 1 && $p['turnover']['ativos_periodo'] === 11, 'Desligamento definitivo posterior à transferência preservado (1 sobre 11)');

    echo "\n== Período abrangendo origem e destino (trimestre e ano) ==\n";
    $p = $painel([], '2026-07-01', '2026-09-30');
    $check($p['turnover']['ativos_periodo'] === 13, 'Trimestre 07–09: cada trajetória conta UMA vez (13, nunca 16): 10 − 0 desligados fora do período + 3');
    $p = $painel([], '2026-01-01', '2026-12-31');
    $check($p['turnover']['ativos_periodo'] === 13 && $p['desligamentos']['periodo'] === 3, 'Ano 2026: 13 trajetórias/contratos e 3 desligamentos (2 em agosto + 1 em outubro)');

    echo "\n== Filtros: só uma ponta no escopo respeita a vigência analítica ==\n";
    $p = $painel(['codigo_empresa' => '0005'], '2026-08-01', '2026-08-31');
    $check($p['turnover']['ativos_periodo'] === 3, 'Empresa de ORIGEM (0005), agosto: 3 (origens vigentes até 31/08)');
    $p = $painel(['codigo_empresa' => '0005'], '2026-09-01', '2026-09-30');
    $check($p['turnover']['ativos_periodo'] === 0, 'Empresa de ORIGEM, setembro: 0 (origem encerrada em 31/08; nada vem do destino)');
    $p = $painel(['codigo_empresa' => '0002'], '2026-08-01', '2026-08-31');
    $check($p['turnover']['ativos_periodo'] === 0, 'Empresa de DESTINO (0002), agosto: 0 — o passado NÃO é atribuído retroativamente ao destino');
    $p = $painel(['codigo_empresa' => '0002'], '2026-09-01', '2026-09-30');
    $check($p['turnover']['ativos_periodo'] === 3, 'Empresa de DESTINO, setembro: 3 (a partir da transferência)');
    $p = $painel(['codigo_setor' => 'S2'], '2026-08-01', '2026-08-31');
    $check($p['turnover']['ativos_periodo'] === 0, 'Filtro de setor do DESTINO (S2), agosto: 0 (sem atribuição retroativa de setor)');
    $p = $painel(['codigo_setor' => 'S1'], '2026-08-01', '2026-08-31');
    $check($p['turnover']['ativos_periodo'] === 13, 'Filtro de setor S1 (origem e contratos comuns), agosto: 10 + 3 origens = 13 (o destino é S2: não entra)');

    echo "\n== Exclusão analítica preservada ==\n";
    $p = $painel([], '2026-08-01', '2026-08-31');
    $check($p['turnover']['ativos_periodo'] === 13, 'O contrato excluído nunca entra no denominador (continuaria 13 mesmo estando vigente)');

    echo "\n== Quebras por Empresa continuam por vigência efetiva (não somam o consolidado) ==\n";
    $p = $painel([], '2026-08-01', '2026-08-31');
    $porEmpresa = [];
    foreach ($p['turnover']['por_empresa'] as $linha) {
        $porEmpresa[$linha['codigo']] = $linha['ativos_periodo'];
    }
    $check(($porEmpresa['0005'] ?? null) === 3 && ($porEmpresa['0002'] ?? 0) === 0 && ($porEmpresa['0007'] ?? null) === 10, 'Agosto por empresa: 0005 = 3, 0002 = 0, 0007 = 10 (soma 13 = consolidado, sem dupla contagem porque não há sobreposição)');
    $p = $painel([], '2026-07-01', '2026-09-30');
    $porEmpresa = [];
    foreach ($p['turnover']['por_empresa'] as $linha) {
        $porEmpresa[$linha['codigo']] = $linha['ativos_periodo'];
    }
    $check(array_sum($porEmpresa) === 16 && $p['turnover']['ativos_periodo'] === 13, 'Trimestre que cruza a transferência: soma das empresas 16 (a trajetória participa das duas), consolidado 13 — o consolidado NUNCA é a soma das empresas');
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `{$banco}`");
    $trocar($appPdo);
}

if ($falhas !== []) {
    fwrite(STDERR, "\nFALHAS (" . count($falhas) . "):\n - " . implode("\n - ", $falhas) . "\n");
    exit(1);
}
echo "\nPEOPLE_ANALYTICS_TURNOVER_HISTORICO_TRANSFERENCIA_OK\n";

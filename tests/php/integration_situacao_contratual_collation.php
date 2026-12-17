<?php

/**
 * Regressão do erro 1267 "Illegal mix of collations" (hotfix P0, 2026-12-17) — consultas de situação contratual do People Analytics.
 *
 * Causa: o CASE de ContratoSituacaoService::expressaoSqlSituacao() só tem literais (COERCIBLE, collation da conexão) e era comparado por
 * `IN (?)` a parâmetros preparados (também COERCIBLE, collation própria no MariaDB de produção). Correção: CASE com charset/collation explícitos.
 *
 * BANCO ISOLADO (schema temporário `rhm_zzcol_*`, tabelas `LIKE`, descartado no `finally`); só dados FICTÍCIOS. Cada cenário roda sob cada
 * collation de conexão suportada (utf8mb4_unicode_ci, utf8mb4_general_ci, utf8mb4_0900_ai_ci quando existir). LIMITAÇÃO: não há MariaDB local;
 * o conflito é reproduzido no MySQL comparando o CASE a literais com introdutor `_utf8mb4'…'` (COERCIBLE com a collation padrão do charset,
 * a mesma forma do parâmetro nativo do MariaDB) — o teste prova que SEM a correção o servidor responde 1267 e COM ela não.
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
$opcoes = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$trocarConexao = static function (PDO $pdo): void {
    (new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $pdo);
};
$resetar = static function (): void {
    (new ReflectionProperty(ColaboradorMetadadosElegibilidadeService::class, 'modoCache'))->setValue(null, null);
    ContratoSituacaoService::reiniciarMemoria();
};

$admin = new PDO($dsnSemBanco, $cfg['user'], $cfg['pass'], $opcoes);
$banco = 'rhm_zzcol_' . substr((string)time(), -5) . random_int(10, 99);
$admin->exec("CREATE DATABASE `{$banco}` CHARACTER SET utf8mb4");

try {
    $db = new PDO($dsnSemBanco . ';dbname=' . $banco, $cfg['user'], $cfg['pass'], $opcoes);
    $db->exec("SET time_zone = '+00:00'");
    foreach ($appPdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $tabela) {
        $db->exec("CREATE TABLE `{$tabela}` LIKE `{$bancoApp}`.`{$tabela}`");
    }
    $trocarConexao($db);
    $resetar();

    $hoje = DateHelper::hojeOperacional();
    $dia = static fn(int $d): string => $hoje->modify(($d >= 0 ? '+' : '') . $d . ' days')->format('Y-m-d');

    $gerarCpf = static function (int $semente): string {
        $d = [];
        for ($i = 0; $i < 9; $i++) {
            $d[] = hexdec(md5('zzcol-cpf-' . $semente)[$i]) % 10;
        }
        if (count(array_unique($d)) === 1) {
            $d[0] = ($d[0] + 1) % 10;
        }
        foreach ([10, 11] as $peso0) {
            $soma = 0;
            foreach ($d as $i => $v) {
                $soma += $v * ($peso0 - $i);
            }
            $r = $soma % 11;
            $d[] = $r < 2 ? 0 : 11 - $r;
        }
        return implode('', $d);
    };
    /** @param array<string,mixed> $o */
    $mk = static function (array $o) use ($db): int {
        static $seq = 0;
        $seq++;
        $v = $o + ['emp' => '0001', 'uni' => '0001', 'ctr' => (string)(3000 + $seq), 'cpf' => null, 'admissao' => '2020-01-01',
            'demissao' => null, 'ausente' => 0, 'ausente_desde' => null, 'transf' => null, 'ativo' => null];
        $ativo = $v['ativo'] ?? ($v['demissao'] === null ? 1 : 0);
        $db->prepare(
            'INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, cpf, nascimento, nome,
                empresa, unidade, codigo_setor, setor, cargo, codigo_cargo, admissao, data_inicio_cargo, demissao, motivo_rescisao_codigo, ativo,
                origem_metadados, ausente_na_origem, ausente_desde, data_ultima_transferencia)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $v['emp'] . '-' . $v['uni'] . '-' . $v['ctr'], $v['emp'], $v['uni'], $v['ctr'], 'ZP' . $seq, $v['cpf'], '1990-03-04', 'ZZCOL Pessoa ' . $seq,
            'ZZCOL Empresa', 'ZZCOL Unidade', 'ZCOL1', 'ZZCOL Setor', 'ZZCOL Cargo', 'ZZCG', $v['admissao'], $v['admissao'],
            $v['demissao'], $v['demissao'] === null ? null : '003', $ativo, 'zzcol-teste', $v['ausente'], $v['ausente_desde'], $v['transf'],
        ]);
        return (int)$db->lastInsertId();
    };
    $repo = new ColaboradorMetadadosConsultaRepository($db);

    // Collations de conexão a exercitar (só as que o servidor conhece).
    $collations = [];
    foreach (['utf8mb4_unicode_ci', 'utf8mb4_general_ci', 'utf8mb4_0900_ai_ci'] as $c) {
        $s = $admin->prepare('SELECT COUNT(*) FROM information_schema.COLLATIONS WHERE COLLATION_NAME = ?');
        $s->execute([$c]);
        if ((int)$s->fetchColumn() > 0) {
            $collations[] = $c;
        }
    }
    echo 'Collations de conexão exercitadas: ' . implode(', ', $collations) . "\n";
    $check(count($collations) >= 2, 'Pelo menos duas collations de conexão disponíveis para o teste');

    /** Executa $fn sob a collation de conexão informada (SET NAMES na MESMA conexão usada pelo repositório). */
    $sob = static function (string $collation, callable $fn) use ($db, $resetar) {
        $db->exec("SET NAMES utf8mb4 COLLATE {$collation}");
        $resetar();
        return $fn();
    };

    // ================================================================ FIXTURE (sem exclusões)
    $cpfT = $gerarCpf(1);
    $ativo = $mk(['cpf' => $gerarCpf(2)]);
    $mk(['cpf' => $gerarCpf(3), 'demissao' => $dia(-30)]);                                   // desligado
    $mk(['cpf' => $gerarCpf(4), 'demissao' => $dia(+10), 'ativo' => 1]);                     // desligamento futuro = ativo
    $origemT = $mk(['cpf' => $cpfT, 'ausente' => 1, 'ausente_desde' => $dia(-20) . ' 03:00:00', 'ativo' => 1, 'emp' => '0005', 'uni' => '0005', 'ctr' => '900']); // origem de transferência com ativo=1
    $destinoT = $mk(['cpf' => $cpfT, 'demissao' => $dia(-5), 'emp' => '0002', 'uni' => '0011', 'ctr' => '900', 'transf' => $dia(-25)]); // destino com desligamento efetivado
    $excluido = $mk(['cpf' => $gerarCpf(5)]);                                                // alvo da exclusão analítica (inserida mais abaixo)

    // ================================================================ 0) Sensibilidade do teste: SEM a correção o servidor responde 1267
    echo "\n== Sensibilidade: o conflito 1267 existe sem a correção e não existe com ela ==\n";
    [$exprCorrigida] = ContratoSituacaoService::expressaoSqlSituacao('m', $hoje);
    $check(str_contains($exprCorrigida, 'COLLATE utf8mb4_general_ci') && str_contains($exprCorrigida, 'USING utf8mb4'), 'A expressão traz charset e collation explícitos');
    $exprAntiga = preg_replace('/^\(CONVERT\((.*)\s+USING utf8mb4\) COLLATE utf8mb4_general_ci\)$/s', '($1)', $exprCorrigida);
    $check($exprAntiga !== $exprCorrigida && !str_contains($exprAntiga, 'COLLATE'), 'Reconstrução da expressão ANTERIOR (sem COLLATE) para o controle negativo');
    $n = substr_count($exprCorrigida, '?');
    $conflitoReproduzido = 0;
    foreach ($collations as $col) {
        // Parâmetros "nativos" simulados por literais com introdutor (COERCIBLE, collation padrão do charset) no lugar de cada `?`.
        $paramsSim = array_fill(0, $n, "_utf8mb4'2026-01-01'");
        $injetar = static function (string $expr) use ($paramsSim): string {
            $partes = explode('?', $expr);
            $saida = array_shift($partes);
            foreach ($partes as $i => $resto) {
                $saida .= $paramsSim[$i] . $resto;
            }
            return $saida;
        };
        $sob($col, function () use ($db, $injetar, $exprAntiga, $exprCorrigida, $col, $check, &$conflitoReproduzido): void {
            $consulta = static fn(string $expr): string => 'SELECT COUNT(*) FROM colaboradores_metadados m WHERE ' . $injetar($expr) . " IN (_utf8mb4'Ativo')";
            $antigoFalhou = false;
            try {
                $db->query($consulta($exprAntiga))->fetchColumn();
            } catch (PDOException $e) {
                $antigoFalhou = str_contains($e->getMessage(), '1267');
            }
            if ($antigoFalhou) {
                $conflitoReproduzido++;
            }
            $novoOk = true;
            try {
                $db->query($consulta($exprCorrigida))->fetchColumn();
            } catch (PDOException $e) {
                $novoOk = false;
            }
            $check($novoOk, "[{$col}] Expressão corrigida comparada a literal de outra collation: SEM erro 1267");
        });
    }
    $check($conflitoReproduzido >= 1, "Controle negativo: a expressão ANTERIOR gera 1267 em {$conflitoReproduzido} collation(ões) de conexão (reprodução do incidente)");

    // ================================================================ 1) Consultas reais do repositório sob cada collation
    foreach ($collations as $col) {
        echo "\n== Repositório sob {$col} ==\n";
        $sob($col, function () use ($repo, $check, $col, $resetar, $ativo): void {
            $executivo = $repo->paginateExecutivo(['situacao' => ['ativos']], 1, 20);
            $check($executivo['total'] === 3 && count($executivo['items']) === 3, "[{$col}] 1. paginateExecutivo situação=ativos (COUNT e registros): 3 contratos vigentes (inclui desligamento futuro, exclui origem ausente)");
            $resetar();
            $todos = $repo->paginateExecutivo([], 1, 20);
            $check($todos['total'] === 6 && count($todos['items']) === 6, "[{$col}] 2. paginateExecutivo sem filtros: 6 contratos");
            $resetar();
            $multi = $repo->paginateExecutivo(['situacao' => ['ativos', 'desligados', 'transferidos']], 1, 20);
            $check($multi['total'] === 6, "[{$col}] 3. Filtros múltiplos de situação (ativos+desligados+transferidos): 6");
            $resetar();
            $transf = $repo->paginateExecutivo(['situacao' => ['transferidos']], 1, 20);
            $check($transf['total'] === 1 && $transf['items'][0]['situacao_contratual'] === ContratoSituacaoService::TRANSFERIDO, "[{$col}] 4/6. Transferido = origem com ativo=1 e ausente_na_origem=1");
            $resetar();
            $deslig = $repo->paginateExecutivo(['situacao' => ['desligados']], 1, 20);
            $check($deslig['total'] === 2, "[{$col}] 5/7. Desligados = desligamento passado + destino com desligamento efetivado: 2");
            $resetar();
            $resumo = $repo->summary();
            $check($resumo['contratos'] === 6 && $resumo['ativos'] === 3 && $resumo['desligados'] === 2 && $resumo['transferidos'] === 1, "[{$col}] 8. summary(): contratos/ativos/desligados/transferidos = 6/3/2/1");
            $resetar();
            $exec = $repo->listarExecutivo(['situacao' => ['ativos']]);
            $check(count($exec) === 3, "[{$col}] 9. listarExecutivo(ativos): 3 linhas");
            $resetar();
            $cad = $repo->paginate(['situacao' => ['ativos']], 1, 20);
            $check($cad['total'] === 3 && count($cad['items']) === 3, "[{$col}] 10. Cadastro paginado (ativos): COUNT = registros = 3");
            $resetar();
            $porId = $repo->findById($ativo);
            $check(is_array($porId) && $porId['situacao_contratual'] === ContratoSituacaoService::ATIVO, "[{$col}] findById (detalhe/usuário vinculado): situação ativa");
            $resetar();
            $comEscopo = $repo->paginate(['situacao' => ['ativos']], 1, 20, ['ZCOL1']);
            $check($comEscopo['total'] === 3, "[{$col}] Escopo de gestor (codigo_setor IN) + situação: 3");
        });
    }

    // ================================================================ 2) Exclusões analíticas
    echo "\n== Exclusões analíticas ==\n";
    $db->exec("INSERT INTO colaboradores_metadados_exclusoes_analiticas (codigo_empresa, codigo_unidade, numero_contrato, motivo)
               SELECT codigo_empresa, codigo_unidade, numero_contrato, 'zzcol teste' FROM colaboradores_metadados WHERE id = {$excluido}");
    foreach ($collations as $col) {
        $sob($col, function () use ($repo, $check, $col, $resetar): void {
            $resumo = $repo->summary();
            $check($resumo['contratos'] === 5 && $resumo['ativos'] === 2, "[{$col}] 11. summary() com exclusão analítica: 5 contratos, 2 ativos (6 − 1)");
            $resetar();
            $ex = $repo->paginateExecutivo(['situacao' => ['ativos']], 1, 20);
            $check($ex['total'] === 2, "[{$col}] 11. paginateExecutivo(ativos) com exclusão aplicada: 2 (COUNT e registros)");
        });
    }

    // ================================================================ 3) Mapa de transferências preenchido × vazio
    echo "\n== Mapa de transferências preenchido e vazio ==\n";
    foreach ($collations as $col) {
        $sob($col, function () use ($repo, $check, $col, $db, $resetar, $origemT): void {
            $check(count(ContratoSituacaoService::origensTransferencia()) >= 1, "[{$col}] 12. Mapa de origens PREENCHIDO: expressão com IN (?) de identificadores");
            $r1 = $repo->paginateExecutivo(['situacao' => ['transferidos']], 1, 20);
            $check($r1['total'] === 1, "[{$col}] 12. Transferidos com mapa preenchido: 1");
            // Mapa VAZIO: sem a origem (ativa de fato) não há transferência classificada.
            $db->exec("UPDATE colaboradores_metadados SET ausente_na_origem = 0, ausente_desde = NULL, demissao = NULL, ativo = 1 WHERE id IN (SELECT id FROM (SELECT id FROM colaboradores_metadados WHERE identificador LIKE '0002-0011-900') t)");
            $db->exec("DELETE FROM colaboradores_metadados WHERE identificador = '0002-0011-900'");
            $resetar();
            $vazio = ContratoSituacaoService::origensTransferencia();
            $check($vazio === [], "[{$col}] 12. Mapa de origens VAZIO (sem destino): sem cláusula IN de identificadores");
            $r2 = $repo->paginateExecutivo(['situacao' => ['transferidos', 'ativos']], 1, 20);
            $check(is_int($r2['total']), "[{$col}] 12. Consulta com mapa vazio executa sem 1267");
            // Restaura o destino para a próxima collation.
            $db->exec("INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, cpf, nascimento, nome, empresa, unidade, codigo_setor, setor, cargo, codigo_cargo, admissao, data_inicio_cargo, demissao, motivo_rescisao_codigo, ativo, origem_metadados, ausente_na_origem, data_ultima_transferencia)
                       SELECT '0002-0011-900', '0002', '0011', '900', 'ZPD', cpf, nascimento, 'ZZCOL Destino', empresa, unidade, codigo_setor, setor, cargo, codigo_cargo, admissao, data_inicio_cargo, DATE_SUB(CURDATE(), INTERVAL 5 DAY), '003', 0, origem_metadados, 0, DATE_SUB(CURDATE(), INTERVAL 25 DAY) FROM colaboradores_metadados WHERE id = {$origemT}");
            $db->exec("UPDATE colaboradores_metadados SET ausente_na_origem = 1, ausente_desde = CONCAT(DATE_SUB(CURDATE(), INTERVAL 20 DAY), ' 03:00:00'), ativo = 1 WHERE id = {$origemT}");
            $resetar();
        });
    }
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `{$banco}`");
    $trocarConexao($appPdo);
}

if ($falhas !== []) {
    fwrite(STDERR, "\nFALHAS (" . count($falhas) . "):\n - " . implode("\n - ", $falhas) . "\n");
    exit(1);
}
echo "\nSITUACAO_CONTRATUAL_COLLATION_OK\n";

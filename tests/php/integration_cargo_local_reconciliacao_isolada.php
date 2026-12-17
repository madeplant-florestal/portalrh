<?php

/**
 * Integração — reconciliação futura de um Cargo LOCAL (sem código) autorizado pelo RH quando o cargo oficial chega pelo mecanismo
 * EXISTENTE de sincronização (CatalogoMetadadosSyncService::applyRows, com linhas fictícias — nenhum SQL Server, nenhuma sincronização
 * real). Roda em um BANCO TEMPORÁRIO criado e destruído pelo próprio teste (estrutura copiada do banco corrente, SEM dados), então não
 * usa o catálogo real como fixture e não toca o banco principal. O sincronizador NÃO é alterado: o teste documenta o comportamento atual.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

$dbReal = Database::conn();
$nomeReal = (string)$dbReal->query('SELECT DATABASE()')->fetchColumn();
$temp = 'rhm_reconc_' . substr(md5(uniqid('', true)), 0, 8);
try {
    $dbReal->exec("CREATE DATABASE `{$temp}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
} catch (Throwable $e) {
    echo "SKIP integration_cargo_local_reconciliacao_isolada (sem permissão para criar banco temporário: {$e->getMessage()})\n";
    exit(0);
}
$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if ($cond) {
        echo "  [ok] {$msg}\n";
        return;
    }
    $falhas[] = $msg;
    fwrite(STDERR, "  [FALHOU] {$msg}\n");
};
$prop = new ReflectionProperty(Database::class, 'pdo');
$prop->setAccessible(true);
$cacheAut = new ReflectionProperty(CargoSetorRepository::class, 'autorizacaoDisponivel');
$cacheAut->setAccessible(true);

try {
    // 1) estrutura (sem dados) do banco corrente -> banco temporário; depois só o necessário para o fluxo (permissões/perfis = configuração)
    $cfg = Config::app()['database'];
    $pdo = new PDO(preg_replace('/dbname=[^;]+/', "dbname={$temp}", $cfg['dsn']), $cfg['user'], $cfg['pass'], $cfg['options']);
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    $tabelas = $dbReal->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tabelas as $t) {
        $pdo->exec($dbReal->query("SHOW CREATE TABLE `{$t}`")->fetch(PDO::FETCH_NUM)[1]);
    }
    foreach (['permissoes', 'perfil_permissoes', 'perfis', 'perfis_permissoes', 'usuario_permissoes_catalogo'] as $cfgTabela) {
        if (in_array($cfgTabela, $tabelas, true)) {
            $pdo->exec("INSERT INTO `{$temp}`.`{$cfgTabela}` SELECT * FROM `{$nomeReal}`.`{$cfgTabela}`");
        }
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    $prop->setValue(null, $pdo);
    $cacheAut->setValue(null, null);
    $check((string)Database::conn()->query('SELECT DATABASE()')->fetchColumn() === $temp, 'o teste opera SOMENTE no banco temporário');
    $check((int)$pdo->query('SELECT COUNT(*) FROM cargos')->fetchColumn() === 0, 'o catálogo real não é usado: o banco temporário começa sem cargos');

    $mk = 'ZZR' . strtoupper(substr(md5(uniqid('', true)), 0, 6));
    $ip = '127.0.0.1';
    $user = static function (string $tag, string $role) use ($mk): int {
        $id = User::create("ZZR {$tag}", strtolower("{$mk}.{$tag}") . '@teste.local', password_hash('Senha-Forte-123!', PASSWORD_BCRYPT), $role);
        User::setActiveStatus($id, true);
        return $id;
    };
    $rh = $user('rh', 'rh');
    $admin = $user('admin', 'admin');
    $gestor = $user('gestor', 'gestor');
    $pdo->prepare('UPDATE usuarios SET permissoes_herdadas = 1, aprovador_usuario_id = ? WHERE id = ?')->execute([$rh, $gestor]);
    $setor = static function (string $nome, int $n) use ($pdo, $mk): int {
        $pdo->prepare('INSERT INTO setores (codigo_setor, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
            ->execute(["ZR{$n}" . substr($mk, -3), "{$nome} {$mk}", "{$nome} {$mk}", strtolower("{$mk}-s{$n}"), 'RHMADEPLANT']);
        return (int)$pdo->lastInsertId();
    };
    $financeiro = $setor('FINANCEIRO', 1);
    $administrativo = $setor('ADMINISTRATIVO', 2);
    foreach ([$financeiro, $administrativo] as $s) {
        $pdo->prepare('INSERT INTO usuario_setores_gerenciados (usuario_id, setor_id) VALUES (?, ?)')->execute([$gestor, $s]);
    }
    $jornada = CadastroOrganizacional::create('jornadas_trabalho', ['nome' => "ZZR JORNADA {$mk}", 'ativo' => 1]);
    $servico = new CargoSetorService();
    $contar = static fn(string $sql, array $p = []): int => (function () use ($pdo, $sql, $p): int {
        $st = $pdo->prepare($sql);
        $st->execute($p);
        return (int)$st->fetchColumn();
    })();
    $cd = static fn(string $n): string => substr($mk, -6) . $n; // codigo_cargo é varchar(8)
    $sync = new CatalogoMetadadosSyncService('cargos');
    $linha = static fn(string $codigo, string $descricao, string $situacao = 'A'): array => ['codigo' => $codigo, 'descricao_oficial' => $descricao, 'situacao_oficial' => $situacao];

    echo "A. Correspondência única pelo nome normalizado\n";
    $nomeLocal = "Coordenador Financeiro {$mk}";
    $cargoId = $servico->criarCargoComSetores(['nome' => $nomeLocal, 'slug' => '', 'ativo' => 1], [$financeiro, $administrativo], $rh, $ip);
    $inativoId = $servico->criarCargoComSetores(['nome' => "Auxiliar Antigo {$mk}", 'slug' => '', 'ativo' => 0], [], $rh, $ip);
    $payload = [
        'setor_id' => $financeiro, 'cargo_id' => $cargoId, 'quantidade_vagas' => 1, 'tipo_vaga' => 'nova_posicao', 'tipo_contratacao' => 'pj',
        'salario_previsto' => 'R$ 5.000,00', 'previsto_orcamento' => '1', 'jornada_trabalho_id' => $jornada, 'escolaridade_minima' => 'medio',
        'nivel_responsabilidade' => 'operacional', 'urgencia' => 'media', 'data_prevista_inicio' => date('d/m/Y', strtotime('+30 days')),
        'entregas_esperadas' => str_repeat('Entrega detalhada da funcao com mais de cem caracteres para passar na validacao. ', 2),
        'solicitante_usuario_id' => (string)$gestor,
    ];
    // centro de custo fictício explícito (o seed automático só roda com a tabela vazia e ocorreria DENTRO do create())
    $pdo->prepare('INSERT INTO centros_custo (setor_id, codigo, nome, ativo) VALUES (?,?,?,1)')->execute([$financeiro, 'ZR' . substr($mk, -5), "CC FICTICIO {$mk}"]);
    $payload['centro_custo_id'] = (string)$pdo->lastInsertId();
    $solId = SolicitacaoVaga::create($payload, $admin, $ip);
    $check($solId > 0 && $contar('SELECT cargo_id FROM solicitacoes_vaga WHERE id = ?', [$solId]) === $cargoId, '1-3. cargo local criado, aprovado em 2 setores e usado numa solicitação');
    SolicitacaoVaga::approve($solId, 'lider_imediato', $rh, true, true, 'aprovado', 'ok', $ip);
    SolicitacaoVaga::approve($solId, 'rh', $rh, true, true, 'aprovado', 'ok', $ip);
    $rasc = (new SolicitacaoVagaPublicacaoService())->gerarRascunho($solId, $rh, $ip);
    $vagaId = $contar('SELECT id FROM vagas WHERE solicitacao_vaga_id = ?', [$solId]);
    $check(($rasc['ok'] ?? false) && $vagaId > 0, '4. vaga gerada a partir da solicitação com cargo local');
    $histAntes = $contar('SELECT COUNT(*) FROM cargo_setores_historico WHERE cargo_id = ?', [$cargoId]);
    $antes = $pdo->query("SELECT nome, slug, ativo, codigo_cargo FROM cargos WHERE id = {$cargoId}")->fetch(PDO::FETCH_ASSOC);
    $check($antes['codigo_cargo'] === null && $histAntes === 2, 'antes da sincronização: sem código oficial e 2 registros de autorização no histórico');

    $r = $sync->applyRows([$linha($cd('01'), "COORDENADOR FINANCEIRO {$mk}"), $linha($cd('02'), "AUXILIAR ANTIGO {$mk}", 'D')], 'TESTE-FICTICIO');
    $depois = $pdo->query("SELECT id, nome, slug, ativo, codigo_cargo, descricao_oficial, situacao_metadados FROM cargos WHERE id = {$cargoId}")->fetch(PDO::FETCH_ASSOC);
    $check($r['adopted'] === 2 && $r['inserted'] === 0 && $r['errors'] === 0, '5-6. o cargo oficial entra e é ADOTADO por correspondência única (nenhum registro novo inserido)');
    $check((int)$depois['id'] === $cargoId && $depois['codigo_cargo'] === $cd('01') && $depois['descricao_oficial'] === "COORDENADOR FINANCEIRO {$mk}", 'ID local preservado e código oficial correto atribuído');
    $check($depois['nome'] === $antes['nome'] && $depois['slug'] === $antes['slug'] && (int)$depois['ativo'] === 1, 'nome, slug e ativo preservados (a sincronização não altera ativo)');
    $check($contar("SELECT COUNT(*) FROM cargo_setores WHERE cargo_id = ? AND status = 'aprovado' AND decidido_por_usuario_id = ? AND decidido_em IS NOT NULL AND origem = 'manual'", [$cargoId, $rh]) === 2, 'os 2 vínculos aprovados (decisor, data, origem manual) foram preservados');
    $check($contar('SELECT COUNT(*) FROM cargo_setores_historico WHERE cargo_id = ?', [$cargoId]) === $histAntes, 'o histórico de autorização foi preservado (sem linhas novas nem perdidas)');
    $check($contar('SELECT cargo_id FROM solicitacoes_vaga WHERE id = ?', [$solId]) === $cargoId && $contar('SELECT COUNT(*) FROM vagas WHERE id = ? AND solicitacao_vaga_id = ?', [$vagaId, $solId]) === 1, 'a solicitação e a vaga existentes continuam apontando para o mesmo cargo');
    $check($contar("SELECT COUNT(*) FROM cargos WHERE UPPER(nome) LIKE ? OR descricao_oficial = ?", ["%COORDENADOR FINANCEIRO {$mk}%", "COORDENADOR FINANCEIRO {$mk}"]) === 1, 'sem duplicidade: um único cargo "COORDENADOR FINANCEIRO"');
    $inativo = $pdo->query("SELECT ativo, codigo_cargo, situacao_metadados FROM cargos WHERE id = {$inativoId}")->fetch(PDO::FETCH_ASSOC);
    $check((int)$inativo['ativo'] === 0 && $inativo['codigo_cargo'] === $cd('02') && $inativo['situacao_metadados'] === 'D', 'cargo local inativo é adotado e CONTINUA inativo (a situação oficial fica só em situacao_metadados)');
    $ids = array_column((new CargoSetorMetadadosRepository())->cargosPorSetor($financeiro), 'id');
    $check(in_array($cargoId, $ids, true) && count(array_keys($ids, $cargoId, true)) === 1 && !in_array($inativoId, $ids, true), 'após a adoção o cargo segue elegível UMA vez (agora oficial com autorização) e o inativo segue bloqueado');
    $http = (new VagaCargoService())->opcoes();
    $check(isset($http[$cargoId]) && !isset($http[$inativoId]), 'cadastro direto: o cargo agora oficial passa para o catálogo oficial; o inativo não');

    echo "A2. Reprocessamento do mesmo payload (idempotência)\n";
    $total = $contar('SELECT COUNT(*) FROM cargos');
    $r2 = $sync->applyRows([$linha($cd('01'), "COORDENADOR FINANCEIRO {$mk}"), $linha($cd('02'), "AUXILIAR ANTIGO {$mk}", 'D')], 'TESTE-FICTICIO');
    $check($r2['unchanged'] === 2 && $r2['adopted'] === 0 && $r2['inserted'] === 0 && $r2['updated'] === 0 && $contar('SELECT COUNT(*) FROM cargos') === $total, 'reprocessar o mesmo payload não altera nem duplica nada');

    echo "B. Nome oficial diferente (sem correspondência)\n";
    $localDif = $servico->criarCargoComSetores(['nome' => "Analista Fin {$mk}", 'slug' => '', 'ativo' => 1], [$financeiro], $rh, $ip);
    $r3 = $sync->applyRows([$linha($cd('03'), "ANALISTA FINANCEIRO SENIOR {$mk}")], 'TESTE-FICTICIO');
    $novoId = $contar('SELECT id FROM cargos WHERE codigo_cargo = ?', [$cd('03')]);
    $check($r3['inserted'] === 1 && $r3['adopted'] === 0 && $novoId > 0 && $novoId !== $localDif, 'nome diferente: NÃO adota por semelhança — insere o oficial como registro novo');
    $check($contar('SELECT COUNT(*) FROM cargos WHERE id = ? AND codigo_cargo IS NULL', [$localDif]) === 1 && $contar("SELECT COUNT(*) FROM cargo_setores WHERE cargo_id = ? AND status = 'aprovado'", [$localDif]) === 1 && $contar('SELECT COUNT(*) FROM cargo_setores WHERE cargo_id = ?', [$novoId]) === 0, 'o local segue sem código com o vínculo aprovado dele; o oficial novo NÃO herda vínculos (risco de duplicata documentado)');
    $check(count(array_filter($r3['avisos'], static fn($a) => str_contains($a, "Analista Fin {$mk}"))) === 1, 'o local sem correspondência é reportado em `avisos` para decisão manual');

    echo "C. Correspondência ambígua\n";
    $amb1 = $servico->criarCargoComSetores(['nome' => "Tecnico Ambiguo {$mk}", 'slug' => '', 'ativo' => 1], [$financeiro], $rh, $ip);
    $amb2 = $servico->criarCargoComSetores(['nome' => "Técnico  Ambíguo {$mk}", 'slug' => '', 'ativo' => 1], [$administrativo], $rh, $ip);
    $r4 = $sync->applyRows([$linha($cd('04'), "TECNICO AMBIGUO {$mk}")], 'TESTE-FICTICIO');
    $check($r4['inserted'] === 1 && $r4['adopted'] === 0 && $contar('SELECT COUNT(*) FROM cargos WHERE id IN (?, ?) AND codigo_cargo IS NULL', [$amb1, $amb2]) === 2, 'ambígua (2 locais com o mesmo nome normalizado): nenhum é adotado; o oficial entra como novo');
    $check(count(array_filter($r4['avisos'], static fn($a) => str_contains($a, 'adoção ambígua'))) === 1, 'a ambiguidade é avisada');

    echo "D. Código oficial já usado por outro registro\n";
    $outroLocal = $servico->criarCargoComSetores(['nome' => "Descricao Nova {$mk}", 'slug' => '', 'ativo' => 1], [], $rh, $ip);
    $r5 = $sync->applyRows([$linha($cd('01'), "DESCRICAO NOVA {$mk}")], 'TESTE-FICTICIO');
    $check($contar('SELECT COUNT(*) FROM cargos WHERE codigo_cargo = ?', [$cd('01')]) === 1 && $contar('SELECT id FROM cargos WHERE codigo_cargo = ?', [$cd('01')]) === $cargoId, 'código já em uso: continua com UM só registro (o original); ninguém "rouba" o código');
    $check($r5['updated'] === 1 && $r5['adopted'] === 0 && $r5['inserted'] === 0 && $contar('SELECT COUNT(*) FROM cargos WHERE id = ? AND codigo_cargo IS NULL', [$outroLocal]) === 1, 'o código existente só atualiza a descrição oficial do dono; o local com o nome novo NÃO é adotado');
    $check($contar("SELECT COUNT(*) FROM cargo_setores WHERE cargo_id = ? AND status = 'aprovado'", [$cargoId]) === 2, 'mesmo assim, os vínculos do dono do código seguem intactos');

    if ($falhas !== []) {
        throw new RuntimeException(count($falhas) . ' verificação(ões) falharam.');
    }
    echo "\nCARGO_LOCAL_RECONCILIACAO_ISOLADA_OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\nFALHA: " . $e->getMessage() . "\n");
    $exit = 1;
} finally {
    $prop->setValue(null, $dbReal);
    $cacheAut->setValue(null, null);
    $dbReal->exec("DROP DATABASE IF EXISTS `{$temp}`");
}
exit($exit ?? 0);

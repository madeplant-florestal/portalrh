<?php

/**
 * Integração — P0 (2026-12-14): matriz Cargo x Setor. Só libera solicitação o vínculo oficial (METADADOS) ou o complementar APROVADO pelo
 * RH/Admin; legado, rejeitado e revogado não. Vínculos criados pelo MESMO serviço da tela e conferidos nos endpoints reais. Fixtures ZZCS.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

SchemaManager::ensure();
SolicitacaoVaga::ensureSchema();
$pdo = Database::conn();
if (!Autoridade::gestorDisponivel() || !Authorization::schemaSuportaHeranca() || !CargoSetorRepository::autorizacaoDisponivel()) {
    echo "SKIP integration_solicitacao_cargo_setor (perfil gestor ou migrations 2026-12-11/2026-12-14 indisponíveis)\n";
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
$mk = 'zzcs' . substr(md5(uniqid('', true)), 0, 8);
$criados = ['setores' => [], 'cargos' => [], 'usuarios' => [], 'jornadas' => []];

$http = static function (int $userId, string $role, string $controller, string $metodo, array $post = [], array $args = []): array {
    $proc = proc_open(
        [PHP_BINARY, __DIR__ . '/fixture_requisicao_http.php', (string)$userId, $role, '0', $controller, $metodo, '', json_encode($args), $post === [] ? '' : json_encode($post)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $saida = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    $status = 0;
    if (preg_match('/@@STATUS=(\d+)@@\s*$/', $saida, $m)) {
        $status = (int)$m[1];
    }
    return [$status, $saida];
};

try {
    $setor = static function (string $nome) use ($pdo, $mk, &$criados): int {
        $n = count($criados['setores']);
        $pdo->prepare('INSERT INTO setores (codigo_setor, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
            ->execute(["S{$n}" . substr($mk, -6), "{$nome} {$mk}", "{$nome} {$mk}", "{$mk}-s{$n}", 'RHMADEPLANT']);
        return $criados['setores'][] = (int)$pdo->lastInsertId();
    };
    $cargo = static function (string $nome, bool $ativo = true, bool $oficial = true) use ($pdo, $mk, &$criados): int {
        $n = count($criados['cargos']);
        $pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,?,?)')
            ->execute([$oficial ? "C{$n}" . substr($mk, -4) : null, "{$nome} {$mk}", $oficial ? "{$nome} {$mk}" : null, "{$mk}-c{$n}", $ativo ? 1 : 0, $oficial ? 'RHMADEPLANT' : null]);
        return $criados['cargos'][] = (int)$pdo->lastInsertId();
    };
    $manutencao = $setor('MANUTENÇÃO');
    $prospecta = $setor('MANUTENÇÃO PROSPECTA');
    $vazio = $setor('SEM CARGOS');
    $alheio = $setor('ALHEIO');

    $supervisor = $cargo('SUPERVISOR DE MANUTENCAO');
    $simples = $cargo('MECANICO');
    $nosDois = $cargo('LUBRIFICADOR');
    $inativo = $cargo('INATIVO', false);
    $semVinculo = $cargo('SEM VINCULO');
    $legado = $cargo('LEGADO SEM CODIGO', true, false); // cadastro local (sem código) COM autorização explícita do RH: passa a ser elegível
    $localSemAutorizacao = $cargo('LOCAL SEM AUTORIZACAO', true, false); // cadastro local SEM autorização: continua bloqueado
    $doAlheio = $cargo('DO ALHEIO');

    // vínculos pelo mesmo caminho da tela "Cargos > Editar > Vincular setores"
    $servico = new CargoSetorService();
    $servico->vincularSetoresAoCargo($supervisor, [$manutencao, $prospecta]);
    $servico->vincularSetoresAoCargo($simples, [$manutencao]);
    $servico->vincularSetoresAoCargo($nosDois, [$manutencao]);
    $servico->vincularSetoresAoCargo($inativo, [$manutencao]);
    $servico->vincularSetoresAoCargo($legado, [$manutencao]);
    $servico->vincularSetoresAoCargo($doAlheio, [$alheio]);
    $oficial = $pdo->prepare('INSERT INTO cargo_setores_metadados (cargo_id, setor_id, origem_metadados, sincronizado_em) VALUES (?,?,?,NOW())');
    $oficial->execute([$nosDois, $manutencao, 'RHCONTRATOS']); // mesmo par nas DUAS origens
    $oficial->execute([$nosDois, $prospecta, 'RHCONTRATOS']); // só oficial

    $jornada = $criados['jornadas'][] = CadastroOrganizacional::create('jornadas_trabalho', ['nome' => 'ZZCS JORNADA ' . $mk, 'ativo' => 1]);
    $user = static function (string $tag, string $role) use ($mk, &$criados): int {
        $id = User::create("ZZCS {$tag}", "{$mk}.{$tag}@teste.local", password_hash('Senha-Forte-123!', PASSWORD_BCRYPT), $role);
        User::setActiveStatus($id, true);
        return $criados['usuarios'][] = $id;
    };
    $admin = $user('admin', 'admin');
    $rh = $user('rh', 'rh');
    $gestorDe = static function (string $tag, array $setores) use ($user, $pdo, $rh): int {
        $id = $user($tag, 'gestor');
        $pdo->prepare('UPDATE usuarios SET permissoes_herdadas = 1, aprovador_usuario_id = ? WHERE id = ?')->execute([$rh, $id]);
        foreach ($setores as $s) {
            $pdo->prepare('INSERT INTO usuario_setores_gerenciados (usuario_id, setor_id) VALUES (?, ?)')->execute([$id, $s]);
        }
        return $id;
    };
    $g1 = $gestorDe('g1', [$manutencao]);
    $g2 = $gestorDe('g2', [$manutencao, $prospecta]);
    $gv = $gestorDe('gv', [$vazio]);

    $ids = static function (int $usuario, int $setorId): array {
        $c = SolicitacaoVaga::contextoOrganizacionalSolicitante($usuario);
        $r = array_column($c['cargos_por_setor'][$setorId] ?? [], 'id');
        sort($r);
        return $r;
    };
    $esperado = static function (int ...$v): array {
        sort($v);
        return $v;
    };

    echo "1. Lista de cargos\n";
    $check($ids($g1, $manutencao) === $esperado($supervisor, $simples, $nosDois, $legado), 'um setor: ativos vinculados (manual e/ou oficial, inclusive cargo local sem código AUTORIZADO), sem inativo, sem vínculo, sem cargo local não autorizado, sem duplicidade');
    $check($ids($g2, $prospecta) === $esperado($supervisor, $nosDois), 'vários setores: cada setor com os seus cargos; cargo em dois setores aparece nos dois');
    $check($ids($g1, $prospecta) === [] && $ids($g1, $alheio) === [], 'setor não gerenciado não é oferecido');
    $check($ids($gv, $vazio) === [], 'setor sem cargos: lista vazia');
    [$s, $html] = $http($g1, 'gestor', 'AdminSolicitacoesVagaController', 'create');
    $check($s === 200 && str_contains($html, "SUPERVISOR DE MANUTENCAO {$mk}"), 'CASO REAL: o formulário do Gestor de MANUTENÇÃO oferece SUPERVISOR DE MANUTENCAO');
    $check(!str_contains($html, "INATIVO {$mk}") && !str_contains($html, "DO ALHEIO {$mk}"), 'formulário sem cargo inativo nem de setor alheio');
    [$s, $json] = $http($admin, 'admin', 'AdminSolicitacoesVagaController', 'solicitanteContexto', [], [(string)$g2]);
    $check($s === 200 && str_contains($json, "SUPERVISOR DE MANUTENCAO {$mk}"), 'Admin em nome do Gestor (endpoint AJAX): mesmo conjunto');

    echo "2. Validação no backend\n";
    $payload = static fn(int $setorId, int $cargoId): array => [
        'setor_id' => $setorId, 'cargo_id' => $cargoId, 'quantidade_vagas' => 1, 'tipo_vaga' => 'nova_posicao', 'tipo_contratacao' => 'pj',
        'salario_previsto' => 'R$ 5.000,00', 'previsto_orcamento' => '1', 'jornada_trabalho_id' => $jornada, 'escolaridade_minima' => 'medio',
        'nivel_responsabilidade' => 'operacional', 'urgencia' => 'media', 'data_prevista_inicio' => date('d/m/Y', strtotime('+30 days')),
        'entregas_esperadas' => str_repeat('Entrega detalhada da funcao com mais de cem caracteres para passar na validacao. ', 2),
    ];
    $total = static function (int $u) use ($pdo): int {
        $st = $pdo->prepare('SELECT COUNT(*) FROM solicitacoes_vaga WHERE solicitante_usuario_id = ?');
        $st->execute([$u]);
        return (int)$st->fetchColumn();
    };
    foreach (['inativo' => [$manutencao, $inativo], 'sem vínculo' => [$manutencao, $semVinculo], 'local sem código e sem autorização' => [$manutencao, $localSemAutorizacao], 'de outro setor' => [$manutencao, $doAlheio], 'setor não autorizado (ignorado: vale o gerenciado)' => [$alheio, $doAlheio]] as $rotulo => [$st, $cg]) {
        $http($g1, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($st, $cg));
        $check($total($g1) === 0, "POST manipulado recusado: cargo {$rotulo}");
    }
    $http($g2, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($alheio, $doAlheio));
    $check($total($g2) === 0, 'vários setores: POST com setor não autorizado é recusado');
    $http($g1, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($manutencao, $supervisor));
    $check($total($g1) === 1, 'CASO REAL: solicitação de SUPERVISOR DE MANUTENCAO criada pelo Gestor');
    $st = $pdo->prepare('SELECT setor_id, cargo_id, status_fluxo, lider_imediato_usuario_id FROM solicitacoes_vaga WHERE solicitante_usuario_id = ?');
    $st->execute([$g1]);
    $sol = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $check((int)($sol['setor_id'] ?? 0) === $manutencao && (int)($sol['cargo_id'] ?? 0) === $supervisor && ($sol['status_fluxo'] ?? '') === 'pendente_lider' && (int)($sol['lider_imediato_usuario_id'] ?? 0) === $rh, 'setor/cargo gravados e fluxo de aprovação inalterado');
    $http($admin, 'admin', 'AdminSolicitacoesVagaController', 'store', $payload($prospecta, $supervisor) + ['solicitante_usuario_id' => (string)$g2]);
    $check($total($g2) === 1, 'Admin cria em nome do Gestor no segundo setor');
    foreach ([[$admin, 'admin'], [$rh, 'rh']] as [$u, $role]) {
        [$s, $html] = $http($u, $role, 'AdminSolicitacoesVagaController', 'create');
        $check($s === 200, "{$role}: formulário abre");
    }

    echo "3. Vínculos legados (planilha/rotina antiga) não liberam nada\n";
    $contabilidade = $setor('CONTABILIDADE');
    $contador = $cargo('CONTADOR');
    $motorista = $cargo('MOTORISTA DE CARRETA');
    $soldador = $cargo('SOLDADOR');
    $legadoInsert = $pdo->prepare('INSERT IGNORE INTO cargo_setores (cargo_id, setor_id) VALUES (?, ?)'); // exatamente como as cargas antigas
    foreach ([$contador, $motorista, $soldador] as $c) {
        $legadoInsert->execute([$c, $contabilidade]);
    }
    $gc = $gestorDe('gc', [$contabilidade]);
    $gn = $gestorDe('gn', []);
    $statusDe = static function (int $c, int $s) use ($pdo): ?string {
        $st = $pdo->prepare('SELECT status FROM cargo_setores WHERE cargo_id = ? AND setor_id = ?');
        $st->execute([$c, $s]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    };
    $prontoComCargos = static fn(int $u): bool => array_column(GestorProntidaoService::avaliar(User::findById($u)), 'ok', 'chave')['cargos'];
    $check($statusDe($motorista, $contabilidade) === 'pendente', 'INSERT sem decisão fica pendente');
    $check($ids($gc, $contabilidade) === [], 'CASO CONTABILIDADE: nenhum cargo legado é oferecido');
    $check(!$prontoComCargos($gc), 'checklist de prontidão não conta vínculo pendente');
    $http($gc, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($contabilidade, $motorista));
    $check($total($gc) === 0, 'POST com cargo de vínculo pendente é recusado');
    $servico->vincularCargosAoSetor($contabilidade, [$contador], $rh);
    $check($ids($gc, $contabilidade) === [$contador], 'aprovar um vínculo libera só ele');
    $check($prontoComCargos($gc), 'checklist passa a contar o vínculo aprovado');
    $check($ids($gn, $contabilidade) === [] && !$prontoComCargos($gn), 'Gestor sem setor gerenciado não recebe cargos');

    echo "4. Rejeição, revogação e reimportação\n";
    $servico->desvincularCargoSetor($motorista, $contabilidade, $rh, 'vínculo da planilha antiga');
    $servico->desvincularCargoSetor($supervisor, $manutencao, $rh);
    $check($statusDe($motorista, $contabilidade) === 'rejeitado' && $statusDe($supervisor, $manutencao) === 'revogado', 'pendente vira rejeitado; aprovado vira revogado; a linha permanece');
    $check(!in_array($supervisor, $ids($g1, $manutencao), true) && !in_array($motorista, $ids($gc, $contabilidade), true), 'rejeitado e revogado não são oferecidos');
    $antes = $total($g1);
    $http($g1, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($manutencao, $supervisor));
    $check($total($g1) === $antes, 'POST com vínculo revogado é recusado');
    // reimportação: repete as cargas antigas e a rotina de schema, com um colaborador legado no par
    $legadoInsert->execute([$motorista, $contabilidade]);
    $legadoInsert->execute([$supervisor, $manutencao]);
    $pdo->prepare("INSERT INTO colaboradores (nome, slug, setor_id, cargo_id, ativo) VALUES (?, ?, ?, ?, 1)")->execute(["ZZCS COLAB {$mk}", "{$mk}-colab", $alheio, $simples]);
    $criados['colaboradores'][] = (int)$pdo->lastInsertId();
    SolicitacaoVaga::ensureSchema();
    $check($statusDe($motorista, $contabilidade) === 'rejeitado' && $statusDe($supervisor, $manutencao) === 'revogado', 'reimportar não reativa decisão do RH');
    $check($statusDe($simples, $alheio) === null, 'a rotina de colaboradores legados não cria mais vínculo');
    $servico->vincularCargoSetor($supervisor, $manutencao, $rh);
    $check(in_array($supervisor, $ids($g1, $manutencao), true), 'RH pode reaprovar');
    $st = $pdo->prepare('SELECT acao, status_anterior, status_novo, usuario_id, justificativa FROM cargo_setores_historico WHERE cargo_id = ? AND setor_id = ? ORDER BY id');
    $st->execute([$motorista, $contabilidade]);
    $h = $st->fetchAll(PDO::FETCH_ASSOC);
    $check(count($h) === 1 && $h[0]['acao'] === 'rejeitar' && $h[0]['status_anterior'] === 'pendente' && (int)$h[0]['usuario_id'] === $rh && $h[0]['justificativa'] === 'vínculo da planilha antiga', 'histórico: ação, estados, responsável e justificativa');

    echo "5. Admin/RH e telas administrativas\n";
    $semOficial = (new CargoSetorMetadadosRepository())->setoresSemMatrizOficial([$contabilidade, $prospecta]);
    $check($semOficial === [$contabilidade], 'setor só com vínculo complementar conta como sem matriz oficial');
    $http($admin, 'admin', 'AdminSolicitacoesVagaController', 'store', $payload($contabilidade, $soldador) + ['solicitante_usuario_id' => (string)$gc]);
    $check($total($gc) === 1, 'Admin mantém o fallback (cargo oficial qualquer) em setor sem matriz do METADADOS');
    $http($admin, 'admin', 'AdminSolicitacoesVagaController', 'store', $payload($prospecta, $soldador) + ['solicitante_usuario_id' => (string)$g2]);
    $check($total($g2) === 1, 'em setor com matriz oficial, Admin continua restrito a ela');
    $antes = $total($gc);
    $http($gc, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($contabilidade, $soldador));
    $check($total($gc) === $antes, 'o fallback não vale para o Gestor');
    [$s, $html] = $http($rh, 'rh', 'AdminSetoresController', 'edit', [], [(string)$contabilidade]);
    $check($s === 200 && str_contains($html, 'Pendente de revisão') && str_contains($html, 'Rejeitado') && str_contains($html, 'Autorizado pelo RH') && str_contains($html, '1 liberado(s) na solicitação · 1 pendente(s)'), 'tela do Setor mostra situação e total liberado pela mesma regra');
    $check(str_contains($html, "/admin/setores/{$contabilidade}/cargos/vincular") && str_contains($html, "/admin/setores/{$contabilidade}/cargos/{$contador}/desvincular") && str_contains($html, 'name="cargo_ids[]"'), 'ações e campos dos vínculos preservados (agora no partial)');
    [$s, $html] = $http($rh, 'rh', 'AdminCargosController', 'edit', [], [(string)$supervisor]);
    $check($s === 200 && str_contains($html, 'Autorizado pelo RH') && str_contains($html, 'Histórico de decisões'), 'tela do Cargo mostra situação e histórico');
    $lista = (new SetorRepository())->paginateAdmin(['q' => $mk], 1, 50)['items'];
    $porId = array_column($lista, null, 'id');
    $check((int)($porId[$contabilidade]['cargos_vinculados'] ?? -1) === 1 && (int)($porId[$contabilidade]['vinculos_pendentes'] ?? -1) === 1, 'lista de Setores: contador pela mesma regra e pendências a revisar');
    $decidir = static function (int $u, string $role, array $post) use ($http, $contabilidade): void {
        $http($u, $role, 'AdminCargoSetoresController', 'storeBySetor', $post, [(string)$contabilidade]);
    };
    $decidir($gc, 'gestor', ['cargo_ids' => [$soldador]]);
    $check($statusDe($soldador, $contabilidade) === 'pendente', 'Gestor não aprova vínculo (mesmo com CSRF válido)');
    $decidir($rh, 'rh', ['cargo_ids' => [$soldador], 'csrf' => 'invalido']);
    $check($statusDe($soldador, $contabilidade) === 'pendente', 'CSRF inválido não aprova');
    $decidir($rh, 'rh', ['cargo_ids' => [$soldador]]);
    $check($statusDe($soldador, $contabilidade) === 'aprovado', 'RH aprova pela tela');

    echo "6. Aprovação da solicitação\n";
    $st = $pdo->prepare('SELECT id FROM solicitacoes_vaga WHERE solicitante_usuario_id = ? ORDER BY id LIMIT 1');
    $st->execute([$g1]);
    $solId = (int)$st->fetchColumn();
    $http($rh, 'rh', 'AdminSolicitacoesVagaController', 'approveLeader', ['decision' => 'aprovado'], [(string)$solId]);
    $st = $pdo->prepare('SELECT status_fluxo FROM solicitacoes_vaga WHERE id = ?');
    $st->execute([$solId]);
    $check($st->fetchColumn() === 'pendente_rh', 'líder aprova e a solicitação segue para o RH');

    if ($falhas !== []) {
        throw new RuntimeException(count($falhas) . ' verificação(ões) falharam.');
    }
    echo "\nSOLICITACAO_CARGO_SETOR_OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\nFALHA: " . $e->getMessage() . "\n");
    $exit = 1;
} finally {
    foreach ($criados['usuarios'] as $u) {
        $st = $pdo->prepare('SELECT id FROM solicitacoes_vaga WHERE solicitante_usuario_id = ?');
        $st->execute([$u]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            foreach (['solicitacao_vaga_aprovacoes', 'solicitacao_vaga_beneficios', 'solicitacao_vaga_competencias', 'solicitacao_vaga_auditoria'] as $t) {
                $pdo->prepare("DELETE FROM {$t} WHERE solicitacao_id = ?")->execute([$sid]);
            }
            $pdo->prepare('DELETE FROM solicitacoes_vaga WHERE id = ?')->execute([$sid]);
        }
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE target_usuario_id = ? OR actor_usuario_id = ?')->execute([$u, $u]);
        $pdo->prepare('UPDATE usuarios SET aprovador_usuario_id = NULL WHERE aprovador_usuario_id = ?')->execute([$u]);
    }
    foreach ($criados['colaboradores'] ?? [] as $id) {
        $pdo->prepare('DELETE FROM colaboradores WHERE id = ?')->execute([$id]);
    }
    foreach ($criados['setores'] as $id) {
        $pdo->prepare('DELETE FROM cargo_setores_historico WHERE setor_id = ?')->execute([$id]);
    }
    foreach (['usuarios', 'cargos', 'setores'] as $t) {
        foreach ($criados[$t] as $id) {
            $pdo->prepare("DELETE FROM {$t} WHERE id = ?")->execute([$id]);
        }
    }
    foreach ($criados['jornadas'] as $id) {
        $pdo->prepare('DELETE FROM jornadas_trabalho WHERE id = ?')->execute([$id]);
    }
}
exit($exit ?? 0);

<?php

/**
 * Integração — a autorização Cargo × Setor de um cargo LOCAL precisa estar vigente quando a vaga passa de não publicada para publicada/ativa
 * (botão Publicar de rascunho de solicitação, edição direta com Ativo, reativação). Revogação posterior NÃO derruba vaga já publicada, não apaga
 * candidaturas nem histórico; cargo oficial e vaga sem cargo seguem como antes; recusa não deixa rastro (status, publicada_em, auditoria, webhook).
 * Sem chamadas externas (o teste nunca passa pelo envio público de candidatura). Fixtures ZZPA.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

SchemaManager::ensure();
SolicitacaoVaga::ensureSchema();
$pdo = Database::conn();
if (!Autoridade::gestorDisponivel() || !CargoSetorRepository::autorizacaoDisponivel() || !VagaCargoService::schemaSuportaCargo() || !VagaSetorService::schemaSuportaSetor()) {
    echo "SKIP integration_vaga_publicacao_autorizacao (migrations de gestor/cargo/setor da vaga indisponíveis)\n";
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
$mk = 'zzpa' . substr(md5(uniqid('', true)), 0, 8);
$criados = ['setores' => [], 'cargos' => [], 'usuarios' => [], 'centros' => [], 'solicitacoes' => []];
$ip = '127.0.0.1';
$MSG = 'o cargo não está mais autorizado para o setor selecionado';

$http = static function (int $userId, string $role, string $controller, string $metodo, array $post = [], array $args = []): array {
    $proc = proc_open(
        [PHP_BINARY, __DIR__ . '/fixture_requisicao_http.php', (string)$userId, $role, '0', $controller, $metodo, '', json_encode($args), $post === [] ? '' : json_encode($post)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $saida = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    return [preg_match('/@@STATUS=(\d+)@@\s*$/', $saida, $m) ? (int)$m[1] : 0, $saida];
};

try {
    $setor = static function (string $nome) use ($pdo, $mk, &$criados): int {
        $n = count($criados['setores']);
        $pdo->prepare('INSERT INTO setores (codigo_setor, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
            ->execute(["P{$n}" . substr($mk, -5), "{$nome} {$mk}", "{$nome} {$mk}", "{$mk}-s{$n}", 'RHMADEPLANT']);
        return $criados['setores'][] = (int)$pdo->lastInsertId();
    };
    $cargo = static function (string $nome, bool $oficial = false) use ($pdo, $mk, &$criados): int {
        $n = count($criados['cargos']);
        $pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
            ->execute([$oficial ? "P{$n}" . substr($mk, -4) : null, "{$nome} {$mk}", $oficial ? "{$nome} {$mk}" : null, "{$mk}-c{$n}", $oficial ? 'RHMADEPLANT' : null]);
        return $criados['cargos'][] = (int)$pdo->lastInsertId();
    };
    $user = static function (string $tag, string $role) use ($mk, &$criados): int {
        $id = User::create("ZZPA {$tag}", "{$mk}.{$tag}@teste.local", password_hash('Senha-Forte-123!', PASSWORD_BCRYPT), $role);
        User::setActiveStatus($id, true);
        return $criados['usuarios'][] = $id;
    };
    $fin = $setor('FINANCEIRO');
    $adm = $setor('ADMINISTRATIVO');
    $rh = $user('rh', 'rh');
    $gestor = $user('gestor', 'gestor');
    $pdo->prepare('UPDATE usuarios SET permissoes_herdadas = 1, aprovador_usuario_id = ? WHERE id = ?')->execute([$rh, $gestor]);
    foreach ([$fin, $adm] as $s) {
        $pdo->prepare('INSERT INTO usuario_setores_gerenciados (usuario_id, setor_id) VALUES (?, ?)')->execute([$gestor, $s]);
    }
    $pdo->prepare('INSERT INTO centros_custo (setor_id, codigo, nome, ativo) VALUES (?,?,?,1)')->execute([$fin, 'ZP' . substr($mk, -5), "CC {$mk}"]);
    $criados['centros'][] = (int)$pdo->lastInsertId();
    $centro = (int)$pdo->lastInsertId();
    $jornada = CadastroOrganizacional::create('jornadas_trabalho', ['nome' => "ZZPA JORNADA {$mk}", 'ativo' => 1]);
    $servico = new CargoSetorService();
    $coord = $servico->criarCargoComSetores(['nome' => "COORDENADOR {$mk}", 'slug' => '', 'ativo' => 1], [$fin], $rh, $ip);
    $criados['cargos'][] = $coord;
    $outroLocal = $cargo('LOCAL SEM AUTORIZACAO');
    $oficial = $cargo('OFICIAL', true);
    $oficialCompl = $cargo('OFICIAL COM VINCULO OFICIAL', true);
    $localOficialLink = $cargo('LOCAL COM VINCULO OFICIAL');
    foreach ([$oficial, $oficialCompl, $localOficialLink] as $c) {
        $pdo->prepare('INSERT INTO cargo_setores_metadados (cargo_id, setor_id, origem_metadados, sincronizado_em) VALUES (?,?,?,NOW())')->execute([$c, $fin, 'RHCONTRATOS']);
    }
    $payload = static fn(int $cargoId): array => [
        'setor_id' => $fin, 'cargo_id' => $cargoId, 'quantidade_vagas' => 1, 'tipo_vaga' => 'nova_posicao', 'tipo_contratacao' => 'pj',
        'salario_previsto' => 'R$ 5.000,00', 'previsto_orcamento' => '1', 'jornada_trabalho_id' => $jornada, 'escolaridade_minima' => 'medio',
        'nivel_responsabilidade' => 'operacional', 'urgencia' => 'media', 'data_prevista_inicio' => date('d/m/Y', strtotime('+30 days')),
        'entregas_esperadas' => str_repeat('Entrega detalhada da funcao com mais de cem caracteres para passar na validacao. ', 2),
        'solicitante_usuario_id' => (string)$gestor, 'centro_custo_id' => (string)$centro,
    ];
    $pub = new SolicitacaoVagaPublicacaoService();
    $rascunho = static function (int $cargoId) use ($payload, $rh, $ip, $pub, $pdo, &$criados): array {
        $sol = SolicitacaoVaga::create($payload($cargoId), $rh, $ip);
        $criados['solicitacoes'][] = $sol;
        SolicitacaoVaga::approve($sol, 'lider_imediato', $rh, true, true, 'aprovado', 'ok', $ip);
        SolicitacaoVaga::approve($sol, 'rh', $rh, true, true, 'aprovado', 'ok', $ip);
        $pub->gerarRascunho($sol, $rh, $ip);
        return [$sol, (int)$pdo->query("SELECT id FROM vagas WHERE solicitacao_vaga_id = {$sol}")->fetchColumn()];
    };
    $vaga = static fn(int $id): array => $pdo->query("SELECT * FROM vagas WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
    $noSite = static fn(int $id): bool => in_array($id, array_map(static fn($v) => (int)$v['id'], Vaga::allActive()), true);
    $webhooks = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM webhook_events')->fetchColumn();
    $audPub = static fn(int $sol): int => (int)$pdo->query("SELECT COUNT(*) FROM solicitacao_vaga_auditoria WHERE solicitacao_id = {$sol} AND event_type = 'vaga_publicada'")->fetchColumn();
    $postVaga = static fn(string $t, int $s, $c, array $x = []): array => ['titulo' => $t, 'descricao' => 'Descricao', 'requisitos' => 'Requisitos', 'area' => 'Area', 'local' => 'Local', 'empresa_id' => '', 'setor_id' => (string)$s, 'cargo_id' => (string)$c] + $x;
    $porTitulo = static fn(string $t): ?array => $pdo->query('SELECT * FROM vagas WHERE titulo = ' . $pdo->quote($t))->fetch(PDO::FETCH_ASSOC) ?: null;
    $revogar = static fn(int $c, int $s) => $servico->desvincularCargoSetor($c, $s, $rh, 'teste', $ip);
    $reautorizar = static fn(int $c, int $s) => $servico->vincularSetoresAoCargo($c, [$s], $rh, $ip);

    echo "1-8. Rascunho de solicitação: revoga antes de publicar, recusa, reautoriza e publica\n";
    [$sol1, $v1] = $rascunho($coord);
    $check($v1 > 0 && (int)$vaga($v1)['ativo'] === 0, '1/19. rascunho gerado por solicitação aprovada, com autorização válida');
    $revogar($coord, $fin);
    $antes = $vaga($v1);
    $w0 = $webhooks();
    $r = $pub->publicar($v1, $rh, $ip);
    $check(($r['ok'] ?? true) === false && str_contains((string)$r['error'], $MSG) && str_starts_with((string)$r['error'], 'Não foi possível publicar esta vaga'), '3. publicar() recusa com a mensagem clara (verbo publicar)');
    $check(!preg_match('/SQL|SQLSTATE|cargo_setores|status|aprovad|revogad/i', (string)$r['error']), '3b. a mensagem não expõe SQL nem detalhe interno de autorização');
    [$st, $out] = $http($rh, 'rh', 'AdminVagasController', 'publicar', [], [(string)$v1]);
    $check($vaga($v1) === $antes, '3c/5. botão Publicar (rota real): rascunho permaneceu IDÊNTICO (ativo, publicada_em, título, cargo, setor)');
    $check($vaga($v1)['publicada_em'] === null && !$noSite($v1), '5b/6. publicada_em segue nulo e a vaga NÃO está no site público');
    $check($audPub($sol1) === 0 && $webhooks() === $w0, '21. recusa não deixou auditoria de publicação nem evento de webhook');
    $check($pdo->query("SELECT status_fluxo FROM solicitacoes_vaga WHERE id = {$sol1}")->fetchColumn() === SolicitacaoVaga::STATUS_APROVADA, '5c. a solicitação histórica segue aprovada e consultável');
    // POST manipulado: id de vaga/parâmetros extras não contornam a revalidação (o servidor decide pelo banco)
    $http($rh, 'rh', 'AdminVagasController', 'publicar', ['ativo' => '1', 'cargo_id' => (string)$coord, 'forcar' => '1'], [(string)$v1]);
    $check((int)$vaga($v1)['ativo'] === 0, '20. POST manipulado para forçar a publicação é ignorado');
    $check(VagaCargoService::mensagemAtivacaoRecusada('reativar') !== VagaCargoService::mensagemAtivacaoRecusada('publicar'), '3d. a mensagem se adapta a publicar/reativar');

    echo "4/20. Edição direta de rascunho (criado antes da revogação)\n";
    $reautorizar($coord, $fin);
    $http($rh, 'rh', 'AdminVagasController', 'store', $postVaga("Rasc direto {$mk}", $fin, $coord));
    $rd = $porTitulo("Rasc direto {$mk}");
    $check($rd !== null && (int)$rd['ativo'] === 0, '4a. rascunho direto criado com autorização válida (Ativo desmarcado)');
    $revogar($coord, $fin);
    [$st, $out] = $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Rasc direto {$mk}", $fin, $coord, ['ativo' => '1']), [(string)$rd['id']]);
    $check((int)$vaga((int)$rd['id'])['ativo'] === 0 && $vaga((int)$rd['id'])['publicada_em'] === null && str_contains($out, $MSG), '4b. ativar pela edição direta é recusado com mensagem e nada muda');
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Rasc direto {$mk}", $fin, $outroLocal, ['ativo' => '1']), [(string)$rd['id']]);
    $x = $vaga((int)$rd['id']);
    $check((int)$x['ativo'] === 0 && (int)$x['cargo_id'] === $coord, '20b. trocar para OUTRO cargo local não autorizado + Ativo também é recusado (sem nova associação)');
    $check((int)$pdo->query("SELECT COUNT(*) FROM cargo_setores WHERE cargo_id = {$outroLocal}")->fetchColumn() === 0, '20c. nenhuma associação criada para o outro cargo');
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Rasc direto editado {$mk}", $fin, $coord), [(string)$rd['id']]);
    $x = $vaga((int)$rd['id']);
    $check($x['titulo'] === "Rasc direto editado {$mk}" && (int)$x['ativo'] === 0 && (int)$x['cargo_id'] === $coord && (int)$x['setor_id'] === $fin, '3e. editar dados do rascunho sem alterar cargo/setor e sem publicar continua permitido');
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Rasc direto editado {$mk}", $fin, '', ['ativo' => '1']), [(string)$rd['id']]);
    $check((int)$vaga((int)$rd['id'])['ativo'] === 1, '4c. remover o cargo na mesma edição que ativa é permitido (vaga sem cargo)');
    $pdo->prepare('UPDATE vagas SET ativo = 0, publicada_em = NULL, cargo_id = ? WHERE id = ?')->execute([$coord, $rd['id']]);

    echo "7-8. Reautorização libera a publicação, sem recriar solicitação/vaga\n";
    $reautorizar($coord, $fin);
    $r = $pub->publicar($v1, $rh, $ip);
    $check(($r['ok'] ?? false) === true && empty($r['ja_publicada']) && (int)$vaga($v1)['ativo'] === 1 && $vaga($v1)['publicada_em'] !== null && $noSite($v1), '7-8. após nova autorização o MESMO rascunho publica e aparece no site');
    $check($audPub($sol1) === 1, '8b. exatamente um registro de publicação');
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Rasc direto editado {$mk}", $fin, $coord, ['ativo' => '1']), [(string)$rd['id']]);
    $check((int)$vaga((int)$rd['id'])['ativo'] === 1, '8c. o rascunho direto também ativa pela edição após reautorização');

    echo "9-15. Revogação depois da publicação; encerrar; reativar\n";
    $cand = Candidatura::create(['vaga_id' => $v1, 'nome' => "ZZPA Candidato", 'email' => "{$mk}.cand@teste.local", 'telefone' => '11999990000', 'cpf' => '00000000191', 'cargo_pretendido' => 'x', 'experiencia' => 'exp', 'pdf_path' => 'zz.pdf']);
    $revogar($coord, $fin);
    $pubEm = $vaga($v1)['publicada_em'];
    $check((int)$vaga($v1)['ativo'] === 1 && $noSite($v1), '9-10. vaga JÁ publicada permanece disponível após a revogação');
    $check($pub->publicar($v1, $rh, $ip) === ['ok' => true, 'ja_publicada' => true] && $vaga($v1)['publicada_em'] === $pubEm && $audPub($sol1) === 1, '10b. publicar() de vaga já publicada é idempotente (sem nova publicação)');
    $check(Candidatura::find($cand) !== null && (int)$pdo->query("SELECT COUNT(*) FROM candidaturas WHERE vaga_id = {$v1}")->fetchColumn() === 1, '11. candidaturas preservadas');
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Rasc direto editado {$mk}", $fin, $coord), [(string)$rd['id']]);
    $check((int)$vaga((int)$rd['id'])['ativo'] === 0 && $vaga((int)$rd['id'])['publicada_em'] !== null, '12. encerrar/desativar vaga publicada é permitido com vínculo revogado');
    [$st, $out] = $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Rasc direto editado {$mk}", $fin, $coord, ['ativo' => '1']), [(string)$rd['id']]);
    $check((int)$vaga((int)$rd['id'])['ativo'] === 0 && str_contains($out, 'Não foi possível reativar esta vaga') && str_contains($out, $MSG), '13-14. reativar vaga encerrada é bloqueado (mensagem de reativação)');
    $reautorizar($coord, $fin);
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Rasc direto editado {$mk}", $fin, $coord, ['ativo' => '1']), [(string)$rd['id']]);
    $check((int)$vaga((int)$rd['id'])['ativo'] === 1, '15. após reautorização a vaga reativa');
    $check((int)$pdo->query("SELECT COUNT(*) FROM cargo_setores_historico WHERE cargo_id = {$coord}")->fetchColumn() >= 5, '15b. histórico de autorização preservado (vincular/revogar/aprovar acumulados)');

    echo "16-18. Preservação: oficial, sem cargo, vínculo oficial com complementar revogado\n";
    [$sol2, $v2] = $rascunho($oficial);
    $r = $pub->publicar($v2, $rh, $ip);
    $check(($r['ok'] ?? false) === true && (int)$vaga($v2)['ativo'] === 1, '16. rascunho com cargo OFICIAL publica normalmente (nenhuma matriz nova)');
    $http($rh, 'rh', 'AdminVagasController', 'store', $postVaga("Sem cargo {$mk}", $fin, '', ['ativo' => '1']));
    $check(($sc = $porTitulo("Sem cargo {$mk}")) !== null && (int)$sc['ativo'] === 1, '17. vaga sem cargo ativa como antes');
    $pdo->prepare('UPDATE vagas SET ativo = 0 WHERE id = ?')->execute([$sc['id']]);
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Sem cargo {$mk}", $fin, '', ['ativo' => '1']), [(string)$sc['id']]);
    $check((int)$vaga((int)$sc['id'])['ativo'] === 1, '17b. reativar vaga sem cargo segue permitido');
    foreach ([[$oficialCompl, 'oficial com vínculo complementar revogado'], [$localOficialLink, 'sem código mas com vínculo OFICIAL válido']] as [$c, $rotulo]) {
        $pdo->prepare('INSERT INTO cargo_setores (cargo_id, setor_id, status, origem) VALUES (?,?,?,?)')->execute([$c, $fin, 'aprovado', 'manual']);
        $revogar($c, $fin);
        [$s3, $v3] = $rascunho($c);
        $r = $pub->publicar($v3, $rh, $ip);
        $check(($r['ok'] ?? false) === true && (int)$vaga($v3)['ativo'] === 1, "18. {$rotulo}: elegibilidade oficial preservada, publica");
    }

    echo "22. Revogação concorrente\n";
    [$sol4, $v4] = $rascunho($coord);
    $cfg = Config::app()['database'];
    $mkPdo = static fn(): PDO => new PDO($cfg['dsn'], $cfg['user'], $cfg['pass'], $cfg['options']);
    $a = $mkPdo();
    $b = $mkPdo();
    $b->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $a->beginTransaction();
    $a->prepare('SELECT * FROM vagas WHERE id = ? FOR UPDATE')->execute([$v4]);
    $ok = (new VagaCargoService($a))->podeAtivar($vaga($v4));
    $check($ok['ok'] === true, '22a. conexão A valida a autorização (vigente) dentro da transação de publicação');
    $bloqueou = false;
    try {
        $b->prepare("UPDATE cargo_setores SET status = 'revogado' WHERE cargo_id = ? AND setor_id = ?")->execute([$coord, $fin]);
    } catch (PDOException $e) {
        $bloqueou = str_contains($e->getMessage(), 'Lock wait timeout');
    }
    $check($bloqueou, '22b. a revogação concorrente ESPERA a publicação em curso (não entra entre a validação e a gravação)');
    $a->prepare('UPDATE vagas SET ativo = 1, publicada_em = NOW() WHERE id = ?')->execute([$v4]);
    $a->commit();
    $b->prepare("UPDATE cargo_setores SET status = 'revogado' WHERE cargo_id = ? AND setor_id = ?")->execute([$coord, $fin]);
    $check((int)$vaga($v4)['ativo'] === 1 && $noSite($v4), '22c. concluída a publicação, a revogação prossegue e a vaga publicada permanece');
    $b->exec('SET SESSION innodb_lock_wait_timeout = 50');
    // inverso: revogação comitada antes -> a publicação seguinte é recusada
    [$sol5, $v5] = $rascunho($oficial);
    $reautorizar($coord, $fin);
    [$sol6, $v6] = $rascunho($coord);
    $b->prepare("UPDATE cargo_setores SET status = 'revogado' WHERE cargo_id = ? AND setor_id = ?")->execute([$coord, $fin]);
    $r = (new SolicitacaoVagaPublicacaoService($a))->publicar($v6, $rh, $ip);
    $check(($r['ok'] ?? true) === false && (int)$vaga($v6)['ativo'] === 0, '22d. revogação comitada antes da publicação -> recusada em conexão independente');
    $check(!$a->inTransaction(), '22e. a recusa não deixa transação aberta');

    if ($falhas !== []) {
        throw new RuntimeException(count($falhas) . ' verificação(ões) falharam.');
    }
    echo "\nVAGA_PUBLICACAO_AUTORIZACAO_OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\nFALHA: " . $e->getMessage() . "\n");
    $exit = 1;
} finally {
    $ids = $pdo->query("SELECT id FROM vagas WHERE titulo LIKE " . $pdo->quote("%{$mk}%") . ($criados['solicitacoes'] ? ' OR solicitacao_vaga_id IN (' . implode(',', $criados['solicitacoes']) . ')' : ''))->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        foreach (['candidaturas', 'vaga_beneficios', 'requisitos'] as $t) {
            $pdo->prepare("DELETE FROM {$t} WHERE vaga_id = ?")->execute([$id]);
        }
        $pdo->prepare('DELETE FROM vagas WHERE id = ?')->execute([$id]);
    }
    foreach ($criados['solicitacoes'] as $sid) {
        foreach (['solicitacao_vaga_aprovacoes', 'solicitacao_vaga_beneficios', 'solicitacao_vaga_competencias', 'solicitacao_vaga_auditoria'] as $t) {
            $pdo->prepare("DELETE FROM {$t} WHERE solicitacao_id = ?")->execute([$sid]);
        }
        $pdo->prepare('DELETE FROM solicitacoes_vaga WHERE id = ?')->execute([$sid]);
    }
    foreach ($criados['usuarios'] as $u) {
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE target_usuario_id = ? OR actor_usuario_id = ?')->execute([$u, $u]);
        $pdo->prepare('UPDATE usuarios SET aprovador_usuario_id = NULL WHERE aprovador_usuario_id = ?')->execute([$u]);
        $pdo->prepare('DELETE FROM usuario_setores_gerenciados WHERE usuario_id = ?')->execute([$u]);
    }
    foreach ($criados['cargos'] as $id) {
        foreach (['cargo_setores', 'cargo_setores_metadados', 'cargo_setores_historico', 'cargo_faixas_salariais'] as $t) {
            $pdo->prepare("DELETE FROM {$t} WHERE cargo_id = ?")->execute([$id]);
        }
    }
    foreach ($criados['setores'] as $id) {
        foreach (['cargo_setores', 'cargo_setores_metadados', 'cargo_setores_historico'] as $t) {
            $pdo->prepare("DELETE FROM {$t} WHERE setor_id = ?")->execute([$id]);
        }
        $pdo->prepare('DELETE FROM centros_custo WHERE setor_id = ?')->execute([$id]);
    }
    $pdo->prepare('DELETE FROM jornadas_trabalho WHERE nome LIKE ?')->execute(["%{$mk}%"]);
    foreach (['usuarios', 'cargos', 'setores'] as $t) {
        foreach ($criados[$t] as $id) {
            $pdo->prepare("DELETE FROM {$t} WHERE id = ?")->execute([$id]);
        }
    }
}
exit($exit ?? 0);

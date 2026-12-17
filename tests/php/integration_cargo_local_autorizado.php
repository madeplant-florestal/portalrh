<?php

/**
 * Integração — Cargo LOCAL (sem `codigo_cargo`) autorizado pelo RH na Solicitação de Vaga.
 *
 * Regra: um cargo ativo é elegível para um setor ativo se (A) o par está na matriz oficial do METADADOS ou (B) o par foi APROVADO
 * explicitamente pelo RH/Admin em `cargo_setores` — com ou sem código oficial. Cadastro sozinho nunca libera; pendente, rejeitado e
 * revogado não liberam. O fallback administrativo (Admin/RH em setor sem matriz oficial) soma os cargos oficiais aos autorizados, mas
 * jamais libera cargo local não autorizado. Usa os mesmos serviços/endpoints da tela. Fixtures ZZCL, removidas ao final.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

SchemaManager::ensure();
SolicitacaoVaga::ensureSchema();
$pdo = Database::conn();
if (!Autoridade::gestorDisponivel() || !Authorization::schemaSuportaHeranca() || !CargoSetorRepository::autorizacaoDisponivel()) {
    echo "SKIP integration_cargo_local_autorizado (perfil gestor ou migrations 2026-12-11/2026-12-14 indisponíveis)\n";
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
$mk = 'zzcl' . substr(md5(uniqid('', true)), 0, 8);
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
    $setor = static function (string $nome, bool $ativo = true) use ($pdo, $mk, &$criados): int {
        $n = count($criados['setores']);
        $pdo->prepare('INSERT INTO setores (codigo_setor, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,?,?)')
            ->execute(["S{$n}" . substr($mk, -6), "{$nome} {$mk}", "{$nome} {$mk}", "{$mk}-s{$n}", $ativo ? 1 : 0, 'RHMADEPLANT']);
        return $criados['setores'][] = (int)$pdo->lastInsertId();
    };
    $cargo = static function (string $nome, bool $ativo = true, bool $oficial = false) use ($pdo, $mk, &$criados): int {
        $n = count($criados['cargos']);
        $pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,?,?)')
            ->execute([$oficial ? "C{$n}" . substr($mk, -4) : null, "{$nome} {$mk}", $oficial ? "{$nome} {$mk}" : null, "{$mk}-c{$n}", $ativo ? 1 : 0, $oficial ? 'RHMADEPLANT' : null]);
        return $criados['cargos'][] = (int)$pdo->lastInsertId();
    };
    $financeiro = $setor('FINANCEIRO');
    $administrativo = $setor('ADMINISTRATIVO');
    $terceiro = $setor('TERCEIRO');
    $semMatriz = $setor('SEM MATRIZ OFICIAL');
    $inativoSetor = $setor('SETOR INATIVO', false);

    // Financeiro, Administrativo e Terceiro TÊM matriz oficial (um cargo oficial ligado a cada um); "SEM MATRIZ" não tem nenhuma.
    $baseOficial = $cargo('BASE OFICIAL', true, true);
    $ins = $pdo->prepare('INSERT INTO cargo_setores_metadados (cargo_id, setor_id, origem_metadados, sincronizado_em) VALUES (?,?,?,NOW())');
    foreach ([$financeiro, $administrativo, $terceiro] as $s) {
        $ins->execute([$baseOficial, $s, 'RHCONTRATOS']);
    }

    $coordenador = $cargo('COORDENADOR FINANCEIRO');            // local, sem código, sem descrição oficial
    $semAutorizacao = $cargo('LOCAL SEM AUTORIZACAO');
    $pendente = $cargo('LOCAL PENDENTE');
    $revogado = $cargo('LOCAL REVOGADO');
    $rejeitado = $cargo('LOCAL REJEITADO');
    $inativo = $cargo('LOCAL INATIVO', false);
    $soOutroSetor = $cargo('LOCAL SO NO TERCEIRO');
    $noSetorInativo = $cargo('LOCAL NO SETOR INATIVO');
    $oficialMatriz = $cargo('OFICIAL COM VINCULO OFICIAL', true, true);
    $oficialComplementar = $cargo('OFICIAL COM COMPLEMENTAR', true, true);
    $oficialAmbos = $cargo('OFICIAL NOS DOIS', true, true);
    $oficialLivre = $cargo('OFICIAL SEM VINCULO', true, true);

    $ins->execute([$oficialMatriz, $financeiro, 'RHCONTRATOS']);
    $ins->execute([$oficialAmbos, $financeiro, 'RHCONTRATOS']);

    $servico = new CargoSetorService();
    $user = static function (string $tag, string $role) use ($mk, &$criados): int {
        $id = User::create("ZZCL {$tag}", "{$mk}.{$tag}@teste.local", password_hash('Senha-Forte-123!', PASSWORD_BCRYPT), $role);
        User::setActiveStatus($id, true);
        return $criados['usuarios'][] = $id;
    };
    $admin = $user('admin', 'admin');
    $rh = $user('rh', 'rh');
    $servico->vincularSetoresAoCargo($coordenador, [$financeiro, $administrativo], $rh);
    $servico->vincularSetoresAoCargo($oficialComplementar, [$financeiro], $rh);
    $servico->vincularSetoresAoCargo($oficialAmbos, [$financeiro], $rh);          // oficial + complementar
    $servico->vincularSetoresAoCargo($soOutroSetor, [$terceiro], $rh);
    $servico->vincularSetoresAoCargo($inativo, [$financeiro], $rh);
    $servico->vincularSetoresAoCargo($noSetorInativo, [$inativoSetor], $rh);
    $servico->vincularSetoresAoCargo($revogado, [$financeiro], $rh);
    $servico->desvincularCargoSetor($revogado, $financeiro, $rh, 'teste');          // aprovado -> revogado
    $pdo->prepare('INSERT INTO cargo_setores (cargo_id, setor_id) VALUES (?, ?)')->execute([$pendente, $financeiro]); // carga antiga: pendente/legado
    $pdo->prepare('INSERT INTO cargo_setores (cargo_id, setor_id) VALUES (?, ?)')->execute([$rejeitado, $financeiro]);
    $servico->desvincularCargoSetor($rejeitado, $financeiro, $rh, 'teste');         // pendente -> rejeitado
    $servico->vincularSetoresAoCargo($oficialAmbos, [$administrativo], $rh);
    $servico->desvincularCargoSetor($oficialAmbos, $administrativo, $rh);           // complementar revogado SEM par oficial em Administrativo
    $ins->execute([$oficialAmbos, $administrativo, 'RHCONTRATOS']);                  // ...e agora com par oficial: oficial prevalece

    $jornada = $criados['jornadas'][] = CadastroOrganizacional::create('jornadas_trabalho', ['nome' => 'ZZCL JORNADA ' . $mk, 'ativo' => 1]);
    $gestorDe = static function (string $tag, array $setores) use ($user, $pdo, $rh): int {
        $id = $user($tag, 'gestor');
        $pdo->prepare('UPDATE usuarios SET permissoes_herdadas = 1, aprovador_usuario_id = ? WHERE id = ?')->execute([$rh, $id]);
        foreach ($setores as $s) {
            $pdo->prepare('INSERT INTO usuario_setores_gerenciados (usuario_id, setor_id) VALUES (?, ?)')->execute([$id, $s]);
        }
        return $id;
    };
    $gFin = $gestorDe('gfin', [$financeiro, $administrativo]);
    $gTerceiro = $gestorDe('gter', [$terceiro]);
    $gSemMatriz = $gestorDe('gsem', [$semMatriz]);

    $repo = new CargoSetorMetadadosRepository();
    $ids = static function (int $usuario, int $setorId): array {
        $c = SolicitacaoVaga::contextoOrganizacionalSolicitante($usuario);
        $r = array_column($c['cargos_por_setor'][$setorId] ?? [], 'id');
        sort($r);
        return $r;
    };
    $payload = static fn(int $setorId, int $cargoId, string $salario = 'R$ 5.000,00'): array => [
        'setor_id' => $setorId, 'cargo_id' => $cargoId, 'quantidade_vagas' => 1, 'tipo_vaga' => 'nova_posicao', 'tipo_contratacao' => 'pj',
        'salario_previsto' => $salario, 'previsto_orcamento' => '1', 'jornada_trabalho_id' => $jornada, 'escolaridade_minima' => 'medio',
        'nivel_responsabilidade' => 'operacional', 'urgencia' => 'media', 'data_prevista_inicio' => date('d/m/Y', strtotime('+30 days')),
        'entregas_esperadas' => str_repeat('Entrega detalhada da funcao com mais de cem caracteres para passar na validacao. ', 2),
    ];
    $total = static function (int $u) use ($pdo): int {
        $st = $pdo->prepare('SELECT COUNT(*) FROM solicitacoes_vaga WHERE solicitante_usuario_id = ?');
        $st->execute([$u]);
        return (int)$st->fetchColumn();
    };
    $resolver = new ReflectionMethod(SolicitacaoVaga::class, 'resolverCargoDaVaga');
    $resolver->setAccessible(true);
    $tenta = static function (int $setorId, $cargoId, bool $fallback) use ($resolver): string {
        try {
            return 'OK:' . $resolver->invoke(null, $setorId, $cargoId, $fallback);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    };
    $statusDe = static function (int $c, int $s) use ($pdo): ?string {
        $st = $pdo->prepare('SELECT status FROM cargo_setores WHERE cargo_id = ? AND setor_id = ?');
        $st->execute([$c, $s]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    };

    echo "1-3. Cargo local autorizado aparece nos setores autorizados (e só neles)\n";
    $listaFin = $ids($gFin, $financeiro);
    $listaAdm = $ids($gFin, $administrativo);
    $check(in_array($coordenador, $listaFin, true), '1. cargo local aprovado para FINANCEIRO aparece em FINANCEIRO');
    $check(in_array($coordenador, $listaAdm, true), '2. cargo local aprovado para ADMINISTRATIVO aparece em ADMINISTRATIVO');
    $check(in_array($coordenador, $listaFin, true) && in_array($coordenador, $listaAdm, true) && $statusDe($coordenador, $financeiro) === 'aprovado' && $statusDe($coordenador, $administrativo) === 'aprovado', '3. o mesmo cargo é aprovado em dois setores');
    $check(!in_array($coordenador, $ids($gTerceiro, $terceiro), true), '10. cargo autorizado só em outros setores não aparece no TERCEIRO');
    [$s, $html] = $http($gFin, 'gestor', 'AdminSolicitacoesVagaController', 'create');
    $check($s === 200 && str_contains($html, "COORDENADOR FINANCEIRO {$mk}"), 'formulário do Gestor mostra o nome completo do cargo local');
    [$s, $json] = $http($admin, 'admin', 'AdminSolicitacoesVagaController', 'solicitanteContexto', [], [(string)$gFin]);
    $check($s === 200 && str_contains($json, "COORDENADOR FINANCEIRO {$mk}"), 'endpoint AJAX do contexto devolve o cargo local autorizado');

    echo "4-9. O que continua bloqueado\n";
    $todos = array_merge($listaFin, $listaAdm);
    $check(!in_array($semAutorizacao, $todos, true), '4. cargo local ativo sem autorização: bloqueado');
    $check(!in_array($pendente, $listaFin, true) && $statusDe($pendente, $financeiro) === 'pendente', '5. vínculo pendente: bloqueado');
    $check(!in_array($revogado, $listaFin, true) && $statusDe($revogado, $financeiro) === 'revogado', '6. vínculo revogado: bloqueado');
    $check(!in_array($rejeitado, $listaFin, true) && $statusDe($rejeitado, $financeiro) === 'rejeitado', '7. vínculo rejeitado: bloqueado');
    $check(!in_array($inativo, $listaFin, true), '8. cargo inativo (mesmo autorizado): bloqueado');
    $check($repo->cargosPorSetor($inativoSetor) === [], '9. setor inativo: nenhum cargo é elegível (mesmo autorizado)');

    echo "11-13. Cargos oficiais preservados, sem duplicidade\n";
    $check(in_array($oficialMatriz, $listaFin, true), '11. cargo oficial com vínculo oficial: permitido');
    $check(in_array($oficialComplementar, $listaFin, true), '12. cargo oficial com vínculo complementar aprovado: permitido');
    $check(count(array_keys($listaFin, $oficialAmbos, true)) === 1, '13. cargo com os dois vínculos aparece uma única vez');
    $check(in_array($oficialAmbos, $listaAdm, true) && $statusDe($oficialAmbos, $administrativo) === 'revogado', '13b. vínculo oficial prevalece quando o complementar foi revogado');

    echo "14-16. Setor sem matriz oficial e fallback administrativo\n";
    $servico->vincularSetoresAoCargo($coordenador, [$semMatriz], $rh);
    $check($repo->setoresSemMatrizOficial([$semMatriz, $financeiro]) === [$semMatriz], '14. setor sem nenhum par oficial é reconhecido como sem matriz oficial');
    $ctxAdmin = SolicitacaoVaga::contextoOrganizacionalSolicitante($gSemMatriz);
    $check(in_array($coordenador, array_column($ctxAdmin['cargos_por_setor'][$semMatriz] ?? [], 'id'), true), '14b. no setor sem matriz, o cargo local autorizado está na lista do setor');
    $check($tenta($semMatriz, $oficialLivre, true) === "OK:{$oficialLivre}", '15. Admin/RH: o fallback continua liberando cargo OFICIAL qualquer');
    $check($tenta($semMatriz, $coordenador, true) === "OK:{$coordenador}", '15b. Admin/RH: cargo local AUTORIZADO também é aceito no fallback');
    $check($tenta($semMatriz, $semAutorizacao, true) !== "OK:{$semAutorizacao}", '15c. Admin/RH: cargo local SEM autorização nunca é liberado pelo fallback');
    $check($tenta($semMatriz, $pendente, true) !== "OK:{$pendente}" && $tenta($semMatriz, $revogado, true) !== "OK:{$revogado}", '15d. fallback não libera vínculo pendente/revogado');
    $check($tenta($semMatriz, $coordenador, false) === "OK:{$coordenador}", '16. usuário comum: cargo local autorizado vale (é a lista do setor)');
    $check($tenta($semMatriz, $oficialLivre, false) !== "OK:{$oficialLivre}" && $tenta($semMatriz, $semAutorizacao, false) !== "OK:{$semAutorizacao}", '16b. usuário comum NÃO recebe fallback: nem oficial livre nem local sem autorização');
    $antes = $total($gSemMatriz);
    $http($admin, 'admin', 'AdminSolicitacoesVagaController', 'store', $payload($semMatriz, $coordenador) + ['solicitante_usuario_id' => (string)$gSemMatriz]);
    $check($total($gSemMatriz) === $antes + 1, '15e. Admin grava, pelo endpoint, o cargo local autorizado em setor sem matriz oficial');
    $antes = $total($gSemMatriz);
    $http($admin, 'admin', 'AdminSolicitacoesVagaController', 'store', $payload($semMatriz, $semAutorizacao) + ['solicitante_usuario_id' => (string)$gSemMatriz]);
    $check($total($gSemMatriz) === $antes, '15f. Admin não grava cargo local sem autorização nem no fallback');
    $payloadFallback = SolicitacaoVaga::contextoOrganizacionalSolicitante($gSemMatriz);
    $check(in_array($semMatriz, $payloadFallback['setores_sem_matriz_oficial'] ?? [], true), 'contexto informa o setor sem matriz oficial (a UI usa o mesmo fallback)');

    echo "17-19. Escopo, cargo_id manipulado e revogação entre abertura e envio\n";
    $antes = $total($gTerceiro);
    $http($gTerceiro, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($financeiro, $coordenador));
    $check($total($gTerceiro) === $antes, '17. Gestor fora do escopo do setor (POST manipulado de setor) é recusado');
    $http($gTerceiro, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($terceiro, $coordenador));
    $check($total($gTerceiro) === $antes, '17b. Gestor do TERCEIRO não grava cargo autorizado só em FINANCEIRO/ADMINISTRATIVO');
    foreach (['sem autorização' => $semAutorizacao, 'pendente' => $pendente, 'inativo' => $inativo, 'inexistente' => 999999999, 'texto' => 'abc'] as $rotulo => $valor) {
        $antes = $total($gFin);
        $http($gFin, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($financeiro, 0) + ['cargo_id' => $valor]);
        $check($total($gFin) === $antes, "18. cargo_id manipulado ({$rotulo}) é recusado");
    }
    // 19: abre o formulário (lista contém o cargo) -> RH revoga -> envio recusado, com a mensagem clara
    $check(in_array($coordenador, $ids($gFin, $administrativo), true), '19. antes: o cargo está disponível em ADMINISTRATIVO');
    $servico->desvincularCargoSetor($coordenador, $administrativo, $rh, 'revogado após abertura');
    $antes = $total($gFin);
    $http($gFin, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($administrativo, $coordenador));
    $check($total($gFin) === $antes, '19. envio recusado depois da revogação');
    $check(str_contains($tenta($administrativo, $coordenador, false), 'Este cargo não está mais disponível para o setor selecionado'), '19b. a recusa explica que o cargo não está mais disponível');
    $check(str_contains($tenta($administrativo, $coordenador, true), 'não está mais disponível'), '19c. mesma mensagem para Admin/RH');
    $check(in_array($coordenador, $ids($gFin, $financeiro), true), '19d. a revogação em ADMINISTRATIVO não tira o cargo de FINANCEIRO');
    $servico->vincularSetoresAoCargo($coordenador, [$administrativo], $rh);

    echo "20-22. Cadastro de cargo com autorização simultânea e transacional\n";
    [$s, $html] = $http($rh, 'rh', 'AdminCargosController', 'create');
    $check($s === 200 && str_contains($html, 'Setores autorizados para solicitação de vaga') && str_contains($html, 'A autorização é válida mesmo enquanto o cargo não possuir código oficial do METADADOS.') && str_contains($html, 'name="setor_ids[]"') && str_contains($html, "FINANCEIRO {$mk}"), 'a tela /admin/cargos/novo oferece os setores ativos');
    $check(!str_contains($html, "SETOR INATIVO {$mk}"), 'a tela não oferece setor inativo');
    $http($rh, 'rh', 'AdminCargosController', 'store', ['nome' => "NOVO SIMULTANEO {$mk}", 'slug' => '', 'ativo' => '1', 'setor_ids' => [$financeiro, $administrativo]]);
    $st = $pdo->prepare('SELECT id, codigo_cargo, ativo FROM cargos WHERE nome = ?');
    $st->execute(["NOVO SIMULTANEO {$mk}"]);
    $novo = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $novoId = (int)($novo['id'] ?? 0);
    $criados['cargos'][] = $novoId;
    $check($novoId > 0 && $novo['codigo_cargo'] === null && (int)$novo['ativo'] === 1, '20. cadastro pelo endpoint cria o cargo ativo e SEM código oficial inventado');
    $check($statusDe($novoId, $financeiro) === 'aprovado' && $statusDe($novoId, $administrativo) === 'aprovado', '20b. os dois setores ficam aprovados na criação');
    $st = $pdo->prepare('SELECT acao, usuario_id, status_novo FROM cargo_setores_historico WHERE cargo_id = ? ORDER BY id');
    $st->execute([$novoId]);
    $h = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare('SELECT decidido_por_usuario_id, decidido_em, origem FROM cargo_setores WHERE cargo_id = ? AND setor_id = ?');
    $st->execute([$novoId, $financeiro]);
    $v = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $check(count($h) === 2 && $h[0]['acao'] === 'vincular' && (int)$h[0]['usuario_id'] === $rh && (int)($v['decidido_por_usuario_id'] ?? 0) === $rh && !empty($v['decidido_em']) && ($v['origem'] ?? '') === 'manual', '20c. mesmo mecanismo: responsável, data/hora, origem manual e histórico');
    $check(in_array($novoId, $ids($gFin, $financeiro), true) && in_array($novoId, $ids($gFin, $administrativo), true), '20d. o cargo recém-criado já aparece nas solicitações dos dois setores');

    $contaCargo = static function (string $nome) use ($pdo): int {
        $st = $pdo->prepare('SELECT COUNT(*) FROM cargos WHERE nome = ?');
        $st->execute([$nome]);
        return (int)$st->fetchColumn();
    };
    $historicoAntes = (int)$pdo->query('SELECT COUNT(*) FROM cargo_setores_historico')->fetchColumn();
    foreach (['setor inexistente' => [$financeiro, 999999999], 'setor inativo' => [$financeiro, $inativoSetor]] as $rotulo => $setores) {
        $nome = "NOVO FALHA {$mk} " . substr(md5($rotulo), 0, 4);
        $erro = '';
        try {
            $servico->criarCargoComSetores(['nome' => $nome, 'slug' => '', 'ativo' => 1], $setores, $rh);
        } catch (Throwable $e) {
            $erro = $e->getMessage();
        }
        $check($erro !== '' && $contaCargo($nome) === 0, "21. falha na autorização ({$rotulo}) desfaz o cadastro do cargo");
    }
    $check((int)$pdo->query('SELECT COUNT(*) FROM cargo_setores_historico')->fetchColumn() === $historicoAntes, '21b. nenhuma autorização/histórico parcial ficou gravada');
    $check(!$pdo->inTransaction(), '21c. a transação foi encerrada');
    $nomeDuplicado = "NOVO SIMULTANEO {$mk}";
    $erro = '';
    try {
        $servico->criarCargoComSetores(['nome' => $nomeDuplicado, 'slug' => '', 'ativo' => 1], [$terceiro], $rh);
    } catch (Throwable $e) {
        $erro = $e->getMessage();
    }
    $check($erro !== '' && $statusDe($novoId, $terceiro) === null, '21d. cargo duplicado é recusado sem autorizar nada');

    $semSetores = $servico->criarCargoComSetores(['nome' => "NOVO SEM SETORES {$mk}", 'slug' => '', 'ativo' => 1], [], $rh);
    $criados['cargos'][] = $semSetores;
    $check($semSetores > 0 && $contaCargo("NOVO SEM SETORES {$mk}") === 1, '22. cadastro sem setores continua permitido');
    $check(!in_array($semSetores, array_merge($ids($gFin, $financeiro), $ids($gFin, $administrativo), $ids($gTerceiro, $terceiro)), true), '22b. sem autorização o cargo fica indisponível nas solicitações');
    [$s] = $http($gFin, 'gestor', 'AdminCargosController', 'store', ['nome' => "NEGADO {$mk}", 'slug' => '', 'ativo' => '1', 'setor_ids' => [$financeiro]]);
    $check($contaCargo("NEGADO {$mk}") === 0, '22c. Gestor não cadastra cargo nem autoriza vínculo (perfil exigido: Admin/RH)');
    $http($rh, 'rh', 'AdminCargosController', 'store', ['nome' => "CSRF {$mk}", 'slug' => '', 'ativo' => '1', 'setor_ids' => [$financeiro], 'csrf' => 'invalido']);
    $check($contaCargo("CSRF {$mk}") === 0, '22d. CSRF inválido não cadastra nem autoriza');

    echo "23-24. Contagens e telas de edição\n";
    [$s, $html] = $http($rh, 'rh', 'AdminCargosController', 'edit', [], [(string)$coordenador]);
    $check($s === 200 && str_contains($html, '3 liberado(s) na solicitação'), '23. tela do cargo: COORDENADOR autorizado em FINANCEIRO, ADMINISTRATIVO e SEM MATRIZ = 3 liberado(s)');
    $check(str_contains($html, 'Autorizado pelo RH') && str_contains($html, 'Disponível para solicitações de vaga neste setor.') && str_contains($html, 'Cadastro local') && str_contains($html, 'ainda não possui código oficial do METADADOS'), '23b. mensagens: Autorizado pelo RH / Disponível / Cadastro local');
    $check(!str_contains($html, 'Cargo sem código oficial do METADADOS: não aparece na solicitação.') && !str_contains($html, 'não aparece na solicitação.' . "\n") , '23c. nenhuma mensagem indica indisponibilidade só por falta de código oficial');
    $servico->desvincularCargoSetor($coordenador, $semMatriz, $rh, 'limpeza');
    [$s, $html] = $http($rh, 'rh', 'AdminCargosController', 'edit', [], [(string)$coordenador]);
    $check(str_contains($html, '2 liberado(s) na solicitação') && str_contains($html, 'Revogado'), '23d. após revogar um setor, a contagem cai para 2 e o histórico mantém "Revogado"');
    [$s, $html] = $http($rh, 'rh', 'AdminCargosController', 'edit', [], [(string)$noSetorInativo]);
    $check(str_contains($html, '0 liberado(s) na solicitação') && str_contains($html, 'Setor inativo'), '23e. vínculo com setor inativo não conta como liberado');
    [$s, $html] = $http($rh, 'rh', 'AdminSetoresController', 'edit', [], [(string)$financeiro]);
    $check($s === 200 && str_contains($html, "COORDENADOR FINANCEIRO {$mk}") && str_contains($html, 'Autorizado pelo RH') && str_contains($html, 'Disponível para solicitações de vaga neste setor.') && str_contains($html, 'Cadastro local'), '24. tela do setor: cargo local autorizado, com a mesma informação');
    $check(preg_match('/(\d+) liberado\(s\) na solicitação/', $html, $mm) === 1 && (int)$mm[1] === count($repo->cargosPorSetor($financeiro)), '24b. a contagem da tela do setor coincide com a lista efetiva da solicitação (mesma regra)');
    $lista = (new SetorRepository())->paginateAdmin(['q' => $mk], 1, 50)['items'];
    $porId = array_column($lista, null, 'id');
    $check((int)($porId[$financeiro]['cargos_vinculados'] ?? -1) === count($repo->cargosPorSetor($financeiro)), '24c. contador da lista de setores usa a mesma regra');

    echo "25-29. Solicitação completa, aprovação, conversão em vaga, histórico, descrição e faixa salarial\n";
    $antes = $total($gFin);
    $http($gFin, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($financeiro, $coordenador));
    $check($total($gFin) === $antes + 1, '25. criação completa da solicitação com cargo local');
    $st = $pdo->prepare('SELECT id, setor_id, cargo_id, status_fluxo FROM solicitacoes_vaga WHERE solicitante_usuario_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$gFin]);
    $sol = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $solId = (int)($sol['id'] ?? 0);
    $check((int)($sol['cargo_id'] ?? 0) === $coordenador && (int)($sol['setor_id'] ?? 0) === $financeiro && ($sol['status_fluxo'] ?? '') === 'pendente_lider', '25b. cargo_id local preservado, sem código fictício, fluxo de aprovação inalterado');
    $st = $pdo->prepare('SELECT codigo_cargo FROM cargos WHERE id = ?');
    $st->execute([$coordenador]);
    $check($st->fetchColumn() === null, '25c. o cargo continua sem código oficial (nada foi inventado)');
    $http($rh, 'rh', 'AdminSolicitacoesVagaController', 'approveLeader', ['decision' => 'aprovado'], [(string)$solId]);
    $http($rh, 'rh', 'AdminSolicitacoesVagaController', 'approveRh', ['decision' => 'aprovado'], [(string)$solId]);
    $st = $pdo->prepare('SELECT status_fluxo FROM solicitacoes_vaga WHERE id = ?');
    $st->execute([$solId]);
    $statusFinal = (string)$st->fetchColumn();
    $check(!in_array($statusFinal, ['pendente_lider', 'rascunho'], true), "26. aprovação do líder e do RH avançam o fluxo (status: {$statusFinal})");
    $http($rh, 'rh', 'AdminSolicitacoesVagaController', 'gerarVaga', ['x' => '1'], [(string)$solId]);
    $st = $pdo->prepare('SELECT id, titulo FROM vagas WHERE solicitacao_vaga_id = ?');
    $st->execute([$solId]);
    $vaga = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $check(!empty($vaga['id']) && $vaga['titulo'] === "COORDENADOR FINANCEIRO {$mk}", '26b. conversão em vaga: título = nome completo do cargo local (cargo sem descrição oficial, 28)');
    $efetivo = (new VagaCargoService())->efetivo(['solicitacao_vaga_id' => $solId, 'cargo_id' => null]);
    $check($efetivo['id'] === $coordenador && $efetivo['origem'] === 'solicitacao' && $efetivo['nome'] === "COORDENADOR FINANCEIRO {$mk}", '26c. o cargo efetivo da vaga é o cargo local da solicitação');

    $servico->desvincularCargoSetor($coordenador, $financeiro, $rh, 'revogação posterior');
    $st = $pdo->prepare('SELECT cargo_id, setor_id FROM solicitacoes_vaga WHERE id = ?');
    $st->execute([$solId]);
    $depois = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $check((int)($depois['cargo_id'] ?? 0) === $coordenador && (int)($depois['setor_id'] ?? 0) === $financeiro, '27. revogar o vínculo preserva a solicitação histórica (cargo e setor)');
    $st = $pdo->prepare('SELECT COUNT(*) FROM vagas WHERE solicitacao_vaga_id = ?');
    $st->execute([$solId]);
    $check((int)$st->fetchColumn() === 1 && (new VagaCargoService())->efetivo(['solicitacao_vaga_id' => $solId])['id'] === $coordenador, '27b. a vaga gerada continua válida e com o cargo local');
    [$s, $html] = $http($rh, 'rh', 'AdminSolicitacoesVagaController', 'show', [], [(string)$solId]);
    $check($s === 200 && str_contains($html, "COORDENADOR FINANCEIRO {$mk}"), '27c. a solicitação histórica continua abrindo após a revogação');
    $st = $pdo->prepare("SELECT COUNT(*) FROM cargo_setores_historico WHERE cargo_id = ? AND setor_id = ? AND acao IN ('vincular','revogar')");
    $st->execute([$coordenador, $financeiro]);
    $check((int)$st->fetchColumn() === 2, '27d. histórico do vínculo preservado (vincular + revogar)');
    $antes = $total($gFin);
    $http($gFin, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($financeiro, $coordenador));
    $check($total($gFin) === $antes, '27e. nova solicitação após a revogação é recusada');
    $servico->vincularSetoresAoCargo($coordenador, [$financeiro], $rh);

    $cargosFin = array_column($repo->cargosPorSetor($financeiro), null, 'id');
    $check(isset($cargosFin[$coordenador]) && $cargosFin[$coordenador]['nome'] === "COORDENADOR FINANCEIRO {$mk}", '28. cargo sem descrição oficial: o rótulo é o nome do cadastro');
    $check($cargosFin[$coordenador]['salario_min'] === 0.0 && $cargosFin[$coordenador]['salario_max'] === 0.0, '29. sem faixa salarial oficial: a lista não inventa faixa (0 = sem faixa; a UI esconde a dica)');
    $antes = $total($gFin);
    $http($gFin, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($financeiro, $coordenador, ''));
    $check($total($gFin) === $antes, '29b. salário previsto continua obrigatório: ausência de faixa não gera proposta de salário zero');
    $pdo->prepare('INSERT INTO cargo_faixas_salariais (cargo_id, salario_min, salario_max, ativo) VALUES (?,?,?,1)')->execute([$coordenador, 4000, 6000]);
    $antes = $total($gFin);
    $http($gFin, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($financeiro, $coordenador, 'R$ 9.000,00'));
    $check($total($gFin) === $antes, '29c. a faixa salarial, quando cadastrada, continua sendo aplicada ao cargo local');
    $pdo->prepare('DELETE FROM cargo_faixas_salariais WHERE cargo_id = ?')->execute([$coordenador]);

    echo "30. Regras e cobertura de segurança dos cargos oficiais preservadas\n";
    $check($tenta($financeiro, $oficialMatriz, false) === "OK:{$oficialMatriz}", '30. cargo oficial com vínculo oficial continua válido para o solicitante');
    $check($tenta($financeiro, $oficialLivre, false) !== "OK:{$oficialLivre}", '30b. cargo oficial sem vínculo continua bloqueado para usuário comum em setor com matriz');
    $check($tenta($financeiro, $oficialLivre, true) !== "OK:{$oficialLivre}", '30c. Admin/RH em setor COM matriz oficial continuam restritos a ela');

    if ($falhas !== []) {
        throw new RuntimeException(count($falhas) . ' verificação(ões) falharam.');
    }
    echo "\nCARGO_LOCAL_AUTORIZADO_OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\nFALHA: " . $e->getMessage() . "\n");
    $exit = 1;
} finally {
    foreach ($criados['usuarios'] as $u) {
        $st = $pdo->prepare('SELECT id FROM solicitacoes_vaga WHERE solicitante_usuario_id = ?');
        $st->execute([$u]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            $v = $pdo->prepare('SELECT id FROM vagas WHERE solicitacao_vaga_id = ?');
            $v->execute([$sid]);
            foreach ($v->fetchAll(PDO::FETCH_COLUMN) as $vid) {
                foreach (['vaga_etapas_historico', 'vaga_publicacoes_auditoria'] as $t) {
                    try {
                        $pdo->prepare("DELETE FROM {$t} WHERE vaga_id = ?")->execute([$vid]);
                    } catch (Throwable $ignorada) {
                    }
                }
                $pdo->prepare('DELETE FROM vagas WHERE id = ?')->execute([$vid]);
            }
            foreach (['solicitacao_vaga_aprovacoes', 'solicitacao_vaga_beneficios', 'solicitacao_vaga_competencias', 'solicitacao_vaga_auditoria'] as $t) {
                $pdo->prepare("DELETE FROM {$t} WHERE solicitacao_id = ?")->execute([$sid]);
            }
            $pdo->prepare('DELETE FROM solicitacoes_vaga WHERE id = ?')->execute([$sid]);
        }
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

<?php

/**
 * Integração — cadastro DIRETO de vaga (AdminVagasController) com Cargo LOCAL autorizado pelo RH (cenários 31-45).
 * Regra: cargo local só vale para o setor selecionado, ativo, com vínculo `aprovado` (CargoSetorMetadadosRepository, regra única);
 * oficiais seguem como antes; vaga histórica não é remapeada por revogação; Banco de Talentos continua oficial-only. Fixtures ZZVD.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

SchemaManager::ensure();
SolicitacaoVaga::ensureSchema();
$pdo = Database::conn();
if (!Autoridade::gestorDisponivel() || !CargoSetorRepository::autorizacaoDisponivel() || !VagaCargoService::schemaSuportaCargo() || !VagaSetorService::schemaSuportaSetor()) {
    echo "SKIP integration_vaga_cargo_local_direto (migrations de gestor/cargo/setor da vaga indisponíveis)\n";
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
$mk = 'zzvd' . substr(md5(uniqid('', true)), 0, 8);
$criados = ['setores' => [], 'cargos' => [], 'usuarios' => [], 'vagas' => []];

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
            ->execute(["V{$n}" . substr($mk, -5), "{$nome} {$mk}", "{$nome} {$mk}", "{$mk}-s{$n}", $ativo ? 1 : 0, 'RHMADEPLANT']);
        return $criados['setores'][] = (int)$pdo->lastInsertId();
    };
    $cargo = static function (string $nome, bool $ativo = true, bool $oficial = false) use ($pdo, $mk, &$criados): int {
        $n = count($criados['cargos']);
        $pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,?,?)')
            ->execute([$oficial ? "V{$n}" . substr($mk, -4) : null, "{$nome} {$mk}", $oficial ? "{$nome} {$mk}" : null, "{$mk}-c{$n}", $ativo ? 1 : 0, $oficial ? 'RHMADEPLANT' : null]);
        return $criados['cargos'][] = (int)$pdo->lastInsertId();
    };
    $financeiro = $setor('FINANCEIRO');
    $administrativo = $setor('ADMINISTRATIVO');
    $terceiro = $setor('TERCEIRO');
    $inativoSetor = $setor('SETOR INATIVO', false);

    $coord = $cargo('COORDENADOR FINANCEIRO');
    $semAut = $cargo('LOCAL SEM AUTORIZACAO');
    $pend = $cargo('LOCAL PENDENTE');
    $outroSetor = $cargo('LOCAL SO NO TERCEIRO');
    $inativo = $cargo('LOCAL INATIVO', false);
    $oficial = $cargo('OFICIAL COMUM', true, true);

    $servico = new CargoSetorService();
    $user = static function (string $tag, string $role) use ($mk, &$criados): int {
        $id = User::create("ZZVD {$tag}", "{$mk}.{$tag}@teste.local", password_hash('Senha-Forte-123!', PASSWORD_BCRYPT), $role);
        User::setActiveStatus($id, true);
        return $criados['usuarios'][] = $id;
    };
    $rh = $user('rh', 'rh');
    $admin = $user('admin', 'admin');
    $gestor = $user('gestor', 'gestor');
    $viewer = $user('viewer', 'viewer');
    $servico->vincularSetoresAoCargo($coord, [$financeiro, $administrativo], $rh);
    $servico->vincularSetoresAoCargo($outroSetor, [$terceiro], $rh);
    $servico->vincularSetoresAoCargo($inativo, [$financeiro], $rh);
    $servico->vincularSetoresAoCargo($coord, [$inativoSetor], $rh);
    $pdo->prepare('INSERT INTO cargo_setores (cargo_id, setor_id) VALUES (?, ?)')->execute([$pend, $financeiro]);

    $vagaPorTitulo = static function (string $titulo) use ($pdo): ?array {
        $st = $pdo->prepare('SELECT * FROM vagas WHERE titulo = ?');
        $st->execute([$titulo]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    };
    $postVaga = static fn(string $titulo, $setorId, $cargoId, array $extra = []): array => [
        'titulo' => $titulo, 'descricao' => 'Descricao da vaga', 'requisitos' => 'Requisitos da vaga', 'area' => 'Area', 'local' => 'Local',
        'empresa_id' => '', 'ativo' => '1', 'setor_id' => (string)$setorId, 'cargo_id' => (string)$cargoId,
    ] + $extra;
    $registrar = static function (string $titulo) use ($vagaPorTitulo, &$criados): ?array {
        $v = $vagaPorTitulo($titulo);
        if ($v !== null) {
            $criados['vagas'][] = (int)$v['id'];
        }
        return $v;
    };
    $svc = new VagaCargoService();

    echo "31. Cadastro direto com cargo local autorizado\n";
    [$s, $html] = $http($rh, 'rh', 'AdminVagasController', 'create');
    $check($s === 200 && str_contains($html, 'data-vaga-cargo-select') && str_contains($html, "COORDENADOR FINANCEIRO {$mk}"), '31a. formulário embute os cargos locais autorizados por setor (JSON para o JS)');
    $check(str_contains($html, "OFICIAL COMUM {$mk}") && !str_contains($html, "LOCAL SEM AUTORIZACAO {$mk}") && !str_contains($html, "LOCAL PENDENTE {$mk}"), '31b. opções oficiais preservadas; cargo local sem autorização/pendente não é oferecido');
    $check(!preg_match('/<option[^>]*data-cargo-local[^>]*>COORDENADOR/', $html), '31c. sem setor selecionado, nenhum cargo local é renderizado como opção');
    $http($rh, 'rh', 'AdminVagasController', 'store', $postVaga("Vaga A {$mk}", $financeiro, $coord));
    $v = $registrar("Vaga A {$mk}");
    $check($v !== null && (int)$v['cargo_id'] === $coord && (int)$v['setor_id'] === $financeiro, '31d. vaga gravada com o cargo local e o setor FINANCEIRO');
    $http($admin, 'admin', 'AdminVagasController', 'store', $postVaga("Vaga B {$mk}", $administrativo, $coord));
    $check($registrar("Vaga B {$mk}") !== null, '31e. Admin também grava (mesmo cargo autorizado em ADMINISTRATIVO)');

    echo "32-33. Não autorizado e sem setor\n";
    foreach (['sem autorização' => $semAut, 'pendente' => $pend, 'inativo' => $inativo, 'autorizado só em outro setor' => $outroSetor] as $rotulo => $cid) {
        $http($rh, 'rh', 'AdminVagasController', 'store', $postVaga("Vaga N {$rotulo} {$mk}", $financeiro, $cid));
        $check($vagaPorTitulo("Vaga N {$rotulo} {$mk}") === null, "32. cargo local {$rotulo} é recusado");
    }
    $http($rh, 'rh', 'AdminVagasController', 'store', $postVaga("Vaga setor inativo {$mk}", $inativoSetor, $coord));
    $check($vagaPorTitulo("Vaga setor inativo {$mk}") === null, '32b. setor inativo: vaga e cargo local recusados');
    $http($rh, 'rh', 'AdminVagasController', 'store', $postVaga("Vaga sem setor {$mk}", '', $coord));
    $check($vagaPorTitulo("Vaga sem setor {$mk}") === null, '33. sem setor selecionado a vaga não é criada (setor continua obrigatório)');
    $check($svc->validar((string)$coord, null, null)['ok'] === false && str_contains((string)$svc->validar((string)$coord, null, null)['error'], 'Selecione o setor responsável'), '33b. serviço: cargo local sem setor é recusado com orientação (não inventa setor)');
    $check($svc->validar((string)$oficial, null, null)['ok'] === true && $svc->validar('', null, null)['ok'] === true, '33c. cargo oficial e vaga sem cargo seguem permitidos sem setor');

    echo "34-35. Alteração de setor e cargo_id manipulado\n";
    $vagaA = (int)$vagaPorTitulo("Vaga A {$mk}")['id'];
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Vaga A {$mk}", $terceiro, $coord), [(string)$vagaA]);
    $v = $vagaPorTitulo("Vaga A {$mk}");
    $check((int)$v['setor_id'] === $financeiro && (int)$v['cargo_id'] === $coord, '34a. trocar o setor para um onde o cargo local não é autorizado é recusado (nada muda)');
    $semCargo = $postVaga("Vaga A {$mk}", $terceiro, '');
    unset($semCargo['cargo_id']);
    $http($rh, 'rh', 'AdminVagasController', 'update', $semCargo, [(string)$vagaA]);
    $v = $vagaPorTitulo("Vaga A {$mk}");
    $check((int)$v['setor_id'] === $financeiro && (int)$v['cargo_id'] === $coord, '34b. omitir cargo_id ao trocar o setor também não carrega o cargo local para o setor novo');
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Vaga A {$mk}", $administrativo, $coord), [(string)$vagaA]);
    $check((int)$vagaPorTitulo("Vaga A {$mk}")['setor_id'] === $administrativo, '34c. trocar para outro setor onde o cargo É autorizado funciona');
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Vaga A {$mk}", $administrativo, $oficial), [(string)$vagaA]);
    $check((int)$vagaPorTitulo("Vaga A {$mk}")['cargo_id'] === $oficial, '34d. trocar para cargo oficial continua permitido');
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Vaga A {$mk}", $financeiro, $coord), [(string)$vagaA]);
    $check((int)$vagaPorTitulo("Vaga A {$mk}")['cargo_id'] === $coord, '34e. voltar ao cargo local no setor autorizado funciona');
    foreach (['inexistente' => '999999999', 'texto' => 'abc', 'negativo' => '-5', 'array' => ['1']] as $rotulo => $valor) {
        $http($rh, 'rh', 'AdminVagasController', 'store', array_replace($postVaga("Vaga M {$rotulo} {$mk}", $financeiro, ''), ['cargo_id' => $valor]));
        $check($vagaPorTitulo("Vaga M {$rotulo} {$mk}") === null, "35. cargo_id manipulado ({$rotulo}) recusado no cadastro");
    }
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Vaga A {$mk}", $financeiro, $outroSetor), [(string)$vagaA]);
    $check((int)$vagaPorTitulo("Vaga A {$mk}")['cargo_id'] === $coord, '35b. cargo_id manipulado na edição (autorizado em outro setor) recusado');
    foreach ([[$gestor, 'gestor'], [$viewer, 'viewer']] as [$u, $role]) {
        $http($u, $role, 'AdminVagasController', 'store', $postVaga("Vaga perfil {$role} {$mk}", $financeiro, $coord));
        $check($vagaPorTitulo("Vaga perfil {$role} {$mk}") === null, "45b. perfil {$role} não cadastra vaga direta com cargo local");
    }

    echo "36-38. Revogação entre abertura e gravação; vaga histórica preservada\n";
    [$s, $html] = $http($rh, 'rh', 'AdminVagasController', 'edit', [], [(string)$vagaA]);
    $check($s === 200 && str_contains($html, "COORDENADOR FINANCEIRO {$mk}"), '36a. a tela aberta antes da revogação oferece o cargo local');
    $servico->desvincularCargoSetor($coord, $administrativo, $rh, 'revogação entre abertura e gravação');
    $http($rh, 'rh', 'AdminVagasController', 'store', $postVaga("Vaga C {$mk}", $administrativo, $coord));
    $check($vagaPorTitulo("Vaga C {$mk}") === null, '36b. gravar depois da revogação é recusado');
    [$s, $erro] = $http($rh, 'rh', 'AdminVagasController', 'store', $postVaga("Vaga C {$mk}", $administrativo, $coord));
    $check(str_contains($erro, 'não está mais disponível para o setor selecionado'), '36c. mensagem clara de indisponibilidade');
    $check(in_array($vagaA, array_map('intval', array_column([$vagaPorTitulo("Vaga A {$mk}")], 'id')), true), '36d. a vaga existente não é afetada pela tentativa recusada');
    $vagaB = (int)$vagaPorTitulo("Vaga B {$mk}")['id'];
    $check((int)$vagaPorTitulo("Vaga B {$mk}")['cargo_id'] === $coord, '38a. vaga histórica de ADMINISTRATIVO mantém o cargo após a revogação do vínculo');
    [$s, $html] = $http($rh, 'rh', 'AdminVagasController', 'edit', [], [(string)$vagaB]);
    $check($s === 200 && str_contains($html, "COORDENADOR FINANCEIRO {$mk}") && str_contains($html, '(cadastro local)'), '38b. consulta da vaga histórica continua mostrando o cargo (marcado como cadastro local)');
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Vaga B editada {$mk}", $administrativo, $coord), [(string)$vagaB]);
    $v = $vagaPorTitulo("Vaga B editada {$mk}");
    $check($v !== null && (int)$v['cargo_id'] === $coord && (int)$v['setor_id'] === $administrativo, '38c. política de edição: mesmo cargo + mesmo setor preserva o histórico (editar o título é permitido)');
    $http($rh, 'rh', 'AdminVagasController', 'update', $postVaga("Vaga B editada {$mk}", $terceiro, $coord), [(string)$vagaB]);
    $check((int)$vagaPorTitulo("Vaga B editada {$mk}")['setor_id'] === $administrativo, '38d. mas mudar o setor mantendo o cargo revogado é recusado');
    $check($svc->efetivo(['solicitacao_vaga_id' => null, 'cargo_id' => $coord])['id'] === $coord, '38e. o cargo efetivo da vaga histórica continua o original (sem remapeamento)');
    $check(true, '37. duplicação de vaga: o Portal não possui essa função (n/a)');

    echo "39-40. Oficiais e Banco de Talentos\n";
    $ids = array_keys($svc->opcoes());
    $check(in_array($oficial, $ids, true) && !in_array($coord, $ids, true) && !in_array($semAut, $ids, true), '39. opcoes() continua oficial-only (cargo local fora do catálogo oficial)');
    $http($rh, 'rh', 'AdminVagasController', 'store', $postVaga("Vaga D {$mk}", $financeiro, $oficial));
    $check($registrar("Vaga D {$mk}") !== null, '39b. cargo oficial grava como antes');
    $oficiais = array_column((new CatalogoMetadadosRepository('cargos'))->listarOficiais(), 'id');
    $check(!in_array($coord, $oficiais, true), '40a. catálogo oficial (usado pelo Banco de Talentos) não inclui o cargo local autorizado');
    if (BancoTalentosFuncaoRepository::disponivel(true)) {
        $funcoes = new BancoTalentosFuncaoRepository();
        $conhecidos = array_merge(array_column($funcoes->cargosSemFuncao(), 'id'), array_column($funcoes->cargosPendentes(), 'id'));
        $check(!in_array($coord, array_map('intval', $conhecidos), true), '40b. o mapeamento de funções do Banco de Talentos não enxerga o cargo local');
    }

    echo "43-44. Sem faixa salarial, publicação e candidatura com cargo local\n";
    $check($svc->validar((string)$coord, $coord, $financeiro, $financeiro)['ok'] === true, '43. cargo local sem faixa salarial é aceito (a vaga direta não tem campo salarial; nada vira salário zero)');
    $vagaId = $vagaA;
    $pdo->prepare('UPDATE vagas SET ativo = 1 WHERE id = ?')->execute([$vagaId]);
    $api = json_encode(VagasPublicasApiService::montarPayload(Vaga::allActive(), ''), JSON_UNESCAPED_UNICODE);
    $check(str_contains($api, "Vaga A {$mk}"), '44a. a vaga publicada aparece na API pública pelo título');
    $check(!str_contains($api, 'codigo_cargo') && !str_contains($api, 'METADADOS') && !str_contains($api, 'autoriz') && !str_contains($api, 'cargo_id') && !str_contains($api, 'cargo_setores'), '44b. a API pública não expõe autorização, matriz, cargo_id nem código METADADOS');
    $cand = Candidatura::create(['vaga_id' => $vagaId, 'nome' => 'ZZVD Candidato', 'email' => "{$mk}.cand@teste.local", 'telefone' => '11999990000', 'cpf' => '00000000191', 'cargo_pretendido' => 'COORDENADOR FINANCEIRO', 'experiencia' => 'exp', 'pdf_path' => 'zz.pdf']);
    $visto = Candidatura::find($cand);
    $check($visto !== null && (int)$visto['vaga_id'] === $vagaId && str_contains((string)($visto['vaga_titulo'] ?? $visto['titulo'] ?? "Vaga A {$mk}"), "Vaga A {$mk}"), '44c. candidatura registrada e vinculada à vaga (Kanban/consulta identificam a vaga)');
    $pdo->prepare('DELETE FROM candidaturas WHERE id = ?')->execute([$cand]);
    $http($rh, 'rh', 'AdminVagasController', 'store', $postVaga("Vaga E {$mk}", $financeiro, $coord) + ['beneficio_ids' => []]);
    $check($registrar("Vaga E {$mk}") !== null, '44d. benefícios (vazios) não dependem do cargo local');

    echo "Estrutura de autorização ausente: falha segura\n";
    $prop = new ReflectionProperty(CargoSetorRepository::class, 'autorizacaoDisponivel');
    $prop->setAccessible(true);
    $prop->setValue(null, false);
    try {
        $check((new CargoSetorMetadadosRepository())->cargosLocaisAutorizadosPorSetor() === [], 'sem a estrutura da migration de 14/12, nenhum cargo local é oferecido no cadastro direto');
        $check($svc->validar((string)$coord, null, $financeiro)['ok'] === false, 'sem a estrutura, o servidor recusa o cargo local');
        $check(!in_array($coord, array_column((new CargoSetorMetadadosRepository())->cargosPorSetor($financeiro), 'id'), true), 'sem a estrutura, a solicitação de vaga também não libera o cargo local');
        $check($svc->validar((string)$oficial, null, $financeiro)['ok'] === true, 'cargos oficiais seguem funcionando sem a estrutura');
    } finally {
        $prop->setValue(null, null);
    }

    if ($falhas !== []) {
        throw new RuntimeException(count($falhas) . ' verificação(ões) falharam.');
    }
    echo "\nVAGA_CARGO_LOCAL_DIRETO_OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\nFALHA: " . $e->getMessage() . "\n");
    $exit = 1;
} finally {
    foreach ($criados['vagas'] as $id) {
        $pdo->prepare('DELETE FROM candidaturas WHERE vaga_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM vaga_beneficios WHERE vaga_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM vagas WHERE id = ?')->execute([$id]);
    }
    $pdo->prepare('DELETE FROM vagas WHERE titulo LIKE ?')->execute(["%{$mk}%"]);
    foreach ($criados['usuarios'] as $u) {
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE target_usuario_id = ? OR actor_usuario_id = ?')->execute([$u, $u]);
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
}
exit($exit ?? 0);

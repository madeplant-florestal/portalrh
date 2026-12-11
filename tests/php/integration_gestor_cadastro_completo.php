<?php

/**
 * Integração — P0 (2026-12-11): Gestor novo cadastrado pela tela trabalha SEM intervenção no banco; permissões em três estados.
 * Requisições reais de controller (fixture_requisicao_http.php, processo próprio = sessão nova a cada chamada). Dados fictícios
 * ZZGC, limpos em `finally`. A parte de herança/negação exige a migration 2026-12-11-permissoes-heranca-excecoes.sql.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

SchemaManager::ensure();
SolicitacaoVaga::ensureSchema();
$pdo = Database::conn();
if (!Autoridade::gestorDisponivel() || !Authorization::schemaSuportaHeranca()) {
    echo "SKIP integration_gestor_cadastro_completo (perfil gestor ou migration 2026-12-11-permissoes-heranca-excecoes.sql indisponível)\n";
    exit(0);
}
$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};
$mk = 'zzgc' . substr(md5(uniqid('', true)), 0, 8);
$senha = 'Senha-Forte-123!';
$criados = ['setores' => [], 'cargos' => [], 'jornadas' => [], 'vagas' => []];

$http = static function (int $userId, string $role, string $controller, string $metodo, array $post = [], array $args = [], array $get = []): array {
    $proc = proc_open(
        [PHP_BINARY, __DIR__ . '/fixture_requisicao_http.php', (string)$userId, $role, '0', $controller, $metodo, json_encode($get), json_encode($args), $post === [] ? '' : json_encode($post)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $saida = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    $status = 0;
    if (preg_match('/@@STATUS=(\d+)@@\s*$/', $saida, $m)) {
        $status = (int)$m[1];
        $saida = substr($saida, 0, -strlen($m[0]));
    }
    return [$status, $saida];
};
$linha = static function (string $sql, array $p = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
};
$idPerm = static fn(string $codigo): int => (int)$linha('SELECT id FROM permissoes WHERE codigo = ?', [$codigo]);
$idUsuario = static fn(string $tag): int => (int)$linha('SELECT id FROM usuarios WHERE email = ?', ["{$mk}.{$tag}@teste.local"]);
$pode = static function (int $id, string $codigo) use ($linha): bool {
    // Processo novo para não herdar cache por requisição.
    $codigoPhp = 'require ' . var_export(__DIR__ . '/../../app/core/bootstrap.php', true) . '; echo Authorization::usuarioTemPermissao(' . $id . ', ' . var_export($codigo, true) . ') ? 1 : 0;';
    $p = proc_open([PHP_BINARY, '-r', $codigoPhp], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = trim((string)stream_get_contents($pipes[1]));
    stream_get_contents($pipes[2]);
    proc_close($p);
    return $out === '1';
};

try {
    // ---------------------------------------------------------------- fixtures
    $novoSetor = static function (string $tag) use ($pdo, $mk, &$criados): int {
        $pdo->prepare('INSERT INTO setores (codigo_setor, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
            ->execute([strtoupper($tag) . substr($mk, -6), "ZZGC {$tag} {$mk}", "ZZGC {$tag} {$mk}", "{$mk}-{$tag}", 'RHMADEPLANT']);
        return $criados['setores'][] = (int)$pdo->lastInsertId();
    };
    $setorA = $novoSetor('a');
    $setorB = $novoSetor('b');
    $setorC = $novoSetor('c'); // nunca atribuído
    $pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
        ->execute(['ZG' . substr($mk, -6), 'ZZGC CARGO ' . $mk, 'ZZGC CARGO ' . $mk, $mk . '-cargo', 'RHMADEPLANT']);
    $cargo = $criados['cargos'][] = (int)$pdo->lastInsertId();
    foreach ([$setorA, $setorB, $setorC] as $s) {
        $pdo->prepare('INSERT INTO cargo_setores_metadados (cargo_id, setor_id, origem_metadados, sincronizado_em) VALUES (?,?,?,NOW())')->execute([$cargo, $s, 'RHCONTRATOS']);
    }
    $jornada = $criados['jornadas'][] = CadastroOrganizacional::create('jornadas_trabalho', ['nome' => 'ZZGC JORNADA ' . $mk, 'ativo' => 1]);
    foreach (['A' => $setorA, 'C' => $setorC] as $rotulo => $setorVaga) {
        $pdo->prepare('INSERT INTO vagas (titulo, descricao, requisitos, area, local, ativo, setor_id) VALUES (?,?,?,?,?,1,?)')
            ->execute(["ZZGC VAGA {$rotulo} {$mk}", 'd', 'r', 'area', 'local', $setorVaga]);
        $criados['vagas'][] = (int)$pdo->lastInsertId();
    }
    $mkUser = static function (string $tag, string $role) use ($mk, $senha): int {
        $id = User::create('ZZGC ' . $tag, "{$mk}.{$tag}@teste.local", password_hash($senha, PASSWORD_BCRYPT), $role);
        User::setActiveStatus($id, true);
        return $id;
    };
    $admin = $mkUser('admin', 'admin');
    $rh = $mkUser('rh', 'rh');
    $viewer = $mkUser('viewer', 'viewer');

    $modelo = PermissaoPerfilPolicy::modeloRecomendado('gestor');
    $idsModelo = Authorization::idsPorCodigo($modelo);
    $cadastro = static fn(string $tag, array $extra = []): array => $extra + [
        'nome' => 'ZZGC ' . $tag, 'email' => "{$mk}.{$tag}@teste.local", 'senha' => $senha, 'role' => 'gestor',
        'ativar' => '1', 'permissao_ids' => $idsModelo, 'aprovador_usuario_id' => (string)$rh,
    ];

    // ---------------------------------------------------------------- cadastro
    echo "1. Cadastro de novo Gestor pela tela\n";
    $check(in_array('vagas.visualizar', $modelo, true) && !in_array('solicitacao_vaga.aprovar_lider', $modelo, true), 'modelo do Gestor inclui ver vagas e NÃO inclui aprovar');
    [$s, $html] = $http($admin, 'admin', 'AdminUsuariosController', 'create');
    $check($s === 200 && str_contains($html, 'name="setores_gerenciados[]"') && str_contains($html, 'name="ativar"') && str_contains($html, 'name="aprovador_usuario_id"'), 'formulário de cadastro tem setores, aprovador e liberação de acesso');
    $http($admin, 'admin', 'AdminUsuariosController', 'store', $cadastro('g2', ['setores_gerenciados' => [$setorA, $setorB]]));
    $g2 = $idUsuario('g2');
    $check($g2 > 0 && @Auth::attemptLogin("{$mk}.g2@teste.local", $senha)['ok'] === true, 'Gestor criado já consegue entrar');
    $_SESSION = [];
    $check((int)$linha('SELECT COUNT(*) FROM usuario_setores_gerenciados WHERE usuario_id = ?', [$g2]) === 2, 'dois setores gerenciados gravados no cadastro');
    $check((int)$linha('SELECT permissoes_herdadas FROM usuarios WHERE id = ?', [$g2]) === 1 && (int)$linha('SELECT COUNT(*) FROM usuario_permissoes WHERE usuario_id = ?', [$g2]) === 0, 'herda o perfil, sem exceções gravadas');
    foreach (['vagas.visualizar', 'solicitacao_vaga.criar', 'solicitacao_vaga.visualizar'] as $c) {
        $check($pode($g2, $c), "herdada e efetiva: {$c}");
    }
    $check(!$pode($g2, 'solicitacao_vaga.aprovar_lider') && !$pode($g2, 'vagas.criar'), 'sem aprovação e sem escrita de vagas');
    $check((int)$linha('SELECT pode_solicitar_vaga FROM usuarios WHERE id = ?', [$g2]) === 0, 'não depende do flag antigo "Pode solicitar vaga"');
    $check((int)$linha("SELECT COUNT(*) FROM auditoria_usuarios WHERE target_usuario_id = ? AND action IN ('setores_gerenciados_update', 'user_status_change')", [$g2]) === 2, 'auditoria registra setores e ativação');
    [$s, $html] = $http($admin, 'admin', 'AdminUsuariosController', 'show', [], [(string)$g2]);
    $check($s === 200 && str_contains($html, 'data-prontidao-gestor="completo"') && str_contains($html, 'name="permissao_estado['), 'detalhe mostra checklist completa e três estados');

    $http($admin, 'admin', 'AdminUsuariosController', 'store', $cadastro('g1', ['setores_gerenciados' => [$setorA]]));
    $g1 = $idUsuario('g1');
    $http($admin, 'admin', 'AdminUsuariosController', 'store', $cadastro('g0'));
    $g0 = $idUsuario('g0');
    $http($admin, 'admin', 'AdminUsuariosController', 'store', $cadastro('gx', ['setores_gerenciados' => [999999999]]));
    $check($g1 > 0 && $g0 > 0 && $idUsuario('gx') === 0, 'setor inexistente recusa o cadastro inteiro');
    $http($rh, 'rh', 'AdminUsuariosController', 'store', $cadastro('grh', ['setores_gerenciados' => [$setorA]]));
    $check($idUsuario('grh') === 0, 'só admin cadastra usuários');

    // ---------------------------------------------------------------- vagas e solicitação
    echo "2. Vagas e solicitações\n";
    $vagaA = "ZZGC VAGA A {$mk}";
    $vagaC = "ZZGC VAGA C {$mk}";
    [$s, $html] = $http($g1, 'gestor', 'AdminVagasController', 'index');
    $check($s === 200 && str_contains($html, $vagaA) && !str_contains($html, $vagaC), 'um setor: vê só a vaga do próprio setor');
    [$s, $html] = $http($g0, 'gestor', 'AdminVagasController', 'index');
    $check($s === 200 && str_contains($html, 'data-vagas-sem-setor="1"') && !str_contains($html, $vagaA) && !str_contains($html, $vagaC), 'sem setores: configuração pendente e nenhuma vaga (nunca global)');
    $pdo->prepare('UPDATE vagas SET ativo = 0 WHERE id = ?')->execute([$criados['vagas'][0]]);
    [$s, $html] = $http($g1, 'gestor', 'AdminVagasController', 'index');
    $check($s === 200 && str_contains($html, 'data-vagas-vazio="1"'), 'setor sem vagas: mensagem com caminho para a solicitação');
    $check($http($g1, 'gestor', 'AdminVagasController', 'create')[0] === 403, 'URL direta de nova vaga: 403');

    [$s, $html] = $http($g2, 'gestor', 'AdminSolicitacoesVagaController', 'create');
    $check($s === 200 && str_contains($html, "ZZGC a {$mk}") && str_contains($html, "ZZGC b {$mk}") && !str_contains($html, "ZZGC c {$mk}"), 'formulário oferece exatamente os setores gerenciados');
    $payload = static fn(int $setor): array => [
        'setor_id' => $setor, 'quantidade_vagas' => 1, 'cargo_id' => $cargo, 'tipo_vaga' => 'nova_posicao', 'tipo_contratacao' => 'pj',
        'salario_previsto' => 'R$ 5.000,00', 'previsto_orcamento' => '1', 'jornada_trabalho_id' => $jornada, 'escolaridade_minima' => 'medio',
        'nivel_responsabilidade' => 'operacional', 'urgencia' => 'media', 'data_prevista_inicio' => date('d/m/Y', strtotime('+30 days')),
        'entregas_esperadas' => str_repeat('Entrega detalhada da funcao com mais de cem caracteres para passar na validacao. ', 2),
    ];
    $solicitacoes = static fn(int $u): int => (int)$linha('SELECT COUNT(*) FROM solicitacoes_vaga WHERE solicitante_usuario_id = ?', [$u]);
    $http($g2, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($setorB));
    $check($solicitacoes($g2) === 1, 'Gestor novo cria a solicitação pela rota real');
    $sol = (int)$linha('SELECT id FROM solicitacoes_vaga WHERE solicitante_usuario_id = ?', [$g2]);
    $check($linha('SELECT status_fluxo FROM solicitacoes_vaga WHERE id = ?', [$sol]) === 'pendente_lider' && (int)$linha('SELECT lider_imediato_usuario_id FROM solicitacoes_vaga WHERE id = ?', [$sol]) === $rh, 'segue o fluxo de aprovação com o aprovador configurado');
    $http($g2, 'gestor', 'AdminSolicitacoesVagaController', 'approveLeader', ['decision' => 'aprovado'], [(string)$sol]);
    $check($linha('SELECT status_fluxo FROM solicitacoes_vaga WHERE id = ?', [$sol]) === 'pendente_lider', 'o Gestor não aprova a própria solicitação');
    [$s, $html] = $http($g2, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($setorC));
    $check($solicitacoes($g2) === 1 && str_contains($html, 'Selecione um Setor'), 'POST com setor não autorizado é recusado');
    [$s, $html] = $http($g2, 'gestor', 'AdminSolicitacoesVagaController', 'index');
    $check($s === 200 && str_contains($html, '/admin/solicitacoes-vaga/' . $sol), 'acompanha a própria solicitação');
    $check(in_array($http($g1, 'gestor', 'AdminSolicitacoesVagaController', 'show', [], [(string)$sol])[0], [403, 404], true), 'Gestor de outro setor não abre a solicitação pela URL');
    $http($g1, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($setorC));
    $check((int)$linha('SELECT setor_id FROM solicitacoes_vaga WHERE solicitante_usuario_id = ? ORDER BY id DESC LIMIT 1', [$g1]) === $setorA, 'um setor: o setor do POST é ignorado e vale o gerenciado');
    [$s, $html] = $http($g0, 'gestor', 'AdminSolicitacoesVagaController', 'store', $payload($setorA));
    $check($solicitacoes($g0) === 0 && str_contains($html, 'Configura'), 'sem setores: envio recusado com mensagem de configuração pendente');
    $http($admin, 'admin', 'AdminSolicitacoesVagaController', 'store', $payload($setorA) + ['solicitante_usuario_id' => (string)$g2]);
    $check($solicitacoes($g2) === 2, 'admin abre em nome do Gestor usando os setores gerenciados dele');
    $check($http($viewer, 'viewer', 'AdminSolicitacoesVagaController', 'store', $payload($setorA))[0] === 403 && $solicitacoes($viewer) === 0, 'Viewer não cria solicitação');
    $check($http($viewer, 'viewer', 'AdminVagasController', 'index')[0] === 403, 'Viewer não lista vagas administrativas');
    $check($http($rh, 'rh', 'AdminVagasController', 'index')[0] === 200 && $http($admin, 'admin', 'AdminVagasController', 'index')[0] === 200, 'RH e Admin seguem com acesso global');

    // ---------------------------------------------------------------- três estados
    echo "3. Herdar / permitir / negar\n";
    $salvar = static fn(int $alvo, array $estados, int $ator = 0, string $role = 'admin') => $http($ator ?: $admin, $role, 'AdminUsuariosController', 'updatePermissoes', ['permissao_estado' => $estados], [(string)$alvo]);
    $salvar($g1, [$idPerm('vagas.visualizar') => 'negar', $idPerm('candidaturas.visualizar') => 'permitir', $idPerm('pdi.visualizar') => 'herdar']);
    $check(!$pode($g1, 'vagas.visualizar') && $pode($g1, 'candidaturas.visualizar') && $pode($g1, 'pdi.visualizar'), 'negação, concessão e herança efetivas');
    $check($http($g1, 'gestor', 'AdminVagasController', 'index')[0] === 403, 'negação vale na requisição seguinte, sem novo login do administrador');
    $check((int)$linha('SELECT COUNT(*) FROM usuario_setores_gerenciados WHERE usuario_id = ?', [$g1]) === 1, 'concessão individual não amplia o escopo');
    $check(str_contains((string)$linha("SELECT details FROM auditoria_usuarios WHERE target_usuario_id = ? AND action = 'permissoes_update' ORDER BY id DESC LIMIT 1", [$g1]), 'retiradas: vagas.visualizar'), 'auditoria diz o que foi adicionado e retirado');
    [$s, $html] = $http($admin, 'admin', 'AdminUsuariosController', 'show', [], [(string)$g1]);
    $check(str_contains($html, 'data-prontidao="vagas" data-ok="0"'), 'checklist aponta a permissão negada');

    $antes = (int)$linha('SELECT COUNT(*) FROM usuario_permissoes_negadas WHERE usuario_id = ?', [$g1]);
    $salvar($g1, [$idPerm('vagas.criar') => 'permitir']);
    $salvar($g1, [$idPerm('vagas.visualizar') => 'talvez']);
    $check(!$pode($g1, 'vagas.criar') && (int)$linha('SELECT COUNT(*) FROM usuario_permissoes_negadas WHERE usuario_id = ?', [$g1]) === $antes, 'permissão incompatível forjada e estado inválido são recusados sem gravar');
    $check($salvar($g1, [$idPerm('vagas.visualizar') => 'herdar'], $rh, 'rh')[0] === 403, 'RH não altera permissões');
    $check($salvar($g1, [$idPerm('vagas.visualizar') => 'herdar'], $g1, 'gestor')[0] === 403, 'Gestor não altera as próprias permissões');
    $salvar($admin, [$idPerm('vagas.visualizar') => 'negar']);
    $check((int)$linha('SELECT COUNT(*) FROM usuario_permissoes_negadas WHERE usuario_id = ?', [$admin]) === 0, 'ninguém altera as próprias permissões (Admin incluso)');

    $http($admin, 'admin', 'AdminUsuariosController', 'updatePermissoes', ['restaurar' => '1'], [(string)$g1]);
    $check($pode($g1, 'vagas.visualizar') && !$pode($g1, 'candidaturas.visualizar') && (int)$linha('SELECT COUNT(*) FROM usuario_permissoes_negadas WHERE usuario_id = ?', [$g1]) === 0, 'restaurar volta ao padrão do perfil');

    // ---------------------------------------------------------------- usuário anterior à herança
    echo "4. Usuário já cadastrado: nada muda sozinho\n";
    $leg = $mkUser('legado', 'gestor');
    Authorization::sincronizar($leg, [$idPerm('colaboradores.visualizar')]);
    $check($pode($leg, 'colaboradores.visualizar') && !$pode($leg, 'vagas.visualizar') && !$pode($leg, 'solicitacao_vaga.criar'), 'acesso efetivo idêntico ao gravado');
    $visao = PermissaoMatrizService::excecoes('gestor', Authorization::idsAtribuidos($leg), [], false);
    $estados = [];
    foreach ($visao['areas'] as $area) {
        foreach ($area['modulos'] as $m) {
            foreach ($m['itens'] as $i) {
                $estados[$i['codigo']] = $i['estado'];
            }
        }
    }
    $check($estados['colaboradores.visualizar'] === 'permitir' && $estados['vagas.visualizar'] === 'negar' && $estados['candidaturas.visualizar'] === 'herdar' && $visao['efetivas'] === 1, 'a tela reproduz o acesso atual nos três estados');
    $http($admin, 'admin', 'AdminUsuariosController', 'updatePermissoes', ['restaurar' => '1'], [(string)$leg]);
    $check($pode($leg, 'vagas.visualizar') && $pode($leg, 'solicitacao_vaga.criar'), 'um clique aplica o padrão ao usuário antigo');

    $virou = $mkUser('virou', 'viewer');
    $http($admin, 'admin', 'AdminUsuariosController', 'updateRole', ['role' => 'gestor', 'voltar' => 'detalhe'], [(string)$virou]);
    $check($linha('SELECT role FROM usuarios WHERE id = ?', [$virou]) === 'gestor' && $pode($virou, 'solicitacao_vaga.criar'), 'quem passa a Gestor recebe o modelo do perfil');

    if ($falhas !== []) {
        throw new RuntimeException(count($falhas) . ' verificação(ões) falharam.');
    }
    echo "\nGESTOR_CADASTRO_COMPLETO_OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\nFALHA: " . $e->getMessage() . "\n");
    $exit = 1;
} finally {
    $st = $pdo->prepare('SELECT id FROM usuarios WHERE email LIKE ?');
    $st->execute([$mk . '.%@teste.local']);
    $usuarios = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    foreach ($usuarios as $u) {
        $st = $pdo->prepare('SELECT id FROM solicitacoes_vaga WHERE solicitante_usuario_id = ?');
        $st->execute([$u]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            foreach (['solicitacao_vaga_aprovacoes', 'solicitacao_vaga_beneficios', 'solicitacao_vaga_competencias', 'solicitacao_vaga_auditoria'] as $t) {
                $pdo->prepare("DELETE FROM {$t} WHERE solicitacao_id = ?")->execute([$sid]);
            }
            $pdo->prepare('DELETE FROM solicitacoes_vaga WHERE id = ?')->execute([$sid]);
        }
    }
    foreach ($usuarios as $u) {
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE target_usuario_id = ? OR actor_usuario_id = ?')->execute([$u, $u]);
        $pdo->prepare('UPDATE usuarios SET aprovador_usuario_id = NULL WHERE aprovador_usuario_id = ?')->execute([$u]);
    }
    foreach ($usuarios as $u) {
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$u]);
    }
    foreach ($criados['vagas'] as $id) {
        $pdo->prepare('DELETE FROM vagas WHERE id = ?')->execute([$id]);
    }
    foreach ($criados['cargos'] as $id) {
        $pdo->prepare('DELETE FROM cargos WHERE id = ?')->execute([$id]);
    }
    foreach ($criados['setores'] as $id) {
        $pdo->prepare('DELETE FROM setores WHERE id = ?')->execute([$id]);
    }
    foreach ($criados['jornadas'] as $id) {
        $pdo->prepare('DELETE FROM jornadas_trabalho WHERE id = ?')->execute([$id]);
    }
}
exit($exit ?? 0);

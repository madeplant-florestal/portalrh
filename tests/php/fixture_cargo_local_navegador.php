<?php

/**
 * Fixture (NÃO é teste) de tests/cargo-local-autorizado.spec.js: `criar <prefixo>` monta 3 Setores (FINANCEIRO, ADMINISTRATIVO e um
 * terceiro, todos com matriz oficial), um RH e um Gestor que gerencia os 3 (imprime JSON com os logins); `limpar <prefixo>` remove tudo,
 * inclusive o cargo cadastrado pela tela e as solicitações criadas. Só banco de desenvolvimento.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

[, $acao, $mk] = $argv + [1 => '', 2 => ''];
if (!in_array($acao, ['criar', 'limpar'], true) || !preg_match('/^zzcln[a-z0-9]{4,10}$/', $mk)) {
    fwrite(STDERR, "uso: criar|limpar zzclnXXXX\n");
    exit(1);
}
$pdo = Database::conn();

if ($acao === 'limpar') {
    $usuarios = $pdo->prepare('SELECT id FROM usuarios WHERE email LIKE ?');
    $usuarios->execute([$mk . '.%']);
    foreach ($usuarios->fetchAll(PDO::FETCH_COLUMN) as $u) {
        $sols = $pdo->prepare('SELECT id FROM solicitacoes_vaga WHERE solicitante_usuario_id = ?');
        $sols->execute([$u]);
        foreach ($sols->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            foreach (['solicitacao_vaga_aprovacoes', 'solicitacao_vaga_beneficios', 'solicitacao_vaga_competencias', 'solicitacao_vaga_auditoria'] as $t) {
                $pdo->prepare("DELETE FROM {$t} WHERE solicitacao_id = ?")->execute([$sid]);
            }
            $pdo->prepare('DELETE FROM solicitacoes_vaga WHERE id = ?')->execute([$sid]);
        }
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE target_usuario_id = ? OR actor_usuario_id = ?')->execute([$u, $u]);
        $pdo->prepare('UPDATE usuarios SET aprovador_usuario_id = NULL WHERE aprovador_usuario_id = ?')->execute([$u]);
        $pdo->prepare('DELETE FROM usuario_setores_gerenciados WHERE usuario_id = ?')->execute([$u]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$u]);
    }
    // vagas criadas pelo cadastro direto durante o teste (título carrega o prefixo)
    $vagas = $pdo->prepare('SELECT id FROM vagas WHERE titulo LIKE ?');
    $vagas->execute(['%' . $mk . '%']);
    foreach ($vagas->fetchAll(PDO::FETCH_COLUMN) as $v) {
        foreach (['vaga_beneficios', 'requisitos', 'candidaturas'] as $t) {
            $pdo->prepare("DELETE FROM {$t} WHERE vaga_id = ?")->execute([$v]);
        }
        $pdo->prepare('DELETE FROM vagas WHERE id = ?')->execute([$v]);
    }
    $cargos = $pdo->prepare('SELECT id FROM cargos WHERE slug LIKE ? OR nome LIKE ?');
    $cargos->execute(['%' . $mk . '%', '%' . $mk . '%']);
    foreach ($cargos->fetchAll(PDO::FETCH_COLUMN) as $c) {
        foreach (['cargo_setores', 'cargo_setores_metadados', 'cargo_setores_historico', 'cargo_faixas_salariais'] as $t) {
            $pdo->prepare("DELETE FROM {$t} WHERE cargo_id = ?")->execute([$c]);
        }
        $pdo->prepare('DELETE FROM cargos WHERE id = ?')->execute([$c]);
    }
    $setores = $pdo->prepare('SELECT id FROM setores WHERE slug LIKE ?');
    $setores->execute([$mk . '-%']);
    foreach ($setores->fetchAll(PDO::FETCH_COLUMN) as $s) {
        foreach (['cargo_setores', 'cargo_setores_metadados', 'cargo_setores_historico'] as $t) {
            $pdo->prepare("DELETE FROM {$t} WHERE setor_id = ?")->execute([$s]);
        }
        $pdo->prepare('DELETE FROM setores WHERE id = ?')->execute([$s]);
    }
    $pdo->prepare('DELETE FROM jornadas_trabalho WHERE nome LIKE ?')->execute(['%' . $mk . '%']);
    exit(0);
}

SchemaManager::ensure();
SolicitacaoVaga::ensureSchema();
$setor = static function (string $nome, int $n) use ($pdo, $mk): int {
    $pdo->prepare('INSERT INTO setores (codigo_setor, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
        ->execute(["L{$n}" . substr($mk, -5), "{$nome} {$mk}", "{$nome} {$mk}", "{$mk}-s{$n}", 'RHMADEPLANT']);
    return (int)$pdo->lastInsertId();
};
$fin = $setor('FINANCEIRO', 1);
$adm = $setor('ADMINISTRATIVO', 2);
$ter = $setor('TERCEIRO SETOR', 3);
// Cargo OFICIAL de apoio ligado aos 3 setores: dá matriz oficial a todos (nenhum cai no fallback administrativo).
$pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
    ->execute(['L1' . substr($mk, -5), "ANALISTA OFICIAL {$mk}", "ANALISTA OFICIAL {$mk}", "{$mk}-c1", 'RHMADEPLANT']);
$oficial = (int)$pdo->lastInsertId();
foreach ([$fin, $adm, $ter] as $s) {
    $pdo->prepare('INSERT INTO cargo_setores_metadados (cargo_id, setor_id, origem_metadados, sincronizado_em) VALUES (?,?,?,NOW())')->execute([$oficial, $s, 'RHCONTRATOS']);
}
$jornada = CadastroOrganizacional::create('jornadas_trabalho', ['nome' => "ZZCLN JORNADA {$mk}", 'ativo' => 1]);

$senha = 'Senha-Forte-123!';
$novo = static function (string $tag, string $role) use ($mk, $senha): int {
    $id = User::create("ZZCLN {$tag}", "{$mk}.{$tag}@teste.local", password_hash($senha, PASSWORD_BCRYPT), $role);
    User::setActiveStatus($id, true);
    return $id;
};
$rh = $novo('rh', 'rh');
$gestor = $novo('gestor', 'gestor');
$pdo->prepare('UPDATE usuarios SET permissoes_herdadas = 1, aprovador_usuario_id = ? WHERE id = ?')->execute([$rh, $gestor]);
foreach ([$fin, $adm, $ter] as $s) {
    $pdo->prepare('INSERT INTO usuario_setores_gerenciados (usuario_id, setor_id) VALUES (?, ?)')->execute([$gestor, $s]);
}
echo json_encode(['email' => "{$mk}.gestor@teste.local", 'rhEmail' => "{$mk}.rh@teste.local", 'senha' => $senha, 'financeiro' => $fin, 'administrativo' => $adm, 'terceiro' => $ter, 'jornada' => $jornada, 'prefixo' => $mk]) . "\n";

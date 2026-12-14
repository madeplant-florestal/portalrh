<?php

/**
 * Fixture (NÃO é teste) de tests/solicitacao-vaga-cargo-setor.spec.js: `criar <prefixo>` monta um Gestor com dois Setores gerenciados e
 * Cargos vinculados pelo cadastro do Portal (imprime JSON com o login); `limpar <prefixo>` remove tudo. Só banco de desenvolvimento.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

[, $acao, $mk] = $argv + [1 => '', 2 => ''];
if (!in_array($acao, ['criar', 'limpar'], true) || !preg_match('/^zzcsn[a-z0-9]{4,10}$/', $mk)) {
    fwrite(STDERR, "uso: criar|limpar zzcsnXXXX\n");
    exit(1);
}
$pdo = Database::conn();

if ($acao === 'limpar') {
    $pdo->prepare('DELETE FROM auditoria_usuarios WHERE target_usuario_id IN (SELECT id FROM usuarios WHERE email LIKE ?)')->execute([$mk . '.%']);
    $pdo->prepare('UPDATE usuarios SET aprovador_usuario_id = NULL WHERE email LIKE ?')->execute([$mk . '.%']);
    $pdo->prepare('DELETE FROM usuarios WHERE email LIKE ?')->execute([$mk . '.%']);
    if (CargoSetorRepository::autorizacaoDisponivel()) {
        $pdo->prepare('DELETE FROM cargo_setores_historico WHERE setor_id IN (SELECT id FROM setores WHERE slug LIKE ?)')->execute([$mk . '-%']);
    }
    $pdo->prepare('DELETE FROM cargos WHERE slug LIKE ?')->execute([$mk . '-%']);
    $pdo->prepare('DELETE FROM setores WHERE slug LIKE ?')->execute([$mk . '-%']);
    exit(0);
}

SchemaManager::ensure();
SolicitacaoVaga::ensureSchema();
$setor = static function (string $nome, int $n) use ($pdo, $mk): int {
    $pdo->prepare('INSERT INTO setores (codigo_setor, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
        ->execute(["N{$n}" . substr($mk, -6), "{$nome} {$mk}", "{$nome} {$mk}", "{$mk}-s{$n}", 'RHMADEPLANT']);
    return (int)$pdo->lastInsertId();
};
$cargo = static function (string $nome, int $n) use ($pdo, $mk): int {
    $pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
        ->execute(["N{$n}" . substr($mk, -6), "{$nome} {$mk}", "{$nome} {$mk}", "{$mk}-c{$n}", 'RHMADEPLANT']);
    return (int)$pdo->lastInsertId();
};
$a = $setor('MANUTENÇÃO', 1);
$b = $setor('MANUTENÇÃO PROSPECTA', 2);
$supervisor = $cargo('SUPERVISOR DE MANUTENCAO', 1);
$soProspecta = $cargo('SOLDADOR', 2);
$servico = new CargoSetorService();
$servico->vincularSetoresAoCargo($supervisor, [$a, $b]);
$servico->vincularSetoresAoCargo($soProspecta, [$b]);

$pendente = $cargo('ASSISTENTE CONTABIL', 3);
$pdo->prepare('INSERT INTO cargo_setores (cargo_id, setor_id) VALUES (?, ?)')->execute([$pendente, $a]); // como as cargas antigas: pendente

$senha = 'Senha-Forte-123!';
$novo = static function (string $tag, string $role) use ($mk, $senha): int {
    $id = User::create("ZZCSN {$tag}", "{$mk}.{$tag}@teste.local", password_hash($senha, PASSWORD_BCRYPT), $role);
    User::setActiveStatus($id, true);
    return $id;
};
$rh = $novo('rh', 'rh');
$gestor = $novo('gestor', 'gestor');
$pdo->prepare('UPDATE usuarios SET permissoes_herdadas = 1, aprovador_usuario_id = ? WHERE id = ?')->execute([$rh, $gestor]);
foreach ([$a, $b] as $s) {
    $pdo->prepare('INSERT INTO usuario_setores_gerenciados (usuario_id, setor_id) VALUES (?, ?)')->execute([$gestor, $s]);
}
echo json_encode(['email' => "{$mk}.gestor@teste.local", 'senha' => $senha, 'setorA' => $a, 'setorB' => $b, 'supervisor' => $supervisor, 'soProspecta' => $soProspecta, 'pendente' => $pendente, 'rhEmail' => "{$mk}.rh@teste.local"]) . "\n";

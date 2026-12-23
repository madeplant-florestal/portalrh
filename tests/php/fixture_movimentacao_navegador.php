<?php

/**
 * Fixture (NÃO é teste) de tests/movimentacao-pessoal-oficial.spec.js (P0-INT-A): `criar <prefixo>` monta 2 Setores com código oficial,
 * contratos oficiais (com e sem salário), RH, Gestor (gerencia só o setor A, com permissões do módulo) e Viewer com vínculo legado de gestor
 * (imprime JSON); `limpar <prefixo>` remove tudo. Só banco de desenvolvimento.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

[, $acao, $mk] = $argv + [1 => '', 2 => ''];
if (!in_array($acao, ['criar', 'limpar'], true) || !preg_match('/^zzmov[a-z0-9]{4,10}$/', $mk)) {
    fwrite(STDERR, "uso: criar|limpar zzmovXXXX\n");
    exit(1);
}
$pdo = Database::conn();

if ($acao === 'limpar') {
    $usuarios = $pdo->prepare('SELECT id FROM usuarios WHERE email LIKE ?');
    $usuarios->execute([$mk . '.%']);
    foreach ($usuarios->fetchAll(PDO::FETCH_COLUMN) as $u) {
        $movs = $pdo->prepare('SELECT id FROM movimentacoes_pessoal WHERE gestor_solicitante_usuario_id = ?');
        $movs->execute([$u]);
        foreach ($movs->fetchAll(PDO::FETCH_COLUMN) as $m) {
            $pdo->prepare('DELETE FROM movimentacoes_pessoal_auditoria WHERE movimentacao_id = ?')->execute([$m]);
            $pdo->prepare('DELETE FROM movimentacoes_pessoal WHERE id = ?')->execute([$m]);
        }
        foreach (['usuario_colaboradores', 'usuario_permissoes', 'usuario_setores_gerenciados', 'usuario_setores'] as $t) {
            $pdo->prepare("DELETE FROM {$t} WHERE usuario_id = ?")->execute([$u]);
        }
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE target_usuario_id = ? OR actor_usuario_id = ?')->execute([$u, $u]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$u]);
    }
    $ids = $pdo->prepare('SELECT id FROM colaboradores_metadados WHERE identificador LIKE ?');
    $ids->execute([$mk . '-%']);
    foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $m) {
        $pdo->prepare('DELETE FROM colaboradores WHERE metadados_id = ?')->execute([$m]);
        $pdo->prepare('DELETE FROM colaboradores_metadados WHERE id = ?')->execute([$m]);
    }
    $pdo->prepare('DELETE FROM cargos WHERE slug LIKE ?')->execute(['%' . $mk . '%']);
    $setores = $pdo->prepare('SELECT id FROM setores WHERE slug LIKE ?');
    $setores->execute([$mk . '-%']);
    foreach ($setores->fetchAll(PDO::FETCH_COLUMN) as $s) {
        $pdo->prepare('DELETE FROM usuario_setores_gerenciados WHERE setor_id = ?')->execute([$s]);
        $pdo->prepare('DELETE FROM setores WHERE id = ?')->execute([$s]);
    }
    exit(0);
}

SchemaManager::ensure();
MovimentacaoPessoal::ensureSchema();
$sufixo = substr($mk, -5);
$setor = static function (string $nome, int $n) use ($pdo, $mk, $sufixo): array {
    $cod = "S{$n}{$sufixo}";
    $pdo->prepare('INSERT INTO setores (codigo_setor, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
        ->execute([$cod, "{$nome} {$mk}", "{$nome} {$mk}", "{$mk}-s{$n}", 'RHMADEPLANT']);
    return [(int)$pdo->lastInsertId(), $cod];
};
[$sa, $codA] = $setor('SETOR A', 1);
[$sb, $codB] = $setor('SETOR B', 2);
$codCargo = 'C1' . $sufixo;
$pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
    ->execute([$codCargo, "CARGO OFICIAL {$mk}", "CARGO OFICIAL {$mk}", "{$mk}-c1", 'RHMADEPLANT']);

$n = 0;
$contrato = static function (string $nome, string $codSetor, ?string $salario) use ($pdo, $mk, $codCargo, &$n): void {
    $n++;
    $pdo->prepare(
        'INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, nome, empresa, unidade, codigo_setor, setor, cargo, codigo_cargo, admissao, data_inicio_cargo, ativo, salario_atual, origem_metadados)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?)'
    )->execute(["{$mk}-{$n}", 'ZZMOVEMP', 'UNI', 'MAT' . $n . substr($mk, -4), "P{$n}" . substr($mk, -4), $nome, 'Empresa Teste', 'Unidade', $codSetor, 'Setor', 'CARGO OFICIAL', $codCargo, '2020-02-03', '2022-05-10', $salario, 'RHMADEPLANT']);
};
$contrato('ADRIANO COM SALARIO', $codA, '3000.00');
$contrato('BEATRIZ SEM SALARIO', $codA, null);
$contrato('CARLOS OUTRO SETOR', $codB, '2900.00');

$senha = 'Senha-Forte-123!';
$novo = static function (string $tag, string $role) use ($mk, $senha): int {
    $id = User::create("ZZMOV {$tag}", "{$mk}.{$tag}@teste.local", password_hash($senha, PASSWORD_BCRYPT), $role);
    User::setActiveStatus($id, true);
    return $id;
};
$rh = $novo('rh', 'rh');
$gestor = $novo('gestor', 'gestor');
$viewer = $novo('viewer', 'viewer');
$permId = [];
foreach ($pdo->query('SELECT id, codigo FROM permissoes WHERE ativo = 1')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $permId[$r['codigo']] = (int)$r['id'];
}
foreach (['movimentacao_pessoal.visualizar', 'movimentacao_pessoal.criar', 'movimentacao_pessoal.editar', 'movimentacao_pessoal.assinar'] as $p) {
    $pdo->prepare('INSERT INTO usuario_permissoes (usuario_id, permissao_id) VALUES (?, ?)')->execute([$gestor, $permId[$p]]);
}
$pdo->prepare('INSERT INTO usuario_setores_gerenciados (usuario_id, setor_id) VALUES (?, ?)')->execute([$gestor, $sa]);
// Viewer com vínculo LEGADO de gestor (usuario_colaboradores.is_gestor = 1): continua Viewer.
$ext = ColaboradorExtensaoLocalService::obterOuCriar((int)$pdo->query("SELECT id FROM colaboradores_metadados WHERE identificador = '{$mk}-1'")->fetchColumn());
$pdo->prepare('INSERT INTO usuario_colaboradores (usuario_id, colaborador_id, is_gestor, is_rh, lider_colaborador_id, ativo) VALUES (?, ?, 1, 0, NULL, 1)')->execute([$viewer, (int)$ext['id']]);

echo json_encode(['senha' => $senha, 'rh' => "{$mk}.rh@teste.local", 'gestor' => "{$mk}.gestor@teste.local", 'viewer' => "{$mk}.viewer@teste.local", 'prefixo' => $mk]);

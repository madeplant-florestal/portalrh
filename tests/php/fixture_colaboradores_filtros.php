<?php

/**
 * Fixture (NÃO é teste): dados FICTÍCIOS do banco de DESENVOLVIMENTO para tests/colaboradores-filtros-multiplos.spec.js.
 * Uso: php fixture_colaboradores_filtros.php criar <prefixo>   → imprime JSON (admin, rh, gestor, senha)
 *      php fixture_colaboradores_filtros.php limpar <prefixo>
 * Cria 30 contratos "ZZMF" (cargos com acento, 3 setores, 2 empresas, sexos variados), 1 setor oficial ZZMFA, um admin, um RH e um
 * Gestor (permissão colaboradores.visualizar + Setor Gerenciado ZZMFA). Só toca em e-mails <prefixo>.*@teste.local e origem "zzmfe2e-teste".
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require_once __DIR__ . '/lib/ResiduosTeste.php';
require_once __DIR__ . '/support/limpeza_auditoria_setores_gerenciados.php';

[, $acao, $prefixo] = $argv + ['', '', ''];
if (!preg_match('/^zznav[a-z0-9]{4,12}$/', $prefixo)) {
    fwrite(STDERR, "prefixo inválido\n");
    exit(2);
}
$pdo = Database::conn();
ResiduosTeste::garantirAmbienteDeTeste($pdo);
$origem = 'zzmfe2e-teste';

$limpar = static function () use ($pdo, $prefixo, $origem): void {
    $st = $pdo->prepare('SELECT id FROM usuarios WHERE email LIKE ?');
    $st->execute([$prefixo . '.%@teste.local']);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    limparAuditoriaSetoresGerenciadosDeTeste($pdo, $ids);
    foreach ($ids as $id) {
        $pdo->prepare('DELETE FROM usuario_setores_gerenciados WHERE usuario_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE target_usuario_id = ? OR actor_usuario_id = ?')->execute([$id, $id]);
        $pdo->prepare('DELETE FROM usuario_permissoes WHERE usuario_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
    }
    $pdo->prepare('DELETE FROM colaboradores_metadados WHERE origem_metadados = ?')->execute([$origem]);
    $pdo->prepare('DELETE FROM setores WHERE origem_metadados = ?')->execute([$origem]);
};

if ($acao === 'limpar') {
    $limpar();
    echo "ok\n";
    exit(0);
}

$limpar(); // idempotente
$senha = 'Nav!Teste#2026x';
$hash = password_hash($senha, PASSWORD_BCRYPT);
$mk = static function (string $suf, string $role) use ($prefixo, $hash, $pdo): int {
    $id = User::create('ZZNAV ' . $suf, "{$prefixo}.{$suf}@teste.local", $hash, $role);
    User::setActiveStatus($id, true);
    $pdo->prepare('UPDATE usuarios SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = ?')->execute([$id]);
    return $id;
};
$admin = $mk('admin', 'admin');
$rh = $mk('rh', 'rh');
$gestor = $mk('gestor', 'viewer');

$pdo->prepare("INSERT INTO setores (codigo_setor, nome, descricao_oficial, slug, ativo, situacao_metadados, origem_metadados) VALUES ('ZZMFA', 'ZZMF Setor A', 'ZZMF Setor A', ?, 1, 'A', ?)")
    ->execute(['zzmf-a-' . uniqid(), $origem]);
$setorA = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO usuario_permissoes (usuario_id, permissao_id) SELECT ?, id FROM permissoes WHERE codigo = ?')->execute([$gestor, 'colaboradores.visualizar']);
(new UsuarioSetoresGerenciadosService())->definirSetoresGerenciados($gestor, [$setorA]);

$ins = $pdo->prepare(
    'INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, nome, empresa,
        codigo_setor, setor, cargo, codigo_cargo, sexo, admissao, demissao, ativo, ausente_na_origem, origem_metadados)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 0, ?)'
);
$cargos = ['ZZMF Análise Contábil', 'ZZMF Analista Fiscal', 'ZZMF Operador de Máquinas', 'ZZMF Técnico de Segurança'];
$setores = [['ZZMFA', 'ZZMF Setor A'], ['ZZMFB', 'ZZMF Setor B'], ['ZZMFC', 'ZZMF Setor C']];
$sexos = ['M', 'F', null];
for ($i = 1; $i <= 30; $i++) {
    [$cod, $setor] = $setores[$i % 3];
    $emp = $i % 2 === 0 ? 'ZZMFE1' : 'ZZMFE2';
    $ins->execute([
        "ZZMFE2E-{$i}", $emp, 'UNI', "ZZMFE2EC{$i}", "ZZMFE2EP{$i}", sprintf('ZZMF Pessoa %02d', $i), "ZZMF Empresa {$emp}",
        $cod, $setor, $cargos[$i % 4], 'ZZMFCG', $sexos[$i % 3], date('Y-m-d', strtotime('-400 days')),
        $i % 7 === 0 ? date('Y-m-d', strtotime('-20 days')) : null, $origem,
    ]);
}
echo json_encode(['senha' => $senha, 'admin' => "{$prefixo}.admin@teste.local", 'rh' => "{$prefixo}.rh@teste.local", 'gestor' => "{$prefixo}.gestor@teste.local"], JSON_UNESCAPED_UNICODE) . "\n";

<?php
// Fixture do E2E do BT-02 (somente banco LOCAL): `criar` gera cargo, talento disponível e imprime o JSON; `remover` apaga tudo "ZZBT2E".
if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../../app/core/bootstrap.php';
$pdo = Database::conn();
if (($argv[1] ?? '') === 'criar') {
    $pdo->exec("INSERT INTO cargos (codigo_cargo, nome, descricao_oficial, slug, ativo) VALUES ('ZE2E1', 'ZZBT2E ANALISTA SR', 'ZZBT2E ANALISTA SR', 'zzbt2e-analista-sr', 1)");
    $cargo = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO banco_talentos_cadastros (cpf, nome, email, telefone, experiencia, disponibilidade, status, expira_em, termo_versao)
                VALUES ('88800011122', 'ZZBT2E Talento', 'zzbt2e@teste.local', '67999990000', 'Experiência de teste.', 'disponivel', 'ativo', DATE_ADD(NOW(), INTERVAL 6 MONTH), 'teste')");
    $pdo->prepare('INSERT INTO banco_talentos_cargos_interesse (cadastro_id, cargo_id) VALUES (?, ?)')->execute([(int)$pdo->lastInsertId(), $cargo]);
    echo json_encode(['cargoId' => $cargo]);
    exit;
}
$pdo->exec("DELETE FROM vagas WHERE titulo LIKE 'ZZBT2E%'");
$pdo->exec("DELETE FROM banco_talentos_cadastros WHERE nome LIKE 'ZZBT2E%'");
$pdo->exec("DELETE FROM cargos WHERE nome LIKE 'ZZBT2E%'");
echo '{}';

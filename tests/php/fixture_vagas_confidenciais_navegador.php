<?php

/**
 * Fixture (NÃO é teste): cria/limpa, no banco de DESENVOLVIMENTO, os dados ZZVC* do teste de navegador das vagas confidenciais
 * (tests/vagas-confidenciais.spec.js): usuários RH/Gestor/Viewer, setor, uma vaga pública e uma vaga confidencial pré-existente com candidatura.
 * Uso: php fixture_vagas_confidenciais_navegador.php criar <prefixo>  → imprime JSON | limpar <prefixo>
 */

require __DIR__ . '/../../app/core/bootstrap.php';
require_once __DIR__ . '/lib/ResiduosTeste.php';

[, $acao, $prefixo] = $argv + ['', '', ''];
if (!preg_match('/^zzvc[a-z0-9]{4,12}$/', $prefixo)) {
    fwrite(STDERR, "prefixo inválido\n");
    exit(2);
}
$pdo = Database::conn();
ResiduosTeste::garantirAmbienteDeTeste($pdo);

if ($acao === 'limpar') {
    $st = $pdo->prepare('SELECT id FROM vagas WHERE titulo LIKE ?');
    $st->execute(["ZZVC %{$prefixo}%"]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->prepare('DELETE FROM candidaturas WHERE vaga_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM vaga_visibilidade_auditoria WHERE vaga_id = ?')->execute([$id]);
        try { $pdo->prepare('DELETE FROM vaga_setor_auditoria WHERE vaga_id = ?')->execute([$id]); } catch (Throwable $e) {}
        $pdo->prepare('DELETE FROM vagas WHERE id = ?')->execute([$id]);
    }
    $st = $pdo->prepare('SELECT id FROM usuarios WHERE email LIKE ?');
    $st->execute([$prefixo . '.%@teste.local']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->prepare('DELETE FROM usuario_setores_gerenciados WHERE usuario_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE target_usuario_id = ? OR actor_usuario_id = ?')->execute([$id, $id]);
        $pdo->prepare('DELETE FROM usuario_permissoes WHERE usuario_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
    }
    $pdo->prepare("DELETE FROM setores WHERE slug LIKE ? AND origem_metadados = 'zz-teste'")->execute([$prefixo . '-%']);
    $pdo->prepare("DELETE FROM candidaturas WHERE email LIKE ?")->execute(["%@{$prefixo}.teste.local"]);
    echo "ok\n";
    exit(0);
}

$senha = 'Nav!Teste#2026x';
$hash = password_hash($senha, PASSWORD_BCRYPT);
$mkUser = static function (string $suf, string $role, array $perms = [], array $setoresIds = []) use ($prefixo, $hash, $pdo): int {
    $id = User::create('ZZVC ' . $suf, "{$prefixo}.{$suf}@teste.local", $hash, $role);
    User::setActiveStatus($id, true);
    $pdo->prepare('UPDATE usuarios SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = ?')->execute([$id]);
    foreach ($perms as $c) {
        $pdo->prepare('INSERT INTO usuario_permissoes (usuario_id, permissao_id) SELECT ?, id FROM permissoes WHERE codigo = ?')->execute([$id, $c]);
    }
    foreach ($setoresIds as $s) {
        $pdo->prepare('INSERT INTO usuario_setores_gerenciados (usuario_id, setor_id) VALUES (?, ?)')->execute([$id, $s]);
    }
    return $id;
};
$codigo = substr('V' . strtoupper(substr(md5($prefixo), 0, 5)), 0, 8);
$pdo->prepare("INSERT INTO setores (codigo_setor, nome, slug, ativo, origem_metadados) VALUES (?, ?, ?, 1, 'zz-teste')")->execute([$codigo, "ZZVC Setor {$prefixo}", "{$prefixo}-s1"]);
$setor = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO vagas (titulo, descricao, requisitos, area, local, ativo, setor_id) VALUES (?, 'Descricao publica', 'Requisitos publicos', 'ZZ', 'Cuiaba', 1, ?)")->execute(["ZZVC Publica {$prefixo}", $setor]);
$vPub = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO vagas (titulo, descricao, requisitos, area, local, ativo, setor_id, visibilidade, recebimento_confidencial) VALUES (?, 'Descricao oculta', 'Requisitos ocultos', 'ZZ', 'Cuiaba', 0, ?, 'confidencial', 1)")->execute(["ZZVC Oculta {$prefixo}", $setor]);
$vConf = (int)$pdo->lastInsertId();
VagaLinkConfidencialService::garantirLink($vConf, null);
$stage = (int)$pdo->query("SELECT id FROM pipeline_stages WHERE slug = 'triagem-rh'")->fetchColumn();
$pdo->prepare("INSERT INTO candidaturas (vaga_id, nome, email, telefone, cpf, cargo_pretendido, experiencia, pdf_path, stage_id) VALUES (?, ?, ?, '11987654321', ?, 'X', 'Y', 'zzvc.pdf', ?)")
    ->execute([$vConf, "CandidatoOculto {$prefixo}", "oculto@{$prefixo}.teste.local", (string)random_int(10000000000, 99999999999), $stage]);
$leitura = ['vagas.visualizar', 'candidaturas.visualizar'];
$ids = [
    'rh' => $mkUser('rh', 'rh'),
    'gestor' => $mkUser('gestor', 'gestor', $leitura, [$setor]),
    'viewer' => $mkUser('viewer', 'viewer', ['candidaturas.visualizar'], [$setor]),
];
echo json_encode([
    'senha' => $senha,
    'emails' => ['rh' => "{$prefixo}.rh@teste.local", 'gestor' => "{$prefixo}.gestor@teste.local", 'viewer' => "{$prefixo}.viewer@teste.local"],
    'setorNome' => "ZZVC Setor {$prefixo}",
    'vagaPublica' => "ZZVC Publica {$prefixo}", 'vagaPublicaId' => $vPub,
    'vagaOculta' => "ZZVC Oculta {$prefixo}", 'vagaOcultaId' => $vConf,
    'candidatoOculto' => "CandidatoOculto {$prefixo}",
], JSON_UNESCAPED_UNICODE) . "\n";

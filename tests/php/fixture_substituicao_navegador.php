<?php

/**
 * Fixture (NÃO é teste) de tests/solicitacao-vaga-substituicao.spec.js: `criar <prefixo>` monta 2 Setores com código oficial, um Gestor que
 * gerencia os 2 e contratos em colaboradores_metadados (imprime JSON); `limpar <prefixo>` remove tudo (inclusive linhas locais materializadas
 * e solicitações criadas pela tela). Só banco de desenvolvimento.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

[, $acao, $mk] = $argv + [1 => '', 2 => ''];
if (!in_array($acao, ['criar', 'limpar'], true) || !preg_match('/^zzsub[a-z0-9]{4,10}$/', $mk)) {
    fwrite(STDERR, "uso: criar|limpar zzsubXXXX\n");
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
        $pdo->prepare('DELETE FROM usuario_setores WHERE usuario_id = ?')->execute([$u]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$u]);
    }
    $ids = $pdo->prepare('SELECT id FROM colaboradores_metadados WHERE identificador LIKE ?');
    $ids->execute([$mk . '-%']);
    foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $m) {
        $pdo->prepare('DELETE FROM colaboradores WHERE metadados_id = ?')->execute([$m]);
        $pdo->prepare('DELETE FROM colaboradores_metadados WHERE id = ?')->execute([$m]);
    }
    $cargos = $pdo->prepare('SELECT id FROM cargos WHERE slug LIKE ?');
    $cargos->execute(['%' . $mk . '%']);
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
        $pdo->prepare('DELETE FROM centros_custo WHERE setor_id = ?')->execute([$s]);
        $pdo->prepare('DELETE FROM setores WHERE id = ?')->execute([$s]);
    }
    $pdo->prepare('DELETE FROM jornadas_trabalho WHERE nome LIKE ?')->execute(['%' . $mk . '%']);
    exit(0);
}

SchemaManager::ensure();
SolicitacaoVaga::ensureSchema();
$sufixo = substr($mk, -5);
$setor = static function (string $nome, int $n) use ($pdo, $mk, $sufixo): array {
    $cod = "S{$n}{$sufixo}";
    $pdo->prepare('INSERT INTO setores (codigo_setor, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
        ->execute([$cod, "{$nome} {$mk}", "{$nome} {$mk}", "{$mk}-s{$n}", 'RHMADEPLANT']);
    return [(int)$pdo->lastInsertId(), $cod];
};
[$man, $codMan] = $setor('MANUTENCAO', 1);
[$fro, $codFro] = $setor('FROTA', 2);
$codCargo = 'C1' . $sufixo;
$pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, descricao_oficial, slug, ativo, origem_metadados) VALUES (?,?,?,?,1,?)')
    ->execute([$codCargo, "ANALISTA OFICIAL {$mk}", "ANALISTA OFICIAL {$mk}", "{$mk}-c1", 'RHMADEPLANT']);
$cargo = (int)$pdo->lastInsertId();
foreach ([$man, $fro] as $s) {
    $pdo->prepare('INSERT INTO cargo_setores_metadados (cargo_id, setor_id, origem_metadados, sincronizado_em) VALUES (?,?,?,NOW())')->execute([$cargo, $s, 'RHCONTRATOS']);
}
$jornada = CadastroOrganizacional::create('jornadas_trabalho', ['nome' => "ZZSUB JORNADA {$mk}", 'ativo' => 1]);

$n = 0;
$contrato = static function (string $nome, string $codSetor, string $cargoNome, ?string $demissao) use ($pdo, $mk, $codCargo, &$n): void {
    $n++;
    $pdo->prepare(
        'INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, nome, empresa, unidade, codigo_setor, setor, cargo, codigo_cargo, admissao, demissao, ativo, origem_metadados)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute(["{$mk}-{$n}", 'ZZSUBEMP', 'UNI', 'MAT' . $n . substr($mk, -4), "P{$n}" . substr($mk, -4), $nome, 'Empresa Teste', 'Unidade', $codSetor, 'Setor', $cargoNome, $codCargo, '2020-02-03', $demissao, $demissao === null ? 1 : 0, 'RHMADEPLANT']);
};
$contrato('ADRIANO SOARES', $codMan, 'MECANICO', null);
$contrato('BEATRIZ LIMA', $codMan, 'ELETRICISTA', null);
$contrato('CARLOS PEREIRA', $codMan, 'SOLDADOR', null);
$contrato('DANIEL ROCHA', $codMan, 'AUXILIAR DE MANUTENCAO', date('Y-m-d', strtotime('-20 days')));
$contrato('ELAINE FARIAS', $codMan, 'LUBRIFICADOR', null);
$contrato('FABIO MOTORISTA', $codFro, 'MOTORISTA', null);
// Transferência contínua: origem em MANUTENCAO (ausente na origem, sem demissão) e destino em FROTA (outra empresa, mesma admissão, mesmo CPF).
$contrato('GABRIELA TRANSFERIDA', $codMan, 'LIDER DE TURNO', null);
$contrato('GABRIELA TRANSFERIDA', $codFro, 'LIDER DE FROTA', null);
$cpfT = '9' . str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT) . '7';
$pdo->prepare('UPDATE colaboradores_metadados SET ausente_na_origem = 1, ausente_desde = NOW(), cpf = ? WHERE identificador = ?')->execute([$cpfT, "{$mk}-7"]);
$pdo->prepare("UPDATE colaboradores_metadados SET codigo_empresa = 'ZZSUBEMP2', cpf = ? WHERE identificador = ?")->execute([$cpfT, "{$mk}-8"]);

$senha = 'Senha-Forte-123!';
$novo = static function (string $tag, string $role) use ($mk, $senha): int {
    $id = User::create("ZZSUB {$tag}", "{$mk}.{$tag}@teste.local", password_hash($senha, PASSWORD_BCRYPT), $role);
    User::setActiveStatus($id, true);
    return $id;
};
$rh = $novo('rh', 'rh');
$gestor = $novo('gestor', 'gestor');
$pdo->prepare('UPDATE usuarios SET permissoes_herdadas = 1, aprovador_usuario_id = ?, pode_solicitar_vaga = 1 WHERE id = ?')->execute([$rh, $gestor]);
foreach ([$man, $fro] as $s) {
    $pdo->prepare('INSERT INTO usuario_setores_gerenciados (usuario_id, setor_id) VALUES (?, ?)')->execute([$gestor, $s]);
    $pdo->prepare("INSERT IGNORE INTO usuario_setores (usuario_id, setor_id, principal, origem) VALUES (?, ?, 0, 'MANUAL')")->execute([$gestor, $s]);
}
// Solicitação de substituição JÁ APROVADA (colaborador: DANIEL ROCHA, desligado) para o teste de retificação pelo RH.
$cargoItem = null;
foreach ((new CargoSetorMetadadosRepository())->cargosPorSetor($man) as $it) {
    if ((int)$it['id'] === $cargo) { $cargoItem = $it; break; }
}
$metaDaniel = (int)$pdo->query("SELECT id FROM colaboradores_metadados WHERE identificador = '{$mk}-4'")->fetchColumn();
$solicitacao = SolicitacaoVaga::create([
    'setor_id' => $man, 'quantidade_vagas' => 1, 'cargo_id' => $cargo, 'tipo_vaga' => 'substituicao', 'tipo_contratacao' => 'clt',
    'salario_previsto' => 'R$ ' . number_format((float)($cargoItem['salario_min'] ?? 2000), 2, ',', '.'), 'previsto_orcamento' => '1',
    'jornada_trabalho_id' => $jornada, 'turno' => 'diurno', 'escolaridade_minima' => 'medio', 'formacao_academica' => 'Ensino médio',
    'experiencia_necessaria' => 'Experiência prévia na área de manutenção industrial.',
    'entregas_esperadas' => str_repeat('Resultado esperado com aderência aos indicadores da área e conformidade com as políticas internas. ', 2),
    'nivel_responsabilidade' => 'operacional', 'data_prevista_inicio' => date('d/m/Y', strtotime('+25 days')), 'urgencia' => 'media',
    'data_limite_fechamento' => date('d/m/Y', strtotime('+40 days')), 'motivo_saida' => 'desligamento', 'substituido_metadados_id' => (string)$metaDaniel,
    'maquina_operada' => !empty($cargoItem['requires_machine_description']) ? 'Harvester' : '',
], $gestor, '127.0.0.1');
$pdo->prepare("UPDATE solicitacoes_vaga SET status_fluxo = 'aprovada' WHERE id = ?")->execute([$solicitacao]);

echo json_encode(['solicitacao' => $solicitacao, 'rhEmail' => "{$mk}.rh@teste.local", 'email' => "{$mk}.gestor@teste.local", 'senha' => $senha, 'manutencao' => $man, 'frota' => $fro, 'jornada' => $jornada, 'cargo' => $cargo, 'prefixo' => $mk]);

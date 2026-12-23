<?php

/**
 * Integração — P0-INT-A: Movimentação de Pessoal sobre a FONTE OFICIAL (colaboradores_metadados) e sem dados sintéticos.
 * Provas: (1) acessar/listar repetidamente não grava nada; (2) nenhuma matrícula/salário/data/avaliação fictícia nasce de tela ou rotina;
 * (3) contrato oficial sem linha local grava (materialização sob demanda); (4) desligado com `ativo=1` local, transferência (origem), ausente
 * e admissão futura são recusados no servidor; (5) divergência setor/cargo local × oficial: vale o oficial; (6) POST forjado é ignorado;
 * (7) Gestor: só setores gerenciados (vários setores, outro setor), Viewer fora (inclusive com vínculo legado de gestor), sem salário;
 * (8) salário desconhecido: rascunho permitido, nada calculado, assinatura de mérito/promoção bloqueada, sem substituto (mínimo/piso/zero);
 * (9) sem salário/colaboradores no HTML/JSON; (10) assinatura do gestor/RH com revalidação; (11) registros históricos preservados.
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require __DIR__ . '/fixture_setor_gerenciado.php';

SchemaManager::ensure();
MovimentacaoPessoal::ensureSchema();
$pdo = Database::conn();
$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};
$valor = static function (string $sql, array $p = []) use ($pdo): mixed {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
};
$renderizar = static function (callable $acao): string {
    ob_start();
    try {
        $acao();
    } finally {
        $html = ob_get_clean();
    }
    return $html;
};

$suf = substr(md5(uniqid('', true)), 0, 5);
$c = ['usuarios' => [], 'setores' => [], 'metadados' => [], 'cargos' => [], 'avaliacoes' => []];
$senha = password_hash('irrelevante', PASSWORD_BCRYPT);
$permId = [];
foreach ($pdo->query('SELECT id, codigo FROM permissoes WHERE ativo = 1')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $permId[$r['codigo']] = (int)$r['id'];
}
// Estado preexistente (o teste não pode alterá-lo).
$locaisAntes = (int)$valor('SELECT COUNT(*) FROM colaboradores');
$movAntes = (string)$valor("SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', id, colaborador_id, matricula_snapshot, salario_atual_snapshot, status_fluxo) ORDER BY id)) FROM movimentacoes_pessoal");
$avalLocaisAntes = (int)$valor('SELECT COUNT(*) FROM colaborador_avaliacoes');

$novoUsuario = static function (string $ap, string $role, array $perms) use ($pdo, $senha, $suf, &$c, $permId): int {
    $pdo->prepare('INSERT INTO usuarios (nome, email, senha_hash, role, is_supervisor, email_verified_at) VALUES (?, ?, ?, ?, 0, NOW())')
        ->execute(['ZZMO ' . $ap, strtolower($ap) . '.zzmo.' . $suf . '@teste.local', $senha, $role]);
    $id = (int)$pdo->lastInsertId();
    $c['usuarios'][] = $id;
    foreach ($perms as $p) {
        $pdo->prepare('INSERT INTO usuario_permissoes (usuario_id, permissao_id) VALUES (?, ?)')->execute([$id, $permId[$p]]);
    }
    return $id;
};
$n = 0;
$contrato = static function (string $nome, string $codSetor, string $matricula, string $codCargo, ?string $demissao, ?int $ativo, string $admissao, ?string $salario) use ($pdo, $suf, &$c, &$n): int {
    $n++;
    $pdo->prepare(
        'INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, nome, empresa, unidade, codigo_setor, setor, cargo, codigo_cargo, admissao, data_inicio_cargo, demissao, ativo, salario_atual, origem_metadados)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute(["ZZMO{$suf}-{$n}", 'ZZMOEMP', 'UNI', $matricula, 'PZ' . $n . $suf, $nome, 'ZZMO Empresa', 'ZZMO Unidade', $codSetor, 'ZZMO Setor', 'CARGO OFICIAL', $codCargo, $admissao, $admissao, $demissao, $ativo, $salario, 'RHMADEPLANT']);
    $id = (int)$pdo->lastInsertId();
    $c['metadados'][] = $id;
    return $id;
};
$base = static fn(int $metadadosId, string $tipo = 'transferencia', array $extra = []): array => $extra + [
    'tipo_movimentacao' => $tipo,
    'data_solicitacao' => date('d/m/Y'),
    'colaborador_metadados_id' => $metadadosId,
    'nova_area_setor_id' => $GLOBALS['setorDestino'],
    'novo_cargo_id' => $GLOBALS['cargoNovo'],
    'novo_salario' => 'R$ 4.000,00',
    'data_prevista_mudanca' => date('d/m/Y', strtotime('+20 days')),
    'justificativa' => 'Evolução consistente, ampliação de escopo e necessidade do negócio devidamente evidenciadas pelo gestor.',
    'entregas_ultimos_6_meses' => 'Entregas críticas concluídas.',
    'resultados_atingidos' => 'Metas atingidas.',
    'pronto_proximo_nivel' => 'Sim, pronto.',
    'existe_orcamento_aprovado' => 'sim',
    'posicao_atual_sera' => 'extinta',
    'existe_risco_perda' => '0',
];
$comoUsuario = static function (int $id, string $role, bool $sup = false): void {
    $_SESSION['user'] = true;
    $_SESSION['user_id'] = $id;
    $_SESSION['user_role'] = $role;
    $_SESSION['user_name'] = 'ZZMO';
    $_SESSION['user_is_supervisor'] = $sup ? 1 : 0;
    $_GET = [];
};
$avaliacao = static function (int $metadadosId, int $gestorId) use ($pdo, &$c): int {
    $agora = date('Y-m-d H:i:s');
    $pdo->prepare(
        'INSERT INTO avaliacoes_desempenho (
            metadados_id, snap_nome, snap_codigo_empresa, snap_empresa, snap_codigo_unidade, snap_unidade,
            snap_codigo_setor, snap_setor, snap_codigo_cargo, snap_cargo, snap_admissao,
            gestor_usuario_id, gestor_nome_snapshot, ciclo, periodo_inicio, periodo_fim,
            status, data_realizacao, resultado_final, criado_por_usuario_id, criado_em, atualizado_em
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'concluido\', ?, \'atende_expectativas\', ?, ?, ?)'
    )->execute([
        $metadadosId, 'ZZMO', 'ZZMOEMP', 'ZZMO Empresa', 'UNI', 'ZZMO Unidade', 'ST', 'ZZMO Setor', 'CG', 'CARGO', date('Y-m-d', strtotime('-400 days')),
        $gestorId, 'ZZMO Gestor', 'ZZMO-Fix', date('Y-m-d', strtotime('-30 days')), date('Y-m-d', strtotime('-1 day')), $agora, $gestorId, $agora, $agora,
    ]);
    $id = (int)$pdo->lastInsertId();
    $c['avaliacoes'][] = $id;
    return $id;
};

try {
    // ---- 0. a rotina sintética não existe mais ----
    $fonteModel = (string)file_get_contents(__DIR__ . '/../../app/models/MovimentacaoPessoal.php');
    $check(!str_contains($fonteModel, 'seedReferenceData') && !str_contains($fonteModel, 'gerado automaticamente') && !str_contains($fonteModel, '2500') && !preg_match("/'MP'\\s*,\\s*LPAD|CONCAT\\('MP'/", $fonteModel), '(0) MovimentacaoPessoal não contém mais seedReferenceData, matrícula "MP######", salário 2500, nem avaliação gerada automaticamente');

    // ---- fixtures ----
    $codA = 'MA' . $suf; $codB = 'MB' . $suf; $codC = 'MC' . $suf;
    $sA = zzSetorTeste($pdo, $codA, 'ZZMO'); $c['setores'][] = $sA;
    $sB = zzSetorTeste($pdo, $codB, 'ZZMO'); $c['setores'][] = $sB;
    $sC = zzSetorTeste($pdo, $codC, 'ZZMO'); $c['setores'][] = $sC;
    $codCargo = 'MG' . $suf;
    $pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, slug, ativo, origem_metadados) VALUES (?, ?, ?, 1, ?)')->execute([$codCargo, 'ZZMO CARGO ' . $suf, 'zzmo-cargo-' . $suf, 'RHMADEPLANT']);
    $cargoOficialId = (int)$pdo->lastInsertId(); $c['cargos'][] = $cargoOficialId;
    $pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, slug, ativo, origem_metadados) VALUES (?, ?, ?, 1, ?)')->execute(['MN' . $suf, 'ZZMO CARGO NOVO ' . $suf, 'zzmo-cargo-novo-' . $suf, 'RHMADEPLANT']);
    $GLOBALS['cargoNovo'] = (int)$pdo->lastInsertId(); $c['cargos'][] = $GLOBALS['cargoNovo'];
    $GLOBALS['setorDestino'] = $sC;

    $perms = ['movimentacao_pessoal.visualizar', 'movimentacao_pessoal.criar', 'movimentacao_pessoal.editar', 'movimentacao_pessoal.assinar'];
    $rh = $novoUsuario('rh', 'rh', []);
    $gA = $novoUsuario('gestora', 'gestor', $perms);      // gerencia só A
    $gAB = $novoUsuario('gestorab', 'gestor', $perms);    // gerencia A e B
    $gSem = $novoUsuario('gestorsemperm', 'gestor', []);  // gerencia A, sem permissão do módulo
    $viewer = $novoUsuario('viewer', 'viewer', []);
    zzGerenciar($pdo, $gA, $sA);
    zzGerenciar($pdo, $gAB, $sA);
    zzGerenciar($pdo, $gAB, $sB);
    zzGerenciar($pdo, $gSem, $sA);

    $hoje = new DateTimeImmutable('today');
    $adm = '2020-02-10';
    $mAna = $contrato('ZZMO ANA ' . $suf, $codA, 'M1' . $suf, $codCargo, null, 1, $adm, '3000.00');
    $mSemSal = $contrato('ZZMO SEMSAL ' . $suf, $codA, 'M2' . $suf, $codCargo, null, 1, $adm, null);
    $mZero = $contrato('ZZMO ZERO ' . $suf, $codA, 'M3' . $suf, $codCargo, null, 1, $adm, '0.00');
    $mDes = $contrato('ZZMO DESLIGADO ' . $suf, $codA, 'M4' . $suf, $codCargo, $hoje->modify('-10 days')->format('Y-m-d'), 0, $adm, '2800.00');
    $mDud = $contrato('ZZMO DUDA ' . $suf, $codB, 'M5' . $suf, $codCargo, null, 1, $adm, '2900.00');
    $mEli = $contrato('ZZMO ELIAS ' . $suf, $codC, 'M6' . $suf, $codCargo, null, 1, $adm, '2700.00');
    $mFut = $contrato('ZZMO FUTURO ' . $suf, $codA, 'M7' . $suf, $codCargo, null, 1, $hoje->modify('+30 days')->format('Y-m-d'), '2500.00');
    $mAus = $contrato('ZZMO AUSENTE ' . $suf, $codA, 'M8' . $suf, $codCargo, null, 1, $adm, '2500.00');
    $pdo->prepare('UPDATE colaboradores_metadados SET ausente_na_origem = 1, ausente_desde = NOW() WHERE id = ?')->execute([$mAus]);
    $cpfT = '9' . str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT) . '7';
    $mTra = $contrato('ZZMO TRANSF ' . $suf, $codA, 'M9' . $suf, $codCargo, null, 1, '2021-03-01', '2600.00');
    $mTraDest = $contrato('ZZMO TRANSF ' . $suf, $codC, 'M10' . $suf, $codCargo, null, 1, '2021-03-01', '2600.00');
    $pdo->prepare('UPDATE colaboradores_metadados SET ausente_na_origem = 1, ausente_desde = NOW(), cpf = ? WHERE id = ?')->execute([$cpfT, $mTra]);
    $pdo->prepare("UPDATE colaboradores_metadados SET codigo_empresa = 'ZZMOEMP2', cpf = ? WHERE id = ?")->execute([$cpfT, $mTraDest]);
    ContratoSituacaoService::reiniciarMemoria();
    $check((int)$sA !== (int)$codA, '(0) ids locais de setor/cargo ≠ códigos oficiais (a correspondência é por código)');

    // ---- 1. acessar repetidamente não grava dados cadastrais ----
    $antesLocal = (string)$valor("SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', id, IFNULL(matricula,'N'), IFNULL(codigo,'N'), IFNULL(salario_atual,'N'), IFNULL(data_admissao,'N'), IFNULL(data_inicio_cargo,'N')) ORDER BY id)) FROM colaboradores");
    for ($i = 0; $i < 3; $i++) {
        MovimentacaoPessoal::ensureSchema();
        MovimentacaoPessoal::formDependencies($rh, false);
        MovimentacaoPessoal::listForUser($rh, 'rh', false);
        Colaborador::countAll();
        AvaliacaoDesempenho::ensureSchema();
    }
    $depoisLocal = (string)$valor("SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', id, IFNULL(matricula,'N'), IFNULL(codigo,'N'), IFNULL(salario_atual,'N'), IFNULL(data_admissao,'N'), IFNULL(data_inicio_cargo,'N')) ORDER BY id)) FROM colaboradores");
    $check($antesLocal === $depoisLocal && (int)$valor('SELECT COUNT(*) FROM colaboradores') === $locaisAntes, '(1) acesso repetido (ensureSchema, formulário, listagem): nenhuma matrícula/código/salário/data é criado ou alterado em colaboradores');
    $check((int)$valor('SELECT COUNT(*) FROM colaborador_avaliacoes') === $avalLocaisAntes && (int)$valor("SELECT COUNT(*) FROM colaborador_avaliacoes WHERE resumo LIKE 'Registro inicial gerado automaticamente%'") === (int)$valor("SELECT COUNT(*) FROM colaborador_avaliacoes WHERE resumo LIKE 'Registro inicial gerado automaticamente%'") && (int)$valor('SELECT COUNT(*) FROM colaborador_avaliacoes') === $avalLocaisAntes, '(1) nenhuma avaliação fictícia é criada (tabela de avaliações locais inalterada)');

    // ---- 2. HTML/JSON sem colaboradores, salário nem avaliações ----
    $deps = MovimentacaoPessoal::formDependencies($rh, false);
    $json = json_encode($deps);
    $check(!isset($deps['colaboradores']) && !str_contains($json, 'salario') && !str_contains($json, 'avaliacoes'), '(2) formDependencies não carrega colaboradores, salários nem avaliações (nem faixas salariais dos cargos)');
    $comoUsuario($rh, 'rh');
    $htmlRh = $renderizar(static fn() => (new AdminMovimentacoesPessoalController())->create());
    $check(str_contains($htmlRh, 'data-movimentacao-colaborador-busca="1"') && !str_contains($htmlRh, 'ZZMO ANA') && !preg_match('/name="(salario_atual_snapshot|percentual_aumento|aumento_mensal|impacto_anual|setor_id|colaborador_id|cargo_atual_id|matricula_snapshot)"/', $htmlRh) && !str_contains($htmlRh, '3000'), '(2) formulário (RH): busca sob demanda; nenhum colaborador, salário nem campo derivado (hidden) no HTML');
    $payloadRh = [];
    if (preg_match('#<script type="application/json" data-movimentacao-payload="1">(.*?)</script>#s', $htmlRh, $mm)) {
        $payloadRh = json_decode($mm[1], true) ?: [];
    }
    $check(!isset($payloadRh['colaboradores']) && !preg_match('/avaliac|"salario_|[0-9]{4}\\.[0-9]{2}/i', str_replace('pode_ver_salario', '', (string)($mm[1] ?? ''))), '(2) JSON de inicialização sem colaboradores, valores de salário nem avaliações (só o indicador booleano pode_ver_salario)');

    // ---- 3. endpoints de busca/detalhe: escopo, elegibilidade, salário individual ----
    // header() após saída em CLI emite Warning dentro do buffer: o JSON começa no primeiro '{'.
    $jsonDe = static function (string $o): array {
        $p = strpos($o, '{');
        return $p === false ? [] : (json_decode(substr($o, $p), true) ?: []);
    };
    $busca = static function (int $uid, string $role, string $q) use ($comoUsuario, $renderizar, $jsonDe): array {
        $comoUsuario($uid, $role);
        $_GET = ['q' => $q];
        $o = $renderizar(static fn() => (new AdminMovimentacoesPessoalController())->buscarColaboradores()); return $jsonDe($o);
    };
    $ids = static fn(array $r): array => array_map(static fn(array $i): int => (int)$i['metadados_id'], $r['itens'] ?? []);
    $rRh = $busca($rh, 'rh', $suf);
    $idsRh = $ids($rRh);
    $check(in_array($mAna, $idsRh, true) && in_array($mDud, $idsRh, true) && in_array($mEli, $idsRh, true) && in_array($mTraDest, $idsRh, true), '(3) RH: busca em todos os setores');
    $check(!in_array($mDes, $idsRh, true) && !in_array($mTra, $idsRh, true) && !in_array($mAus, $idsRh, true) && !in_array($mFut, $idsRh, true), '(3) desligado, origem de transferência, ausente sem correspondência e admissão futura não aparecem');
    $check(!str_contains(json_encode($rRh), 'salario') && !str_contains(json_encode($rRh), 'cpf'), '(3) a lista de busca nunca carrega salário nem CPF');
    $idsA = $ids($busca($gA, 'gestor', $suf));
    $check(in_array($mAna, $idsA, true) && !in_array($mDud, $idsA, true) && !in_array($mEli, $idsA, true), '(3) Gestor de A: só colaboradores de A (não vê B nem C)');
    $idsAB = $ids($busca($gAB, 'gestor', $suf));
    $check(in_array($mAna, $idsAB, true) && in_array($mDud, $idsAB, true) && !in_array($mEli, $idsAB, true), '(3) Gestor com vários setores: vê A e B, não C');
        
    $detalhe = static function (int $uid, string $role, int $mid) use ($comoUsuario, $renderizar, $jsonDe): array {
        $comoUsuario($uid, $role);
        return $jsonDe($renderizar(static fn() => (new AdminMovimentacoesPessoalController())->detalheColaborador((string)$mid)));
    };
    $dRh = $detalhe($rh, 'rh', $mAna);
    $check(($dRh['ok'] ?? false) && (float)($dRh['colaborador']['salario_atual'] ?? 0) === 3000.0 && $dRh['colaborador']['matricula'] === 'M1' . $suf && $dRh['colaborador']['cargo_atual_id'] === $cargoOficialId && $dRh['colaborador']['setor_id'] === $sA, '(3) detalhe individual (RH): matrícula/cargo/setor oficiais traduzidos por código; salário oficial só aqui');
    $dG = $detalhe($gA, 'gestor', $mAna);
    $check(($dG['ok'] ?? false) && !array_key_exists('salario_atual', $dG['colaborador']) && $dG['colaborador']['pode_ver_salario'] === false, '(3) detalhe individual (Gestor): nenhum salário, nem "pode ver"');
    $check(($detalhe($gA, 'gestor', $mDud)['ok'] ?? true) === false && ($detalhe($gA, 'gestor', $mDes)['ok'] ?? true) === false && ($detalhe($rh, 'rh', $mDes)['ok'] ?? true) === false, '(3) detalhe: contrato de outro setor (Gestor) e desligado (qualquer perfil) são recusados');
    $dSem = $detalhe($rh, 'rh', $mSemSal);
    $check(($dSem['ok'] ?? false) && !array_key_exists('salario_atual', $dSem['colaborador']) && $dSem['colaborador']['salario_informado'] === false, '(3) salário ausente: detalhe devolve "não informado" (sem valor)');

    // ---- 4. materialização sob demanda e fonte oficial ----
    $check((int)$valor('SELECT COUNT(*) FROM colaboradores WHERE metadados_id = ?', [$mAna]) === 0, '(4) cadastro oficial sem linha local: nenhuma linha é criada por busca/consulta');
    $forjado = $base($mAna, 'merito', [
        'colaborador_id' => 999999, 'setor_id' => $sB, 'cargo_atual_id' => $GLOBALS['cargoNovo'], 'matricula_snapshot' => 'FAKE', 'salario_atual_snapshot' => '99999.00',
        'percentual_aumento' => '500', 'aumento_mensal' => '1', 'impacto_anual' => '1', 'tempo_cargo_meses' => 999, 'tempo_empresa_meses' => 999,
        'novo_salario' => 'R$ 3.300,00',
    ]);
    $r = MovimentacaoPessoal::saveDraft($forjado, $rh, null, '127.0.0.1', false);
    $check(($r['ok'] ?? false) === true, '(4) RH grava rascunho de contrato oficial sem linha local' . (($r['ok'] ?? false) ? '' : ' — ' . ($r['error'] ?? '')));
    $idMov = (int)($r['id'] ?? 0);
    $linha = $pdo->query('SELECT * FROM movimentacoes_pessoal WHERE id = ' . $idMov)->fetch(PDO::FETCH_ASSOC) ?: [];
    $check((int)$valor('SELECT COUNT(*) FROM colaboradores WHERE metadados_id = ?', [$mAna]) === 1, '(4) a linha local foi materializada SOB DEMANDA, uma só vez, ao gravar a operação válida');
    $check($linha !== [] && (int)$linha['setor_id'] === $sA && (int)$linha['cargo_atual_id'] === $cargoOficialId && $linha['matricula_snapshot'] === 'M1' . $suf && (float)$linha['salario_atual_snapshot'] === 3000.0 && (float)$linha['percentual_aumento'] === 10.0 && (float)$linha['aumento_mensal'] === 300.0 && (float)$linha['impacto_anual'] === 3600.0, '(5) POST forjado ignorado: setor, cargo, matrícula, salário e cálculo vêm do contrato oficial (colaborador_id/setor_id/salário/% do navegador descartados)');
    $check((int)$linha['tempo_empresa_meses'] > 12 && (int)$linha['tempo_empresa_meses'] < 999, '(5) tempo de empresa calculado da admissão oficial');

    // divergência local × oficial: a linha local está em outro setor/cargo; vale o oficial
    $pdo->prepare('UPDATE colaboradores SET setor_id = ?, ativo = 1 WHERE metadados_id = ?')->execute([$sB, $mAna]);
    $r2 = MovimentacaoPessoal::saveDraft($forjado, $rh, $idMov, '127.0.0.1', false);
    $linha2 = $pdo->query('SELECT setor_id, cargo_atual_id FROM movimentacoes_pessoal WHERE id = ' . $idMov)->fetch(PDO::FETCH_ASSOC) ?: [];
    $check(($r2['ok'] ?? false) && (int)$linha2['setor_id'] === $sA, '(5) divergência setor local × oficial: o setor oficial prevalece ao regravar o rascunho');

    // ---- 6. elegibilidade na gravação ----
    $tenta = static function (int $uid, int $mid, bool $sup = false) use ($base): array {
        return MovimentacaoPessoal::saveDraft($base($mid), $uid, null, '127.0.0.1', $sup);
    };
    $check(($tenta($rh, $mDes)['ok'] ?? true) === false, '(6) contrato desligado: recusado');
    // desligado com ativo=1 na linha local
    $ext = ColaboradorExtensaoLocalService::obterOuCriar($mDes);
    if (($ext['ok'] ?? false) === true) {
        $pdo->prepare('UPDATE colaboradores SET ativo = 1 WHERE id = ?')->execute([(int)$ext['id']]);
    }
    $check(($tenta($rh, $mDes)['ok'] ?? true) === false && (int)$valor('SELECT ativo FROM colaboradores WHERE metadados_id = ?', [$mDes]) === 1, '(6) desligado com ativo=1 na linha local: recusado (o campo local não decide)');
    $check(($tenta($rh, $mTra)['ok'] ?? true) === false, '(6) origem de transferência (contrato contínuo): recusada');
    $check(($tenta($rh, $mAus)['ok'] ?? true) === false, '(6) ausente na origem sem correspondência: recusado');
    $check(($tenta($rh, $mFut)['ok'] ?? true) === false, '(6) admissão futura: recusada');
    $check(($tenta($rh, 987654321)['ok'] ?? true) === false, '(6) contrato inexistente: recusado');
    $check(($tenta($rh, $mTraDest)['ok'] ?? false) === true, '(6) destino da transferência (contrato vigente): aceito');

    // ---- 7. Gestor / Viewer ----
    $rA = MovimentacaoPessoal::saveDraft($base($mAna), $gA, null, '127.0.0.1', false);
    $check(($rA['ok'] ?? false) === true, '(7) Gestor grava movimentação de colaborador do seu setor' . (($rA['ok'] ?? false) ? '' : ' — ' . ($rA['error'] ?? '')));
    $idGestor = (int)($rA['id'] ?? 0);
    $check(($tenta($gA, $mDud)['ok'] ?? true) === false && ($tenta($gA, $mEli)['ok'] ?? true) === false, '(7) Gestor tentando colaborador de outro setor (B, C): recusado no servidor');
    $check(($tenta($gAB, $mDud)['ok'] ?? false) === true && ($tenta($gAB, $mAna)['ok'] ?? false) === true && ($tenta($gAB, $mEli)['ok'] ?? true) === false, '(7) Gestor com vários setores: A e B aceitos, C recusado');
    $viewerForcado = MovimentacaoPessoal::saveDraft($base($mAna), $viewer, null, '127.0.0.1', false);
    $check(($viewerForcado['ok'] ?? true) === false && MovimentacaoPessoal::listForUser($viewer, 'viewer', false) === [], '(7) Viewer: não grava e não lista');
    // Viewer com vínculo local legado de gestor continua Viewer
    $extGestor = ColaboradorExtensaoLocalService::obterOuCriar($mAna);
    $pdo->prepare('INSERT INTO usuario_colaboradores (usuario_id, colaborador_id, is_gestor, is_rh, lider_colaborador_id, ativo) VALUES (?, ?, 1, 0, NULL, 1)')->execute([$viewer, (int)$extGestor['id']]);
    $viewerLegado = MovimentacaoPessoal::saveDraft($base($mAna), $viewer, null, '127.0.0.1', false);
    $check(($viewerLegado['ok'] ?? true) === false && MovimentacaoPessoal::listForUser($viewer, 'viewer', false) === [] && MovimentacaoPessoal::findAccessible($idGestor, $viewer, 'viewer', false) === null, '(7) Viewer com vínculo legado de gestor (usuario_colaboradores.is_gestor=1): continua sem acesso a gravar, listar e consultar');
    // controller bloqueia o Viewer (role) e o Gestor sem permissão (Authorization)
    $fonteCtrl = (string)file_get_contents(__DIR__ . '/../../app/controllers/AdminMovimentacoesPessoalController.php');
    $check(!str_contains($fonteCtrl, "'viewer'"), '(7) controller não admite o role viewer em nenhuma ação');
    $check(substr_count($fonteCtrl, "exigirPermissaoDoGestor('movimentacao_pessoal.") >= 8, '(7) cada ação do controller exige a permissão correspondente quando o ator é Gestor');

    // visibilidade do Gestor: só as próprias, e sem salário
    $verGA = MovimentacaoPessoal::listForUser($gA, 'gestor', false);
    $idsGA = array_map(static fn(array $i): int => (int)$i['id'], $verGA);
    $check(in_array($idGestor, $idsGA, true) && !in_array($idMov, $idsGA, true), '(7) Gestor lista só as próprias movimentações (não vê as do RH)');
    $check(array_filter($verGA, static fn(array $i): bool => $i['salario_atual_snapshot'] !== null) === [], '(7) listagem do Gestor sem salário');
    $recG = MovimentacaoPessoal::findAccessible($idGestor, $gA, 'gestor', false);
    $check($recG !== null && $recG['salario_atual_snapshot'] === null && $recG['percentual_aumento'] === null && $recG['aumento_mensal'] === null && $recG['impacto_anual'] === null && $recG['pode_ver_salario'] === false, '(7) detalhe do Gestor: salário atual, % de aumento, aumento mensal e impacto anual omitidos');
    $check(MovimentacaoPessoal::findAccessible($idMov, $gA, 'gestor', false) === null && MovimentacaoPessoal::findAccessible($idGestor, $gAB, 'gestor', false) === null, '(7) Gestor não abre movimentação de outro solicitante');
    $comoUsuario($gA, 'gestor');
    $htmlG = $renderizar(static fn() => (new AdminMovimentacoesPessoalController())->show((string)$idGestor));
    $check($htmlG !== '' && !str_contains($htmlG, '3.000,00') && !str_contains($htmlG, '3000') && !str_contains($htmlG, 'Salário atual') && !str_contains($htmlG, '% de aumento') && !str_contains($htmlG, 'Impacto anual'), '(7) HTML do Gestor: sem salário atual, % de aumento nem impacto financeiro');
    // Gestor perde o escopo do setor depois: não enxerga mais a movimentação já gravada
    zzDeixarDeGerenciar($pdo, $gA, $sA);
    $check(MovimentacaoPessoal::findAccessible($idGestor, $gA, 'gestor', false) === null && MovimentacaoPessoal::listForUser($gA, 'gestor', false) === [], '(7) Gestor que deixa de gerenciar o setor deixa de ver a movimentação');
    zzGerenciar($pdo, $gA, $sA);

    // RH vê o salário
    $recRh = MovimentacaoPessoal::findAccessible($idGestor, $rh, 'rh', false);
    $check($recRh !== null && (float)$recRh['salario_atual_snapshot'] === 3000.0 && $recRh['pode_ver_salario'] === true, '(7) RH vê o salário oficial gravado');
    $comoUsuario($rh, 'rh');
    $htmlR = $renderizar(static fn() => (new AdminMovimentacoesPessoalController())->show((string)$idGestor));
    $check(str_contains($htmlR, 'R$ 3.000,00') && !str_contains($htmlR, 'name="salario_atual_snapshot"') && !preg_match('/data-movimentacao-payload="1">[^<]*3000/', $htmlR), '(7) HTML do RH: salário só em campo legível e somente leitura — nunca em hidden nem no JSON');

    // ---- 8. salário desconhecido ----
    foreach (['null' => $mSemSal, 'zero' => $mZero] as $rot => $mid) {
        $rs = MovimentacaoPessoal::saveDraft($base($mid, 'merito'), $rh, null, '127.0.0.1', false);
        $check(($rs['ok'] ?? false) === true, "(8) salário {$rot}: rascunho permitido (preserva o trabalho do usuário)");
        $l = $pdo->query('SELECT salario_atual_snapshot, tempo_empresa_meses, tempo_cargo_meses, percentual_aumento, aumento_mensal, impacto_anual FROM movimentacoes_pessoal WHERE id = ' . (int)$rs['id'])->fetch(PDO::FETCH_ASSOC) ?: [];
        $check($l['salario_atual_snapshot'] === null && $l['tempo_empresa_meses'] !== null && $l['percentual_aumento'] === null && $l['aumento_mensal'] === null && $l['impacto_anual'] === null, "(8) salário {$rot}: nenhum percentual/aumento/impacto calculado, sem piso, mínimo nem valor substituto (snapshot gravado como NULL = não informado, nunca 0)");
        $av = $avaliacao($mid, $rh);
        $sm = MovimentacaoPessoal::signManager($base($mid, 'merito'), $rh, false, (int)$rs['id'], '127.0.0.1');
        $check(($sm['ok'] ?? true) === false && str_contains((string)$sm['error'], 'salário atual'), "(8) salário {$rot}: assinatura de mérito bloqueada com mensagem clara");
        $recSem = MovimentacaoPessoal::findAccessible((int)$rs['id'], $rh, 'rh', false);
        $check($recSem !== null && $recSem['salario_atual_snapshot'] === null, "(8) salário {$rot}: leitura mantém 'não informado' (a view mostra \"Salário não informado\", nunca R\$ 0,00)");
    }
    $comoUsuario($rh, 'rh');
    $idSemSal = (int)$valor('SELECT id FROM movimentacoes_pessoal WHERE colaborador_id = (SELECT id FROM colaboradores WHERE metadados_id = ?) ORDER BY id DESC LIMIT 1', [$mSemSal]);
    $htmlSem = $renderizar(static fn() => (new AdminMovimentacoesPessoalController())->show((string)$idSemSal));
    $check(str_contains($htmlSem, 'Salário não informado') && !str_contains($htmlSem, 'value="R$ 0,00"'), '(8) tela: "Salário não informado" para quem pode ver salário (e nunca R$ 0,00)');

    // ---- 9. assinatura do gestor e do RH, com revalidação ----
    $avA = $avaliacao($mAna, $rh);
    $mesma = $base($mAna, 'transferencia');
    $sOutro = MovimentacaoPessoal::signManager($mesma, $gAB, false, $idGestor, '127.0.0.1');
    $check(($sOutro['ok'] ?? true) === false, '(9) outro gestor não assina a movimentação do solicitante');
    $sOk = MovimentacaoPessoal::signManager($mesma, $gA, false, $idGestor, '127.0.0.1');
    $check(($sOk['ok'] ?? false) === true && (string)$valor('SELECT status_fluxo FROM movimentacoes_pessoal WHERE id = ?', [$idGestor]) === 'pendente_rh', '(9) Gestor assina transferência sem salário atual (não depende dele) → pendente_rh' . (($sOk['ok'] ?? false) ? '' : ' — ' . ($sOk['error'] ?? '')));
    $check((MovimentacaoPessoal::signRh($idGestor, $gA, false, '127.0.0.1')['ok'] ?? true) === false && MovimentacaoPessoal::userCanEditRh('gestor', false) === false, '(9) Gestor não aprova como RH');
    $snapAntes = $pdo->query('SELECT matricula_snapshot, salario_atual_snapshot, setor_id, cargo_atual_id FROM movimentacoes_pessoal WHERE id = ' . $idGestor)->fetch(PDO::FETCH_ASSOC);
    // contrato é desligado antes da aprovação do RH → revalidação recusa
    $pdo->prepare('UPDATE colaboradores_metadados SET demissao = ?, ativo = 0 WHERE id = ?')->execute([$hoje->modify('-1 day')->format('Y-m-d'), $mAna]);
    ContratoSituacaoService::reiniciarMemoria();
    $rhRecusa = MovimentacaoPessoal::signRh($idGestor, $rh, true, '127.0.0.1');
    $check(($rhRecusa['ok'] ?? true) === false && (string)$valor('SELECT status_fluxo FROM movimentacoes_pessoal WHERE id = ?', [$idGestor]) === 'pendente_rh', '(9) contrato desligado após a assinatura do gestor: aprovação do RH recusada (revalidação)');
    $check($pdo->query('SELECT matricula_snapshot, salario_atual_snapshot, setor_id, cargo_atual_id FROM movimentacoes_pessoal WHERE id = ' . $idGestor)->fetch(PDO::FETCH_ASSOC) === $snapAntes, '(9) snapshots históricos não são recalculados');
    $pdo->prepare('UPDATE colaboradores_metadados SET demissao = NULL, ativo = 1 WHERE id = ?')->execute([$mAna]);
    ContratoSituacaoService::reiniciarMemoria();
    $rhOk = MovimentacaoPessoal::signRh($idGestor, $rh, true, '127.0.0.1');
    $check(($rhOk['ok'] ?? false) === true && (string)$valor('SELECT status_fluxo FROM movimentacoes_pessoal WHERE id = ?', [$idGestor]) === 'aprovada', '(9) RH aprova com contrato vigente');
    // rascunho cujo contrato foi desligado: assinatura do gestor recusada
    $rD = MovimentacaoPessoal::saveDraft($base($mDud, 'transferencia'), $gAB, null, '127.0.0.1', false);
    $pdo->prepare('UPDATE colaboradores_metadados SET demissao = ?, ativo = 0 WHERE id = ?')->execute([$hoje->modify('-1 day')->format('Y-m-d'), $mDud]);
    ContratoSituacaoService::reiniciarMemoria();
    $avaliacao($mDud, $rh);
    $sDes = MovimentacaoPessoal::signManager($base($mDud, 'transferencia'), $gAB, false, (int)$rD['id'], '127.0.0.1');
    $check(($sDes['ok'] ?? true) === false && (string)$valor('SELECT status_fluxo FROM movimentacoes_pessoal WHERE id = ?', [(int)$rD['id']]) === 'rascunho', '(9) rascunho de contrato desligado depois: edição/assinatura recusadas e o rascunho permanece intacto');

    // ---- 13. NULL × zero (valor desconhecido nunca vira 0) ----
    $ddl = (string)$pdo->query('SHOW CREATE TABLE movimentacoes_pessoal')->fetch(PDO::FETCH_NUM)[1];
    $check(preg_match('/`salario_atual_snapshot` decimal\(12,2\) DEFAULT NULL/', $ddl) === 1 && preg_match('/`tempo_empresa_meses` int DEFAULT NULL/', $ddl) === 1 && preg_match('/`tempo_cargo_meses` int DEFAULT NULL/', $ddl) === 1, '(13) colunas salario_atual_snapshot, tempo_empresa_meses e tempo_cargo_meses aceitam NULL (migration aplicada) e sem DEFAULT 0');
    $fonteModel2 = (string)file_get_contents(__DIR__ . '/../../app/models/MovimentacaoPessoal.php');
    $check(str_contains($fonteModel2, 'salario_atual_snapshot DECIMAL(12,2) NULL DEFAULT NULL') && str_contains($fonteModel2, 'tempo_empresa_meses INT NULL DEFAULT NULL') && str_contains($fonteModel2, 'tempo_cargo_meses INT NULL DEFAULT NULL'), '(13) o CREATE TABLE do ensureSchema já nasce com as colunas nuláveis');
    $check(str_contains($fonteModel2, "return 'Não informado'") && str_contains($fonteModel2, 'formatMonthsLabel(?int $months)') && str_contains($fonteModel2, "'%d ano(s) e %d mes(es)'"), '(13) rótulo: NULL = "Não informado"; 0 mês continua sendo 0 mês legítimo ("0 ano(s) e 0 mes(es)")');
    // contrato sem data de início no cargo: tempo de cargo desconhecido => NULL (e não 0)
    $pdo->prepare('UPDATE colaboradores_metadados SET data_inicio_cargo = NULL WHERE id = ?')->execute([$mSemSal]);
    $rSemData = MovimentacaoPessoal::saveDraft($base($mSemSal, 'transferencia'), $rh, null, '127.0.0.1', false);
    $lSemData = $pdo->query('SELECT tempo_cargo_meses, tempo_empresa_meses FROM movimentacoes_pessoal WHERE id = ' . (int)($rSemData['id'] ?? 0))->fetch(PDO::FETCH_ASSOC) ?: ['tempo_cargo_meses' => 'x'];
    $check(($rSemData['ok'] ?? false) === true && $lSemData['tempo_cargo_meses'] === null && $lSemData['tempo_empresa_meses'] !== null, '(13) sem data de início no cargo: tempo no cargo gravado como NULL (não 0); tempo de empresa calculado normalmente');
    // registro histórico com 0 legítimo permanece 0 (a migration não converte)
    $pdo->prepare('UPDATE movimentacoes_pessoal SET tempo_cargo_meses = 0, tempo_empresa_meses = 0 WHERE id = ?')->execute([(int)$rSemData['id']]);
    $recZ = MovimentacaoPessoal::findAccessible((int)$rSemData['id'], $rh, 'rh', false);
    $check($recZ !== null && $recZ['tempo_cargo_meses'] === 0 && $recZ['tempo_empresa_meses'] === 0, '(13) 0 meses gravado historicamente continua 0 na leitura (não vira "Não informado")');

    // ---- 14. supervisor só vale junto da role admin (política central) ----
    $supGestor = $novoUsuario('supgestor', 'gestor', []);
    $supRh = $novoUsuario('suprh', 'rh', []);
    $pdo->prepare('UPDATE usuarios SET is_supervisor = 1 WHERE id IN (?, ?)')->execute([$supGestor, $supRh]);
    zzGerenciar($pdo, $supGestor, $sA);
    $escGestorSup = MovimentacaoPessoalColaboradorService::escopoDoAtor($supGestor, true);
    $check(!$escGestorSup->ehGlobal() && MovimentacaoPessoalColaboradorService::supervisorEfetivo($supGestor, true) === false && MovimentacaoPessoalColaboradorService::supervisorEfetivo($supRh, true) === false, '(14) Gestor/RH com is_supervisor=1: o flag não eleva o escopo (continua restrito ao setor) nem vale como supervisor');
    $check(MovimentacaoPessoal::userCanCreate('viewer', true) === false && MovimentacaoPessoal::userCanEditRh('viewer', true) === false && MovimentacaoPessoal::userCanEditRh('gestor', true) === false, '(14) Viewer/Gestor com flag de supervisor não criam nem editam como RH');
    $check(($tenta($supGestor, $mDud, true)['ok'] ?? true) === false, '(14) Gestor com flag supervisor não grava em colaborador de setor que não gerencia');
    $supAdmin = $novoUsuario('supadmin', 'admin', []);
    $pdo->prepare('UPDATE usuarios SET is_supervisor = 1 WHERE id = ?')->execute([$supAdmin]);
    $check(MovimentacaoPessoalColaboradorService::supervisorEfetivo($supAdmin, true) === true && MovimentacaoPessoalColaboradorService::escopoDoAtor($supAdmin, true)->ehGlobal(), '(14) Admin supervisor: global (perfil efetivo autorizado)');

    // ---- 15. Gestor pede mérito/promoção sem ver o salário atual ----
    $mMer = $contrato('ZZMO MERITO ' . $suf, $codA, 'M11' . $suf, $codCargo, null, 1, $adm, '3200.00');
    $avaliacao($mMer, $gA);
    $dadosMer = $base($mMer, 'merito', ['novo_salario' => 'R$ 3.520,00', 'novo_cargo_id' => '', 'nova_area_setor_id' => '']);
    $rMer = MovimentacaoPessoal::saveDraft($dadosMer, $gA, null, '127.0.0.1', false);
    $check(($rMer['ok'] ?? false) === true, '(15) Gestor grava pedido de mérito informando só o novo salário' . (($rMer['ok'] ?? false) ? '' : ' — ' . ($rMer['error'] ?? '')));
    $idMer = (int)($rMer['id'] ?? 0);
    $lMer = $pdo->query('SELECT salario_atual_snapshot, percentual_aumento FROM movimentacoes_pessoal WHERE id = ' . $idMer)->fetch(PDO::FETCH_ASSOC) ?: [];
    $check((float)$lMer['salario_atual_snapshot'] === 3200.0 && (float)$lMer['percentual_aumento'] === 10.0, '(15) o servidor guarda o salário oficial e calcula o % (10%) sem depender do Gestor');
    $recMer = MovimentacaoPessoal::findAccessible($idMer, $gA, 'gestor', false);
    $jsMer = json_encode($recMer);
    $check($recMer !== null && !str_contains((string)$jsMer, '3200') && !str_contains((string)$jsMer, '3.200') && $recMer['percentual_aumento'] === null && $recMer['aumento_mensal'] === null && $recMer['impacto_anual'] === null, '(15) detalhe devolvido ao Gestor não contém salário atual, percentual, aumento nem impacto (nenhum derivado vaza)');
    $listaMer = json_encode(MovimentacaoPessoal::listForUser($gA, 'gestor', false));
    $check(!str_contains((string)$listaMer, '3200') && !str_contains((string)$listaMer, '3.200') && !str_contains((string)$listaMer, '10.00'), '(15) listagem do Gestor sem salário atual nem derivados');
    $trilhaMer = json_encode($recMer['auditoria'] ?? []);
    $check(!preg_match('/salar|percentual|aumento|impacto|3200/i', (string)$trilhaMer), '(15) trilha de auditoria exibida ao Gestor sem campos salariais');
    $comoUsuario($gA, 'gestor');
    $htmlMer = $renderizar(static fn() => (new AdminMovimentacoesPessoalController())->show((string)$idMer));
    $check($htmlMer !== '' && !str_contains($htmlMer, '3.200') && !str_contains($htmlMer, '3200') && !str_contains($htmlMer, '3200.00') && !str_contains($htmlMer, '10,00%') && !str_contains($htmlMer, 'Impacto anual'), '(15) HTML do Gestor (atributos, JSON embutido e texto) sem salário atual nem percentual');
    $sMer = MovimentacaoPessoal::signManager($dadosMer, $gA, false, $idMer, '127.0.0.1');
    $check(($sMer['ok'] ?? false) === true && !str_contains((string)json_encode($sMer), '3200') && !str_contains((string)json_encode($sMer), '3.200'), '(15) Gestor assina o pedido de mérito (salário oficial conhecido no servidor) e a resposta não expõe o salário atual' . (($sMer['ok'] ?? false) ? '' : ' — ' . ($sMer['error'] ?? '')));
    $check(MovimentacaoPessoal::userCanCreate('gestor', false) === true && (int)$valor("SELECT COUNT(*) FROM permissoes WHERE codigo LIKE 'movimentacao_pessoal.%' AND (codigo LIKE '%salar%' OR codigo LIKE '%financ%')") === 0, '(15) a permissão de Movimentação não cria acesso salarial implícito ao Gestor (não existe permissão salarial no módulo)');

    // ---- 16. movimentação pendente sem vínculo oficial: consulta preservada, aprovação/assinatura bloqueadas ----
    $locSem = ColaboradorExtensaoLocalService::obterOuCriar($mAna);
    $pdo->prepare('INSERT INTO colaboradores (nome, slug, matricula, setor_id, cargo_id, ativo, salario_atual) VALUES (?, ?, ?, ?, ?, 1, 1234.56)')->execute(['ZZMO LEGADO ' . $suf, 'zzmo-legado-' . $suf, 'LEG' . $suf, $sA, $cargoOficialId]);
    $colLegado = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO movimentacoes_pessoal (tipo_movimentacao, data_solicitacao, gestor_solicitante_usuario_id, colaborador_id, setor_id, cargo_atual_id, matricula_snapshot, salario_atual_snapshot, tempo_empresa_meses, tempo_cargo_meses, gestor_assinado_em, status_fluxo) VALUES ('promocao', CURDATE(), ?, ?, ?, ?, ?, 1234.56, NULL, NULL, NOW(), 'pendente_rh')")->execute([$gA, $colLegado, $sA, $cargoOficialId, 'LEG' . $suf]);
    $idLeg = (int)$pdo->lastInsertId();
    $snapLeg = $pdo->query('SELECT * FROM movimentacoes_pessoal WHERE id = ' . $idLeg)->fetch(PDO::FETCH_ASSOC);
    $recLeg = MovimentacaoPessoal::findAccessible($idLeg, $rh, 'rh', false);
    $check($recLeg !== null && $recLeg['tempo_empresa_meses'] === null, '(16) registro antigo sem vínculo oficial continua consultável pelo RH (tempo desconhecido = NULL)');
    $rhLeg = MovimentacaoPessoal::signRh($idLeg, $rh, true, '127.0.0.1');
    $check(($rhLeg['ok'] ?? true) === false && str_contains((string)$rhLeg['error'], 'vínculo') && (string)$valor('SELECT status_fluxo FROM movimentacoes_pessoal WHERE id = ?', [$idLeg]) === 'pendente_rh', '(16) aprovação do RH recusada sem vínculo oficial válido (mesmo para supervisor admin) e o status não muda');
    $rhLegSup = MovimentacaoPessoal::signRh($idLeg, $supAdmin, true, '127.0.0.1');
    $check(($rhLegSup['ok'] ?? true) === false && (string)$valor('SELECT status_fluxo FROM movimentacoes_pessoal WHERE id = ?', [$idLeg]) === 'pendente_rh', '(16) supervisor admin também não aprova pendente sem vínculo oficial');
    $check($pdo->query('SELECT * FROM movimentacoes_pessoal WHERE id = ' . $idLeg)->fetch(PDO::FETCH_ASSOC) === $snapLeg, '(16) snapshots e dados do registro antigo permanecem intocados');
    $comoUsuario($rh, 'rh');
    $htmlLeg = $renderizar(static fn() => (new AdminMovimentacoesPessoalController())->show((string)$idLeg));
    $check($htmlLeg !== '' && str_contains($htmlLeg, 'Não informado') , '(16) tela do registro antigo abre e mostra "Não informado" para o tempo desconhecido');
    $pdo->prepare('DELETE FROM movimentacoes_pessoal WHERE id = ?')->execute([$idLeg]);
    $pdo->prepare('DELETE FROM colaboradores WHERE id = ?')->execute([$colLegado]);

    // ---- 17. fluxo completo de promoção com avaliação (cobertura do teste anterior) ----
    $mPro = $contrato('ZZMO PROMO ' . $suf, $codA, 'M12' . $suf, $codCargo, null, 1, $adm, '3000.00');
    $avPro = $avaliacao($mPro, $gA);
    $dadosPro = $base($mPro, 'promocao', ['avaliacao_desempenho_id' => $avPro]);
    $rPro = MovimentacaoPessoal::saveDraft($dadosPro, $gA, null, '127.0.0.1', false);
    $idPro = (int)($rPro['id'] ?? 0);
    $sPro = MovimentacaoPessoal::signManager($dadosPro, $gA, false, $idPro, '127.0.0.1');
    $aPro = MovimentacaoPessoal::signRh($idPro, $rh, true, '127.0.0.1');
    $recPro = MovimentacaoPessoal::findAccessible($idPro, $rh, 'rh', false);
    $check(($rPro['ok'] ?? false) && ($sPro['ok'] ?? false) && ($aPro['ok'] ?? false) && ($recPro['status_fluxo'] ?? '') === 'aprovada' && !empty($recPro['data_decisao']) && (int)($recPro['avaliacao_desempenho_id'] ?? 0) === $avPro, '(17) promoção: rascunho → assinatura do Gestor → aprovação do RH → "aprovada", com data da decisão e avaliação de desempenho vinculada' . (($aPro['ok'] ?? true) ? '' : ' — ' . ($aPro['error'] ?? ($sPro['error'] ?? ($rPro['error'] ?? '')))));
    // erro de banco não vaza para o usuário
    $fonteModel = (string)file_get_contents(__DIR__ . '/../../app/models/MovimentacaoPessoal.php');
    $check(!preg_match('/catch \(Throwable \$e\)[^}]*\'error\' => \$e->getMessage\(\)/s', $fonteModel), '(10) exceções inesperadas são logadas e a tela recebe mensagem genérica (sem SQL/stack)');

    // ---- 11. histórico preservado ----
    $antigas = $pdo->prepare("SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', id, colaborador_id, matricula_snapshot, salario_atual_snapshot, status_fluxo) ORDER BY id)) FROM movimentacoes_pessoal WHERE gestor_solicitante_usuario_id NOT IN (" . implode(',', array_map('intval', $c['usuarios'])) . ')');
    $antigas->execute();
    $check((string)$antigas->fetchColumn() === $movAntes || ($movAntes === '' && (string)$antigas->fetchColumn() === ''), '(11) movimentações preexistentes: nada alterado (snapshots, status, matrícula, salário)');
} finally {
    if ($c['usuarios'] !== []) {
        $lu = implode(',', array_map('intval', $c['usuarios']));
        $ids = $pdo->query("SELECT id FROM movimentacoes_pessoal WHERE gestor_solicitante_usuario_id IN ({$lu})")->fetchAll(PDO::FETCH_COLUMN);
        if ($ids) {
            $in = implode(',', array_map('intval', $ids));
            $pdo->exec("DELETE FROM movimentacoes_pessoal_auditoria WHERE movimentacao_id IN ({$in})");
            $pdo->exec("DELETE FROM movimentacoes_pessoal WHERE id IN ({$in})");
        }
        $pdo->exec("DELETE FROM usuario_colaboradores WHERE usuario_id IN ({$lu})");
        $pdo->exec("DELETE FROM usuario_permissoes WHERE usuario_id IN ({$lu})");
        $pdo->exec("DELETE FROM auditoria_usuarios WHERE actor_usuario_id IN ({$lu}) OR target_usuario_id IN ({$lu})");
    }
    if ($c['avaliacoes'] !== []) {
        $pdo->exec('DELETE FROM avaliacoes_desempenho WHERE id IN (' . implode(',', array_map('intval', $c['avaliacoes'])) . ')');
    }
    if ($c['metadados'] !== []) {
        $in = implode(',', array_map('intval', $c['metadados']));
        $pdo->exec("DELETE FROM colaboradores WHERE metadados_id IN ({$in})");
        $pdo->exec("DELETE FROM colaboradores_metadados WHERE id IN ({$in})");
    }
    if ($c['usuarios'] !== []) {
        $pdo->exec('DELETE FROM usuarios WHERE id IN (' . implode(',', array_map('intval', $c['usuarios'])) . ')');
    }
    if ($c['cargos'] !== []) {
        $pdo->exec('DELETE FROM cargos WHERE id IN (' . implode(',', array_map('intval', $c['cargos'])) . ')');
    }
    zzLimparSetores($pdo, $c['setores']);
}
$check((int)$valor('SELECT COUNT(*) FROM colaboradores') === $locaisAntes, '(12) sem resíduo em colaboradores');

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " falha(s).\n");
    exit(1);
}
echo "\nOK — Movimentação de Pessoal sobre a fonte oficial (P0-INT-A).\n";

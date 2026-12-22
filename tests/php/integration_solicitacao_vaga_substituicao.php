<?php

/**
 * Integração — P0 "Colaborador substituído" da Solicitação de Vaga: fonte oficial = colaboradores_metadados.
 * Provas: busca por setor da vaga (nome/matrícula), qualquer cargo, só ATIVO/DESLIGADO, escopo do Gestor validado no backend,
 * contrato sem usuário/sem linha local materializado sob demanda (FK recebe id LOCAL, idempotente), contratos múltiplos do mesmo CPF,
 * data oficial de desligamento, persistência/exibição, compatibilidade do caminho legado e solicitações históricas intactas.
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require __DIR__ . '/fixture_setor_gerenciado.php';

SchemaManager::ensure();
SolicitacaoVaga::ensureSchema();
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
$rejeita = static function (callable $fn, string $trecho = ''): bool {
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        return $trecho === '' || stripos($e->getMessage(), $trecho) !== false;
    }
    return false;
};

$suf = substr(md5(uniqid('', true)), 0, 5);
$c = ['usuarios' => [], 'setores' => [], 'metadados' => [], 'cargos' => [], 'centros' => [], 'jornadas' => [], 'solic' => []];
$senha = password_hash('irrelevante', PASSWORD_BCRYPT);
$permId = [];
foreach ($pdo->query('SELECT id, codigo FROM permissoes WHERE ativo = 1')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $permId[$r['codigo']] = (int)$r['id'];
}
$historicoAntes = (int)$valor('SELECT COUNT(*) FROM solicitacoes_vaga');
$historicoHash = (string)$valor("SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', id, IFNULL(colaborador_substituido_id, 'N'), status_fluxo, IFNULL(data_desligamento, 'N')) ORDER BY id)) FROM solicitacoes_vaga");
$locaisAntes = (int)$valor('SELECT COUNT(*) FROM colaboradores');

$novoUsuario = static function (string $ap, string $role, array $perms, ?int $aprovador) use ($pdo, $senha, $suf, &$c, $permId): int {
    $pdo->prepare('INSERT INTO usuarios (nome, email, senha_hash, role, is_supervisor, email_verified_at, pode_solicitar_vaga, aprovador_usuario_id) VALUES (?, ?, ?, ?, 0, NOW(), 1, ?)')
        ->execute(['ZZSB ' . $ap, strtolower($ap) . '.zzsb.' . $suf . '@teste.local', $senha, $role, $aprovador]);
    $id = (int)$pdo->lastInsertId();
    $c['usuarios'][] = $id;
    foreach ($perms as $p) {
        $pdo->prepare('INSERT INTO usuario_permissoes (usuario_id, permissao_id) VALUES (?, ?)')->execute([$id, $permId[$p]]);
    }
    return $id;
};
$n = 0;
$contrato = static function (string $nome, string $codSetor, string $matricula, string $codigoPessoa, string $cargo, string $codCargo, ?string $demissao, ?int $ativo = 1, string $admissao = '2020-01-10') use ($pdo, $suf, &$c, &$n): int {
    $n++;
    $pdo->prepare(
        'INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, nome, empresa, unidade, codigo_setor, setor, cargo, codigo_cargo, admissao, demissao, ativo, origem_metadados)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute(["ZZSB{$suf}-{$n}", 'ZZSBEMP', 'UNI', $matricula, $codigoPessoa, $nome, 'ZZSB Empresa', 'ZZSB Unidade', $codSetor, 'ZZSB Setor', $cargo, $codCargo, $admissao, $demissao, $ativo, 'RHMADEPLANT']);
    $id = (int)$pdo->lastInsertId();
    $c['metadados'][] = $id;
    return $id;
};

try {
    // ---- fixtures: 2 setores gerenciados + 1 não gerenciado, cargo oficial, jornada, centro de custo ----
    $codA = 'ZA' . $suf;
    $codB = 'ZB' . $suf;
    $codC = 'ZC' . $suf;
    $sA = zzSetorTeste($pdo, $codA, 'ZZSB'); $c['setores'][] = $sA;
    $sB = zzSetorTeste($pdo, $codB, 'ZZSB'); $c['setores'][] = $sB;
    $sC = zzSetorTeste($pdo, $codC, 'ZZSB'); $c['setores'][] = $sC;
    $pdo->prepare('INSERT INTO setores (codigo_setor, nome, slug, ativo, origem_metadados) VALUES (NULL, ?, ?, 1, ?)')->execute(['ZZSB SEM CODIGO ' . $suf, 'zzsb-sem-codigo-' . $suf, 'RHMADEPLANT']);
    $sSem = (int)$pdo->lastInsertId(); $c['setores'][] = $sSem;

    $codCargoOficial = 'ZB' . $suf;
    $pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, slug, ativo, origem_metadados) VALUES (?, ?, ?, 1, ?)')->execute([$codCargoOficial, 'ZZSB CARGO ' . $suf, 'zzsb-cargo-' . $suf, 'RHMADEPLANT']);
    $cargoId = (int)$pdo->lastInsertId(); $c['cargos'][] = $cargoId;
    $pdo->prepare('INSERT INTO centros_custo (setor_id, codigo, nome, ativo) VALUES (?, ?, ?, 1)')->execute([$sA, 'CCSB' . $suf, 'CC ZZSB ' . $suf]);
    $centroId = (int)$pdo->lastInsertId(); $c['centros'][] = $centroId;
    $jornadaId = CadastroOrganizacional::create('jornadas_trabalho', ['nome' => 'JORNADA ZZSB ' . $suf, 'ativo' => 1]); $c['jornadas'][] = $jornadaId;
    foreach ([$sA, $sB] as $s) {
        $pdo->prepare('INSERT INTO cargo_setores_metadados (cargo_id, setor_id, origem_metadados, sincronizado_em) VALUES (?, ?, ?, NOW())')->execute([$cargoId, $s, 'RHCONTRATOS']);
    }

    $aprov = $novoUsuario('aprov', 'rh', [], null);
    $permsGestor = ['solicitacao_vaga.visualizar', 'solicitacao_vaga.criar'];
    $gA = $novoUsuario('gestora', 'gestor', $permsGestor, $aprov);       // gerencia só A
    $gAB = $novoUsuario('gestorab', 'gestor', $permsGestor, $aprov);     // gerencia A e B
    $gNP = $novoUsuario('gestorsemperm', 'gestor', [], $aprov);
    $rh = $novoUsuario('rh', 'rh', [], $aprov);
    zzGerenciar($pdo, $gA, $sA);
    zzGerenciar($pdo, $gAB, $sA);
    zzGerenciar($pdo, $gAB, $sB);
    foreach ([$gA, $gAB, $rh] as $u) {
        $pdo->prepare("INSERT IGNORE INTO usuario_setores (usuario_id, setor_id, principal, origem) VALUES (?, ?, 0, 'MANUAL')")->execute([$u, $sA]);
    }
    $pdo->prepare("INSERT IGNORE INTO usuario_setores (usuario_id, setor_id, principal, origem) VALUES (?, ?, 0, 'MANUAL')")->execute([$gAB, $sB]);

    // ---- contratos oficiais (nenhum com linha local, nenhum com usuário no Portal) ----
    $hoje = new DateTimeImmutable('today');
    $dAtual = $hoje->modify('-10 days')->format('Y-m-d');
    $mAna = $contrato('ZZSB ANA ' . $suf, $codA, 'M1' . $suf, 'P1' . $suf, 'AUXILIAR X', $codCargoOficial, null);
    $mBia = $contrato('ZZSB BIA ' . $suf, $codA, 'M2' . $suf, 'P2' . $suf, 'OPERADOR Y', $codCargoOficial, null);
    $mCau = $contrato('ZZSB CAUA ' . $suf, $codA, 'M3' . $suf, 'P3' . $suf, 'ANALISTA Z', $codCargoOficial, $dAtual, 0);      // desligado
    $mDud = $contrato('ZZSB DUDA ' . $suf, $codB, 'M4' . $suf, 'P4' . $suf, 'MOTORISTA', $codCargoOficial, null);              // setor B
    $mEli = $contrato('ZZSB ELIAS ' . $suf, $codC, 'M5' . $suf, 'P5' . $suf, 'AJUDANTE', $codCargoOficial, null);               // setor C (não gerenciado)
    $mFut = $contrato('ZZSB FUTURO ' . $suf, $codA, 'M6' . $suf, 'P6' . $suf, 'ADMITIDO FUTURO', $codCargoOficial, null, 1, $hoje->modify('+30 days')->format('Y-m-d'));
    $mGil1 = $contrato('ZZSB GILDA ' . $suf, $codA, 'M7' . $suf, 'P7' . $suf, 'CONTRATO ANTIGO', $codCargoOficial, $hoje->modify('-400 days')->format('Y-m-d'), 0);
    $mGil2 = $contrato('ZZSB GILDA ' . $suf, $codA, 'M8' . $suf, 'P7' . $suf, 'CONTRATO NOVO', $codCargoOficial, null);         // 2º contrato da mesma pessoa
    $mAus = $contrato('ZZSB AUSENTE ' . $suf, $codA, 'M9' . $suf, 'P9' . $suf, 'AUSENTE NA ORIGEM', $codCargoOficial, null);
    $pdo->prepare('UPDATE colaboradores_metadados SET ausente_na_origem = 1, ausente_desde = NOW() WHERE id = ?')->execute([$mAus]);
    // Transferência contínua: origem (setor A, ausente na origem, sem demissão) + destino (outra empresa, mesma admissão, setor C). Mesmo CPF.
    $cpfTransf = '9' . str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT) . '7';
    $mTra = $contrato('ZZSB TRANSFERIDA ' . $suf, $codA, 'M10' . $suf, 'P10' . $suf, 'CARGO NA ORIGEM', $codCargoOficial, null, 1, '2021-03-01');
    $mTraDest = $contrato('ZZSB TRANSFERIDA ' . $suf, $codC, 'M11' . $suf, 'P11' . $suf, 'CARGO NO DESTINO', $codCargoOficial, null, 1, '2021-03-01');
    $pdo->prepare("UPDATE colaboradores_metadados SET ausente_na_origem = 1, ausente_desde = NOW(), cpf = ? WHERE id = ?")->execute([$cpfTransf, $mTra]);
    $pdo->prepare("UPDATE colaboradores_metadados SET codigo_empresa = 'ZZSBEMP2', cpf = ? WHERE id = ?")->execute([$cpfTransf, $mTraDest]);
    ContratoSituacaoService::reiniciarMemoria();

    $ids = static fn(array $r): array => array_map(static fn(array $i): int => (int)$i['metadados_id'], $r['itens']);
    $sorted = static function (array $a): array { sort($a); return $a; };
    $esperadoA = $sorted([$mAna, $mBia, $mCau, $mGil1, $mGil2, $mTra]);
    $check((int)$sA !== (int)$codA && (int)$sB !== (int)$codB && (string)$valor('SELECT codigo_setor FROM setores WHERE id = ?', [$sA]) === $codA, '(0) o id local do setor NÃO é o código oficial: a correspondência vem de setores.codigo_setor (nunca por igualdade de identificadores)');

    // ---- 1. listagem por setor e escopo ----
    $rA = SolicitacaoVagaSubstituicaoService::buscar($gA, $sA);
    $check($sorted($ids($rA)) === $esperadoA, '(1) Gestor com vários colaboradores no setor: vê todos os ATIVOS, DESLIGADOS e TRANSFERIDOS de qualquer cargo (sem exigir o cargo da vaga)');
    $check(!in_array($mFut, $ids($rA), true) && !in_array($mAus, $ids($rA), true) && !in_array($mDud, $ids($rA), true) && !in_array($mTraDest, $ids($rA), true), '(1) admissão futura, ausente sem correspondente, outro setor e o contrato de DESTINO da transferência ficam de fora');
    $check(!str_contains(json_encode($rA), 'cpf'), '(1) a resposta nunca carrega CPF');
    $situ = array_column($rA['itens'], 'situacao', 'metadados_id');
    $check(($situ[$mAna] ?? '') === ContratoSituacaoService::ATIVO && ($situ[$mCau] ?? '') === ContratoSituacaoService::DESLIGADO, '(1) situação contratual identificada (ativo/desligado)');
    $check(($situ[$mTra] ?? '') === ContratoSituacaoService::TRANSFERIDO && ($rA['itens'][array_search($mTra, $ids($rA), true)]['situacao_rotulo'] ?? '') === 'Transferido' && empty($rA['itens'][array_search($mTra, $ids($rA), true)]['demissao']), '(1b) transferido (origem com vínculo histórico no setor): listado como "Transferido", sem demissão — não é tratado como desligamento');
    $check(SolicitacaoVagaSubstituicaoService::buscar($gA, $sC)['itens'] === [] && $sorted($ids(SolicitacaoVagaSubstituicaoService::buscar($rh, $sC))) === $sorted([$mEli, $mTraDest]), '(1b) o destino da transferência pertence ao setor de destino (não ao de origem); escopo do Gestor preservado');
    $check(SolicitacaoVagaSubstituicaoService::buscar($gA, $sB)['itens'] === [] && SolicitacaoVagaSubstituicaoService::buscar($gA, $sC)['itens'] === [], '(2) Gestor de 1 setor: setor não gerenciado devolve vazio (escopo no backend)');
    $check($ids(SolicitacaoVagaSubstituicaoService::buscar($gAB, $sB)) === [$mDud] && count($ids(SolicitacaoVagaSubstituicaoService::buscar($gAB, $sA))) === 6, '(2) Gestor de múltiplos setores: vê cada setor gerenciado, e só eles');
    $check(SolicitacaoVagaSubstituicaoService::buscar($gAB, $sC)['itens'] === [], '(2) Gestor de múltiplos setores não vê o setor C');
    $check($sorted($ids(SolicitacaoVagaSubstituicaoService::buscar($rh, $sC))) === $sorted([$mEli, $mTraDest]), '(2) RH: escopo global');
    $check(SolicitacaoVagaSubstituicaoService::buscar($rh, $sSem)['setor_sem_codigo'] === true, '(2) setor sem código oficial: vazio e sinalizado');
    $bn = SolicitacaoVagaSubstituicaoService::buscar($gA, $sA, 'caua');
    $bm = SolicitacaoVagaSubstituicaoService::buscar($gA, $sA, 'M2' . $suf);
    $bx = SolicitacaoVagaSubstituicaoService::buscar($gA, $sA, '%');
    $check($ids($bn) === [$mCau] && $ids($bm) === [$mBia] && $bx['itens'] === [], '(3) pesquisa por nome e por matrícula; curingas LIKE escapados');
    $gilda = SolicitacaoVagaSubstituicaoService::buscar($gA, $sA, 'GILDA');
    $check($sorted($ids($gilda)) === $sorted([$mGil1, $mGil2]), '(4) contratos múltiplos da mesma pessoa aparecem como contratos distintos (por matrícula)');

    // ---- 2. elegibilidade pontual (manipulação do POST) ----
    $check(SolicitacaoVagaSubstituicaoService::elegivel($gA, $sA, $mAna) !== null, '(5) elegivel(): contrato do setor e do escopo');
    $check(SolicitacaoVagaSubstituicaoService::elegivel($gA, $sA, $mDud) === null && SolicitacaoVagaSubstituicaoService::elegivel($gA, $sB, $mDud) === null && SolicitacaoVagaSubstituicaoService::elegivel($gA, $sC, $mEli) === null, '(5) elegivel(): contrato de outro setor / setor fora do escopo = recusado');
    $check(SolicitacaoVagaSubstituicaoService::elegivel($gA, $sA, $mFut) === null && SolicitacaoVagaSubstituicaoService::elegivel($gA, $sA, $mAus) === null && SolicitacaoVagaSubstituicaoService::elegivel($gA, $sA, 99999999) === null, '(5) elegivel(): futuro, ausente e inexistente = recusado');

    // ---- 3. endpoint JSON ----
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $requisitar = static function (int $uid, string $role, string $metodo, array $get = [], array $post = [], array $args = []): array {
        $proc = proc_open([PHP_BINARY, __DIR__ . '/fixture_requisicao_http.php', (string)$uid, $role, '0', 'AdminSolicitacoesVagaController', $metodo, json_encode($get), json_encode($args), $post === [] ? '' : json_encode($post)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = (string)stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($proc);
        $st = 0;
        if (preg_match('/@@STATUS=(\d+)@@\s*$/', $out, $m)) {
            $st = (int)$m[1];
            $out = substr($out, 0, -strlen($m[0]));
        }
        return [$st, json_decode($out, true), $out];
    };
    $endpoint = static fn(int $uid, string $role, array $get): array => $requisitar($uid, $role, 'colaboradoresSubstituicao', $get);
    [$st, $j] = $endpoint($gA, 'gestor', ['setor_id' => (string)$sA]);
    $check($st === 200 && ($j['ok'] ?? false) === true && count($j['itens'] ?? []) === 6, '(6) endpoint: Gestor recebe os colaboradores do setor');
    [$st, $j] = $endpoint($gA, 'gestor', ['setor_id' => (string)$sB]);
    $check(($st === 200 || $st === 403) && ($j['itens'] ?? []) === [], '(6) endpoint: setor não gerenciado não devolve nada');
    [$st] = $endpoint($gNP, 'gestor', ['setor_id' => (string)$sA]);
    $check($st === 403, '(6) endpoint: Gestor sem solicitacao_vaga.criar = 403');
    [$st, $j] = $endpoint($rh, 'rh', ['setor_id' => (string)$sC, 'q' => 'ELIAS']);
    $check($st === 200 && count($j['itens'] ?? []) === 1 && !str_contains(json_encode($j), 'cpf'), '(6) endpoint: RH global, busca por nome, sem CPF');

    // ---- 4. criação: persistência do colaborador efetivamente selecionado ----
    $cargoItem = null;
    foreach ((new CargoSetorMetadadosRepository())->cargosPorSetor($sA) as $it) {
        if ((int)$it['id'] === $cargoId) { $cargoItem = $it; break; }
    }
    if (!$cargoItem) {
        throw new RuntimeException('Cargo de teste fora da matriz Cargo x Setor.');
    }
    $payload = static function (int $setor, array $extra) use ($cargoId, $centroId, $jornadaId, $cargoItem): array {
        return array_merge([
            'setor_id' => $setor, 'quantidade_vagas' => 1, 'cargo_id' => $cargoId, 'tipo_vaga' => 'substituicao', 'tipo_contratacao' => 'clt',
            'salario_previsto' => 'R$ ' . number_format((float)$cargoItem['salario_min'], 2, ',', '.'),
            'centro_custo_id' => $centroId, 'previsto_orcamento' => '1', 'jornada_trabalho_id' => $jornadaId, 'turno' => 'diurno',
            'escolaridade_minima' => 'medio', 'formacao_academica' => 'Ensino médio completo',
            'experiencia_necessaria' => 'Experiência prévia em processos de rotina da área solicitante.',
            'entregas_esperadas' => str_repeat('Resultado esperado com aderência aos indicadores da área e conformidade com as políticas internas. ', 2),
            'pre_requisitos' => 'CNH B', 'competencias_tecnicas' => 'Excel', 'competencias_comportamentais' => 'Comunicação',
            'nivel_responsabilidade' => 'operacional', 'data_prevista_inicio' => date('d/m/Y', strtotime('+20 days')), 'urgencia' => 'alta',
            'data_limite_fechamento' => date('d/m/Y', strtotime('+35 days')),
            'maquina_operada' => !empty($cargoItem['requires_machine_description']) ? 'Harvester' : '',
            'motivo_saida' => 'desligamento',
        ], $extra);
    };
    $locaisAntesCriar = (int)$valor('SELECT COUNT(*) FROM colaboradores');
    $idDesl = SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => (string)$mCau, 'data_desligamento' => '01/01/2000']), $gA, '127.0.0.1');
    $c['solic'][] = $idDesl;
    $row = $pdo->query('SELECT colaborador_substituido_id, data_desligamento FROM solicitacoes_vaga WHERE id = ' . $idDesl)->fetch(PDO::FETCH_ASSOC);
    $localCau = (int)$valor('SELECT id FROM colaboradores WHERE metadados_id = ?', [$mCau]);
    $check($localCau > 0 && (int)$row['colaborador_substituido_id'] === $localCau, '(7) colaborador só no METADADOS (sem usuário/sem linha local): materializado e FK = id LOCAL (nunca o id de metadados)');
    $check((int)$valor('SELECT COUNT(*) FROM colaboradores') === $locaisAntesCriar + 1, '(7) exatamente 1 linha local criada');
    $check($row['data_desligamento'] === $dAtual, '(8) data de desligamento oficial prevalece sobre a informada no POST (data civil, sem fuso)');
    $idAtivo = SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => (string)$mAna, 'data_desligamento' => date('d/m/Y', strtotime('+15 days'))]), $gA, '127.0.0.1');
    $c['solic'][] = $idAtivo;
    $rowA = $pdo->query('SELECT colaborador_substituido_id, data_desligamento FROM solicitacoes_vaga WHERE id = ' . $idAtivo)->fetch(PDO::FETCH_ASSOC);
    $check($rowA['data_desligamento'] === date('Y-m-d', strtotime('+15 days')) && (int)$rowA['colaborador_substituido_id'] > 0, '(8) contrato ativo: data prevista informada pelo solicitante é gravada');
    $check((string)$valor('SELECT ativo FROM colaboradores_metadados WHERE id = ?', [$mAna]) === '1' && $valor('SELECT demissao FROM colaboradores_metadados WHERE id = ?', [$mAna]) === null, '(8) nenhuma situação funcional/demissão é gravada no espelho do METADADOS');
    $idRepete = SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => (string)$mCau, 'data_desligamento' => '']), $gAB, '127.0.0.1');
    $c['solic'][] = $idRepete;
    $check((int)$valor('SELECT COUNT(*) FROM colaboradores WHERE metadados_id = ?', [$mCau]) === 1 && (int)$valor('SELECT colaborador_substituido_id FROM solicitacoes_vaga WHERE id = ?', [$idRepete]) === $localCau, '(9) materialização idempotente: mesmo contrato reutiliza a linha local, sem duplicar');
    $idG2 = SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => (string)$mGil2, 'data_desligamento' => date('d/m/Y', strtotime('+5 days'))]), $gA, '127.0.0.1');
    $c['solic'][] = $idG2;
    $check((int)$valor('SELECT colaborador_substituido_id FROM solicitacoes_vaga WHERE id = ?', [$idG2]) === (int)$valor('SELECT id FROM colaboradores WHERE metadados_id = ?', [$mGil2]) && (int)$valor('SELECT COUNT(*) FROM colaboradores WHERE metadados_id = ?', [$mGil1]) === 0, '(9) contratos múltiplos: grava o contrato escolhido, não o outro da mesma pessoa');

    // ---- 5. rejeições no backend ----
    $antes = (int)$valor('SELECT COUNT(*) FROM solicitacoes_vaga');
    $check($rejeita(fn() => SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => (string)$mDud, 'data_desligamento' => '']), $gA, '127.0.0.1'), 'indisponível'), '(10) contrato de outro setor (id forjado) é recusado');
    $check($rejeita(fn() => SolicitacaoVaga::create($payload($sB, ['substituido_metadados_id' => (string)$mDud, 'data_desligamento' => '']), $gA, '127.0.0.1')), '(10) setor não gerenciado (setor_id forjado) é recusado');
    $check($rejeita(fn() => SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => (string)$mFut, 'data_desligamento' => '']), $gA, '127.0.0.1'), 'indisponível'), '(10) admissão futura é recusada');
    $check($rejeita(fn() => SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => '99999999', 'data_desligamento' => '']), $gA, '127.0.0.1'), 'indisponível'), '(10) id inexistente é recusado');
    $check($rejeita(fn() => SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => 'abc', 'data_desligamento' => '']), $gA, '127.0.0.1')), '(10) valor não numérico é recusado');
    $check($rejeita(fn() => SolicitacaoVaga::create($payload($sA, ['data_desligamento' => '']), $gA, '127.0.0.1')), '(10) substituição sem colaborador é recusada (seleção obrigatória)');
    $check((int)$valor('SELECT COUNT(*) FROM solicitacoes_vaga') === $antes, '(10) nenhuma solicitação gravada nas rejeições');

    // ---- 6. exibição após salvar e após aprovação ----
    $rec = SolicitacaoVaga::findAccessible($idDesl, $gA, 'gestor', false);
    $check($rec !== null && str_contains((string)($rec['substituido_nome'] ?? ''), 'CAUA'), '(11) exibição após salvar: nome do colaborador escolhido');
    $pdo->prepare("UPDATE solicitacoes_vaga SET status_fluxo = 'aprovada' WHERE id = ?")->execute([$idDesl]);
    $rec2 = SolicitacaoVaga::findAccessible($idDesl, $gA, 'gestor', false);
    $check($rec2 !== null && (int)$rec2['colaborador_substituido_id'] === $localCau && str_contains((string)($rec2['substituido_nome'] ?? ''), 'CAUA'), '(11) exibição preservada após aprovação');

    // ---- 7. compatibilidade e histórico ----
    $tipoNova = SolicitacaoVaga::create($payload($sA, ['tipo_vaga' => 'nova_posicao', 'substituido_metadados_id' => (string)$mAna]), $gA, '127.0.0.1');
    $c['solic'][] = $tipoNova;
    $check($valor('SELECT colaborador_substituido_id FROM solicitacoes_vaga WHERE id = ?', [$tipoNova]) === null, '(12) trocar para tipo "nova posição" não grava colaborador substituído (campo ignorado)');

    // ---- 8. transferido: criação e data ----
    $idTra = SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => (string)$mTra, 'data_desligamento' => date('d/m/Y', strtotime('+3 days')), 'motivo_saida' => 'transferencia']), $gA, '127.0.0.1');
    $c['solic'][] = $idTra;
    $rowT = $pdo->query('SELECT colaborador_substituido_id, data_desligamento, motivo_saida FROM solicitacoes_vaga WHERE id = ' . $idTra)->fetch(PDO::FETCH_ASSOC);
    $check((int)$rowT['colaborador_substituido_id'] === (int)$valor('SELECT id FROM colaboradores WHERE metadados_id = ?', [$mTra]) && $rowT['data_desligamento'] === date('Y-m-d', strtotime('+3 days')) && $rowT['motivo_saida'] === 'transferencia', '(15) contrato transferido selecionável; data prevista informada e motivo "transferência" gravados (sem demissão oficial)');
    $check($rejeita(fn() => SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => (string)$mTraDest, 'data_desligamento' => '']), $gA, '127.0.0.1'), 'indisponível'), '(15) o contrato de destino da transferência não serve para o setor de origem');

    // ---- 9. caminho legado (colaborador_substituido_id) passa pelas mesmas regras ----
    $pdo->prepare('INSERT INTO colaboradores (nome, slug, cargo_id) VALUES (?, ?, ?)')->execute(['ZZSB SEM CONTRATO ' . $suf, 'zzsb-sem-contrato-' . $suf, $cargoId]);
    $localSemContrato = (int)$pdo->lastInsertId();
    $localDud = (int)ColaboradorExtensaoLocalService::obterOuCriar($mDud)['id'];
    $localBia = (int)ColaboradorExtensaoLocalService::obterOuCriar($mBia)['id'];
    $legado = static fn(int $localId, int $setor, int $ator) => SolicitacaoVaga::create($payload($setor, ['colaborador_substituido_id' => (string)$localId, 'data_desligamento' => date('d/m/Y', strtotime('+4 days'))]), $ator, '127.0.0.1');
    $check($rejeita(fn() => $legado($localDud, $sA, $gA), 'indisponível'), '(16) legado: colaborador de OUTRO setor é recusado');
    $check($rejeita(fn() => $legado($localDud, $sB, $gA)), '(16) legado: setor fora do escopo do Gestor é recusado');
    $check($rejeita(fn() => $legado($localSemContrato, $sA, $gA), 'indisponível'), '(16) legado: colaborador local sem contrato oficial é recusado');
    $idLegado = $legado($localBia, $sA, $gA);
    $c['solic'][] = $idLegado;
    $check((int)$valor('SELECT colaborador_substituido_id FROM solicitacoes_vaga WHERE id = ?', [$idLegado]) === $localBia, '(16) legado: colaborador elegível do setor continua aceito');

    // ---- 10. retificação pelo RH ----
    $fotoDemais = static fn(int $id): string => (string)$valor("SELECT MD5(CONCAT_WS('|', status_fluxo, situacao_kanban_id, cargo_id, setor_id, tipo_vaga, quantidade_vagas, solicitante_usuario_id, data_prevista_inicio)) FROM solicitacoes_vaga WHERE id = ?", [$id]);
    $apr = static fn(int $id): int => (int)$valor('SELECT COUNT(*) FROM solicitacao_vaga_aprovacoes WHERE solicitacao_id = ?', [$id]) + (int)$valor('SELECT COUNT(*) FROM solicitacao_vaga_kanban_historico WHERE solicitacao_id = ?', [$id]) + (int)$valor('SELECT COUNT(*) FROM vagas WHERE solicitacao_vaga_id = ?', [$id]);
    $demaisAntes = $fotoDemais($idDesl);
    $aprAntes = $apr($idDesl);
    $statusAntes = (string)$valor('SELECT status_fluxo FROM solicitacoes_vaga WHERE id = ?', [$idDesl]); // 'aprovada' (ajustada acima)
    $outrasAntes = (string)$valor("SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', id, IFNULL(colaborador_substituido_id,'N'), IFNULL(data_desligamento,'N')) ORDER BY id)) FROM solicitacoes_vaga WHERE id <> ?", [$idDesl]);
    $dados = ['substituido_metadados_id' => (string)$mAna, 'data_desligamento' => date('d/m/Y', strtotime('+6 days')), 'motivo_saida' => 'promocao', 'justificativa' => 'Colaborador indicado incorretamente na abertura.'];
    $r = SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, $dados, $rh, 'rh', '127.0.0.1');
    $linha = $pdo->query('SELECT colaborador_substituido_id, data_desligamento, status_fluxo FROM solicitacoes_vaga WHERE id = ' . $idDesl)->fetch(PDO::FETCH_ASSOC);
    $localAna = (int)$valor('SELECT id FROM colaboradores WHERE metadados_id = ?', [$mAna]);
    $check(($r['ok'] ?? false) === true && (int)$linha['colaborador_substituido_id'] === $localAna && $linha['data_desligamento'] === date('Y-m-d', strtotime('+6 days')), '(17) RH corrige colaborador e data de solicitação JÁ APROVADA');
    $check($linha['status_fluxo'] === $statusAntes && $statusAntes === 'aprovada' && $fotoDemais($idDesl) === $demaisAntes && $apr($idDesl) === $aprAntes, '(17) aprovação, status, cargo/setor, vaga vinculada, pipeline e Kanban intactos');
    $check($outrasAntes === (string)$valor("SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', id, IFNULL(colaborador_substituido_id,'N'), IFNULL(data_desligamento,'N')) ORDER BY id)) FROM solicitacoes_vaga WHERE id <> ?", [$idDesl]), '(17) nenhuma outra solicitação (nem histórica) é alterada');
    $reg = SolicitacaoVaga::findAccessible($idDesl, $rh, 'rh', false);
    $audit = array_values(array_filter($reg['auditoria'] ?? [], static fn(array $a): bool => $a['event_type'] === 'substituido_corrigido_rh'));
    $porCampo = [];
    foreach ($audit as $a) { $porCampo[$a['field_name']] = $a; }
    $check(count($audit) === 5 && (int)$audit[0]['actor_usuario_id'] === $rh && !empty($audit[0]['created_at'])
        && (string)$porCampo['colaborador_substituido_id']['old_value'] === (string)$localCau && (string)$porCampo['colaborador_substituido_id']['new_value'] === (string)$localAna
        && str_contains((string)$porCampo['colaborador_substituido']['old_value'], 'CAUA') && str_contains((string)$porCampo['colaborador_substituido']['new_value'], 'ANA')
        && (string)$porCampo['data_desligamento']['old_value'] === $dAtual && (string)$porCampo['data_desligamento']['new_value'] === date('Y-m-d', strtotime('+6 days'))
        && str_contains((string)$porCampo['justificativa']['new_value'], 'indicado incorretamente'), '(18) auditoria: usuário, data/hora, valores anteriores e novos (colaborador, data) e justificativa');
    $check(str_contains((string)($reg['substituido_nome'] ?? ''), 'ANA'), '(18) a tela mostra o novo colaborador');
    $check(($semJust = SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, ['justificativa' => 'curta'] + $dados, $rh, 'rh'))['ok'] === false, '(19) justificativa obrigatória');
    $check(SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, $dados, $gAB, 'gestor')['ok'] === false && SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, $dados, $gA, 'viewer')['ok'] === false, '(19) Gestor/Viewer não corrigem (modelo)');
    $check(SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, ['substituido_metadados_id' => (string)$mDud] + $dados, $rh, 'rh')['ok'] === false && SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, ['substituido_metadados_id' => (string)$mFut] + $dados, $rh, 'rh')['ok'] === false, '(19) novo colaborador fora do setor da solicitação / inelegível é recusado');
    $check(SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, $dados, $rh, 'rh')['ok'] === false, '(19) sem alteração real (mesmos valores) é recusado e não polui a auditoria');
    $check(SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, ['data_desligamento' => '31/12/2099'] + ['substituido_metadados_id' => (string)$mBia, 'justificativa' => 'Teste de data posterior ao início.'], $rh, 'rh')['ok'] === false, '(19) data posterior ao início previsto é recusada');
    $check(SolicitacaoVaga::corrigirColaboradorSubstituido($tipoNova, $dados, $rh, 'rh')['ok'] === false, '(19) solicitação que não é de substituição não aceita a correção');
    $auditoriaTotal = (int)$valor("SELECT COUNT(*) FROM solicitacao_vaga_auditoria WHERE solicitacao_id = ? AND event_type = 'substituido_corrigido_rh'", [$idDesl]);
    $check($auditoriaTotal === 5, '(19) recusas não gravam auditoria nem alteram dados');
    [$st] = $requisitar($gA, 'gestor', 'corrigirSubstituido', [], $dados, [(string)$idDesl]);
    [$stV] = $requisitar($gNP, 'viewer', 'corrigirSubstituido', [], $dados, [(string)$idDesl]);
    $check($st === 403 && $stV === 403, '(20) controller: Gestor e Viewer = 403 na retificação');
    [$stC] = $requisitar($rh, 'rh', 'corrigirSubstituido', [], ['csrf' => 'forjado'] + $dados, [(string)$idDesl]);
    $check($stC === 400 && (int)$valor('SELECT colaborador_substituido_id FROM solicitacoes_vaga WHERE id = ?', [$idDesl]) === $localAna, '(20) controller: CSRF inválido = 400, nada gravado');
    $requisitar($rh, 'rh', 'corrigirSubstituido', [], ['substituido_metadados_id' => (string)$mBia, 'data_desligamento' => date('d/m/Y', strtotime('+7 days')), 'motivo_saida' => 'outros', 'motivo_saida_outros' => 'Mudança de área', 'justificativa' => 'Segunda correção via controller.'], [(string)$idDesl]);
    $check((int)$valor('SELECT colaborador_substituido_id FROM solicitacoes_vaga WHERE id = ?', [$idDesl]) === $localBia && (int)$valor("SELECT COUNT(*) FROM solicitacao_vaga_auditoria WHERE solicitacao_id = ? AND event_type = 'substituido_corrigido_rh'", [$idDesl]) === 10, '(20) controller: RH corrige via POST (auditoria acumulada)');
    // situação × motivo × data: nada da seleção anterior sobrevive
    $estado = static fn(int $id): array => $pdo->query('SELECT data_desligamento, motivo_saida, motivo_saida_outros_encrypted FROM solicitacoes_vaga WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    $check($estado($idDesl)['motivo_saida'] === 'outros' && Cipher::decrypt($estado($idDesl)['motivo_saida_outros_encrypted']) === 'Mudança de área', '(22) ativo: motivo escolhido ("outros") e complemento gravados');
    $r1 = SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, ['substituido_metadados_id' => (string)$mTra, 'data_desligamento' => date('d/m/Y', strtotime('+8 days')), 'motivo_saida' => 'promocao', 'justificativa' => 'Contrato era o transferido do setor.'], $rh, 'rh');
    $e1 = $estado($idDesl);
    $check(($r1['ok'] ?? false) === true && $e1['motivo_saida'] === 'transferencia' && $e1['motivo_saida_outros_encrypted'] === null && $e1['data_desligamento'] === date('Y-m-d', strtotime('+8 days')), '(22) ativo → transferido: motivo vira transferência (o escolhido é ignorado), complemento limpo, data informada gravada');
    $r2 = SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, ['substituido_metadados_id' => (string)$mCau, 'data_desligamento' => '01/01/2000', 'motivo_saida' => 'outros', 'motivo_saida_outros' => 'x', 'justificativa' => 'Na verdade o contrato é o desligado.'], $rh, 'rh');
    $e2 = $estado($idDesl);
    $check(($r2['ok'] ?? false) === true && $e2['motivo_saida'] === 'desligamento' && $e2['motivo_saida_outros_encrypted'] === null && $e2['data_desligamento'] === $dAtual, '(22) transferido → desligado: motivo = desligamento, data = demissão oficial (a informada é ignorada)');
    $r3 = SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, ['substituido_metadados_id' => (string)$mBia, 'data_desligamento' => date('d/m/Y', strtotime('+9 days')), 'motivo_saida' => 'desligamento', 'justificativa' => 'Voltando a um colaborador ativo.'], $rh, 'rh');
    $e3 = $estado($idDesl);
    $check(($r3['ok'] ?? false) === true && $e3['motivo_saida'] === 'desligamento' && $e3['data_desligamento'] === date('Y-m-d', strtotime('+9 days')), '(22) desligado → ativo: data prevista informada substitui a oficial anterior');
    $check(SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, ['substituido_metadados_id' => (string)$mAna, 'data_desligamento' => date('d/m/Y', strtotime('+9 days')), 'justificativa' => 'Sem motivo informado para ativo.'], $rh, 'rh')['ok'] === false, '(22) ativo sem motivo é recusado');
    // data de saída nunca anterior à admissão do contrato (backend), na criação e na retificação
    $check($rejeita(fn() => SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => (string)$mAna, 'data_desligamento' => '31/12/2019']), $gA, '127.0.0.1'), 'anterior à admissão'), '(23) criação: data de saída anterior à admissão é recusada');
    $check($rejeita(fn() => SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => (string)$mTra, 'data_desligamento' => '28/02/2021']), $gA, '127.0.0.1'), 'anterior à admissão'), '(23) criação: transferido com data anterior à admissão é recusado');
    $rAdm = SolicitacaoVaga::corrigirColaboradorSubstituido($idDesl, ['substituido_metadados_id' => (string)$mBia, 'data_desligamento' => '31/12/2019', 'motivo_saida' => 'promocao', 'justificativa' => 'Teste de data anterior à admissão.'], $rh, 'rh');
    $check(($rAdm['ok'] ?? true) === false && str_contains((string)($rAdm['error'] ?? ''), 'anterior à admissão'), '(23) retificação: data anterior à admissão é recusada');
    $dAdm = SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => (string)$mAna, 'data_desligamento' => '10/01/2020']), $gA, '127.0.0.1');
    $c['solic'][] = $dAdm;
    $check((string)$valor('SELECT data_desligamento FROM solicitacoes_vaga WHERE id = ?', [$dAdm]) === '2020-01-10', '(23) data igual à admissão é aceita (limite inclusivo)');
    $check($estado($idDesl)['data_desligamento'] === date('Y-m-d', strtotime('+9 days')), '(23) recusas não alteram o registro');
    // desligado cria sempre com motivo coerente, mesmo que o POST traga outro
    $idMotivo = SolicitacaoVaga::create($payload($sA, ['substituido_metadados_id' => (string)$mCau, 'motivo_saida' => 'promocao', 'data_desligamento' => '']), $gA, '127.0.0.1');
    $c['solic'][] = $idMotivo;
    $check((string)$valor('SELECT motivo_saida FROM solicitacoes_vaga WHERE id = ?', [$idMotivo]) === 'desligamento', '(24) criação: desligado grava motivo "desligamento" mesmo com POST divergente');
    [, , $htmlShow] = $requisitar($rh, 'rh', 'show', [], [], [(string)$idDesl]);
    [, , $htmlGestor] = $requisitar($gA, 'gestor', 'show', [], [], [(string)$idDesl]);
    $check(str_contains($htmlShow, 'Corrigir colaborador substituído') && !str_contains($htmlGestor, 'Corrigir colaborador substituído') && !str_contains($htmlShow . $htmlGestor, $cpfTransf), '(21) botão de correção só para Admin/RH e a tela não vaza CPF');
} finally {
    if ($c['solic'] !== []) {
        $in = implode(',', array_map('intval', $c['solic']));
        foreach (['solicitacao_vaga_auditoria' => 'solicitacao_id', 'solicitacao_vaga_aprovacoes' => 'solicitacao_id', 'solicitacao_vaga_kanban_historico' => 'solicitacao_id', 'solicitacao_vaga_notas' => 'solicitacao_id'] as $t => $col) {
            try { $pdo->exec("DELETE FROM {$t} WHERE {$col} IN ({$in})"); } catch (Throwable $e) {}
        }
        $pdo->exec("DELETE FROM solicitacoes_vaga WHERE id IN ({$in})");
    }
    if ($c['usuarios'] !== []) {
        $lu = implode(',', array_map('intval', $c['usuarios']));
        $pdo->exec("DELETE FROM solicitacoes_vaga WHERE solicitante_usuario_id IN ({$lu})");
        $pdo->exec("DELETE FROM usuario_setores WHERE usuario_id IN ({$lu})");
        $pdo->exec("DELETE FROM usuario_permissoes WHERE usuario_id IN ({$lu})");
        $pdo->exec("DELETE FROM auditoria_usuarios WHERE actor_usuario_id IN ({$lu}) OR target_usuario_id IN ({$lu})");
        $pdo->exec("UPDATE usuarios SET aprovador_usuario_id = NULL WHERE aprovador_usuario_id IN ({$lu})");
    }
    if ($c['metadados'] !== []) {
        $in = implode(',', array_map('intval', $c['metadados']));
        $pdo->exec("DELETE FROM colaboradores WHERE metadados_id IN ({$in}) OR slug LIKE 'zzsb-%'");
        $pdo->exec("DELETE FROM colaboradores_metadados WHERE id IN ({$in})");
    }
    if ($c['usuarios'] !== []) {
        $pdo->exec('DELETE FROM usuarios WHERE id IN (' . implode(',', array_map('intval', $c['usuarios'])) . ')');
    }
    if ($c['centros'] !== []) { $pdo->exec('DELETE FROM centros_custo WHERE id IN (' . implode(',', $c['centros']) . ')'); }
    if ($c['cargos'] !== []) { $pdo->exec('DELETE FROM cargos WHERE id IN (' . implode(',', $c['cargos']) . ')'); }
    if ($c['jornadas'] !== []) { $pdo->exec('DELETE FROM jornadas_trabalho WHERE id IN (' . implode(',', $c['jornadas']) . ')'); }
    foreach ($c['setores'] as $s) { $pdo->exec('DELETE FROM cargo_setores_metadados WHERE setor_id = ' . (int)$s); }
    zzLimparSetores($pdo, $c['setores']);
}

$check((int)$valor('SELECT COUNT(*) FROM solicitacoes_vaga') === $historicoAntes, '(14) solicitações preexistentes: contagem preservada, sem resíduo');
$check((string)$valor("SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', id, IFNULL(colaborador_substituido_id, 'N'), status_fluxo, IFNULL(data_desligamento, 'N')) ORDER BY id)) FROM solicitacoes_vaga") === $historicoHash, '(14) solicitações históricas (colaborador substituído, status, data) intactas');
$check((int)$valor('SELECT COUNT(*) FROM colaboradores') === $locaisAntes, '(14) sem resíduo em colaboradores');

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " falha(s).\n");
    exit(1);
}
echo "\nOK — colaborador substituído da Solicitação de Vaga (fonte oficial).\n";

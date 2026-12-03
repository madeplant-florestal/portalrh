<?php

/**
 * Integração — funções de interesse do Banco de Talentos, sobre o banco LOCAL. Cargos, funções, cadastros e usuários FICTÍCIOS (ZZFN),
 * removidos no final. Nada é enviado por e-mail. Exige banco local sem funções cadastradas e catálogo não ativado (senão pula).
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require_once APP_PATH . '/views/partials/modulo-topo.php';

SchemaManager::ensure();
$pdo = Database::conn();
if (!BancoTalentosRepository::disponivel(true) || !BancoTalentosFuncaoRepository::disponivel(true) || BancoTalentosFuncaoRepository::emUso()
    || (int)$pdo->query('SELECT (SELECT COUNT(*) FROM banco_talentos_funcoes) + (SELECT COUNT(*) FROM banco_talentos_cargos_nao_ofertados)')->fetchColumn() > 0) {
    echo "SKIP integration_banco_talentos_funcoes (migrations não aplicadas ou já há catálogo de funções no banco local)\n";
    exit(0);
}
$falhas = 0;
$check = static function (bool $c, string $msg) use (&$falhas): void {
    if ($c) {
        echo "  [ok] {$msg}\n";
        return;
    }
    $falhas++;
    fwrite(STDERR, "  [FALHOU] {$msg}\n");
};
$S = BancoTalentosFuncaoService::class;

// ---- 1. normalização e agrupamento (puro) ---------------------------------------------------------------------------------------
$check($S::chave('  analista   de logística J I ') === $S::chave('ANALISTA DE LOGISTICA  P I') && $S::chave('ANALISTA DE LOGISTICA II') === 'ANALISTA LOGISTICA', 'caixa, acento, espaços e sufixos de nível não distinguem a função');
foreach (['ALMOXARIFE JII', 'OPERADOR DE MÁQUINAS J3', 'ANALISTA DE TI JR II', 'OPERADOR DE MAQUINAS SI', 'MECANICO P I'] as $n) {
    $check(preg_match('/\b(J|P|S|JR|JII|SI|J3|I|II)$/', $S::chave($n)) === 0, "sufixo de nível removido: {$n}");
}
$check($S::chave('AUX. DE MECÂNICO') === $S::chave('AUXILIAR MECANICO') && $S::chave('OP DE FELLER') === 'OPERADOR FELLER' && $S::chave('ASSSITENTE FISCAL J I') === 'ASSISTENTE FISCAL', 'abreviações e erros de grafia conhecidos');
foreach ([['MOTORISTA DE CARRETA', 'MOTORISTA DE COMBOIO'], ['OP DE FELLER', 'OP DE SKIDDER'], ['MECANICO', 'ELETRICISTA'], ['ANALISTA DE LOGISTICA', 'ANALISTA ADMINISTRATIVO'],
    ['MECANICO', 'AUXILIAR MECANICO'], ['MECANICO', 'MEIO OFICIAL MECANICO'], ['SERVICOS GERAIS', 'SERVIÇOS GERAIS - AFIADOR'], ['ANALISTA DE RH', 'ASSISTENTE DE RH']] as [$a, $b]) {
    $check($S::chave($a) !== $S::chave($b), "funções diferentes permanecem separadas: {$a} x {$b}");
}
$check($S::nomePublico('ANALISTA DE LOGISTICA J I') === 'Analista de Logística' && $S::nomePublico('ASSISITENTE DE RH J I') === 'Assistente de RH', 'nome público legível');
$g = $S::agrupar([['id' => 1, 'nome' => 'ANALISTA ADMINISTRATIVO'], ['id' => 2, 'nome' => 'ANALISTA ADMINISTRATIVO PII'], ['id' => 3, 'nome' => 'TRAINEE MOTORISTA DE COMBOIO'],
    ['id' => 4, 'nome' => 'MOTORISTA DE COMBOIO'], ['id' => 5, 'nome' => 'TEC.MECANICO EM AUTOMOCAO'], ['id' => 6, 'nome' => 'ZZ ING OPACO 1']]);
$check(count($g) === 4 && count($g['ANALISTA ADMINISTRATIVO']['cargos']) === 2 && $g['ANALISTA ADMINISTRATIVO']['situacao'] === 'segura', 'agrupamento equivalente; resíduo "ZZ " ignorado');
$check($g['TRAINEE MOTORISTA COMBOIO']['situacao'] === 'revisar' && $g['TECNICO MECANICO AUTOMOCAO']['situacao'] === 'revisar' && $g['MOTORISTA COMBOIO']['situacao'] === 'segura', 'ambíguos saem para revisão (trainee, grafia duvidosa)');
$check($S::possiveisDuplicidades(['Operador de Máquinas', 'Operador de Máquinas Florestais']) !== [] && $S::possiveisDuplicidades(['Analista de RH', 'Analista de TI', 'Assistente de PCM', 'Assistente de PCP']) === [], 'duplicidades apontadas sem ruído de siglas');

// ---- fixtures ----------------------------------------------------------------------------------------------------------------------
$suf = substr((string)time(), -6);
$nomeA = "ZZFN{$suf} ANALISTA";
$cargo = static function (string $nome, string $cod) use ($pdo): int {
    $pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, descricao_oficial, slug, ativo) VALUES (?, ?, ?, ?, 1)')->execute([$cod, $nome, $nome, strtolower(str_replace(' ', '-', $cod . '-' . $nome))]);
    return (int)$pdo->lastInsertId();
};
$cargos = [$cargo($nomeA, "Z{$suf}1"), $cargo("{$nomeA} J I", "Z{$suf}2"), $cargo("ZZFN{$suf} MOTORISTA", "Z{$suf}3"), $cargo("ZZFN{$suf} SEM FUNCAO", "Z{$suf}4")];
$cadastros = [];
$usuarios = [];
$historicoAntes = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM banco_talentos_funcoes_historico')->fetchColumn();
$fr = new BancoTalentosFuncaoRepository();
$svcF = new BancoTalentosFuncaoService($fr);
$svc = new BancoTalentosService();
$repo = $svc->repositorio();
$tmp = tempnam(sys_get_temp_dir(), 'zzfn');
file_put_contents($tmp, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
$arq = ['name' => 'cv.pdf', 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
$cpf = static function (int $base): string {
    $d = str_split(str_pad((string)$base, 9, '4', STR_PAD_LEFT));
    for ($t = 9; $t <= 10; $t++) {
        $s = 0;
        for ($i = 0; $i < $t; $i++) {
            $s += (int)$d[$i] * ($t + 1 - $i);
        }
        $r = ($s * 10) % 11;
        $d[] = (string)($r === 10 ? 0 : $r);
    }
    return implode('', $d);
};
$dados = static fn(string $c, array $extra): array => $extra + [
    'cpf' => $c, 'nome' => 'ZZFN Candidato', 'email' => 'zzfn.' . $suf . '@teste.local', 'telefone' => '(67) 99999-0000',
    'experiencia' => 'Experiência de teste automatizado.', 'disponibilidade' => 'disponivel', 'consentimento' => '1',
];
$renderPublico = static function (): string {
    $ctl = new BancoTalentosPublicController();
    ob_start();
    $ctl->form();
    return (string)ob_get_clean();
};

try {
    // ---- 2. antes de publicar: comportamento anterior; cadastro antigo por cargo ----------------------------------------------------
    $check(str_contains($renderPublico(), 'name="cargos[]"'), 'catálogo não ativado: o formulário continua por cargo oficial');
    $v = $svc->validar($dados($cpf(310000000 + (int)$suf), ['cargos' => [$cargos[0], $cargos[1], $cargos[3]]]), true);
    $antigo = $svc->cadastrar($v['dados'], $arq)['cadastro_id'];
    $cadastros[] = $antigo;
    $svc->confirmarCadastro($antigo);
    $consentAntes = count($repo->consentimentos($antigo));

    // ---- 3. sugestões e publicação ---------------------------------------------------------------------------------------------------
    $chaveA = $S::chave($nomeA);
    $chaveM = $S::chave("ZZFN{$suf} MOTORISTA");
    $check(isset($svcF->sugestoes()[$chaveA]) && count($svcF->sugestoes()[$chaveA]['cargos']) === 2, 'sugestão agrupa os dois níveis do mesmo cargo');
    $r = $svcF->aplicarSugestoes([$chaveA, $chaveM, 'chave inexistente'], null);
    $check($r['funcoes'] === 2 && $r['cargos'] === 3 && $r['interesses'] === 0, 'em preparação: cria só o escolhido, sem derivar interesses');
    $r2 = $svcF->aplicarSugestoes([$chaveA, $chaveM], null);
    $check($r2['funcoes'] === 0 && $r2['cargos'] === 0 && $r2['interesses'] === 0, 'publicação é idempotente');
    $idA = (int)$fr->findPorNomeNormalizado($chaveA)['id'];
    $idM = (int)$fr->findPorNomeNormalizado($chaveM)['id'];
    $html = $renderPublico();
    $check(!BancoTalentosFuncaoRepository::emUso() && str_contains($html, 'name="cargos[]"') && !str_contains($html, 'name="funcoes[]"') && str_contains($html, 'role="combobox"') && str_contains($html, 'informe os cargos de seu interesse'), 'funções em preparação NÃO mudam o formulário (cargos, com a mesma busca e texto coerente)');
    $check($fr->interessesDoCadastro($antigo) === [], 'nenhum interesse derivado antes da ativação');

    // ativação parcial é impossível enquanto houver cargo sem decisão
    $t = $svcF->ativarCatalogo($fr->assinatura(), null);
    $check(!$t['ok'] && str_contains($t['mensagem'], 'sem decisão') && !BancoTalentosFuncaoRepository::emUso(), 'ativação parcial recusada (cargos pendentes)');
    // o RH decide os demais como "não ofertados" (inclui o que já existia no banco local; removido no fim)
    $pendentes = array_column($fr->cargosPendentes(), 'id');
    $assinaturaVelha = $fr->assinatura();
    $check($svcF->naoOfertar($pendentes, null) === count($pendentes) && $fr->cargosPendentes() === [] && $svcF->impedimentoAtivacao() === null, 'decisão explícita zera os pendentes');
    $check(!isset($svcF->sugestoes()[$S::chave("ZZFN{$suf} SEM FUNCAO")]), 'cargo não ofertado deixa de ser sugerido');
    $t = $svcF->ativarCatalogo($assinaturaVelha, null);
    $check(!$t['ok'] && str_contains($t['mensagem'], 'mudou') && !BancoTalentosFuncaoRepository::emUso(), 'conjunto alterado depois da revisão: ativação recusada, nada gravado');
    $check($svcF->reofertar($cargos[3], null) && !$svcF->ativarCatalogo($fr->assinatura(), null)['ok'] && $svcF->naoOfertar([$cargos[3]], null) === 1, 'cargo reconsiderado volta a bloquear a ativação');

    $t = $svcF->ativarCatalogo($fr->assinatura(), null);
    $check($t['ok'] && BancoTalentosFuncaoRepository::emUso(), 'ativação completa');
    $check(!$svcF->ativarCatalogo($fr->assinatura(), null)['ok'], 'ativar de novo é recusado');
    $check(array_column($fr->interessesDoCadastro($antigo), 'origem') === ['migracao'] && count($repo->cargosDoCadastro($antigo)) === 3 && count($repo->consentimentos($antigo)) === $consentAntes && $repo->find($antigo)['disponibilidade'] === 'disponivel', 'UM interesse derivado (sem duplicar); vínculos antigos, consentimento e disponibilidade preservados');
    $check(in_array('catalogo_ativado', array_column($fr->historicoCatalogo(), 'evento'), true), 'ativação auditada');

    // retorno seguro enquanto ninguém escolheu funções
    $t = $svcF->voltarCatalogoAnterior(null);
    $check($t['ok'] && !BancoTalentosFuncaoRepository::emUso() && str_contains($renderPublico(), 'name="cargos[]"') && count($fr->cargosDaFuncao((int)$fr->findPorNomeNormalizado($chaveA)['id'])) === 2 && count($repo->cargosDoCadastro($antigo)) === 3, 'retorno seguro: formulário anterior, funções e cargos antigos preservados');
    $check($svcF->ativarCatalogo($fr->assinatura(), null)['ok'] && count($fr->interessesDoCadastro($antigo)) === 1, 'reativação recria o interesse derivado');
    $check(count($fr->cargosDaFuncao($idA)) === 2 && count($fr->historico($idA)) === 3, 'vínculos persistidos com IDs oficiais e histórico (criada + 2 vínculos)');

    // ---- 4. administração -----------------------------------------------------------------------------------------------------------
    $vazia = $svcF->salvar(null, "ZZFN{$suf} Função Sem Cargo", 'desc', 0, null);
    $check($vazia['ok'] && $fr->cargosDaFuncao($vazia['id']) === [], 'função sem cargos é permitida');
    $check($svcF->salvar(null, "zzfn{$suf}  analista", '', 0, null)['ok'] === false, 'nome equivalente a função existente é recusado');
    $check($svcF->salvar(null, ' ', '', 0, null)['ok'] === false, 'nome vazio é recusado');
    $check($svcF->vincular($idM, $cargos[0], null) === false, 'cargo já vinculado não entra em outra função');
    $check($svcF->vincular($vazia['id'], $cargos[3], null) && $svcF->desvincular($vazia['id'], $cargos[3], null) && !$svcF->desvincular($vazia['id'], $cargos[3], null), 'vincular e desvincular');
    $check(count($fr->interessesDoCadastro($antigo)) === 2, 'interesse derivado no vínculo permanece após desvincular');
    try {
        $pdo->prepare('DELETE FROM banco_talentos_funcoes WHERE id = ?')->execute([$idA]);
        $check(false, 'função com vínculos não pode ser excluída');
    } catch (PDOException $e) {
        $check(true, 'função com vínculos não pode ser excluída (FK)');
    }

    // ---- 5. candidato -----------------------------------------------------------------------------------------------------------------
    $html = $renderPublico();
    $check(str_contains($html, 'Quais funções são do seu interesse?') && str_contains($html, 'name="funcoes[]"') && !str_contains($html, 'name="cargos[]"') && str_contains($html, 'role="combobox"') && str_contains($html, 'role="listbox"') && str_contains($html, 'data-bt-busca-aviso'), 'formulário público por função, com busca acessível');
    $muitas = [$idA, $idM];
    for ($i = 0; $i < 9; $i++) {
        $muitas[] = $svcF->salvar(null, "ZZFN{$suf} Extra {$i}x", '', 0, null)['id'];
    }
    foreach (['nenhuma' => [], '11 funções' => $muitas, 'inexistente' => [999999999], 'injeção' => ['1 OR 1=1']] as $caso => $ids) {
        $check(isset($svc->validar($dados($cpf(1), ['funcoes' => $ids]), true)['erros']['funcoes']), "backend rejeita: {$caso}");
    }
    $check(isset($svc->validar($dados($cpf(1), ['cargos' => [$cargos[0]]]), true)['erros']['funcoes']), 'com funções publicadas, enviar cargo não vale');
    $check(!isset($svc->validar($dados($cpf(1), ['funcoes' => array_slice($muitas, 0, 10)]), true)['erros']['funcoes']), '10 funções são aceitas');
    $v = $svc->validar($dados($cpf(320000000 + (int)$suf), ['funcoes' => [$idA, $idM, $idM]]), true);
    $novo = $svc->cadastrar($v['dados'], $arq)['cadastro_id'];
    $cadastros[] = $novo;
    $svc->confirmarCadastro($novo);
    $check($v['erros'] === [] && count($fr->interessesDoCadastro($novo)) === 2 && $repo->cargosDoCadastro($novo) === [] && count($repo->consentimentos($novo)) === 1 && !empty($repo->find($novo)['curriculo_arquivo']), 'cadastro com várias funções, com currículo e consentimento');

    $check($svcF->definirAtivo($idM, false, null) && !in_array($idM, array_map('intval', array_column($fr->ativas(), 'id')), true), 'função inativa deixa de ser oferecida');
    $check(isset($svc->validar($dados($cpf(1), ['funcoes' => [$idM]]), true)['erros']['funcoes']), 'função inativa não pode ser escolhida');
    $svc->atualizarDados($novo, $svc->validar($dados('', ['funcoes' => [$vazia['id']]]), false)['dados'], null);
    $ids = array_map('intval', array_column($fr->interessesDoCadastro($novo), 'id'));
    sort($ids);
    $esperado = [$idM, $vazia['id']];
    sort($esperado);
    $check($ids === $esperado, 'edição troca as funções ativas e preserva a inativa');

    $svc->atualizarDados($antigo, $svc->validar($dados('', ['funcoes' => [$vazia['id']]]), false)['dados'], null);
    $fr->derivarInteressesAntigos();
    $check(!in_array($idA, array_map('intval', array_column($fr->interessesDoCadastro($antigo), 'id')), true) && count($repo->cargosDoCadastro($antigo)) === 3, 'depois da escolha própria, a derivação não repõe função removida; cargos antigos ficam');

    $t = $svcF->voltarCatalogoAnterior(null);
    $check(!$t['ok'] && str_contains($t['mensagem'], 'Não é seguro') && BancoTalentosFuncaoRepository::emUso(), 'retorno recusado depois que candidatos escolheram funções');
    $check($svcF->salvar($idA, "ZZFN{$suf} Analista Renomeado", '', 0, null)['ok'] && BancoTalentosFuncaoRepository::emUso() && array_map('intval', array_column($fr->interessesDoCadastro($antigo), 'id')) === [$vazia['id']], 'edição posterior não troca o catálogo nem apaga interesses');

    // Kanban com interesses por função
    $kanban = array_column($repo->paraKanban(500), 'cargos', 'id');
    $check(isset($kanban[$novo]) && str_contains((string)$kanban[$novo], 'ZZFN'), 'Kanban mostra as funções do candidato');

    // a última função ativa não pode ser inativada com o catálogo ativo
    foreach ($fr->ativas() as $fn) {
        if ((int)$fn['id'] !== $idA) {
            $svcF->definirAtivo((int)$fn['id'], false, null);
        }
    }
    $check(!$svcF->definirAtivo($idA, false, null) && $fr->totalAtivas() === 1, 'a última função ativa é protegida');
    $svcF->definirAtivo($vazia['id'], true, null);

    // ---- 6. gestão: filtro e exibição -----------------------------------------------------------------------------------------------
    $agora = new DateTimeImmutable('now');
    $lista = $repo->listar(['q' => 'ZZFN', 'funcao_id' => $idA], 1, 20, $agora, 30);
    $check($lista['total'] === 0, 'filtro por função respeita a escolha atual');
    $lista = $repo->listar(['q' => 'ZZFN', 'funcao_id' => $vazia['id']], 1, 20, $agora, 30);
    $check($lista['total'] === 2 && str_contains((string)$lista['itens'][0]['cargos'], 'Função Sem Cargo'), 'filtro por função e nomes das funções na listagem');

    // ---- 7. autorização dos endpoints (processos separados) ------------------------------------------------------------------------
    $req = static function (int $uid, string $role, string $metodo, array $args = [], ?array $post = null, array $get = []): array {
        $cmd = [PHP_BINARY, __DIR__ . '/fixture_requisicao_http.php', (string)$uid, $role, '0', 'AdminBancoTalentosController', $metodo, json_encode((object)$get), json_encode($args)];
        if ($post !== null) {
            $cmd[] = json_encode($post);
        }
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = (string)stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($p);
        $st = preg_match('/@@STATUS=(\d+)@@\s*$/', $out, $m) ? (int)$m[1] : 0;
        return [$st, $out];
    };
    $usuario = static function (string $role, array $perms) use (&$usuarios, $suf, $pdo): int {
        $id = User::create('ZZFN ' . $role, 'zzfn.' . $role . count($usuarios) . '.' . $suf . '@teste.local', password_hash('x', PASSWORD_BCRYPT), $role);
        User::setActiveStatus($id, true);
        $usuarios[] = $id;
        if ($perms !== []) {
            $st = $pdo->prepare('SELECT id FROM permissoes WHERE codigo = ?');
            Authorization::sincronizar($id, array_map(static function (string $c) use ($st): int {
                $st->execute([$c]);
                return (int)$st->fetchColumn();
            }, $perms));
        }
        return $id;
    };
    $admin = $usuario('admin', []);
    $viewer = $usuario('viewer', ['banco_talentos.visualizar', 'banco_talentos.gerenciar']);
    foreach ([[[], 'data-bt-funcoes-lista'], [['etapa' => 2], 'data-bt-sem-funcao'], [['etapa' => 2, 'ver' => 'sugestoes'], 'data-bt-sugestoes'], [['etapa' => 2, 'ver' => 'sugestoes'], 'data-bt-duplicidades'],
        [['etapa' => 3], 'data-bt-previa'], [['etapa' => 4], 'data-bt-ativacao'], [['etapa' => 99], 'data-bt-ativacao']] as [$get, $marca]) {
        [$st, $corpo] = $req($admin, 'admin', 'funcoes', [], null, $get);
        $check($st === 200 && str_contains($corpo, 'data-bt-etapas') && str_contains($corpo, $marca), 'Admin consulta ' . json_encode($get) . " → {$marca}");
    }
    [$st, $corpo] = $req($admin, 'admin', 'funcao', [(string)$idA]);
    $check($st === 200 && str_contains($corpo, 'data-bt-funcao-cargos') && str_contains($corpo, 'data-bt-funcao-historico'), 'Admin consulta os cargos e o histórico da função');
    foreach ([['funcoes', [], null], ['funcao', [(string)$idA], null], ['funcaoCriar', [], ['nome' => "ZZFN{$suf} Invasor"]], ['funcaoSalvar', [(string)$idA], ['nome' => 'x y']],
        ['funcaoSituacao', [(string)$idA], ['ativo' => '0']], ['funcaoVincular', [(string)$idA], ['cargos' => [$cargos[3]]]], ['funcaoDesvincular', [(string)$idA], ['cargo_id' => $cargos[0]]],
        ['funcaoSugestoes', [], ['chaves' => [$S::chave("ZZFN{$suf} SEM FUNCAO")]]], ['catalogoAtivar', [], ['revisado' => '1']], ['catalogoVoltar', [], []],
        ['cargosNaoOfertar', [], ['cargos' => [$cargos[0]]]], ['cargosVincularPendentes', [], ['funcao_id' => $idA, 'cargos' => [$cargos[3]]]], ['cargosReofertar', [], ['cargo_id' => $cargos[3]]]] as [$m, $a, $post]) {
        [$st] = $req($viewer, 'viewer', $m, $a, $post);
        $check($st === 403, "Viewer (mesmo com permissões gravadas): {$m} → 403");
    }
    $check($fr->findPorNomeNormalizado($S::chave("ZZFN{$suf} Invasor")) === null && count($fr->cargosDaFuncao($idA)) === 2 && (bool)$fr->find($idA)['ativo'], 'nenhuma alteração pelas tentativas negadas');
    [$st] = $req($admin, 'admin', 'funcaoSituacao', [(string)$idA], ['ativo' => '0', 'csrf' => 'x']);
    $check($st === 400 && (bool)$fr->find($idA)['ativo'], 'sem CSRF válido: 400');
    [$st] = $req($admin, 'admin', 'funcaoSituacao', [(string)$idA], ['ativo' => '0']);
    $check($st === 302 && !$fr->find($idA)['ativo'], 'Admin inativa pela rota');
    $rh = $usuario('rh', []);
    [$st, $corpo] = $req($rh, 'rh', 'funcoes');
    $check($st === 200 && str_contains($corpo, 'data-bt-catalogo="ativo"'), 'RH consulta o catálogo ativo');
    [$st] = $req($rh, 'rh', 'funcaoSituacao', [(string)$idA], ['ativo' => '1']);
    $check($st === 302 && (bool)$fr->find($idA)['ativo'], 'RH altera função pela rota');
    // retorno + ativação pelas rotas (limpa antes as escolhas fictícias)
    $pdo->prepare('DELETE FROM banco_talentos_interesses WHERE cadastro_id IN (' . implode(',', $cadastros) . ") AND origem = ?")->execute(['candidato']);
    [$st] = $req($rh, 'rh', 'catalogoVoltar', [], []);
    $check($st === 302 && !BancoTalentosFuncaoRepository::emUso(), 'RH volta ao catálogo anterior pela rota');
    $check(in_array($cargos[3], array_column($fr->cargosPendentes(), 'id'), true) && !$svcF->ativarCatalogo($fr->assinatura(), null)['ok'], 'cargo desvinculado volta a pendente e bloqueia nova ativação');
    // "não ofertar" em massa: sem confirmação (ou com confirmação de outro conjunto) nada é gravado
    $alvo = array_map('intval', array_column($fr->cargosPendentes(), 'id'));
    sort($alvo);
    [$st, $corpo] = $req($rh, 'rh', 'cargosNaoOfertar', [], ['cargos' => $alvo]);
    $check($st === 200 && str_contains($corpo, 'data-bt-confirmacao') && str_contains($corpo, count($alvo) . ' cargo(s) deixarão') && count($fr->cargosPendentes()) === count($alvo), 'não ofertar pede confirmação com a quantidade e não grava');
    [$st, $corpo] = $req($rh, 'rh', 'cargosNaoOfertar', [], ['cargos' => $alvo, 'confirmacao' => sha1('outro')]);
    $check($st === 200 && str_contains($corpo, 'data-bt-confirmacao') && count($fr->cargosPendentes()) === count($alvo), 'confirmação que não corresponde ao conjunto é recusada');
    [$st] = $req($rh, 'rh', 'cargosNaoOfertar', [], ['cargos' => $alvo, 'confirmacao' => sha1(implode(',', $alvo))]);
    $check($st === 302 && $fr->cargosPendentes() === [], 'confirmado: grava exatamente o conjunto mostrado');
    // vincular pendentes a uma função pela lista
    $svcF->reofertar($cargos[3], null);
    [$st] = $req($rh, 'rh', 'cargosVincularPendentes', [], ['funcao_id' => $idA, 'cargos' => [$cargos[3]]]);
    $check($st === 302 && in_array($cargos[3], array_map('intval', array_column($fr->cargosDaFuncao($idA), 'id')), true), 'RH vincula cargo pendente à função pela lista');
    // sugestão que precisa de decisão exige confirmação
    $trainee = $cargo("ZZFN{$suf} TRAINEE AJUDANTE", "Z{$suf}5");
    $cargos[] = $trainee;
    $chaveT = $S::chave("ZZFN{$suf} TRAINEE AJUDANTE");
    [$st, $corpo] = $req($rh, 'rh', 'funcaoSugestoes', [], ['chaves' => [$chaveT]]);
    $check($st === 200 && str_contains($corpo, 'data-bt-confirmacao') && $fr->findPorNomeNormalizado($chaveT) === null, 'criar sugestão ambígua pede confirmação');
    [$st] = $req($rh, 'rh', 'funcaoSugestoes', [], ['chaves' => [$chaveT], 'confirmacao' => sha1($chaveT)]);
    $check($st === 302 && $fr->findPorNomeNormalizado($chaveT) !== null, 'confirmada, a função é criada');
    [$st] = $req($rh, 'rh', 'catalogoAtivar', [], ['assinatura' => $fr->assinatura()]);
    $check($st === 302 && !BancoTalentosFuncaoRepository::emUso(), 'ativação sem confirmar a revisão é recusada');
    [$st] = $req($rh, 'rh', 'catalogoAtivar', [], ['assinatura' => $fr->assinatura(), 'revisado' => '1']);
    $check($st === 302 && BancoTalentosFuncaoRepository::emUso() && (int)$pdo->query("SELECT COUNT(*) FROM auditoria_usuarios WHERE action = 'banco_talentos.funcao_catalogo_ativado' AND actor_usuario_id = {$rh}")->fetchColumn() === 1, 'RH ativa pela rota, com auditoria do autor');
} finally {
    @unlink($tmp);
    foreach ($cadastros as $id) {
        $c = $repo->find($id);
        if ($c && $c['curriculo_arquivo']) {
            @unlink(Upload::dirCurriculosBancoTalentos() . DIRECTORY_SEPARATOR . basename($c['curriculo_arquivo']));
        }
        $pdo->prepare('DELETE FROM banco_talentos_cadastros WHERE id = ?')->execute([$id]);
    }
    $pdo->exec('UPDATE banco_talentos_catalogo SET ativado_em = NULL, ativado_por = NULL WHERE id = 1');
    $pdo->exec('DELETE FROM banco_talentos_cargos_nao_ofertados');
    $pdo->exec("DELETE FROM banco_talentos_funcoes_historico WHERE funcao_id IS NULL AND id > {$historicoAntes}");
    $like = $pdo->quote("ZZFN{$suf}%");
    $pdo->exec("DELETE fc FROM banco_talentos_funcao_cargos fc JOIN banco_talentos_funcoes f ON f.id = fc.funcao_id WHERE f.nome_normalizado LIKE {$like}");
    $pdo->exec("DELETE h FROM banco_talentos_funcoes_historico h JOIN banco_talentos_funcoes f ON f.id = h.funcao_id WHERE f.nome_normalizado LIKE {$like}");
    $pdo->exec("DELETE FROM banco_talentos_funcoes WHERE nome_normalizado LIKE {$like}");
    $pdo->exec('DELETE FROM cargos WHERE id IN (' . implode(',', array_map('intval', $cargos)) . ')');
    foreach ($usuarios as $id) {
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE actor_usuario_id = ? OR target_usuario_id = ?')->execute([$id, $id]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
    }
}
echo $falhas === 0 ? "OK integration_banco_talentos_funcoes\n" : "FALHOU integration_banco_talentos_funcoes ({$falhas})\n";
exit($falhas === 0 ? 0 : 1);

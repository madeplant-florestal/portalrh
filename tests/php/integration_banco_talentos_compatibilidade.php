<?php

/**
 * Integração — BT-02: talentos compatíveis com vagas, sobre o banco LOCAL. Cargos, funções, vagas, cadastros e usuários FICTÍCIOS (ZZBT2),
 * removidos no final. Nada é enviado por e-mail. Exige as migrations do Banco de Talentos e 2026-12-05-vagas-cargo.sql (senão pula).
 */
require __DIR__ . '/../../app/core/bootstrap.php';

SchemaManager::ensure();
RecruitmentWebhookSchemaService::ensureSchema();
$pdo = Database::conn();
if (!BancoTalentosRepository::disponivel(true) || !BancoTalentosFuncaoRepository::disponivel(true) || !VagaCargoService::schemaSuportaCargo()) {
    echo "SKIP integration_banco_talentos_compatibilidade (migrations do Banco de Talentos / vagas-cargo não aplicadas)\n";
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

$suf = substr((string)time(), -6);
$mk = "ZZBT2{$suf}";
$ids = ['cargos' => [], 'funcoes' => [], 'cadastros' => [], 'vagas' => [], 'usuarios' => []];
$historicoAntes = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM banco_talentos_funcoes_historico')->fetchColumn();
$fr = new BancoTalentosFuncaoRepository();
$repo = new BancoTalentosRepository();
$service = new BancoTalentosCompatibilidadeService($repo);

$cargo = static function (string $nome, int $n) use ($pdo, $mk, $suf, &$ids): int {
    $pdo->prepare('INSERT INTO cargos (codigo_cargo, nome, descricao_oficial, slug, ativo) VALUES (?, ?, ?, ?, 1)')
        ->execute(["Y{$suf}{$n}", "{$mk} {$nome}", "{$mk} {$nome}", strtolower("{$mk}-{$n}")]);
    return $ids['cargos'][] = (int)$pdo->lastInsertId();
};
$funcao = static function (string $nome) use ($fr, $mk, &$ids): int {
    return $ids['funcoes'][] = $fr->inserir("{$mk} {$nome}", "{$mk} {$nome}", null, 0);
};
$talento = static function (string $nome, array $o = []) use ($pdo, $repo, $mk, $suf, &$ids): int {
    $n = count($ids['cadastros']) + 1;
    $pdo->prepare('INSERT INTO banco_talentos_cadastros (cpf, nome, email, telefone, experiencia, disponibilidade, status, expira_em, termo_versao) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([str_pad($suf . $n, 11, '8', STR_PAD_LEFT), "{$mk} {$nome}", "zzbt2.{$suf}.{$n}@teste.local", '67999990000', 'Experiência <b>declarada</b> ' . $nome,
            $o['disp'] ?? 'disponivel', $o['status'] ?? 'ativo', date('Y-m-d H:i:s', strtotime($o['expira'] ?? '+6 months')), 'teste']);
    return $ids['cadastros'][] = (int)$pdo->lastInsertId();
};
$interesse = static function (int $cadastro, int $funcaoId, string $origem = 'candidato') use ($pdo): void {
    $pdo->prepare('INSERT INTO banco_talentos_interesses (cadastro_id, funcao_id, origem) VALUES (?, ?, ?)')->execute([$cadastro, $funcaoId, $origem]);
};
$vaga = static function (string $titulo, ?int $cargoId) use ($pdo, $mk, &$ids): array {
    $id = Vaga::create(['titulo' => "{$mk} {$titulo}", 'descricao' => 'd', 'requisitos' => 'CNH categoria E <script>', 'area' => 'a', 'local' => 'l', 'empresa_id' => null, 'ativo' => 0, 'cargo_id' => $cargoId]);
    $ids['vagas'][] = $id;
    return Vaga::find($id);
};
$achados = static function (array $v, array $filtros = []) use ($service): array {
    $r = $service->buscar($service->contexto($v), $filtros, 1, 100);
    $mapa = [];
    foreach ($r['itens'] as $i) {
        $mapa[(int)$i['id']] = implode(' ', $i['motivos']);
    }
    return [$mapa, $r];
};
$http = static function (int $uid, string $role, string $metodo, array $args = [], array $post = []): array {
    $proc = proc_open(
        [PHP_BINARY, __DIR__ . '/fixture_requisicao_http.php', (string)$uid, $role, '0', 'AdminVagasController', $metodo, '[]', json_encode($args), $post === [] ? '' : json_encode($post)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $saida = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    $status = preg_match('/@@STATUS=(\d+)@@\s*$/', $saida, $m) ? (int)$m[1] : 0;
    return [$status, preg_replace('/@@STATUS=\d+@@\s*$/', '', $saida)];
};
$totalCandidaturas = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM candidaturas')->fetchColumn();
$retrato = static fn(): string => sha1(json_encode([
    $pdo->query("SELECT * FROM banco_talentos_cadastros WHERE nome LIKE '{$mk}%' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
    $pdo->query('SELECT cadastro_id, funcao_id, origem FROM banco_talentos_interesses ORDER BY 1, 2')->fetchAll(PDO::FETCH_NUM),
    $pdo->query('SELECT cadastro_id, cargo_id FROM banco_talentos_cargos_interesse ORDER BY 1, 2')->fetchAll(PDO::FETCH_NUM),
]));

try {
    $analista = $cargo('ANALISTA CONTABIL', 1);
    $analistaSr = $cargo('ANALISTA CONTABIL SR III', 2);
    $fiscal = $cargo('ANALISTA FISCAL', 3);
    $semFuncao = $cargo('ALMOXARIFE', 4);
    $fContabil = $funcao('Analista Contábil');
    $fFiscal = $funcao('Analista Fiscal');
    $fr->vincularCargo($fContabil, $analista);
    $fr->vincularCargo($fContabil, $analistaSr);
    $fr->vincularCargo($fFiscal, $fiscal);

    $escolheu = $talento('Escolheu funcao');
    $interesse($escolheu, $fContabil);
    $interesse($escolheu, $fFiscal);
    $antigoOutroNivel = $talento('Antigo outro nivel');
    $repo->substituirCargos($antigoOutroNivel, [$analista]);
    $antigoExato = $talento('Antigo exato');
    $repo->substituirCargos($antigoExato, [$analistaSr, $analista]);
    $derivado = $talento('Derivado');
    $repo->substituirCargos($derivado, [$analistaSr]);
    $interesse($derivado, $fContabil, 'migracao');
    $fiscalSo = $talento('So fiscal');
    $interesse($fiscalSo, $fFiscal);
    $trocou = $talento('Trocou de funcao'); // marcou o cargo antes, mas depois escolheu outra função
    $repo->substituirCargos($trocou, [$analistaSr]);
    $interesse($trocou, $fFiscal);
    $almox = $talento('Almoxarife');
    $repo->substituirCargos($almox, [$semFuncao]);
    $indisponivel = $talento('Indisponivel', ['disp' => 'indisponivel']);
    $interesse($indisponivel, $fContabil);
    $vencido = $talento('Vencido nao processado', ['expira' => '-1 day']);
    $interesse($vencido, $fContabil);
    $retirado = $talento('Retirado', ['status' => 'retirado']);
    $interesse($retirado, $fContabil);
    $inativo = $talento('Inativo', ['status' => 'inativo']);
    $interesse($inativo, $fContabil);
    $pendente = $talento('Pendente', ['status' => 'pendente']);
    $interesse($pendente, $fContabil);

    $antes = [$totalCandidaturas(), $retrato()];

    // ---- correspondência (catálogo público NÃO ativado) -----------------------------------------------------------------------------
    $check(!BancoTalentosFuncaoRepository::emUso(), 'cenário com o catálogo em preparação');
    $v = $vaga('Analista Contabil Senior', $analistaSr);
    [$m, $r] = $achados($v);
    $esperado = [$escolheu, $antigoOutroNivel, $antigoExato, $derivado];
    $obtido = array_keys($m);
    sort($esperado);
    sort($obtido);
    $check($obtido === $esperado && $r['total'] === 4, 'vaga sênior: quem escolheu a função e quem marcou cargo da mesma função, sem duplicar');
    $check(str_contains($m[$escolheu], 'Escolheu a função') && str_contains($m[$derivado], 'ligado à função') && str_contains($m[$derivado], 'próprio cargo'), 'motivo: função escolhida / derivada / cargo exato');
    $check(str_contains($m[$antigoOutroNivel], 'mesma função') && !str_contains($m[$antigoOutroNivel], 'próprio cargo'), 'níveis diferentes da mesma função correspondem, com o motivo correto');
    $check(!isset($m[$fiscalSo]) && !isset($m[$almox]), 'especialidade diferente não corresponde');
    $check(!isset($m[$trocou]), 'a escolha atual de funções substitui o cargo marcado antes');
    $check(!isset($m[$indisponivel]) && $r['indisponiveis'] === 1, 'indisponível não é listado, só contado');
    $check(!isset($m[$vencido]) && !isset($m[$retirado]) && !isset($m[$inativo]) && !isset($m[$pendente]), 'vencido, retirado, inativo e pendente ficam fora');

    $filtra = static function (string $c) use ($achados, $v): array {
        $k = array_keys($achados($v, ['correspondencia' => $c])[0]);
        sort($k);
        return $k;
    };
    $check($filtra('funcao') === [$escolheu], 'filtro: escolheu a função');
    $x = [$antigoExato, $derivado];
    sort($x);
    $check($filtra('cargo') === $x, 'filtro: marcou o cargo da vaga');
    $x = [$antigoOutroNivel, $antigoExato];
    sort($x);
    $check($filtra('relacionado') === $x, 'filtro: cargo da mesma função');
    $check(count($achados($v, ['correspondencia' => "x' OR 1=1"])[0]) === 4, 'filtro desconhecido é ignorado');
    $check(array_keys($achados($v, ['q' => 'outro nivel'])[0]) === [$antigoOutroNivel] && $achados($v, ['q' => '%'])[0] === [], 'busca por nome, com curinga escapado');
    $p1 = $service->buscar($service->contexto($v), [], 1, 3);
    $p2 = $service->buscar($service->contexto($v), [], 2, 3);
    $check($p1['total'] === 4 && count($p1['itens']) === 3 && count($p2['itens']) === 1, 'paginação');

    // cargo sem função e vaga sem cargo
    [$m] = $achados($vaga('Almoxarife', $semFuncao));
    $check(array_keys($m) === [$almox] && $service->contexto($vaga('Almoxarife 2', $semFuncao))['funcao'] === null, 'cargo sem função pública: só quem marcou exatamente o cargo');
    [$m, $r] = $achados($vaga("{$mk} ANALISTA CONTABIL", null));
    $check($m === [] && $r['total'] === 0 && $r['indisponiveis'] === 0, 'vaga sem cargo não corresponde pelo título');
    $vazio = $cargo('SEM NINGUEM', 5);
    $check($achados($vaga('Sem ninguem', $vazio))[0] === [], 'sem correspondências');

    // vaga de solicitação usa o cargo da solicitação
    $sol = $pdo->query('SELECT id, cargo_id FROM solicitacoes_vaga ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if ($sol) {
        $e = (new VagaCargoService())->efetivo(['solicitacao_vaga_id' => $sol['id'], 'cargo_id' => $analista]);
        $check($e['origem'] === 'solicitacao' && $e['id'] === (int)$sol['cargo_id'], 'vaga de solicitação: prevalece o cargo da solicitação');
    } else {
        echo "  [aviso] sem solicitação no banco local: cargo herdado não verificado\n";
    }

    $check($antes === [$totalCandidaturas(), $retrato()], 'consultar não cria candidatura nem altera cadastros ou interesses');

    // ---- HTTP: permissões, proteção de dados e formulário de vaga -------------------------------------------------------------------
    $usuario = static function (string $role) use ($pdo, $mk, $suf, &$ids): int {
        $pdo->prepare('INSERT INTO usuarios (nome, email, senha_hash, role, is_supervisor, email_verified_at) VALUES (?, ?, ?, ?, 0, NOW())')
            ->execute(["{$mk} {$role}", "zzbt2.{$role}.{$suf}@teste.local", password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT), $role]);
        return $ids['usuarios'][] = (int)$pdo->lastInsertId();
    };
    $rh = $usuario('rh');
    [$st, $html] = $http($rh, 'rh', 'talentos', [(string)$v['id']]);
    $check($st === 200 && str_contains($html, "{$mk} Escolheu funcao") && str_contains($html, 'não o nível') && str_contains($html, '/admin/banco-de-talentos/' . $escolheu), 'RH vê a lista, o aviso de senioridade e o acesso ao perfil');
    $check(!str_contains($html, "{$mk} Indisponivel") && !str_contains($html, "{$mk} Retirado") && !str_contains($html, "{$mk} Vencido") && !str_contains($html, '@teste.local') && !str_contains($html, '67999990000'), 'sem nomes inelegíveis, e-mail, telefone ou CPF na lista');
    $check(str_contains($html, '&lt;script&gt;') && !str_contains($html, '<b>declarada'), 'requisitos e experiência escapados');
    foreach (['viewer', 'gestor'] as $role) {
        $uid = $usuario($role);
        [$st, $corpo] = $http($uid, $role, 'talentos', [(string)$v['id']]);
        $check($st === 403 && !str_contains($corpo, $mk), "{$role}: 403 sem dado nominal");
    }
    $check($http($rh, 'rh', 'talentos', ['999999999'])[0] === 404, 'vaga inexistente: 404');

    $setores = (new CatalogoMetadadosRepository('setores'))->listarOficiais();
    $post = static fn(string $t, array $extra = []): array => $extra + ['titulo' => "{$mk} {$t}", 'descricao' => 'd', 'requisitos' => 'r', 'area' => 'a', 'local' => 'l', 'setor_id' => (string)($setores[0]['id'] ?? '')];
    $buscaVaga = static function (string $t) use ($pdo, $mk): ?array {
        $st = $pdo->prepare('SELECT * FROM vagas WHERE titulo = ?');
        $st->execute(["{$mk} {$t}"]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    };
    $http($rh, 'rh', 'store', [], $post('HTTP nova', ['cargo_id' => (string)$analista]));
    $nova = $buscaVaga('HTTP nova');
    if ($nova) {
        $ids['vagas'][] = (int)$nova['id'];
    }
    $check($nova !== null && (int)$nova['cargo_id'] === $analista, 'criação de vaga grava o cargo oficial');
    $http($rh, 'rh', 'store', [], $post('HTTP invalida', ['cargo_id' => '999999999']));
    $check($buscaVaga('HTTP invalida') === null, 'cargo forjado é recusado na criação');
    $http($rh, 'rh', 'store', [], $post('HTTP sem cargo'));
    $sem = $buscaVaga('HTTP sem cargo');
    if ($sem) {
        $ids['vagas'][] = (int)$sem['id'];
    }
    $check($sem !== null && $sem['cargo_id'] === null, 'cargo continua opcional');
    if ($nova) {
        $atual = static fn(): array => Vaga::find((int)$nova['id']);
        $http($rh, 'rh', 'update', [(string)$nova['id']], $post('HTTP nova'));
        $check((int)$atual()['cargo_id'] === $analista, 'edição sem o campo não apaga o cargo');
        $http($rh, 'rh', 'update', [(string)$nova['id']], $post('HTTP nova', ['cargo_id' => (string)$fiscal, 'requisitos' => 'Requisito novo']));
        [$mapa] = $achados($atual());
        $check((int)$atual()['cargo_id'] === $fiscal && isset($mapa[$fiscalSo]) && !isset($mapa[$antigoOutroNivel]), 'trocar o cargo atualiza as correspondências');
        [, $html] = $http($rh, 'rh', 'talentos', [(string)$nova['id']]);
        $check(str_contains($html, 'Requisito novo'), 'requisitos atualizados aparecem na consulta');
        [, $html] = $http($rh, 'rh', 'edit', [(string)$nova['id']]);
        $check(str_contains($html, 'data-vaga-talentos') && str_contains($html, 'name="cargo_id"'), 'edição da vaga tem o cargo e a seção de talentos');
    }
    $check($totalCandidaturas() === $antes[0], 'nenhuma candidatura criada');
} finally {
    $lista = static fn(array $v): string => implode(',', array_map('intval', $v)) ?: '0';
    $pdo->exec('DELETE FROM vagas WHERE id IN (' . $lista($ids['vagas']) . ')');
    $pdo->exec('DELETE FROM banco_talentos_cadastros WHERE id IN (' . $lista($ids['cadastros']) . ')');
    $pdo->exec('DELETE FROM banco_talentos_funcao_cargos WHERE funcao_id IN (' . $lista($ids['funcoes']) . ')');
    $pdo->exec('DELETE FROM banco_talentos_funcoes_historico WHERE id > ' . $historicoAntes . ' AND funcao_id IN (' . $lista($ids['funcoes']) . ')');
    $pdo->exec('DELETE FROM banco_talentos_funcoes WHERE id IN (' . $lista($ids['funcoes']) . ')');
    $pdo->exec('DELETE FROM cargos WHERE id IN (' . $lista($ids['cargos']) . ')');
    foreach ($ids['usuarios'] as $id) {
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE actor_usuario_id = ? OR target_usuario_id = ?')->execute([$id, $id]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
    }
}
echo $falhas === 0 ? "OK integration_banco_talentos_compatibilidade\n" : "FALHOU integration_banco_talentos_compatibilidade ({$falhas})\n";
exit($falhas === 0 ? 0 : 1);

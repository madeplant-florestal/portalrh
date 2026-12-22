<?php

/**
 * VC-01 — Vagas confidenciais: visibilidade pública × confidencial, link exclusivo, confidencialidade interna (só Admin/RH),
 * superfícies públicas, webhooks e auditoria. Fixtures ZZVC (removidas ao final).
 * Chave dos links e base_url vêm do ambiente de teste (RH_TEST_VAGAS_CONF_CHAVE / RH_TEST_BASE_URL) — nada de config real.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

const VC_CHAVE = 'chave-de-teste-vc01-0123456789abcdef-ABCDEFGHIJ';
const VC_BASE = 'https://rh.exemplo.teste';
putenv('RH_TEST_VAGAS_CONF_CHAVE=' . VC_CHAVE);
putenv('RH_TEST_BASE_URL=' . VC_BASE);
SchemaManager::ensure();
RecruitmentWebhookSchemaService::ensureSchema();
$pdo = Database::conn();
if (!VagaVisibilidadeService::schemaSuporta()) {
    echo "SKIP integration_vagas_confidenciais (migration 2026-12-22-vagas-confidenciais pendente)\n";
    exit(0);
}
$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if ($cond) {
        echo "  [ok] {$msg}\n";
        return;
    }
    $falhas[] = $msg;
    fwrite(STDERR, "  [FALHOU] {$msg}\n");
};
$mk = 'zzvc' . substr(md5(uniqid('', true)), 0, 8);
$vagas = [];
$eventos = [];
$comRole = static function (?string $role, callable $fn, bool $sup = false) {
    $antes = [$_SESSION['user_role'] ?? null, $_SESSION['user_is_supervisor'] ?? null, $_SESSION['user_id'] ?? null];
    $_SESSION['user_role'] = $role;
    $_SESSION['user_is_supervisor'] = $sup;
    $_SESSION['user_id'] = 1;
    try {
        return $fn();
    } finally {
        [$_SESSION['user_role'], $_SESSION['user_is_supervisor'], $_SESSION['user_id']] = $antes;
    }
};
$http = static function (int $userId, string $role, string $controller, string $metodo, array $get = [], array $args = [], array $post = [], bool $sup = false): array {
    $proc = proc_open(
        [PHP_BINARY, __DIR__ . '/fixture_requisicao_http.php', (string)$userId, $role, $sup ? '1' : '0', $controller, $metodo, $get === [] ? '' : json_encode($get), json_encode($args), $post === [] ? '' : json_encode($post)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['RH_TEST_VAGAS_CONF_CHAVE' => VC_CHAVE, 'RH_TEST_BASE_URL' => VC_BASE] + getenv()
    );
    $saida = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    $status = 0;
    if (preg_match('/@@STATUS=(\d+)@@\s*$/', $saida, $m)) {
        $status = (int)$m[1];
    }
    return [$status, $saida];
};
$novaVaga = static function (string $titulo, string $vis, int $ativo = 1) use ($mk, &$vagas): int {
    $id = Vaga::create(['titulo' => "{$titulo} {$mk}", 'descricao' => "Descricao {$titulo} {$mk}", 'requisitos' => "Requisitos {$titulo} {$mk}", 'area' => 'ZZ', 'local' => "Local {$mk}", 'empresa_id' => null, 'ativo' => $ativo, 'visibilidade' => $vis]);
    return $vagas[] = $id;
};
$cand = static function (int $vagaId, string $cpf, string $nome) use ($mk): int {
    return Candidatura::create(['vaga_id' => $vagaId, 'nome' => "{$nome} {$mk}", 'email' => "{$mk}@exemplo.teste", 'telefone' => '(11) 91234-5678', 'cpf' => $cpf, 'cargo_pretendido' => 'X', 'experiencia' => 'Y', 'pdf_path' => "{$mk}.pdf", 'status' => 'novo']);
};
$ids = static fn(array $lista): array => array_map('intval', array_column($lista, 'id'));

try {
    // ===== 1. política central =====
    echo "1) Política central de visibilidade\n";
    foreach (['admin' => true, 'rh' => true, 'gestor' => false, 'viewer' => false, '' => false, 'outro' => false] as $role => $esperado) {
        $check($comRole($role, static fn() => VagaVisibilidadeService::podeVerConfidenciais()) === $esperado, "role '{$role}' " . ($esperado ? 'enxerga' : 'NÃO enxerga') . ' vaga confidencial');
    }
    $check($comRole('gestor', static fn() => VagaVisibilidadeService::podeVerConfidenciais(), true) === false, 'Gestor supervisor continua sem acesso');
    $check($comRole('viewer', static fn() => VagaVisibilidadeService::podeGerenciar(), true) === false, 'Viewer supervisor não gerencia visibilidade');
    $check(VagaVisibilidadeService::normalizar('qualquer') === 'publica' && VagaVisibilidadeService::normalizar('confidencial') === 'confidencial', 'valor fora do enum vira pública');

    // ===== 2. vagas e superfícies públicas =====
    echo "2) Vaga pública / confidencial / originada de solicitação\n";
    $pub = $novaVaga('Publica', 'publica');
    $conf = $novaVaga('Confidencial', 'confidencial');
    $confRasc = $novaVaga('ConfRascunho', 'confidencial', 0);
    $sol = (int)$pdo->query('SELECT s.id FROM solicitacoes_vaga s WHERE NOT EXISTS (SELECT 1 FROM vagas v WHERE v.solicitacao_vaga_id = s.id) ORDER BY s.id DESC LIMIT 1')->fetchColumn();
    $confSol = $novaVaga('ConfSolicitacao', 'confidencial');
    if ($sol > 0) {
        $pdo->prepare('UPDATE vagas SET solicitacao_vaga_id = ? WHERE id = ?')->execute([$sol, $confSol]);
    }
    $ativas = $ids(Vaga::allActive());
    $check(in_array($pub, $ativas, true), 'vaga pública aparece em allActive (vitrine)');
    $check(!in_array($conf, $ativas, true) && !in_array($confSol, $ativas, true) && !in_array($confRasc, $ativas, true), 'confidenciais (direta, de solicitação, rascunho) NÃO aparecem em allActive');
    $check($comRole('admin', static fn() => in_array($conf, $ids(Vaga::all()), true) && in_array($confSol, $ids(Vaga::all()), true)), 'Admin vê as confidenciais em Vaga::all');
    $check($comRole('rh', static fn() => in_array($conf, $ids(Vaga::all()), true)), 'RH vê as confidenciais em Vaga::all');
    foreach (['gestor', 'viewer', ''] as $r) {
        $check($comRole($r, static fn() => !in_array($conf, $ids(Vaga::all()), true) && in_array($pub, $ids(Vaga::all()), true)), "'{$r}' não vê confidenciais em Vaga::all (e segue vendo as públicas)");
        $check($comRole($r, static fn() => Vaga::find($conf) === null && Vaga::find($pub) !== null), "'{$r}': Vaga::find nega a confidencial");
    }
    $check($comRole('gestor', static fn() => Vaga::find($conf) === null, true), 'Gestor supervisor: Vaga::find nega a confidencial');
    $check($comRole('rh', static fn() => Vaga::find($conf)['visibilidade'] === 'confidencial'), 'RH: Vaga::find devolve a confidencial');

    [$st, $json] = $http(0, '', 'PublicVagasApiController', 'index');
    $check(str_contains($json, "Publica {$mk}") && !str_contains($json, "Confidencial {$mk}") && !str_contains($json, "ConfSolicitacao {$mk}") && !str_contains($json, "ConfRascunho {$mk}"), 'API pública /api/public/vagas lista só a pública');
    [$st, $html] = $http(0, '', 'HomeController', 'vaga', [], [(string)$conf]);
    $check($st === 404 && !str_contains($html, $mk), '/vaga/{id} da confidencial = 404 sem dados');
    [$st, $html] = $http(1, 'rh', 'HomeController', 'vaga', [], [(string)$conf]);
    $check($st === 404 && !str_contains($html, $mk), '/vaga/{id} da confidencial = 404 até para RH logado');
    [$st, $html] = $http(0, '', 'HomeController', 'vaga', [], [(string)$pub]);
    $check($st === 200 && str_contains($html, "Publica {$mk}"), '/vaga/{id} da pública segue funcionando');
    [$st, $html] = $http(0, '', 'HomeController', 'candidatar', [], [(string)$conf], ['nome' => 'x']);
    $check($st === 404, 'POST /candidatar/{id} da confidencial = 404');

    // ===== 3. link exclusivo =====
    echo "3) Link exclusivo\n";
    $r = $comRole('rh', static fn() => VagaLinkConfidencialService::garantirLink($conf, 1));
    $check($r['ok'] && $r['criado'], 'link criado para a vaga confidencial');
    $r2 = $comRole('rh', static fn() => VagaLinkConfidencialService::garantirLink($conf, 1));
    $check($r2['ok'] && !$r2['criado'], 'garantirLink é idempotente (nunca 2 links vigentes)');
    $prefixo = VC_BASE . '/oportunidade/';
    $url = $comRole('rh', static fn() => VagaLinkConfidencialService::urlParaCopiar($conf));
    $check(is_string($url) && str_starts_with($url, $prefixo), 'URL montada só com app.base_url');
    $token = substr((string)$url, strlen($prefixo));
    $check(VagaLinkConfidencialService::formatoValido($token) && strlen((string)base64_decode(strtr($token, '-_', '+/') . '=', true)) === 32, 'token = 32 bytes aleatórios (256 bits) em base64url');
    $linha = $pdo->query("SELECT * FROM vaga_links_confidenciais WHERE vaga_id = {$conf} AND situacao <> 'revogado'")->fetch(PDO::FETCH_ASSOC);
    $check($linha && !str_contains(json_encode($linha), $token) && $linha['token_hash'] === hash('sha256', $token), 'banco guarda hash + token cifrado (token em claro nunca)');
    $check($comRole('gestor', static fn() => VagaLinkConfidencialService::urlParaCopiar($conf)) === null && $comRole('viewer', static fn() => VagaLinkConfidencialService::urlParaCopiar($conf)) === null, 'Gestor/Viewer não obtêm a URL do link');
    $check((VagaLinkConfidencialService::resolver($token)['id'] ?? 0) === $conf, 'link válido resolve a vaga');
    $check(VagaLinkConfidencialService::resolver('x') === null && VagaLinkConfidencialService::resolver(str_repeat('A', 43)) === null && VagaLinkConfidencialService::resolver(str_repeat('A', 42) . '!') === null, 'token malformado/desconhecido = null');
    $check($comRole('rh', static fn() => VagaLinkConfidencialService::alterarSituacao($conf, 'suspenso', 1))['ok'], 'suspender');
    $check(VagaLinkConfidencialService::resolver($token) === null, 'link suspenso não resolve');
    $check($comRole('rh', static fn() => VagaLinkConfidencialService::urlParaCopiar($conf)) === $url, 'link suspenso ainda pode ser copiado pelo RH (mesmo endereço)');
    $check($comRole('rh', static fn() => VagaLinkConfidencialService::alterarSituacao($conf, 'ativo', 1))['ok'] && VagaLinkConfidencialService::resolver($token) !== null, 'reativar: mesmo link volta a funcionar');
    $pdo->prepare('UPDATE vagas SET recebimento_confidencial = 0 WHERE id = ?')->execute([$conf]);
    $check(VagaLinkConfidencialService::resolver($token) === null, 'vaga encerrada: link não resolve');
    $pdo->prepare('UPDATE vagas SET recebimento_confidencial = 1 WHERE id = ?')->execute([$conf]);
    $check(VagaLinkConfidencialService::resolver($token) !== null, 'vaga reaberta: link ativo volta');
    $nova = $comRole('rh', static fn() => VagaLinkConfidencialService::regenerar($conf, 1));
    $url2 = $comRole('rh', static fn() => VagaLinkConfidencialService::urlParaCopiar($conf));
    $token2 = substr((string)$url2, strlen($prefixo));
    $check($nova['ok'] && $token2 !== $token && VagaLinkConfidencialService::resolver($token) === null && VagaLinkConfidencialService::resolver($token2) !== null, 'regenerar: anterior invalidado na hora, novo funciona');
    $check((int)$pdo->query("SELECT COUNT(*) FROM vaga_links_confidenciais WHERE vaga_id = {$conf} AND situacao <> 'revogado'")->fetchColumn() === 1, 'no máximo 1 link vigente por vaga');
    $pdo->prepare('UPDATE vagas SET recebimento_confidencial = 0 WHERE id = ?')->execute([$conf]);
    $pdo->prepare('UPDATE vagas SET recebimento_confidencial = 1 WHERE id = ?')->execute([$conf]);
    $check(VagaLinkConfidencialService::resolver($token) === null, 'reabrir a vaga NÃO reativa link revogado');
    $check(VagaLinkConfidencialService::alterarSituacao($conf, 'ativo', 1)['ok'] === false, 'não há "reativar" quando o link já está ativo');

    putenv('RH_TEST_VAGAS_CONF_CHAVE=curta');
    $check(VagaLinkConfidencialService::prontoParaLinks()['ok'] === false && VagaLinkConfidencialService::garantirLink($confSol, 1)['ok'] === false, 'sem chave (ou chave fraca) não cria link');
    $check($comRole('rh', static fn() => VagaLinkConfidencialService::urlParaCopiar($conf)) === null, 'sem chave não decifra/copia link existente');
    putenv('RH_TEST_VAGAS_CONF_CHAVE=' . VC_CHAVE);
    putenv('RH_TEST_BASE_URL=');
    $check(VagaLinkConfidencialService::prontoParaLinks()['ok'] === false && $comRole('rh', static fn() => VagaLinkConfidencialService::urlParaCopiar($conf)) === null, 'sem app.base_url não monta URL (nunca usa Host)');
    putenv('RH_TEST_BASE_URL=' . VC_BASE);

    // ===== 4. páginas públicas do link =====
    echo "4) Páginas públicas por /oportunidade/{token}\n";
    [$st, $html] = $http(0, '', 'OportunidadeController', 'ver', [], [$token2]);
    $check($st === 200 && str_contains($html, "Confidencial {$mk}") && str_contains($html, "Descricao Confidencial {$mk}") && str_contains($html, "Requisitos Confidencial {$mk}") && str_contains($html, "Local {$mk}"), 'link válido mostra título, descrição, requisitos e local');
    $check(str_contains($html, 'noindex') && str_contains($html, 'name="referrer" content="no-referrer"'), 'noindex/nofollow e referrer no-referrer');
    $check(!str_contains($html, 'googleapis') && !str_contains($html, 'data-share-trigger') && !str_contains($html, 'share-utils') && !str_contains($html, 'Voltar às vagas'), 'sem fonte externa, compartilhamento nem link para a vitrine');
    $check(str_contains($html, '/oportunidade/' . $token2 . '/candidatar') && str_contains($html, 'name="csrf"') && str_contains($html, 'name="curriculo"') && str_contains($html, 'data-cpf-input'), 'reutiliza o formulário público (CSRF, CPF, currículo) apontando para o link');
    foreach ([$token, 'invalido', str_repeat('B', 43)] as $t) {
        [$st, $h] = $http(0, '', 'OportunidadeController', 'ver', [], [$t]);
        $check($st === 404 && str_contains($h, 'Link indisponível') && !str_contains($h, $mk), 'link inválido/revogado: 404 genérico sem dados da vaga');
    }
    $comRole('rh', static fn() => VagaLinkConfidencialService::alterarSituacao($conf, 'suspenso', 1));
    [$st, $h] = $http(0, '', 'OportunidadeController', 'ver', [], [$token2]);
    $check($st === 404 && str_contains($h, 'Link indisponível') && !str_contains($h, $mk), 'link suspenso: mesma página genérica');
    [$st, $h] = $http(0, '', 'OportunidadeController', 'candidatar', [], [$token2], ['nome' => 'x']);
    $check($st === 404 && !str_contains($h, $mk), 'POST com link suspenso é recusado (revalida no envio)');
    $comRole('rh', static fn() => VagaLinkConfidencialService::alterarSituacao($conf, 'ativo', 1));
    [$st, $h] = $http(0, '', 'OportunidadeController', 'candidatar', [], [$token2], ['nome' => 'Fulano']);
    $check($st === 422 && str_contains($h, 'Campos obrigatórios'), 'POST com link ativo segue para as validações do formulário (campos obrigatórios)');
    [$st, $h] = $http(0, '', 'OportunidadeController', 'candidatar', [], [$token2], ['nome' => 'Fulano', 'email' => 'a@b.co', 'telefone' => '123', 'cpf' => '12345678900', 'cargo_pretendido' => 'x', 'experiencia' => 'y']);
    $check($st === 422 && str_contains($h, 'Telefone inválido'), 'validação de telefone mantida no fluxo do link');
    [$st, $h] = $http(0, '', 'OportunidadeController', 'candidatar', [], [$token2], ['nome' => 'Fulano', 'email' => 'a@b.co', 'telefone' => '(11) 91234-5678', 'cpf' => '11111111111', 'cargo_pretendido' => 'x', 'experiencia' => 'y']);
    $check($st === 422 && str_contains($h, 'CPF inválido'), 'validação de CPF mantida no fluxo do link');

    // ===== 5. candidaturas, duplicidade e check-cpf =====
    echo "5) Candidaturas, duplicidade e check-cpf\n";
    $cpf = '52998224725';
    $cConf = $cand($conf, $cpf, 'CandConf');
    $cPub = $cand($pub, $cpf, 'CandPub');
    $check($cConf > 0 && $cPub > 0, 'mesmo CPF pode se candidatar a vagas diferentes (pública e confidencial)');
    $check(Candidatura::existeParaVaga($cpf, $conf) && Candidatura::existeParaVaga($cpf, $pub), 'existeParaVaga por CPF + vaga');
    $dup = false;
    try {
        $cand($conf, $cpf, 'Dup');
    } catch (PDOException $e) {
        $dup = (string)$e->getCode() === '23000';
    }
    $check($dup, 'segunda candidatura do mesmo CPF na mesma vaga confidencial é barrada (UNIQUE)');
    $postJson = static function (string $controller, string $metodo, array $args, array $corpo): array {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        ApiController::$corpoParaTeste = json_encode($corpo);
        ob_start();
        (new $controller())->$metodo(...$args);
        $o = (string)ob_get_clean();
        ApiController::$corpoParaTeste = null;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        return json_decode($o, true) ?: [];
    };
    $r = @$postJson('ApiController', 'checkCpf', [], ['cpf' => $cpf, 'vaga_id' => $conf]);
    $check(($r['exists'] ?? null) === false, '/api/check-cpf com vaga_id confidencial: resposta neutra (não revela candidatura)');
    $r = @$postJson('ApiController', 'checkCpf', [], ['cpf' => $cpf, 'vaga_id' => $pub]);
    $check(($r['exists'] ?? null) === true, '/api/check-cpf da vaga pública segue funcionando');
    $r = @$postJson('OportunidadeController', 'checkCpf', [$token2], ['cpf' => $cpf]);
    $check(($r['exists'] ?? null) === true, 'check-cpf pelo link identifica duplicidade na própria vaga');
    $r = @$postJson('OportunidadeController', 'checkCpf', [$token2], ['cpf' => '39053344705']);
    $check(($r['exists'] ?? null) === false, 'check-cpf pelo link: CPF sem candidatura = false');
    $r = @$postJson('OportunidadeController', 'checkCpf', [$token], ['cpf' => $cpf]);
    $check(isset($r['error']) && !isset($r['exists']), 'check-cpf com link revogado é recusado');

    // ===== 6. confidencialidade interna =====
    echo "6) Confidencialidade interna (candidaturas, Kanban, indicadores, documentos)\n";
    $check($comRole('admin', static fn() => Candidatura::find($cConf) !== null && count(array_filter(Candidatura::all(['vaga_id' => $conf]), static fn($c) => (int)$c['id'] === $cConf)) === 1), 'Admin vê a candidatura confidencial (find/all)');
    $check($comRole('rh', static fn() => (Candidatura::find($cConf)['vaga_visibilidade'] ?? '') === 'confidencial'), 'RH vê a candidatura e a marca de confidencial');
    foreach (['gestor', 'viewer', ''] as $r) {
        $check($comRole($r, static fn() => Candidatura::find($cConf) === null && Candidatura::find($cPub) !== null), "'{$r}': Candidatura::find nega a confidencial, mantém a pública");
        $check($comRole($r, static fn() => !in_array($cConf, $ids(Candidatura::all()), true) && in_array($cPub, $ids(Candidatura::all()), true)), "'{$r}': Candidatura::all sem a confidencial");
        $check($comRole($r, static fn() => !in_array($cConf, $ids(Candidatura::paginateIndicacoes([], 1, 100)['items'] ?? []), true)), "'{$r}': indicações sem a confidencial");
        $check($comRole($r, static fn() => VagaVisibilidadeService::usuarioPodeVerCandidatura($cConf) === false && VagaVisibilidadeService::usuarioPodeVerCandidatura($cPub) === true), "'{$r}': guarda de candidatura (documentos/movimentação)");
    }
    $check($comRole('gestor', static fn() => Candidatura::find($cConf) === null, true), 'Gestor supervisor também não vê a candidatura');
    [$st, $h] = $http(1, 'rh', 'AdminCandidaturasController', 'show', [], [(string)$cConf]);
    $check($st === 200 && str_contains($h, "Confidencial {$mk}"), 'RH abre a candidatura confidencial');
    [$st, $h] = $http(1, 'gestor', 'AdminCandidaturasController', 'show', [], [(string)$cConf], [], true);
    $check($st !== 200 && !str_contains($h, $mk) && !str_contains($h, $cpf), 'Gestor supervisor NÃO abre a candidatura confidencial (sem vazar título/CPF)');
    [$st, $h] = $http(1, 'viewer', 'AdminCandidaturasController', 'show', [], [(string)$cConf]);
    $check($st !== 200 && !str_contains($h, $mk), 'Viewer NÃO abre a candidatura confidencial');
    [$st, $h] = $http(1, 'rh', 'AdminCandidaturasController', 'index', ['vaga_id' => $conf]);
    $check($st === 200 && str_contains($h, "CandConf {$mk}"), 'RH lista candidaturas filtradas pela vaga confidencial');
    [$st, $h] = $http(1, 'gestor', 'AdminCandidaturasController', 'index', ['vaga_id' => $conf], [], [], true);
    $check(!str_contains($h, "CandConf {$mk}") && !str_contains($h, "Confidencial {$mk}"), 'Gestor: listagem de candidaturas não revela vaga/candidato confidencial');
    [$st, $h] = $http(1, 'rh', 'AdminPipelineController', 'index', ['vaga_id' => $conf]);
    $check($st === 200 && str_contains($h, "CandConf {$mk}") && str_contains($h, 'Vaga confidencial'), 'Kanban filtrado pela vaga confidencial mostra o candidato com cadeado (RH)');
    [$st, $h] = $http(1, 'gestor', 'AdminPipelineController', 'index', ['vaga_id' => $conf], [], [], true);
    $check(!str_contains($h, "CandConf {$mk}") && !str_contains($h, "Confidencial {$mk}"), 'Kanban: Gestor não vê candidato nem vaga confidencial');
    $repo = new RecrutamentoIndicadoresRepository();
    $ini = new DateTimeImmutable('-1 day');
    $fim = new DateTimeImmutable('+1 day');
    $coorte = static fn() => $ids($repo->buscarCandidaturasCohort($ini, $fim, null, null));
    $check($comRole('rh', static fn() => in_array($cConf, $coorte(), true)), 'indicadores do RH contam a candidatura confidencial');
    $check($comRole('gestor', static fn() => !in_array($cConf, $coorte(), true) && in_array($cPub, $coorte(), true)), 'indicadores do Gestor não contam a confidencial (contadores sem vazamento)');
    $check($comRole('viewer', static fn() => !in_array($conf, $ids($repo->opcoesVagas()), true)) && $comRole('rh', static fn() => in_array($conf, $ids($repo->opcoesVagas()), true)), 'filtro de vagas dos indicadores esconde a confidencial de não Admin/RH');
    $proc = new BancoTalentosProcessoService();
    $check($comRole('rh', static fn() => in_array($conf, $ids($proc->opcoesVagas()), true)), 'Banco de Talentos/Kanban: RH pode escolher a vaga confidencial');
    $check($comRole('gestor', static fn() => !in_array($conf, $ids($proc->opcoesVagas()), true)), 'Banco de Talentos: seletor de vagas esconde a confidencial de não Admin/RH');

    // ===== 7. webhooks =====
    echo "7) Webhooks / integrações\n";
    $disp = new RecruitmentEventDispatcher();
    $registro = Candidatura::find($cConf, true);
    $idEv = $disp->dispatchCandidaturaCriada(['candidate' => $registro, 'occurred_at' => date(DATE_ATOM)], null, true);
    $ev = (new WebhookEventRepository())->find((int)$idEv);
    $eventos[] = (int)$idEv;
    $check($ev && $ev['status'] === 'disabled' && str_contains((string)$ev['last_error'], 'confidencial'), 'evento de candidatura confidencial é registrado internamente e NÃO entregue');
    $pdo->prepare("UPDATE webhook_events SET status='pending', webhook_url='http://127.0.0.1:9/nao-deve-ser-chamado', last_error=NULL, processed_at=NULL WHERE id = ?")->execute([$idEv]);
    $rr = (new RecruitmentWebhookDeliveryService(new WebhookEventRepository()))->processEvent((int)$idEv);
    $ev = (new WebhookEventRepository())->find((int)$idEv);
    $check(($rr['status'] ?? '') === 'disabled' && $ev['status'] === 'disabled' && (int)$ev['retry_count'] === 0, 'reenvio/fila de evento confidencial continua bloqueado (sem tentativa HTTP)');
    $idEvP = $disp->dispatchCandidaturaCriada(['candidate' => Candidatura::find($cPub, true), 'occurred_at' => date(DATE_ATOM)], null, false);
    $eventos[] = (int)$idEvP;
    $evP = (new WebhookEventRepository())->find((int)$idEvP);
    $check($evP && !str_contains((string)$evP['last_error'], 'confidencial'), 'evento de vaga pública segue o fluxo normal (não é bloqueado pela confidencialidade)');

    // ===== 8. telas do RH e auditoria =====
    echo "8) Cadastro/edição, link no Portal e auditoria\n";
    $setor = (int)$pdo->query('SELECT id FROM setores WHERE ativo = 1 ORDER BY id LIMIT 1')->fetchColumn();
    $base = ['titulo' => "Nova {$mk}", 'descricao' => 'd', 'requisitos' => 'r', 'area' => 'ZZ', 'local' => 'L', 'empresa_id' => '', 'ativo' => '1', 'setor_id' => (string)$setor];
    $audit = static fn(int $v): array => array_column($pdo->query("SELECT evento FROM vaga_visibilidade_auditoria WHERE vaga_id = {$v}")->fetchAll(PDO::FETCH_ASSOC), 'evento');
    $antes = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM vagas')->fetchColumn();
    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'store', [], [], $base + ['visibilidade' => 'confidencial']);
    $novoId = (int)$pdo->query("SELECT id FROM vagas WHERE id > {$antes} AND titulo = " . $pdo->quote("Nova {$mk}") . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
    if ($novoId > 0) { $vagas[] = $novoId; }
    $check($novoId > 0 && (Vaga::find($novoId, null, true)['visibilidade'] ?? '') === 'confidencial', 'RH cria vaga confidencial pelo formulário');
    $check($novoId > 0 && VagaLinkConfidencialService::linkDaVaga($novoId) !== null, 'link exclusivo é criado automaticamente');
    $check(in_array('vaga_confidencial_criada', $audit($novoId), true) && in_array('link_criado', $audit($novoId), true), 'auditoria: criação da vaga confidencial e do link');
    $antes2 = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM vagas')->fetchColumn();
    [$st, $h] = $http(1, 'gestor', 'AdminVagasController', 'store', [], [], ['titulo' => "Gestor {$mk}"] + $base + ['visibilidade' => 'confidencial'], true);
    $gid = (int)$pdo->query("SELECT id FROM vagas WHERE id > {$antes2} AND titulo = " . $pdo->quote("Gestor {$mk}") . ' LIMIT 1')->fetchColumn();
    if ($gid > 0) { $vagas[] = $gid; }
    $check($gid === 0 || (Vaga::find($gid, null, true)['visibilidade'] ?? '') === 'publica', 'Gestor supervisor não consegue definir visibilidade (ignorada)');

    $upd = ['titulo' => "Publica {$mk}", 'descricao' => 'd', 'requisitos' => 'r', 'area' => 'ZZ', 'local' => 'L', 'empresa_id' => '', 'ativo' => '1', 'setor_id' => (string)$setor];
    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'update', [], [(string)$pub], $upd + ['visibilidade' => 'confidencial']);
    $check((Vaga::find($pub, null, true)['visibilidade'] ?? '') === 'publica' && str_contains($h, 'Marque a confirma'), 'tornar confidencial uma vaga publicada exige confirmação (nada muda sem ela)');
    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'update', [], [(string)$pub], $upd + ['visibilidade' => 'confidencial', 'confirmar_visibilidade' => '1']);
    $check((Vaga::find($pub, null, true)['visibilidade'] ?? '') === 'confidencial' && VagaLinkConfidencialService::linkDaVaga($pub) !== null, 'com confirmação a vaga vira confidencial, sai da vitrine e ganha link');
    $check(!in_array($pub, $ids(Vaga::allActive()), true), 'vaga recém-confidencial sai da vitrine/API');
    $check(in_array('visibilidade_alterada', $audit($pub), true), 'auditoria: alteração de visibilidade');
    $tokPub = substr((string)$comRole('rh', static fn() => VagaLinkConfidencialService::urlParaCopiar($pub)), strlen($prefixo));
    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'update', [], [(string)$pub], $upd + ['visibilidade' => 'publica', 'confirmar_visibilidade' => '1']);
    $check((Vaga::find($pub, null, true)['visibilidade'] ?? '') === 'publica' && VagaLinkConfidencialService::resolver($tokPub) === null && in_array($pub, $ids(Vaga::allActive()), true), 'voltar a pública revoga o link e devolve a vaga à vitrine');
    $check(in_array('link_revogado', $audit($pub), true), 'auditoria: revogação do link');

    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'index');
    $check($st === 200 && str_contains($h, "Confidencial {$mk}") && str_contains($h, 'data-vaga-link="' . $conf . '"') && str_contains($h, 'Copiar link') && !str_contains($h, $token2), 'listagem do RH: cadeado, ações do link e SEM token no HTML');
    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'index', ['visibilidade' => 'confidencial']);
    $check(str_contains($h, "Confidencial {$mk}") && !str_contains($h, "Publica {$mk}"), 'filtro "Confidenciais" mostra só confidenciais');
    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'index', ['visibilidade' => 'publica']);
    $check(!str_contains($h, "Confidencial {$mk}") && str_contains($h, "Publica {$mk}"), 'filtro "Públicas" esconde confidenciais');
    [$st, $h] = $http(1, 'gestor', 'AdminVagasController', 'index', [], [], [], true);
    $check(!str_contains($h, "Confidencial {$mk}") && !str_contains($h, 'data-vaga-link'), 'Gestor: listagem de vagas sem confidenciais nem ações de link');
    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'edit', [], [(string)$conf]);
    $check($st === 200 && str_contains($h, 'data-vaga-visibilidade'), 'RH edita a vaga confidencial (campo de visibilidade)');
    [$st, $h] = $http(1, 'gestor', 'AdminVagasController', 'edit', [], [(string)$conf], [], true);
    $check($st !== 200 && !str_contains($h, "Confidencial {$mk}"), 'Gestor supervisor não abre a edição da confidencial');

    [$st, $j] = $http(1, 'rh', 'AdminVagasController', 'linkCopiar', [], [(string)$conf], ['x' => '1']);
    $d = json_decode(trim((string)preg_replace('/@@STATUS=\d+@@\s*$/', '', $j)), true);
    $check(($d['ok'] ?? false) === true && ($d['url'] ?? '') === $url2, 'copiar link (POST+CSRF) devolve o endereço vigente');
    [$st, $j] = $http(1, 'gestor', 'AdminVagasController', 'linkCopiar', [], [(string)$conf], ['x' => '1'], true);
    $check(!str_contains($j, '/oportunidade/'), 'Gestor supervisor não obtém o link');
    [$st, $j] = $http(1, 'rh', 'AdminVagasController', 'linkSuspender', [], [(string)$conf], ['x' => '1']);
    $check((VagaLinkConfidencialService::linkDaVaga($conf)['situacao'] ?? '') === 'suspenso', 'ação Suspender pelo Portal');
    [$st, $j] = $http(1, 'rh', 'AdminVagasController', 'linkReativar', [], [(string)$conf], ['x' => '1']);
    $check((VagaLinkConfidencialService::linkDaVaga($conf)['situacao'] ?? '') === 'ativo', 'ação Reativar pelo Portal');
    [$st, $j] = $http(1, 'rh', 'AdminVagasController', 'linkRegenerar', [], [(string)$conf], ['x' => '1']);
    $check(VagaLinkConfidencialService::resolver($token2) === null, 'ação Gerar novo link invalida o anterior');
    $urlAntes = $comRole('rh', static fn() => VagaLinkConfidencialService::urlParaCopiar($conf));
    [$st, $j] = $http(1, 'viewer', 'AdminVagasController', 'linkRegenerar', [], [(string)$conf], ['x' => '1']);
    $check($comRole('rh', static fn() => VagaLinkConfidencialService::urlParaCopiar($conf)) === $urlAntes && count($audit($conf)) >= 3, 'Viewer não altera o link (mantém estado) e a auditoria registra as ações');
    $detalhes = implode('|', array_column($pdo->query("SELECT detalhe FROM vaga_visibilidade_auditoria WHERE vaga_id IN ({$conf}, {$pub})")->fetchAll(PDO::FETCH_ASSOC), 'detalhe'));
    $check(!str_contains($detalhes, $token) && !str_contains($detalhes, $token2) && !str_contains($detalhes, '/oportunidade/'), 'auditoria nunca contém token nem URL');
    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'linkFormulario', [], [(string)$conf]);
    $check($st === 302 || $st === 200, 'RH abre o formulário do link (redireciona para o endereço vigente)');

    // ===== 8b. transições de visibilidade, origem em solicitação, eventos pendentes, logs =====
    echo "8b) Transições, solicitação de origem, webhooks pendentes e logs\n";
    $AVISO = 'A solicitação de origem permanece visível aos usuários autorizados no fluxo de aprovação. Para processos totalmente sigilosos, crie uma vaga diretamente pelo RH.';
    $sol2 = (int)$pdo->query('SELECT s.id FROM solicitacoes_vaga s WHERE NOT EXISTS (SELECT 1 FROM vagas v WHERE v.solicitacao_vaga_id = s.id) AND s.id <> ' . $sol . ' ORDER BY s.id DESC LIMIT 1')->fetchColumn();
    $trans = $novaVaga('Transicao', 'publica');
    if ($sol2 > 0) {
        $pdo->prepare('UPDATE vagas SET solicitacao_vaga_id = ? WHERE id = ?')->execute([$sol2, $trans]);
    }
    $updT = ['titulo' => "Transicao {$mk}", 'descricao' => 'd', 'requisitos' => 'r', 'area' => 'ZZ', 'local' => 'L', 'empresa_id' => '', 'ativo' => '1', 'setor_id' => (string)$setor];
    $cpfT = '39053344705';
    $cT = $cand($trans, $cpfT, 'CandTransicao');
    $evPend = (new WebhookEventRepository())->create([
        'event_id' => WebhookEventRepository::generateEventId(), 'empresa_id' => null, 'movement_id' => null, 'event_type' => RecruitmentEventDispatcher::EVENT_CANDIDATURA_CRIADA,
        'payload_json' => json_encode(['candidato' => ['id' => $cT], 'vaga' => ['titulo' => "Transicao {$mk}"]]), 'webhook_url' => 'http://127.0.0.1:9/nao-deve-ser-chamado', 'status' => 'pending',
    ]);
    $eventos[] = (int)$evPend;
    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'update', [], [(string)$trans], $updT + ['visibilidade' => 'confidencial', 'confirmar_visibilidade' => '1']);
    if ($sol2 > 0) {
        $check((Vaga::find($trans, null, true)['visibilidade'] ?? '') === 'publica' && str_contains($h, 'permanece vis'), 'vaga com solicitação de origem: exibe o aviso e NÃO salva sem a confirmação explícita');
        [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'update', [], [(string)$trans], $updT + ['visibilidade' => 'confidencial', 'confirmar_visibilidade' => '1', 'confirmar_origem_solicitacao' => '1']);
    }
    $check((Vaga::find($trans, null, true)['visibilidade'] ?? '') === 'confidencial', 'com a confirmação da origem a vaga vira confidencial');
    $check(!in_array($trans, $ids(Vaga::allActive()), true), 'pública → confidencial invalida a divulgação pública');
    $rr = (new RecruitmentWebhookDeliveryService(new WebhookEventRepository()))->processEvent((int)$evPend);
    $check(($rr['status'] ?? '') === 'disabled' && (int)((new WebhookEventRepository())->find((int)$evPend)['retry_count']) === 0, 'evento pendente (criado enquanto pública) NÃO é entregue após virar confidencial');
    [$st, $h] = $http(0, '', 'HomeController', 'candidatar', [], [(string)$trans], ['nome' => 'x']);
    $check($st === 404, 'formulário público aberto antes da mudança é recusado no envio (POST /candidatar/{id})');
    $tkA = substr((string)$comRole('rh', static fn() => VagaLinkConfidencialService::urlParaCopiar($trans)), strlen($prefixo));
    $check(VagaLinkConfidencialService::formatoValido($tkA) && VagaLinkConfidencialService::resolver($tkA) !== null, 'link confidencial criado na conversão');
    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'update', [], [(string)$trans], $updT + ['visibilidade' => 'publica']);
    $check((Vaga::find($trans, null, true)['visibilidade'] ?? '') === 'confidencial' && str_contains($h, 'divulgada publicamente'), 'confidencial → pública SEM confirmação é recusada (mesmo ativa/inativa) e informa a divulgação pública');
    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'update', [], [(string)$trans], $updT + ['visibilidade' => 'publica', 'confirmar_visibilidade' => '1']);
    $check((Vaga::find($trans, null, true)['visibilidade'] ?? '') === 'publica' && VagaLinkConfidencialService::resolver($tkA) === null, 'conversão para pública invalida o link confidencial');
    $check(Candidatura::existeParaVaga($cpfT, $trans) && $comRole('rh', static fn() => Candidatura::find($cT) !== null), 'candidaturas existentes preservadas nas conversões');
    $check(in_array($trans, $ids(Vaga::allActive()), true) && $comRole('gestor', static fn() => Candidatura::find($cT) !== null), 'vaga pública volta à vitrine; candidatura segue visível por ser de vaga pública');
    [$st, $h] = $http(1, 'rh', 'AdminVagasController', 'update', [], [(string)$trans], $updT + ['visibilidade' => 'confidencial', 'confirmar_visibilidade' => '1', 'confirmar_origem_solicitacao' => '1']);
    $tkB = substr((string)$comRole('rh', static fn() => VagaLinkConfidencialService::urlParaCopiar($trans)), strlen($prefixo));
    $check($tkB !== '' && $tkB !== $tkA && VagaLinkConfidencialService::resolver($tkA) === null && VagaLinkConfidencialService::resolver($tkB) !== null, 'voltar a confidencial NÃO recupera o token antigo (novo token)');
    $check($comRole('gestor', static fn() => Candidatura::find($cT) === null) && $comRole('viewer', static fn() => Candidatura::find($cT) === null), 'após voltar a confidencial a candidatura anterior deixa de ser visível a Gestor/Viewer');
    $check(!str_contains(Logger::sanitizeUrl('/oportunidade/' . $tkB), $tkB) && !str_contains(Logger::sanitizeUrl('https://x.test/oportunidade/' . $tkB . '/candidatar'), $tkB), 'Logger::sanitizeUrl mascara o token da URL');
    $check(!str_contains(Logger::scrub('Erro em /oportunidade/' . $tkB . ' ao processar'), $tkB), 'Logger::scrub mascara o token em mensagens de erro');

    // ===== 8c. proteção estrutural: confidencial nunca depende de ativo = 1 =====
    echo "8c) Proteção estrutural (recebimento_confidencial + CHECK)\n";
    $estado = static function (int $id) use ($pdo): array {
        $st = $pdo->prepare('SELECT ativo, recebimento_confidencial AS rec, visibilidade FROM vagas WHERE id = ?');
        $st->execute([$id]);
        return array_map(static fn($v) => is_numeric($v) ? (int)$v : $v, $st->fetch(PDO::FETCH_ASSOC));
    };
    $recusa = static function (callable $f) {
        try {
            $f();
            return false;
        } catch (PDOException $e) {
            return str_contains($e->getMessage(), 'chk_vagas_confidencial_inativa') || str_contains($e->getMessage(), 'CONSTRAINT');
        }
    };
    $sA = $novaVaga('Estrutural aberta', 'confidencial', 1);
    $sF = $novaVaga('Estrutural fechada', 'confidencial', 0);
    $sP = $novaVaga('Estrutural publica', 'publica', 1);
    $check($estado($sA) === ['ativo' => 0, 'rec' => 1, 'visibilidade' => 'confidencial'], 'confidencial aberta = ativo 0 + recebimento 1');
    $check($estado($sF) === ['ativo' => 0, 'rec' => 0, 'visibilidade' => 'confidencial'], 'confidencial suspensa/encerrada = ativo 0 + recebimento 0');
    $check($estado($sP) === ['ativo' => 1, 'rec' => 0, 'visibilidade' => 'publica'], 'pública aberta = ativo 1 + recebimento 0 (regra anterior intacta)');
    $check($recusa(static fn() => $pdo->prepare('UPDATE vagas SET ativo = 1 WHERE id = ?')->execute([$sA])), 'CHECK: UPDATE ativo = 1 numa confidencial é recusado (simula código legado)');
    $check($recusa(static fn() => $pdo->prepare("UPDATE vagas SET visibilidade = 'confidencial' WHERE id = ?")->execute([$sP])), 'CHECK: virar confidencial mantendo ativo = 1 é recusado');
    $check($recusa(static fn() => $pdo->prepare('UPDATE vagas SET recebimento_confidencial = 1 WHERE id = ?')->execute([$sP])), 'CHECK: vaga pública não pode ter recebimento_confidencial = 1');
    $check($recusa(static fn() => $pdo->prepare("INSERT INTO vagas (titulo, descricao, requisitos, ativo, visibilidade) VALUES ('ZZ', 'd', 'r', 1, 'confidencial')")->execute()), 'CHECK: INSERT de confidencial com ativo = 1 é recusado');
    $check($estado($sA)['ativo'] === 0, 'a vaga confidencial segue com ativo = 0 após as tentativas legadas');
    $publicasVitrine = array_map(static fn($v) => (int)$v['id'], Vaga::allActive());
    $check(in_array($sP, $publicasVitrine, true) && !in_array($sA, $publicasVitrine, true) && !in_array($sF, $publicasVitrine, true), 'vitrine pública só lista a pública');
    $achada = $comRole('rh', static fn() => Vaga::find($sA));
    $check($achada !== null && (int)$achada['aberta'] === 1 && VagaVisibilidadeService::estaAberta($achada), 'Vaga::find expõe aberta = 1 para a confidencial aberta (RH)');
    $check($comRole('rh', static fn() => (int)Vaga::find($sF)['aberta']) === 0, 'confidencial suspensa/encerrada: aberta = 0');
    $dados = static fn(int $id, array $extra = []) => ['titulo' => "Estrutural {$mk}", 'descricao' => 'd', 'requisitos' => 'r', 'area' => 'ZZ', 'local' => 'L', 'empresa_id' => null] + $extra;
    Vaga::update($sA, $dados($sA, ['ativo' => 1]));
    $check($estado($sA) === ['ativo' => 0, 'rec' => 1, 'visibilidade' => 'confidencial'], 'Vaga::update sem visibilidade (chamador antigo) mantém confidencial aberta com ativo = 0');
    Vaga::update($sA, $dados($sA, ['ativo' => 0, 'visibilidade' => 'confidencial']));
    $check($estado($sA) === ['ativo' => 0, 'rec' => 0, 'visibilidade' => 'confidencial'] && VagaLinkConfidencialService::resolver('x') === null, 'suspender/encerrar: recebimento 0, ativo 0');
    Vaga::update($sA, $dados($sA, ['ativo' => 1, 'visibilidade' => 'publica']));
    $check($estado($sA) === ['ativo' => 1, 'rec' => 0, 'visibilidade' => 'publica'] && in_array($sA, array_map(static fn($v) => (int)$v['id'], Vaga::allActive()), true), 'confidencial -> pública aberta: ativo 1, recebimento 0, entra na vitrine');
    Vaga::update($sA, $dados($sA, ['ativo' => 1, 'visibilidade' => 'confidencial']));
    $check($estado($sA) === ['ativo' => 0, 'rec' => 1, 'visibilidade' => 'confidencial'] && !in_array($sA, array_map(static fn($v) => (int)$v['id'], Vaga::allActive()), true), 'pública -> confidencial aberta numa gravação só: ativo 0, recebimento 1, sai da vitrine');
    $check((int)$pdo->query('SELECT COUNT(*) FROM vagas WHERE visibilidade = \'confidencial\' AND ativo = 1')->fetchColumn() === 0, 'nenhuma confidencial com ativo = 1 no banco inteiro');

    // ===== 9. solicitação vinculada =====
    echo "9) Solicitação vinculada\n";
    if ($sol > 0) {
        $q = static fn() => (int)Database::conn()->query('SELECT COUNT(*) FROM vagas v WHERE v.solicitacao_vaga_id = ' . $sol . ' AND ' . VagaVisibilidadeService::sqlVisivelAoUsuario('v'))->fetchColumn();
        $check($comRole('rh', $q) === 1 && $comRole('gestor', $q) === 0 && $comRole('viewer', $q) === 0, 'vaga confidencial vinculada à solicitação só é revelada a Admin/RH');
    } else {
        echo "  [skip] nenhuma solicitação livre no banco local\n";
    }
} finally {
    foreach ($eventos as $e) {
        $pdo->prepare('DELETE FROM webhook_events WHERE id = ?')->execute([$e]);
    }
    foreach ($vagas as $v) {
        $pdo->prepare('DELETE FROM candidaturas WHERE vaga_id = ?')->execute([$v]);
        $pdo->prepare('DELETE FROM vaga_visibilidade_auditoria WHERE vaga_id = ?')->execute([$v]);
        try {
            $pdo->prepare('DELETE FROM vaga_setor_auditoria WHERE vaga_id = ?')->execute([$v]);
        } catch (Throwable $e) {
        }
        $pdo->prepare('DELETE FROM vagas WHERE id = ?')->execute([$v]);
    }
}
if ($falhas !== []) {
    fwrite(STDERR, "\nFALHARAM " . count($falhas) . " verificações\n");
    exit(1);
}
echo "OK integration_vagas_confidenciais\n";

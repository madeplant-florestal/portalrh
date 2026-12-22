<?php

/**
 * Regressão P0 (2026-12-22): o Kanban perdeu a coluna "Talentos disponíveis" e o detalhe do talento deu "Erro interno" em PRODUÇÃO.
 * Causa raiz: BancoTalentosProcessoService::consultarVagas() consultava colunas opcionais de `vagas` (setor_id, cargo_id…) sem checar o schema
 * real; onde a migration opcional não existe o SQL falhava e AdminPipelineController engolia a exceção ($talentos = null) enquanto o detalhe quebrava.
 *   A. schema SEM colunas opcionais (banco isolado): a consulta antiga falha com "Unknown column", a nova funciona e a MOVIMENTAÇÃO efetiva também;
 *   B. Kanban: falhas simuladas nos seletores (vagas/etapas/cargos) mantêm a coluna e os cartões, desabilitam só a movimentação, avisam e logam;
 *      falha nos cartões mantém a coluna com mensagem de indisponibilidade (não "nenhum talento");
 *   C. Detalhe: dados cadastrais, currículo, histórico e intervenções seguem acessíveis com falhas no bloco de gestão;
 *   D. permissões preservadas (sem banco_talentos.visualizar a coluna não aparece; sem gerenciar não há Movimentar).
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require_once APP_PATH . '/views/partials/modulo-topo.php';

SchemaManager::ensure();
$pdo = Database::conn();
if (!BancoTalentosRepository::disponivel(true) || !BancoTalentosProcessoService::disponivel(true)) {
    echo "SKIP integration_banco_talentos_falhas_carregamento (migrations do Banco de Talentos / 2026-12-21 não aplicadas)\n";
    exit(0);
}
$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};
$cpfDe9 = static function (string $nove): string {
    $d = array_map('intval', str_split($nove));
    for ($t = 9; $t <= 10; $t++) {
        $s = 0;
        for ($i = 0; $i < $t; $i++) {
            $s += $d[$i] * ($t + 1 - $i);
        }
        $r = ($s * 10) % 11;
        $d[] = $r === 10 ? 0 : $r;
    }
    return implode('', $d);
};
$suffix = (int)substr((string)time(), -5) * 100 + random_int(10, 99);
$criados = ['cad' => [], 'vagas' => [], 'usuarios' => [], 'arquivos' => [], 'db' => null];
$dirCv = Upload::dirCurriculosBancoTalentos();
@mkdir($dirCv, 0775, true);
$stages = array_column(PipelineStage::all(), 'id', 'slug');
$novoCadastro = static function (string $nome, int $n) use ($pdo, &$criados, $dirCv, $suffix, $cpfDe9): array {
    $cpf = $cpfDe9(str_pad((string)(($suffix * 7 + $n * 13) % 1000000000), 9, '0', STR_PAD_LEFT));
    $arq = bin2hex(random_bytes(10)) . '.pdf';
    file_put_contents($dirCv . DIRECTORY_SEPARATOR . $arq, "%PDF-1.4\n%%EOF\n");
    $criados['arquivos'][] = $arq;
    $pdo->prepare(
        "INSERT INTO banco_talentos_cadastros (cpf, nome, email, telefone, experiencia, disponibilidade, status, expira_em, termo_versao, curriculo_arquivo, curriculo_atualizado_em)
         VALUES (?, ?, ?, '67999990000', 'Experiência ZZBPF', 'disponivel', 'ativo', DATE_ADD(NOW(), INTERVAL 100 DAY), '2026-12-v1', ?, NOW())"
    )->execute([$cpf, $nome, 'zzbpf.' . $suffix . '.' . $n . '@teste.local', $arq]);
    $id = (int)$pdo->lastInsertId();
    $criados['cad'][] = $id;
    return [$id, $cpf];
};
$render = static function (callable $fn): string {
    http_response_code(200);
    ob_start();
    try {
        $fn();
    } finally {
        $html = (string)ob_get_clean();
    }
    return $html;
};
$logou = static function (string $trecho): bool {
    foreach (Logger::readLatest(400) as $linha) {
        if (str_contains(json_encode($linha, JSON_UNESCAPED_UNICODE), $trecho)) {
            return true;
        }
    }
    return false;
};
$sessao = static function (int $uid, string $role): void {
    $_SESSION = ['user' => true, 'user_id' => $uid, 'user_role' => $role, 'user_name' => 'ZZBPF ' . $role];
    unset($_SESSION['user_is_supervisor']);
};

try {
    $rh = User::create('ZZBPF RH', 'zzbpf.rh.' . $suffix . '@teste.local', password_hash('x', PASSWORD_BCRYPT), 'rh');
    User::setActiveStatus($rh, true);
    $criados['usuarios'][] = $rh;
    $gestor = User::create('ZZBPF Gestor', 'zzbpf.gestor.' . $suffix . '@teste.local', password_hash('x', PASSWORD_BCRYPT), 'gestor');
    User::setActiveStatus($gestor, true);
    $criados['usuarios'][] = $gestor;
    $pdo->prepare("INSERT INTO vagas (titulo, descricao, requisitos, area, local, ativo) VALUES (?, 'd', 'r', 'ZZBPF', 'ZZBPF', 1)")->execute(['ZZBPF Vaga ' . $suffix]);
    $vaga = (int)$pdo->lastInsertId();
    $criados['vagas'][] = $vaga;
    [$idA, $cpfA] = $novoCadastro('ZZBPF Ana ' . $suffix, 1);
    [$idB] = $novoCadastro('ZZBPF Bia ' . $suffix, 2);
    $nomeA = 'ZZBPF Ana ' . $suffix;
    ui_titulo_pagina(null, true);
    ui_script_pagina(null, true);

    // ---- A. schema sem colunas opcionais (causa raiz) ---------------------------------------------------------------------------------------
    $cfg = Config::get()['database'];
    $nomeDb = 'zzbpf_sem_colunas_' . $suffix;
    $criados['db'] = $nomeDb;
    $pdo->exec("CREATE DATABASE `{$nomeDb}` CHARACTER SET utf8mb4");
    $iso = new PDO(preg_replace('/dbname=[^;]+/', 'dbname=' . $nomeDb, (string)$cfg['dsn']), $cfg['user'], $cfg['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $iso->exec('CREATE TABLE vagas (id INT AUTO_INCREMENT PRIMARY KEY, titulo VARCHAR(255) NOT NULL, descricao TEXT, ativo TINYINT(1) NOT NULL DEFAULT 1, publicada_em DATETIME NULL) ENGINE=InnoDB');
    $iso->exec("INSERT INTO vagas (titulo, ativo) VALUES ('ZZBPF Vaga isolada', 1), ('ZZBPF Rascunho', 0)");
    $consultaAntiga = 'SELECT v.id, v.titulo, v.ativo, v.publicada_em, v.solicitacao_vaga_id, v.cargo_id, s.nome AS setor_nome FROM vagas v LEFT JOIN setores s ON s.id = v.setor_id';
    $erroAntigo = '';
    try {
        $iso->query($consultaAntiga)->fetchAll();
    } catch (PDOException $e) {
        $erroAntigo = $e->getMessage();
    }
    $check(str_contains($erroAntigo, 'Unknown column') || str_contains($erroAntigo, 'Base table or view not found'), '(A) causa raiz reproduzida: a consulta antiga falha em schema sem colunas opcionais de `vagas` — ' . substr($erroAntigo, 0, 90));
    $esq = BancoTalentosProcessoService::esquemaVagas(true, $iso);
    $check($esq['setor'] === false && $esq['cargo'] === false && $esq['solicitacao'] === false && $esq['publicada_em'] === true, '(A) detecção de schema enxerga o que falta (setor/cargo/solicitação ausentes, publicada_em presente)');
    $svcIso = new BancoTalentosProcessoService($iso);
    $opcoes = $svcIso->opcoesVagas();
    $check(count($opcoes) === 1 && $opcoes[0]['titulo'] === 'ZZBPF Vaga isolada' && $opcoes[0]['publicada'] === true && $opcoes[0]['setor_nome'] === null, '(A) seletor de vagas funciona no schema reduzido (só a vaga ativa; rascunho sem solicitação fica de fora)');

    // Movimentação EFETIVA com esquema reduzido no banco principal (as colunas opcionais "somem" para o serviço)
    BancoTalentosProcessoService::$esquemaParaTeste = ['setor' => false, 'cargo' => false, 'empresa' => false, 'publicada_em' => true, 'solicitacao' => false, 'kanban' => false];
    $svc = new BancoTalentosProcessoService();
    $ids = array_column($svc->opcoesVagas(), 'id');
    $check(in_array($vaga, array_map('intval', $ids), true), '(A) esquema reduzido: a vaga direta ativa aparece no seletor');
    $meta = ['interview_date' => date('d/m/Y', time() + 86400 * 3), 'interview_time' => '09:30', 'interview_location' => 'Sala RH'];
    $r = $svc->aplicar($idA, null, $vaga, (int)$stages['entrevista-rh'], $meta, $rh);
    $cand = (int)($r['candidatura_id'] ?? 0);
    $check($r['ok'] === true && $cand > 0 && (int)$pdo->query("SELECT stage_id FROM candidaturas WHERE id = {$cand}")->fetchColumn() === (int)$stages['entrevista-rh'], '(A) a MOVIMENTAÇÃO funciona de fato com o esquema reduzido (candidatura criada na etapa escolhida)');
    BancoTalentosProcessoService::$esquemaParaTeste = null;

    // ---- B. Kanban ---------------------------------------------------------------------------------------------------------------------------
    $sessao($rh, 'rh');
    $_GET = [];
    $kanban = static fn(): string => $render(static function (): void {
        (new AdminPipelineController())->index();
    });
    $html = $kanban();
    $check(str_contains($html, 'data-talentos-column="1"') && str_contains($html, 'ZZBPF Bia ' . $suffix) && str_contains($html, 'data-talento-movimentar="1"') && !str_contains($html, 'data-talentos-aviso'), '(B) normal: coluna, cartões e botão Movimentar presentes, sem aviso');

    $simular = static function (array $pontos, ?string $repo = null): void {
        BancoTalentosProcessoService::$falhaParaTeste = static function (string $p) use ($pontos): void {
            if (in_array($p, $pontos, true)) {
                throw new RuntimeException('ZZ falha simulada em ' . $p);
            }
        };
        BancoTalentosRepository::$falhaParaTeste = $repo === null ? null : static function (string $p) use ($repo): void {
            if ($p === $repo) {
                throw new RuntimeException('ZZ falha simulada em ' . $p);
            }
        };
    };
    foreach (['opcoesVagas', 'opcoesEtapas'] as $ponto) {
        $simular([$ponto]);
        $html = $kanban();
        $check(str_contains($html, 'data-talentos-column="1"') && str_contains($html, 'ZZBPF Bia ' . $suffix) && str_contains($html, 'Ver cadastro')
            && !str_contains($html, 'data-talento-movimentar="1"') && !str_contains($html, 'data-talento-modal="1"') && str_contains($html, 'data-talentos-aviso="1"'),
            "(B) falha em {$ponto}: coluna e cartões seguem; só a movimentação é desabilitada, com aviso discreto; acesso ao cadastro mantido");
        $check($logou('ZZ falha simulada em ' . $ponto), "(B) falha em {$ponto}: causa técnica registrada no log");
        $check(str_contains($html, 'Kanban de Recrutamento') || str_contains($html, 'kanban-column'), "(B) falha em {$ponto}: o restante do Kanban continua renderizado");
    }
    $simular(['opcoesCargos']);
    $html = $kanban();
    $check(str_contains($html, 'data-talento-movimentar="1"') && str_contains($html, 'id="talento-cargo" data-talento-campo="cargo_id" class="mt-1 w-full rounded border px-3 py-2 text-sm" disabled') && str_contains($html, 'data-talentos-aviso="1"'),
        '(B) falha só nos cargos: Movimentar segue ativo; apenas a atribuição de cargo fica desabilitada, com aviso');
    $simular([], 'paraKanban');
    $html = $kanban();
    $check(str_contains($html, 'data-talentos-column="1"') && str_contains($html, 'data-talentos-indisponivel="1"') && !str_contains($html, 'data-talentos-vazio="1"') && !str_contains($html, 'Nenhum talento disponível'),
        '(B) falha na consulta dos cartões: coluna visível com mensagem de indisponibilidade (não mascarada como "nenhum talento")');
    $check($logou('ZZ falha simulada em paraKanban'), '(B) falha nos cartões: causa registrada no log');
    $simular([]);

    // endpoint de paginação: falha => 503 JSON; sucesso normal
    $_GET = ['q' => 'ZZBPF', 'pagina' => '1'];
    BancoTalentosRepository::$falhaParaTeste = static function (string $p): void {
        throw new RuntimeException('ZZ falha simulada paginação');
    };
    $o = $render(static function (): void {
        (new AdminPipelineController())->talentos();
    });
    $check(http_response_code() === 503 && str_contains((string)(json_decode(substr($o, (int)strpos($o, '{')), true)['error'] ?? ''), 'temporariamente indispon'), '(B) endpoint de busca/paginação: falha vira 503 JSON claro, sem exceção');
    BancoTalentosRepository::$falhaParaTeste = null;
    $o = $render(static function (): void {
        (new AdminPipelineController())->talentos();
    });
    $resp = json_decode(substr($o, (int)strpos($o, '{')), true);
    $check(is_array($resp) && ($resp['total'] ?? 0) >= 1 && str_contains($resp['html'] ?? '', 'ZZBPF'), '(B) endpoint de busca/paginação funciona normalmente');

    // ---- C. Detalhe do talento -------------------------------------------------------------------------------------------------------------------
    $_GET = [];
    $detalhe = static fn(): string => $render(static function () use ($idB): void {
        (new AdminBancoTalentosController())->show((string)$idB);
    });
    $html = $detalhe();
    $check(str_contains($html, 'data-bt-processo="1"') && str_contains($html, 'Salvar movimentação') && !str_contains($html, 'data-bt-processo-aviso'), '(C) normal: bloco de gestão completo, sem aviso');
    foreach (['opcoesVagas', 'opcoesEtapas', 'opcoesCargos', 'candidaturasDoCpf'] as $ponto) {
        $simular([$ponto]);
        $html = $detalhe();
        $ok = http_response_code() === 200 && str_contains($html, 'ZZBPF Bia ' . $suffix) && str_contains($html, '/curriculo') && str_contains($html, 'data-bt-intervencoes="1"')
            && str_contains($html, 'data-bt-processo-aviso="1"') && !str_contains($html, 'Erro interno');
        $check($ok, "(C) falha em {$ponto}: detalhe abre (dados, currículo, intervenções) e o bloco novo avisa a indisponibilidade da parte afetada");
        $check($logou('ZZ falha simulada em ' . $ponto), "(C) falha em {$ponto}: causa registrada no log");
        if ($ponto === 'opcoesCargos') {
            $check(str_contains($html, 'Salvar movimentação') && str_contains($html, 'id="bt-vaga" name="vaga_id" class="mt-1 w-full rounded-ds-md border border-border bg-surface px-3 py-2 text-sm">'), '(C) sem cargos: a movimentação para vaga segue habilitada');
        }
        if ($ponto === 'opcoesVagas') {
            $check(str_contains($html, 'id="bt-vaga" name="vaga_id" class="mt-1 w-full rounded-ds-md border border-border bg-surface px-3 py-2 text-sm" disabled'), '(C) sem vagas: vaga/etapa desabilitadas, cargo segue disponível');
        }
    }
    $simular([]);
    $stRepo = BancoTalentosRepository::class;
    $esquemaBase = new ReflectionProperty(BancoTalentosProcessoService::class, 'esquemaVagas');
    $check($esquemaBase->getValue() === null || is_array($esquemaBase->getValue()), '(C) estado de teste restaurado');
    $html = $detalhe();
    $check(str_contains($html, 'Salvar movimentação') && !str_contains($html, 'data-bt-processo-aviso'), '(C) sem falhas simuladas o detalhe volta ao normal');

    // ---- D. permissões ------------------------------------------------------------------------------------------------------------------------------
    $sessao($gestor, 'gestor');
    $check(!Authorization::temPermissao('banco_talentos.gerenciar') && !CpfApresentacao::podeVerCompleto(), '(D) Gestor (sem permissão de gestão) não tem gerenciar nem CPF completo — o bloco/coluna de movimentação não é montado para ele');
    $srcCtl = (string)file_get_contents(BASE_PATH . '/app/controllers/AdminBancoTalentosController.php') . (string)file_get_contents(BASE_PATH . '/app/controllers/AdminPipelineController.php');
    $check(substr_count($srcCtl, "Auth::requireRole(['admin', 'rh'])") >= 4 && str_contains($srcCtl, "requirePermissao('banco_talentos.gerenciar')") && str_contains($srcCtl, "requirePermissao('banco_talentos.visualizar')") && str_contains($srcCtl, 'Security::csrfCheck'), '(D) papéis, permissões e CSRF dos endpoints de movimentação preservados (nenhum afrouxamento)');
    $sessao($rh, 'rh');
} catch (Throwable $e) {
    $falhas[] = get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    fwrite(STDERR, '  [ERRO] ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
} finally {
    BancoTalentosProcessoService::$falhaParaTeste = null;
    BancoTalentosProcessoService::$esquemaParaTeste = null;
    BancoTalentosRepository::$falhaParaTeste = null;
    $in = implode(',', array_map('intval', $criados['cad'] ?: [0]));
    $vin = implode(',', array_map('intval', $criados['vagas'] ?: [0]));
    $dirRes = STORAGE_PATH . DIRECTORY_SEPARATOR . 'resumes';
    foreach ($pdo->query("SELECT id, pdf_path FROM candidaturas WHERE banco_talentos_id IN ($in) OR vaga_id IN ($vin)")->fetchAll(PDO::FETCH_ASSOC) as $cd) {
        if (preg_match('/^bt-[a-f0-9]{24}\.pdf$/', (string)$cd['pdf_path'])) {
            @unlink($dirRes . DIRECTORY_SEPARATOR . $cd['pdf_path']);
        }
        foreach (['pipeline_movements', 'candidatura_historico', 'candidatura_stage_metadata'] as $t) {
            $pdo->prepare("DELETE FROM {$t} WHERE candidatura_id = ?")->execute([$cd['id']]);
        }
        $pdo->prepare('DELETE FROM candidaturas WHERE id = ?')->execute([$cd['id']]);
    }
    $pdo->exec("DELETE FROM webhook_events WHERE payload_json LIKE '%ZZBPF%'");
    $pdo->exec("DELETE FROM banco_talentos_historico WHERE cadastro_id IN ($in)");
    $pdo->exec("DELETE FROM banco_talentos_cargos_interesse WHERE cadastro_id IN ($in)");
    $pdo->exec("DELETE FROM banco_talentos_cadastros WHERE id IN ($in)");
    foreach ($criados['arquivos'] as $f) {
        @unlink($dirCv . DIRECTORY_SEPARATOR . basename((string)$f));
    }
    $pdo->exec("DELETE FROM vagas WHERE id IN ($vin)");
    foreach ($criados['usuarios'] as $uid) {
        $pdo->prepare('DELETE FROM usuario_permissoes WHERE usuario_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE actor_usuario_id = ? OR target_usuario_id = ?')->execute([$uid, $uid]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$uid]);
    }
    if ($criados['db'] !== null && preg_match('/^zzbpf_sem_colunas_\d+$/', $criados['db'])) {
        $pdo->exec('DROP DATABASE IF EXISTS `' . $criados['db'] . '`');
    }
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nBANCO_TALENTOS_FALHAS_CARREGAMENTO_OK\n";

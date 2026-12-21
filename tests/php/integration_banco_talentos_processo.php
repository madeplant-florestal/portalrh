<?php

/**
 * Integração — Banco de Talentos × Kanban: gestão do processo seletivo pelo RH (cargo, vaga e etapa) e candidatura por CPF + vaga.
 * Métodos REAIS sobre o banco LOCAL; cadastros/vagas/candidaturas FICTÍCIOS (prefixo ZZBP), removidos no final.
 *
 *   A. só cargo: classificação interna, sem candidatura, sem evento de webhook, interesses preservados, histórico automático;
 *   B. vaga + etapa: cria candidatura (origem BT, currículo COPIADO, movimento único com etapa anterior nula, histórico, evento único);
 *   C. candidatura existente é MOVIDA (nunca duplicada); mesma pessoa em vagas diferentes ok; duplicidade na mesma vaga barrada pelo banco;
 *   D. metadados da etapa exigidos (nada gravado quando faltam); etapa sem vaga/vaga sem etapa recusadas; vaga fechada/despublicada fora;
 *   E. cadastro inativo/retirado/indisponível/vencido recusado (sem criar nada); cadastro e consentimentos intactos;
 *   F. CPF por perfil (admin/rh completo; gestor/viewer mascarado; demais oculto) e tela do detalhe só com CPF formatado;
 *   G. verificação pública de CPF por vaga; autorização dos endpoints (código-fonte: papel + permissão + CSRF).
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require_once APP_PATH . '/views/partials/modulo-topo.php';

SchemaManager::ensure();
$pdo = Database::conn();
if (!BancoTalentosRepository::disponivel(true) || !BancoTalentosProcessoService::disponivel(true)) {
    echo "SKIP integration_banco_talentos_processo (migrations do Banco de Talentos / 2026-12-21 não aplicadas)\n";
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
$suffix = substr((string)time(), -5) . random_int(10, 99);
$cpfDe = static function (int $base): string {
    $d = str_split(str_pad((string)$base, 9, '3', STR_PAD_LEFT));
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
$fmt = static fn(string $c): string => substr($c, 0, 3) . '.' . substr($c, 3, 3) . '.' . substr($c, 6, 3) . '-' . substr($c, 9, 2);
$base = (int)('6' . substr($suffix, -6) . '1');
$cpf = [];
foreach (range(0, 6) as $i) {
    $cpf[$i] = $cpfDe($base + $i * 7);
}
$criados = ['cad' => [], 'vagas' => [], 'usuarios' => [], 'arquivos' => []];
$service = new BancoTalentosProcessoService();
$repo = (new BancoTalentosService())->repositorio();
$dirCv = Upload::dirCurriculosBancoTalentos();
@mkdir($dirCv, 0775, true);

$cargoId = (int)$pdo->query('SELECT id FROM cargos WHERE ativo = 1 ORDER BY id LIMIT 1')->fetchColumn();
$cargoInteresse = (int)$pdo->query('SELECT id FROM cargos WHERE ativo = 1 ORDER BY id DESC LIMIT 1')->fetchColumn();
$stages = array_column(PipelineStage::all(), 'id', 'slug');

$novoCadastro = static function (string $cpfN, string $nome, array $over = []) use ($pdo, &$criados, $dirCv, $suffix): int {
    $arq = null;
    if (!isset($over['sem_cv'])) {
        $arq = bin2hex(random_bytes(10)) . '.pdf';
        file_put_contents($dirCv . DIRECTORY_SEPARATOR . $arq, "%PDF-1.4\n%ZZBP\n%%EOF\n");
        $criados['arquivos'][] = $arq;
    }
    unset($over['sem_cv']);
    $d = $over + ['status' => 'ativo', 'disponibilidade' => 'disponivel', 'expira_em' => date('Y-m-d H:i:s', time() + 86400 * 100)];
    $pdo->prepare(
        "INSERT INTO banco_talentos_cadastros (cpf, nome, email, telefone, experiencia, disponibilidade, status, expira_em, termo_versao, curriculo_arquivo, curriculo_atualizado_em)
         VALUES (?, ?, ?, '67999990000', 'Experiência de teste ZZBP', ?, ?, ?, '2026-12-v1', ?, NOW())"
    )->execute([$cpfN, $nome, 'zzbp.' . $suffix . '.' . substr($cpfN, 0, 4) . '@teste.local', $d['disponibilidade'], $d['status'], $d['expira_em'], $arq]);
    $id = (int)$pdo->lastInsertId();
    $criados['cad'][] = $id;
    return $id;
};
$novaVaga = static function (string $titulo, int $ativo = 1) use ($pdo, &$criados): int {
    $pdo->prepare("INSERT INTO vagas (titulo, descricao, requisitos, area, local, ativo) VALUES (?, 'd', 'r', 'ZZBP', 'ZZBP', ?)")->execute([$titulo, $ativo]);
    $id = (int)$pdo->lastInsertId();
    $criados['vagas'][] = $id;
    return $id;
};
$conta = static function (string $sql, array $p = []) use ($pdo): int {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return (int)$st->fetchColumn();
};
$meta = static fn(string $slug): array => match ($slug) {
    'entrevista-rh', 'entrevista-gestor' => ['interview_date' => date('d/m/Y', time() + 86400 * 3), 'interview_time' => '09:30', 'interview_location' => 'Sala RH'],
    'testes' => ['test_name' => 'Teste prático', 'deadline' => date('d/m/Y', time() + 86400 * 5)],
    default => [],
};

try {
    $user = User::create('ZZBP RH', 'zzbp.rh.' . $suffix . '@teste.local', password_hash('x', PASSWORD_BCRYPT), 'rh');
    User::setActiveStatus($user, true);
    $criados['usuarios'][] = $user;
    $vagaA = $novaVaga('ZZBP Vaga A ' . $suffix);
    $vagaB = $novaVaga('ZZBP Vaga B ' . $suffix);
    $vagaRascunho = $novaVaga('ZZBP Rascunho ' . $suffix, 0);

    // ---- A. só cargo ----------------------------------------------------------------------------------------------------------------
    $idA = $novoCadastro($cpf[0], 'ZZBP Talento A');
    $pdo->prepare('INSERT INTO banco_talentos_cargos_interesse (cadastro_id, cargo_id) VALUES (?, ?)')->execute([$idA, $cargoInteresse]);
    $ev0 = $conta('SELECT COUNT(*) FROM webhook_events');
    $r = $service->aplicar($idA, $cargoId, null, null, [], $user);
    $check($r['ok'] === true, '(A) atribuir só o cargo funciona sem vaga');
    $check($conta('SELECT cargo_atribuido_id FROM banco_talentos_cadastros WHERE id = ?', [$idA]) === $cargoId, '(A) cargo atribuído gravado no cadastro');
    $check($conta('SELECT COUNT(*) FROM banco_talentos_cargos_interesse WHERE cadastro_id = ? AND cargo_id = ?', [$idA, $cargoInteresse]) === 1, '(A) cargos de interesse originais preservados');
    $check($conta('SELECT COUNT(*) FROM candidaturas WHERE cpf = ?', [$cpf[0]]) === 0, '(A) classificar por cargo NÃO cria candidatura');
    $check($conta('SELECT COUNT(*) FROM webhook_events') === $ev0, '(A) nenhuma comunicação/evento externo pela simples classificação');
    $check($conta("SELECT COUNT(*) FROM banco_talentos_historico WHERE cadastro_id = ? AND evento = 'cargo_atribuido' AND usuario_id = ?", [$idA, $user]) === 1, '(A) histórico automático com o usuário');
    $check($service->aplicar($idA, null, null, null, [], $user)['ok'] === false, '(D) pedido vazio recusado');

    // ---- B. vaga + etapa cria candidatura ---------------------------------------------------------------------------------------------
    $r = $service->aplicar($idA, $cargoId, $vagaA, (int)$stages['triagem-rh'], [], $user);
    $check($r['ok'] === true && ($r['criada'] ?? false) === true, '(B) vaga + etapa cria a candidatura');
    $candA = (int)($r['candidatura_id'] ?? 0);
    $c = Candidatura::find($candA);
    $check($c && (int)$c['stage_id'] === (int)$stages['triagem-rh'] && (int)$c['banco_talentos_id'] === $idA && (int)$c['vaga_id'] === $vagaA && $c['cpf'] === $cpf[0], '(B) candidatura na etapa certa, origem Banco de Talentos, mesmo CPF');
    $check($c && str_starts_with((string)$c['pdf_path'], 'bt-') && is_file(STORAGE_PATH . '/resumes/' . $c['pdf_path']), '(B) currículo COPIADO para a pasta de candidaturas');
    if ($c) {
        $criados['arquivos_cand'][] = $c['pdf_path'];
    }
    $check($conta('SELECT COUNT(*) FROM banco_talentos_cadastros WHERE id = ? AND curriculo_arquivo IS NOT NULL', [$idA]) === 1 && is_file($dirCv . '/' . $pdo->query("SELECT curriculo_arquivo FROM banco_talentos_cadastros WHERE id = $idA")->fetchColumn()), '(B) currículo original do banco permanece');
    $check($conta('SELECT COUNT(*) FROM pipeline_movements WHERE candidatura_id = ? AND stage_anterior_id IS NULL AND stage_novo_id = ? AND usuario_id = ?', [$candA, $stages['triagem-rh'], $user]) === 1
        && $conta('SELECT COUNT(*) FROM pipeline_movements WHERE candidatura_id = ?', [$candA]) === 1, '(B) um único movimento (etapa anterior nula), sem movimentos fictícios');
    $check($conta('SELECT COUNT(*) FROM candidatura_historico WHERE candidatura_id = ?', [$candA]) === 1, '(B) histórico da candidatura registrado');
    $check($conta("SELECT COUNT(*) FROM banco_talentos_historico WHERE cadastro_id = ? AND evento = 'processo_seletivo' AND detalhe LIKE '%origem: Banco de Talentos%' AND detalhe LIKE ? AND usuario_id = ?", [$idA, '%vaga #' . $vagaA . '%', $user]) === 1, '(B) histórico do talento: usuário, vaga, etapa e origem');
    $check($conta("SELECT status = 'ativo' AND disponibilidade = 'disponivel' FROM banco_talentos_cadastros WHERE id = ?", [$idA]) === 1, '(B) cadastro do talento continua ativo e disponível');

    // ---- C. existente movida; vagas diferentes; duplicidade ------------------------------------------------------------------------------
    $r = $service->aplicar($idA, null, $vagaA, (int)$stages['entrevista-rh'], $meta('entrevista-rh'), $user);
    $check($r['ok'] === true && ($r['criada'] ?? true) === false && (int)$r['candidatura_id'] === $candA, '(C) candidatura existente na vaga é MOVIDA, não duplicada');
    $check($conta('SELECT COUNT(*) FROM candidaturas WHERE cpf = ? AND vaga_id = ?', [$cpf[0], $vagaA]) === 1 && $conta('SELECT COUNT(*) FROM pipeline_movements WHERE candidatura_id = ?', [$candA]) === 2, '(C) uma candidatura por CPF e vaga; segundo movimento registrado');
    $r2 = $service->aplicar($idA, null, $vagaB, (int)$stages['triagem-rh'], [], $user);
    $check($r2['ok'] === true && ($r2['criada'] ?? false) === true && (int)$r2['candidatura_id'] !== $candA, '(C) mesma pessoa em OUTRA vaga: nova candidatura independente');
    $check($conta('SELECT COUNT(*) FROM candidaturas WHERE cpf = ?', [$cpf[0]]) === 2, '(C) o CPF participa de 2 vagas');
    $dupFalhou = false;
    try {
        Candidatura::criarDoBancoDeTalentos(['vaga_id' => $vagaA, 'nome' => 'x', 'email' => 'x@x.x', 'telefone' => '67999990000', 'cpf' => $cpf[0], 'cargo_pretendido' => 'x', 'experiencia' => 'x', 'pdf_path' => '', 'banco_talentos_id' => $idA]);
    } catch (PDOException $e) {
        $dupFalhou = $e->getCode() === '23000';
    }
    $check($dupFalhou, '(C) o banco recusa 2ª candidatura do mesmo CPF na MESMA vaga (UNIQUE vaga+CPF)');
    $check(Candidatura::existeParaVaga($cpf[0], $vagaA) && Candidatura::existeParaVaga($cpf[0], $vagaB) && !Candidatura::existeParaVaga($cpf[0], $vagaRascunho), '(G) verificação pública por CPF + vaga');

    $kv = array_column($repo->paraKanban(500, $vagaA), 'id');
    $kv2 = array_column($repo->paraKanban(500, $vagaRascunho), 'id');
    $kg = array_column($repo->paraKanban(500, null), 'id');
    $check(!in_array($idA, array_map('intval', $kv), true) && in_array($idA, array_map('intval', $kv2), true) && in_array($idA, array_map('intval', $kg), true), '(C) coluna do Kanban com filtro de vaga omite quem já está nela; sem filtro mantém (pode estar em outras vagas)');
    $check(!array_key_exists('cpf', $repo->paraKanban(1)[0] ?? []), '(F) a coluna do Kanban não devolve CPF');

    // ---- D. validações -------------------------------------------------------------------------------------------------------------------
    $idD = $novoCadastro($cpf[1], 'ZZBP Talento D');
    $antes = [$conta('SELECT COUNT(*) FROM candidaturas WHERE cpf = ?', [$cpf[1]]), $conta('SELECT COUNT(*) FROM pipeline_movements')];
    $r = $service->aplicar($idD, null, $vagaA, (int)$stages['entrevista-rh'], [], $user);
    $check($r['ok'] === false && ($r['error'] ?? '') === 'validation' && $conta('SELECT COUNT(*) FROM candidaturas WHERE cpf = ?', [$cpf[1]]) === $antes[0] && $conta('SELECT COUNT(*) FROM pipeline_movements') === $antes[1], '(D) metadados da entrevista exigidos e NADA gravado quando faltam');
    $r = $service->aplicar($idD, null, $vagaA, (int)$stages['testes'], $meta('testes'), $user);
    $check($r['ok'] === true, '(D) etapa avançada (Testes) aceita com os metadados — sem limitar a Nova Inscrição/Triagem');
    $check($service->aplicar($idD, null, null, (int)$stages['triagem-rh'], [], $user)['ok'] === false, '(D) etapa sem vaga é recusada (nenhuma vaga fictícia)');
    $check($service->aplicar($idD, null, $vagaB, null, [], $user)['ok'] === false, '(D) vaga sem etapa é recusada');
    $check($service->aplicar($idD, null, $vagaRascunho, (int)$stages['triagem-rh'], [], $user)['ok'] === false, '(D) vaga não publicada não recebe candidatos');
    $check($service->aplicar($idD, null, $vagaB, (int)$stages['banco-de-talentos'], ['confirm' => '1'], $user)['ok'] === false, '(D) etapa "Banco de Talentos" é circular e recusada');
    $check($service->aplicar($idD, null, 999999, (int)$stages['triagem-rh'], [], $user)['ok'] === false && $service->aplicar($idD, 999999, null, null, [], $user)['ok'] === false, '(D) vaga/cargo inexistentes recusados');
    $check(!in_array($vagaRascunho, array_map('intval', array_column($service->opcoesVagas(), 'id')), true) && in_array($vagaA, array_map('intval', array_column($service->opcoesVagas(), 'id')), true), '(D) lista de vagas só traz vagas abertas existentes');
    $check(!in_array('banco-de-talentos', array_column($service->opcoesEtapas(), 'slug'), true) && count($service->opcoesEtapas()) === count($stages) - 1, '(D) todas as etapas existentes ofertadas (menos a circular)');

    // ---- E. elegibilidade --------------------------------------------------------------------------------------------------------------------
    $ineleg = [
        'inativo' => ['status' => 'inativo'], 'retirado' => ['status' => 'retirado'], 'pendente' => ['status' => 'pendente'],
        'indisponível' => ['disponibilidade' => 'indisponivel'], 'vencido' => ['expira_em' => date('Y-m-d H:i:s', time() - 3600)],
    ];
    $n = 2;
    foreach ($ineleg as $rotulo => $over) {
        $cp = $cpfDe($base + 800 + $n++ * 3);
        $id = $novoCadastro($cp, 'ZZBP Inelegível ' . $rotulo, $over);
        $x = $service->aplicar($id, $cargoId, $vagaA, (int)$stages['triagem-rh'], [], $user);
        $y = $service->aplicar($id, $cargoId, null, null, [], $user);
        $check($x['ok'] === false && $y['ok'] === false && $conta('SELECT COUNT(*) FROM candidaturas WHERE cpf = ?', [$cp]) === 0 && $conta('SELECT COUNT(*) FROM banco_talentos_cadastros WHERE id = ? AND cargo_atribuido_id IS NOT NULL', [$id]) === 0, "(E) cadastro {$rotulo}: recusado, sem candidatura e sem cargo atribuído");
    }

    // ---- F. CPF por perfil -----------------------------------------------------------------------------------------------------------------
    $check(CpfApresentacao::exibir($cpf[0], 'admin') === $fmt($cpf[0]) && CpfApresentacao::exibir($cpf[0], 'rh') === $fmt($cpf[0]), '(F) Admin e RH: CPF completo formatado 000.000.000-00');
    $check(CpfApresentacao::exibir($cpf[0], 'gestor') === '***.***.***-' . substr($cpf[0], 9) && CpfApresentacao::exibir($cpf[0], 'viewer') === '***.***.***-' . substr($cpf[0], 9), '(F) Gestor e Viewer: mascarado');
    $check(CpfApresentacao::exibir($cpf[0], '') === '' && CpfApresentacao::exibir($cpf[0], 'qualquer') === '', '(F) sem perfil reconhecido: nada');
    $check(CpfApresentacao::exibir(null, 'rh') === 'Não informado' && CpfApresentacao::exibir('123', 'admin') === 'Não informado', '(F) ausente/ inválido: "Não informado"');
    $_SESSION = ['user' => true, 'user_id' => $user, 'user_role' => 'rh', 'user_name' => 'ZZBP RH'];
    ui_titulo_pagina(null, true);
    ui_script_pagina(null, true);
    ob_start();
    try {
        (new AdminBancoTalentosController())->show((string)$idA);
    } finally {
        $html = (string)ob_get_clean();
    }
    $check(str_contains($html, $fmt($cpf[0])) && !str_contains($html, $cpf[0]) && str_contains($html, 'data-copiar-texto'), '(F) detalhe (RH): CPF formatado visível, nenhum CPF só-dígitos no HTML, botão copiar');
    $check(str_contains($html, 'data-bt-processo="1"') && str_contains($html, 'Salvar movimentação') && str_contains($html, 'Gestão do processo seletivo') && strpos($html, 'data-bt-processo="1"') < strpos($html, 'data-bt-intervencoes="1"'), '(F) bloco "Gestão do processo seletivo" antes de "Intervenções do RH"');
    $check(str_contains($html, 'data-bt-candidaturas-existentes') && str_contains($html, 'ZZBP Vaga A'), '(F) mostra as candidaturas existentes da pessoa');
    $check(str_contains($html, 'Anotação (uso interno)'), '(F) intervenções existentes preservadas');

    // ---- G. autorização no código dos endpoints ------------------------------------------------------------------------------------------------
    $src = (string)file_get_contents(BASE_PATH . '/app/controllers/AdminBancoTalentosController.php');
    $okAuth = true;
    foreach (['processo', 'processoJson'] as $m) {
        preg_match('/public function ' . $m . '\(string \$id\): void\s*\{(.*?)\n    \}/s', $src, $mm);
        $corpo = $mm[1] ?? '';
        $okAuth = $okAuth && (str_contains($corpo, "requireRole(['admin', 'rh'])") || str_contains($corpo, "acao((string)\$id") || str_contains($corpo, 'acao($id'))
            && (str_contains($corpo, "banco_talentos.gerenciar")) && (str_contains($corpo, 'csrfCheck') || str_contains($corpo, 'acao($id'));
    }
    $check($okAuth, '(G) endpoints: papel admin/rh + permissão banco_talentos.gerenciar + CSRF');
    $check(!str_contains((string)file_get_contents(BASE_PATH . '/app/views/admin/banco_talentos/_processo.php'), '$c[\'cpf\']'), '(G) o bloco do processo nunca imprime o CPF');
} catch (Throwable $e) {
    $falhas[] = get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    fwrite(STDERR, '  [ERRO] ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
} finally {
    $ids = $criados['cad'] ?: [0];
    $in = implode(',', array_map('intval', $ids));
    $candIds = $pdo->query("SELECT id, pdf_path FROM candidaturas WHERE banco_talentos_id IN ($in) OR vaga_id IN (" . implode(',', array_map('intval', $criados['vagas'] ?: [0])) . ')')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($candIds as $cd) {
        if (str_starts_with((string)$cd['pdf_path'], 'bt-')) {
            @unlink(STORAGE_PATH . '/resumes/' . basename((string)$cd['pdf_path']));
        }
        $pdo->prepare('DELETE FROM pipeline_movements WHERE candidatura_id = ?')->execute([$cd['id']]);
        $pdo->prepare('DELETE FROM candidatura_historico WHERE candidatura_id = ?')->execute([$cd['id']]);
        $pdo->prepare('DELETE FROM candidatura_stage_metadata WHERE candidatura_id = ?')->execute([$cd['id']]);
        $pdo->prepare('DELETE FROM candidaturas WHERE id = ?')->execute([$cd['id']]);
    }
    $pdo->exec("DELETE FROM webhook_events WHERE payload_json LIKE '%ZZBP%'");
    $pdo->exec("DELETE FROM banco_talentos_historico WHERE cadastro_id IN ($in)");
    $pdo->exec("DELETE FROM banco_talentos_cargos_interesse WHERE cadastro_id IN ($in)");
    $pdo->exec("DELETE FROM banco_talentos_cadastros WHERE id IN ($in)");
    foreach ($criados['arquivos'] as $f) {
        @unlink($dirCv . DIRECTORY_SEPARATOR . basename((string)$f));
    }
    foreach ($criados['vagas'] as $vid) {
        $pdo->prepare('DELETE FROM vagas WHERE id = ?')->execute([$vid]);
    }
    foreach ($criados['usuarios'] as $uid) {
        $pdo->prepare('DELETE FROM usuario_permissoes WHERE usuario_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE actor_usuario_id = ? OR target_usuario_id = ?')->execute([$uid, $uid]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$uid]);
    }
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nBANCO_TALENTOS_PROCESSO_OK\n";

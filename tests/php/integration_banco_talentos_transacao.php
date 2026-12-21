<?php

/**
 * Integração — Banco de Talentos × Kanban: INTEGRIDADE TRANSACIONAL, concorrência, elegibilidade de vagas, CPF por vaga e coluna paginada.
 * Métodos reais sobre o banco LOCAL; dados fictícios (prefixo ZZBPT), removidos no final.
 *
 *   A. falha em CADA ponto da transação ⇒ rollback total (nenhuma candidatura/movimento/histórico/metadado/evento/arquivo órfão; currículo original intacto);
 *   B. sucesso: 1 candidatura, 1 movimento, 1 evento etapa_alterada, NENHUM evento/e-mail de "inscrição espontânea" (candidatura.criada), arquivo copiado usado;
 *   C. concorrência (processos reais simultâneos): uma única candidatura por CPF e vaga, sem arquivos órfãos;
 *   D. elegibilidade de vagas (rascunho de solicitação aprovada ok; encerrada/cancelada/fechada/pendente recusadas) e a vaga NUNCA é publicada/alterada;
 *   E. CPF: zeros à esquerda, pontuação, ausente/nulo/legado inválido, mesma pessoa em 3 vagas com históricos independentes, erros de índice duplicado;
 *   F. coluna "Talentos disponíveis": paginação no servidor, busca por nome/cargo/função, CPF exato só Admin/RH, filtro por vaga, sem currículo/CPF no HTML.
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require_once APP_PATH . '/views/partials/modulo-topo.php';

SchemaManager::ensure();
$pdo = Database::conn();
if (!BancoTalentosRepository::disponivel(true) || !BancoTalentosProcessoService::disponivel(true)) {
    echo "SKIP integration_banco_talentos_transacao (migrations do Banco de Talentos / 2026-12-21 não aplicadas)\n";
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
$cpfDe9 = static function (string $nove): string { // CPF válido a partir de 9 dígitos (preserva zeros à esquerda)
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
$nove = static fn(int $n): string => str_pad((string)(($suffix * 7 + $n * 13) % 1000000000), 9, '0', STR_PAD_LEFT);
$fmt = static fn(string $c): string => substr($c, 0, 3) . '.' . substr($c, 3, 3) . '.' . substr($c, 6, 3) . '-' . substr($c, 9, 2);
$criados = ['cad' => [], 'vagas' => [], 'solic' => [], 'usuarios' => [], 'arquivos' => []];
$dirCv = Upload::dirCurriculosBancoTalentos();
$dirRes = STORAGE_PATH . DIRECTORY_SEPARATOR . 'resumes';
@mkdir($dirCv, 0775, true);
@mkdir($dirRes, 0775, true);
$service = new BancoTalentosProcessoService();
$repo = (new BancoTalentosService())->repositorio();
$stages = array_column(PipelineStage::all(), 'id', 'slug');
$cargoId = (int)$pdo->query('SELECT id FROM cargos WHERE ativo = 1 ORDER BY id LIMIT 1')->fetchColumn();
$setorId = (int)$pdo->query('SELECT id FROM setores WHERE ativo = 1 ORDER BY id LIMIT 1')->fetchColumn();
$conta = static function (string $sql, array $p = []) use ($pdo): int {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return (int)$st->fetchColumn();
};
$btFiles = static fn(): array => array_map('basename', glob($dirRes . DIRECTORY_SEPARATOR . 'bt-*.pdf') ?: []);
$novoCadastro = static function (string $cpf, string $nome, array $over = []) use ($pdo, &$criados, $dirCv, $suffix): int {
    $arq = bin2hex(random_bytes(10)) . '.pdf';
    file_put_contents($dirCv . DIRECTORY_SEPARATOR . $arq, "%PDF-1.4\n%ZZBPT {$nome}\n%%EOF\n");
    $criados['arquivos'][] = $arq;
    $d = $over + ['status' => 'ativo', 'disponibilidade' => 'disponivel', 'expira_em' => date('Y-m-d H:i:s', time() + 86400 * 100)];
    $pdo->prepare(
        "INSERT INTO banco_talentos_cadastros (cpf, nome, email, telefone, experiencia, disponibilidade, status, expira_em, termo_versao, curriculo_arquivo, curriculo_atualizado_em)
         VALUES (?, ?, ?, '67999990000', 'Experiência ZZBPT', ?, ?, ?, '2026-12-v1', ?, NOW())"
    )->execute([$cpf, $nome, 'zzbpt.' . $suffix . '.' . substr($cpf, 0, 5) . '@teste.local', $d['disponibilidade'], $d['status'], $d['expira_em'], $arq]);
    $id = (int)$pdo->lastInsertId();
    $criados['cad'][] = $id;
    return $id;
};
$novaVaga = static function (string $titulo, int $ativo = 1, ?string $publicadaEm = null, ?int $solic = null) use ($pdo, &$criados): int {
    $pdo->prepare("INSERT INTO vagas (solicitacao_vaga_id, titulo, descricao, requisitos, area, local, ativo, publicada_em) VALUES (?, ?, 'd', 'r', 'ZZBPT', 'ZZBPT', ?, ?)")->execute([$solic, $titulo, $ativo, $publicadaEm]);
    $id = (int)$pdo->lastInsertId();
    $criados['vagas'][] = $id;
    return $id;
};
$novaSolic = static function (string $status, string $slug) use ($pdo, &$criados, $cargoId, $setorId): int {
    $stage = (int)$pdo->query("SELECT id FROM solicitacao_vaga_stages WHERE slug = " . $pdo->quote($slug))->fetchColumn();
    $uid = (int)$pdo->query('SELECT id FROM usuarios ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->prepare(
        "INSERT INTO solicitacoes_vaga (setor_id, quantidade_vagas, cargo_id, solicitante_usuario_id, tipo_vaga, tipo_contratacao, salario_previsto, centro_custo_id, previsto_orcamento,
            jornada_trabalho, escolaridade_minima, entregas_esperadas_encrypted, nivel_responsabilidade, data_prevista_inicio, urgencia, status_fluxo, situacao_kanban_id)
         VALUES (?, 1, ?, ?, 'nova_posicao', 'clt', 3000, NULL, 0, '8h/dia', 'medio', 'fixture zzbpt', 'operacional', CURDATE(), 'media', ?, ?)"
    )->execute([$setorId, $cargoId, $uid, $status, $stage]);
    $id = (int)$pdo->lastInsertId();
    $criados['solic'][] = $id;
    return $id;
};
$snapshot = static function (int $cadId, string $cpf) use ($conta, $pdo, $btFiles): array {
    return [
        'cand' => $conta('SELECT COUNT(*) FROM candidaturas WHERE cpf = ?', [$cpf]),
        'mov' => $conta('SELECT COUNT(*) FROM pipeline_movements pm JOIN candidaturas c ON c.id = pm.candidatura_id WHERE c.cpf = ?', [$cpf]),
        'hist' => $conta('SELECT COUNT(*) FROM candidatura_historico h JOIN candidaturas c ON c.id = h.candidatura_id WHERE c.cpf = ?', [$cpf]),
        'meta' => $conta('SELECT COUNT(*) FROM candidatura_stage_metadata m JOIN candidaturas c ON c.id = m.candidatura_id WHERE c.cpf = ?', [$cpf]),
        'eventos' => $conta('SELECT COUNT(*) FROM webhook_events'),
        'bthist' => $conta('SELECT COUNT(*) FROM banco_talentos_historico WHERE cadastro_id = ?', [$cadId]),
        'cargo' => (string)$pdo->query('SELECT COALESCE(cargo_atribuido_id, 0) FROM banco_talentos_cadastros WHERE id = ' . (int)$cadId)->fetchColumn(),
        'arquivos' => implode(',', $btFiles()),
    ];
};
$meta = ['interview_date' => date('d/m/Y', time() + 86400 * 3), 'interview_time' => '09:30', 'interview_location' => 'Sala RH'];

try {
    $user = User::create('ZZBPT RH', 'zzbpt.rh.' . $suffix . '@teste.local', password_hash('x', PASSWORD_BCRYPT), 'rh');
    User::setActiveStatus($user, true);
    $criados['usuarios'][] = $user;
    $vagaA = $novaVaga('ZZBPT Vaga A ' . $suffix);

    // ---- A. falha em cada ponto ⇒ rollback total -------------------------------------------------------------------------------------
    $cpfA = $cpfDe9($nove(1));
    $idA = $novoCadastro($cpfA, 'ZZBPT Falha ' . $suffix);
    $cvOriginal = (string)$pdo->query("SELECT curriculo_arquivo FROM banco_talentos_cadastros WHERE id = {$idA}")->fetchColumn();
    $hashCv = md5_file($dirCv . DIRECTORY_SEPARATOR . $cvOriginal);
    foreach (['antes_criar_candidatura', 'apos_criar_candidatura', 'apos_mover', 'antes_commit'] as $ponto) {
        $antes = $snapshot($idA, $cpfA);
        BancoTalentosProcessoService::$falhaParaTeste = static function (string $p) use ($ponto): void {
            if ($p === $ponto) {
                throw new RuntimeException('falha simulada em ' . $p);
            }
        };
        $r = $service->aplicar($idA, $cargoId, $vagaA, (int)$stages['entrevista-rh'], $meta, $user);
        BancoTalentosProcessoService::$falhaParaTeste = null;
        $depois = $snapshot($idA, $cpfA);
        $check($r['ok'] === false && $depois === $antes, "(A) falha em «{$ponto}»: nada ficou — candidatura, movimento, histórico, metadado, evento, histórico do talento, cargo e arquivos idênticos ao antes");
        $check(is_file($dirCv . DIRECTORY_SEPARATOR . $cvOriginal) && md5_file($dirCv . DIRECTORY_SEPARATOR . $cvOriginal) === $hashCv, "(A) falha em «{$ponto}»: currículo ORIGINAL do banco intacto");
        $check($pdo->inTransaction() === false, "(A) falha em «{$ponto}»: nenhuma transação ficou aberta");
    }
    $antes = $snapshot($idA, $cpfA);
    BancoTalentosProcessoService::$falhaParaTeste = static function (string $p): void {
        if ($p === 'cargo_apos_update') {
            throw new RuntimeException('falha simulada');
        }
    };
    $r = $service->aplicar($idA, $cargoId, null, null, [], $user);
    BancoTalentosProcessoService::$falhaParaTeste = null;
    $check($r['ok'] === false && $snapshot($idA, $cpfA) === $antes, '(A) falha ao só atribuir cargo: cargo e histórico não ficam pela metade');
    $rVal = $service->aplicar($idA, null, $vagaA, (int)$stages['entrevista-rh'], [], $user);
    $check($rVal['ok'] === false && ($rVal['error'] ?? '') === 'validation' && $snapshot($idA, $cpfA) === $antes, '(A) metadados faltando: recusa antes de gravar e sem arquivo copiado');

    // ---- B. sucesso: um de cada, sem notificação de inscrição ----------------------------------------------------------------------------
    $ev0 = $conta('SELECT COUNT(*) FROM webhook_events');
    $criadaEv0 = $conta("SELECT COUNT(*) FROM webhook_events WHERE event_type = 'recrutamento.candidatura.criada'");
    $r = $service->aplicar($idA, $cargoId, $vagaA, (int)$stages['entrevista-rh'], $meta, $user);
    $candA = (int)($r['candidatura_id'] ?? 0);
    $check($r['ok'] === true && ($r['criada'] ?? false) === true, '(B) vaga + etapa na transação única conclui');
    $s = $snapshot($idA, $cpfA);
    $check($s['cand'] === 1 && $s['mov'] === 1 && $s['hist'] === 1 && $s['meta'] === 1 && $s['bthist'] === 1, '(B) 1 candidatura, 1 movimento, 1 histórico, 1 metadado e 1 registro no histórico do talento');
    $check($conta('SELECT COUNT(*) FROM webhook_events') === $ev0 + 1 && $conta("SELECT COUNT(*) FROM webhook_events WHERE event_type = 'recrutamento.candidato.etapa_alterada'") >= 1, '(B) exatamente 1 evento persistido (etapa_alterada, o mesmo de qualquer movimentação do Kanban)');
    $check($conta("SELECT COUNT(*) FROM webhook_events WHERE event_type = 'recrutamento.candidatura.criada'") === $criadaEv0, '(B) NENHUM evento de "candidatura criada" (agradecimento por inscrição espontânea) é disparado pela inclusão administrativa');
    $pdfPath = (string)$pdo->query("SELECT pdf_path FROM candidaturas WHERE id = {$candA}")->fetchColumn();
    $check($pdfPath !== '' && is_file($dirRes . DIRECTORY_SEPARATOR . $pdfPath) && md5_file($dirRes . DIRECTORY_SEPARATOR . $pdfPath) === $hashCv, '(B) arquivo copiado é usado pela candidatura e idêntico ao original');
    $check(md5_file($dirCv . DIRECTORY_SEPARATOR . $cvOriginal) === $hashCv, '(B) currículo original preservado integralmente');
    $src = (string)file_get_contents(BASE_PATH . '/app/services/BancoTalentosProcessoService.php');
    $check(!str_contains($src, 'dispatchCandidaturaCriada') && !str_contains($src, 'Mailer::') && !str_contains($src, 'mail('), '(B) o serviço não chama nenhum disparo de inscrição/e-mail');

    // ---- C. concorrência (processos reais) -------------------------------------------------------------------------------------------------
    $cpfC = $cpfDe9($nove(2));
    $idC = $novoCadastro($cpfC, 'ZZBPT Corrida ' . $suffix);
    $vagaC = $novaVaga('ZZBPT Vaga C ' . $suffix);
    $arquivosAntes = $btFiles();
    $go = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zzbpt_go_' . $suffix;
    @unlink($go);
    $worker = BASE_PATH . '/tests/php/fixture_bt_processo_worker.php';
    $procs = [];
    foreach ([(int)$stages['triagem-rh'], (int)$stages['triagem-rh'], (int)$stages['nova-inscricao'], (int)$stages['triagem-rh']] as $i => $stg) {
        $procs[$i] = proc_open([PHP_BINARY, $worker, (string)$idC, (string)$vagaC, (string)$stg, (string)$user, $go], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    }
    usleep(1500000); // todos carregaram e estão esperando a largada
    file_put_contents($go, '1');
    $saidas = [];
    foreach ($procs as $i => $p) {
        $saidas[$i] = stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2]);
        fclose($pipes[$i][1]);
        fclose($pipes[$i][2]);
        proc_close($p);
    }
    @unlink($go);
    $json = array_map(static fn(string $o): ?array => json_decode(trim(substr($o, (int)strpos($o, '{'))), true), $saidas);
    $okN = count(array_filter($json, static fn($j) => is_array($j) && ($j['ok'] ?? false)));
    $criadas = count(array_filter($json, static fn($j) => is_array($j) && ($j['criada'] ?? false)));
    $check($conta('SELECT COUNT(*) FROM candidaturas WHERE cpf = ? AND vaga_id = ?', [$cpfC, $vagaC]) === 1, '(C) 4 inclusões simultâneas ⇒ UMA candidatura por CPF e vaga');
    $check($okN >= 1 && $criadas === 1, '(C) exatamente uma criou; as outras reutilizaram (ou recusaram de forma limpa) — saídas: ' . json_encode(array_map(static fn($j) => $j['message'] ?? 'x', $json), JSON_UNESCAPED_UNICODE));
    $novos = array_values(array_diff($btFiles(), $arquivosAntes));
    $refs = $conta('SELECT COUNT(*) FROM candidaturas WHERE cpf = ? AND pdf_path LIKE ?', [$cpfC, 'bt-%']);
    $check(count($novos) === 1 && $refs === 1, '(C) sem arquivo órfão: 1 cópia criada, referenciada pela única candidatura');
    $candC = (int)$pdo->query("SELECT id FROM candidaturas WHERE cpf = '{$cpfC}' AND vaga_id = {$vagaC}")->fetchColumn();
    $movs = $conta('SELECT COUNT(*) FROM pipeline_movements WHERE candidatura_id = ?', [$candC]);
    $hist = $conta('SELECT COUNT(*) FROM candidatura_historico WHERE candidatura_id = ?', [$candC]);
    $check($movs === $hist && $movs >= 1 && $conta('SELECT COUNT(*) FROM pipeline_movements WHERE candidatura_id = ? AND stage_anterior_id IS NULL', [$candC]) === 1, '(C) movimentos = históricos, e só um parte de "sem etapa" (sem movimentos órfãos)');
    $check($conta('SELECT COUNT(*) FROM candidaturas WHERE stage_id IS NULL AND cpf = ?', [$cpfC]) === 0, '(C) nenhuma candidatura ficou sem etapa');

    // ---- D. elegibilidade de vagas -------------------------------------------------------------------------------------------------------------
    $sApr = $novaSolic('aprovada', 'aprovada');
    $sRec = $novaSolic('aprovada', 'em-recrutamento');
    $sPen = $novaSolic('pendente_lider', 'em-aprovacao');
    $sPenRh = $novaSolic('pendente_rh', 'em-aprovacao');
    $sCan = $novaSolic('aprovada', 'cancelada');
    $sFec = $novaSolic('aprovada', 'fechada');
    $sRep = $novaSolic('reprovada_rh', 'em-aprovacao');
    $vDireta = $novaVaga('ZZBPT Direta ' . $suffix, 1);
    $vDiretaRasc = $novaVaga('ZZBPT DiretaRasc ' . $suffix, 0);
    $vRasc = $novaVaga('ZZBPT Rascunho ' . $suffix, 0, null, $sApr);
    $vRascRec = $novaVaga('ZZBPT RascRec ' . $suffix, 0, null, $sRec);
    $vRascPen = $novaVaga('ZZBPT RascPend ' . $suffix, 0, null, $sPen);
    $vRascPenRh = $novaVaga('ZZBPT RascPendRh ' . $suffix, 0, null, $sPenRh);
    $vRascCan = $novaVaga('ZZBPT RascCanc ' . $suffix, 0, null, $sCan);
    $sCan2 = $novaSolic('aprovada', 'cancelada');
    $vRascFec = $novaVaga('ZZBPT RascFech ' . $suffix, 0, null, $sFec);
    $vRascRep = $novaVaga('ZZBPT RascRep ' . $suffix, 0, null, $sRep);
    $vEncerrada = $novaVaga('ZZBPT Encerrada ' . $suffix, 0, '2026-01-10 10:00:00', null);
    $vPubCan = $novaVaga('ZZBPT PubCancelada ' . $suffix, 1, '2026-01-10 10:00:00', $sCan2);
    $sApr2 = $novaSolic('aprovada', 'aprovada');
    $vPubApr = $novaVaga('ZZBPT PubAprovada ' . $suffix, 1, '2026-01-10 10:00:00', $sApr2);
    $ids = array_column($service->opcoesVagas(), 'publicada', 'id');
    $sim = [$vDireta => true, $vRasc => false, $vRascRec => false, $vPubApr => true];
    $nao = [$vDiretaRasc, $vRascPen, $vRascPenRh, $vRascCan, $vRascFec, $vRascRep, $vEncerrada, $vPubCan];
    $check(count(array_filter($sim, static fn($pub, $id) => array_key_exists($id, $ids) && $ids[$id] === $pub, ARRAY_FILTER_USE_BOTH)) === count($sim), '(D) seletor: publicada (direta/solicitação) e rascunho de solicitação aprovada ou em recrutamento — rascunho marcado como NÃO publicado');
    $check(count(array_filter($nao, static fn($id) => array_key_exists($id, $ids))) === 0, '(D) seletor: recusa rascunho direto, solicitação pendente/reprovada/cancelada/fechada, vaga encerrada e publicada com solicitação cancelada');
    $idD = $novoCadastro($cpfDe9($nove(3)), 'ZZBPT Elegib ' . $suffix);
    foreach ($nao as $v) {
        $rr = $service->aplicar($idD, null, $v, (int)$stages['triagem-rh'], [], $user);
        if ($rr['ok'] !== false) {
            $falhas[] = "(D) backend aceitou vaga #{$v}";
        }
    }
    $check($conta('SELECT COUNT(*) FROM candidaturas WHERE cpf = ?', [BancoTalentosService::normalizarCpf((string)$pdo->query("SELECT cpf FROM banco_talentos_cadastros WHERE id = {$idD}")->fetchColumn())]) === 0, '(D) o backend também recusa (revalida) cada vaga não elegível — nada criado');
    $linhaAntes = md5(json_encode($pdo->query("SELECT * FROM vagas WHERE id = {$vRasc}")->fetch(PDO::FETCH_ASSOC)));
    $rr = $service->aplicar($idD, null, $vRasc, (int)$stages['triagem-rh'], [], $user);
    $linhaDepois = md5(json_encode($pdo->query("SELECT * FROM vagas WHERE id = {$vRasc}")->fetch(PDO::FETCH_ASSOC)));
    $check($rr['ok'] === true && $linhaAntes === $linhaDepois, '(D) candidato incluído em rascunho; a vaga NÃO foi alterada (status, publicada_em e demais campos idênticos)');
    $check($conta('SELECT COUNT(*) FROM vagas WHERE id = ? AND ativo = 1', [$vRasc]) === 0 && $conta('SELECT COUNT(*) FROM vagas WHERE id = ? AND publicada_em IS NULL', [$vRasc]) === 1, '(D) a vaga em rascunho continua invisível no site (ativo = 0, sem publicada_em)');
    $check($conta('SELECT COUNT(*) FROM solicitacoes_vaga WHERE id = ? AND status_fluxo = ?', [$sApr, 'aprovada']) === 1, '(D) a solicitação também não mudou');

    // ---- E. CPF ------------------------------------------------------------------------------------------------------------------------------------------
    $cpfZ = $cpfDe9('00' . substr($nove(4), 2));
    $idZ = $novoCadastro($cpfZ, 'ZZBPT ZeroEsq ' . $suffix);
    $rz = $service->aplicar($idZ, null, $vagaA, (int)$stages['triagem-rh'], [], $user);
    $gravado = (string)$pdo->query("SELECT cpf FROM candidaturas WHERE id = " . (int)($rz['candidatura_id'] ?? 0))->fetchColumn();
    $check($rz['ok'] === true && $gravado === $cpfZ && strlen($gravado) === 11 && str_starts_with($gravado, '00'), '(E) CPF com zeros à esquerda: preservado como texto de 11 dígitos');
    $check(Candidatura::existeParaVaga($cpfZ, $vagaA) && !Candidatura::existeParaVaga(ltrim($cpfZ, '0'), $vagaA), '(E) existência por vaga usa o CPF normalizado de 11 dígitos (sem os zeros não casa)');
    $check(!Candidatura::existeParaVaga('', $vagaA) && !Candidatura::existeParaVaga('123', $vagaA) && !Candidatura::existeParaVaga($fmt($cpfZ), $vagaA) && Candidatura::idPorCpfVaga('', $vagaA) === null, '(E) vazio, curto ou com pontuação (sem normalizar) não casa com nada');
    $pdo->prepare("INSERT INTO candidaturas (vaga_id, nome, email, telefone, cpf, cargo_pretendido, experiencia, pdf_path) VALUES (?, 'ZZBPT Legado', 'l@l.l', '67999990000', '', 'x', 'x', '')")->execute([$vagaA]);
    $legadoId = (int)$pdo->lastInsertId();
    $check(!Candidatura::existeParaVaga('00000000000', $vagaA) && $conta("SELECT COUNT(*) FROM candidaturas WHERE id = ? AND cpf = ''", [$legadoId]) === 1, '(E) candidatura legada com CPF vazio não é tocada nem confundida com outra pessoa');
    $pdo->prepare('DELETE FROM candidaturas WHERE id = ?')->execute([$legadoId]);
    $idRuim = $novoCadastro('1234567', 'ZZBPT CpfRuim ' . $suffix);
    $rr = $service->aplicar($idRuim, null, $vagaA, (int)$stages['triagem-rh'], [], $user);
    $check($rr['ok'] === false && ($rr['error'] ?? '') === 'cpf' && $conta("SELECT COUNT(*) FROM candidaturas WHERE cpf = '1234567'") === 0, '(E) cadastro com CPF fora do padrão: recusado sem criar candidatura');
    // API (corpo injetado): sem vaga ⇒ nunca "existe"; com vaga ⇒ por vaga; número JSON recompõe zeros; inválido ⇒ 400
    $api = static function (string $corpo): array {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        ApiController::$corpoParaTeste = $corpo;
        ob_start();
        (new ApiController())->checkCpf();
        $out = (string)ob_get_clean();
        ApiController::$corpoParaTeste = null;
        $p = strpos($out, '{'); // avisos de cabeçalho (CLI já emitiu saída) não fazem parte do corpo
        return [$p === false ? [] : (json_decode(substr($out, $p), true) ?? []), http_response_code()];
    };
    http_response_code(200);
    $check(($api(json_encode(['cpf' => $fmt($cpfZ), 'vaga_id' => $vagaA]))[0]['exists'] ?? null) === true, '(E) API: CPF com pontuação + vaga em que já está ⇒ existe');
    $check(($api(json_encode(['cpf' => $cpfZ, 'vaga_id' => $vagaC]))[0]['exists'] ?? null) === false, '(E) API: o mesmo CPF em OUTRA vaga ⇒ não existe (pode se candidatar)');
    $check(($api(json_encode(['cpf' => $cpfZ]))[0]['exists'] ?? null) === false, '(E) API: sem vaga_id não há mais checagem global de CPF');
    $check(($api(json_encode(['cpf' => (int)$cpfZ, 'vaga_id' => $vagaA]))[0]['exists'] ?? null) === true, '(E) API: CPF enviado como número (perde zeros) é recomposto');
    http_response_code(200);
    $inv = $api(json_encode(['cpf' => '111', 'vaga_id' => $vagaA]));
    $check(isset($inv[0]['error']), '(E) API: CPF inválido ⇒ erro');
    $check(($api('{"cpf":null,"vaga_id":1}')[0]['error'] ?? '') !== '' && ($api('lixo')[0]['error'] ?? '') !== '', '(E) API: CPF nulo ou corpo inválido ⇒ erro, sem exceção');
    http_response_code(200);
    // três vagas, históricos independentes
    $cpf3 = $cpfDe9($nove(5));
    $id3 = $novoCadastro($cpf3, 'ZZBPT TresVagas ' . $suffix);
    $v1 = $novaVaga('ZZBPT T1 ' . $suffix);
    $v2 = $novaVaga('ZZBPT T2 ' . $suffix);
    $v3 = $novaVaga('ZZBPT T3 ' . $suffix);
    $r1 = $service->aplicar($id3, null, $v1, (int)$stages['triagem-rh'], [], $user);
    $r2 = $service->aplicar($id3, null, $v2, (int)$stages['entrevista-rh'], $meta, $user);
    $r3 = $service->aplicar($id3, null, $v3, (int)$stages['testes'], ['test_name' => 'Prático', 'deadline' => date('d/m/Y', time() + 86400 * 4)], $user);
    $check($r1['ok'] && $r2['ok'] && $r3['ok'] && $conta('SELECT COUNT(DISTINCT vaga_id) FROM candidaturas WHERE cpf = ?', [$cpf3]) === 3, '(E) a mesma pessoa participa de 3 vagas simultaneamente');
    $r1b = $service->aplicar($id3, null, $v1, (int)$stages['aprovado'], [], $user);
    $etapas = $pdo->query("SELECT vaga_id, stage_id FROM candidaturas WHERE cpf = '{$cpf3}' ORDER BY vaga_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    $check($r1b['ok'] && (int)$etapas[$v1] === (int)$stages['aprovado'] && (int)$etapas[$v2] === (int)$stages['entrevista-rh'] && (int)$etapas[$v3] === (int)$stages['testes'], '(E) mover numa vaga não altera as outras');
    $h = $pdo->query("SELECT c.vaga_id, COUNT(pm.id) FROM candidaturas c LEFT JOIN pipeline_movements pm ON pm.candidatura_id = c.id WHERE c.cpf = '{$cpf3}' GROUP BY c.vaga_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    $check((int)$h[$v1] === 2 && (int)$h[$v2] === 1 && (int)$h[$v3] === 1, '(E) históricos (movimentos) independentes por candidatura');
    $check($conta('SELECT COUNT(*) FROM candidaturas WHERE cpf = ? AND banco_talentos_id = ?', [$cpf3, $id3]) === 3 && $conta('SELECT COUNT(*) FROM banco_talentos_cadastros WHERE cpf = ?', [$cpf3]) === 1, '(E) um único cadastro de talento por CPF, ligado às 3 candidaturas');
    $dup = false;
    try {
        $pdo->prepare("INSERT INTO candidaturas (vaga_id, nome, email, telefone, cpf, cargo_pretendido, experiencia, pdf_path) VALUES (?, 'x', 'x@x.x', '67999990000', ?, 'x', 'x', '')")->execute([$v1, $cpf3]);
    } catch (PDOException $e) {
        $dup = $e->getCode() === '23000';
    }
    $check($dup, '(E) índice duplicado na mesma vaga ⇒ erro 23000 (tratado: HomeController responde 422 amigável; o serviço reutiliza a existente)');
    $srcHome = (string)file_get_contents(BASE_PATH . '/app/controllers/HomeController.php');
    $check(str_contains($srcHome, "catch (PDOException") && str_contains($srcHome, "=== '23000'") && !str_contains($srcHome, 'cpfExists'), '(E) o site público trata o erro de índice duplicado e não usa mais checagem global');
    $srcAll = '';
    foreach (array_merge(glob(APP_PATH . '/*/*.php') ?: [], glob(BASE_PATH . '/assets/*.js') ?: []) as $f) {
        $srcAll .= (string)file_get_contents($f);
    }
    $check(!str_contains($srcAll, 'cpfExists(') && !str_contains($srcAll, 'ADD UNIQUE INDEX uq_candidaturas_cpf'), '(E) nenhuma validação/índice global de CPF restante no código (cpfExists removido; ensure runtime não recria UNIQUE(cpf))');

    // ---- F. coluna paginada ------------------------------------------------------------------------------------------------------------------------
    $cargoNome = (string)$pdo->query("SELECT nome FROM cargos WHERE id = {$cargoId}")->fetchColumn();
    $pagIds = [];
    for ($i = 1; $i <= 55; $i++) {
        $pagIds[$i] = $novoCadastro($cpfDe9($nove(100 + $i)), sprintf('ZZBPT Pag %03d %d', $i, $suffix));
    }
    $pdo->prepare('UPDATE banco_talentos_cadastros SET cargo_atribuido_id = ? WHERE id = ?')->execute([$cargoId, $pagIds[7]]);
    $expirado = $novoCadastro($cpfDe9($nove(200)), 'ZZBPT Pag Vencido ' . $suffix, ['expira_em' => date('Y-m-d H:i:s', time() - 3600)]);
    $indisp = $novoCadastro($cpfDe9($nove(201)), 'ZZBPT Pag Indisp ' . $suffix, ['disponibilidade' => 'indisponivel']);
    $q = 'ZZBPT Pag ';
    $total = $repo->totalKanban(null, $q, true);
    $p1 = $repo->paraKanban(50, null, $q, true, 0);
    $p2 = $repo->paraKanban(50, null, $q, true, 50);
    $check($total === 55 && count($p1) === 50 && count($p2) === 5, '(F) paginação no servidor: total 55 ⇒ página 1 com 50 e página 2 com 5 (vencido e indisponível fora)');
    $check(count(array_unique(array_merge(array_column($p1, 'id'), array_column($p2, 'id')))) === 55, '(F) sem repetição entre páginas');
    $check(count($repo->paraKanban(50, null, 'ZZBPT Pag 007', true)) === 1, '(F) busca por nome');
    $check(in_array($pagIds[7], array_map('intval', array_column($repo->paraKanban(50, null, $cargoNome, true), 'id')), true), '(F) busca por cargo (atribuído pelo RH)');
    $cpfBusca = $cpfDe9($nove(101));
    $check(array_column($repo->paraKanban(50, null, $fmt($cpfBusca), true), 'id') === [$pagIds[1]] && array_column($repo->paraKanban(50, null, $cpfBusca, true), 'id') === [$pagIds[1]], '(F) CPF exato (com ou sem pontuação) encontra um cadastro para Admin/RH');
    $check($repo->paraKanban(50, null, $cpfBusca, false) === [] && $repo->totalKanban(null, $cpfBusca, false) === 0, '(F) sem permissão de ver o CPF, a busca por CPF não retorna nada (nem confirma existência)');
    $check($repo->paraKanban(50, null, substr($cpfBusca, 0, 6), true) === [], '(F) CPF parcial não é busca válida');
    $check(!array_key_exists('cpf', $p1[0]) && !array_key_exists('curriculo_arquivo', $p1[0]), '(F) a coluna não carrega CPF nem currículos');
    $idEmVaga = $pagIds[1];
    $service->aplicar($idEmVaga, null, $vagaA, (int)$stages['triagem-rh'], [], $user);
    $q1 = 'ZZBPT Pag 001 ' . $suffix;
    $semFiltro = array_map('intval', array_column($repo->paraKanban(50, null, $q1, true), 'id'));
    $comFiltro = array_map('intval', array_column($repo->paraKanban(50, $vagaA, $q1, true), 'id'));
    $check(in_array($idEmVaga, $semFiltro, true) && !in_array($idEmVaga, $comFiltro, true) && $repo->totalKanban($vagaA, $q, true) === 54, '(F) após entrar numa vaga o talento continua disponível; no Kanban filtrado por ELA some, e só ele');
    // endpoint JSON
    $_SESSION = ['user' => true, 'user_id' => $user, 'user_role' => 'rh', 'user_name' => 'ZZBPT RH'];
    $_GET = ['q' => $q, 'pagina' => '2'];
    ob_start();
    (new AdminPipelineController())->talentos();
    $o = (string)ob_get_clean();
    $resp = json_decode(substr($o, (int)strpos($o, '{')), true);
    $check(is_array($resp) && $resp['total'] === 55 && $resp['tem_mais'] === false && substr_count($resp['html'], 'data-talento-card') === 5 && $resp['mostrados'] === 55, '(F) endpoint: página 2, contador apresentado/total e fim da lista');
    $check(!preg_match('/\d{3}\.?\d{3}\.?\d{3}-?\d{2}/', $resp['html'] ?? '') && !str_contains($resp['html'] ?? '', '.pdf'), '(F) HTML do endpoint sem CPF e sem currículo');
    $_GET = ['q' => $q, 'pagina' => '1'];
    ob_start();
    (new AdminPipelineController())->talentos();
    $o = (string)ob_get_clean();
    $resp1 = json_decode(substr($o, (int)strpos($o, '{')), true);
    $check($resp1['tem_mais'] === true && $resp1['mostrados'] === 50 && substr_count($resp1['html'], 'data-talento-card') === 50, '(F) endpoint: página 1 com 50, "Carregar mais" disponível');
    $srcCtl = (string)file_get_contents(BASE_PATH . '/app/controllers/AdminPipelineController.php');
    preg_match('/public function talentos\(\): void\s*\{(.*?)\n    \}/s', $srcCtl, $mm);
    $check(str_contains($mm[1] ?? '', "requireRole(['admin', 'rh'])") && str_contains($mm[1] ?? '', 'banco_talentos.visualizar'), '(F) endpoint protegido: papel admin/rh + permissão banco_talentos.visualizar');
    // ---- G. collations diferentes entre banco_talentos_cadastros.cpf e candidaturas.cpf (incidente 1267) ------------------------------------
    $col = $pdo->query("SELECT table_name, collation_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'cpf' AND table_name IN ('candidaturas','banco_talentos_cadastros')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $misto = ($col['candidaturas'] ?? 'a') !== ($col['banco_talentos_cadastros'] ?? 'b');
    if ($misto) {
        $erro1267 = false;
        try {
            $pdo->query('SELECT 1 FROM banco_talentos_cadastros c JOIN candidaturas k ON k.cpf = c.cpf LIMIT 1')->fetchAll();
        } catch (PDOException $e) {
            $erro1267 = str_contains($e->getMessage(), '1267');
        }
        $check($erro1267, '(G) ambiente com collations DIFERENTES (' . ($col['banco_talentos_cadastros'] ?? '?') . ' × ' . ($col['candidaturas'] ?? '?') . '): a comparação ingênua coluna×coluna dispara 1267 — o cenário de produção está reproduzido');
    }
    $semErro = true;
    try {
        $repo->paraKanban(50, $vagaA, '', true);
        $repo->totalKanban($vagaA, 'x', true);
        $repo->paraKanban(50, null, $cpfBusca, true);
        (new BancoTalentosService())->repositorio()->listar([], 1, 10, new DateTimeImmutable(), 30);
        $service->candidaturasDoCpf($cpf3);
    } catch (Throwable $e) {
        $semErro = false;
        fwrite(STDERR, '  ' . $e->getMessage() . "\n");
    }
    $check($semErro, '(G) kanban (com/sem filtro de vaga, busca por CPF), listagem e candidaturas do CPF rodam sem erro de collation');
    // varredura: toda comparação coluna×coluna de cpf entre as duas tabelas precisa de COLLATE explícito nos dois lados
    $ruins = [];
    foreach (array_merge(glob(APP_PATH . '/*/*.php') ?: [], glob(APP_PATH . '/*/*/*.php') ?: []) as $arq) {
        foreach (preg_split('/\R/', (string)file_get_contents($arq)) as $n => $linha) {
            if (preg_match('/\b\w+\.cpf\s*=\s*\w+\.cpf\b/i', $linha) && !str_contains($linha, 'COLLATE')) {
                $ruins[] = basename($arq) . ':' . ($n + 1);
            }
        }
    }
    $check($ruins === [], '(G) nenhuma comparação coluna×coluna de CPF sem COLLATE explícito' . ($ruins ? ' — ' . implode(', ', $ruins) : ''));
} catch (Throwable $e) {
    BancoTalentosProcessoService::$falhaParaTeste = null;
    $falhas[] = get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    fwrite(STDERR, '  [ERRO] ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
} finally {
    BancoTalentosProcessoService::$falhaParaTeste = null;
    ApiController::$corpoParaTeste = null;
    $in = implode(',', array_map('intval', $criados['cad'] ?: [0]));
    $vin = implode(',', array_map('intval', $criados['vagas'] ?: [0]));
    foreach ($pdo->query("SELECT id, pdf_path FROM candidaturas WHERE banco_talentos_id IN ($in) OR vaga_id IN ($vin)")->fetchAll(PDO::FETCH_ASSOC) as $cd) {
        if (preg_match('/^bt-[a-f0-9]{24}\.pdf$/', (string)$cd['pdf_path'])) {
            @unlink($dirRes . DIRECTORY_SEPARATOR . $cd['pdf_path']);
        }
        foreach (['pipeline_movements', 'candidatura_historico', 'candidatura_stage_metadata'] as $t) {
            $pdo->prepare("DELETE FROM {$t} WHERE candidatura_id = ?")->execute([$cd['id']]);
        }
        $pdo->prepare('DELETE FROM candidaturas WHERE id = ?')->execute([$cd['id']]);
    }
    $pdo->exec("DELETE FROM webhook_events WHERE payload_json LIKE '%ZZBPT%'");
    $pdo->exec("DELETE FROM banco_talentos_historico WHERE cadastro_id IN ($in)");
    $pdo->exec("DELETE FROM banco_talentos_cargos_interesse WHERE cadastro_id IN ($in)");
    $pdo->exec("DELETE FROM banco_talentos_cadastros WHERE id IN ($in)");
    foreach ($criados['arquivos'] as $f) {
        @unlink($dirCv . DIRECTORY_SEPARATOR . basename((string)$f));
    }
    $pdo->exec("DELETE FROM vagas WHERE id IN ($vin)");
    if ($criados['solic']) {
        $pdo->exec('DELETE FROM solicitacoes_vaga WHERE id IN (' . implode(',', array_map('intval', $criados['solic'])) . ')');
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
echo "\nBANCO_TALENTOS_TRANSACAO_OK\n";

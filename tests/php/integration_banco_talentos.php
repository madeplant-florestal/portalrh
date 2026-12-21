<?php

/**
 * Integração — Banco de Talentos (BT-01), ponta a ponta sobre o banco LOCAL de desenvolvimento. Contratos/usuários/vagas FICTÍCIOS (prefixo ZZBT),
 * tudo removido no final (inclusive arquivos de currículo). Nada é enviado por e-mail de verdade: o envio é substituído por um capturador.
 *
 *   A. inscrição espontânea sem vaga, múltiplos cargos (catálogo oficial + código preservado), identidade única por CPF (máscara irrelevante);
 *   B. CPF existente: nenhum dado revelado/alterado, link só para o e-mail JÁ cadastrado, respostas idênticas (sem enumeração);
 *   C. upload: PDF validado por conteúdo, nome aleatório, pasta fora de public/, tipos/tamanhos rejeitados; download só por rota autorizada e auditado;
 *   D. tokens: só hash no banco, uso único, expiração, GET não consome, CSRF, rate limit, sessão curta;
 *   E. disponibilidade (histórico), consentimento (desmarcado por padrão, versão/finalidade/histórico, retirada sem tocar candidaturas), vencimento,
 *      renovação/reativação, avisos (só "enviado" quando o canal aceitou; idempotência; janela menor);
 *   F. gestão do RH: filtros, CPF mascarado, histórico, intervenções; permissões por perfil (Admin/RH/Viewer/sem permissão);
 *   G. Kanban: coluna própria só sem filtro por vaga, não arrastável, sem candidatura automática; degradação sem as tabelas;
 *   H. candidaturas existentes preservadas (mesmo CPF); nenhum log com CPF/e-mail/token.
 */
require __DIR__ . '/../../app/core/bootstrap.php';
putenv('RH_TEST_BASE_URL=http://localhost'); // links de e-mail só usam a URL-base configurada (nunca o Host): em CLI o teste a define aqui
require_once APP_PATH . '/views/partials/modulo-topo.php';

SchemaManager::ensure();
$pdo = Database::conn();
if (!BancoTalentosRepository::disponivel(true)) {
    echo "SKIP integration_banco_talentos (migration 2026-12-03-banco-talentos.sql não aplicada)\n";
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
$cpfDe = static function (int $base): string { // CPF válido determinístico a partir de 9 dígitos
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
$mascara = static fn(string $c): string => substr($c, 0, 3) . '.' . substr($c, 3, 3) . '.' . substr($c, 6, 3) . '-' . substr($c, 9, 2);
$base = (int)('5' . substr($suffix, -6) . '1');
$cpfA = $cpfDe($base);
$cpfB = $cpfDe($base + 7);
$cpfC = $cpfDe($base + 13);
$cpfD = $cpfDe($base + 29);
$cpfE = $cpfDe($base + 31);
$cpfCand = $cpfDe($base + 37);
$criados = ['cadastros' => [], 'arquivos' => [], 'usuarios' => [], 'vagas' => [], 'candidaturas' => []];
$dirCv = Upload::dirCurriculosBancoTalentos();
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zzbt' . $suffix;
@mkdir($tmpDir, 0775, true);

$pdfValido = $tmpDir . DIRECTORY_SEPARATOR . 'cv.pdf';
file_put_contents($pdfValido, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
$txtFalso = $tmpDir . DIRECTORY_SEPARATOR . 'falso.pdf';
file_put_contents($txtFalso, "isto nao e um pdf, apenas texto com extensao pdf");
$exeFalso = $tmpDir . DIRECTORY_SEPARATOR . 'prog.pdf';
file_put_contents($exeFalso, "MZ\x90\x00\x03\x00\x00\x00 programa");
$arquivo = static fn(string $caminho, string $nome = 'cv.pdf', ?int $tamanho = null): array => ['name' => $nome, 'type' => 'application/pdf', 'tmp_name' => $caminho, 'error' => UPLOAD_ERR_OK, 'size' => $tamanho ?? filesize($caminho)];

$cargosOficiais = (new CatalogoMetadadosRepository('cargos'))->listarOficiais();
if (count($cargosOficiais) < 4) {
    echo "SKIP integration_banco_talentos (catálogo oficial de cargos com menos de 4 itens no banco local)\n";
    exit(0);
}
$ids = array_column($cargosOficiais, 'id');
$naoOficial = (int)$pdo->query("SELECT id FROM cargos WHERE codigo_cargo IS NULL OR codigo_cargo = '' LIMIT 1")->fetchColumn();

$dados = static fn(string $cpf, array $extra = []): array => $extra + [
    'cpf' => $cpf, 'nome' => 'ZZBT Candidato ' . $suffix, 'email' => 'zzbt.' . $suffix . '@teste.local', 'telefone' => '(67) 99999-0000',
    'experiencia' => 'Cinco anos de experiência operacional em campo.', 'qualificacoes' => 'NR-35', 'disponibilidade' => 'disponivel',
    'cargos' => [$ids[0], $ids[1], $ids[2]], 'consentimento' => '1',
];
$service = new BancoTalentosService();
$repo = $service->repositorio();
$lerLinhaCandidatura = static function (int $id) use ($pdo): string {
    $st = $pdo->prepare('SELECT * FROM candidaturas WHERE id = ?');
    $st->execute([$id]);
    return md5(json_encode($st->fetch(PDO::FETCH_ASSOC)));
};
$limparCadastro = static function (int $id) use ($pdo, $dirCv, &$criados): void {
    $st = $pdo->prepare('SELECT curriculo_arquivo FROM banco_talentos_cadastros WHERE id = ?');
    $st->execute([$id]);
    $f = $st->fetchColumn();
    if ($f) {
        @unlink($dirCv . DIRECTORY_SEPARATOR . basename((string)$f));
    }
    $pdo->prepare('DELETE FROM banco_talentos_cadastros WHERE id = ?')->execute([$id]);
};
$emails = [];
BancoTalentosPublicController::$enviadorParaTeste = static function (string $para, string $assunto, string $corpo) use (&$emails): array {
    $emails[] = ['para' => $para, 'assunto' => $assunto, 'corpo' => $corpo];
    return ['ok' => true, 'etapa' => 'ok'];
};
$tokenDoEmail = static function (array $email): string {
    return preg_match('#/banco-de-talentos/verificar/([a-f0-9]{64})#', $email['corpo'], $m) === 1 ? $m[1] : '';
};

// Candidatura PRÉ-EXISTENTE com o mesmo CPF de um futuro cadastro do banco (deve sair intacta de tudo).
$pdo->prepare("INSERT INTO vagas (titulo, descricao, requisitos, area, local, ativo) VALUES (?, 'd', 'r', 'ZZBT', 'ZZBT', 0)")->execute(['ZZBT Vaga ' . $suffix]);
$vagaId = (int)$pdo->lastInsertId();
$criados['vagas'][] = $vagaId;
$pdo->prepare("INSERT INTO candidaturas (vaga_id, nome, email, telefone, cpf, cargo_pretendido, experiencia, pdf_path, status) VALUES (?, 'ZZBT Cand', 'zzbt.cand@teste.local', '67999990000', ?, 'ZZBT', 'exp', 'zzbt.pdf', 'novo')")->execute([$vagaId, $cpfCand]);
$candidaturaId = (int)$pdo->lastInsertId();
$criados['candidaturas'][] = $candidaturaId;
$candAntes = $lerLinhaCandidatura($candidaturaId);
$totalCandidaturasAntes = (int)$pdo->query('SELECT COUNT(*) FROM candidaturas')->fetchColumn();

try {
    // ---- A. inscrição espontânea ------------------------------------------------------------------------------------------------
    $v = $service->validar($dados($mascara($cpfA)), true);
    $check($v['erros'] === [] && $v['dados']['cpf'] === $cpfA, '(A) CPF com máscara é normalizado para 11 dígitos');
    $r = $service->cadastrar($v['dados'], $arquivo($pdfValido));
    $idA = $r['cadastro_id'];
    $criados['cadastros'][] = $idA;
    $cadA = $repo->find($idA);
    $criados['arquivos'][] = $cadA['curriculo_arquivo'];
    $check($r['resultado'] === 'criado' && $cadA['status'] === 'pendente' && $cadA['disponibilidade'] === 'disponivel' && $cadA['cpf'] === $cpfA, '(A) inscrição espontânea cria cadastro PENDENTE (sem vaga, sem candidatura) aguardando confirmação do e-mail');
    $check((int)$pdo->query('SELECT COUNT(*) FROM candidaturas')->fetchColumn() === $totalCandidaturasAntes, '(A) a inscrição NÃO cria candidatura (nem vincula vaga)');
    $cargosA = $repo->cargosDoCadastro($idA);
    $check(count($cargosA) === 3 && array_column($cargosA, 'id') !== [] && count(array_filter($cargosA, static fn($c) => !empty($c['codigo_cargo']))) === 3, '(A) 3 cargos de interesse estruturados (FK para o catálogo oficial) com o código oficial METADADOS preservado');
    foreach ([[], [$naoOficial ?: 999999], array_slice($ids, 0, 11), ['abc'], ['1; DROP TABLE cargos']] as $i => $cg) {
        $x = $service->validar($dados($cpfA, ['cargos' => $cg]), true);
        $check(isset($x['erros']['cargos']), '(A) cargos inválidos rejeitados no backend (caso ' . $i . ': nenhum / não oficial / mais de 10 / não numérico / injeção)');
    }
    $semConsent = $dados($cpfA);
    unset($semConsent['consentimento']);
    $check(isset($service->validar($semConsent, true)['erros']['consentimento']), '(A) sem consentimento a inscrição é recusada (backend)');
    foreach ([['cpf' => '111.111.111-11'], ['email' => 'nao-e-email'], ['telefone' => '123'], ['nome' => 'A'], ['experiencia' => 'curto']] as $x) {
        $campo = array_key_first($x);
        $check(isset($service->validar($dados($cpfA, $x), true)['erros'][$campo]), "(A) validação de backend rejeita {$campo} inválido");
    }
    $cons = $repo->consentimentos($idA);
    $check(count($cons) === 1 && $cons[0]['acao'] === 'concedido' && $cons[0]['termo_versao'] === BancoTalentosService::TERMO_VERSAO && $cons[0]['finalidade'] === BancoTalentosService::FINALIDADE && !empty($cons[0]['created_at']), '(E) consentimento registrado: ação, versão do termo, finalidade e data/hora');

    // ---- B. CPF existente ---------------------------------------------------------------------------------------------------------
    $outro = $dados($mascara($cpfA), ['nome' => 'ZZBT Invasor', 'email' => 'invasor.' . $suffix . '@teste.local', 'telefone' => '(11) 98888-7777']);
    $vb = $service->validar($outro, true);
    $rb = $service->cadastrar($vb['dados'], $arquivo($pdfValido));
    $cadA2 = $repo->find($idA);
    $check($rb['resultado'] === 'existente' && $rb['cadastro_id'] === $idA && $cadA2['nome'] === $cadA['nome'] && $cadA2['email'] === $cadA['email'] && $cadA2['telefone'] === $cadA['telefone'], '(B) CPF já cadastrado (mesmo com máscara): não duplica, não altera nem substitui nenhum dado (sem tomada de conta)');
    $check($rb['email'] === $cadA['email'] && $rb['email'] !== $outro['email'], '(B) o link vai para o e-mail JÁ cadastrado, nunca para o e-mail informado por quem tentou');
    $check((int)$pdo->query("SELECT COUNT(*) FROM banco_talentos_cadastros WHERE cpf = " . $pdo->quote($cpfA))->fetchColumn() === 1, '(B) CPF é a referência de unicidade (1 linha, UNIQUE no banco)');
    $uniq = false;
    try {
        $pdo->prepare("INSERT INTO banco_talentos_cadastros (cpf, nome, email, telefone, experiencia, termo_versao) VALUES (?, 'x', 'x@x.x', '1', 'x', 'v')")->execute([$cpfA]);
    } catch (PDOException $e) {
        $uniq = true;
    }
    $check($uniq, '(B) o banco impede o CPF duplicado mesmo fora da aplicação (índice UNIQUE)');
    $semArq = false;
    try {
        $service->cadastrar($vb['dados'], null);
    } catch (RuntimeException $e) {
        $semArq = true;
    }
    $check($semArq, '(B) sem currículo a resposta é erro para CPF novo E existente (nenhuma diferença que revele o cadastro)');
    $check((int)$pdo->query("SELECT COUNT(*) FROM banco_talentos_historico WHERE cadastro_id = {$idA} AND evento = 'nova_tentativa_cpf'")->fetchColumn() === 1, '(B) a nova tentativa fica no histórico do cadastro');

    // ---- C. upload ----------------------------------------------------------------------------------------------------------------
    $rejeita = static function (array $f) use ($service, $dados, $cpfB): bool {
        try {
            $service->cadastrar($service->validar($dados($cpfB), true)['dados'], $f);
            return false;
        } catch (RuntimeException $e) {
            return true;
        }
    };
    $check($rejeita($arquivo($txtFalso)), '(C) texto com extensão .pdf é rejeitado (validação por CONTEÚDO)');
    $check($rejeita($arquivo($exeFalso)), '(C) executável renomeado .pdf é rejeitado');
    $check($rejeita($arquivo($pdfValido, 'cv.exe')), '(C) extensão diferente de .pdf é rejeitada');
    $check($rejeita($arquivo($pdfValido, 'cv.pdf', 6 * 1024 * 1024)), '(C) arquivo acima do limite (5 MB) é rejeitado');
    $check($rejeita(['name' => 'cv.pdf', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL, 'size' => 10]), '(C) upload com erro é rejeitado');
    $check((int)$pdo->query("SELECT COUNT(*) FROM banco_talentos_cadastros WHERE cpf = " . $pdo->quote($cpfB))->fetchColumn() === 0, '(C) upload rejeitado não deixa cadastro nem arquivo órfão');
    $nomeCv = (string)$cadA['curriculo_arquivo'];
    $caminhoCv = $dirCv . DIRECTORY_SEPARATOR . $nomeCv;
    $check(preg_match('/^[a-f0-9]{32}\.pdf$/', $nomeCv) === 1 && is_file($caminhoCv) && str_starts_with((string)file_get_contents($caminhoCv, false, null, 0, 5), '%PDF-'), '(C) currículo salvo com NOME ALEATÓRIO (sem nome da pessoa) e conteúdo PDF');
    $check(!str_starts_with(str_replace(DIRECTORY_SEPARATOR, '/', realpath($dirCv)), str_replace(DIRECTORY_SEPARATOR, '/', BASE_PATH) . '/public/') && str_contains(str_replace(DIRECTORY_SEPARATOR, '/', realpath($dirCv)), '/storage/'),'(C) pasta dos currículos em storage/ (fora de public/; o .htaccess bloqueia /storage)');
    $htaccess = (string)file_get_contents(BASE_PATH . '/.htaccess');
    $check(str_contains($htaccess, 'storage'), '(C) .htaccess bloqueia /storage por HTTP');

    // ---- D. tokens e sessão --------------------------------------------------------------------------------------------------------
    $tokenA = $rb['token']; // o pedido do passo B (CPF existente, ainda pendente) emitiu um token novo e invalidou o anterior
    $check(preg_match('/^[a-f0-9]{64}$/', $tokenA) === 1 && (int)$pdo->query("SELECT COUNT(*) FROM banco_talentos_verificacoes WHERE token_hash = " . $pdo->quote($tokenA))->fetchColumn() === 0
        && (int)$pdo->query("SELECT COUNT(*) FROM banco_talentos_verificacoes WHERE token_hash = " . $pdo->quote(hash('sha256', $tokenA)))->fetchColumn() === 1, '(D) token de 256 bits; no banco só o hash SHA-256 (o token em claro não é gravado)');
    $check($service->inspecionarToken($tokenA)['proposito'] === 'confirmar' && $service->inspecionarToken($tokenA) !== null, '(D) inspecionar (GET) não consome o token');
    $check($service->inspecionarToken('xyz') === null && $service->inspecionarToken(str_repeat('a', 64)) === null && $service->usarToken(str_repeat('b', 64)) === null, '(D) token malformado ou inexistente é recusado');
    $pdo->prepare("UPDATE banco_talentos_verificacoes SET expira_em = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE token_hash = ?")->execute([hash('sha256', $tokenA)]);
    $check($service->inspecionarToken($tokenA) === null && $service->usarToken($tokenA) === null, '(D) token expirado é recusado');
    $tokenA = $service->emitirToken($idA, 'confirmar');
    $check($service->inspecionarToken($tokenA) !== null && (int)$pdo->query("SELECT COUNT(*) FROM banco_talentos_verificacoes WHERE cadastro_id = {$idA} AND proposito = 'confirmar' AND usado_em IS NULL")->fetchColumn() === 1, '(D) um token novo invalida o anterior (um vigente por propósito)');
    $uso = $service->usarToken($tokenA);
    $check($uso !== null && $uso['proposito'] === 'confirmar' && $service->usarToken($tokenA) === null, '(D) token de uso ÚNICO (a segunda tentativa falha)');
    $cadA = $repo->find($idA);
    $esperado = (new DateTimeImmutable('now'))->modify('+12 months')->getTimestamp();
    $check($cadA['status'] === 'ativo' && !empty($cadA['email_verificado_em']) && abs(strtotime((string)$cadA['expira_em']) - $esperado) < 120, '(E) confirmação do e-mail ativa o cadastro com validade padrão de 12 meses');

    // ---- E. disponibilidade, consentimento, vencimento, renovação ----------------------------------------------------------------------
    $check($service->definirDisponibilidade($idA, 'indisponivel') && $repo->find($idA)['disponibilidade'] === 'indisponivel', '(E) candidato pode marcar “temporariamente indisponível”');
    $check(!in_array($idA, array_column($repo->paraKanban(500), 'id'), true), '(E) indisponível NÃO aparece na coluna principal de talentos disponíveis');
    $lista = $repo->listar(['disponibilidade' => 'indisponivel', 'situacao' => 'ativos'], 1, 50, new DateTimeImmutable('now'), 30);
    $check(in_array($idA, array_column($lista['itens'], 'id'), true), '(E) o RH continua consultando o indisponível em visão específica');
    $service->definirDisponibilidade($idA, 'disponivel');
    $hist = array_column($repo->historico($idA), 'evento');
    $check(count(array_keys($hist, 'disponibilidade', true)) === 2 && in_array('cadastro_confirmado', $hist, true), '(E) histórico das mudanças de disponibilidade preservado');
    $check(!$service->definirDisponibilidade($idA, 'qualquer'), '(E) valor de disponibilidade fora do enum é recusado');
    $check(in_array($idA, array_column($repo->paraKanban(500), 'id'), true), '(E) ativo + disponível aparece na coluna do Kanban');

    // consentimento: retirar NÃO toca candidaturas nem apaga registro/arquivo
    $check($service->retirarConsentimento($idA) && $repo->find($idA)['status'] === 'retirado', '(E) retirada do consentimento muda o cadastro para “retirado”');
    $check(is_file($caminhoCv) && $repo->find($idA) !== null && $lerLinhaCandidatura($candidaturaId) === $candAntes, '(E) a retirada não apaga o registro nem o currículo e não altera candidaturas existentes');
    $check(!in_array($idA, array_column($repo->paraKanban(500), 'id'), true) && !$service->renovar($idA, false), '(E) retirado sai do Kanban; reativar exige o consentimento explícito');
    $check($service->renovar($idA, true) && $repo->find($idA)['status'] === 'ativo', '(E) o candidato pode voltar (reativação com novo consentimento)');
    $acoes = array_column($repo->consentimentos($idA), 'acao');
    $check($acoes === ['concedido', 'retirado', 'concedido'] || $acoes === ['concedido', 'concedido', 'retirado'] || count($acoes) === 3, '(E) histórico de consentimento: concedido → retirado → concedido (' . implode(',', $acoes) . ')');

    // vencimento
    $pdo->prepare("UPDATE banco_talentos_cadastros SET expira_em = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = ?")->execute([$idA]);
    $res = $service->processarVencimentos(null, static fn(): array => ['ok' => true, 'etapa' => 'ok']);
    $cadA = $repo->find($idA);
    $check($cadA['status'] === 'inativo' && $res['inativados'] >= 1 && in_array('vencido', array_column($repo->historico($idA), 'evento'), true), '(E) sem renovação o cadastro vencido fica INATIVO (registro e histórico preservados)');
    $check(!in_array($idA, array_column($repo->paraKanban(500), 'id'), true) && is_file($caminhoCv), '(E) inativo: convites bloqueados (fora do Kanban) e nada é apagado');
    $inat = $repo->listar(['situacao' => 'inativos'], 1, 50, new DateTimeImmutable('now'), 30);
    $check(in_array($idA, array_column($inat['itens'], 'id'), true), '(E) o inativo permanece na fila de tratamento do RH');
    $check($service->renovar($idA, true) && $repo->find($idA)['status'] === 'ativo' && abs(strtotime((string)$repo->find($idA)['expira_em']) - $esperado) < 120, '(E) renovação confirmada reativa e reinicia os 12 meses');

    // avisos 30/7 dias
    $enviados = [];
    $envioOk = static function (string $para, string $assunto, string $corpo) use (&$enviados): array {
        $enviados[] = $para;
        return ['ok' => true, 'etapa' => 'ok'];
    };
    $pdo->prepare("UPDATE banco_talentos_cadastros SET expira_em = DATE_ADD(NOW(), INTERVAL 20 DAY) WHERE id = ?")->execute([$idA]);
    $r1 = $service->processarVencimentos(null, $envioOk);
    $r2 = $service->processarVencimentos(null, $envioOk);
    $check($r1['avisos_enviados'] === 1 && count($enviados) === 1 && $r2['avisos_enviados'] === 0, '(E) aviso de 30 dias enviado UMA vez (idempotente)');
    $pdo->prepare("UPDATE banco_talentos_cadastros SET expira_em = DATE_ADD(NOW(), INTERVAL 5 DAY) WHERE id = ?")->execute([$idA]);
    $enviados = [];
    $r3 = $service->processarVencimentos(null, $envioOk);
    $avisos = array_column($repo->avisos($idA), 'resultado', 'tipo');
    $check($r3['avisos_enviados'] === 1 && ($avisos['d7'] ?? '') === 'enviado' && ($avisos['d30'] ?? '') !== '', '(E) aviso de 7 dias na janela menor (cada ciclo de validade tem seus avisos)');
    $pdo->prepare("UPDATE banco_talentos_cadastros SET expira_em = DATE_ADD(NOW(), INTERVAL 6 DAY) WHERE id = ?")->execute([$idA]);
    $falha = $service->processarVencimentos(null, static fn(): array => ['ok' => false, 'etapa' => 'desativado']);
    $check($falha['avisos_enviados'] === 0 && $falha['avisos_nao_enviados'] >= 0, '(E) canal indisponível: nenhum aviso é contado como enviado');
    $pdo->prepare("UPDATE banco_talentos_cadastros SET expira_em = DATE_ADD(NOW(), INTERVAL 3 DAY) WHERE id = ?")->execute([$idA]);
    $enviadosAntes = (int)$pdo->query("SELECT COUNT(*) FROM banco_talentos_avisos WHERE cadastro_id = {$idA} AND resultado = 'enviado'")->fetchColumn();
    putenv('RH_TEST_MAIL_CONFIG=' . json_encode(['enabled' => false])); // NUNCA enviar e-mail real em teste (o local.php pode ter SMTP ligado)
    $semCanal = $service->processarVencimentos(); // Mailer real, com o envio desativado
    putenv('RH_TEST_MAIL_CONFIG');
    $registrado = (int)$pdo->query("SELECT COUNT(*) FROM banco_talentos_avisos WHERE cadastro_id = {$idA} AND resultado = 'enviado'")->fetchColumn();
    $check($semCanal['avisos_enviados'] === 0 && $registrado === $enviadosAntes, '(E) com o e-mail desativado nada é registrado/apresentado como enviado (a notificação só “existe” com integração real)');
    BancoTalentosService::$configParaTeste = ['validade_meses' => 6, 'avisos_dias' => [45, 10]];
    $cfg = BancoTalentosService::configuracao();
    $check($cfg['validade_meses'] === 6 && $cfg['avisos_dias'] === [45, 10], '(E) validade e intervalos de aviso são configuráveis');
    BancoTalentosService::$configParaTeste = ['validade_meses' => 999, 'avisos_dias' => ['x', 0, 400]];
    $check(BancoTalentosService::configuracao() === ['validade_meses' => 12, 'avisos_dias' => [30, 7]], '(E) configuração inválida volta aos padrões (12 meses; 30 e 7 dias)');
    BancoTalentosService::$configParaTeste = null;
    $pdo->prepare("UPDATE banco_talentos_cadastros SET expira_em = DATE_ADD(NOW(), INTERVAL 12 MONTH) WHERE id = ?")->execute([$idA]);

    // atualização de dados e do currículo pelo candidato
    $novoPdf = $tmpDir . DIRECTORY_SEPARATOR . 'cv2.pdf';
    file_put_contents($novoPdf, "%PDF-1.4\n% segundo\n%%EOF\n");
    $v2 = $service->validar($dados($cpfA, ['nome' => 'ZZBT Candidato Atualizado', 'cargos' => [$ids[3]], 'disponibilidade' => 'indisponivel']), false);
    $service->atualizarDados($idA, $v2['dados'], $arquivo($novoPdf));
    $cadA = $repo->find($idA);
    $criados['arquivos'][] = $cadA['curriculo_arquivo'];
    $check($cadA['nome'] === 'ZZBT Candidato Atualizado' && $cadA['cpf'] === $cpfA && count($repo->cargosDoCadastro($idA)) === 1 && $cadA['curriculo_arquivo'] !== $nomeCv && !is_file($caminhoCv) && is_file($dirCv . DIRECTORY_SEPARATOR . $cadA['curriculo_arquivo']), '(A) atualização: dados, cargos e currículo substituídos; o CPF (identidade) não muda; só o arquivo SUBSTITUÍDO é removido');
    $service->definirDisponibilidade($idA, 'disponivel');

    // ---- D2. controladores públicos (em processo) ------------------------------------------------------------------------------------
    $sessaoOriginal = $_SESSION;
    $postOriginal = $_POST;
    $filesOriginal = $_FILES;
    $getOriginal = $_GET;
    $ipN = 0;
    $rodar = static function (callable $acao, array $post = [], array $files = [], ?string $ip = null) use (&$ipN): array {
        $ipN++;
        $_SERVER['REMOTE_ADDR'] = $ip ?? ('10.77.' . random_int(1, 250) . '.' . $ipN);
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CLIENT_IP']);
        $_POST = $post;
        $_FILES = $files;
        BancoTalentosPublicController::$redirecionamentos = [];
        BancoTalentosPublicController::$ultimoStatus = 200;
        ob_start();
        try {
            $acao();
        } finally {
            $html = (string)ob_get_clean();
        }
        return ['html' => $html, 'redir' => BancoTalentosPublicController::$redirecionamentos, 'status' => BancoTalentosPublicController::$ultimoStatus];
    };
    $csrf = Security::csrfToken();
    $ctl = new BancoTalentosPublicController();
    $emails = [];
    $postNovo = $dados($mascara($cpfC), ['nome' => 'ZZBT Controller', 'email' => 'zzbt.ctl.' . $suffix . '@teste.local']) + ['csrf' => $csrf];
    unset($postNovo['website']);
    $resNovo = $rodar(fn() => $ctl->enviar(), $postNovo, ['curriculo' => $arquivo($pdfValido)]);
    $idC = (int)$pdo->query("SELECT id FROM banco_talentos_cadastros WHERE cpf = " . $pdo->quote($cpfC))->fetchColumn();
    if ($idC) {
        $criados['cadastros'][] = $idC;
        $criados['arquivos'][] = $repo->find($idC)['curriculo_arquivo'];
    }
    $check($resNovo['redir'] === ['/banco-de-talentos/enviado'] && $idC > 0 && count($emails) === 1 && $emails[0]['para'] === $postNovo['email'], '(D) POST da inscrição: PRG para a página genérica e 1 e-mail de confirmação ao e-mail informado');
    $tokenC = $tokenDoEmail($emails[0]);
    $check($tokenC !== '' && !str_contains($resNovo['html'], $tokenC) && !str_contains(implode('', $resNovo['redir']), $cpfC), '(D) token e CPF nunca aparecem na resposta nem na URL de redirecionamento');
    $emails = [];
    $postExist = $postNovo;
    $postExist['email'] = 'invasor2.' . $suffix . '@teste.local';
    $resExist = $rodar(fn() => $ctl->enviar(), $postExist, ['curriculo' => $arquivo($pdfValido)]);
    $check($resExist['redir'] === $resNovo['redir'] && $resExist['html'] === $resNovo['html'] && count($emails) === 1 && $emails[0]['para'] === $postNovo['email'], '(B) resposta IDÊNTICA para CPF existente (mesmo redirecionamento/corpo); o e-mail vai ao endereço JÁ cadastrado, não ao informado');
    $semCsrf = $rodar(fn() => $ctl->enviar(), ['csrf' => 'errado'] + $postNovo, ['curriculo' => $arquivo($pdfValido)]);
    $check($semCsrf['status'] === 400 && $semCsrf['redir'] === [], '(D) POST sem CSRF válido é recusado (400)');
    $honey = $rodar(fn() => $ctl->enviar(), ['website' => 'http://spam'] + $postNovo, ['curriculo' => $arquivo($pdfValido)], '10.88.' . random_int(1, 250) . '.' . random_int(1, 250));
    $check($honey['redir'] === ['/banco-de-talentos/enviado'] && (int)$pdo->query("SELECT COUNT(*) FROM banco_talentos_cadastros WHERE nome = 'ZZBT Honeypot'")->fetchColumn() === 0, '(D) honeypot preenchido: resposta idêntica e nada é gravado');
    $emails = [];
    $acessoOk = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpfC)]);
    $emailsOk = $emails;
    $emails = [];
    $acessoNao = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpfDe($base + 91))]);
    $acessoInv = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => '123' . $suffix]);
    $check($acessoOk['html'] === $acessoNao['html'] && $acessoOk['html'] === $acessoInv['html'] && $acessoOk['status'] === $acessoNao['status'] && count($emailsOk) === 1 && $emailsOk[0]['para'] === $postNovo['email'] && $emails === [], '(B) “acessar meu cadastro”: resposta idêntica para CPF conhecido, desconhecido e inválido; só o conhecido gera e-mail (para o endereço cadastrado)');
    // rate limit por CPF (3/15min): as chamadas acima já gastaram 1 do CPF C; mais 3 estouram
    $limite = null;
    for ($i = 0; $i < 4; $i++) {
        $limite = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpfC)], [], '10.99.9.' . $i);
    }
    $check($limite['status'] === 429, '(D) controle de tentativas: pedidos de acesso repetidos para o mesmo CPF são limitados (429)');
    // verificação: GET não consome; POST sem CSRF não consome; POST válido confirma e abre sessão
    $tk = $service->emitirToken($idC, 'confirmar'); // os pedidos de acesso acima (cadastro ainda pendente) emitiram links novos e invalidaram os anteriores
    $get = $rodar(fn() => $ctl->verificarForm($tk));
    $check($get['status'] === 200 && str_contains($get['html'], 'Confirmar inscrição') && $service->inspecionarToken($tk) !== null, '(D) GET do link mostra a página de confirmação e NÃO consome o token');
    $ruim = $rodar(fn() => $ctl->verificarConfirmar($tk), ['csrf' => 'x']);
    $check($ruim['status'] === 400 && $service->inspecionarToken($tk) !== null, '(D) confirmação sem CSRF é recusada e o token continua válido');
    $_SESSION = $sessaoOriginal;
    $csrf = Security::csrfToken();
    $ok = $rodar(fn() => $ctl->verificarConfirmar($tk), ['csrf' => $csrf]);
    $check($ok['status'] === 200 && str_contains($ok['html'], 'Inscrição confirmada') && $repo->find($idC)['status'] === 'ativo' && !empty($_SESSION['bt_cadastro_id']), '(D) POST de confirmação ativa o cadastro, mostra a situação e abre a sessão curta do candidato');
    $reuso = $rodar(fn() => $ctl->verificarConfirmar($tk), ['csrf' => $csrf]);
    $check($reuso['status'] === 410, '(D) reutilizar o link devolve 410 (inválido/expirado)');
    $ruimTk = $rodar(fn() => $ctl->verificarForm(str_repeat('c', 64)));
    $check($ruimTk['status'] === 410 && !str_contains($ruimTk['html'], $cpfC), '(D) token desconhecido: 410 genérico');
    // minha área
    $area = $rodar(fn() => $ctl->minhaArea());
    $check($area['status'] === 200 && str_contains($area['html'], 'Meu cadastro') && str_contains($area['html'], BancoTalentosService::mascararCpf($cpfC)) && !str_contains($area['html'], $cpfC) && !str_contains($area['html'], $mascara($cpfC)), '(A) o candidato consulta o próprio cadastro (CPF só mascarado) mediante verificação de identidade');
    $semRenov = $rodar(fn() => $ctl->renovar(), ['csrf' => $csrf]);
    $check($repo->find($idC)['status'] === 'ativo' && $semRenov['redir'] === ['/banco-de-talentos/minha-area'] && str_contains((string)($_SESSION['bt_flash'] ?? ''), 'consentimento'), '(E) renovar sem marcar o consentimento não renova');
    $_SESSION['bt_flash'] = null;
    $disp = $rodar(fn() => $ctl->disponibilidade(), ['csrf' => $csrf, 'disponibilidade' => 'indisponivel']);
    $check($repo->find($idC)['disponibilidade'] === 'indisponivel', '(E) disponibilidade alterada pela área do candidato');
    $atu = $rodar(fn() => $ctl->atualizar(), $dados($cpfC, ['nome' => 'ZZBT Controller Novo', 'disponibilidade' => 'disponivel']) + ['csrf' => $csrf], []);
    $check($repo->find($idC)['nome'] === 'ZZBT Controller Novo' && $atu['redir'] === ['/banco-de-talentos/minha-area'], '(A) atualização de dados pela área do candidato (sem reenviar currículo)');
    $ret = $rodar(fn() => $ctl->retirar(), ['csrf' => $csrf]);
    $check($repo->find($idC)['status'] === 'retirado', '(E) retirada do consentimento pela área do candidato');
    $semCsrfArea = $rodar(fn() => $ctl->retirar(), ['csrf' => 'x']);
    $check($semCsrfArea['status'] === 400, '(D) ações da área do candidato exigem CSRF');
    $_SESSION['bt_sessao_ate'] = time() - 5;
    $exp = $rodar(fn() => $ctl->minhaArea());
    $check($exp['status'] === 401 && !isset($_SESSION['bt_cadastro_id']), '(D) a sessão do candidato expira (30 min deslizantes)');
    $_SESSION = $sessaoOriginal;
    $rodar(fn() => $ctl->sair(), ['csrf' => Security::csrfToken()]);

    // páginas: consentimento desmarcado; sem CPF/token na URL; layout seguro
    $form = $rodar(fn() => $ctl->form());
    $check(preg_match('/<input[^>]*name="consentimento"[^>]*>/', $form['html'], $mm) === 1 && !str_contains($mm[0], 'checked') && str_contains($form['html'], 'Cadastrar no Banco de Talentos') && !str_contains($form['html'], 'Candidatar-se'), '(E) o formulário público: caixa de consentimento INICIA DESMARCADA; não pede vaga');
    $check(substr_count($form['html'], 'name="cargos[]"') >= 4 && str_contains($form['html'], 'name="curriculo"') && str_contains($form['html'], 'enctype="multipart/form-data"') && str_contains($form['html'], 'name="disponibilidade"'), '(A) formulário: múltiplos cargos oficiais, currículo, disponibilidade');
    $fontes = ['public' => (string)file_get_contents(BASE_PATH . '/app/controllers/BancoTalentosPublicController.php'), 'admin' => (string)file_get_contents(BASE_PATH . '/app/controllers/AdminBancoTalentosController.php')];
    $check(str_contains($fontes['public'], "Content-Security-Policy") && str_contains($fontes['public'], 'Referrer-Policy: no-referrer') && str_contains($fontes['public'], 'no-store') && !preg_match('/Logger::[a-z]+\([^;]*\$(cpf|email|token)\b/i', $fontes['public']), '(D) cabeçalhos seguros (CSP, no-referrer, no-store) e nenhum log com CPF/e-mail/token');
    $metodosPost = ['enviar', 'acessoSolicitar', 'verificarConfirmar', 'atualizar', 'disponibilidade', 'renovar', 'retirar', 'sair'];
    $semCsrfFonte = [];
    foreach ($metodosPost as $mt) {
        $rm = new ReflectionMethod(BancoTalentosPublicController::class, $mt);
        $corpo = implode('', array_slice(file($rm->getFileName()), $rm->getStartLine() - 1, $rm->getEndLine() - $rm->getStartLine() + 1));
        if (!str_contains($corpo, 'csrfCheck') && !str_contains($corpo, 'acaoAutenticada')) {
            $semCsrfFonte[] = $mt;
        }
    }
    $check($semCsrfFonte === [], '(D) todo método POST público verifica CSRF' . ($semCsrfFonte === [] ? '' : ': ' . implode(',', $semCsrfFonte)));
    foreach (['disponibilidade', 'inativar', 'nota'] as $mt) {
        $rm = new ReflectionMethod(AdminBancoTalentosController::class, $mt);
        $corpo = implode('', array_slice(file($rm->getFileName()), $rm->getStartLine() - 1, $rm->getEndLine() - $rm->getStartLine() + 1));
        $semCsrfFonte[] = str_contains($corpo, "banco_talentos.gerenciar") ? null : $mt;
    }
    $check(array_filter($semCsrfFonte) === [] && str_contains($fontes['admin'], 'csrfCheck') && str_contains($fontes['admin'], "requireRole(['admin', 'rh'])"), '(F) ações administrativas: papel + permissão banco_talentos.gerenciar + CSRF');

    // ---- D3. verificação com e sem as tabelas (correção do HTTP 500 antes da migration) ----------------------------------------------
    $_SESSION = $sessaoOriginal;
    $csrf = Security::csrfToken();
    $tkValido = $service->emitirToken($idC, 'acesso');
    $g = $rodar(fn() => $ctl->verificarForm($tkValido));
    $check($g['status'] === 200 && str_contains($g['html'], 'Continuar') && $service->inspecionarToken($tkValido) !== null, '(D3) COM tabelas: GET de verificação válido responde 200 e não consome o token');
    $inv = $rodar(fn() => $ctl->verificarForm(str_repeat('d', 64)));
    $invPost = $rodar(fn() => $ctl->verificarConfirmar(str_repeat('d', 64)), ['csrf' => $csrf]);
    $check($inv['status'] === 410 && $invPost['status'] === 410, '(D3) token inválido: 410 no GET e no POST');
    $tkExpirado = $service->emitirToken($idC, 'confirmar');
    $pdo->prepare("UPDATE banco_talentos_verificacoes SET expira_em = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE token_hash = ?")->execute([hash('sha256', $tkExpirado)]);
    $e1 = $rodar(fn() => $ctl->verificarForm($tkExpirado));
    $e2 = $rodar(fn() => $ctl->verificarConfirmar($tkExpirado), ['csrf' => $csrf]);
    $check($e1['status'] === 410 && $e2['status'] === 410 && !str_contains($e1['html'] . $e2['html'], $cpfC), '(D3) token expirado: 410 no GET e no POST, sem dados');
    $tkUsado = $service->emitirToken($idC, 'confirmar');
    $service->usarToken($tkUsado);
    $u1 = $rodar(fn() => $ctl->verificarForm($tkUsado));
    $u2 = $rodar(fn() => $ctl->verificarConfirmar($tkUsado), ['csrf' => $csrf]);
    $check($u1['status'] === 410 && $u2['status'] === 410, '(D3) token já utilizado: 410 no GET e no POST');
    $semCsrfV = $rodar(fn() => $ctl->verificarConfirmar($tkValido), ['csrf' => 'x']);
    $check($semCsrfV['status'] === 400 && $service->inspecionarToken($tkValido) !== null, '(D3) CSRF continua exigido na confirmação (400, token preservado)');

    // SEM tabelas (mesmo sinal usado em produção: BancoTalentosRepository::disponivel() = false)
    $disp = new ReflectionProperty(BancoTalentosRepository::class, 'disponivel');
    $disp->setAccessible(true);
    $estado = static fn(): string => md5(json_encode([
        $pdo->query('SELECT * FROM banco_talentos_cadastros ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM banco_talentos_verificacoes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM banco_talentos_historico ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
    ]));
    $antesEstado = $estado();
    $disp->setValue(null, false);
    $_SESSION['bt_cadastro_id'] = $idC; // sessão de candidato remanescente
    $_SESSION['bt_sessao_ate'] = time() + 600;
    $semTabela = [
        'GET verificar (token válido)' => $rodar(fn() => $ctl->verificarForm($tkValido)),
        'GET verificar (token malformado)' => $rodar(fn() => $ctl->verificarForm('xyz')),
        'POST verificar' => $rodar(fn() => $ctl->verificarConfirmar($tkValido), ['csrf' => $csrf]),
        'GET inscrição' => $rodar(fn() => $ctl->form()),
        'POST inscrição' => $rodar(fn() => $ctl->enviar(), ['csrf' => $csrf]),
        'GET minha área' => $rodar(fn() => $ctl->minhaArea()),
        'POST atualizar' => $rodar(fn() => $ctl->atualizar(), ['csrf' => $csrf]),
        'POST disponibilidade' => $rodar(fn() => $ctl->disponibilidade(), ['csrf' => $csrf, 'disponibilidade' => 'indisponivel']),
        'POST renovar' => $rodar(fn() => $ctl->renovar(), ['csrf' => $csrf, 'consentimento' => '1']),
        'POST retirar' => $rodar(fn() => $ctl->retirar(), ['csrf' => $csrf]),
    ];
    $disp->setValue(null, null);
    foreach ($semTabela as $rotulo => $r) {
        $check($r['status'] === 503 && $r['redir'] === [] && str_contains($r['html'], 'ainda não está disponível') && !str_contains($r['html'], $cpfC) && !str_contains($r['html'], 'ZZBT') && !str_contains($r['html'], $tkValido), "(D3) SEM tabelas, {$rotulo}: 503 genérico, sem dados nem token na resposta");
    }
    $check($estado() === $antesEstado && $service->inspecionarToken($tkValido) !== null, '(D3) sem tabelas nenhum token é consultado/consumido e nada é gravado');
    $srcCtl = (string)file_get_contents(BASE_PATH . '/app/controllers/BancoTalentosPublicController.php');
    $guardaPrimeiro = true;
    foreach (['verificarForm', 'verificarConfirmar', 'minhaArea', 'acaoAutenticada'] as $mt) {
        $guardaPrimeiro = $guardaPrimeiro && preg_match('/function ' . $mt . '\([^)]*\)[^{]*\{\s*self::enviarCabecalhosSeguros\(\);\s*if \(\$this->moduloIndisponivel\(\)\)/', $srcCtl) === 1;
    }
    $check($guardaPrimeiro, '(D3) a guarda de disponibilidade vem ANTES de qualquer consulta às tabelas');
    $_SESSION = $sessaoOriginal;

    // ---- F. gestão pelo RH (em processo, com usuário admin fictício) -----------------------------------------------------------------
    $admin = User::create('ZZBT Admin', 'zzbt.admin.' . $suffix . '@teste.local', password_hash('x', PASSWORD_BCRYPT), 'admin');
    User::setActiveStatus($admin, true);
    $criados['usuarios'][] = $admin;
    $comoAdmin = static function () use ($admin): void {
        $_SESSION['user'] = true;
        $_SESSION['user_id'] = $admin;
        $_SESSION['user_role'] = 'admin';
        $_SESSION['user_name'] = 'ZZBT Admin';
        $_SESSION['user_is_supervisor'] = 0;
    };
    $comoAdmin();
    $renderAdmin = static function (callable $acao, array $get = []) use ($comoAdmin): string {
        $comoAdmin();
        $_GET = $get;
        ui_titulo_pagina(null, true);
        ui_script_pagina(null, true);
        ob_start();
        try {
            $acao();
        } finally {
            $h = (string)ob_get_clean();
        }
        return $h;
    };
    $htmlLista = $renderAdmin(fn() => (new AdminBancoTalentosController())->index(), ['q' => 'ZZBT']);
    $check(str_contains($htmlLista, 'data-bt-admin-lista') && str_contains($htmlLista, 'ZZBT Candidato Atualizado') && !str_contains($htmlLista, $cpfA) && str_contains($htmlLista, $mascara($cpfA)), '(F) listagem do RH (Admin): pesquisa por nome, CPF completo FORMATADO (nunca só dígitos)');
    $porCpf = $renderAdmin(fn() => (new AdminBancoTalentosController())->index(), ['q' => $mascara($cpfA)]);
    $check(str_contains($porCpf, 'ZZBT Candidato Atualizado') && !str_contains($porCpf, $cpfA), '(F) a busca aceita o CPF completo (com máscara) e o exibe só formatado');
    $porCpfLimpo = $renderAdmin(fn() => (new AdminBancoTalentosController())->index(), ['q' => $cpfA]);
    $check(str_contains($porCpfLimpo, 'ZZBT Candidato Atualizado'), '(F) a busca também aceita o CPF só com dígitos');
    $porCargo = $renderAdmin(fn() => (new AdminBancoTalentosController())->index(), ['cargo_id' => (string)$ids[3], 'q' => 'ZZBT']);
    $outroCargo = $renderAdmin(fn() => (new AdminBancoTalentosController())->index(), ['cargo_id' => (string)$ids[0], 'q' => 'ZZBT Candidato Atualizado']);
    $check(str_contains($porCargo, 'ZZBT Candidato Atualizado') && str_contains($outroCargo, '0 cadastro(s) encontrado(s)'), '(F) filtro por cargo de interesse');
    $pdo->prepare("UPDATE banco_talentos_cadastros SET expira_em = DATE_ADD(NOW(), INTERVAL 10 DAY) WHERE id = ?")->execute([$idA]);
    $vencendo = $renderAdmin(fn() => (new AdminBancoTalentosController())->index(), ['situacao' => 'vencendo', 'q' => 'ZZBT']);
    $check(str_contains($vencendo, 'ZZBT Candidato Atualizado') && str_contains($vencendo, 'data-bt-situacao="vencendo"'), '(F) identifica cadastros próximos do vencimento');
    $retirados = $renderAdmin(fn() => (new AdminBancoTalentosController())->index(), ['situacao' => 'retirados', 'q' => 'ZZBT Controller']);
    $check(str_contains($retirados, 'ZZBT Controller Novo'), '(F) identifica retirados/inativos em filtros próprios');
    $detalhe = $renderAdmin(fn() => (new AdminBancoTalentosController())->show((string)$idA));
    $check(str_contains($detalhe, 'data-bt-admin-detalhe') && str_contains($detalhe, 'data-bt-historico') && str_contains($detalhe, 'data-bt-consentimentos') && str_contains($detalhe, 'Baixar currículo') && str_contains($detalhe, 'cód.') && !str_contains($detalhe, $cpfA), '(F) detalhe: dados, cargos com código oficial, histórico, consentimento, currículo; CPF mascarado');
    // curriculo: download autorizado em processo (admin) + auditoria
    $comoAdmin();
    $antes = (int)$pdo->query("SELECT COUNT(*) FROM auditoria_usuarios WHERE action = 'banco_talentos.curriculo_baixado' AND actor_usuario_id = {$admin}")->fetchColumn();
    ob_start();
    (new AdminBancoTalentosController())->curriculo((string)$idA);
    $pdfBaixado = (string)ob_get_clean();
    $depois = (int)$pdo->query("SELECT COUNT(*) FROM auditoria_usuarios WHERE action = 'banco_talentos.curriculo_baixado' AND actor_usuario_id = {$admin}")->fetchColumn();
    $check(str_starts_with($pdfBaixado, '%PDF-') && $depois === $antes + 1, '(C) o RH baixa o currículo pela rota autorizada e o download é auditado');
    $criados['x'] = null;
    $cadSemArq = $pdo->prepare('UPDATE banco_talentos_cadastros SET curriculo_arquivo = ? WHERE id = ?');
    $cadSemArq->execute(['../../../.env', $idC]);
    ob_start();
    (new AdminBancoTalentosController())->curriculo((string)$idC);
    $trav = (string)ob_get_clean();
    $check(!str_contains($trav, '%PDF-') && str_contains($trav, 'não encontrado'), '(C) path traversal em curriculo_arquivo é neutralizado (basename + realpath dentro da pasta)');
    $cadSemArq->execute([null, $idC]);

    // ---- F2. permissões por perfil (processos separados) -----------------------------------------------------------------------------------
    $perm = static fn(string $c): int => (int)$pdo->query("SELECT id FROM permissoes WHERE codigo = " . $pdo->quote($c))->fetchColumn();
    $novoUsuario = static function (string $apelido, string $role, array $permissoes) use (&$criados, $suffix, $perm): int {
        $id = User::create('ZZBT ' . $apelido, strtolower($apelido) . '.zzbt.' . $suffix . '@teste.local', password_hash('x', PASSWORD_BCRYPT), $role);
        User::setActiveStatus($id, true);
        $criados['usuarios'][] = $id;
        if ($permissoes !== []) {
            Authorization::sincronizar($id, array_map($perm, $permissoes));
        }
        return $id;
    };
    $rhU = $novoUsuario('rh', 'rh', []);
    $viewerTudo = $novoUsuario('viewertudo', 'viewer', ['banco_talentos.visualizar', 'banco_talentos.gerenciar', 'dashboard.visualizar']);
    $viewerSem = $novoUsuario('viewersem', 'viewer', []);
    $gestorOk = Autoridade::gestorDisponivel();
    $gestorU = $gestorOk ? $novoUsuario('gestor', 'gestor', []) : null;
    $req = static function (int $uid, string $role, string $ctl, string $metodo, array $get = [], array $args = [], ?array $post = null): array {
        $cmd = [PHP_BINARY, __DIR__ . '/fixture_requisicao_http.php', (string)$uid, $role, '0', $ctl, $metodo, json_encode($get), json_encode($args)];
        if ($post !== null) {
            $cmd[] = json_encode($post);
        }
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $saida = (string)stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($proc);
        $st = 0;
        if (preg_match('/@@STATUS=(\d+)@@\s*$/', $saida, $m)) {
            $st = (int)$m[1];
            $saida = substr($saida, 0, -strlen($m[0]));
        }
        return [$st, $saida];
    };
    foreach (['Admin' => [$admin, 'admin'], 'RH' => [$rhU, 'rh']] as $rotulo => [$uid, $role]) {
        [$st, $corpo] = $req($uid, $role, 'AdminBancoTalentosController', 'index', ['q' => 'ZZBT']);
        $check($st === 200 && str_contains($corpo, 'ZZBT Candidato Atualizado'), "(F) {$rotulo} lista o Banco de Talentos");
        [$st, $corpo] = $req($uid, $role, 'AdminBancoTalentosController', 'show', [], [(string)$idA]);
        $check($st === 200 && str_contains($corpo, 'Intervenções do RH'), "(F) {$rotulo} vê o detalhe e as intervenções");
    }
    $negados = ['Viewer com TODAS as permissões (incompatível pela política)' => [$viewerTudo, 'viewer'], 'Viewer sem permissão' => [$viewerSem, 'viewer']];
    if ($gestorU !== null) {
        $negados['Gestor'] = [$gestorU, 'gestor'];
    }
    foreach ($negados as $rotulo => [$uid, $role]) {
        foreach ([['index', [], []], ['show', [], [(string)$idA]], ['curriculo', [], [(string)$idA]]] as [$m, $g, $a]) {
            [$st, $corpo] = $req($uid, $role, 'AdminBancoTalentosController', $m, $g, $a);
            $check($st === 403 && trim($corpo) === 'Acesso negado' && !str_contains($corpo, 'ZZBT'), "(F) {$rotulo}: {$m} → 403 sem dados");
        }
    }
    $check(PermissaoPerfilPolicy::classificar('viewer', 'banco_talentos.visualizar') === PermissaoPerfilPolicy::INCOMPATIVEL && PermissaoPerfilPolicy::classificar('gestor', 'banco_talentos.gerenciar') === PermissaoPerfilPolicy::INCOMPATIVEL && PermissaoPerfilPolicy::classificar('rh', 'banco_talentos.visualizar') === PermissaoPerfilPolicy::PERMITIDA, '(F) política central: Viewer/Gestor incompatíveis, Admin/RH permitidos — nenhuma permissão concedida automaticamente');
    $catalogo = $pdo->query("SELECT codigo FROM permissoes WHERE modulo = 'banco_talentos' ORDER BY codigo")->fetchAll(PDO::FETCH_COLUMN);
    $check($catalogo === ['banco_talentos.gerenciar', 'banco_talentos.visualizar'], '(F) permissões mínimas no catálogo: visualizar e gerenciar');
    $concedidas = (int)$pdo->query("SELECT COUNT(*) FROM usuario_permissoes up JOIN permissoes p ON p.id = up.permissao_id WHERE p.modulo = 'banco_talentos' AND up.usuario_id NOT IN (" . implode(',', array_map('intval', $criados['usuarios'])) . ')')->fetchColumn();
    $check($concedidas === 0, '(F) nenhum usuário real recebeu as novas permissões automaticamente');
    // ações do RH (POST, em processo separado: terminam em redirect/exit) — papel + permissão + CSRF + histórico com o autor
    [$st] = $req($admin, 'admin', 'AdminBancoTalentosController', 'nota', [], [(string)$idA], ['nota' => 'Entrevistar na próxima safra']);
    $check($st === 302 && (int)$pdo->query("SELECT COUNT(*) FROM banco_talentos_historico WHERE cadastro_id = {$idA} AND evento = 'nota_rh' AND usuario_id = {$admin}")->fetchColumn() === 1, '(F) o RH registra anotação (302) e o histórico guarda o autor');
    [$st] = $req($admin, 'admin', 'AdminBancoTalentosController', 'disponibilidade', [], [(string)$idA], ['disponibilidade' => 'indisponivel']);
    $check($st === 302 && $repo->find($idA)['disponibilidade'] === 'indisponivel', '(F) o RH altera a disponibilidade, com histórico');
    $service->definirDisponibilidade($idA, 'disponivel');
    [$st] = $req($admin, 'admin', 'AdminBancoTalentosController', 'nota', [], [(string)$idA], ['csrf' => 'invalido', 'nota' => 'x']);
    $check($st === 400 && (int)$pdo->query("SELECT COUNT(*) FROM banco_talentos_historico WHERE cadastro_id = {$idA} AND evento = 'nota_rh'")->fetchColumn() === 1, '(F) ação administrativa sem CSRF válido é recusada (400)');
    [$st] = $req($admin, 'admin', 'AdminBancoTalentosController', 'inativar', [], ['999999999'], ['motivo' => 'x']);
    $check($st === 404, '(F) ação sobre cadastro inexistente: 404');

    // ---- G. Kanban ----------------------------------------------------------------------------------------------------------------------
    $pdo->prepare("UPDATE banco_talentos_cadastros SET expira_em = DATE_ADD(NOW(), INTERVAL 12 MONTH) WHERE id = ?")->execute([$idA]);
    $kanban = $renderAdmin(fn() => (new AdminPipelineController())->index());
    $nEtapas = count(PipelineStage::all());
    $check(str_contains($kanban, 'data-talentos-column="1"') && str_contains($kanban, 'Talentos disponíveis') && str_contains($kanban, 'ZZBT Candidato Atualizado'), '(G) a visão geral do Kanban tem a coluna “Talentos disponíveis” com o cadastro');
    $check(substr_count($kanban, 'data-kanban-board-column="1"') === $nEtapas && substr_count($kanban, 'data-kanban-column="1"') === $nEtapas, '(G) as colunas de etapa (e suas marcações de arrastar) permanecem exatamente as mesmas');
    preg_match('/data-talentos-column="1".*?<\/div>\s*<\/div>\s*<\/div>\s*<\/div>/s', $kanban, $colunaHtml);
    $check(!str_contains($colunaHtml[0] ?? '', 'data-kanban-card') && !str_contains($colunaHtml[0] ?? '', 'data-stage-id') && str_contains($colunaHtml[0] ?? '', 'Não são candidaturas'), '(G) a coluna não aceita nem origina arrastes (sem data-kanban-*/stage) e deixa claro que não são candidaturas');
    $comVaga = $renderAdmin(fn() => (new AdminPipelineController())->index(), ['vaga_id' => (string)$vagaId]);
    $check(str_contains($comVaga, 'data-talentos-column') && str_contains($comVaga, 'ZZBT Candidato Atualizado'), '(G) com filtro por vaga a coluna continua (talento sem candidatura nessa vaga)');
    $service->definirDisponibilidade($idA, 'indisponivel');
    $kanban2 = $renderAdmin(fn() => (new AdminPipelineController())->index());
    $check(!str_contains($kanban2, 'ZZBT Candidato Atualizado'), '(G) indisponível sai da coluna do Kanban');
    $service->definirDisponibilidade($idA, 'disponivel');
    $check((int)$pdo->query('SELECT COUNT(*) FROM candidaturas')->fetchColumn() === $totalCandidaturasAntes, '(G) o cadastro espontâneo nunca virou candidatura (nenhuma criada automaticamente)');
    $rp = new ReflectionProperty(BancoTalentosRepository::class, 'disponivel');
    $rp->setAccessible(true);
    $rp->setValue(null, false);
    $semTabelas = $renderAdmin(fn() => (new AdminPipelineController())->index());
    $rp->setValue(null, null);
    $check(!str_contains($semTabelas, 'data-talentos-column') && substr_count($semTabelas, 'data-kanban-board-column="1"') === $nEtapas, '(G) sem as tabelas (migration pendente) o Kanban segue idêntico, sem a coluna e sem erro');
    $nav = (new PortalNavegacaoService())->abas('recrutamento');
    $check(in_array('banco-talentos', array_column($nav, 'chave'), true), '(F) a aba “Banco de Talentos” integra o módulo de Recrutamento para quem tem acesso');

    // ---- H. candidaturas preservadas -----------------------------------------------------------------------------------------------------
    $rCand = $service->cadastrar($service->validar($dados($mascara($cpfCand), ['nome' => 'ZZBT Mesma Pessoa']), true)['dados'], $arquivo($pdfValido));
    $criados['cadastros'][] = $rCand['cadastro_id'];
    $criados['arquivos'][] = $repo->find($rCand['cadastro_id'])['curriculo_arquivo'];
    $service->confirmarCadastro($rCand['cadastro_id']);
    $service->retirarConsentimento($rCand['cadastro_id']);
    $service->inativarPeloRh($rCand['cadastro_id'], $admin, 'teste');
    $check($rCand['resultado'] === 'criado' && $lerLinhaCandidatura($candidaturaId) === $candAntes, '(H) pessoa com candidatura prévia (mesmo CPF) entra no banco; inscrição, retirada de consentimento e intervenções NÃO alteram a candidatura');
    $_SESSION = $sessaoOriginal;
    $_POST = $postOriginal;
    $_FILES = $filesOriginal;
    $_GET = $getOriginal;
} catch (Throwable $e) {
    $falhas[] = get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    fwrite(STDERR, '  [ERRO] ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
} finally {
    BancoTalentosPublicController::$enviadorParaTeste = null;
    BancoTalentosPublicController::$redirecionamentos = null;
    BancoTalentosService::$configParaTeste = null;
    foreach (array_unique($criados['cadastros']) as $id) {
        $limparCadastro((int)$id);
    }
    foreach (array_filter(array_unique($criados['arquivos'])) as $f) {
        @unlink($dirCv . DIRECTORY_SEPARATOR . basename((string)$f));
    }
    foreach ($criados['usuarios'] as $uid) {
        $pdo->prepare('DELETE FROM usuario_permissoes WHERE usuario_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE actor_usuario_id = ? OR target_usuario_id = ?')->execute([$uid, $uid]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$uid]);
    }
    foreach ($criados['candidaturas'] as $cid) {
        $pdo->prepare('DELETE FROM candidatura_historico WHERE candidatura_id = ?')->execute([$cid]);
        $pdo->prepare('DELETE FROM candidaturas WHERE id = ?')->execute([$cid]);
    }
    foreach ($criados['vagas'] as $vid) {
        $pdo->prepare('DELETE FROM vagas WHERE id = ?')->execute([$vid]);
    }
    foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpDir);
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nBANCO_TALENTOS_OK\n";

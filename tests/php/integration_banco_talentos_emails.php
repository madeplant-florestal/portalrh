<?php

/**
 * Integração — E-MAILS do Banco de Talentos (homologação local). NADA é enviado de verdade: ou o envio é capturado em memória
 * ($enviadorParaTeste) ou passa pelo Mailer/PHPMailer REAIS contra o SMTP SIMULADO de tests/php/fixture_smtp_simulado.php (127.0.0.1).
 * Dados fictícios (prefixo ZZEM), removidos no final (cadastros, currículos, processos do SMTP simulado).
 *
 *   1. nova inscrição: e-mail de confirmação (Mailer real → SMTP simulado), token de 256 bits só em hash, validade de 48 h, sem CPF no corpo;
 *   2. dados inválidos (e-mail/CPF/CRLF): recusados, nenhum e-mail, nenhum cadastro, nenhum token;
 *   3. CPF já cadastrado: resposta idêntica, link só ao e-mail JÁ cadastrado, dados e interesses intactos, token anterior invalidado, reenvio;
 *   4. "Já me inscrevi": resposta idêntica (conhecido/desconhecido/inválido); só o conhecido gera e-mail;
 *   5. token expirado / já usado / de outro cadastro: 410, nada muda;
 *   6. falha do serviço de envio (recusa, queda, conexão, desativado, configuração incompleta): resposta ao visitante, estado preservado, log SEM dado sensível;
 *   7. tentativas repetidas: limite por CPF, por IP, por DESTINATÁRIO; X-Forwarded-For forjado não escolhe o IP (só proxy confiável configurado);
 *   8. troca de e-mail com confirmação no NOVO endereço (aviso ao antigo, token expirado/reutilizado, limite), inativação do RH × vencimento comum, reativação manual;
 *   9. URL do link: SOMENTE app.base_url configurada (Host malicioso, URL ausente/inválida = falha segura); 9b. limite por destinatário na recuperação/reenvio;
 *   9c. apropriação de cadastro por CPF: ativo/inativo/retirado intactos, pendente recente intacto, pendente abandonado (>7 dias) substituído;
 *  10. logs sem CPF, e-mail, nome, token, link ou dados de formulário.
 *
 * "Caracterização" = limitação conhecida que NÃO é falha do teste; sai na seção final RISCOS/LACUNAS.
 */
require __DIR__ . '/../../app/core/bootstrap.php';
putenv('RH_TEST_BASE_URL=http://localhost'); // links de e-mail só usam a URL-base configurada (nunca o Host): em CLI o teste a define aqui
require_once APP_PATH . '/views/partials/modulo-topo.php';

SchemaManager::ensure();
$pdo = Database::conn();
if (!BancoTalentosRepository::disponivel(true)) {
    echo "SKIP integration_banco_talentos_emails (migration 2026-12-03-banco-talentos.sql não aplicada)\n";
    exit(0);
}
if (BancoTalentosFuncaoRepository::emUso()) {
    echo "SKIP integration_banco_talentos_emails (catálogo de funções ativado no banco local: o formulário usa funções, este teste usa cargos)\n";
    exit(0);
}
$cargosOficiais = (new CatalogoMetadadosRepository('cargos'))->listarOficiais();
if (count($cargosOficiais) < 2) {
    echo "SKIP integration_banco_talentos_emails (catálogo oficial de cargos com menos de 2 itens no banco local)\n";
    exit(0);
}
$ids = array_map('intval', array_column($cargosOficiais, 'id'));

$falhas = [];
$riscos = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};
$registrar = static function (string $msg) use (&$riscos): void {
    $riscos[] = $msg;
    echo "  [CARACTERIZADO] {$msg}\n";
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
$mascara = static fn(string $c): string => substr($c, 0, 3) . '.' . substr($c, 3, 3) . '.' . substr($c, 6, 3) . '-' . substr($c, 9, 2);
$base = (int)('6' . substr($suffix, -6) . '1');
$seq = 0;
// CPFs inválidos ÚNICOS por execução: os limites de tentativas ficam em arquivo e valem por CPF; um valor fixo esgotaria o limite em execuções seguidas.
$cpfInvalido = '9' . str_pad($suffix, 10, '1', STR_PAD_LEFT);
while (Security::isValidCpf($cpfInvalido)) {
    $cpfInvalido = substr($cpfInvalido, 0, 10) . (string)random_int(0, 9);
}
$cpfCurto = substr($suffix, 0, 5);
$novoCpf = static function () use (&$seq, $base, $cpfDe): string {
    $seq++;
    return $cpfDe($base + $seq * 7);
};
$emailDe = static fn(string $tag): string => 'zzem.' . $tag . '.' . $suffix . '@teste.local';

$dirCv = Upload::dirCurriculosBancoTalentos();
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zzem' . $suffix;
@mkdir($tmp, 0775, true);
$pdfValido = $tmp . DIRECTORY_SEPARATOR . 'cv.pdf';
file_put_contents($pdfValido, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
$arquivo = static fn(): array => ['name' => 'cv.pdf', 'type' => 'application/pdf', 'tmp_name' => $pdfValido, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pdfValido)];
$dados = static fn(string $cpf, string $email, array $extra = []): array => $extra + [
    'cpf' => $cpf, 'nome' => 'ZZEM Candidato ' . $suffix, 'email' => $email, 'telefone' => '(67) 99999-0000',
    'experiencia' => 'Cinco anos de experiência operacional em campo.', 'qualificacoes' => 'NR-35', 'disponibilidade' => 'disponivel',
    'cargos' => [$ids[0], $ids[1]], 'consentimento' => '1',
];

// ---- SMTP simulado (mesmo fixture do teste do Mailer) -----------------------------------------------------------------------------------------------
$USER = 'no-reply@teste.invalid';
$SENHA = 'ZZ-SENHA-SMTP-' . bin2hex(random_bytes(6));
$cnf = $tmp . DIRECTORY_SEPARATOR . 'openssl.cnf';
file_put_contents($cnf, "[req]\ndistinguished_name=dn\nx509_extensions=ext\nprompt=no\n[dn]\nCN=127.0.0.1\n[ext]\nsubjectAltName=IP:127.0.0.1\nbasicConstraints=CA:TRUE\n");
$key = openssl_pkey_new(['config' => $cnf, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, ['config' => $cnf]);
$crt = openssl_csr_sign($csr, null, $key, 1, ['config' => $cnf, 'x509_extensions' => 'ext']);
openssl_x509_export($crt, $crtPem);
openssl_pkey_export($key, $keyPem, null, ['config' => $cnf]);
$pem = $tmp . DIRECTORY_SEPARATOR . 'servidor.pem';
file_put_contents($pem, $crtPem . $keyPem);
$ca = $tmp . DIRECTORY_SEPARATOR . 'ca.pem';
file_put_contents($ca, $crtPem);
$procs = [];
$sobe = static function (string $modo) use (&$procs, $tmp, $pem, $USER, $SENHA): array {
    $saida = $tmp . DIRECTORY_SEPARATOR . 'saida_' . bin2hex(random_bytes(3)) . '.json';
    $p = proc_open([PHP_BINARY, __DIR__ . '/fixture_smtp_simulado.php', $modo, $saida, 'ssl', $USER, $SENHA, $pem, '120'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $procs[] = [$p, $pipes];
    $linha = (string)fgets($pipes[1]);
    return [preg_match('/PORT=(\d+)/', $linha, $m) ? (int)$m[1] : 0, $saida];
};
$estado = static fn(string $saida): array => (array)(json_decode((string)@file_get_contents($saida), true) ?: []);
$usaMail = static function (array $c): void {
    putenv('RH_TEST_MAIL_CONFIG=' . json_encode($c));
};
$cfgSmtp = static fn(int $porta): array => [
    'enabled' => true, 'driver' => 'smtp', 'from' => $USER, 'from_name' => 'Portal RH Madeplant', 'reply_to' => '', 'to_hr' => 'rh@teste.invalid',
    'smtp_host' => '127.0.0.1', 'smtp_port' => $porta, 'smtp_secure' => 'ssl', 'smtp_user' => $USER, 'smtp_pass' => $SENHA, 'smtp_timeout' => 5, 'smtp_cafile' => $ca,
];

// ---- log (só o trecho novo) ---------------------------------------------------------------------------------------------------------------------------
$logPath = STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app-' . date('Y-m-d') . '.jsonl';
$tamLog = is_file($logPath) ? filesize($logPath) : 0;
$logNovo = static function () use ($logPath, &$tamLog): string {
    clearstatcache();
    $atual = is_file($logPath) ? filesize($logPath) : 0;
    $txt = $atual > $tamLog ? (string)file_get_contents($logPath, false, null, $tamLog, $atual - $tamLog) : '';
    $tamLog = $atual;
    return $txt;
};
$logTudo = '';

// ---- execução dos controladores em processo -------------------------------------------------------------------------------------------------
$sessaoOriginal = $_SESSION;
$postOriginal = $_POST;
$filesOriginal = $_FILES;
$serverOriginal = $_SERVER;
$ipN = 0;
$rodar = static function (callable $acao, array $post = [], array $files = [], ?string $ip = null, ?string $xff = null) use (&$ipN): array {
    $ipN++;
    $_SERVER['REMOTE_ADDR'] = $ip ?? ('10.66.' . random_int(1, 250) . '.' . ($ipN % 250 + 1));
    unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CLIENT_IP']);
    if ($xff !== null) {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = $xff;
    }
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
$ctl = new BancoTalentosPublicController();
$service = new BancoTalentosService();
$repo = $service->repositorio();
$csrf = Security::csrfToken();

$criadosCpf = [];
$cadastroPorCpf = static function (string $cpf) use ($pdo): int {
    $st = $pdo->prepare('SELECT id FROM banco_talentos_cadastros WHERE cpf = ?');
    $st->execute([$cpf]);
    return (int)$st->fetchColumn();
};
$totalPorCpf = static function (string $cpf) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM banco_talentos_cadastros WHERE cpf = ?');
    $st->execute([$cpf]);
    return (int)$st->fetchColumn();
};
$tokensVigentes = static function (int $id) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM banco_talentos_verificacoes WHERE cadastro_id = ? AND usado_em IS NULL AND expira_em > NOW()');
    $st->execute([$id]);
    return (int)$st->fetchColumn();
};
$totalVerificacoes = static function (int $id) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM banco_talentos_verificacoes WHERE cadastro_id = ?');
    $st->execute([$id]);
    return (int)$st->fetchColumn();
};
/** Foto dos dados do candidato (para provar preservação). */
$foto = static function (int $id) use ($pdo, $repo): string {
    $st = $pdo->prepare('SELECT cpf, nome, email, telefone, experiencia, qualificacoes, disponibilidade, curriculo_arquivo FROM banco_talentos_cadastros WHERE id = ?');
    $st->execute([$id]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    $interesses = array_column($repo->cargosDoCadastro($id), 'id');
    sort($interesses);
    return md5(json_encode([$c, $interesses]));
};
$tokenDe = static function (string $texto): string {
    return preg_match('#/banco-de-talentos/verificar/([a-f0-9]{64})#', $texto, $m) === 1 ? $m[1] : '';
};
$post = static function (string $cpf, string $email, array $extra = []) use ($dados, &$csrf, $mascara): array {
    return $dados($mascara($cpf), $email, $extra) + ['csrf' => $csrf];
};

$emails = [];
$capturador = static function (bool $ok = true, string $etapa = 'ok') use (&$emails): callable {
    return static function (string $para, string $assunto, string $corpo) use (&$emails, $ok, $etapa): array {
        $emails[] = ['para' => $para, 'assunto' => $assunto, 'corpo' => $corpo];
        return ['ok' => $ok, 'etapa' => $ok ? 'ok' : $etapa];
    };
};

try {
    // =========================================================================================================================================
    echo "1. Nova inscrição — Mailer/PHPMailer reais → SMTP simulado\n";
    [$portaOk, $saidaOk] = $sobe('ok');
    $check($portaOk > 0, 'SMTP simulado no ar (TLS implícito, certificado validado pelo Mailer)');
    $usaMail($cfgSmtp($portaOk));
    BancoTalentosPublicController::$enviadorParaTeste = null; // transporte REAL do Portal (Mailer) — só que apontado para 127.0.0.1
    $cpf1 = $novoCpf();
    $em1 = $emailDe('nova');
    $r = $rodar(fn() => $ctl->enviar(), $post($cpf1, $em1), ['curriculo' => $arquivo()]);
    $id1 = $cadastroPorCpf($cpf1);
    $criadosCpf[] = $cpf1;
    $s = $estado($saidaOk);
    $msg = $s['mensagens'][0] ?? [];
    $dataMsg = (string)($msg['data'] ?? '');
    $check($r['redir'] === ['/banco-de-talentos/enviado'] && $id1 > 0, 'inscrição aceita: redirecionamento para a página genérica "Verifique seu e-mail"');
    $check(count($s['mensagens'] ?? []) === 1 && ($s['auth_ok'] ?? 0) === 1, 'o Mailer autenticou no SMTP e entregou exatamente 1 mensagem');
    $check(str_contains(strtolower(implode(' ', (array)($msg['to'] ?? []))), strtolower($em1)) && str_contains((string)($msg['from'] ?? ''), $USER), 'destinatário = e-mail informado; remetente = mail.from configurado');
    $cabecalhos1 = iconv_mime_decode_headers(explode("\r\n\r\n", $dataMsg, 2)[0], 0, 'UTF-8') ?: [];
    $assunto1 = trim((string)($cabecalhos1['Subject'] ?? ''));
    $check($assunto1 === 'Confirme sua inscrição no Banco de Talentos Madeplant', 'assunto do e-mail de confirmação');
    $token1 = $tokenDe($dataMsg);
    $check($token1 !== '', 'o corpo traz o link /banco-de-talentos/verificar/{token de 256 bits}');
    $check(!str_contains($dataMsg, $cpf1) && !str_contains($dataMsg, $mascara($cpf1)) && !str_contains($dataMsg, 'ZZEM Candidato'), 'o corpo NÃO contém CPF nem o nome do candidato');
    $check(str_contains($dataMsg, 'válido por 48 horas') && str_contains($dataMsg, 'ignore esta mensagem'), 'o corpo informa a validade (48 h) e orienta ignorar se não foi o candidato');
    $v = $pdo->prepare('SELECT token_hash, proposito, usado_em, expira_em FROM banco_talentos_verificacoes WHERE cadastro_id = ?');
    $v->execute([$id1]);
    $linhasTk = $v->fetchAll(PDO::FETCH_ASSOC);
    $horas = count($linhasTk) === 1 ? (strtotime((string)$linhasTk[0]['expira_em']) - time()) / 3600 : 0;
    $check(count($linhasTk) === 1 && $linhasTk[0]['token_hash'] === hash('sha256', $token1) && $linhasTk[0]['proposito'] === 'confirmar' && $linhasTk[0]['usado_em'] === null, 'no banco só o SHA-256 do token (nunca o token), propósito "confirmar", não usado');
    $check($horas > 47.5 && $horas <= 48.01, 'token de confirmação expira em 48 h');
    $check($repo->find($id1)['status'] === 'pendente', 'o cadastro fica PENDENTE até o clique de confirmação (a inscrição só vale depois dele)');
    $emailsDoCadastro = $repo->find($id1)['email'];
    $check($emailsDoCadastro === $em1, 'o e-mail cadastrado é o informado na inscrição');
    $logsPasso = $logNovo();
    $logTudo .= $logsPasso;
    $check($logsPasso === '' || !str_contains($logsPasso, 'Falha no envio'), 'envio bem-sucedido não gera log de falha');

    // =========================================================================================================================================
    echo "2. Dados inválidos — nenhum e-mail, nenhum cadastro, nenhum token\n";
    $antesAceitos = count($estado($saidaOk)['mensagens'] ?? []);
    $totalAntes = (int)$pdo->query('SELECT COUNT(*) FROM banco_talentos_cadastros')->fetchColumn();
    $totalTkAntes = (int)$pdo->query('SELECT COUNT(*) FROM banco_talentos_verificacoes')->fetchColumn();
    $casos = [
        'e-mail sem arroba' => ['email' => 'sem-arroba'],
        'e-mail vazio' => ['email' => ''],
        'e-mail com quebra de linha (injeção de cabeçalho)' => ['email' => "vitima@teste.local\r\nBcc: alvo@teste.local"],
        'e-mail com mais de 160 caracteres' => ['email' => str_repeat('a', 160) . '@teste.local'],
        'e-mail com espaço' => ['email' => 'zz em@teste.local'],
    ];
    foreach ($casos as $rotulo => $extra) {
        $cpfI = $novoCpf();
        $x = $rodar(fn() => $ctl->enviar(), $post($cpfI, 'x@teste.local', $extra), ['curriculo' => $arquivo()]);
        $check($x['status'] === 422 && $x['redir'] === [] && $totalPorCpf($cpfI) === 0, "{$rotulo}: recusado (422), nada gravado");
    }
    $cpfInv = $rodar(fn() => $ctl->enviar(), $post($cpfInvalido, $emailDe('inv')), ['curriculo' => $arquivo()]);
    $check($cpfInv['status'] === 422 && $cpfInv['redir'] === [], 'CPF com dígitos inválidos: recusado (422)');
    $semConsent = $post($novoCpf(), $emailDe('semc'));
    unset($semConsent['consentimento']);
    $x = $rodar(fn() => $ctl->enviar(), $semConsent, ['curriculo' => $arquivo()]);
    $check($x['status'] === 422 && $x['redir'] === [], 'sem consentimento: recusado (422)');
    $check(count($estado($saidaOk)['mensagens'] ?? []) === $antesAceitos, 'nenhuma dessas tentativas enviou e-mail');
    $check((int)$pdo->query('SELECT COUNT(*) FROM banco_talentos_cadastros')->fetchColumn() === $totalAntes && (int)$pdo->query('SELECT COUNT(*) FROM banco_talentos_verificacoes')->fetchColumn() === $totalTkAntes, 'nenhuma tentativa inválida criou cadastro nem token');
    $logTudo .= $logNovo();

    // =========================================================================================================================================
    echo "3. CPF já cadastrado — mesma resposta, e-mail só ao endereço JÁ cadastrado, dados intactos\n";
    $fotoAntes = $foto($id1);
    $invasor = $emailDe('invasor');
    $consentAntes = count($repo->consentimentos($id1));
    $r2 = $rodar(fn() => $ctl->enviar(), $post($cpf1, $invasor, ['nome' => 'ZZEM Invasor', 'telefone' => '(11) 98888-7777', 'cargos' => [$ids[1]]]), ['curriculo' => $arquivo()]);
    $s = $estado($saidaOk);
    $check($r2['redir'] === $r['redir'] && $r2['html'] === $r['html'] && $r2['status'] === $r['status'], 'resposta ao visitante IDÊNTICA à da inscrição nova (sem enumeração)');
    $check(count($s['mensagens']) === $antesAceitos + 1, 'foi enviado 1 e-mail');
    $msg2 = end($s['mensagens']);
    $check(str_contains(strtolower(implode(' ', $msg2['to'])), strtolower($em1)) && !str_contains(strtolower(implode(' ', $msg2['to'])), 'invasor'), 'o link vai ao e-mail JÁ cadastrado, nunca ao informado por quem tentou');
    $check(!str_contains(strtolower((string)$msg2['data']), 'invasor') && !str_contains((string)$msg2['data'], $cpf1), 'o corpo não menciona o e-mail informado nem o CPF');
    $check($foto($id1) === $fotoAntes && $totalPorCpf($cpf1) === 1, 'nome, e-mail, telefone, experiência, currículo e interesses do cadastro NÃO foram alterados; sem duplicidade');
    $check(count($repo->consentimentos($id1)) === $consentAntes, 'nenhum novo consentimento foi registrado por quem apenas informou o CPF');
    $token2 = $tokenDe((string)$msg2['data']);
    $check($token2 !== '' && $token2 !== $token1, 'cadastro pendente: o reenvio traz um token NOVO (reenvio da confirmação)');
    $check((new BancoTalentosService())->inspecionarToken($token1) === null && $service->inspecionarToken($token2) !== null && $tokensVigentes($id1) === 1, 'o link anterior deixou de valer; só 1 token vigente');
    $check(str_contains((string)$msg2['data'], 'válido por 48 horas'), 'o reenvio para cadastro pendente é o e-mail de CONFIRMAÇÃO (48 h)');
    // confirma: a partir daqui o cadastro é "ativo" e o mesmo CPF recebe o e-mail de ACESSO (outro texto, 30 min)
    $c1 = $rodar(fn() => $ctl->verificarConfirmar($token2), ['csrf' => $csrf]);
    $check($c1['status'] === 200 && $repo->find($id1)['status'] === 'ativo', 'POST de confirmação (token do e-mail) ativa o cadastro');
    $antesN = count($estado($saidaOk)['mensagens']);
    $r3 = $rodar(fn() => $ctl->enviar(), $post($cpf1, $invasor), ['curriculo' => $arquivo()]);
    $s = $estado($saidaOk);
    $msg3 = end($s['mensagens']);
    $check($r3['redir'] === ['/banco-de-talentos/enviado'] && count($s['mensagens']) === $antesN + 1 && str_contains((string)$msg3['data'], 'válido por ' . BancoTalentosService::TOKEN_ACESSO_MINUTOS . ' minutos') && str_contains(strtolower(implode(' ', $msg3['to'])), strtolower($em1)), 'cadastro ATIVO + mesmo CPF: e-mail de ACESSO (30 min) ao endereço cadastrado');
    $check($foto($id1) === $fotoAntes, 'continua intacto após a nova tentativa');
    $logTudo .= $logNovo();

    // =========================================================================================================================================
    echo "4. \"Já me inscrevi\" (recuperação de acesso)\n";
    $emails = [];
    BancoTalentosPublicController::$enviadorParaTeste = $capturador();
    $cpfDesconhecido = $novoCpf();
    $a1 = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpf1)]);
    $enviadosConhecido = $emails;
    $emails = [];
    $a2 = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpfDesconhecido)]);
    $a3 = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $cpfCurto]);
    $check($a1['html'] === $a2['html'] && $a1['html'] === $a3['html'] && $a1['status'] === $a2['status'] && $a1['status'] === 200 && !str_contains($a1['html'], $cpf1), 'resposta idêntica para CPF conhecido, desconhecido e inválido (e sem o CPF)');
    $check(count($enviadosConhecido) === 1 && $enviadosConhecido[0]['para'] === $em1 && $emails === [], 'só o CPF conhecido gera e-mail, e para o endereço cadastrado');
    $check($totalPorCpf($cpfDesconhecido) === 0, 'CPF desconhecido não cria cadastro');
    $comCsrfRuim = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => 'errado', 'cpf' => $mascara($cpf1)]);
    $check($comCsrfRuim['status'] === 400 && $emails === [], 'sem CSRF válido: recusado e nenhum e-mail');
    $tokenAcesso = $tokenDe($enviadosConhecido[0]['corpo']);
    $check($service->inspecionarToken($tokenAcesso)['proposito'] === 'acesso', 'o token de acesso tem propósito "acesso"');
    $horasAcesso = (strtotime((string)$pdo->query("SELECT expira_em FROM banco_talentos_verificacoes WHERE token_hash = " . $pdo->quote(hash('sha256', $tokenAcesso)))->fetchColumn()) - time()) / 60;
    $check($horasAcesso > 29 && $horasAcesso <= 30.1, 'o token de acesso expira em 30 minutos');

    // =========================================================================================================================================
    echo "5. Token expirado, já usado, de outro cadastro\n";
    $fotoAntes = $foto($id1);
    $statusAntes = $repo->find($id1)['status'];
    $pdo->prepare('UPDATE banco_talentos_verificacoes SET expira_em = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE token_hash = ?')->execute([hash('sha256', $tokenAcesso)]);
    $g = $rodar(fn() => $ctl->verificarForm($tokenAcesso));
    $p = $rodar(fn() => $ctl->verificarConfirmar($tokenAcesso), ['csrf' => $csrf]);
    $check($g['status'] === 410 && $p['status'] === 410 && !str_contains($g['html'] . $p['html'], $cpf1), 'token expirado: 410 no GET e no POST, sem expor dados');
    $tkUso = $service->emitirToken($id1, 'acesso');
    $uso1 = $rodar(fn() => $ctl->verificarConfirmar($tkUso), ['csrf' => $csrf]);
    $_SESSION = $sessaoOriginal;
    $csrf = Security::csrfToken();
    $uso2 = $rodar(fn() => $ctl->verificarConfirmar($tkUso), ['csrf' => $csrf]);
    $uso3 = $rodar(fn() => $ctl->verificarForm($tkUso));
    $check($uso1['redir'] === ['/banco-de-talentos/minha-area'] && $uso2['status'] === 410 && $uso3['status'] === 410, 'token já utilizado: o 1º POST abre a área do candidato; reutilizá-lo devolve 410');
    // token de OUTRO cadastro não mexe neste
    $cpf5 = $novoCpf();
    $r5 = $rodar(fn() => $ctl->enviar(), $post($cpf5, $emailDe('outro')) , ['curriculo' => $arquivo()]);
    $id5 = $cadastroPorCpf($cpf5);
    $criadosCpf[] = $cpf5;
    $tokenOutro = $service->emitirToken($id5, 'acesso');
    $sessaoAntes = $_SESSION['bt_cadastro_id'] ?? null;
    $_SESSION = $sessaoOriginal;
    $rodar(fn() => $ctl->verificarConfirmar($tokenOutro), ['csrf' => Security::csrfToken()]);
    $check(($_SESSION['bt_cadastro_id'] ?? 0) === $id5 && $foto($id1) === $fotoAntes && $repo->find($id1)['status'] === $statusAntes, 'o token de um cadastro só dá acesso a ELE; o outro candidato permanece intacto');
    $check($service->usarToken('zz') === null && $service->usarToken(str_repeat('0', 64)) === null && $service->usarToken(strtoupper(str_repeat('a', 64))) === null, 'token malformado/inexistente/em maiúsculas é recusado');
    $_SESSION = $sessaoOriginal;
    $csrf = Security::csrfToken();
    $logTudo .= $logNovo();

    // =========================================================================================================================================
    echo "6. Falha do serviço de envio\n";
    // 6a. recusa pelo transporte (autenticação) — via capturador que devolve falha
    $emails = [];
    BancoTalentosPublicController::$enviadorParaTeste = $capturador(false, 'autenticacao');
    $cpf6 = $novoCpf();
    $em6 = $emailDe('falha');
    $logNovo();
    $f1 = $rodar(fn() => $ctl->enviar(), $post($cpf6, $em6), ['curriculo' => $arquivo()]);
    $id6 = $cadastroPorCpf($cpf6);
    $criadosCpf[] = $cpf6;
    $log6 = $logNovo();
    $logTudo .= $log6;
    $check($f1['redir'] === ['/banco-de-talentos/enviado'] && $id6 > 0 && $repo->find($id6)['status'] === 'pendente', 'envio falhou: o visitante recebe a MESMA resposta e o cadastro pendente é preservado (nada é perdido)');
    $check(str_contains($log6, 'e-mail não enviado') && str_contains($log6, '"cadastro_id":' . $id6) && str_contains($log6, 'autenticacao'), 'a falha é registrada com id do cadastro e a ETAPA');
    $histFalha = $pdo->prepare("SELECT evento, detalhe FROM banco_talentos_historico WHERE cadastro_id = ? AND evento IN ('email_falhou','email_aceito_smtp')");
    $histFalha->execute([$id6]);
    $hf = $histFalha->fetchAll(PDO::FETCH_ASSOC);
    $check(count($hf) === 1 && $hf[0]['evento'] === 'email_falhou' && str_contains((string)$hf[0]['detalhe'], 'autenticacao') && !str_contains((string)$hf[0]['detalhe'], $em6), 'o histórico do cadastro registra o e-mail NÃO enviado (etapa, sem endereço) — o RH vê que o candidato não recebeu');    $check(!str_contains($log6, $cpf6) && !str_contains($log6, $mascara($cpf6)) && !str_contains($log6, $em6) && !str_contains($log6, 'zzem.') && !str_contains($log6, 'verificar/') && !str_contains($log6, 'ZZEM'), 'o log da falha NÃO contém CPF, e-mail, nome, token nem link');
    // recuperação: o candidato pede novo link (cadastro pendente → novo e-mail de confirmação)
    $emails = [];
    BancoTalentosPublicController::$enviadorParaTeste = $capturador(true);
    $rec = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpf6)]);
    $check(count($emails) === 1 && $emails[0]['para'] === $em6 && $tokenDe($emails[0]['corpo']) !== '' && $service->inspecionarToken($tokenDe($emails[0]['corpo']))['proposito'] === 'confirmar', 'recuperação: "Já me inscrevi" reenvia a CONFIRMAÇÃO ao e-mail cadastrado após a falha anterior');

    // 6b. SMTP simulado recusa o destinatário (550) e 6c. derruba a conexão — Mailer real
    foreach (['rejeita_destinatario' => 'destinatario', 'derruba' => 'envio|conexao|tls', 'recusa_dados' => 'envio'] as $modo => $etapasOk) {
        [$portaX, $saidaX] = $sobe($modo);
        $usaMail($cfgSmtp($portaX));
        BancoTalentosPublicController::$enviadorParaTeste = null;
        $logNovo();
        $cpfX = $novoCpf();
        $emX = $emailDe($modo);
        $rx = $rodar(fn() => $ctl->enviar(), $post($cpfX, $emX), ['curriculo' => $arquivo()]);
        $idX = $cadastroPorCpf($cpfX);
        $criadosCpf[] = $cpfX;
        $logX = $logNovo();
        $logTudo .= $logX;
        $check($rx['redir'] === ['/banco-de-talentos/enviado'] && $idX > 0 && $repo->find($idX)['status'] === 'pendente', "SMTP \"{$modo}\": resposta ao visitante inalterada e cadastro preservado");
        $check(count($estado($saidaX)['mensagens'] ?? []) === 0, "SMTP \"{$modo}\": nenhuma mensagem foi aceita (o Portal não finge entrega)");
        $check(preg_match('/Falha no envio de e-mail/', $logX) === 1 && preg_match('/"etapa":"(' . $etapasOk . ')"/', $logX) === 1, "SMTP \"{$modo}\": falha registrada com a etapa correta (" . $etapasOk . ')');
        $check(!str_contains($logX, $SENHA) && !str_contains($logX, $emX) && !str_contains($logX, 'zzem.') && !str_contains($logX, $cpfX) && !str_contains($logX, 'verificar/'), "SMTP \"{$modo}\": log sem senha SMTP, e-mail do candidato, CPF nem link");
    }

    // 6d. conexão recusada (porta fechada)
    $sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
    $portaFechada = (int)substr(strrchr((string)stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    $usaMail($cfgSmtp($portaFechada));
    $logNovo();
    $cpfF = $novoCpf();
    $emF = $emailDe('fechada');
    $rf = $rodar(fn() => $ctl->enviar(), $post($cpfF, $emF), ['curriculo' => $arquivo()]);
    $criadosCpf[] = $cpfF;
    $logF = $logNovo();
    $logTudo .= $logF;
    $check($rf['redir'] === ['/banco-de-talentos/enviado'] && $totalPorCpf($cpfF) === 1 && str_contains($logF, '"etapa":"conexao"') && !str_contains($logF, $SENHA), 'servidor SMTP inacessível: etapa "conexao" no log, cadastro preservado, sem a senha SMTP no log');
    $check(preg_match('/"message":"Falha no envio de e-mail"[^\n]*"destino_dominio":"teste\.local"/', $logF) === 1, 'o registro da falha do Mailer traz só o DOMÍNIO do destinatário');
    $avisosPhp = array_values(array_filter(explode("\n", $logF), static fn(string $l): bool => str_contains($l, '"php_error"')));
    $vazouNoAviso = count(array_filter($avisosPhp, static fn(string $l): bool => str_contains($l, $emF) || str_contains($l, $mascara($cpfF))));
    $check($vazouNoAviso === 0, 'avisos do PHP durante a falha de conexão (se houver) não gravam CPF, e-mail nem nome do candidato (o tratador global respeita @ e não despeja $_POST)');
    $check(count(array_filter(explode("\n", $logF), static fn(string $l): bool => str_contains($l, 'ZZEM') || str_contains($l, 'NR-35') || str_contains($l, 'Cinco anos'))) === 0, 'nenhum campo do formulário (nome, experiência, qualificações) aparece no log da falha');

    // 6e. e-mail DESATIVADO (mail.enabled = false): a inscrição é recusada com aviso honesto, sem gravar nada
    $usaMail(['enabled' => false]);
    BancoTalentosPublicController::$enviadorParaTeste = null;
    $cpfD = $novoCpf();
    $totalAntes = (int)$pdo->query('SELECT COUNT(*) FROM banco_talentos_cadastros')->fetchColumn();
    $rd = $rodar(fn() => $ctl->enviar(), $post($cpfD, $emailDe('desat')), ['curriculo' => $arquivo()]);
    $check($rd['status'] === 503 && $rd['redir'] === [] && str_contains($rd['html'], 'indisponível') && str_contains($rd['html'], 'não foi registrada') && $totalPorCpf($cpfD) === 0 && (int)$pdo->query('SELECT COUNT(*) FROM banco_talentos_cadastros')->fetchColumn() === $totalAntes, 'e-mail desativado: inscrição recusada (503), mensagem honesta e NADA gravado');
    $totalTk = $totalVerificacoes($id1);
    $rda = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpf1)]);
    $check($rda['status'] === 200 && $rda['html'] === $a1['html'] && $totalVerificacoes($id1) === $totalTk, 'e-mail desativado + "Já me inscrevi": mesma resposta genérica e nenhum token emitido');
    $registrar('"Já me inscrevi" com e-mail desativado responde "enviamos um link…" (texto genérico, por não revelar cadastro) mas nada é enviado: o candidato só percebe pela ausência do e-mail.');

    // 6f. mail.enabled = true com configuração INCOMPLETA (estado do local.php deste ambiente): emailDisponivel() valida a configuração efetiva e recusa
    //     a inscrição com o mesmo aviso honesto — nada é gravado, e a resposta pública não revela o que falta na infraestrutura.
    $usaMail(['enabled' => true]);
    $logNovo();
    $cpfC = $novoCpf();
    $emC = $emailDe('incompleta');
    $rc = $rodar(fn() => $ctl->enviar(), $post($cpfC, $emC), ['curriculo' => $arquivo()]);
    $logC = $logNovo();
    $logTudo .= $logC;
    $check($rc['status'] === 503 && $rc['redir'] === [] && $totalPorCpf($cpfC) === 0 && str_contains($rc['html'], 'não foi registrada'), 'enabled=true com SMTP incompleto: inscrição recusada (503) e NADA gravado — não aceita o que não consegue confirmar');
    $check(!str_contains($rc['html'], 'smtp') && !str_contains(strtolower($rc['html']), 'config') && !str_contains($rc['html'], '127.0.0.1') && !str_contains($logC, $emC), 'a resposta pública não expõe detalhes da infraestrutura de e-mail');
    $check(Mailer::pronto()['ok'] === false && Mailer::pronto()['etapa'] === Mailer::ETAPA_CONFIG, 'Mailer::pronto() distingue configuração incompleta (etapa "config")');
    $usaMail($cfgSmtp($portaOk));
    $check(Mailer::pronto()['ok'] === true, 'Mailer::pronto() aceita a configuração completa');

    // =========================================================================================================================================
    echo "7. Tentativas repetidas\n";
    $emails = [];
    BancoTalentosPublicController::$enviadorParaTeste = $capturador(true);
    // 7a. mesmo CPF: 5 por 15 min
    $cpfR = $novoCpf();
    $ipFixo = '10.150.' . random_int(1, 250) . '.7';
    $statusRepet = [];
    for ($i = 0; $i < 7; $i++) {
        $x = $rodar(fn() => $ctl->enviar(), $post($cpfR, $emailDe('rep' . $i)), ['curriculo' => $arquivo()], '10.151.' . random_int(1, 250) . '.' . ($i + 1));
        $statusRepet[] = $x['status'];
    }
    $criadosCpf[] = $cpfR;
    $aceitas = count(array_filter($statusRepet, static fn(int $s): bool => $s === 200));
    $check(array_slice($statusRepet, 5) === [429, 429] && $totalPorCpf($cpfR) === 1, 'mesmo CPF: a partir da 6ª tentativa em 15 min responde 429 (limite por CPF = 5); continua 1 cadastro');
    $check(count($emails) === 4, 'as tentativas bloqueadas não enviam e-mail; o e-mail já cadastrado também respeita o limite por destinatário (4/h): 5 tentativas aceitas → 4 e-mails');
    $limit429 = $rodar(fn() => $ctl->enviar(), $post($cpfR, $emailDe('rep')), ['curriculo' => $arquivo()], '10.151.9.9');
    $check($limit429['status'] === 429 && !str_contains($limit429['html'], $cpfR), 'a resposta 429 é genérica (não confirma nem nega o CPF)');
    // 7b. mesmo IP, CPFs diferentes: 8 por 15 min
    $emails = [];
    $ipUnico = '10.152.' . random_int(1, 250) . '.9';
    $statusIp = [];
    for ($i = 0; $i < 10; $i++) {
        $cpfI = $novoCpf();
        $x = $rodar(fn() => $ctl->enviar(), $post($cpfI, $emailDe('ip' . $i)), ['curriculo' => $arquivo()], $ipUnico);
        $criadosCpf[] = $cpfI;
        $statusIp[] = $x['status'];
    }
    $check(array_slice($statusIp, 8) === [429, 429] && count($emails) === 8, 'mesmo IP com CPFs diferentes: a partir da 9ª tentativa em 15 min responde 429 (limite por IP = 8)');
    // 7c. X-Forwarded-For forjado NÃO escolhe o IP do cliente (REMOTE_ADDR não é proxy confiável) e o limite por DESTINATÁRIO barra o e-mail-alvo repetido
    $emails = [];
    $ipAtacante = '10.153.' . random_int(1, 250) . '.9';
    $statusXff = [];
    $vitima = $emailDe('vitima');
    for ($i = 0; $i < 12; $i++) {
        $cpfI = $novoCpf();
        $x = $rodar(fn() => $ctl->enviar(), $post($cpfI, $vitima), ['curriculo' => $arquivo()], $ipAtacante, '203.0.113.' . ($i + 1));
        $criadosCpf[] = $cpfI;
        $statusXff[] = $x['status'];
    }
    $check(count($emails) === 4, 'mesmo e-mail-alvo com CPFs diferentes e X-Forwarded-For variável: no máximo 4 e-mails por hora ao destinatário (eram 12)');
    $check(array_slice($statusXff, 4) === array_fill(0, 8, 429), 'a partir da 5ª tentativa a resposta é 429 genérica (limite por destinatário e por IP real, não pelo cabeçalho forjado)');
    $_SERVER['REMOTE_ADDR'] = $ipAtacante;
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.77';
    $check(Security::clientIp() === $ipAtacante, 'Security::clientIp(): sem proxy confiável configurado, X-Forwarded-For é ignorado');
    $_SERVER['HTTP_CLIENT_IP'] = '198.51.100.9';
    $check(Security::clientIp() === $ipAtacante, 'Security::clientIp(): Client-IP nunca é usado');
    Security::$proxiesConfiaveisParaTeste = ['10.153.0.0/16'];
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 203.0.113.77';
    $check(Security::clientIp() === '203.0.113.77', 'proxy confiável explicitamente configurado: vale o último endereço NÃO confiável da cadeia (o prefixo forjado pelo cliente é ignorado)');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.77, 10.153.5.5';
    $check(Security::clientIp() === '203.0.113.77', 'cadeia com proxies confiáveis à direita: pula-os');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.77, lixo';
    $check(Security::clientIp() === $ipAtacante, 'cadeia malformada: fica com o endereço da conexão');
    $_SERVER['REMOTE_ADDR'] = '198.51.100.200';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.77';
    $check(Security::clientIp() === '198.51.100.200', 'conexão fora da lista de proxies confiáveis: cabeçalho ignorado');
    Security::$proxiesConfiaveisParaTeste = null;
    unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CLIENT_IP']);
    // 7d. "Já me inscrevi": 3 por CPF; 10 por IP
    $emails = [];
    $statusAc = [];
    for ($i = 0; $i < 5; $i++) {
        $statusAc[] = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpfR)], [], '10.154.' . random_int(1, 250) . '.' . ($i + 1))['status'];
    }
    $check(array_slice($statusAc, 3) === [429, 429], '"Já me inscrevi": a partir da 4ª tentativa do mesmo CPF em 15 min responde 429 (limite = 3)');
    $logTudo .= $logNovo();

    // =========================================================================================================================================
    echo "8. Reativação, renovação, atualização — quem gera e-mail\n";
    $emails = [];
    BancoTalentosPublicController::$enviadorParaTeste = $capturador(true);
    $cpfRe = $novoCpf();
    $emRe = $emailDe('reativa');
    $rRe = $service->cadastrar($service->validar($dados($mascara($cpfRe), $emRe), true)['dados'], $arquivo());
    $idRe = $rRe['cadastro_id'];
    $criadosCpf[] = $cpfRe;
    $service->confirmarCadastro($idRe);
    $check($emails === [], 'a camada de serviço não envia e-mail por si só (envio acontece no controlador)');
    $service->retirarConsentimento($idRe);
    $check($repo->find($idRe)['status'] === 'retirado' && $emails === [], 'retirada do consentimento: nenhum e-mail de confirmação ao candidato');
    $registrar('LACUNA: retirar o consentimento não gera e-mail/comprovante ao candidato (só a tela).');
    $fotoRe = $foto($idRe);
    $a = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpfRe)]);
    $check(count($emails) === 1 && $emails[0]['para'] === $emRe && $service->inspecionarToken($tokenDe($emails[0]['corpo']))['proposito'] === 'acesso', 'cadastro RETIRADO: "Já me inscrevi" envia o link de acesso ao e-mail cadastrado (caminho para reativar)');
    $_SESSION = $sessaoOriginal;
    $csrf = Security::csrfToken();
    $rodar(fn() => $ctl->verificarConfirmar($tokenDe($emails[0]['corpo'])), ['csrf' => $csrf]);
    $check(($_SESSION['bt_cadastro_id'] ?? 0) === $idRe, 'o link abre a sessão curta do candidato correto');
    $emails = [];
    $semConsent = $rodar(fn() => $ctl->renovar(), ['csrf' => $csrf]);
    $check($repo->find($idRe)['status'] === 'retirado', 'reativar sem marcar o consentimento não reativa');
    $rodar(fn() => $ctl->renovar(), ['csrf' => $csrf, 'consentimento' => '1']);
    $check($repo->find($idRe)['status'] === 'ativo' && $repo->find($idRe)['email'] === $emRe && $foto($idRe) === $fotoRe, 'reativação com consentimento explícito: cadastro volta a ATIVO, e-mail e dados inalterados');
    $cons = $repo->consentimentos($idRe);
    $check(count($cons) >= 3 && $cons[0]['acao'] === 'concedido', 'a reativação registra novo consentimento (histórico completo: concedido, retirado, concedido)');
    $check($emails === [], 'reativação/renovação não envia e-mail de confirmação');
    $registrar('LACUNA: reativação e renovação (e a atualização cadastral) não enviam e-mail de confirmação; só o aviso de vencimento (30 e 7 dias, rotina agendada) e os links de verificação/acesso existem.');
    $rodar(fn() => $ctl->atualizar(), $dados($mascara($cpfRe), $emRe, ['nome' => 'ZZEM Atualizado']) + ['csrf' => $csrf], []);
    $check($repo->find($idRe)['nome'] === 'ZZEM Atualizado' && $emails === [], 'atualização cadastral: dados gravados, sem e-mail de notificação (não há notificação prevista)');
    // 8a. troca do e-mail pela área do candidato: NÃO troca na hora; confirmação no novo endereço, aviso ao antigo
    $emNovo = $emailDe('trocado');
    $emails = [];
    $rodar(fn() => $ctl->atualizar(), $dados($mascara($cpfRe), $emNovo) + ['csrf' => $csrf], []);
    $check($repo->find($idRe)['email'] === $emRe, 'e-mail digitado diferente: o cadastro CONTINUA com o e-mail anterior até a confirmação');
    $check(count($emails) === 2 && $emails[0]['para'] === $emNovo && $emails[1]['para'] === $emRe, 'link de confirmação ao NOVO endereço e aviso ao endereço ANTERIOR');
    $tkE1 = $tokenDe($emails[0]['corpo'] ?? '');
    $check($tkE1 !== '' && ($service->inspecionarToken($tkE1)['proposito'] ?? '') === 'email' && $tokenDe($emails[1]['corpo'] ?? '') === '' && !str_contains((string)($emails[1]['corpo'] ?? ''), $emNovo), 'o aviso ao endereço anterior não traz link nem o novo endereço completo (só mascarado)');
    $check(str_contains((string)($emails[0]['corpo'] ?? ''), 'ignore esta mensagem') && str_contains((string)($emails[0]['corpo'] ?? ''), '2 horas'), 'o e-mail ao novo endereço informa validade (2 h) e orienta ignorar se não foi pedido');
    $check($rodar(fn() => $ctl->verificarForm($tkE1))['status'] === 200 && $repo->find($idRe)['email'] === $emRe, 'GET do link (leitor de e-mail/antivírus) não confirma nada');
    // token expirado não altera o cadastro
    $pdo->prepare('UPDATE banco_talentos_verificacoes SET expira_em = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE token_hash = ?')->execute([hash('sha256', $tkE1)]);
    $pe = $rodar(fn() => $ctl->verificarConfirmar($tkE1), ['csrf' => $csrf]);
    $check($pe['status'] === 410 && $repo->find($idRe)['email'] === $emRe, 'token de troca EXPIRADO: 410 e o e-mail não muda');
    // novo pedido → confirmação
    $emails = [];
    $rodar(fn() => $ctl->atualizar(), $dados($mascara($cpfRe), $emNovo) + ['csrf' => $csrf], []);
    $tkE2 = $tokenDe($emails[0]['corpo'] ?? '');
    $emails = [];
    $pc = $rodar(fn() => $ctl->verificarConfirmar($tkE2), ['csrf' => $csrf]);
    $check($pc['status'] === 200 && str_contains($pc['html'], 'E-mail atualizado') && $repo->find($idRe)['email'] === $emNovo, 'confirmação no novo endereço: e-mail trocado');
    $check(count($emails) === 1 && $emails[0]['para'] === $emRe && !str_contains($emails[0]['corpo'], $emNovo), 'o endereço ANTERIOR é notificado da alteração (endereço novo só mascarado)');
    $pr = $rodar(fn() => $ctl->verificarConfirmar($tkE2), ['csrf' => $csrf]);
    $check($pr['status'] === 410 && $repo->find($idRe)['email'] === $emNovo, 'token de troca REUTILIZADO: 410 e nada muda');
    $hist = $pdo->prepare("SELECT evento, detalhe FROM banco_talentos_historico WHERE cadastro_id = ? AND evento IN ('troca_email_solicitada','email_alterado')");
    $hist->execute([$idRe]);
    $hh = $hist->fetchAll(PDO::FETCH_ASSOC);
    $check(count($hh) >= 3 && count(array_filter($hh, static fn(array $h): bool => str_contains((string)$h['detalhe'], $emNovo) || str_contains((string)$h['detalhe'], $emRe))) === 0, 'auditoria: solicitação(ões) e alteração no histórico, com endereços mascarados');
    // mais de uma troca em aberto: confirmar uma invalida as demais; o limite por cadastro (3/dia) bloqueia a 4ª
    $emails = [];
    $rodar(fn() => $ctl->atualizar(), $dados($mascara($cpfRe), $emailDe('t3')) + ['csrf' => $csrf], []);
    $rodar(fn() => $ctl->atualizar(), $dados($mascara($cpfRe), $emailDe('t4')) + ['csrf' => $csrf], []);
    $check(count($emails) === 2 && $repo->find($idRe)['email'] === $emNovo, 'limite de trocas por cadastro: a 4ª solicitação do dia não envia nada e não altera o e-mail');
    $check(($service->solicitarTrocaEmail($idRe, 'sem-arroba')['situacao'] ?? '') === 'invalido' && ($service->solicitarTrocaEmail($idRe, $emNovo)['situacao'] ?? '') === 'igual' && ($service->solicitarTrocaEmail($idRe, $emailDe('lim'), static fn(string $e): bool => false)['situacao'] ?? '') === 'limite', 'troca: e-mail inválido, igual ao atual e limite por destinatário não emitem token');
    $emRe = $emNovo; // e-mail vigente a partir daqui

    // 8b. inativação do RH: o candidato NÃO a desfaz; vencimento comum continua renovável
    $inativadoPor = (int)$pdo->query('SELECT id FROM usuarios ORDER BY id LIMIT 1')->fetchColumn();
    if ($inativadoPor > 0) {
        $service->inativarPeloRh($idRe, $inativadoPor, 'ZZEM teste de intervenção');
        $c8 = $repo->find($idRe);
        $check($c8['status'] === 'inativo' && (int)$c8['bloqueio_rh'] === 1 && BancoTalentosService::situacao($c8)['chave'] === 'inativo_rh', 'o RH inativa: status inativo + bloqueio_rh; situação "Inativado pelo RH" (distinta de vencido)');
        $solic = $service->solicitarAcessoPorCpf($cpfRe);
        $sess = $solic !== null ? $service->usarToken($solic['token']) : null;
        $check($sess !== null && $service->renovar($idRe, true) === false && $repo->find($idRe)['status'] === 'inativo', 'o candidato acessa a área, mas "renovar" NÃO reativa o cadastro inativado pelo RH');
        $_SESSION['bt_cadastro_id'] = $idRe;
        $_SESSION['bt_sessao_ate'] = time() + 600;
        $rb = $rodar(fn() => $ctl->renovar(), ['csrf' => $csrf, 'consentimento' => '1']);
        $check($repo->find($idRe)['status'] === 'inativo' && str_contains((string)($_SESSION['bt_flash'] ?? ''), 'inativado pelo RH'), 'pela tela: mensagem clara e o cadastro segue inativo');
        $check(str_contains($rodar(fn() => $ctl->minhaArea())['html'], 'inativado pelo RH') && !str_contains($rodar(fn() => $ctl->minhaArea())['html'], 'minha-area/renovar'), 'a área do candidato esconde o formulário de renovação e explica a situação');
        $service->processarVencimentos(null, static fn(): array => ['ok' => true, 'etapa' => 'ok']);
        $check($repo->find($idRe)['status'] === 'inativo' && (int)$repo->find($idRe)['bloqueio_rh'] === 1, 'rotina de vencimento não altera o cadastro bloqueado');
        $check($service->reativarPeloRh($idRe, $inativadoPor, 'ZZEM reativação') === true && $repo->find($idRe)['status'] === 'ativo' && (int)$repo->find($idRe)['bloqueio_rh'] === 0, 'reativação MANUAL pelo RH: volta a ativo (validade vigente) e remove o bloqueio');
        $check($service->reativarPeloRh($idRe, $inativadoPor, 'x') === false, 'reativar de novo (sem bloqueio) não faz nada');
        // vencimento comum: inativo SEM bloqueio, o candidato renova
        $pdo->prepare("UPDATE banco_talentos_cadastros SET expira_em = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE id = ?")->execute([$idRe]);
        $service->processarVencimentos(null, static fn(): array => ['ok' => true, 'etapa' => 'ok']);
        $cv = $repo->find($idRe);
        $check($cv['status'] === 'inativo' && (int)$cv['bloqueio_rh'] === 0 && BancoTalentosService::situacao($cv)['chave'] === 'inativo', 'vencimento comum: inativo sem bloqueio (situação "vencido")');
        $check($service->renovar($idRe, true) === true && $repo->find($idRe)['status'] === 'ativo', 'vencido: o candidato renova normalmente (comportamento preservado)');
        $hr = $pdo->prepare("SELECT COUNT(*) FROM banco_talentos_historico WHERE cadastro_id = ? AND evento = 'reativado_rh' AND usuario_id = ?");
        $hr->execute([$idRe, $inativadoPor]);
        $check((int)$hr->fetchColumn() === 1, 'a reativação do RH fica no histórico com o usuário responsável');
    }
    $logTudo .= $logNovo();

    // =========================================================================================================================================
    echo "9. URL do link — só app.base_url configurada, nunca o cabeçalho Host\n";
    $emails = [];
    BancoTalentosPublicController::$enviadorParaTeste = $capturador(true);
    $_SERVER['HTTP_HOST'] = 'atacante.invalid';
    $_SERVER['HTTP_X_FORWARDED_HOST'] = 'atacante.invalid';
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
    $usaMail($cfgSmtp($portaOk));
    putenv('RH_TEST_BASE_URL=https://portal.exemplo.invalid');
    $cpfL = $novoCpf();
    $service->cadastrar($service->validar($dados($mascara($cpfL), $emailDe('linkfixo')), true)['dados'], $arquivo());
    $criadosCpf[] = $cpfL;
    $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpfL)], [], '10.155.' . random_int(1, 250) . '.3');
    $linkFixo = $emails[0]['corpo'] ?? '';
    $check(str_contains($linkFixo, 'https://portal.exemplo.invalid/banco-de-talentos/verificar/') && !str_contains($linkFixo, 'atacante.invalid'), 'Host/X-Forwarded-Host malicioso: o link usa SÓ a URL-base configurada');
    $check(!str_contains($linkFixo, $cpfL) && preg_match('#^Olá!#', $linkFixo) === 1, 'o corpo do e-mail de acesso é texto simples, sem CPF');
    $corpoAviso = $service->corpoAviso('ZZEM Fulano da Silva', date('Y-m-d', strtotime('+20 days')), 30, (string)Config::baseUrlParaLinks());
    $check(str_contains($corpoAviso, 'https://portal.exemplo.invalid/banco-de-talentos/acesso') && !str_contains($corpoAviso, 'verificar/') && !str_contains($corpoAviso, 'Silva') && !str_contains($corpoAviso, $cpf1), 'aviso de vencimento: link para a página de acesso (não carrega token), só o primeiro nome, sem CPF');
    // URL-base ausente / inválida: falha segura (nada enviado, nada gravado, sem fallback para o Host)
    foreach (['' => 'ausente', 'https://u:p@x.invalid' => 'com credenciais', 'javascript:alert(1)' => 'esquema inválido', 'https://x.invalid/?a=b' => 'com query', 'https://atacante invalid' => 'com espaço'] as $ruim => $rotuloRuim) {
        putenv('RH_TEST_BASE_URL=' . $ruim);
        $emails = [];
        $logNovo();
        $cpfU = $novoCpf();
        $ru = $rodar(fn() => $ctl->enviar(), $post($cpfU, $emailDe('url')), ['curriculo' => $arquivo()]);
        $cpfK = $novoCpf();
        $service->cadastrar($service->validar($dados($mascara($cpfK), $emailDe('urlk')), true)['dados'], $arquivo());
        $criadosCpf[] = $cpfK;
        $emails = [];
        $ra = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpfK)], [], '10.156.' . random_int(1, 250) . '.3');
        $lu = $logNovo();
        $logTudo .= $lu;
        $check(Config::baseUrlParaLinks() === null && $ru['status'] === 503 && $totalPorCpf($cpfU) === 0 && $emails === [] && $ra['status'] === 200, "URL-base {$rotuloRuim}: inscrição recusada (503), recuperação genérica, nenhum e-mail enviado");
    }
    $check(Config::validarBaseUrl('http://portal.exemplo.invalid', 'production') === null && Config::validarBaseUrl('http://localhost:8010/rh') === 'http://localhost:8010/rh' && Config::validarBaseUrl('https://portalrh.appmadeplant.com/') === 'https://portalrh.appmadeplant.com', 'Config::validarBaseUrl: aceita https de produção e http só em localhost; normaliza a barra final');
    // aviso de vencimento sem URL-base: nada enviado nem registrado como enviado
    putenv('RH_TEST_BASE_URL=');
    $envs = [];
    $rv = $service->processarVencimentos(null, static function (string $p, string $a, string $c) use (&$envs): array { $envs[] = $p; return ['ok' => true, 'etapa' => 'ok']; });
    $check($envs === [] && $rv['avisos_enviados'] === 0, 'sem URL-base confiável a rotina de vencimento não envia avisos (nada registrado como enviado)');
    putenv('RH_TEST_BASE_URL=http://localhost');
    unset($_SERVER['HTTP_HOST'], $_SERVER['HTTP_X_FORWARDED_HOST'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    $_SERVER = $serverOriginal;
    $logTudo .= $logNovo();

    // =========================================================================================================================================
    echo "9b. Limite por destinatário — recuperação e reenvio\n";
    $emails = [];
    BancoTalentosPublicController::$enviadorParaTeste = $capturador(true);
    $cpfDst = $novoCpf();
    $emDst = $emailDe('dest');
    $service->cadastrar($service->validar($dados($mascara($cpfDst), $emDst), true)['dados'], $arquivo());
    $criadosCpf[] = $cpfDst;
    $stDst = [];
    for ($i = 0; $i < 7; $i++) {
        $stDst[] = $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpfDst)], [], '10.157.' . random_int(1, 250) . '.' . ($i + 1))['html'];
    }
    $check(count($emails) >= 1 && count($emails) <= 4, 'recuperação repetida: nunca passa de 4 e-mails por hora ao mesmo destinatário');
    // CPFs diferentes cujo e-mail CADASTRADO é o mesmo: o limite vale para o endereço, não para o CPF
    $emails = [];
    $alvo = $emailDe('alvo');
    $cpfsAlvo = [];
    for ($i = 0; $i < 6; $i++) {
        $cpfX = $novoCpf();
        $cpfsAlvo[] = $cpfX;
        $service->cadastrar($service->validar($dados($mascara($cpfX), $alvo), true)['dados'], $arquivo());
        $criadosCpf[] = $cpfX;
    }
    $logNovo();
    foreach ($cpfsAlvo as $i => $cpfX) {
        $rodar(fn() => $ctl->acessoSolicitar(), ['csrf' => $csrf, 'cpf' => $mascara($cpfX)], [], '10.158.' . random_int(1, 250) . '.' . ($i + 1));
    }
    $check(count($emails) === 4, 'vários CPFs com o mesmo e-mail cadastrado: só 4 e-mails por hora chegam a esse destinatário');
    $logTudo .= $logNovo();

    // =========================================================================================================================================
    echo "9c. Apropriação de cadastro por CPF — o que NÃO muda e o que expira\n";
    $emails = [];
    $cpfAp = $novoCpf();
    $emDono = $emailDe('dono');
    $rAp = $service->cadastrar($service->validar($dados($mascara($cpfAp), $emDono, ['nome' => 'ZZEM Dono Legitimo']), true)['dados'], $arquivo());
    $idAp = $rAp['cadastro_id'];
    $criadosCpf[] = $cpfAp;
    $fotoAp = $foto($idAp);
    // 1) ATIVO: quem só conhece o CPF não altera nem substitui nada
    $service->confirmarCadastro($idAp);
    $fotoAtivo = $foto($idAp);
    $rodar(fn() => $ctl->enviar(), $post($cpfAp, $emailDe('golpista'), ['nome' => 'ZZEM Golpista']), ['curriculo' => $arquivo()]);
    $check($foto($idAp) === $fotoAtivo && $repo->find($idAp)['status'] === 'ativo' && ($emails[0]['para'] ?? '') === $emDono, 'cadastro ATIVO: nova inscrição com o CPF não altera dados e o link só vai ao e-mail do titular');
    // 2) PENDENTE recente: não é substituído
    $cpfPe = $novoCpf();
    $rPe = $service->cadastrar($service->validar($dados($mascara($cpfPe), $emailDe('pend1'), ['nome' => 'ZZEM Pendente Original']), true)['dados'], $arquivo());
    $criadosCpf[] = $cpfPe;
    $fotoPe = $foto($rPe['cadastro_id']);
    $rodar(fn() => $ctl->enviar(), $post($cpfPe, $emailDe('pend2'), ['nome' => 'ZZEM Pendente Intruso']), ['curriculo' => $arquivo()]);
    $check($foto($rPe['cadastro_id']) === $fotoPe, 'pendente RECENTE: dados não são substituídos por quem apenas informou o CPF');
    // 3) PENDENTE abandonado (> 7 dias): quem se inscreve de novo (com e-mail que ele controla) substitui os dados NÃO verificados
    $pdo->prepare('UPDATE banco_talentos_cadastros SET created_at = DATE_SUB(NOW(), INTERVAL 10 DAY) WHERE id = ?')->execute([$rPe['cadastro_id']]);
    $emails = [];
    $emDono2 = $emailDe('pend3');
    $rodar(fn() => $ctl->enviar(), $post($cpfPe, $emDono2, ['nome' => 'ZZEM Pendente Novo']), ['curriculo' => $arquivo()]);
    $cPe = $repo->find($rPe['cadastro_id']);
    $check($cPe['status'] === 'pendente' && $cPe['email'] === $emDono2 && $cPe['nome'] === 'ZZEM Pendente Novo' && $totalPorCpf($cpfPe) === 1, 'pendente ABANDONADO (>7 dias, nunca confirmado): é substituído pela nova inscrição — o CPF não fica bloqueado indefinidamente');
    $check(count($emails) === 1 && $emails[0]['para'] === $emDono2 && $tokensVigentes($rPe['cadastro_id']) === 1, 'a confirmação vai ao e-mail NOVO e só o token novo vale');
    // 4) inativo / retirado nunca são substituídos
    $pdo->prepare("UPDATE banco_talentos_cadastros SET status = 'retirado', created_at = DATE_SUB(NOW(), INTERVAL 30 DAY) WHERE id = ?")->execute([$idAp]);
    $fotoRet = $foto($idAp);
    $rodar(fn() => $ctl->enviar(), $post($cpfAp, $emailDe('golpista2'), ['nome' => 'ZZEM Golpista']), ['curriculo' => $arquivo()]);
    $check($foto($idAp) === $fotoRet && $repo->find($idAp)['status'] === 'retirado', 'cadastro com consentimento RETIRADO (ou inativo): nunca é substituído nem reativado por nova inscrição');
    $logTudo .= $logNovo();

    // =========================================================================================================================================
    echo "10. Verificação final de logs\n";
    $check(!str_contains($logTudo, $SENHA) && !str_contains($logTudo, 'verificar/') && preg_match('/[a-f0-9]{64}/', $logTudo) !== 1, 'em TODO o ciclo, o log não recebeu a senha SMTP, link de verificação nem token (em claro ou como hash de 64 hex)');
    $linhasPii = array_filter(explode("\n", $logTudo), static function (string $l) use ($criadosCpf, $mascara): bool {
        foreach ($criadosCpf as $c) {
            if (str_contains($l, $c) || str_contains($l, $mascara($c))) {
                return true;
            }
        }
        return str_contains($l, 'zzem.') || str_contains($l, 'ZZEM');
    });
    $linhasForaDoAviso = array_filter($linhasPii, static fn(string $l): bool => !str_contains($l, '"php_error"'));
    $check($linhasForaDoAviso === [], 'os registros próprios do Banco de Talentos e do Mailer (fora de avisos do PHP) nunca contêm CPF, e-mail nem nome do candidato');
    if ($linhasPii !== []) {
        $registrar('Registros de log com dados pessoais de candidato neste ciclo: ' . count($linhasPii) . ' (todos de avisos do PHP capturados pelo tratador global, ver RISCO de log acima).');
    }
} catch (Throwable $e) {
    $falhas[] = get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    fwrite(STDERR, '  [ERRO] ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
} finally {
    putenv('RH_TEST_MAIL_CONFIG');
    BancoTalentosPublicController::$enviadorParaTeste = null;
    BancoTalentosPublicController::$redirecionamentos = null;
    $_SESSION = $sessaoOriginal;
    $_POST = $postOriginal;
    $_FILES = $filesOriginal;
    foreach ($procs as [$p, $pipes]) {
        @proc_terminate($p);
        foreach ($pipes as $pp) {
            @fclose($pp);
        }
        @proc_close($p);
    }
    $limpa = $pdo->prepare('SELECT id, curriculo_arquivo FROM banco_talentos_cadastros WHERE cpf = ?');
    foreach (array_unique($criadosCpf) as $c) {
        $limpa->execute([$c]);
        foreach ($limpa->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            if (!empty($linha['curriculo_arquivo'])) {
                @unlink($dirCv . DIRECTORY_SEPARATOR . basename((string)$linha['curriculo_arquivo']));
            }
            $pdo->prepare('DELETE FROM banco_talentos_cadastros WHERE id = ?')->execute([(int)$linha['id']]);
        }
    }
    foreach (glob($tmp . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmp);
}

if ($riscos !== []) {
    echo "\nRISCOS/LACUNAS CARACTERIZADOS (comportamento atual; não reprovam o teste):\n";
    foreach ($riscos as $i => $r) {
        echo '  ' . ($i + 1) . '. ' . $r . "\n";
    }
}
if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nBANCO_TALENTOS_EMAILS_OK\n";

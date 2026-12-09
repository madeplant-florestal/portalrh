<?php

/**
 * Integração — diagnóstico TEMPORÁRIO de IP (GET /admin/usuarios/supervisor/ip), contra um servidor HTTP REAL local.
 *   - anônimo → redirecionado ao login, sem dados; admin comum e perfil sem admin → 403, sem dados; só Supervisor Geral (lido do banco) vê;
 *   - resposta com Cache-Control: no-store e JSON com REMOTE_ADDR, X-Real-IP, X-Forwarded-For (informativos) e Security::clientIp();
 *   - cabeçalhos forjados aparecem como informativos e NÃO alteram o IP reconhecido nem a chave de limite;
 *   - nada é gravado: os valores forjados não aparecem no log do dia nem na auditoria; o método não chama Logger/AuditLog/SQL de escrita.
 * Não imprime IPs, cookies nem tokens. Usuários ZZ...@teste.local criados e removidos aqui. Quando a ferramenta for removida, remova este teste junto.
 */

require __DIR__ . '/../../app/core/bootstrap.php';
require_once __DIR__ . '/lib/ResiduosTeste.php';

$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};
$raiz = dirname(__DIR__, 2);
$pdo = Database::conn();
ResiduosTeste::garantirAmbienteDeTeste($pdo);
if (!function_exists('curl_init')) {
    echo "IGNORADO: extensão curl ausente\n";
    exit(0);
}

$sufixo = bin2hex(random_bytes(4));
$senha = 'Zz!' . bin2hex(random_bytes(8));
$hash = password_hash($senha, PASSWORD_BCRYPT);
$mk = static function (string $papel, string $role, bool $supervisor) use ($sufixo, $hash, $pdo): string {
    $email = "zzipd{$sufixo}.{$papel}@teste.local";
    $id = User::create('ZZ IPD ' . $papel, $email, $hash, $role);
    User::setActiveStatus($id, true);
    $pdo->prepare('UPDATE usuarios SET email_verified_at = COALESCE(email_verified_at, NOW()), is_supervisor = ? WHERE id = ?')->execute([$supervisor ? 1 : 0, $id]);
    return $email;
};
$usuarios = ['super' => $mk('super', 'admin', true), 'admin' => $mk('admin', 'admin', false), 'viewer' => $mk('viewer', 'viewer', false)];

$porta = 8150 + random_int(0, 80);
$base = "http://127.0.0.1:{$porta}";
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$porta}", '-t', $raiz . '/public'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesSrv);

/** @return array{status:int,cab:string,corpo:string,destino:string} */
$req = static function (string $url, string $jar, array $cabecalhos = [], ?array $post = null) use ($base): array {
    $ch = curl_init($base . $url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_USERAGENT => 'rh-teste-ip-diagnostico', CURLOPT_HTTPHEADER => $cabecalhos, CURLOPT_TIMEOUT => 20]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $bruto = (string)curl_exec($ch);
    $corte = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $r = ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'cab' => substr($bruto, 0, $corte), 'corpo' => substr($bruto, $corte), 'destino' => (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL)];
    curl_close($ch);
    return $r;
};
$entrar = static function (string $email) use ($req, $senha): string {
    $jar = tempnam(sys_get_temp_dir(), 'ipd');
    $pag = $req('/admin/login', $jar);
    preg_match('/name="csrf_token" value="([^"]+)"/', $pag['corpo'], $m);
    $req('/admin/login', $jar, [], ['csrf_token' => $m[1] ?? '', 'email' => $email, 'password' => $senha]);
    return $jar;
};
$hojeLog = $raiz . '/storage/logs/app-' . date('Y-m-d') . '.jsonl';

try {
    for ($i = 0; $i < 60; $i++) {
        usleep(150000);
        if (@file_get_contents($base . '/admin/login', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 2]])) !== false) {
            break;
        }
    }
    $rota = '/admin/usuarios/supervisor/ip';

    // 1. anônimo
    $anon = $req($rota, tempnam(sys_get_temp_dir(), 'ipd'));
    $check($anon['status'] === 302 && str_contains($anon['destino'], '/login') && !str_contains($anon['corpo'], 'REMOTE_ADDR'), '(autorização) anônimo é redirecionado ao login e não recebe dados');

    // 2. admin comum e perfil sem admin
    foreach (['admin' => 'admin comum (sem Supervisor Geral)', 'viewer' => 'perfil sem admin'] as $papel => $rotulo) {
        $r = $req($rota, $entrar($usuarios[$papel]));
        $check($r['status'] === 403 && !str_contains($r['corpo'], 'REMOTE_ADDR') && !str_contains($r['corpo'], 'clientIp'), "(autorização) {$rotulo}: 403 sem dados");
    }

    // 3. Supervisor Geral
    $jar = $entrar($usuarios['super']);
    $auditoriaAntes = (int)$pdo->query('SELECT COUNT(*) FROM auditoria_usuarios')->fetchColumn();
    $ok = $req($rota, $jar);
    $j = json_decode($ok['corpo'], true);
    $check($ok['status'] === 200 && is_array($j), '(supervisor) 200 com JSON');
    $check(preg_match('/^Cache-Control:\s*.*no-store/mi', $ok['cab']) === 1, '(supervisor) Cache-Control: no-store');
    $check(isset($j['REMOTE_ADDR']['valor'], $j['HTTP_X_REAL_IP'], $j['HTTP_X_FORWARDED_FOR'], $j['Security::clientIp()']), '(supervisor) traz REMOTE_ADDR, X-Real-IP, X-Forwarded-For e Security::clientIp()');
    $check(array_key_exists('valor', $j['HTTP_X_REAL_IP']) && $j['HTTP_X_REAL_IP']['valor'] === null && $j['HTTP_X_FORWARDED_FOR']['valor'] === null, '(supervisor) sem cabeçalhos de proxy: valores nulos');
    $check(($j['clientIp_igual_REMOTE_ADDR'] ?? false) === true && $j['Security::clientIp()'] === $j['REMOTE_ADDR']['valor'], '(supervisor) sem proxy confiável: clientIp() = REMOTE_ADDR');
    $check(str_contains((string)$j['REMOTE_ADDR']['confianca'], 'confiável') && str_contains((string)$j['HTTP_X_FORWARDED_FOR']['confianca'], 'informativo') && str_contains((string)$j['HTTP_X_REAL_IP']['confianca'], 'informativo'), '(supervisor) indica o que é confiável e o que é somente informativo');
    $check(($j['security.trusted_proxies']['REMOTE_ADDR_esta_na_lista'] ?? true) === false, '(supervisor) REMOTE_ADDR fora de security.trusted_proxies (lista vazia no teste)');

    // 4. cabeçalhos forjados: informativos, sem efeito
    $m1 = '203.0.113.' . random_int(10, 99);
    $m2 = '198.51.100.' . random_int(10, 99);
    $forjado = $req($rota, $jar, ["X-Forwarded-For: {$m1}", "X-Real-IP: {$m2}"]);
    $f = json_decode($forjado['corpo'], true);
    $check(is_array($f) && $f['HTTP_X_FORWARDED_FOR']['valor'] === $m1 && $f['HTTP_X_REAL_IP']['valor'] === $m2, '(forjado) X-Forwarded-For e X-Real-IP aparecem apenas como informativos');
    $check($f['Security::clientIp()'] === $j['Security::clientIp()'] && $f['chave_do_limite_hash_curto'] === $j['chave_do_limite_hash_curto'], '(forjado) o IP reconhecido e a chave de limite NÃO mudam');
    $longo = $req($rota, $jar, ['X-Forwarded-For: ' . str_repeat('9', 600)]);
    $check(mb_strlen((string)(json_decode($longo['corpo'], true)['HTTP_X_FORWARDED_FOR']['valor'] ?? '')) <= 200, '(forjado) valor de cabeçalho é truncado em 200 caracteres');

    // 5. nada gravado
    $check((int)$pdo->query('SELECT COUNT(*) FROM auditoria_usuarios')->fetchColumn() === $auditoriaAntes, '(sem gravação) a consulta não cria registros de auditoria');
    $log = is_file($hojeLog) ? (string)file_get_contents($hojeLog) : '';
    $check(!str_contains($log, $m1) && !str_contains($log, $m2), '(sem gravação) valores dos cabeçalhos não aparecem no log persistente');
    $trecho = (string)(preg_match('/public function ipDiagnostico\(\): void(.*?)\n    public function ensure\(\)/s', (string)file_get_contents($raiz . '/app/controllers/AdminSupervisorController.php'), $mm) ? $mm[1] : '');
    $check($trecho !== '' && !preg_match('/Logger::|AuditLog::|->exec\(|->prepare\(|rateLimit|\$_SESSION\s*\[[^\]]+\]\s*=|setcookie/', $trecho), '(sem gravação) o método não chama Logger, AuditLog, SQL, limitador, sessão ou cookie');
} finally {
    proc_terminate($srv);
    proc_close($srv);
    $st = $pdo->prepare('SELECT id FROM usuarios WHERE email LIKE ?');
    $st->execute(["zzipd{$sufixo}.%@teste.local"]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->prepare('DELETE FROM auditoria_usuarios WHERE target_usuario_id = ? OR actor_usuario_id = ?')->execute([$id, $id]);
        $pdo->prepare('DELETE FROM usuario_permissoes WHERE usuario_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
    }
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nIP_DIAGNOSTICO_OK\n";

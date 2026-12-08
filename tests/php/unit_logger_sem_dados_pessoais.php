<?php

/**
 * Unitário — o Logger e o tratador global de erros (bootstrap.php) não gravam dados pessoais, segredos nem conteúdo de formulário.
 * Cobre POST/GET/cookies/cabeçalhos/URL com token, campos DESCONHECIDOS (a regra é de lista permitida, não de nomes conhecidos), formulários do
 * Banco de Talentos, candidatura pública e login, avisos do PHP (com e sem "@"), mensagens de exceção/SQL e o scrub() isolado.
 * Nada vai a rede; só lê o trecho NOVO de storage/logs/app-AAAA-MM-DD.jsonl.
 */
require __DIR__ . '/../../app/core/bootstrap.php';

$falhas = [];
$check = static function (bool $c, string $m) use (&$falhas): void {
    if (!$c) {
        $falhas[] = $m;
        fwrite(STDERR, "  [FALHOU] {$m}\n");
    } else {
        echo "  [ok] {$m}\n";
    }
};

$logPath = STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app-' . date('Y-m-d') . '.jsonl';
$tam = is_file($logPath) ? filesize($logPath) : 0;
$novo = static function () use ($logPath, &$tam): string {
    clearstatcache();
    $atual = is_file($logPath) ? filesize($logPath) : 0;
    $txt = $atual > $tam ? (string)file_get_contents($logPath, false, null, $tam, $atual - $tam) : '';
    $tam = $atual;
    return $txt;
};

$segredos = [
    'cpf' => '123.456.789-09', 'cpf_puro' => '12345678909', 'nome' => 'ZZLOG Fulano Sigiloso', 'email' => 'zzlog.pessoa@exemplo-privado.invalid',
    'senha' => 'ZZ-senha-super-secreta', 'tokenhex' => str_repeat('ab', 32), 'campo' => 'ZZ-valor-de-campo-desconhecido', 'cookie' => 'ZZ-cookie-de-sessao',
    'auth' => 'Bearer ZZ-credencial', 'experiencia' => 'ZZ experiência profissional detalhada', 'nasc' => '1990-01-31', 'tel' => '(67) 99999-0001',
];

$sv = $_SERVER;
$po = $_POST;
$ge = $_GET;
$ck = $_COOKIE;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/banco-de-talentos/verificar/' . $segredos['tokenhex'] . '?cpf=' . $segredos['cpf_puro'] . '&email=' . urlencode($segredos['email']);
$_SERVER['HTTP_COOKIE'] = 'PHPSESSID=' . $segredos['cookie'];
$_SERVER['HTTP_AUTHORIZATION'] = $segredos['auth'];
$_SERVER['HTTP_X_API_KEY'] = $segredos['campo'];
$_SERVER['HTTP_REFERER'] = 'https://site.invalid/acesso?token=' . $segredos['tokenhex'] . '&cpf=' . $segredos['cpf_puro'];
$_SERVER['REMOTE_ADDR'] = '10.9.9.9';
$_POST = [
    'cpf' => $segredos['cpf'], 'nome' => $segredos['nome'], 'email' => $segredos['email'], 'telefone' => $segredos['tel'], 'senha' => $segredos['senha'],
    'experiencia' => $segredos['experiencia'], 'campo_que_ninguem_listou' => $segredos['campo'], 'data_nascimento' => $segredos['nasc'],
    'csrf' => 'ZZ-csrf', 'curriculo_texto' => $segredos['campo'], 'nome_completo' => $segredos['nome'], 'respostas' => ['p1' => $segredos['campo']],
];
$_GET = ['token' => $segredos['tokenhex'], 'cpf' => $segredos['cpf_puro'], 'qualquer' => $segredos['campo']];
$_COOKIE = ['PHPSESSID' => $segredos['cookie']];

$semSegredos = static function (string $log) use ($segredos): array {
    $vazou = [];
    foreach ($segredos as $k => $v) {
        if (str_contains($log, $v) || str_contains($log, json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $v)) {
            $vazou[] = $k;
        }
    }
    return $vazou;
};

try {
    echo "1. Aviso do PHP durante um POST com dados pessoais (tratador global)\n";
    $novo();
    trigger_error('aviso de teste sem dado pessoal', E_USER_WARNING);
    $log = $novo();
    $check($log !== '' && str_contains($log, 'aviso de teste'), 'o aviso (sem @) é registrado para diagnóstico');
    $check($semSegredos($log) === [], 'o registro não contém CPF, nome, e-mail, telefone, senha, token, cookie, credencial nem NENHUM valor de formulário' . (($v = $semSegredos($log)) ? ' — vazou: ' . implode(',', $v) : ''));
    $check(str_contains($log, 'post_keys') && str_contains($log, 'campo_que_ninguem_listou'), 'só os NOMES dos campos são registrados (útil para diagnóstico), nunca os valores');
    $check(!str_contains($log, 'HTTP_COOKIE') && !str_contains($log, 'HTTP_AUTHORIZATION') && !str_contains($log, 'HTTP_X_API_KEY'), 'cabeçalhos (cookie, autorização, chaves) não são registrados; só uma lista permitida');
    $check(str_contains($log, '/banco-de-talentos/verificar/{token}') && !str_contains($log, 'cpf='), 'a URL é registrada só pelo caminho, com segmentos de token mascarados e sem query string');

    echo "2. Aviso suprimido com @ não é registrado\n";
    $novo();
    @trigger_error('aviso suprimido ZZ', E_USER_WARNING);
    $check($novo() === '', 'o tratador respeita error_reporting(): "@" não gera registro (nem carrega contexto)');

    echo "3. Registro explícito: mensagens e contexto\n";
    $novo();
    Logger::error('Falha com ' . $segredos['email'] . ' CPF ' . $segredos['cpf'] . ' token ' . $segredos['tokenhex'], [
        'cadastro_id' => 7, 'cpf' => $segredos['cpf'], 'email' => $segredos['email'], 'detalhe' => ['nome' => $segredos['nome'], 'senha' => $segredos['senha']],
    ]);
    $log = $novo();
    $check($semSegredos($log) === [], 'mensagem e contexto: e-mail, CPF, token, nome e senha são mascarados/removidos' . (($v = $semSegredos($log)) ? ' — vazou: ' . implode(',', $v) : ''));
    $check(str_contains($log, '"cadastro_id":7'), 'identificadores técnicos (id) continuam disponíveis para diagnóstico');
    $novo();
    try {
        throw new RuntimeException("SQLSTATE[23000]: Duplicate entry '" . $segredos['cpf_puro'] . "' for key 'uk_cpf' (" . $segredos['email'] . ')');
    } catch (Throwable $e) {
        Logger::exception($e, 'ERROR', ['controller' => 'Teste']);
    }
    $log = $novo();
    $check($semSegredos($log) === [] && str_contains($log, 'Duplicate entry') && str_contains($log, 'uk_cpf'), 'exceção SQL: o valor duplicado e o e-mail são mascarados; a chave violada continua visível');

    echo "4. scrub() isolado\n";
    $check(Logger::scrub('joao.silva@empresa.com.br') === '***@empresa.com.br', 'e-mail → ***@domínio');
    $check(!str_contains(Logger::scrub('CPF 123.456.789-09 e 12345678909'), '789'), 'CPF formatado e só dígitos são removidos');
    $check(Logger::scrub('abc ' . str_repeat('a1', 32) . ' fim') === 'abc [token] fim', 'hexadecimal de 64 caracteres (token/hash) → [token]');
    $check(Logger::scrub('Mensagem comum sem dado pessoal, id 42') === 'Mensagem comum sem dado pessoal, id 42', 'texto técnico sem dado pessoal passa intacto');

    echo "5. Contexto de requisição para os formulários públicos e o login\n";
    foreach (['/candidatura/enviar' => 'candidatura pública', '/login' => 'login', '/banco-de-talentos/enviar' => 'Banco de Talentos'] as $uri => $rotulo) {
        $_SERVER['REQUEST_URI'] = $uri . '?cpf=' . $segredos['cpf_puro'];
        $novo();
        trigger_error('aviso em ' . $rotulo, E_USER_WARNING);
        $log = $novo();
        $check($log !== '' && $semSegredos($log) === [], "{$rotulo}: aviso durante o POST sem nenhum dado do formulário" . (($v = $semSegredos($log)) ? ' — vazou: ' . implode(',', $v) : ''));
    }
} finally {
    $_SERVER = $sv;
    $_POST = $po;
    $_GET = $ge;
    $_COOKIE = $ck;
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nLOGGER_SEM_DADOS_PESSOAIS_OK\n";

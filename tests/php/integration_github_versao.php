<?php

/**
 * Integração — GitHubVersaoService com transporte SIMULADO (nenhuma chamada de rede, nenhuma credencial real): relações de
 * ancestralidade, falhas (token, auth, rate limit, timeout, resposta inválida), cache (válido/vencido/forçado/troca de versão),
 * renovação simultânea (flock), falha de disco e garantia de que o token nunca vai para cache/snapshot/log.
 */
require __DIR__ . '/../../app/core/bootstrap.php';

$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zzgh_' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$apagar = static function (string $d) use (&$apagar): void {
    if (!is_dir($d)) {
        return;
    }
    foreach (scandir($d) as $f) {
        if ($f !== '.' && $f !== '..') {
            is_dir("$d/$f") ? $apagar("$d/$f") : @unlink("$d/$f");
        }
    }
    @rmdir($d);
};

const TOKEN = 'ghp_TOKEN_SECRETO_DE_TESTE_0123456789';
$H = str_repeat('a', 40);
$R = str_repeat('b', 40);
$manifestoRemoto = json_encode(['releases' => [['versao' => '2026.12.19.1', 'data' => '2026-12-19', 'titulo' => 'Nova', 'resumo' => 'r', 'alteracoes' => [['modulo' => 'M', 'tipo' => 'novidade', 'descricao' => 'd']]]]]);

/** Transporte simulado: roteia pela URL; conta chamadas; guarda os cabeçalhos para conferir o token só em Authorization. */
$fazerHttp = static function (array $rotas, array &$chamadas): callable {
    return static function (string $url, array $headers, int $timeout) use ($rotas, &$chamadas): array {
        $chamadas[] = ['url' => $url, 'headers' => $headers, 'timeout' => $timeout];
        foreach ($rotas as $trecho => $resp) {
            if (str_contains($url, $trecho)) {
                return is_callable($resp) ? $resp() : $resp;
            }
        }
        return ['status' => 404, 'body' => '{}', 'headers' => [], 'erro' => null];
    };
};
$commit = static fn(string $sha): array => ['status' => 200, 'body' => json_encode(['sha' => $sha, 'commit' => ['committer' => ['date' => '2026-12-18T17:00:00Z']]]), 'headers' => [], 'erro' => null];
$compare = static fn(string $status): array => ['status' => 200, 'body' => json_encode(['status' => $status]), 'headers' => [], 'erro' => null];
$agoraTs = 1_800_000_000;
$relogio = static function () use (&$agoraTs): DateTimeImmutable {
    return (new DateTimeImmutable('@' . $agoraTs));
};
$cfg = ['ativo' => true, 'repositorio' => 'madeplant-florestal/portalrh', 'branch' => 'main', 'token' => TOKEN, 'cache_ttl' => 300];
$novo = static function (string $dir, array $rotas, array &$chamadas, array $c = []) use ($fazerHttp, $relogio, $cfg): GitHubVersaoService {
    return new GitHubVersaoService($dir, 'production', $c + $cfg, $fazerHttp($rotas, $chamadas), $relogio);
};

try {
    // ---- sem token / desabilitado: nenhuma chamada ----
    $ch = [];
    $s = $novo($tmp . '/a', [], $ch, ['token' => ''])->verificar($H);
    $check($s['ok'] === false && $s['motivo'] === 'sem_token' && $ch === [] && $s['verificado_em'] === null, '(token ausente) indisponível, ZERO chamadas e sem "última verificação" inventada');
    $s = $novo($tmp . '/a', [], $ch, ['ativo' => false])->verificar($H);
    $check($s['motivo'] === 'desabilitado' && $ch === [], '(desabilitado) sem chamadas');
    $s = $novo($tmp . '/a', [], $ch, ['repositorio' => 'x/../y;rm', 'branch' => 'main'])->verificar($H);
    $check($s['motivo'] === 'configuracao_invalida' && $ch === [], '(config) repositório fora do padrão é recusado antes de qualquer chamada');
    $s = $novo($tmp . '/a', [], $ch, ['branch' => '../etc'])->verificar($H);
    $check($s['motivo'] === 'configuracao_invalida' && $ch === [], '(config) branch com ".." é recusada');

    // ---- local == remoto ----
    $ch = [];
    $svc = $novo($tmp . '/b', ['/commits/' => $commit($H)], $ch);
    $s = $svc->verificar($H);
    $check($s['ok'] && $s['relacao'] === 'identical' && $s['hash_remoto'] === $H && count($ch) === 1, '(local==remoto) identical com 1 chamada (sem compare)');
    $check(str_starts_with($ch[0]['url'], 'https://api.github.com/repos/madeplant-florestal/portalrh/commits/main') && $ch[0]['timeout'] <= 10, '(API) HTTPS oficial, repo/branch da configuração e timeout curto');
    $auth = array_values(array_filter($ch[0]['headers'], static fn($h) => str_starts_with($h, 'Authorization:')));
    $check(count($auth) === 1 && str_contains($auth[0], TOKEN) && !str_contains($ch[0]['url'], TOKEN), '(token) só no cabeçalho Authorization, nunca na URL');
    $check($s['data_commit_remoto'] === '2026-12-18T17:00:00+00:00', '(commit remoto) data do commit normalizada (não é data de deploy)');

    // ---- remoto à frente (com manifesto remoto) / atrás / divergente ----
    $ch = [];
    $s = $novo($tmp . '/c', ['/commits/' => $commit($R), '/compare/' => $compare('ahead'), '/contents/app/resources/releases.json' => ['status' => 200, 'body' => $manifestoRemoto, 'headers' => [], 'erro' => null]], $ch)->verificar($H);
    $check($s['ok'] && $s['relacao'] === 'ahead' && ($s['versao_remota']['versao'] ?? '') === '2026.12.19.1' && count($ch) === 3, '(remoto à frente) status ahead + versão funcional do manifesto do commit remoto');
    $check(str_contains($ch[1]['url'], '/compare/' . $H . '...' . $R) && str_contains($ch[2]['url'], 'ref=' . $R), '(compare) comparação instalado...remoto e manifesto lido NO commit remoto');
    $ch = [];
    $s = $novo($tmp . '/c2', ['/commits/' => $commit($R), '/compare/' => $compare('ahead'), '/contents/' => ['status' => 200, 'body' => '{quebrado', 'headers' => [], 'erro' => null]], $ch)->verificar($H);
    $check($s['ok'] && $s['relacao'] === 'ahead' && $s['versao_remota'] === null, '(manifesto remoto inválido) não invalida o snapshot: só some a versão disponível');
    $s = $novo($tmp . '/d', ['/commits/' => $commit($R), '/compare/' => $compare('behind')], $ch)->verificar($H);
    $check($s['ok'] && $s['relacao'] === 'behind' && $s['versao_remota'] === null, '(instalação à frente) behind, sem buscar manifesto');
    $s = $novo($tmp . '/e', ['/commits/' => $commit($R), '/compare/' => $compare('diverged')], $ch)->verificar($H);
    $check($s['ok'] && $s['relacao'] === 'diverged', '(divergente) diverged');
    $ch = [];
    $s = $novo($tmp . '/f', ['/commits/' => $commit($R)], $ch)->verificar($H); // compare → 404 padrão
    $check($s['ok'] && $s['relacao'] === null, '(ancestralidade indeterminável) compare 404 → ok, relação nula (estado cinza)');
    $s = $novo($tmp . '/f2', ['/commits/' => $commit($R)], $ch)->verificar(null);
    $check($s['ok'] && $s['relacao'] === null, '(versão instalada desconhecida) não compara');
    $s = $novo($tmp . '/f3', ['/commits/' => $commit($R)], $ch)->verificar('zz-nao-hash');
    $check($s['ok'] && $s['relacao'] === null, '(hash instalado inválido) nunca chega à URL do compare');

    // ---- falhas ----
    $falha = static function (array $resp, string $esperado) use ($novo, $tmp, $H, &$check, &$ch): void {
        $ch = [];
        $s = $novo($tmp . '/falha_' . $esperado . bin2hex(random_bytes(2)), ['/commits/' => $resp], $ch)->verificar($H);
        $check($s['ok'] === false && $s['motivo'] === $esperado, "(falha) {$esperado}");
    };
    $falha(['status' => 401, 'body' => '{"message":"Bad credentials"}', 'headers' => [], 'erro' => null], 'auth');
    $falha(['status' => 403, 'body' => '{}', 'headers' => [], 'erro' => null], 'auth');
    $falha(['status' => 403, 'body' => '{}', 'headers' => ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => (string)($agoraTs + 600)], 'erro' => null], 'rate_limit');
    $falha(['status' => 429, 'body' => '{}', 'headers' => ['Retry-After' => '120'], 'erro' => null], 'rate_limit');
    $falha(['status' => 0, 'body' => '', 'headers' => [], 'erro' => 'timeout'], 'timeout');
    $falha(['status' => 0, 'body' => '', 'headers' => [], 'erro' => 'rede'], 'rede');
    $falha(['status' => 502, 'body' => 'bad gateway', 'headers' => [], 'erro' => null], 'rede');
    $falha(['status' => 404, 'body' => '{}', 'headers' => [], 'erro' => null], 'nao_encontrado');
    $falha(['status' => 200, 'body' => 'não é json', 'headers' => [], 'erro' => null], 'resposta_invalida');
    $falha(['status' => 200, 'body' => '{"sha":"curto"}', 'headers' => [], 'erro' => null], 'resposta_invalida');
    $falha(['status' => 200, 'body' => '{"sha":"<script>alert(1)</script>"}', 'headers' => [], 'erro' => null], 'resposta_invalida');
    $semExcecao = true;
    try {
        $novo($tmp . '/exc', ['/commits/' => static function (): array { throw new RuntimeException('boom ' . TOKEN); }], $ch)->verificar($H);
    } catch (\Throwable) {
        $semExcecao = false;
    }
    $check($semExcecao, '(resiliência) exceção no transporte nunca escapa do serviço');

    // ---- cache ----
    $ch = [];
    $d = $tmp . '/cache';
    $svc = $novo($d, ['/commits/' => $commit($H)], $ch);
    $a = $svc->verificar($H);
    $b = $svc->verificar($H);
    $check($a['do_cache'] === false && $b['do_cache'] === true && count($ch) === 1, '(cache válido) 2ª leitura dentro do TTL não chama a API');
    $agoraTs += 120;
    $c = $novo($d, ['/commits/' => $commit($H)], $ch)->verificar($H);
    $check($c['do_cache'] === true && $c['idade_s'] === 120 && count($ch) === 1, '(cache compartilhado) outra instância/requisição lê o mesmo cache, com idade');
    $agoraTs += 400;
    $e = $svc->emCache($H);
    $check($e !== null && $e['vencido'] === true, '(cache vencido) emCache() devolve o vencido marcado (rodapé usa sem rede)');
    $f = $novo($d, ['/commits/' => $commit($H)], $ch)->verificar($H);
    $check($f['do_cache'] === false && count($ch) === 2, '(cache expirado) renova com nova chamada');
    $agoraTs += 3;
    $g = $novo($d, ['/commits/' => $commit($H)], $ch)->verificar($H, true);
    $check($g['do_cache'] === false && count($ch) === 3, '(verificação manual) força renovação mesmo com cache válido');
    $gg = $novo($d, ['/commits/' => $commit($H)], $ch)->verificar($H, true);
    $check($gg['do_cache'] === true && count($ch) === 3, '(verificação manual) cliques repetidos no mesmo segundo não geram chamadas duplicadas');
    $agoraTs += 5;
    $h = $novo($d, ['/commits/' => $commit($H)], $ch)->verificar($H, true);
    $check(count($ch) === 4, '(verificação manual) nova verificação forçada após 5 s renova de novo');
    $ch = [];
    $troca = $novo($d, ['/commits/' => $commit($R), '/compare/' => $compare('identical')], $ch);
    $check($troca->emCache($R) === null, '(troca de versão) cache de outro commit instalado não é reaproveitado');
    $troca->verificar($R);
    $check(count($ch) >= 1 && $troca->emCache($H) === null, '(troca de versão) cache é por commit instalado: rollback não reusa dado do commit anterior');
    $outroAmb = new GitHubVersaoService($d, 'staging', $cfg, $fazerHttp(['/commits/' => $commit($R)], $ch), $relogio);
    $check($outroAmb->emCache($R) === null, '(chave) ambiente diferente não compartilha cache');
    $outraBranch = $novo($d, [], $ch, ['branch' => 'homologacao']);
    $check($outraBranch->emCache($R) === null && $outraBranch->chaveRemota() === 'madeplant-florestal/portalrh@homologacao#production', '(chave) branch diferente não compartilha cache');

    // ---- cache negativo e rate limit ----
    $ch = [];
    $dn = $tmp . '/neg';
    $svc = $novo($dn, ['/commits/' => ['status' => 0, 'body' => '', 'headers' => [], 'erro' => 'timeout']], $ch);
    $svc->verificar($H);
    $svc->verificar($H);
    $check(count($ch) === 1, '(falha em cache) falha recente não é repetida a cada requisição (cache negativo curto)');
    $agoraTs += 61;
    $svc->verificar($H);
    $check(count($ch) === 2, '(falha em cache) após o TTL curto a consulta é tentada de novo');
    $ch = [];
    $dr = $tmp . '/rl';
    $rl = $novo($dr, ['/commits/' => ['status' => 403, 'body' => '{}', 'headers' => ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => (string)($agoraTs + 600)], 'erro' => null]], $ch);
    $rl->verificar($H);
    $agoraTs += 200;
    $rl->verificar($H);
    $check(count($ch) === 1, '(rate limit) respeita o reset informado: não insiste enquanto o limite não é liberado');
    $agoraTs += 500;
    $rl->verificar($H);
    $check(count($ch) === 2, '(rate limit) depois do reset volta a consultar');

    // ---- falha após verificação bem-sucedida: preserva o dado anterior, identificado como desatualizado ----
    $ch = [];
    $dp = $tmp . '/preserva';
    $tsOk = $agoraTs;
    $ok1 = $novo($dp, ['/commits/' => $commit($H)], $ch)->verificar($H);
    $agoraTs += 400;
    $f1 = $novo($dp, ['/commits/' => ['status' => 0, 'body' => '', 'headers' => [], 'erro' => 'timeout']], $ch)->verificar($H);
    $okIso = (new DateTimeImmutable('@' . $tsOk))->format(DATE_ATOM);
    $falhaIso = (new DateTimeImmutable('@' . $agoraTs))->format(DATE_ATOM);
    $check($f1['ok'] === false && ($f1['ultimo_ok']['hash_remoto'] ?? '') === $H && $f1['tentativa_em'] === $falhaIso && $f1['verificado_em'] === $okIso, '(falha após sucesso) preserva o último dado bom e NÃO troca o horário da última verificação bem-sucedida pelo da tentativa que falhou');
    $agoraTs += 30;
    $em = $novo($dp, [], $ch)->emCache($H);
    $check($em['ultimo_ok']['idade_s'] === 430 && $em['idade_s'] === 30 && $em['ultimo_ok']['verificado_em'] === $okIso, '(falha após sucesso) idade da informação boa é calculada a partir da última verificação bem-sucedida');
    $agoraTs += 40;
    $f2 = $novo($dp, ['/commits/' => ['status' => 502, 'body' => '', 'headers' => [], 'erro' => null]], $ch)->verificar($H);
    $check($f2['ok'] === false && ($f2['ultimo_ok']['verificado_em'] ?? '') === $okIso && $f2['verificado_em'] === $okIso, '(falhas consecutivas) o dado bom original continua preservado');
    $agoraTs += 70;
    $ok2 = $novo($dp, ['/commits/' => $commit($R), '/compare/' => $compare('ahead'), '/contents/' => ['status' => 200, 'body' => $manifestoRemoto, 'headers' => [], 'erro' => null]], $ch)->verificar($H);
    $check($ok2['ok'] === true && !isset($ok2['ultimo_ok']) && $ok2['verificado_em'] === $ok2['tentativa_em'], '(recuperação) nova verificação boa substitui tudo; sem resto de "desatualizado"');
    $semOk = $novo($tmp . '/preserva2', ['/commits/' => ['status' => 0, 'body' => '', 'headers' => [], 'erro' => 'rede']], $ch)->verificar($H);
    $check($semOk['ok'] === false && !isset($semOk['ultimo_ok']) && $semOk['verificado_em'] === null && $semOk['tentativa_em'] !== null, '(falha sem histórico) sem verificação boa anterior: última bem-sucedida = nula, tentativa registrada');
    foreach ([500, 503, 504] as $http) {
        $s5 = $novo($tmp . '/e' . $http, ['/commits/' => ['status' => $http, 'body' => 'x', 'headers' => [], 'erro' => null]], $ch)->verificar($H);
        $check($s5['ok'] === false && $s5['motivo'] === 'rede', "(5xx) HTTP {$http} tratado como indisponibilidade, sem exceção");
    }

    // ---- sentido da comparação: base = instalado, head = remoto ----
    $est = static fn(string $rel): array => SistemaVersaoService::estado($H, $novo($tmp . '/dir_' . $rel, ['/commits/' => $commit($R), '/compare/' => $compare($rel)], $ch)->verificar($H), null, new DateTimeImmutable('@' . $agoraTs), 15);
    $check($est('ahead')['chave'] === 'amarelo' && $est('ahead')['subtipo'] === 'sem_prazo', '(sentido) GitHub "ahead" (head=remoto à frente do base=instalado) = remoto POSTERIOR → espera de deploy, nunca laranja');
    $check($est('behind')['chave'] === 'laranja' && $est('behind')['subtipo'] === 'instalacao_a_frente', '(sentido) GitHub "behind" = instalação À FRENTE do remoto → laranja');
    $check($est('diverged')['subtipo'] === 'historicos_divergentes' && $est('identical')['chave'] !== 'laranja', '(sentido) diverged → históricos divergentes; identical nunca é laranja');

    // ---- transporte: TLS, timeouts e redirecionamento (auditoria estática do cURL) ----
    $fonteGh = (string)file_get_contents(dirname(__DIR__, 2) . '/app/services/GitHubVersaoService.php');
    $check(str_contains($fonteGh, 'CURLOPT_SSL_VERIFYPEER => true') && str_contains($fonteGh, 'CURLOPT_SSL_VERIFYHOST => 2') && str_contains($fonteGh, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($fonteGh, 'CURLOPT_PROTOCOLS => CURLPROTO_HTTPS') && str_contains($fonteGh, 'CURLOPT_CONNECTTIMEOUT') && str_contains($fonteGh, 'CURLOPT_TIMEOUT'), '(transporte) verificação de certificado TLS, sem redirecionamento, só HTTPS, timeout de conexão e total');
    $check(preg_match('/const TIMEOUT = ([0-9]+);/', $fonteGh, $mt) === 1 && (int)$mt[1] <= 10 && preg_match('/const CONNECT_TIMEOUT = ([0-9]+);/', $fonteGh, $mc) === 1 && (int)$mc[1] <= 5, '(transporte) timeouts curtos (total ≤ 10 s, conexão ≤ 5 s)');
    $semHost = GitHubVersaoService::httpCurl('https://evil.example/x', ['Authorization: Bearer ' . TOKEN], 2);
    $check($semHost['status'] === 0 && $semHost['erro'] === 'rede', '(transporte) o transporte padrão recusa qualquer host que não seja api.github.com (token nunca vai a outro destino)');

    // ---- renovação simultânea ----
    $ch = [];
    $dl = $tmp . '/lock';
    $svc = $novo($dl, ['/commits/' => $commit($H)], $ch);
    $svc->verificar($H);
    $agoraTs += 400; // vencido
    $lock = fopen($dl . '/github.lock', 'c');
    flock($lock, LOCK_EX);
    $r = $svc->verificar($H);
    $check($r['ok'] && !empty($r['atualizando']) && $r['vencido'] === true && count($ch) === 1, '(atualização simultânea) com outra renovação em curso serve o cache vencido, sem nova chamada');
    $semCache = $novo($tmp . '/lock2', ['/commits/' => $commit($H)], $ch);
    mkdir($tmp . '/lock2');
    $lock2 = fopen($tmp . '/lock2/github.lock', 'c');
    flock($lock2, LOCK_EX);
    $r2 = $semCache->verificar($H);
    $check($r2['ok'] === false && $r2['motivo'] === 'atualizando' && count($ch) === 1, '(atualização simultânea) sem cache e com renovação em curso: "atualizando", sem chamada duplicada');
    flock($lock, LOCK_UN);
    fclose($lock);
    flock($lock2, LOCK_UN);
    fclose($lock2);
    $r3 = $svc->verificar($H);
    $check($r3['ok'] && $r3['do_cache'] === false && count($ch) === 2, '(atualização simultânea) liberado o lock, a renovação segue normalmente');

    // ---- falha de disco ----
    file_put_contents($tmp . '/arquivo', 'x');
    $ch = [];
    $sd = $novo($tmp . '/arquivo/sub', ['/commits/' => $commit($H)], $ch);
    $s = $sd->verificar($H);
    $check($s['ok'] === true && $sd->emCache($H) === null, '(falha de persistência do cache) consulta funciona e devolve resultado, só não guarda');

    // ---- token nunca persiste ----
    $achou = false;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile() && str_contains((string)file_get_contents($f->getPathname()), TOKEN)) {
            $achou = true;
        }
    }
    $check(!$achou, '(token) não aparece em nenhum arquivo de cache/lock gravado');
    $pub = json_encode($novo($tmp . '/pub', [], $ch)->configuracaoPublica());
    $check(!str_contains($pub, TOKEN) && str_contains($pub, '"token_configurado":true'), '(token) configuração pública só informa se existe token');
    $logs = glob(dirname(__DIR__, 2) . '/storage/logs/*') ?: [];
    $vazou = false;
    foreach ($logs as $lf) {
        if (is_file($lf) && str_contains((string)@file_get_contents($lf), TOKEN)) {
            $vazou = true;
        }
    }
    $check(!$vazou, '(token) não aparece nos logs da aplicação');
    $codigo = (string)file_get_contents(dirname(__DIR__, 2) . '/app/services/GitHubVersaoService.php');
    $check(!preg_match('/shell_exec|\bexec\(|proc_open|passthru|\bsystem\(|\$_(GET|POST|REQUEST|SERVER)/', $codigo), '(segurança) serviço sem shell e sem entrada da requisição (repo/branch só da configuração)');
} finally {
    $apagar($tmp);
}

if ($falhas !== []) {
    fwrite(STDERR, "\nFALHAS (" . count($falhas) . ")\n");
    exit(1);
}
echo "\nOK\n";

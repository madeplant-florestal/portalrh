<?php

/**
 * Consulta SOMENTE-LEITURA ao GitHub (API oficial, só no backend) para saber qual é o último commit publicado da branch de deploy e como a
 * versão instalada se relaciona com ele (compare: identical/ahead/behind/diverged — nunca comparação textual de hash ou data).
 *
 * Segurança: o token de leitura (config `github.token` em app/config/local.php, não versionado) é usado só no cabeçalho Authorization e
 * NUNCA entra em snapshot, cache, log, erro ou HTML. Repositório e branch vêm apenas da configuração (validados por regex), nunca de
 * parâmetros da requisição. Sem token ⇒ nenhuma chamada: resultado "indisponível". Só HTTPS, timeouts curtos, sem redirecionamento.
 *
 * Desempenho/resiliência: cache em arquivo compartilhado entre requisições (chave = repo+branch+ambiente+commit instalado, então trocar
 * a versão instalada invalida), TTL padrão 5 min, cache negativo curto para falhas (e até o reset em rate limit), uma única renovação por
 * vez (flock não bloqueante: quem perde a corrida usa o cache vencido) e nenhuma exceção sai daqui — GitHub fora do ar jamais derruba o
 * Portal. O rodapé usa só `emCache()` (zero rede).
 */
final class GitHubVersaoService
{
    public const TTL_PADRAO = 300;
    public const TTL_FALHA = 60;
    private const TIMEOUT = 5;
    private const CONNECT_TIMEOUT = 3;

    /** @var callable(string,array<int,string>,int):array{status:int,body:string,headers:array<string,string>,erro:?string} */
    private $http;
    /** @var callable():DateTimeImmutable */
    private $relogio;
    /** @var array{ativo:bool,repositorio:string,branch:string,token:string,ttl:int,limite_pendente_min:int} */
    private array $cfg;

    /**
     * @param array<string,mixed>|null $config sub-array `github` (null = Config::get()['github'])
     * @param callable|null $http transporte (injetável nos testes: nenhum teste faz chamada real)
     * @param callable|null $relogio
     */
    public function __construct(private readonly string $diretorio, private readonly string $ambiente, ?array $config = null, ?callable $http = null, ?callable $relogio = null)
    {
        $c = $config ?? (class_exists('Config', false) ? (Config::get()['github'] ?? []) : []);
        $c = is_array($c) ? $c : [];
        $repo = trim((string)($c['repositorio'] ?? 'madeplant-florestal/portalrh'));
        $branch = trim((string)($c['branch'] ?? 'main'));
        $this->cfg = [
            'ativo' => !array_key_exists('ativo', $c) || $c['ativo'] === true,
            'repositorio' => preg_match('#^[A-Za-z0-9_.-]{1,100}/[A-Za-z0-9_.-]{1,100}$#', $repo) === 1 ? $repo : '',
            'branch' => preg_match('#^[A-Za-z0-9._/-]{1,100}$#', $branch) === 1 && !str_contains($branch, '..') ? $branch : '',
            'token' => trim((string)($c['token'] ?? '')),
            'ttl' => max(60, min(3600, (int)($c['cache_ttl'] ?? self::TTL_PADRAO))),
            'limite_pendente_min' => max(1, min(1440, (int)($c['limite_pendente_min'] ?? 15))),
        ];
        $this->http = $http ?? [self::class, 'httpCurl'];
        $this->relogio = $relogio ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function padrao(): self
    {
        $env = class_exists('Config', false) ? (string)(Config::app()['env'] ?? '') : '';
        return new self((defined('STORAGE_PATH') ? STORAGE_PATH : dirname(__DIR__, 2) . '/storage') . '/versao', $env);
    }

    public function limitePendenteMinutos(): int
    {
        return $this->cfg['limite_pendente_min'];
    }

    public function ttl(): int
    {
        return $this->cfg['ttl'];
    }

    /** Chave "repo@branch" (usada pelo registro de detecção). */
    public function chaveRemota(): string
    {
        return $this->cfg['repositorio'] . '@' . $this->cfg['branch'] . '#' . preg_replace('/[^A-Za-z0-9._-]/', '', $this->ambiente);
    }

    public function configurado(): bool
    {
        return $this->cfg['ativo'] && $this->cfg['token'] !== '' && $this->cfg['repositorio'] !== '' && $this->cfg['branch'] !== '';
    }

    /** Estado público da configuração (sem segredo). @return array{ativo:bool,token_configurado:bool,repositorio:string,branch:string} */
    public function configuracaoPublica(): array
    {
        return ['ativo' => $this->cfg['ativo'], 'token_configurado' => $this->cfg['token'] !== '', 'repositorio' => $this->cfg['repositorio'], 'branch' => $this->cfg['branch']];
    }

    /**
     * Snapshot do cache (mesmo vencido) — ZERO rede. @return array<string,mixed>|null com `idade_s` e `vencido`
     */
    public function emCache(?string $hashInstalado): ?array
    {
        $reg = $this->lerCache();
        if ($reg === null || ($reg['chave'] ?? '') !== $this->chaveCache($hashInstalado)) {
            return null;
        }
        $snap = is_array($reg['snapshot'] ?? null) ? $reg['snapshot'] : null;
        if ($snap === null) {
            return null;
        }
        $idade = max(0, ($this->relogio)()->getTimestamp() - (int)($reg['gravado_em'] ?? 0));
        $snap['idade_s'] = $idade;
        $snap['vencido'] = $idade >= (int)($reg['ttl'] ?? $this->cfg['ttl']);
        $snap['do_cache'] = true;
        if (is_array($snap['ultimo_ok'] ?? null)) {
            $okEm = (int)($reg['ultimo_ok_ts'] ?? 0);
            $snap['ultimo_ok']['idade_s'] = $okEm > 0 ? max(0, ($this->relogio)()->getTimestamp() - $okEm) : null;
        }
        return $snap;
    }

    /**
     * Devolve o snapshot, renovando só se o cache venceu (ou `$forcar`). Nunca lança. @return array<string,mixed>
     */
    public function verificar(?string $hashInstalado, bool $forcar = false): array
    {
        try {
            if (!$this->cfg['ativo']) {
                return $this->falha('desabilitado');
            }
            if ($this->cfg['token'] === '') {
                return $this->falha('sem_token');
            }
            if ($this->cfg['repositorio'] === '' || $this->cfg['branch'] === '') {
                return $this->falha('configuracao_invalida');
            }
            $cache = $this->emCache($hashInstalado);
            if ($cache !== null && !$cache['vencido'] && !$forcar) {
                return $cache;
            }
            // uma renovação por vez: quem não consegue o lock usa o cache (mesmo vencido) em vez de multiplicar chamadas
            $lock = $this->abrirLock();
            if ($lock !== null && !flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);
                if ($cache !== null) {
                    $cache['atualizando'] = true;
                    return $cache;
                }
                return $this->falha('atualizando');
            }
            try {
                // reconfere após obter o lock: outra requisição pode ter acabado de renovar
                $cache2 = $this->emCache($hashInstalado);
                if ($cache2 !== null && !$cache2['vencido'] && (!$forcar || ($cache2['idade_s'] ?? 99) < 2)) {
                    return $cache2;
                }
                $snap = $this->consultar($hashInstalado);
                $anterior = $this->lerCache();
                $okTs = null;
                if (!empty($snap['ok'])) {
                    $okTs = ($this->relogio)()->getTimestamp();
                } elseif ($anterior !== null && ($anterior['chave'] ?? '') === $this->chaveCache($hashInstalado)) {
                    // falha após uma verificação boa: preserva a informação anterior (diagnóstico), identificada como desatualizada
                    $prev = is_array($anterior['snapshot'] ?? null) ? $anterior['snapshot'] : null;
                    $ultimo = $prev !== null && !empty($prev['ok']) ? $prev : (is_array($prev['ultimo_ok'] ?? null) ? $prev['ultimo_ok'] : null);
                    if ($ultimo !== null) {
                        unset($ultimo['idade_s'], $ultimo['vencido'], $ultimo['do_cache'], $ultimo['ultimo_ok']);
                        $snap['ultimo_ok'] = $ultimo;
                        $snap['verificado_em'] = $ultimo['verificado_em'] ?? null;
                        $okTs = (int)($anterior['ultimo_ok_ts'] ?? ($anterior['gravado_em'] ?? 0)) ?: null;
                    }
                }
                $this->gravarCache($hashInstalado, $snap, $okTs);
                $snap['idade_s'] = 0;
                $snap['vencido'] = false;
                $snap['do_cache'] = false;
                return $snap;
            } finally {
                if ($lock !== null) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        } catch (\Throwable $e) {
            return $this->falha('erro_interno');
        }
    }

    // ---- consulta ---------------------------------------------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function consultar(?string $hashInstalado): array
    {
        $repo = $this->cfg['repositorio'];
        $branch = $this->cfg['branch'];
        $r = $this->get('/repos/' . $repo . '/commits/' . implode('/', array_map('rawurlencode', explode('/', $branch))));
        if (isset($r['falha'])) {
            return $this->falha($r['falha'], $r['reset'] ?? null);
        }
        $d = json_decode($r['body'], true);
        $sha = is_array($d) && is_string($d['sha'] ?? null) ? strtolower($d['sha']) : '';
        if (!preg_match('/^[0-9a-f]{40}$/', $sha)) {
            return $this->falha('resposta_invalida');
        }
        $dataRemota = null;
        $iso = $d['commit']['committer']['date'] ?? null;
        if (is_string($iso)) {
            try {
                $dataRemota = (new DateTimeImmutable($iso))->format(DATE_ATOM);
            } catch (\Throwable) {
                $dataRemota = null;
            }
        }
        $snap = $this->base(true, null);
        $snap['hash_remoto'] = $sha;
        $snap['data_commit_remoto'] = $dataRemota;
        $snap['relacao'] = null;
        $snap['versao_remota'] = null;

        $inst = $hashInstalado !== null && preg_match('/^[0-9a-f]{7,40}$/', $hashInstalado) ? strtolower($hashInstalado) : null;
        if ($inst === null) {
            return $snap;
        }
        if (VersaoDeteccaoRegistro::mesmoHash($inst, $sha)) {
            $snap['relacao'] = 'identical';
            return $snap;
        }
        $c = $this->get('/repos/' . $repo . '/compare/' . $inst . '...' . $sha . '?per_page=1');
        if (isset($c['falha'])) {
            if (in_array($c['falha'], ['nao_encontrado', 'resposta_invalida'], true)) {
                return $snap; // commit instalado desconhecido no remoto: ancestralidade indeterminável (não é erro de API)
            }
            return $this->falha($c['falha'], $c['reset'] ?? null);
        }
        $cd = json_decode($c['body'], true);
        $status = is_array($cd) && is_string($cd['status'] ?? null) ? $cd['status'] : '';
        if (in_array($status, ['identical', 'ahead', 'behind', 'diverged'], true)) {
            $snap['relacao'] = $status;
        }
        if ($snap['relacao'] === 'ahead') {
            $snap['versao_remota'] = $this->versaoRemota($sha);
        }
        return $snap;
    }

    /** Versão funcional publicada no commit remoto (manifesto do próprio commit). Falha aqui não invalida o snapshot. @return array<string,string>|null */
    private function versaoRemota(string $sha): ?array
    {
        $r = $this->get('/repos/' . $this->cfg['repositorio'] . '/contents/app/resources/releases.json?ref=' . $sha, 'application/vnd.github.raw+json');
        if (isset($r['falha'])) {
            return null;
        }
        $m = ReleaseNotesService::deJson($r['body']);
        $top = $m['releases'][0] ?? null;
        return $top === null ? null : ['versao' => $top['versao'], 'data' => $top['data'], 'titulo' => $top['titulo']];
    }

    /** @return array{body:string}|array{falha:string,reset?:?int} */
    private function get(string $caminho, string $accept = 'application/vnd.github+json'): array
    {
        $res = ($this->http)('https://api.github.com' . $caminho, [
            'Accept: ' . $accept,
            'Authorization: Bearer ' . $this->cfg['token'],
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: PortalRH-VersionCheck',
        ], self::TIMEOUT);
        $status = (int)($res['status'] ?? 0);
        $h = array_change_key_case(is_array($res['headers'] ?? null) ? $res['headers'] : [], CASE_LOWER);
        if (($res['erro'] ?? null) !== null && $status === 0) {
            return ['falha' => $res['erro'] === 'timeout' ? 'timeout' : 'rede'];
        }
        if ($status === 429 || ($status === 403 && ((string)($h['x-ratelimit-remaining'] ?? '') === '0' || isset($h['retry-after'])))) {
            $reset = isset($h['retry-after']) ? ($this->relogio)()->getTimestamp() + (int)$h['retry-after'] : (isset($h['x-ratelimit-reset']) ? (int)$h['x-ratelimit-reset'] : null);
            return ['falha' => 'rate_limit', 'reset' => $reset];
        }
        if ($status === 401 || $status === 403) {
            return ['falha' => 'auth'];
        }
        if ($status === 404 || $status === 422) {
            return ['falha' => 'nao_encontrado'];
        }
        if ($status < 200 || $status >= 300) {
            return ['falha' => 'rede'];
        }
        return ['body' => (string)($res['body'] ?? '')];
    }

    /** Transporte padrão (cURL): HTTPS apenas, sem redirecionamento, verificação de certificado, timeouts curtos. */
    public static function httpCurl(string $url, array $headers, int $timeout): array
    {
        if (!function_exists('curl_init') || !str_starts_with($url, 'https://api.github.com/')) {
            return ['status' => 0, 'body' => '', 'headers' => [], 'erro' => 'rede'];
        }
        $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_MAXFILESIZE => 1048576,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $linha) use (&$respHeaders): int {
                $p = explode(':', $linha, 2);
                if (count($p) === 2) {
                    $respHeaders[strtolower(trim($p[0]))] = trim($p[1]);
                }
                return strlen($linha);
            },
        ]);
        $corpo = curl_exec($ch);
        $erroNo = curl_errno($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($corpo === false) {
            return ['status' => 0, 'body' => '', 'headers' => [], 'erro' => $erroNo === 28 ? 'timeout' : 'rede'];
        }
        return ['status' => $status, 'body' => (string)$corpo, 'headers' => $respHeaders, 'erro' => null];
    }

    // ---- cache ------------------------------------------------------------------------------------------------------------------------------

    private function chaveCache(?string $hashInstalado): string
    {
        return sha1($this->cfg['repositorio'] . '|' . $this->cfg['branch'] . '|' . $this->ambiente . '|' . strtolower((string)$hashInstalado));
    }

    /** @return array<string,mixed>|null */
    private function lerCache(): ?array
    {
        $f = $this->diretorio . '/github-cache.json';
        if (!is_file($f)) {
            return null;
        }
        $d = json_decode((string)@file_get_contents($f), true);
        return is_array($d) ? $d : null;
    }

    /** @param array<string,mixed> $snap */
    private function gravarCache(?string $hashInstalado, array $snap, ?int $ultimoOkTs = null): void
    {
        try {
            if (!is_dir($this->diretorio) && !@mkdir($this->diretorio, 0775, true) && !is_dir($this->diretorio)) {
                return; // sem disco: segue sem cache (cada verificação paga a consulta, mas o Portal funciona)
            }
            $ttl = $this->cfg['ttl'];
            if (empty($snap['ok'])) {
                $ttl = self::TTL_FALHA;
                if (($snap['motivo'] ?? '') === 'rate_limit' && isset($snap['reset_em'])) {
                    $ttl = max(self::TTL_FALHA, min(900, (int)$snap['reset_em'] - ($this->relogio)()->getTimestamp()));
                }
            }
            $json = json_encode(['chave' => $this->chaveCache($hashInstalado), 'gravado_em' => ($this->relogio)()->getTimestamp(), 'ttl' => $ttl, 'ultimo_ok_ts' => $ultimoOkTs, 'snapshot' => $snap], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                return;
            }
            $tmp = $this->diretorio . '/github-cache.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $json) === false || !@rename($tmp, $this->diretorio . '/github-cache.json')) {
                @unlink($tmp);
            }
        } catch (\Throwable) {
            // cache é otimização: falha silenciosa
        }
    }

    /** @return resource|null */
    private function abrirLock()
    {
        if (!is_dir($this->diretorio) && !@mkdir($this->diretorio, 0775, true) && !is_dir($this->diretorio)) {
            return null;
        }
        $fp = @fopen($this->diretorio . '/github.lock', 'c');
        return $fp === false ? null : $fp;
    }

    // ---- snapshot ---------------------------------------------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function base(bool $ok, ?string $motivo): array
    {
        return [
            'ok' => $ok,
            'motivo' => $motivo,
            'hash_remoto' => null,
            'data_commit_remoto' => null,
            'relacao' => null,
            'versao_remota' => null,
            // Semânticas separadas: `tentativa_em` = quando a consulta foi TENTADA; `verificado_em` = última consulta BEM-SUCEDIDA
            // (numa falha fica nulo aqui e é preenchido com o da última verificação boa, se houver — nunca com o horário da falha).
            'tentativa_em' => ($this->relogio)()->format(DATE_ATOM),
            'verificado_em' => $ok ? ($this->relogio)()->format(DATE_ATOM) : null,
        ];
    }

    /** @return array<string,mixed> */
    private function falha(string $motivo, ?int $resetEm = null): array
    {
        $s = $this->base(false, $motivo);
        if ($resetEm !== null) {
            $s['reset_em'] = $resetEm;
        }
        if (!in_array($motivo, ['sem_token', 'desabilitado', 'atualizando'], true) && class_exists('Logger', false)) {
            Logger::warning('Verificação de versão no GitHub indisponível', ['motivo' => $motivo]); // nunca token/URL
        }
        if (in_array($motivo, ['sem_token', 'desabilitado', 'configuracao_invalida'], true)) {
            $s['tentativa_em'] = null; // nenhuma consulta chegou a ser tentada
        }
        $s['idade_s'] = 0;
        $s['vencido'] = false;
        $s['do_cache'] = false;
        return $s;
    }
}

<?php
class Config
{
    private static ?array $cache = null;

    public static function get(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $baseConfigPath = __DIR__ . '/../config/config.php';
        $config = [
            'app' => [
                'name' => 'RH Madeplant',
                'version' => '1.0.0',
                'release_date' => '',
                'base_url' => '',
                'public_jobs_url' => '',
                'env' => 'auto'
            ],
            'database' => [
                'dsn' => '',
                'user' => '',
                'pass' => ''
            ],
            'metadados' => [
                'dsn' => '',
                'user' => '',
                'pass' => ''
            ],
            'metadados_sync' => [
                // Segredo HMAC compartilhado entre o sender interno (dentro da rede Madeplant) e
                // o endpoint receptor em produção. Preencha só em local.php/build.php, nunca aqui.
                'shared_secret' => '',
                // URL do endpoint receptor, usada só pelo sender (scripts/sync_metadados_producao.php).
                'endpoint_url' => '',
                'max_batch_size' => 2000,
                'replay_window_seconds' => 300
            ],
            'security' => [
                'csrf_key' => 'csrf_token',
                'session_name' => 'RHMADEPLANTSESSID',
                // Sessão (SessionPolicy): ociosidade 8 h (renovada a cada requisição autenticada) e teto absoluto de 24 h desde o login.
                'session_idle_timeout_seconds' => 28800,
                'session_absolute_lifetime_seconds' => 86400,
                'webhook_allow_private_targets' => false
            ],
            // E-mail (Mailer, PHPMailer/SMTP). NADA é enviado até `enabled` ser ligado em local.php com as credenciais; a senha SÓ em local.php.
            'mail' => [
                'enabled' => false,
                'driver' => 'smtp',
                'from' => '',
                'from_name' => 'Portal RH Madeplant',
                'reply_to' => '',
                'to_hr' => '',
                'smtp_host' => '',
                'smtp_port' => 465,
                'smtp_secure' => 'ssl',
                'smtp_user' => '',
                'smtp_pass' => '',
                'smtp_timeout' => 10,
                'smtp_cafile' => ''
            ],
            'logging' => [
                'level' => 'INFO',
                'alert_email' => '',
                'viewer_key' => ''
            ]
        ];
        if (is_file($baseConfigPath)) {
            $base = require $baseConfigPath;
            if (is_array($base)) {
                $config = array_replace_recursive($config, $base);
            }
        }

        $localPath = __DIR__ . '/../config/local.php';
        if (is_file($localPath)) {
            $local = require $localPath;
            if (is_array($local)) {
                $config = array_replace_recursive($config, $local);
            }
        }

        $buildPath = __DIR__ . '/../config/build.php';
        if (is_file($buildPath)) {
            $build = require $buildPath;
            if (is_array($build)) {
                $config = array_replace_recursive($config, $build);
            }
        }

        $env = self::detectEnv((string)($config['app']['env'] ?? 'auto'));
        $config['app']['env'] = $env;
        // O valor CONFIGURADO (sem derivação pelo cabeçalho Host) é guardado à parte: é o único aceito para montar links enviados por e-mail.
        $config['app']['base_url_configurada'] = trim((string)($config['app']['base_url'] ?? ''));
        $config['app']['base_url'] = self::detectBaseUrl((string)($config['app']['base_url'] ?? ''));
        $config['app']['public_jobs_url'] = self::detectPublicJobsUrl(
            (string)($config['app']['public_jobs_url'] ?? ''),
            (string)$config['app']['base_url']
        );

        self::$cache = $config;
        return self::$cache;
    }

    /**
     * URL-base para LINKS ENVIADOS POR E-MAIL (confirmação, acesso, recuperação de senha, avisos). Vem SOMENTE de `app.base_url` configurada no servidor
     * (app/config/local.php): nunca do cabeçalho Host/X-Forwarded-*, que o cliente controla (envenenamento do link). Devolve null quando a configuração está
     * ausente ou inválida — quem envia deve falhar de forma segura (não enviar) e registrar o problema.
     *
     * Exige https; http só para localhost/127.0.0.1/[::1] ou ambiente de desenvolvimento. Sem usuário/senha, query ou fragmento.
     * Em CLI (testes/cron) a variável de ambiente RH_TEST_BASE_URL substitui a configuração — inoperante na web.
     */
    public static function baseUrlParaLinks(): ?string
    {
        $app = self::get()['app'];
        $bruto = trim((string)($app['base_url_configurada'] ?? ''));
        if (PHP_SAPI === 'cli') {
            $teste = getenv('RH_TEST_BASE_URL');
            if ($teste !== false) {
                $bruto = trim((string)$teste);
            }
        }
        return self::validarBaseUrl($bruto, (string)($app['env'] ?? 'production'));
    }

    /** @internal exposto para teste */
    public static function validarBaseUrl(string $url, string $env = 'production'): ?string
    {
        if ($url === '' || preg_match('/[\s\x00-\x1f\\\\]/', $url)) {
            return null;
        }
        $p = parse_url($url);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) {
            return null;
        }
        $esquema = strtolower((string)$p['scheme']);
        $host = strtolower((string)$p['host']);
        $local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        $dev = in_array(strtolower($env), ['dev', 'development', 'debug', 'local'], true);
        if (!($esquema === 'https' || ($esquema === 'http' && ($local || $dev)))) {
            return null;
        }
        if (!preg_match('/^(\[[0-9a-f:]+\]|[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*)$/', $host)) {
            return null;
        }
        $porta = isset($p['port']) ? ':' . (int)$p['port'] : '';
        $caminho = rtrim((string)($p['path'] ?? ''), '/');
        if ($caminho !== '' && !preg_match('#^(/[A-Za-z0-9._~-]+)+$#', $caminho)) {
            return null;
        }
        return $esquema . '://' . $host . $porta . $caminho;
    }

    public static function app(): array
    {
        $cfg = self::get();
        return [
            'name' => $cfg['app']['name'],
            'product_name' => $cfg['app']['name'],
            'version' => (string)($cfg['app']['version'] ?? '1.0.0'),
            'release_date' => (string)($cfg['app']['release_date'] ?? ''),
            'base_url' => (string)($cfg['app']['base_url'] ?? ''),
            'public_jobs_url' => (string)($cfg['app']['public_jobs_url'] ?? ''),
            'env' => (string)($cfg['app']['env'] ?? 'development'),
            'security' => $cfg['security'],
            'mail' => $cfg['mail'],
            'logging' => $cfg['logging'],
            'database' => [
                'dsn' => $cfg['database']['dsn'],
                'user' => $cfg['database']['user'],
                'pass' => $cfg['database']['pass'],
                'options' => [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_EMULATE_PREPARES => false,
                    \PDO::ATTR_TIMEOUT => 5
                ]
            ]
        ];
    }

    /**
     * Cache-busting por ARQUIVO para assets estáticos servidos por `/assets/*` (tailwind.css,
     * admin.js, phone-utils.js, etc.) — a URL só muda quando o arquivo físico publicado muda,
     * nunca por deploy/request. Substitui o antigo esquema de `?v=<versão fixa de config/build.php>`
     * (esse stamp era gerado uma vez e nunca regenerado a cada deploy, então navegadores/CDN
     * continuavam servindo uma cópia em cache mesmo depois do arquivo mudar — ver
     * docs/claude/riscos-conhecidos.md, "cache-busting congelado").
     *
     * Lê `filemtime()` do arquivo REALMENTE servido em `public/assets/...` (a cópia publicada —
     * `assets/...` na raiz é só a fonte editada pelo desenvolvedor). Se o arquivo não existir por
     * algum motivo, cai de volta no stamp de `app()['version']` em vez de quebrar a página.
     */
    public static function assetVersion(string $relativePath): string
    {
        $file = BASE_PATH . '/public/' . ltrim($relativePath, '/');
        if (is_file($file)) {
            $mtime = filemtime($file);
            if ($mtime !== false) {
                return (string)$mtime;
            }
        }
        return (string)(self::app()['version'] ?? '1');
    }

    private static function detectEnv(string $configured): string
    {
        $configured = strtolower(trim($configured));
        if ($configured !== '' && $configured !== 'auto') {
            return $configured;
        }
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
        if ($host === '' && PHP_SAPI === 'cli') {
            return 'development';
        }
        if (
            $host === 'localhost' ||
            str_starts_with($host, 'localhost:') ||
            $host === '127.0.0.1' ||
            str_starts_with($host, '127.0.0.1:') ||
            $host === '::1'
        ) {
            return 'development';
        }
        return 'production';
    }

    private static function detectBaseUrl(string $configured): string
    {
        $configured = trim($configured);
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        $proto = (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
        $isHttps =
            (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
            (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) ||
            strtolower($proto) === 'https';
        $scheme = $isHttps ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
        $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        $basePath = rtrim(dirname($scriptName), '/');
        if ($basePath === '.' || $basePath === '\\' || $basePath === '/') {
            $basePath = '';
        }
        return rtrim($scheme . '://' . $host . $basePath, '/');
    }

    private static function detectPublicJobsUrl(string $configured, string $baseUrl): string
    {
        $configured = trim($configured);
        if ($configured !== '') {
            if (preg_match('#^https?://#i', $configured)) {
                return rtrim($configured, '/');
            }
            return rtrim($baseUrl, '/') . '/' . ltrim($configured, '/');
        }
        return rtrim($baseUrl, '/') . '/vagas';
    }
}

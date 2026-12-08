<?php
class Logger
{
    private static bool $initialized = false;
    private static string $logDir = '';
    private static string $minLevel = 'INFO';
    private static ?string $alertEmail = null;
    private static string $appEnv = 'prod';
    private static string $appName = 'rhmadeplant';
    private const LEVELS = ['DEBUG' => 10, 'INFO' => 20, 'WARNING' => 30, 'ERROR' => 40, 'CRITICAL' => 50];

    public static function init(array $app): void
    {
        if (self::$initialized) {
            return;
        }
        self::$initialized = true;
        self::$appEnv = (string)($app['env'] ?? 'prod');
        self::$appName = (string)($app['name'] ?? 'RH Madeplant');
        $logging = $app['logging'] ?? [];
        self::$minLevel = strtoupper((string)($logging['level'] ?? 'INFO'));
        if (!isset(self::LEVELS[self::$minLevel])) {
            self::$minLevel = 'INFO';
        }
        $email = trim((string)($logging['alert_email'] ?? ''));
        self::$alertEmail = $email !== '' ? $email : null;

        $dir = defined('STORAGE_PATH') ? \STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs' : dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        self::$logDir = $dir;
    }

    public static function debug(string $message, array $context = []): void
    {
        self::log('DEBUG', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::log('INFO', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::log('WARNING', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::log('ERROR', $message, $context);
    }

    public static function critical(string $message, array $context = []): void
    {
        self::log('CRITICAL', $message, $context);
    }

    public static function exception(Throwable $e, string $level = 'ERROR', array $context = []): void
    {
        $status = http_response_code();
        if ($status < 400) {
            $status = 500;
        }
        $context['exception'] = [
            'class' => get_class($e),
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
            'code' => $e->getCode(),
        ];
        $context['http_status'] = $status;
        self::log($level, 'Unhandled exception', $context);
    }

    /**
     * Contexto da requisição para diagnóstico, por LISTA DE PERMISSÃO: nunca grava o CONTEÚDO de $_GET/$_POST/$_COOKIE/$_SESSION nem cabeçalhos
     * arbitrários (só os NOMES dos campos). A URL sai sem query e com segmentos que parecem token mascarados (os links de confirmação/recuperação
     * carregam o token no caminho). Dados pessoais, senhas, tokens e segredos não entram em log por esta via.
     */
    public static function captureContext(int $statusCode = 0, array $extra = []): array
    {
        $db = Config::app()['database'] ?? [];
        $nomes = static fn($a): array => array_slice(array_map(static fn($k): string => substr(self::scrub((string)$k), 0, 40), array_keys(is_array($a) ? $a : [])), 0, 40);
        return array_merge([
            'request' => [
                'url' => self::requestUrl(),
                'method' => $_SERVER['REQUEST_METHOD'] ?? 'CLI',
                'status' => $statusCode > 0 ? $statusCode : http_response_code(),
                'get_keys' => $nomes($_GET ?? []),
                'post_keys' => $nomes($_POST ?? []),
            ],
            'server' => self::filteredServer($_SERVER ?? []),
            'session_keys' => $nomes($_SESSION ?? []),
            'database' => [
                'dsn' => self::scrub((string)($db['dsn'] ?? '')),
                'user' => self::mask((string)($db['user'] ?? '')),
            ],
        ], $extra);
    }

    public static function readLatest(int $maxLines = 300): array
    {
        if (self::$logDir === '') {
            return [];
        }
        $file = self::$logDir . DIRECTORY_SEPARATOR . 'app-' . date('Y-m-d') . '.jsonl';
        if (!is_file($file)) {
            return [];
        }
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        $lines = array_slice($lines, -1 * max(1, $maxLines));
        $rows = [];
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $rows[] = $decoded;
            }
        }
        return $rows;
    }

    public static function log(string $level, string $message, array $context = []): void
    {
        $level = strtoupper($level);
        if (!isset(self::LEVELS[$level])) {
            $level = 'INFO';
        }
        if (self::LEVELS[$level] < self::LEVELS[self::$minLevel]) {
            return;
        }
        if (self::$logDir === '') {
            return;
        }
        $file = self::$logDir . DIRECTORY_SEPARATOR . 'app-' . date('Y-m-d') . '.jsonl';
        $record = [
            'timestamp' => date('c'),
            'level' => $level,
            'app' => self::$appName,
            'env' => self::$appEnv,
            'message' => self::scrub($message),
            'context' => self::redact($context),
        ];
        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        @chmod($file, 0644);

        if (($level === 'CRITICAL' || $level === 'ERROR') && self::$alertEmail !== null) {
            $subject = '[RH Madeplant] ' . $level . ' detectado';
            $body = "Mensagem: {$message}\nTimestamp: {$record['timestamp']}\nURL: " . self::requestUrl();
            @mail(self::$alertEmail, $subject, $body);
        }
    }

    private static function requestUrl(): string
    {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = self::scrub(substr((string)($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost')), 0, 120));
        return $scheme . '://' . $host . self::sanitizeUrl((string)($_SERVER['REQUEST_URI'] ?? ''));
    }

    /** Só o CAMINHO: sem query/fragmento; segmento longo de caracteres de token (hex/base64url) vira {token}; resto passa pela limpeza de padrões. */
    public static function sanitizeUrl(string $url): string
    {
        $caminho = (string)preg_replace('/^[a-z][a-z0-9+.-]*:\/\/[^\/?#]*/i', '', $url);
        $caminho = explode('#', explode('?', $caminho, 2)[0], 2)[0];
        $segmentos = array_map(static fn(string $s): string => preg_match('/^[A-Za-z0-9_-]{20,}$/', $s) === 1 ? '{token}' : $s, explode('/', $caminho));
        return self::scrub(substr(implode('/', $segmentos), 0, 300));
    }

    /** Remove de um TEXTO os padrões sensíveis: e-mail (mantém o domínio), CPF/11 dígitos, tokens longos e o valor de "Duplicate entry". */
    public static function scrub(string $texto): string
    {
        if ($texto === '') {
            return $texto;
        }
        $texto = (string)preg_replace("/Duplicate entry '[^']*'/i", "Duplicate entry '***'", $texto);
        $texto = (string)preg_replace('/[A-Za-z0-9._%+\-]+@([A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+)/', '***@$1', $texto);
        $texto = (string)preg_replace('/(?<!\d)\d{3}\.?\d{3}\.?\d{3}-?\d{2}(?!\d)/', '[cpf]', $texto);
        return (string)preg_replace('/(?<![A-Za-z0-9])[A-Fa-f0-9]{32,}(?![A-Za-z0-9])|(?<![A-Za-z0-9_-])[A-Za-z0-9_-]{40,}(?![A-Za-z0-9_-])/', '[token]', $texto);
    }

    private static function mask(string $value): string
    {
        $len = strlen($value);
        if ($len <= 2) {
            return str_repeat('*', $len);
        }
        return substr($value, 0, 1) . str_repeat('*', $len - 2) . substr($value, -1);
    }

    private static function redact($value)
    {
        // Chaves cujo VALOR nunca é gravado (por trecho do nome): credenciais, tokens e dados pessoais comuns do Portal.
        $sensitive = ['password', 'pass', 'senha', 'token', 'csrf', 'cookie', 'authorization', 'secret', 'cpf', 'cnpj', 'mail', 'telefone', 'celular', 'phone',
            'nome', 'name', 'experiencia', 'qualificacoes', 'curriculo', 'endereco', 'address', 'nascimento', 'birth'];
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $key = strtolower((string)$k);
                $hide = false;
                foreach ($sensitive as $needle) {
                    if (strpos($key, $needle) !== false) {
                        $hide = true;
                        break;
                    }
                }
                $out[$k] = $hide ? '[REDACTED]' : self::redact($v);
            }
            return $out;
        }
        if (is_object($value)) {
            return '[OBJECT ' . get_class($value) . ']';
        }
        if (is_string($value)) {
            if (strlen($value) > 600) {
                $value = substr($value, 0, 600) . '...[TRUNCATED]';
            }
            return self::scrub($value); // padrões sensíveis em QUALQUER texto (mensagem de exceção, trace, detalhe)
        }
        return $value;
    }

    private static function filteredServer(array $server): array
    {
        // Lista de permissão: nenhum cabeçalho arbitrário (Cookie, Authorization, X-*, ...) e nenhuma query string.
        $out = [];
        foreach (['REQUEST_METHOD', 'HTTP_HOST', 'REMOTE_ADDR', 'SERVER_PORT', 'SERVER_PROTOCOL', 'REQUEST_TIME', 'HTTPS', 'SCRIPT_NAME'] as $key) {
            if (array_key_exists($key, $server) && is_scalar($server[$key])) {
                $out[$key] = self::scrub(substr((string)$server[$key], 0, 120));
            }
        }
        if (isset($server['REQUEST_URI'])) {
            $out['REQUEST_URI'] = self::sanitizeUrl((string)$server['REQUEST_URI']);
        }
        if (isset($server['HTTP_USER_AGENT'])) {
            $out['HTTP_USER_AGENT'] = self::scrub(substr((string)$server['HTTP_USER_AGENT'], 0, 200));
        }
        if (isset($server['HTTP_REFERER'])) {
            $out['HTTP_REFERER'] = self::sanitizeUrl((string)$server['HTTP_REFERER']);
        }
        return $out;
    }
}

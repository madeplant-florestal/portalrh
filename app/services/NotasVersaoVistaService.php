<?php

/**
 * "Novidades não consultadas": última versão funcional (CalVer) cujas notas o usuário abriu, por USUÁRIO (coluna `usuarios.notas_versao_vista`),
 * valendo para todos os dispositivos. Sem a coluna (migration ainda não aplicada) o Portal funciona normalmente e o marcador cai para um
 * cookie por navegador — nunca há ALTER TABLE automático, e o login/autenticação jamais lê esta coluna.
 *
 * Regras: o id do usuário vem da sessão (nunca do pedido); a versão é validada contra o manifesto INSTALADO; a gravação é monotônica
 * (UPDATE condicional comparando a chave numérica no próprio SQL — rollback ou acessos simultâneos nunca fazem a leitura retroceder; mesma
 * versão não regrava). Erros de banco não escapam e não são repetidos a cada página (a leitura só consulta a coluna se a sonda diz que existe).
 */
final class NotasVersaoVistaService
{
    public const COOKIE = 'prh_notas_vistas';
    private const TTL_SONDA_OK = 300;
    private const TTL_SONDA_AUSENTE = 30;

    /** @var array<string,bool> memo por diretório de sonda (por requisição) */
    private static array $memoSonda = [];

    public function __construct(private readonly ?PDO $pdo = null, private readonly ?string $diretorio = null) {}

    /** Chave que ordena CalVer lexicograficamente (data com largura fixa + N com zeros à esquerda): .10 > .9. null se inválida. */
    public static function chaveOrdem(?string $versao): ?string
    {
        if ($versao === null || !ReleaseNotesService::versaoValida($versao)) {
            return null;
        }
        return substr($versao, 0, 10) . str_pad(substr($versao, 11), 4, '0', STR_PAD_LEFT);
    }

    public static function nomeCookie(int $usuarioId): string
    {
        return self::COOKIE . '_' . substr(sha1((string)$usuarioId), 0, 10);
    }

    /** A coluna existe? Sonda em information_schema, memorizada em arquivo (curto) para não consultar a cada página. */
    public function colunaDisponivel(): bool
    {
        $dir = $this->diretorio ?? ((defined('STORAGE_PATH') ? STORAGE_PATH : dirname(__DIR__, 2) . '/storage') . '/versao');
        if (isset(self::$memoSonda[$dir])) {
            return self::$memoSonda[$dir];
        }
        $arq = $dir . '/coluna-notas.json';
        $c = is_file($arq) ? json_decode((string)@file_get_contents($arq), true) : null;
        if (is_array($c) && isset($c['ok'], $c['ts']) && (time() - (int)$c['ts']) < ($c['ok'] ? self::TTL_SONDA_OK : self::TTL_SONDA_AUSENTE)) {
            return self::$memoSonda[$dir] = (bool)$c['ok'];
        }
        $ok = false;
        try {
            $pdo = $this->pdo ?? Database::conn();
            $st = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'notas_versao_vista'");
            $ok = (int)$st->fetchColumn() > 0;
        } catch (\Throwable) {
            $ok = false;
        }
        try {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents($arq, json_encode(['ok' => $ok, 'ts' => time()]));
        } catch (\Throwable) {
        }
        return self::$memoSonda[$dir] = $ok;
    }

    /** Para testes: esquece a sonda memorizada. */
    public static function limparMemo(): void
    {
        self::$memoSonda = [];
    }

    /**
     * Última versão vista pelo usuário: do banco (se a coluna existe) ou do cookie do navegador. null = nunca consultou/indisponível.
     */
    public function vista(int $usuarioId): ?string
    {
        if ($usuarioId > 0 && $this->colunaDisponivel()) {
            try {
                $st = ($this->pdo ?? Database::conn())->prepare('SELECT notas_versao_vista FROM usuarios WHERE id = ?');
                $st->execute([$usuarioId]);
                $v = $st->fetchColumn();
                return is_string($v) && ReleaseNotesService::versaoValida($v) ? $v : null;
            } catch (\Throwable) {
                return null;
            }
        }
        $c = (string)($_COOKIE[self::nomeCookie($usuarioId)] ?? '');
        return ReleaseNotesService::versaoValida($c) ? $c : null;
    }

    /**
     * Registra a leitura. @param list<array<string,mixed>> $releases manifesto INSTALADO
     * @return string 'gravado' | 'ja_lido' | 'invalida' | 'indisponivel' (sem coluna: usar o cookie) | 'falha'
     */
    public function registrar(int $usuarioId, string $versao, array $releases): string
    {
        if ($usuarioId <= 0 || !in_array($versao, array_column($releases, 'versao'), true)) {
            return 'invalida'; // inexistente no manifesto instalado (inclui versões futuras e lixo)
        }
        if (!$this->colunaDisponivel()) {
            return 'indisponivel';
        }
        $chave = self::chaveOrdem($versao);
        try {
            $st = ($this->pdo ?? Database::conn())->prepare(
                "UPDATE usuarios SET notas_versao_vista = ?
                 WHERE id = ? AND (notas_versao_vista IS NULL
                    OR CONCAT(SUBSTRING(notas_versao_vista, 1, 10), LPAD(SUBSTRING(notas_versao_vista, 12), 4, '0')) < ?)"
            );
            $st->execute([$versao, $usuarioId, $chave]);
            return $st->rowCount() > 0 ? 'gravado' : 'ja_lido';
        } catch (\Throwable $e) {
            if (class_exists('Logger', false)) {
                Logger::warning('Falha ao registrar leitura das notas de versão', ['usuario' => $usuarioId]);
            }
            return 'falha';
        }
    }
}

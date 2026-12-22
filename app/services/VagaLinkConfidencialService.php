<?php
/**
 * VC-01 — link exclusivo das vagas confidenciais: `{app.base_url}/oportunidade/{token}`.
 *
 * Segurança:
 *  - Token = 32 bytes de `random_bytes` (256 bits) em base64url (43 caracteres). Sem relação com id/data/título.
 *  - No banco ficam: SHA-256 do token (única coisa usada para BUSCAR — o token nunca é pesquisado em claro) e o token CIFRADO com
 *    AES-256-GCM (para o RH copiar de novo). A chave vem de `security.vagas_confidenciais_chave` (config/local.php, fora do banco, ≥ 32
 *    caracteres), derivada por HKDF. NÃO há fallback: sem chave, gerar/copiar link é recusado (fail-closed). O vazamento só do banco não revela links.
 *  - A URL usa SOMENTE `app.base_url` (Config::baseUrlParaLinks) — nunca Host/X-Forwarded-*. Sem base válida, o link não é montado.
 *  - Estados: ativo | suspenso | revogado. No máximo 1 link NÃO revogado por vaga. Regenerar revoga o anterior NA HORA; reabrir a vaga
 *    não reativa link revogado; voltar a vaga para pública revoga todos.
 *  - Auditoria nunca recebe token nem URL.
 */
final class VagaLinkConfidencialService
{
    public const ATIVO = 'ativo';
    public const SUSPENSO = 'suspenso';
    public const REVOGADO = 'revogado';
    private const TOKEN_REGEX = '/^[A-Za-z0-9_-]{43}$/';

    public static function chaveConfigurada(): bool
    {
        return self::chave() !== null;
    }

    public static function baseConfigurada(): bool
    {
        return Config::baseUrlParaLinks() !== null;
    }

    /** Pré-requisitos para gerar/copiar links (a UI avisa o RH quando faltam). @return array{ok:bool,erro:?string} */
    public static function prontoParaLinks(): array
    {
        if (!VagaVisibilidadeService::schemaSuporta()) {
            return ['ok' => false, 'erro' => 'Banco ainda sem a estrutura de vagas confidenciais (migration pendente).'];
        }
        if (!self::chaveConfigurada()) {
            return ['ok' => false, 'erro' => 'Chave de proteção dos links não configurada no servidor (security.vagas_confidenciais_chave). Avise o suporte técnico.'];
        }
        if (!self::baseConfigurada()) {
            return ['ok' => false, 'erro' => 'Endereço oficial do portal (app.base_url) não configurado no servidor. Avise o suporte técnico.'];
        }
        return ['ok' => true, 'erro' => null];
    }

    /** @internal exposto para teste */
    public static function gerarToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function formatoValido(string $token): bool
    {
        return preg_match(self::TOKEN_REGEX, $token) === 1;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function chave(): ?string
    {
        $bruta = trim((string)(Config::get()['security']['vagas_confidenciais_chave'] ?? ''));
        if (PHP_SAPI === 'cli') {
            $teste = getenv('RH_TEST_VAGAS_CONF_CHAVE');
            if ($teste !== false) {
                $bruta = trim((string)$teste);
            }
        }
        if (strlen($bruta) < 32) {
            return null;
        }
        return hash_hkdf('sha256', $bruta, 32, 'rh-madeplant:vaga-link-confidencial:v1');
    }

    private static function cifrar(string $token): string
    {
        $k = self::chave();
        if ($k === null) {
            throw new RuntimeException('Chave dos links confidenciais não configurada.');
        }
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($token, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ct === false) {
            throw new RuntimeException('Falha ao proteger o link.');
        }
        return base64_encode($iv . $tag . $ct);
    }

    private static function decifrar(string $blob): ?string
    {
        $k = self::chave();
        $raw = base64_decode($blob, true);
        if ($k === null || $raw === false || strlen($raw) < 12 + 16 + 1) {
            return null;
        }
        $t = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), '');
        return ($t !== false && self::formatoValido($t)) ? $t : null;
    }

    /** URL completa do token, só a partir de app.base_url. */
    public static function urlDoToken(string $token): ?string
    {
        $base = Config::baseUrlParaLinks();
        return $base === null ? null : rtrim($base, '/') . '/oportunidade/' . $token;
    }

    /** Link vigente (não revogado) da vaga, sem token. @return ?array{id:int,vaga_id:int,situacao:string,criado_em:string,situacao_alterada_em:?string} */
    public static function linkDaVaga(int $vagaId): ?array
    {
        if (!VagaVisibilidadeService::schemaSuporta()) {
            return null;
        }
        $st = Database::conn()->prepare(
            "SELECT id, vaga_id, situacao, criado_em, situacao_alterada_em FROM vaga_links_confidenciais WHERE vaga_id = ? AND situacao <> 'revogado' ORDER BY id DESC LIMIT 1"
        );
        $st->execute([$vagaId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /**
     * Para a tela do RH (Admin/RH, validado pelo chamador): URL para copiar. Devolve null se não há link vigente, a chave/base faltam ou o
     * token cifrado não decifra (chave trocada) — nunca lança nem registra o token.
     */
    public static function urlParaCopiar(int $vagaId): ?string
    {
        if (!VagaVisibilidadeService::podeGerenciar() || !self::prontoParaLinks()['ok']) {
            return null;
        }
        $st = Database::conn()->prepare("SELECT token_cifrado FROM vaga_links_confidenciais WHERE vaga_id = ? AND situacao <> 'revogado' ORDER BY id DESC LIMIT 1");
        $st->execute([$vagaId]);
        $blob = $st->fetchColumn();
        if (!is_string($blob)) {
            return null;
        }
        $token = self::decifrar($blob);
        return $token === null ? null : self::urlDoToken($token);
    }

    /**
     * Garante UM link vigente para a vaga confidencial (cria se não houver não-revogado). Idempotente. @return array{ok:bool,criado:bool,erro:?string}
     */
    public static function garantirLink(int $vagaId, ?int $usuarioId): array
    {
        $pronto = self::prontoParaLinks();
        if (!$pronto['ok']) {
            return ['ok' => false, 'criado' => false, 'erro' => $pronto['erro']];
        }
        $pdo = Database::conn();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $v = $pdo->prepare('SELECT visibilidade FROM vagas WHERE id = ? FOR UPDATE');
            $v->execute([$vagaId]);
            if ($v->fetchColumn() !== VagaVisibilidadeService::CONFIDENCIAL) {
                throw new RuntimeException('Vaga não confidencial.');
            }
            if (self::linkDaVaga($vagaId) !== null) {
                if ($own) {
                    $pdo->commit();
                }
                return ['ok' => true, 'criado' => false, 'erro' => null];
            }
            self::inserir($vagaId, $usuarioId);
            if ($own) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::error('Vaga confidencial: falha ao garantir link', ['vaga_id' => $vagaId]);
            return ['ok' => false, 'criado' => false, 'erro' => 'Não foi possível criar o link exclusivo.'];
        }
        VagaVisibilidadeService::auditar($vagaId, 'link_criado', $usuarioId);
        return ['ok' => true, 'criado' => true, 'erro' => null];
    }

    private static function inserir(int $vagaId, ?int $usuarioId): void
    {
        $token = self::gerarToken();
        $st = Database::conn()->prepare("INSERT INTO vaga_links_confidenciais (vaga_id, token_hash, token_cifrado, situacao, criado_por) VALUES (?,?,?,'ativo',?)");
        $st->execute([$vagaId, self::hash($token), self::cifrar($token), $usuarioId]);
    }

    /** Gera NOVO link: o anterior (ativo ou suspenso) é revogado imediatamente, na mesma transação. */
    public static function regenerar(int $vagaId, ?int $usuarioId): array
    {
        $pronto = self::prontoParaLinks();
        if (!$pronto['ok']) {
            return ['ok' => false, 'erro' => $pronto['erro']];
        }
        $pdo = Database::conn();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $v = $pdo->prepare('SELECT visibilidade FROM vagas WHERE id = ? FOR UPDATE');
            $v->execute([$vagaId]);
            if ($v->fetchColumn() !== VagaVisibilidadeService::CONFIDENCIAL) {
                throw new RuntimeException('Vaga não confidencial.');
            }
            $pdo->prepare("UPDATE vaga_links_confidenciais SET situacao = 'revogado', situacao_alterada_em = NOW(), situacao_alterada_por = ? WHERE vaga_id = ? AND situacao <> 'revogado'")
                ->execute([$usuarioId, $vagaId]);
            self::inserir($vagaId, $usuarioId);
            if ($own) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::error('Vaga confidencial: falha ao regenerar link', ['vaga_id' => $vagaId]);
            return ['ok' => false, 'erro' => 'Não foi possível gerar o novo link.'];
        }
        VagaVisibilidadeService::auditar($vagaId, 'link_regenerado', $usuarioId, 'link anterior revogado');
        return ['ok' => true, 'erro' => null];
    }

    /** Suspende (ativo→suspenso) ou reativa (suspenso→ativo). Revogado nunca volta. */
    public static function alterarSituacao(int $vagaId, string $nova, ?int $usuarioId): array
    {
        if (!in_array($nova, [self::ATIVO, self::SUSPENSO], true)) {
            return ['ok' => false, 'erro' => 'Situação inválida.'];
        }
        $de = $nova === self::ATIVO ? self::SUSPENSO : self::ATIVO;
        $st = Database::conn()->prepare('UPDATE vaga_links_confidenciais SET situacao = ?, situacao_alterada_em = NOW(), situacao_alterada_por = ? WHERE vaga_id = ? AND situacao = ?');
        $st->execute([$nova, $usuarioId, $vagaId, $de]);
        if ($st->rowCount() < 1) {
            return ['ok' => false, 'erro' => $nova === self::ATIVO ? 'Não há link suspenso para reativar.' : 'Não há link ativo para suspender.'];
        }
        VagaVisibilidadeService::auditar($vagaId, $nova === self::ATIVO ? 'link_reativado' : 'link_suspenso', $usuarioId);
        return ['ok' => true, 'erro' => null];
    }

    /** Revoga todos os links da vaga (ex.: voltou a ser pública). @return int links revogados */
    public static function revogarTodos(int $vagaId, ?int $usuarioId, string $motivo = ''): int
    {
        if (!VagaVisibilidadeService::schemaSuporta()) {
            return 0;
        }
        $st = Database::conn()->prepare("UPDATE vaga_links_confidenciais SET situacao = 'revogado', situacao_alterada_em = NOW(), situacao_alterada_por = ? WHERE vaga_id = ? AND situacao <> 'revogado'");
        $st->execute([$usuarioId, $vagaId]);
        $n = $st->rowCount();
        if ($n > 0) {
            VagaVisibilidadeService::auditar($vagaId, 'link_revogado', $usuarioId, $motivo);
        }
        return $n;
    }

    /**
     * Resolve o token do visitante: devolve a vaga SOMENTE se formato válido, hash conhecido, link ATIVO, vaga confidencial e aberta
     * (recebimento_confidencial = 1, ou seja, não encerrada/suspensa/rascunho). Qualquer outro caso = null (a página mostra mensagem genérica, sem dado algum da vaga).
     */
    public static function resolver(string $token): ?array
    {
        if (!VagaVisibilidadeService::schemaSuporta() || !self::formatoValido($token)) {
            return null;
        }
        $st = Database::conn()->prepare(
            "SELECT v.id FROM vaga_links_confidenciais l
             INNER JOIN vagas v ON v.id = l.vaga_id
             WHERE l.token_hash = ? AND l.situacao = 'ativo' AND v.visibilidade = 'confidencial' AND v.recebimento_confidencial = 1 LIMIT 1"
        );
        $st->execute([self::hash($token)]);
        $id = $st->fetchColumn();
        if ($id === false) {
            return null;
        }
        return Vaga::find((int)$id, null, true);
    }
}

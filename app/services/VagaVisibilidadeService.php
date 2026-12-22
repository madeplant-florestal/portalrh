<?php
/**
 * VC-01 — política CENTRAL de visibilidade de vagas (pública × confidencial).
 *
 * Regras (única fonte; nenhum outro lugar decide isto):
 *  - Vaga confidencial NUNCA aparece em superfície pública (site, /vagas, /vaga/{id}, /api/public/vagas, check-cpf por id, candidatura por id).
 *    O acesso externo é só pelo link exclusivo (`/oportunidade/{token}`, ver VagaLinkConfidencialService).
 *  - Internamente, SÓ as roles `admin` e `rh` enxergam vaga confidencial (e o que dela deriva: candidaturas, Kanban, currículos...). Gestor,
 *    Viewer e demais perfis NUNCA — nem como supervisor, nem por setor gerenciado, nem por permissão avulsa. O critério é a role da sessão;
 *    `is_supervisor`/permissões são deliberadamente ignorados.
 *  - Fail-closed no código, fail-open no schema: antes da migration (coluna ausente) tudo é público e a UI não oferece a opção.
 */
final class VagaVisibilidadeService
{
    public const PUBLICA = 'publica';
    public const CONFIDENCIAL = 'confidencial';

    private static ?bool $suporta = null;

    /** O banco já tem `vagas.visibilidade` + tabelas do link? (migration manual; o código publicado antes dela segue funcionando) */
    public static function schemaSuporta(): bool
    {
        if (self::$suporta === null) {
            $st = Database::conn()->query(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vagas' AND COLUMN_NAME IN ('visibilidade', 'recebimento_confidencial')"
            );
            self::$suporta = (int)$st->fetchColumn() === 2;
        }
        return self::$suporta;
    }

    /** Só para testes. */
    public static function forcarSchemaParaTeste(?bool $valor): void
    {
        self::$suporta = $valor;
    }

    /**
     * DISPONIBILIDADE para candidaturas — única definição (nenhum outro lugar interpreta `ativo` sozinho):
     *  - pública: `ativo = 1` (a vitrine pública e o código legado continuam usando só isso);
     *  - confidencial: `recebimento_confidencial = 1` com `ativo = 0` SEMPRE (o banco recusa confidencial com ativo = 1: CHECK
     *    `chk_vagas_confidencial_inativa`), assim código legado, que só conhece `ativo`, jamais a publica nem aceita candidatura pelo site.
     * Rascunho, suspensão e encerramento seguem distintos: rascunho = nunca publicada (`publicada_em` nulo); suspensa/encerrada = aberta = 0.
     */
    public static function sqlAberta(string $alias = 'v'): string
    {
        return self::schemaSuporta() ? "({$alias}.ativo = 1 OR {$alias}.recebimento_confidencial = 1)" : "{$alias}.ativo = 1";
    }

    /** Fragmento de SELECT `aberta` (0/1) — usado por Vaga::find/all para a tela/controller não interpretarem `ativo` sozinhos. */
    public static function colunaAberta(string $alias = 'v'): string
    {
        return ', CASE WHEN ' . self::sqlAberta($alias) . ' THEN 1 ELSE 0 END AS aberta';
    }

    /** A vaga (linha) está aberta para candidaturas? Usa `aberta` quando presente; senão deriva de ativo/recebimento_confidencial. */
    public static function estaAberta(?array $vaga): bool
    {
        if ($vaga === null) {
            return false;
        }
        if (array_key_exists('aberta', $vaga)) {
            return (int)$vaga['aberta'] === 1;
        }
        return (int)($vaga['ativo'] ?? 0) === 1 || (int)($vaga['recebimento_confidencial'] ?? 0) === 1;
    }

    /**
     * Traduz "aberta?" do formulário para o que é gravado: [ativo, recebimento_confidencial]. Confidencial NUNCA grava ativo = 1.
     * @return array{0:int,1:int}
     */
    public static function estadoParaGravar(string $visibilidade, bool $aberta): array
    {
        return $visibilidade === self::CONFIDENCIAL ? [0, $aberta ? 1 : 0] : [$aberta ? 1 : 0, 0];
    }

    /** Quem enxerga vaga confidencial: role admin ou rh da SESSÃO (nunca supervisor/Gestor/Viewer). */
    public static function podeVerConfidenciais(): bool
    {
        return in_array((string)Auth::role(), ['admin', 'rh'], true);
    }

    /** Só Admin/RH alteram a visibilidade. */
    public static function podeGerenciar(): bool
    {
        return self::podeVerConfidenciais();
    }

    /** Condição SQL "só vagas públicas" (superfícies públicas). Sem coluna = tudo público. */
    public static function sqlSomentePublicas(string $alias = 'v'): string
    {
        return self::schemaSuporta() ? "COALESCE({$alias}.visibilidade, 'publica') = 'publica'" : '1 = 1';
    }

    /**
     * Condição SQL conforme o usuário da sessão: Admin/RH = sem restrição; demais = só públicas. Serve também para LEFT JOIN
     * (alias sem linha => NULL => tratado como pública, e a linha de origem segue a regra dela mesma).
     */
    public static function sqlVisivelAoUsuario(string $alias = 'v'): string
    {
        return self::podeVerConfidenciais() ? '1 = 1' : self::sqlSomentePublicas($alias);
    }

    /** Fragmento de SELECT com a visibilidade da vaga (alias `$alias`) — 'publica' fixa antes da migration. */
    public static function colunaSelect(string $alias = 'v', string $como = 'vaga_visibilidade'): string
    {
        return self::schemaSuporta() ? ", {$alias}.visibilidade AS {$como}" : ", 'publica' AS {$como}";
    }

    /** Cadeado (SVG constante, sem dados do usuário) para telas internas de Admin/RH. */
    public static function cadeadoHtml(): string
    {
        return '<svg class="mr-1 inline-block h-3.5 w-3.5 align-text-bottom text-text-muted" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" role="img" aria-label="Vaga confidencial"><title>Vaga confidencial</title><rect x="5" y="11" width="14" height="9" rx="2"/><path stroke-linecap="round" d="M8 11V8a4 4 0 118 0v3"/></svg>';
    }

    /** Título para exibição interna: cadeado + título escapado quando a vaga é confidencial (valor de `vaga_visibilidade`/`visibilidade`). */
    public static function tituloHtml(string $titulo, ?string $visibilidade): string
    {
        return ($visibilidade === self::CONFIDENCIAL ? self::cadeadoHtml() : '') . Security::e($titulo);
    }

    /** A vaga (linha do banco) é confidencial? */
    public static function ehConfidencial(?array $vaga): bool
    {
        return $vaga !== null && ($vaga['visibilidade'] ?? self::PUBLICA) === self::CONFIDENCIAL;
    }

    /** Consulta direta (usada em fluxos sem linha de vaga em mãos: webhooks, e-mails, exportações). */
    public static function vagaIdEhConfidencial(int $vagaId): bool
    {
        if ($vagaId <= 0 || !self::schemaSuporta()) {
            return false;
        }
        $st = Database::conn()->prepare('SELECT visibilidade FROM vagas WHERE id = ? LIMIT 1');
        $st->execute([$vagaId]);
        return $st->fetchColumn() === self::CONFIDENCIAL;
    }

    /** A candidatura pertence a vaga confidencial? */
    public static function candidaturaEhConfidencial(int $candidaturaId): bool
    {
        if ($candidaturaId <= 0 || !self::schemaSuporta()) {
            return false;
        }
        $st = Database::conn()->prepare('SELECT v.visibilidade FROM candidaturas c INNER JOIN vagas v ON v.id = c.vaga_id WHERE c.id = ? LIMIT 1');
        $st->execute([$candidaturaId]);
        return $st->fetchColumn() === self::CONFIDENCIAL;
    }

    /** Pode o usuário da sessão ver esta vaga (id)? Vaga inexistente => false. */
    public static function usuarioPodeVerVagaId(int $vagaId): bool
    {
        return self::podeVerConfidenciais() || !self::vagaIdEhConfidencial($vagaId);
    }

    /** Pode o usuário da sessão ver a candidatura (via a vaga dela)? */
    public static function usuarioPodeVerCandidatura(int $candidaturaId): bool
    {
        return self::podeVerConfidenciais() || !self::candidaturaEhConfidencial($candidaturaId);
    }

    /** Normaliza o valor vindo do formulário: qualquer coisa fora do enum vira 'publica'. */
    public static function normalizar(mixed $valor): string
    {
        return $valor === self::CONFIDENCIAL ? self::CONFIDENCIAL : self::PUBLICA;
    }

    /**
     * Trilha de auditoria. `$detalhe` é texto curto SEM token (o chamador nunca passa token/URL do link). Falha de auditoria não derruba a operação
     * principal, mas é registrada no log (sem dados sensíveis).
     */
    public static function auditar(int $vagaId, string $evento, ?int $usuarioId, string $detalhe = ''): void
    {
        if (!self::schemaSuporta()) {
            return;
        }
        try {
            $ip = PHP_SAPI === 'cli' ? null : Security::clientIp();
            $st = Database::conn()->prepare('INSERT INTO vaga_visibilidade_auditoria (vaga_id, evento, usuario_id, ip, detalhe) VALUES (?,?,?,?,?)');
            $st->execute([$vagaId, mb_substr($evento, 0, 40), $usuarioId, $ip, $detalhe === '' ? null : mb_substr($detalhe, 0, 255)]);
        } catch (Throwable $e) {
            Logger::error('Vaga confidencial: falha ao gravar auditoria', ['vaga_id' => $vagaId, 'evento' => $evento]);
        }
    }

    /** @return array<int,array<string,mixed>> */
    public static function historico(int $vagaId, int $limite = 20): array
    {
        if (!self::schemaSuporta()) {
            return [];
        }
        $st = Database::conn()->prepare(
            'SELECT a.evento, a.detalhe, a.criado_em, a.usuario_id FROM vaga_visibilidade_auditoria a WHERE a.vaga_id = ? ORDER BY a.id DESC LIMIT ' . max(1, min(100, $limite))
        );
        $st->execute([$vagaId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}

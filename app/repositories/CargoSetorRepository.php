<?php

/**
 * Vínculos complementares Cargo x Setor (`cargo_setores`), geridos pelo RH/Admin. Cada par tem um `status`: só `aprovado` libera a
 * Solicitação de Vaga (regra em CargoSetorMetadadosRepository). Nada é apagado: revogar/rejeitar muda o status, e a linha que
 * permanece impede que uma rotina reinsira o par como novidade.
 */
class CargoSetorRepository
{
    public const PENDENTE = 'pendente';
    public const APROVADO = 'aprovado';
    public const REJEITADO = 'rejeitado';
    public const REVOGADO = 'revogado';

    private static ?bool $autorizacaoDisponivel = null;

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::conn();
    }

    public function connection(): PDO
    {
        return $this->pdo;
    }

    /** A migration 2026-12-14 foi aplicada? Sem ela nenhum vínculo complementar libera solicitação (o código pode chegar antes do banco). */
    public static function autorizacaoDisponivel(?PDO $pdo = null): bool
    {
        if (self::$autorizacaoDisponivel === null) {
            $pdo ??= Database::conn();
            $total = (int)$pdo->query(
                "SELECT (SELECT COUNT(*) FROM information_schema.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cargo_setores' AND COLUMN_NAME = 'status')
                      + (SELECT COUNT(*) FROM information_schema.TABLES
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cargo_setores_historico')"
            )->fetchColumn();
            self::$autorizacaoDisponivel = $total === 2;
        }
        return self::$autorizacaoDisponivel;
    }

    public function buscarCargo(int $cargoId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, nome, slug, codigo_cargo, ativo, created_at FROM cargos WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$cargoId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public function buscarSetor(int $setorId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.id, s.nome, s.slug, s.codigo_setor, s.ativo, s.created_at, s.empresa_id, e.nome AS empresa_nome, e.ativo AS empresa_ativa
             FROM setores s
             LEFT JOIN empresas e ON e.id = s.empresa_id
             WHERE s.id = ?
             LIMIT 1"
        );
        $stmt->execute([$setorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public function cargoExists(int $cargoId): bool
    {
        return $this->buscarCargo($cargoId) !== null;
    }

    public function setorExists(int $setorId): bool
    {
        return $this->buscarSetor($setorId) !== null;
    }

    /** Existe linha para o par, em qualquer status. */
    public function relationshipExists(int $cargoId, int $setorId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM cargo_setores WHERE cargo_id = ? AND setor_id = ?'
        );
        $stmt->execute([$cargoId, $setorId]);

        return (int)$stmt->fetchColumn() > 0;
    }

    /** Status do par; null quando não há linha. Trava a linha quando chamado dentro de transação. */
    public function statusDoVinculo(int $cargoId, int $setorId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT status FROM cargo_setores WHERE cargo_id = ? AND setor_id = ? FOR UPDATE');
        $stmt->execute([$cargoId, $setorId]);
        $status = $stmt->fetchColumn();

        return $status === false ? null : (string)$status;
    }

    public function inserirAprovado(int $cargoId, int $setorId, ?int $usuarioId): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO cargo_setores (cargo_id, setor_id, status, origem, decidido_por_usuario_id, decidido_em)
             VALUES (?, ?, ?, 'manual', ?, NOW())"
        );
        $stmt->execute([$cargoId, $setorId, self::APROVADO, $usuarioId]);
    }

    /** Muda só a decisão; `origem` e `created_at` preservam a procedência. */
    public function alterarStatus(int $cargoId, int $setorId, string $status, ?int $usuarioId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE cargo_setores SET status = ?, decidido_por_usuario_id = ?, decidido_em = NOW() WHERE cargo_id = ? AND setor_id = ?'
        );
        $stmt->execute([$status, $usuarioId, $cargoId, $setorId]);
    }

    public function registrarHistorico(int $cargoId, int $setorId, string $acao, ?string $anterior, string $novo, ?int $usuarioId, ?string $justificativa, ?string $ip): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO cargo_setores_historico (cargo_id, setor_id, acao, status_anterior, status_novo, usuario_id, justificativa, ip)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$cargoId, $setorId, $acao, $anterior, $novo, $usuarioId, $justificativa, $ip]);
    }

    /** Histórico de um Cargo ou de um Setor, do mais recente para o mais antigo. */
    public function listarHistorico(?int $cargoId, ?int $setorId, int $limite = 100): array
    {
        if (!self::autorizacaoDisponivel($this->pdo)) {
            return [];
        }
        $coluna = $cargoId !== null ? 'h.cargo_id' : 'h.setor_id';
        $stmt = $this->pdo->prepare(
            "SELECT h.acao, h.status_anterior, h.status_novo, h.justificativa, h.criado_em,
                    c.nome AS cargo_nome, s.nome AS setor_nome, u.nome AS usuario_nome
             FROM cargo_setores_historico h
             LEFT JOIN cargos c ON c.id = h.cargo_id
             LEFT JOIN setores s ON s.id = h.setor_id
             LEFT JOIN usuarios u ON u.id = h.usuario_id
             WHERE {$coluna} = ?
             ORDER BY h.id DESC
             LIMIT " . max(1, $limite)
        );
        $stmt->execute([$cargoId ?? $setorId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Setores do Cargo: vínculos do cadastro (qualquer status) e os oficiais do METADADOS. */
    public function listarSetoresPorCargo(int $cargoId): array
    {
        return $this->listarVinculos('setores', 's', 'setor_id', 'cargo_id', $cargoId, 's.codigo_setor');
    }

    /** Cargos do Setor: vínculos do cadastro (qualquer status) e os oficiais do METADADOS. */
    public function listarCargosPorSetor(int $setorId): array
    {
        return $this->listarVinculos('cargos', 'c', 'cargo_id', 'setor_id', $setorId, 'c.codigo_cargo');
    }

    /** Identificadores vêm só dos dois métodos acima (literais), nunca de entrada externa. */
    private function listarVinculos(string $tabela, string $a, string $fk, string $fixo, int $fixoId, string $codigo): array
    {
        $decisao = self::autorizacaoDisponivel($this->pdo)
            ? 'cs.status, cs.origem, cs.decidido_em, u.nome AS decidido_por'
            : 'NULL AS status, NULL AS origem, NULL AS decidido_em, NULL AS decidido_por';
        $juncaoUsuario = self::autorizacaoDisponivel($this->pdo) ? 'LEFT JOIN usuarios u ON u.id = cs.decidido_por_usuario_id' : '';
        $oficial = "EXISTS (SELECT 1 FROM cargo_setores_metadados m WHERE m.{$fk} = {$a}.id AND m.{$fixo} = ?)";

        $stmt = $this->pdo->prepare(
            "SELECT {$a}.id, {$a}.nome, {$a}.slug, {$a}.ativo, {$codigo} AS codigo, cs.created_at, {$decisao},
                    (cs.{$fk} IS NOT NULL) AS no_cadastro,
                    {$oficial} AS no_metadados
             FROM {$tabela} {$a}
             LEFT JOIN cargo_setores cs ON cs.{$fk} = {$a}.id AND cs.{$fixo} = ?
             {$juncaoUsuario}
             WHERE cs.{$fk} IS NOT NULL OR {$oficial}
             ORDER BY {$a}.nome ASC, {$a}.id ASC"
        );
        $stmt->execute([$fixoId, $fixoId, $fixoId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Setores ativos (com a empresa, para distinguir nomes iguais) — opções de autorização no cadastro de um Cargo novo. */
    public function listarSetoresAtivos(): array
    {
        return $this->pdo->query(
            "SELECT s.id, s.nome, e.nome AS empresa_nome
             FROM setores s
             LEFT JOIN empresas e ON e.id = s.empresa_id
             WHERE s.ativo = 1
             ORDER BY s.nome ASC, s.id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listarSetoresDisponiveisParaCargo(int $cargoId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.id, s.nome, s.slug, s.ativo
             FROM setores s
             WHERE s.ativo = 1
               AND NOT EXISTS (
                    SELECT 1
                    FROM cargo_setores cs
                    WHERE cs.cargo_id = ? AND cs.setor_id = s.id
               )
             ORDER BY s.nome ASC"
        );
        $stmt->execute([$cargoId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listarCargosDisponiveisParaSetor(int $setorId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT c.id, c.nome, c.slug, c.ativo
             FROM cargos c
             WHERE c.ativo = 1
               AND NOT EXISTS (
                    SELECT 1
                    FROM cargo_setores cs
                    WHERE cs.setor_id = ? AND cs.cargo_id = c.id
               )
             ORDER BY c.nome ASC"
        );
        $stmt->execute([$setorId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

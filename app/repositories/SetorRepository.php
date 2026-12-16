<?php
class SetorRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::conn();
    }

    public function connection(): PDO
    {
        return $this->pdo;
    }

    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.id, s.nome, s.slug, s.ativo, s.created_at, s.empresa_id, e.nome AS empresa_nome, e.ativo AS empresa_ativa
             FROM setores s
             LEFT JOIN empresas e ON e.id = s.empresa_id
             WHERE s.id = ?
             LIMIT 1"
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public function create(SetorData $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO setores (nome, slug, ativo, empresa_id) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$data->nome, $data->slug, $data->ativo, $data->empresaId]);

        return (int)$this->pdo->lastInsertId();
    }

    public function update(int $id, SetorData $data): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE setores SET nome = ?, slug = ?, ativo = ?, empresa_id = ? WHERE id = ?'
        );

        return $stmt->execute([$data->nome, $data->slug, $data->ativo, $data->empresaId, $id]);
    }

    public function paginateAdmin(array $filters, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;

        [$whereSql, $params] = $this->buildFilterSql($filters);

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM setores s LEFT JOIN empresas e ON e.id = s.empresa_id' . $whereSql);
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();
        $pages = max(1, (int)ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
            $offset = ($page - 1) * $perPage;
        }

        // Cargos e Colaboradores vêm exclusivamente das fontes oficiais do METADADOS:
        //   - Cargos: mesma regra da Solicitação de Vaga (METADADOS + complementares aprovados; pendente/legado não conta);
        //   - colaboradores_metadados, casado por codigo_setor (código opaco, comparação exata),
        //     contando PESSOAS distintas com contrato ativo (nunca contratos, nunca
        //     colaboradores.setor_id). Setor sem codigo_setor oficial nunca casa com nada — não
        //     inventamos vínculo (NULL = NULL nunca é verdadeiro em SQL, mas o guard extra abaixo
        //     deixa a regra explícita em vez de depender só desse comportamento implícito).
        // COLLATE utf8mb4_general_ci dos dois lados: colaboradores_metadados usa a collation do
        // espelho (utf8mb4_0900_ai_ci/utf8mb4_uca1400_ai_ci em produção), setores usa
        // utf8mb4_general_ci — sem isso o JOIN falha com "Illegal mix of collations" no MariaDB.
        // Exclusão analítica GLOBAL: contrato excluído nunca conta como colaborador vinculado ao setor.
        // P0.3: colaborador vinculado = contrato com VIGÊNCIA cadastral hoje (não a flag `ativo`) e pessoa por CPF válido (pré-agregado por setor).
        [$contagemCm, $vigenteParams] = $this->sqlContagemPorSetor();
        $elegivel = (new CargoSetorMetadadosRepository($this->pdo))->sqlElegivel('c', 's.id');
        $pendentes = CargoSetorRepository::autorizacaoDisponivel($this->pdo)
            ? "(SELECT COUNT(*) FROM cargo_setores cp WHERE cp.setor_id = s.id AND cp.status = 'pendente')"
            : '0';
        $sql = "SELECT s.id, s.nome, s.slug, s.ativo, s.created_at, s.empresa_id,
                       e.nome AS empresa_nome,
                       e.ativo AS empresa_ativa,
                       (SELECT COUNT(*) FROM cargos c WHERE c.ativo = 1 AND {$elegivel}) AS cargos_vinculados,
                       COALESCE(cs.total, 0) AS colaboradores_vinculados,
                       COALESCE(cs.sem, 0) AS colaboradores_sem_identidade,
                       {$pendentes} AS vinculos_pendentes
                FROM setores s
                LEFT JOIN empresas e ON e.id = s.empresa_id
                LEFT JOIN ({$contagemCm}) cs
                  ON cs.codigo_setor = s.codigo_setor COLLATE utf8mb4_general_ci
                 AND s.codigo_setor IS NOT NULL AND s.codigo_setor <> ''
                {$whereSql}
                ORDER BY s.nome ASC
                LIMIT ? OFFSET ?";
        $stmt = $this->pdo->prepare($sql);
        $queryParams = [...$vigenteParams, ...$params];
        $queryParams[] = $perPage;
        $queryParams[] = $offset;
        $stmt->execute($queryParams);

        return [
            'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => $pages,
        ];
    }

    public function exportDataset(array $filters): array
    {
        [$whereSql, $params] = $this->buildFilterSql($filters);

        // Mesmas fontes de paginateAdmin() — ver comentário lá para a regra de Cargos, o uso de
        // colaboradores_metadados (nunca colaboradores) e o COLLATE explícito no JOIN por codigo_setor.
        // Exclusão analítica GLOBAL: contrato excluído nunca conta como colaborador vinculado ao setor.
        // P0.3: colaborador vinculado = contrato com VIGÊNCIA cadastral hoje (não a flag `ativo`) e pessoa por CPF válido (pré-agregado por setor).
        [$contagemCm, $vigenteParams] = $this->sqlContagemPorSetor();
        $elegivel = (new CargoSetorMetadadosRepository($this->pdo))->sqlElegivel('c', 's.id');
        $pendentes = CargoSetorRepository::autorizacaoDisponivel($this->pdo)
            ? "(SELECT COUNT(*) FROM cargo_setores cp WHERE cp.setor_id = s.id AND cp.status = 'pendente')"
            : '0';
        $sql = "SELECT s.id, s.nome, s.slug, s.ativo, s.created_at, s.empresa_id,
                       e.nome AS empresa_nome,
                       (SELECT COUNT(*) FROM cargos c WHERE c.ativo = 1 AND {$elegivel}) AS cargos_vinculados,
                       COALESCE(cs.total, 0) AS colaboradores_vinculados,
                       COALESCE(cs.sem, 0) AS colaboradores_sem_identidade
                FROM setores s
                LEFT JOIN empresas e ON e.id = s.empresa_id
                LEFT JOIN ({$contagemCm}) cs
                  ON cs.codigo_setor = s.codigo_setor COLLATE utf8mb4_general_ci
                 AND s.codigo_setor IS NOT NULL AND s.codigo_setor <> ''
                {$whereSql}
                ORDER BY s.nome ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([...$vigenteParams, ...$params]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countLegacyWithoutEmpresa(): int
    {
        if (!$this->columnExists('empresa_id')) {
            return 0;
        }

        $stmt = $this->pdo->query('SELECT COUNT(*) FROM setores WHERE empresa_id IS NULL');
        return (int)$stmt->fetchColumn();
    }

    public function listByEmpresa(int $empresaId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.id, s.nome, s.slug, s.ativo, s.created_at, s.empresa_id, e.nome AS empresa_nome
             FROM setores s
             INNER JOIN empresas e ON e.id = s.empresa_id
             WHERE s.empresa_id = ?
             ORDER BY s.nome ASC"
        );
        $stmt->execute([$empresaId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function reportSummary(array $filters): array
    {
        $rows = $this->exportDataset($filters);
        $semEmpresa = count(array_filter($rows, static fn(array $row): bool => empty($row['empresa_id'])));

        return [
            'total' => count($rows),
            'ativos' => count(array_filter($rows, static fn(array $row): bool => (int)($row['ativo'] ?? 0) === 1)),
            'inativos' => count(array_filter($rows, static fn(array $row): bool => (int)($row['ativo'] ?? 0) !== 1)),
            'sem_empresa' => $semEmpresa,
        ];
    }

    public function sanitizeLegacyWithoutEmpresa(int $empresaId): int
    {
        if (!$this->columnExists('empresa_id')) {
            return 0;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE setores SET empresa_id = ? WHERE empresa_id IS NULL'
        );
        $stmt->execute([$empresaId]);

        return $stmt->rowCount();
    }

    private function buildFilterSql(array $filters): array
    {
        $where = [];
        $params = [];

        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(s.nome LIKE ? OR s.slug LIKE ? OR e.nome LIKE ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $status = trim((string)($filters['status'] ?? ''));
        if ($status === 'active') {
            $where[] = 's.ativo = 1';
        } elseif ($status === 'inactive') {
            $where[] = 's.ativo = 0';
        }

        $empresaFilter = trim((string)($filters['empresa'] ?? ''));
        if ($empresaFilter === 'sem_empresa') {
            $where[] = 's.empresa_id IS NULL';
        } elseif ($empresaFilter !== '') {
            $where[] = 's.empresa_id = ?';
            $params[] = (int)$empresaFilter;
        }

        $whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';
        return [$whereSql, $params];
    }

    private function columnExists(string $column): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'setores'
               AND COLUMN_NAME = ?"
        );
        $stmt->execute([$column]);

        return (int)$stmt->fetchColumn() > 0;
    }
    /**
     * Contagem de colaboradores por `codigo_setor` (código opaco do METADADOS), pré-agregada: vigência cadastral de hoje, exclusão analítica
     * global e pessoa por CPF válido (PessoaIdentidadeService; sem CPF válido, estimativa). O LIMIT máximo materializa a subconsulta interna para
     * a expressão de CPF — a parte mais cara — ser calculada uma vez por contrato, e não a cada linha do JOIN. COLLATE explícito por causa das
     * collations distintas entre espelho e catálogo.
     *
     * @return array{0:string,1:array<int,mixed>} SQL da subconsulta (colunas codigo_setor, total, sem) e seus parâmetros.
     */
    private function sqlContagemPorSetor(): array
    {
        [$vigente, $params] = ColaboradorMetadadosElegibilidadeService::clausulaSqlVigente('cm', DateHelper::hojeOperacional());
        $sql = 'SELECT codigo_setor, COUNT(DISTINCT ' . PessoaIdentidadeService::sqlChaveContagemSobre('chave_pessoa', '') . ') AS total,
                       SUM(chave_pessoa IS NULL) AS sem
                FROM (
                    SELECT cm.id, cm.codigo_setor COLLATE utf8mb4_general_ci AS codigo_setor, cm.codigo_pessoa, cm.codigo_empresa,
                           ' . PessoaIdentidadeService::sqlChaveSegura('cm') . ' AS chave_pessoa
                    FROM colaboradores_metadados cm
                    WHERE ' . $vigente . ' AND ' . ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('cm.id') . '
                      AND cm.codigo_setor IS NOT NULL AND cm.codigo_setor <> \'\'
                    LIMIT 18446744073709551615
                ) base
                GROUP BY codigo_setor';
        return [$sql, $params];
    }
}

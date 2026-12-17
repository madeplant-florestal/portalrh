<?php

/**
 * Matriz Cargo x Setor usada pela Solicitação de Vaga — ÚNICO lugar da regra de elegibilidade (`sqlElegivel`). O Cargo ativo vale se:
 *   - o par está em `cargo_setores_metadados` (espelho do METADADOS, derivado do histórico de RHCONTRATOS, sem CRUD no Portal); ou
 *   - o par foi APROVADO pelo RH/Admin em `cargo_setores` (autorização complementar). Vale para Cargo oficial e para Cargo de cadastro
 *     local (sem `codigo_cargo`): o que libera é a autorização explícita do par, nunca o simples cadastro do Cargo.
 * Vínculo `pendente` (legado/planilha/rotina), `rejeitado` ou `revogado` não libera nada. As escritas desta classe continuam
 * restritas a `cargo_setores_metadados`.
 *
 * Mesma geração de CatalogoMetadadosRepository: construtor `?PDO`, 100% prepared statements.
 */
class CargoSetorMetadadosRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::conn();
    }

    /**
     * Condição SQL "o Cargo `$cargo` pode ser solicitado no Setor `$setor`" (sem o filtro de cargo ativo). Os dois argumentos são
     * identificadores SQL literais do código chamador (alias de `cargos` e `?` ou coluna) — nunca entrada externa. Com `?`, o número de
     * parâmetros é substr_count($sql, '?').
     */
    public function sqlElegivel(string $cargo, string $setor): string
    {
        $sql = "EXISTS (SELECT 1 FROM cargo_setores_metadados csm WHERE csm.cargo_id = {$cargo}.id AND csm.setor_id = {$setor})";
        if (CargoSetorRepository::autorizacaoDisponivel($this->pdo)) {
            $sql .= " OR EXISTS (SELECT 1 FROM cargo_setores cs WHERE cs.cargo_id = {$cargo}.id AND cs.setor_id = {$setor}
                                 AND cs.status = 'aprovado')";
        }
        return "({$sql})";
    }

    /**
     * Setores, dentre os informados, que NÃO têm matriz oficial do METADADOS — neles Admin/RH mantêm o fallback administrativo
     * (qualquer Cargo oficial), mesmo que já exista vínculo complementar aprovado.
     *
     * @param int[] $setorIds
     * @return int[]
     */
    public function setoresSemMatrizOficial(array $setorIds): array
    {
        $setorIds = array_values(array_unique(array_map('intval', $setorIds)));
        if ($setorIds === []) {
            return [];
        }
        $marcas = implode(',', array_fill(0, count($setorIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT m.setor_id FROM cargo_setores_metadados m INNER JOIN cargos c ON c.id = m.cargo_id AND c.ativo = 1
             WHERE m.setor_id IN ({$marcas})"
        );
        $stmt->execute($setorIds);

        return array_values(array_diff($setorIds, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }

    /**
     * Cargos ativos elegíveis para um Setor. Lista vazia = nenhum Cargo liberado para o Setor (a UI/backend devem tratar isso como
     * bloqueio, nunca como "mostrar todos os Cargos").
     *
     * @return array<int, array{id:int, nome:string, salario_min:float, salario_max:float, requires_machine_description:bool}>
     */
    public function cargosPorSetor(int $setorId): array
    {
        $elegivel = $this->sqlElegivel('c', '?');
        $stmt = $this->pdo->prepare(
            "SELECT c.id, c.nome, c.descricao_oficial,
                    COALESCE(fs.salario_min, 0) AS salario_min,
                    COALESCE(fs.salario_max, 0) AS salario_max
             FROM cargos c
             LEFT JOIN cargo_faixas_salariais fs ON fs.cargo_id = c.id AND fs.ativo = 1
             WHERE c.ativo = 1 AND EXISTS (SELECT 1 FROM setores s WHERE s.id = ? AND s.ativo = 1) AND {$elegivel}
             ORDER BY COALESCE(NULLIF(c.descricao_oficial, ''), c.nome) ASC"
        );
        $stmt->execute(array_fill(0, 1 + substr_count($elegivel, '?'), $setorId));

        return array_map(static function (array $row): array {
            $rotulo = trim((string)($row['descricao_oficial'] ?? '')) !== ''
                ? (string)$row['descricao_oficial']
                : (string)$row['nome'];
            return [
                'id' => (int)$row['id'],
                'nome' => $rotulo,
                'salario_min' => (float)$row['salario_min'],
                'salario_max' => (float)$row['salario_max'],
                'requires_machine_description' => SolicitacaoVaga::cargoRequiresMachine($rotulo),
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Mapa `setor_id => cargos` (mesmo formato de cargosPorSetor) para vários Setores de uma vez —
     * usado para montar o contexto do solicitante (um por Setor de atuação dele).
     *
     * @param int[] $setorIds
     * @return array<int, array<int, array{id:int, nome:string, salario_min:float, salario_max:float, requires_machine_description:bool}>>
     */
    public function cargosPorSetores(array $setorIds): array
    {
        $mapa = [];
        foreach (array_unique(array_map('intval', $setorIds)) as $setorId) {
            $mapa[$setorId] = $this->cargosPorSetor($setorId);
        }
        return $mapa;
    }

    /**
     * Cargos LOCAIS (ativos, sem `codigo_cargo`) liberados por setor ATIVO, em UMA consulta (sem N+1) e pela mesma regra de
     * sqlElegivel(). Alimenta o cadastro direto de vagas; sem a estrutura de autorização da migration de 14/12 devolve vazio.
     *
     * @return array<int, array<int, array{id:int, nome:string}>> setor_id => cargos
     */
    public function cargosLocaisAutorizadosPorSetor(): array
    {
        if (!CargoSetorRepository::autorizacaoDisponivel($this->pdo)) {
            return [];
        }
        $elegivel = $this->sqlElegivel('c', 's.id');
        $stmt = $this->pdo->query(
            "SELECT s.id AS setor_id, c.id, COALESCE(NULLIF(c.descricao_oficial, ''), c.nome) AS rotulo
             FROM setores s
             JOIN cargos c ON c.ativo = 1 AND (c.codigo_cargo IS NULL OR c.codigo_cargo = '')
             WHERE s.ativo = 1 AND {$elegivel}
             ORDER BY rotulo ASC, c.id ASC"
        );
        $mapa = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $mapa[(int)$row['setor_id']][] = ['id' => (int)$row['id'], 'nome' => (string)$row['rotulo']];
        }
        return $mapa;
    }

    /** O Cargo LOCAL `$cargoId` está liberado para o Setor ativo `$setorId` agora? (revalidação do servidor na gravação) */
    public function cargoLocalAutorizado(int $cargoId, int $setorId): bool
    {
        if (!CargoSetorRepository::autorizacaoDisponivel($this->pdo)) {
            return false;
        }
        $elegivel = $this->sqlElegivel('c', '?');
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM cargos c
             WHERE c.id = ? AND c.ativo = 1 AND (c.codigo_cargo IS NULL OR c.codigo_cargo = '')
               AND EXISTS (SELECT 1 FROM setores s WHERE s.id = ? AND s.ativo = 1) AND {$elegivel} LIMIT 1"
        );
        $stmt->execute(array_merge([$cargoId, $setorId], array_fill(0, substr_count($elegivel, '?'), $setorId)));
        return (bool)$stmt->fetchColumn();
    }
    /**
     * O vínculo complementar do par foi revogado/rejeitado (e o par não está na matriz oficial)? Serve só para escolher a mensagem de
     * recusa ("este cargo não está mais disponível") — nunca libera nada.
     */
    public function vinculoComplementarRecusado(int $cargoId, int $setorId): bool
    {
        if (!CargoSetorRepository::autorizacaoDisponivel($this->pdo) || $this->existeVinculo($cargoId, $setorId)) {
            return false;
        }
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM cargo_setores WHERE cargo_id = ? AND setor_id = ? AND status IN ('revogado', 'rejeitado') LIMIT 1"
        );
        $stmt->execute([$cargoId, $setorId]);
        return (bool)$stmt->fetchColumn();
    }

    /** O par (Cargo, Setor) já está no espelho do METADADOS? Usado pela materialização — não considera o cadastro manual. */
    public function existeVinculo(int $cargoId, int $setorId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM cargo_setores_metadados WHERE cargo_id = ? AND setor_id = ? LIMIT 1'
        );
        $stmt->execute([$cargoId, $setorId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Materializa pares Cargo x Setor (por CÓDIGO oficial, extraídos do RHCONTRATOS FORA desta
     * classe — nunca acessa SQL Server aqui) na matriz oficial `cargo_setores_metadados`.
     * Correção 2026-10 (caso recorrente: MANUTENÇÃO/código 12, RHQUADROLOTCARGO não é fonte
     * utilizável na Madeplant) — generaliza para script re-executável a mesma lógica da carga
     * inicial de 2026-09-14 (ver database/migrations/2026-09-14-cargo-setores-metadados-seed.sql).
     *
     * `INSERT IGNORE` sobre a PK composta: idempotente, nunca duplica, NUNCA apaga uma relação já
     * existente (de qualquer origem). Só grava quando AMBOS os códigos já existem no catálogo
     * local ativo (`cargos.codigo_cargo`, `setores.codigo_setor`) — nunca cria Cargo/Setor por
     * nome, nunca aceita código desconhecido.
     *
     * @param array<int, array{codigo_cargo:string, codigo_setor:string}> $pares
     * @return array{inseridos:int, ja_existentes:int, sem_correspondencia_local:int}
     */
    public function materializarPorCodigos(array $pares, string $origemMetadados): array
    {
        $inseridos = 0;
        $jaExistentes = 0;
        $semCorrespondencia = 0;

        $buscarCargo = $this->pdo->prepare('SELECT id FROM cargos WHERE codigo_cargo = ? AND ativo = 1 LIMIT 1');
        $buscarSetor = $this->pdo->prepare('SELECT id FROM setores WHERE codigo_setor = ? AND ativo = 1 LIMIT 1');
        $upsert = $this->pdo->prepare(
            'INSERT IGNORE INTO cargo_setores_metadados (cargo_id, setor_id, origem_metadados, sincronizado_em) VALUES (?, ?, ?, NOW())'
        );

        $vistos = [];
        foreach ($pares as $par) {
            $codigoCargo = trim((string)($par['codigo_cargo'] ?? ''));
            $codigoSetor = trim((string)($par['codigo_setor'] ?? ''));
            if ($codigoCargo === '' || $codigoSetor === '') {
                continue;
            }
            $chave = $codigoCargo . '|' . $codigoSetor;
            if (isset($vistos[$chave])) {
                continue; // dedup dentro do próprio lote — nunca conta/insere o mesmo par 2x
            }
            $vistos[$chave] = true;

            $buscarCargo->execute([$codigoCargo]);
            $cargoId = $buscarCargo->fetchColumn();
            $buscarSetor->execute([$codigoSetor]);
            $setorId = $buscarSetor->fetchColumn();
            if ($cargoId === false || $setorId === false) {
                $semCorrespondencia++;
                continue;
            }

            if ($this->existeVinculo((int)$cargoId, (int)$setorId)) {
                $jaExistentes++;
                continue;
            }

            $upsert->execute([(int)$cargoId, (int)$setorId, $origemMetadados]);
            $inseridos++;
        }

        return ['inseridos' => $inseridos, 'ja_existentes' => $jaExistentes, 'sem_correspondencia_local' => $semCorrespondencia];
    }
}

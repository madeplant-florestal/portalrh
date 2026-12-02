<?php

/**
 * Acesso a dados do People Analytics (Tela Inicial/Dashboard principal) — mesma disciplina de
 * `RhIndicadoresRepository`: lê exclusivamente `colaboradores_metadados` (espelho oficial do
 * METADADOS) para dados organizacionais/cadastrais oficiais, nunca `colaboradores` (tabela hub
 * legada) como fonte de indicadores oficiais. `colaboradores`/`solicitacoes_vaga`/
 * `pesquisas_integracao` só são usadas para os indicadores que pertencem de fato ao Portal
 * (Integração, Avaliação de Experiência, NPS de Integração) — nunca para dados cadastrais.
 *
 * Nunca seleciona CPF, nome, data de nascimento isolada sem uso, ou salário fora do necessário
 * para os indicadores — mesma disciplina de privacidade de `RhIndicadoresRepository`.
 *
 * Nunca escreve no SQL Server do METADADOS — só o espelho MySQL local, já sincronizado.
 */
class PeopleAnalyticsRepository
{
    private ?PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo;
    }

    private function connection(): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = Database::conn();
        }
        return $this->pdo;
    }

    /**
     * Todos os contratos do espelho que atendem aos filtros de Empresa/Setor — sem filtro de
     * data (os cálculos de headcount histórico/turnover precisam do histórico completo de cada
     * contrato, não só do período exibido). Uma única consulta alimenta Headcount, Admissões,
     * Desligamentos, Turnover Geral, Turnover por Faixa Etária e os agrupamentos por Empresa
     * (Headcount/Turnover/Desligamentos por Empresa) — evita N+1.
     *
     * `codigo_empresa`/`empresa` (texto) reaproveitam exatamente a mesma fonte já usada em
     * opcoesFiltro() — nunca a tabela local `empresas` do Recrutamento (catálogo de outra
     * dimensão/geração, id-based, incompleto em relação ao universo do METADADOS).
     *
     * `identificador` (chave técnica `codigo_empresa-codigo_unidade-numero_contrato`, nunca PII):
     * usado só para aplicar os conjuntos de exclusão de MetadadosMovimentacaoService::
     * classificarMovimentacoes() (transferência interempresa) — nunca para exibição direta.
     *
     * @param array $filtros Chaves aceitas: codigo_empresa, codigo_setor, sexo ('M'|'F'|
     *              'nao_informado', Etapa 2). Ausente/vazio = sem filtro.
     * @return array Cada item: identificador, codigo_pessoa, admissao, demissao,
     *               motivo_rescisao_codigo, motivo_rescisao_descricao, nascimento, sexo,
     *               codigo_setor, ativo, codigo_empresa, empresa, ausente_na_origem. `sexo`
     *               (RHPESSOAS.SEXO): dimensão demográfica agregável, trazida para o diagnóstico
     *               "Transferências + Turnover por Sexo/Gênero" — nunca renomeada para `genero`
     *               nesta camada. `ausente_na_origem` (ver migration 2026-09-24-colaboradores-
     *               metadados-reconciliacao-ausencia.sql): só serve para excluir da população
     *               VIGENTE agora (card Headcount Atual/Headcount por Empresa) — nunca aplicado a
     *               Turnover, Admissões ou Desligamentos, que continuam olhando o histórico
     *               completo (exceto os pares classificados como transferência interempresa, ver
     *               buscarContratosParaMovimentacao()). NUNCA seleciona cpf/nome — mesma
     *               disciplina de privacidade documentada na classe.
     */
    public function buscarContratos(array $filtros = []): array
    {
        $where = [];
        $params = [];

        if (!empty($filtros['codigo_empresa'])) {
            $where[] = 'codigo_empresa = ?';
            $params[] = $filtros['codigo_empresa'];
        }
        // Sentinela ColaboradorMetadadosConsultaRepository::SETOR_NAO_INFORMADO ("Setor não
        // informado" selecionável no filtro superior, §17 da correção de 2026-09): traduzido
        // aqui para a condição real, nunca comparado como se fosse um código de setor de verdade.
        if (($filtros['codigo_setor'] ?? '') === ColaboradorMetadadosConsultaRepository::SETOR_NAO_INFORMADO) {
            $where[] = "(codigo_setor IS NULL OR codigo_setor = '')";
        } elseif (!empty($filtros['codigo_setor'])) {
            $where[] = 'codigo_setor = ?';
            $params[] = $filtros['codigo_setor'];
        }

        // Sexo (Etapa 2 — interatividade, correção de 2026-09): 'M'/'F' comparam direto contra
        // RHPESSOAS.SEXO já sincronizado; 'nao_informado' cobre NULL/vazio — nunca um texto livre
        // buscado no banco (mapeamento seguro, feito só pelo chamador).
        $sexo = (string)($filtros['sexo'] ?? '');
        if ($sexo === 'M' || $sexo === 'F') {
            $where[] = 'sexo = ?';
            $params[] = $sexo;
        } elseif ($sexo === 'nao_informado') {
            $where[] = "(sexo IS NULL OR TRIM(sexo) = '')";
        }

        // Exclusão analítica (2026-10) — incondicional: um contrato marcado em
        // colaboradores_metadados_exclusoes_analiticas nunca entra no Headcount, Admissões,
        // Desligamentos nem Turnover alimentados por esta consulta.
        $where[] = ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('id');

        // `unidade`/`cargo`/`centro_custo` (consolidação Indicadores de RH → People Analytics, 2026-12): dimensões
        // organizacionais agregáveis (as mesmas colunas já lidas por RhIndicadoresRepository) para o quadro por dimensão
        // da aba Turnover — nunca identificam o indivíduo isoladamente.
        $sql = 'SELECT identificador, codigo_pessoa, admissao, demissao, motivo_rescisao_codigo,
                       motivo_rescisao_descricao, nascimento, sexo, codigo_setor, ativo,
                       codigo_empresa, empresa, codigo_unidade, unidade, cargo, centro_custo, ausente_na_origem
                FROM colaboradores_metadados';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $stmt = $this->connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Fonte MÍNIMA e GLOBAL (nunca filtrada por Empresa/Setor — precisa enxergar as duas pontas
     * de uma transferência interempresa, que por definição estão em empresas diferentes) para
     * MetadadosMovimentacaoService::classificarMovimentacoes(). Único ponto do módulo People
     * Analytics que seleciona `cpf` — exceção deliberada e explicitamente autorizada (correção de
     * 2026-09, transferências interempresa) à disciplina de privacidade de buscarContratos(): o
     * CPF nunca sai desta função/do Service que a consome — serve só para parear a MESMA pessoa
     * entre dois contratos, nunca é devolvido em `$painel` nem chega a nenhuma view.
     *
     * `data_ultima_transferencia` (RHCONTRATOS.DATAULTTRANSFERENCIA sincronizado, 2026-09):
     * fonte oficial da data efetiva de transferência, usada por
     * classificarTransferenciaContinua() para derivar a vigência analítica — nunca para alterar
     * admissao/demissao.
     *
     * @return array Cada item: identificador, cpf, codigo_empresa, admissao, demissao,
     *               ausente_na_origem, data_ultima_transferencia.
     */
    public function buscarContratosParaMovimentacao(): array
    {
        $sql = 'SELECT identificador, cpf, codigo_empresa, admissao, demissao, ausente_na_origem,
                       data_ultima_transferencia
                FROM colaboradores_metadados
                WHERE ' . ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('id');
        return $this->connection()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Opções de filtro — Empresa por `codigo_empresa` (agrupada pelo código, nome mais recente
     * associado); Setor por `codigo_setor`, resolvido pelo catálogo local oficial `setores`
     * (COLLATE explícito: colaboradores_metadados usa a collation do espelho, setores usa
     * utf8mb4_general_ci — sem isso o JOIN falha com "Illegal mix of collations" no MariaDB de
     * produção, mesmo ajuste já aplicado na correção dos contadores de Empresas/Setores).
     */
    public function opcoesFiltro(): array
    {
        $pdo = $this->connection();
        // Exclusão analítica GLOBAL: opções de filtro nunca nascem de um contrato excluído.
        $excluidosSemAlias = ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('id');
        $excluidosCm = ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('cm.id');

        $empresas = $pdo->query(
            'SELECT codigo_empresa, MAX(empresa) AS empresa
             FROM colaboradores_metadados
             WHERE codigo_empresa IS NOT NULL AND codigo_empresa <> \'\' AND ' . $excluidosSemAlias . '
             GROUP BY codigo_empresa
             ORDER BY empresa'
        )->fetchAll(PDO::FETCH_ASSOC);

        $setores = $pdo->query(
            "SELECT cm.codigo_setor, COALESCE(s.descricao_oficial, s.nome, MAX(cm.setor)) AS nome
             FROM colaboradores_metadados cm
             LEFT JOIN setores s
               ON s.codigo_setor COLLATE utf8mb4_general_ci = cm.codigo_setor COLLATE utf8mb4_general_ci
             WHERE cm.codigo_setor IS NOT NULL AND cm.codigo_setor <> '' AND {$excluidosCm}
             GROUP BY cm.codigo_setor, s.descricao_oficial, s.nome
             ORDER BY nome"
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'empresas' => $empresas,
            'setores' => $setores,
        ];
    }

    /**
     * Contratos ATIVOS por Setor, resolvido pelo catálogo oficial local — unidade oficial é o
     * CONTRATO (mesma convenção de Headcount/Admissões/Desligamentos desta tela), nunca pessoa
     * distinta. Quem não tem `codigo_setor` no espelho entra em "Setor não informado" — nunca
     * redistribuído, nunca inferido por cargo/centro de custo/cadastro legado.
     *
     * Sem parâmetro de data (é sempre "agora") — por isso exclui `ausente_na_origem = 1`
     * incondicionalmente, ao contrário dos cálculos de headcount/turnover por período em
     * buscarContratos(), que preservam o histórico completo.
     */
    public function distribuicaoAtivosPorSetor(array $filtros = []): array
    {
        [$vigenteSql, $vigenteParams] = ColaboradorMetadadosElegibilidadeService::clausulaSqlVigente('cm', DateHelper::hojeOperacional());
        $where = [$vigenteSql, ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('cm.id')];
        $params = $vigenteParams;
        if (!empty($filtros['codigo_empresa'])) {
            $where[] = 'cm.codigo_empresa = ?';
            $params[] = $filtros['codigo_empresa'];
        }

        $sql = "SELECT cm.codigo_setor, COALESCE(s.descricao_oficial, s.nome) AS nome_oficial,
                       COUNT(*) AS contratos
                FROM colaboradores_metadados cm
                LEFT JOIN setores s
                  ON s.codigo_setor COLLATE utf8mb4_general_ci = cm.codigo_setor COLLATE utf8mb4_general_ci
                WHERE " . implode(' AND ', $where) . "
                GROUP BY cm.codigo_setor, s.descricao_oficial, s.nome
                ORDER BY contratos DESC";
        $stmt = $this->connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Notas de NPS da Pesquisa de Integração, só de respostas efetivamente concluídas dentro do
     * período (por `respondida_em`) — nunca de `pesquisas_experiencia` (processo seletivo).
     *
     * @return int[] Lista de notas 0-10.
     */
    public function buscarNotasNpsIntegracao(DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        $stmt = $this->connection()->prepare(
            'SELECT p.nota_nps FROM pesquisas_integracao p
             LEFT JOIN colaboradores col ON col.id = p.colaborador_id
             WHERE p.respondida_em IS NOT NULL
               AND p.respondida_em >= ? AND p.respondida_em <= ?
               AND ' . ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusaoPorMetadadosId('COALESCE(p.metadados_id, col.metadados_id)')
        );
        $stmt->execute([$inicio->format('Y-m-d 00:00:00'), $fim->format('Y-m-d 23:59:59')]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

}

<?php

/**
 * Acesso a dados da camada analítica de RH — lê exclusivamente `colaboradores_metadados`
 * (espelho oficial do METADADOS, ver docs/claude/roadmap-tecnico.md), nunca `colaboradores`
 * (tabela hub legada do Portal, usada só para cadastro/fluxos internos — Fase 4 não a usa como
 * fonte de indicadores oficiais, ver docs/claude/indicadores-rh.md §"Fonte de dados").
 *
 * Nunca acessa o SQL Server do METADADOS — só o espelho MySQL local, já sincronizado.
 *
 * Nunca seleciona CPF, nome, data de nascimento ou salário: a camada analítica trabalha
 * exclusivamente com dimensões organizacionais e datas de vínculo, nunca com dados pessoais ou
 * remuneração individual (ver docs/claude/indicadores-rh.md §"Privacidade"). `sexo` é uma exceção
 * deliberada a essa lista: é uma dimensão demográfica agregável (como cargo/setor), não um dado
 * que identifica o indivíduo isoladamente — trazida para permitir Turnover/distribuição por sexo
 * (diagnóstico "Transferências + Turnover por Sexo/Gênero"), nunca renomeada para `genero` aqui.
 */
class RhIndicadoresRepository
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
     * Todos os contratos do espelho que atendem aos filtros de dimensão — sem filtro de data: o
     * cálculo de headcount histórico/turnover/tempo de permanência precisa do histórico completo
     * de cada contrato (admissão/demissão), não só do período exibido na tela.
     *
     * @param array $filtros Chaves aceitas: codigo_empresa, codigo_unidade, cargo, setor,
     *                       centro_custo. Ausente/vazio = sem filtro naquela dimensão.
     * @return array Cada item: id, codigo_empresa, empresa, codigo_unidade, unidade, cargo,
     *               setor, centro_custo, admissao, demissao, motivo_rescisao_descricao, ativo,
     *               sexo, ausente_na_origem. `ausente_na_origem` (ver migration 2026-09-24-
     *               colaboradores-metadados-reconciliacao-ausencia.sql): sinaliza que a chave
     *               sumiu de um sync completo mais recente — usado só para excluir o registro da
     *               população VIGENTE agora (headcount atual/distribuições atuais em
     *               RhIndicadoresService::montarPainelComContratos()), nunca para filtrar
     *               cálculos históricos por data passada (admissões/desligamentos/turnover por
     *               período continuam usando o histórico completo, sem este filtro).
     */
    public function buscarContratos(array $filtros = []): array
    {
        $where = [];
        $params = [];

        $mapaFiltros = [
            'codigo_empresa' => 'codigo_empresa',
            'codigo_unidade' => 'codigo_unidade',
            'cargo' => 'cargo',
            'setor' => 'setor',
            'centro_custo' => 'centro_custo',
        ];
        foreach ($mapaFiltros as $chave => $coluna) {
            if (!empty($filtros[$chave])) {
                $where[] = "{$coluna} = ?";
                $params[] = $filtros[$chave];
            }
        }

        // Exclusão analítica (2026-10) — incondicional: ver ColaboradorMetadadosElegibilidadeService.
        $where[] = ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('id');

        // `identificador` (chave técnica empresa-unidade-contrato, nunca PII): necessário para aplicar a população
        // consolidada das transferências contínuas (MetadadosMovimentacaoService) ao headcount histórico do acumulado.
        $sql = 'SELECT id, identificador, codigo_empresa, empresa, codigo_unidade, unidade, cargo, setor,
                       centro_custo, admissao, demissao, motivo_rescisao_descricao, ativo, sexo,
                       ausente_na_origem
                FROM colaboradores_metadados';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $stmt = $this->connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Fonte GLOBAL (nunca filtrada) para MetadadosMovimentacaoService::classificarMovimentacoes() — as duas pontas de uma
     * transferência interempresa estão em empresas diferentes. Reaproveita a MESMA consulta do People Analytics (sem
     * duplicar SQL): é a única exceção que seleciona CPF, usado só para parear a mesma pessoa entre dois contratos e que
     * nunca sai do Service nem chega a uma view.
     */
    public function buscarContratosParaMovimentacao(): array
    {
        return (new PeopleAnalyticsRepository($this->connection()))->buscarContratosParaMovimentacao();
    }

    /**
     * Valores distintos disponíveis para os filtros do dashboard. Empresa/unidade são agrupadas
     * pelo código (chave estável) e exibem o nome mais recente associado a esse código — o mesmo
     * codigo_empresa já apareceu associado a mais de um nome de empresa ao longo do histórico
     * (ex.: razão social alterada), então agrupar pelo nome duplicaria a mesma empresa na lista.
     */
    public function opcoesFiltro(): array
    {
        $pdo = $this->connection();
        // Exclusão analítica GLOBAL: opções de filtro nunca nascem de um contrato excluído.
        $excluidos = ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('id');

        $empresas = $pdo->query(
            'SELECT codigo_empresa, MAX(empresa) AS empresa
             FROM colaboradores_metadados
             WHERE ' . $excluidos . '
             GROUP BY codigo_empresa
             ORDER BY empresa'
        )->fetchAll(PDO::FETCH_ASSOC);

        $unidades = $pdo->query(
            'SELECT codigo_unidade, MAX(unidade) AS unidade
             FROM colaboradores_metadados
             WHERE ' . $excluidos . '
             GROUP BY codigo_unidade
             ORDER BY unidade'
        )->fetchAll(PDO::FETCH_ASSOC);

        $cargos = $pdo->query(
            'SELECT DISTINCT cargo FROM colaboradores_metadados
             WHERE cargo IS NOT NULL AND cargo <> \'\' AND ' . $excluidos . ' ORDER BY cargo'
        )->fetchAll(PDO::FETCH_COLUMN);

        $setores = $pdo->query(
            'SELECT DISTINCT setor FROM colaboradores_metadados
             WHERE setor IS NOT NULL AND setor <> \'\' AND ' . $excluidos . ' ORDER BY setor'
        )->fetchAll(PDO::FETCH_COLUMN);

        $centrosCusto = $pdo->query(
            'SELECT DISTINCT centro_custo FROM colaboradores_metadados
             WHERE centro_custo IS NOT NULL AND centro_custo <> \'\' AND ' . $excluidos . ' ORDER BY centro_custo'
        )->fetchAll(PDO::FETCH_COLUMN);

        return [
            'empresas' => $empresas,
            'unidades' => $unidades,
            'cargos' => $cargos,
            'setores' => $setores,
            'centrosCusto' => $centrosCusto,
        ];
    }

    /** Menor admissão e maior admissão/demissão registradas — usado para limitar seletores de período. */
    public function periodoDisponivel(): array
    {
        $pdo = $this->connection();
        $row = $pdo->query(
            'SELECT MIN(admissao) AS primeira_admissao,
                    MAX(admissao) AS ultima_admissao,
                    MAX(demissao) AS ultima_demissao
             FROM colaboradores_metadados
             WHERE ' . ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('id')
        )->fetch(PDO::FETCH_ASSOC);
        return $row ?: ['primeira_admissao' => null, 'ultima_admissao' => null, 'ultima_demissao' => null];
    }
}

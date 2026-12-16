<?php

/**
 * Consulta de LEITURA da tela administrativa de Colaboradores (/admin/colaboradores).
 *
 * Fonte única: o espelho oficial `colaboradores_metadados` (sincronizado do METADADOS —
 * ver docs/claude/roadmap-tecnico.md). Cada linha representa um CONTRATO, nunca uma pessoa:
 * uma readmissão aparece em múltiplas linhas com `numero_contrato` diferente.
 *
 * A tabela hub legada `colaboradores` entra APENAS via LEFT JOIN por `metadados_id`, para
 * expor o `local_id` das ações que ainda dependem de `colaboradores.id` (edição de dados de
 * RH, acesso/liderança, avaliações). O JOIN nunca altera a cardinalidade: `colaboradores`
 * tem UNIQUE em `metadados_id` (migration 2026-08-28-colaboradores-metadados-id.sql), então
 * cada contrato oficial casa com 0 ou 1 registro local.
 *
 * Mesma geração de `RhIndicadoresRepository`: construtor `?PDO`, 100% prepared statements,
 * sem dependência do SQL Server (lê só o espelho MySQL já sincronizado). Não escreve nada e
 * nunca registra CPF/dados pessoais em log.
 */
class ColaboradorMetadadosConsultaRepository
{
    private const ALLOWED_PER_PAGE = [20, 50, 100];

    /** Filtro de Situação contratual: valor do formulário → situação derivada (ContratoSituacaoService). */
    public const SITUACOES_FILTRO = [
        'ativos' => ContratoSituacaoService::ATIVO,
        'desligados' => ContratoSituacaoService::DESLIGADO,
        'transferidos' => ContratoSituacaoService::TRANSFERIDO,
        'admissao_futura' => ContratoSituacaoService::ADMISSAO_FUTURA,
        'ausentes_sem_correspondencia' => ContratoSituacaoService::AUSENTE_NA_ORIGEM,
        'inconclusivos' => ContratoSituacaoService::INCONCLUSIVO,
    ];

    /** Sentinela do filtro `codigo_setor` para "Setor não informado" — ver montarFiltros(). */
    public const SETOR_NAO_INFORMADO = '__sem_setor__';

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
     * Coluna `situacao_contratual` (CASE) para o SELECT de uma listagem: a MESMA expressão do filtro e do resumo, calculada no banco
     * (sem classificar linha a linha em PHP e sem depender do sucessor estar na mesma página).
     *
     * @return array{0:string,1:array} [expressão com alias `situacao_contratual`, parâmetros]
     */
    private function colunaSituacao(string $alias): array
    {
        [$expr, $params] = ContratoSituacaoService::expressaoSqlSituacao($alias, DateHelper::hojeOperacional());
        return [$expr . ' AS situacao_contratual', $params];
    }

    public function summary(?array $codigosSetorPermitidos = null, ?DateTimeImmutable $referencia = null): array
    {
        $dataRef = $referencia ?? DateHelper::hojeOperacional();
        [$situacaoSql, $situacaoParams] = ContratoSituacaoService::expressaoSqlSituacao('', $dataRef);
        $where = [ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('id')];
        $params = [];
        $this->aplicarEscopoSetor($where, $params, $codigosSetorPermitidos);

        // O LIMIT máximo da subconsulta interna impede o otimizador de fundi-la (merge): sem ele a expressão de CPF — a parte mais cara — é reavaliada
        // a cada agregado do SELECT externo (~5x por linha); materializada, é calculada uma vez por contrato.
        // Mesma classificação da listagem e dos filtros (expressão CASE única). `ativos` = vigência contratual (um contrato
        // `ausente_na_origem = 1` nunca conta, mesmo com `ativo = 1` preservado no espelho); cada contrato cai em UMA situação.
        // Pessoas distintas: CPF normalizado e válido (PessoaIdentidadeService) — `codigo_pessoa` é do contexto da empresa e não serve
        // no consolidado. Contrato sem CPF válido nunca é fundido: vai em `contratos_sem_cpf_valido` e torna a contagem não exata.
        $sql = 'SELECT
                    COUNT(*) AS contratos,
                    SUM(situacao = \'' . ContratoSituacaoService::ATIVO . '\') AS ativos,
                    SUM(situacao = \'' . ContratoSituacaoService::DESLIGADO . '\') AS desligados,
                    SUM(situacao = \'' . ContratoSituacaoService::TRANSFERIDO . '\') AS transferidos,
                    SUM(situacao = \'' . ContratoSituacaoService::ADMISSAO_FUTURA . '\') AS admissoes_futuras,
                    SUM(situacao = \'' . ContratoSituacaoService::AUSENTE_NA_ORIGEM . '\') AS ausentes_sem_correspondencia,
                    SUM(situacao = \'' . ContratoSituacaoService::INCONCLUSIVO . '\') AS inconclusivos,
                    COUNT(DISTINCT codigo_empresa) AS empresas,
                    COUNT(DISTINCT COALESCE(NULLIF(codigo_cargo, \'\'), cargo)) AS cargos_distintos,
                    COUNT(DISTINCT chave_pessoa) AS pessoas_distintas,
                    SUM(chave_pessoa IS NULL) AS contratos_sem_cpf_valido,
                    SUM(chave_pessoa IS NULL AND situacao = \'' . ContratoSituacaoService::ATIVO . '\') AS ativos_sem_cpf_valido,
                    COUNT(DISTINCT chave_contagem) AS pessoas_estimadas
                FROM (
                    SELECT situacao, chave_pessoa, ' . PessoaIdentidadeService::sqlChaveContagemSobre('chave_pessoa', '') . ' AS chave_contagem,
                           codigo_empresa, codigo_cargo, cargo
                    FROM (
                        SELECT id, ' . $situacaoSql . ' AS situacao, ' . PessoaIdentidadeService::sqlChaveSegura('') . ' AS chave_pessoa,
                               codigo_pessoa, codigo_empresa, codigo_cargo, cargo
                        FROM colaboradores_metadados
                        WHERE ' . implode(' AND ', $where) . '
                        LIMIT 18446744073709551615
                    ) interna
                ) base';
        $stmt = $this->connection()->prepare($sql);
        $stmt->execute(array_merge($situacaoParams, $params));
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $semCpf = (int)($row['contratos_sem_cpf_valido'] ?? 0);
        return [
            'contratos' => (int)($row['contratos'] ?? 0),
            'ativos' => (int)($row['ativos'] ?? 0),
            'desligados' => (int)($row['desligados'] ?? 0),
            'transferidos' => (int)($row['transferidos'] ?? 0),
            'admissoes_futuras' => (int)($row['admissoes_futuras'] ?? 0),
            'ausentes_sem_correspondencia' => (int)($row['ausentes_sem_correspondencia'] ?? 0),
            'inconclusivos' => (int)($row['inconclusivos'] ?? 0),
            'empresas' => (int)($row['empresas'] ?? 0),
            'cargos_distintos' => (int)($row['cargos_distintos'] ?? 0),
            'pessoas_distintas' => (int)($row['pessoas_distintas'] ?? 0),
            'contratos_sem_cpf_valido' => $semCpf,
            'ativos_sem_cpf_valido' => (int)($row['ativos_sem_cpf_valido'] ?? 0),
            // Estimativa (CPF válido; sem ele, empresa+código da pessoa; sem ele, 1 por contrato) — só difere de `pessoas_distintas` quando há contratos sem CPF válido.
            'pessoas_estimadas' => (int)($row['pessoas_estimadas'] ?? 0),
            'pessoas_exato' => $semCpf === 0,
        ];
    }

    /**
     * Página da listagem oficial. Uma linha do resultado = um contrato de `colaboradores_metadados`.
     *
     * @param array $filtros Chaves: q (texto livre) e os filtros de LISTA empresa (codigo_empresa), setor (texto), cargo (texto),
     *                       situacao ('ativos'|'desligados'), sexo ('M'|'F'|'nao_informado'), situacao_metadados ('sincronizado'|'ausente'),
     *                       além de codigo_setor (inclui SETOR_NAO_INFORMADO). Cada filtro de lista aceita escalar (links antigos) ou array:
     *                       OR dentro do campo, AND entre campos; ausente/vazio = sem restrição (distinto de selecionar "nao_informado").
     * @param ?array $codigosSetorPermitidos Escopo por setor para atores sem acesso global (Gestor —
     *                       correção de 2026-11, mesmo padrão de AvaliacaoExperienciaService).
     *                       `null` = sem restrição (admin/RH). Array = só esses `codigo_setor`,
     *                       incondicional, nunca sobrescrito pelos filtros da própria tela. `[]` =
     *                       nenhum resultado (usuário sem Setor Gerenciado nunca vê "tudo").
     *                       Quando restrito, `salario_atual` nem é selecionado (nunca chega à
     *                       resposta do backend, não é só ocultado na view).
     * @return array{items:array,total:int,page:int,per_page:int,pages:int}
     */
    public function paginate(array $filtros, int $page, int $perPage, ?array $codigosSetorPermitidos = null): array
    {
        $perPage = in_array($perPage, self::ALLOWED_PER_PAGE, true) ? $perPage : self::ALLOWED_PER_PAGE[0];
        $page = max(1, $page);

        [$where, $params] = $this->montarFiltros($filtros);
        $this->aplicarEscopoSetor($where, $params, $codigosSetorPermitidos);
        $whereSql = $where === [] ? '' : (' WHERE ' . implode(' AND ', $where));

        $countStmt = $this->connection()->prepare(
            'SELECT COUNT(*) FROM colaboradores_metadados m' . $whereSql
        );
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $pages = max(1, (int)ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $perPage;

        // LEFT JOIN só para trazer o id local; UNIQUE(metadados_id) garante 0..1 correspondência.
        $colunaSalario = $codigosSetorPermitidos === null ? ', m.salario_atual' : '';
        [$colSituacao, $paramsSituacao] = $this->colunaSituacao('m');
        $sql = 'SELECT
                    ' . $colSituacao . ', m.id, m.nome, m.cargo, m.empresa, m.setor, m.unidade,
                    m.numero_contrato, m.codigo_empresa, m.codigo_pessoa,
                    m.cpf, m.sexo, m.ausente_na_origem' . $colunaSalario . ',
                    m.admissao, m.nascimento, m.demissao, m.motivo_rescisao_descricao,
                    m.ativo,
                    c.id AS local_id
                FROM colaboradores_metadados m
                LEFT JOIN colaboradores c ON c.metadados_id = m.id'
                . $whereSql
                . ' ORDER BY m.nome ASC, m.numero_contrato ASC
                    LIMIT ? OFFSET ?';
        $stmt = $this->connection()->prepare($sql);
        $execParams = array_merge($paramsSituacao, $params);
        $execParams[] = $perPage;
        $execParams[] = $offset;
        $stmt->execute($execParams);

        return [
            'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => $pages,
        ];
    }


    /**
     * Página "executiva" para a listagem de Colaboradores do People Analytics — mesmos filtros
     * de paginate() (reaproveita montarFiltros()), mas com colunas e JOINs próprios: nunca toca
     * `cpf`/`salario_atual`/`nascimento`/dados bancários (só o necessário para a listagem
     * operacional aprovada). `identificador` habilita cruzar com MetadadosMovimentacaoService::
     * classificarMovimentacoes() (coluna "Situação" = Transferido). Gestor Imediato: usuário
     * Portal vinculado a este contrato (`usuarios.colaborador_metadados_id`) → o `gestor_usuario_id`
     * DESSE usuário — nunca `aprovador_usuario_id`. A maioria dos contratos não tem usuário Portal
     * vinculado (nem todo colaborador tem login) — gestor vem `null`, nunca inventado.
     *
     * @return array{items:array,total:int,page:int,per_page:int,pages:int}
     */
    public function paginateExecutivo(array $filtros, int $page, int $perPage): array
    {
        $perPage = in_array($perPage, self::ALLOWED_PER_PAGE, true) ? $perPage : self::ALLOWED_PER_PAGE[0];
        $page = max(1, $page);

        [$where, $params] = $this->montarFiltros($filtros);
        $whereSql = $where === [] ? '' : (' WHERE ' . implode(' AND ', $where));

        $countStmt = $this->connection()->prepare('SELECT COUNT(*) FROM colaboradores_metadados m' . $whereSql);
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $pages = max(1, (int)ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $perPage;

        [$colSituacao, $paramsSituacao] = $this->colunaSituacao('m');
        $sql = 'SELECT
                    ' . $colSituacao . ', m.id, m.identificador, m.nome, m.cargo, m.empresa, m.setor, m.codigo_setor,
                    m.unidade, m.codigo_unidade, m.numero_contrato, m.codigo_empresa, m.codigo_pessoa,
                    m.centro_custo, m.codigo_centro_custo,
                    m.sexo, m.ausente_na_origem, m.admissao, m.demissao, m.motivo_rescisao_descricao, m.ativo,
                    gestor.nome AS gestor_nome
                FROM colaboradores_metadados m
                LEFT JOIN usuarios u ON u.colaborador_metadados_id = m.id
                LEFT JOIN usuarios gestor ON gestor.id = u.gestor_usuario_id'
                . $whereSql
                . ' ORDER BY m.nome ASC, m.numero_contrato ASC
                    LIMIT ? OFFSET ?';
        $stmt = $this->connection()->prepare($sql);
        $execParams = array_merge($paramsSituacao, $params);
        $execParams[] = $perPage;
        $execParams[] = $offset;
        $stmt->execute($execParams);

        return [
            'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => $pages,
        ];
    }

    /**
     * Mesmos filtros/colunas de paginateExecutivo(), mas SEM paginação — usado só pela
     * exportação CSV (§16 da correção de 2026-09), que precisa da população filtrada inteira.
     */
    public function listarExecutivo(array $filtros): array
    {
        [$where, $params] = $this->montarFiltros($filtros);
        $whereSql = $where === [] ? '' : (' WHERE ' . implode(' AND ', $where));

        [$colSituacao, $paramsSituacao] = $this->colunaSituacao('m');
        $sql = 'SELECT
                    ' . $colSituacao . ', m.id, m.identificador, m.nome, m.cargo, m.empresa, m.setor, m.codigo_setor,
                    m.unidade, m.codigo_unidade, m.numero_contrato, m.codigo_empresa, m.codigo_pessoa,
                    m.centro_custo, m.codigo_centro_custo,
                    m.sexo, m.ausente_na_origem, m.admissao, m.demissao, m.motivo_rescisao_descricao, m.ativo,
                    gestor.nome AS gestor_nome
                FROM colaboradores_metadados m
                LEFT JOIN usuarios u ON u.colaborador_metadados_id = m.id
                LEFT JOIN usuarios gestor ON gestor.id = u.gestor_usuario_id'
                . $whereSql
                . ' ORDER BY m.nome ASC, m.numero_contrato ASC';
        $stmt = $this->connection()->prepare($sql);
        $stmt->execute(array_merge($paramsSituacao, $params));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Valores distintos para os selects de filtro — mesmo critério do Dashboard de Indicadores:
     * empresa agrupada pelo código estável (`codigo_empresa`), exibindo o nome mais recente;
     * setor e cargo pelo valor textual sincronizado. Escopado pelo mesmo `$codigosSetorPermitidos`
     * de paginate() — um Gestor nunca vê, nos próprios filtros, empresa/cargo/setor que não
     * ocorrem dentro do que ele gerencia.
     */
    public function opcoesFiltro(?array $codigosSetorPermitidos = null): array
    {
        $pdo = $this->connection();

        // Exclusão analítica GLOBAL: opções de filtro nunca nascem de um contrato excluído.
    $excluidos = ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('id');
    $whereEmpresas = ["codigo_empresa IS NOT NULL AND codigo_empresa <> ''", $excluidos];
        $paramsEmpresas = [];
        $this->aplicarEscopoSetor($whereEmpresas, $paramsEmpresas, $codigosSetorPermitidos);
        $stmtEmpresas = $pdo->prepare(
            'SELECT codigo_empresa, MAX(empresa) AS empresa
             FROM colaboradores_metadados
             WHERE ' . implode(' AND ', $whereEmpresas) . '
             GROUP BY codigo_empresa
             ORDER BY empresa'
        );
        $stmtEmpresas->execute($paramsEmpresas);
        $empresas = $stmtEmpresas->fetchAll(PDO::FETCH_ASSOC);

        $whereSetores = ["setor IS NOT NULL AND setor <> ''", $excluidos];
        $paramsSetores = [];
        $this->aplicarEscopoSetor($whereSetores, $paramsSetores, $codigosSetorPermitidos);
        $stmtSetores = $pdo->prepare(
            'SELECT DISTINCT setor FROM colaboradores_metadados
             WHERE ' . implode(' AND ', $whereSetores) . ' ORDER BY setor'
        );
        $stmtSetores->execute($paramsSetores);
        $setores = $stmtSetores->fetchAll(PDO::FETCH_COLUMN);

        $whereCargos = ["cargo IS NOT NULL AND cargo <> ''", $excluidos];
        $paramsCargos = [];
        $this->aplicarEscopoSetor($whereCargos, $paramsCargos, $codigosSetorPermitidos);
        $stmtCargos = $pdo->prepare(
            'SELECT DISTINCT cargo FROM colaboradores_metadados
             WHERE ' . implode(' AND ', $whereCargos) . ' ORDER BY cargo'
        );
        $stmtCargos->execute($paramsCargos);
        $cargos = $stmtCargos->fetchAll(PDO::FETCH_COLUMN);

        return [
            'empresas' => $empresas,
            'setores' => $setores,
            'cargos' => $cargos,
        ];
    }

    /**
     * Um contrato oficial pelo id — usado pela administração de Usuários (vínculo opcional
     * `usuarios.colaborador_metadados_id`) para exibir o vínculo já configurado. Sem CPF.
     */
    public function findById(int $id): ?array
    {
        // `situacao_contratual`: a mesma classificação da listagem (ativo/desligado/transferido…), não a flag `ativo` do espelho.
        [$situacaoSql, $situacaoParams] = ContratoSituacaoService::expressaoSqlSituacao('', DateHelper::hojeOperacional());
        $stmt = $this->connection()->prepare(
            'SELECT id, nome, empresa, unidade, setor, cargo, numero_contrato,
                    codigo_empresa, codigo_unidade, ativo, ' . $situacaoSql . ' AS situacao_contratual
             FROM colaboradores_metadados WHERE id = ? LIMIT 1'
        );
        $stmt->execute([...$situacaoParams, $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Escopo por setor para atores sem acesso global (Gestor — correção de 2026-11, mesmo padrão
     * de AvaliacaoExperienciaService::escopoSetores()). Incondicional: sempre aplicado além/independente
     * dos filtros escolhidos na tela, nunca substituído por eles. `null` = sem restrição (admin/
     * RH/supervisor). `[]` = nenhum resultado (usuário sem nenhum Setor Gerenciado).
     *
     * Usa `m.codigo_setor` (ou a tabela sem alias `colaboradores_metadados`, conforme o SQL de
     * cada chamador) — o código oficial, mesma identidade de `setores.codigo_setor` usada em todo
     * o People Analytics, nunca o texto `setor` (que pode variar de grafia).
     */
    private function aplicarEscopoSetor(array &$where, array &$params, ?array $codigosSetorPermitidos): void
    {
        if ($codigosSetorPermitidos === null) {
            return;
        }
        if ($codigosSetorPermitidos === []) {
            $where[] = '1 = 0';
            return;
        }
        $placeholders = implode(',', array_fill(0, count($codigosSetorPermitidos), '?'));
        $where[] = "codigo_setor IN ($placeholders)";
        foreach ($codigosSetorPermitidos as $codigo) {
            $params[] = $codigo;
        }
    }

    /** Teto de itens por filtro de lista: barra requisições abusivas sem limitar o uso real (maior lista de opções ≈ centenas de cargos). */
    public const MAX_ITENS_FILTRO = 500;

    /**
     * Normaliza um filtro de lista: escalar ou array → lista de textos únicos, não vazios, na ordem recebida. Itens não escalares
     * (arrays aninhados) são descartados; cada item é cortado em 200 caracteres. Nunca vai direto ao SQL — só como parâmetro posicional.
     *
     * @return string[]
     */
    public static function lista(mixed $valor): array
    {
        $itens = is_array($valor) ? $valor : [$valor];
        $saida = [];
        foreach ($itens as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $texto = trim((string)$item);
            if ($texto === '') {
                continue;
            }
            $texto = mb_substr($texto, 0, 200);
            $saida[$texto] = $texto;
            if (count($saida) >= self::MAX_ITENS_FILTRO) {
                break;
            }
        }
        return array_values($saida);
    }

    /** @param string[] $itens não vazio */
    private static function marcadores(array $itens): string
    {
        return implode(',', array_fill(0, count($itens), '?'));
    }

    /**
     * @return array{0: string[], 1: array<int, string>} [cláusulas WHERE, parâmetros posicionais]
     */
    private function montarFiltros(array $filtros): array
    {
        $where = [];
        $params = [];

        $q = trim((string)($filtros['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(m.nome LIKE ? OR m.cargo LIKE ? OR m.empresa LIKE ? OR m.setor LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
        }

        // Filtros de lista (múltipla seleção): cada um aceita escalar (links antigos, `?cargo=X`) ou lista (`cargo[]=X&cargo[]=Y`).
        // Dentro do campo: OR (IN); entre campos: AND. Lista vazia = sem restrição (nunca confundir com o valor "Não informado").
        $empresas = self::lista($filtros['empresa'] ?? null);
        if ($empresas !== []) {
            $where[] = 'm.codigo_empresa IN (' . self::marcadores($empresas) . ')';
            array_push($params, ...$empresas);
        }

        $setores = self::lista($filtros['setor'] ?? null);
        if ($setores !== []) {
            $where[] = 'm.setor IN (' . self::marcadores($setores) . ')';
            array_push($params, ...$setores);
        }

        // codigo_setor: filtro por CÓDIGO oficial (mesma identidade usada em todo o People
        // Analytics — nunca o texto `setor`, que pode variar de grafia). Independente do filtro
        // `setor` (texto) acima, usado pela tela /admin/colaboradores. Sentinela
        // self::SETOR_NAO_INFORMADO: "Setor não informado" nunca é escondido do RH (§17 da
        // correção de 2026-09) — precisa de uma opção explícita, já que WHERE codigo_setor = ''
        // não é como o filtro comum funciona (vazio = sem filtro em todo o resto do módulo).
        $codigosSetor = self::lista($filtros['codigo_setor'] ?? null);
        if ($codigosSetor !== []) {
            $comCodigo = array_values(array_filter($codigosSetor, static fn(string $c): bool => $c !== self::SETOR_NAO_INFORMADO));
            $partes = [];
            if (count($comCodigo) !== count($codigosSetor)) {
                $partes[] = "(m.codigo_setor IS NULL OR m.codigo_setor = '')";
            }
            if ($comCodigo !== []) {
                $partes[] = 'm.codigo_setor IN (' . self::marcadores($comCodigo) . ')';
                array_push($params, ...$comCodigo);
            }
            $where[] = '(' . implode(' OR ', $partes) . ')';
        }

        $cargos = self::lista($filtros['cargo'] ?? null);
        if ($cargos !== []) {
            $where[] = 'm.cargo IN (' . self::marcadores($cargos) . ')';
            array_push($params, ...$cargos);
        }

        // Situação CONTRATUAL (ContratoSituacaoService): ativos, desligados, transferidos, admissão futura, ausentes sem correspondência e
        // inconclusivos — cada contrato está em UMA só, decidida pela mesma expressão CASE exibida na listagem e usada no resumo (as
        // origens de transferência vêm da classificação global por CPF, nunca da página ou do filtro). Marcar várias = união (OR).
        // Valores fora da whitelist são ignorados; se só restarem inválidos o filtro cai para "sem restrição".
        $codigosSituacao = [];
        foreach (self::lista($filtros['situacao'] ?? null) as $valor) {
            if (isset(self::SITUACOES_FILTRO[$valor])) {
                $codigosSituacao[self::SITUACOES_FILTRO[$valor]] = self::SITUACOES_FILTRO[$valor];
            }
        }
        if ($codigosSituacao !== []) {
            [$situacaoSql, $situacaoParams] = ContratoSituacaoService::expressaoSqlSituacao('m', DateHelper::hojeOperacional());
            $where[] = $situacaoSql . ' IN (' . self::marcadores(array_values($codigosSituacao)) . ')';
            array_push($params, ...$situacaoParams, ...array_values($codigosSituacao));
        }

        $sexos = array_values(array_intersect(self::lista($filtros['sexo'] ?? null), ['M', 'F', 'nao_informado']));
        if ($sexos !== []) {
            $partes = [];
            $codigosSexo = array_values(array_intersect($sexos, ['M', 'F']));
            if ($codigosSexo !== []) {
                $partes[] = 'm.sexo IN (' . self::marcadores($codigosSexo) . ')';
                array_push($params, ...$codigosSexo);
            }
            if (in_array('nao_informado', $sexos, true)) {
                $partes[] = "(m.sexo IS NULL OR TRIM(m.sexo) = '')";
            }
            $where[] = '(' . implode(' OR ', $partes) . ')';
        }

        // Situação METADADOS: dimensão independente de `situacao` (ativo/desligado) — um
        // contrato pode estar desligado e nunca ter ficado ausente, ou vice-versa.
        $situacoesMetadados = array_values(array_intersect(self::lista($filtros['situacao_metadados'] ?? null), ['sincronizado', 'ausente']));
        if ($situacoesMetadados !== []) {
            $partes = [];
            if (in_array('sincronizado', $situacoesMetadados, true)) {
                $partes[] = 'm.ausente_na_origem = 0';
            }
            if (in_array('ausente', $situacoesMetadados, true)) {
                $partes[] = 'm.ausente_na_origem = 1';
            }
            $where[] = '(' . implode(' OR ', $partes) . ')';
        }

        // Filtro por EVENTO (Etapa 2 — People Analytics interativo, correção de 2026-09):
        // listagem contextual "Admitidos no período"/"Desligados no período", nunca pelo status
        // atual do contrato (`situacao` acima, baseada em `ativo`). `evento_campo` só pode ser
        // 'admissao'/'demissao' (whitelist explícita antes de entrar na query — nunca uma coluna
        // dinâmica vinda direto do request).
        $eventoCampo = (string)($filtros['evento_campo'] ?? '');
        if (($eventoCampo === 'admissao' || $eventoCampo === 'demissao') && !empty($filtros['evento_inicio']) && !empty($filtros['evento_fim'])) {
            $where[] = "m.{$eventoCampo} BETWEEN ? AND ?";
            $params[] = (string)$filtros['evento_inicio'];
            $params[] = (string)$filtros['evento_fim'];
        }

        // Exclusão por identificador (Etapa 2): usada para tirar da listagem contextual os
        // contratos já classificados como transferência interempresa por
        // MetadadosMovimentacaoService::classificarMovimentacoes() — mesma exclusão já aplicada
        // aos KPIs de Admissões/Desligamentos, nunca uma lista nova.
        $excluirIdentificadores = $filtros['excluir_identificadores'] ?? [];
        if (is_array($excluirIdentificadores) && $excluirIdentificadores !== []) {
            $placeholders = implode(',', array_fill(0, count($excluirIdentificadores), '?'));
            $where[] = "m.identificador NOT IN ($placeholders)";
            foreach ($excluirIdentificadores as $identificador) {
                $params[] = (string)$identificador;
            }
        }

        // Exclusão analítica (2026-10) — incondicional, nunca um filtro opcional: um contrato
        // marcado em colaboradores_metadados_exclusoes_analiticas nunca aparece em nenhuma
        // listagem analítica, independente dos filtros que o usuário escolher na tela.
        $where[] = ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('m.id');

        return [$where, $params];
    }
}

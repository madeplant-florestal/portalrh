<?php

/**
 * People Analytics — Tela Inicial/Dashboard principal do Portal RH.
 *
 * Unidade oficial dos indicadores corporativos de Headcount/movimentação (Headcount Atual,
 * Admissões, Desligamentos, Turnover Geral/Voluntário/Involuntário, Colaboradores por Setor,
 * Headcount/Turnover/Desligamentos por Empresa): o CONTRATO do METADADOS — nunca pessoa distinta.
 * Uma mesma pessoa pode ter múltiplos contratos oficiais válidos simultaneamente; eles não são
 * deduplicados por `codigo_pessoa`. Reaproveita diretamente `RhIndicadoresService::headcountEm()`/
 * `admissoesNoPeriodo()`/`desligamentosNoPeriodo()` para Headcount/Admissões/Desligamentos — a
 * mesma semântica já consolidada em Indicadores de RH, nunca uma interpretação paralela. Turnover
 * (Geral/Voluntário/Involuntário/por Empresa/por Setor/por Sexo/Evolução Mensal) usa a NOVA
 * fórmula oficial (2026-09): `RhIndicadoresService::ativosNoPeriodo()`/`taxaTurnoverPeriodo()`/
 * `turnoverPorDimensaoPeriodo()`/`serieMensalPeriodo()` — desligados do período / ativos do
 * período (nunca mais a média de headcount de `taxaTurnover()`/`turnoverPorDimensao()`, que
 * continuam intocados e seguem servindo só Indicadores de RH). Headcount por Empresa usa
 * headcountEm() agrupado com a MESMA data de referência ($fim) do card Headcount Atual — nunca
 * `RhIndicadoresService::distribuicao()`, que avalia sempre em "hoje" e divergiria do card sempre
 * que o período selecionado não terminar hoje. Quando um indicador futuro precisar ser baseado em
 * PESSOA em vez de contrato, isso deve ser uma decisão explícita do negócio, documentada aqui —
 * nunca inferida.
 *
 * Nome de Empresa (Headcount/Turnover/Desligamentos por Empresa): resolvido a partir da própria
 * coluna de texto `empresa` do METADADOS (mapeada por `codigo_empresa`), mesma fonte de
 * `PeopleAnalyticsRepository::opcoesFiltro()` — nunca a tabela local `empresas` (catálogo do
 * Recrutamento, id-based, não é garantidamente completo em relação ao universo do METADADOS).
 *
 * Transferência interempresa (regra de negócio congelada em 2026-09): é MOVIMENTAÇÃO INTERNA,
 * nunca Admissão/Desligamento/Turnover real — classificada por
 * `MetadadosMovimentacaoService::classificarMovimentacoes()` (ponto único; Cenário A "contínua",
 * sem rescisão real; Cenário B, rescisão + novo contrato) e excluída via os parâmetros de
 * exclusão de `RhIndicadoresService` (nunca reimplementada aqui). Sem `DATAULTTRANSFERENCIA`
 * sincronizado para o espelho MySQL ainda (só existe no RHCONTRATOS ao vivo — ver
 * docs/claude/roadmap-tecnico.md), a correção fica limitada à população CONSOLIDADA e aos
 * eventos de Admissão/Desligamento; quebras por Empresa/Setor continuam vendo a vigência real de
 * cada lado sem um corte de data preciso — limitação conhecida, não um bug.
 *
 * Convenção de indisponibilidade (mesma de outros dashboards desta geração): todo indicador que
 * não pode ser calculado com confiança chega aqui como `null` (nunca `0` falso) — a view decide a
 * legenda certa ("Dados insuficientes" para amostra zero, "Fonte ainda não disponível" para
 * estrutura inexistente).
 *
 * Fonte oficial para tudo que é dado cadastral/organizacional: `colaboradores_metadados`
 * (PeopleAnalyticsRepository). `colaboradores` (tabela local legada) só é usada para Integração —
 * processo que pertence ao Portal, nunca para headcount/admissão/desligamento/turnover oficiais.
 */
class PeopleAnalyticsService
{
    /**
     * Bloco 2 (2026-10, pedido explícito do RH): estas 3 empresas somem SÓ das quebras "por
     * Empresa" (Headcount por Empresa, Turnover por Empresa, Desligamentos por Empresa) — nunca
     * dos cadastros/dados em si, nunca dos KPIs totais (Headcount Atual, Turnover Geral,
     * Admissões, Desligamentos, Colaboradores por Setor etc. continuam somando TODAS as empresas).
     * Por isso a soma das barras de Headcount por Empresa deixa de bater com o card Headcount
     * Atual quando alguma dessas 3 tem contratos ativos — divergência intencional, não bug.
     * Códigos oficiais (`colaboradores_metadados.codigo_empresa`), nunca nome em texto (frágil a
     * grafia — ex.: "CELSO LUIZ..." na base, "CELSO LUIS..." no pedido original).
     */
    private const CODIGOS_EMPRESA_EXCLUIDOS_VISOES_POR_EMPRESA = [
        '0001', // FOREST SERVICES LTDA
        '0003', // MC REFLORESTADORA EIRELI
        '0004', // CELSO LUIZ MELLO CORREA
    ];

    /** Mesma convenção de faixas já usada no dashboard legado (CollaboratorDashboardDataService::
     *  buildTurnoverByAge) — reaproveitada aqui, não redefinida. */
    private const FAIXAS_ETARIAS = [
        ['label' => 'Até 25 anos', 'max' => 25],
        ['label' => '26 a 35 anos', 'max' => 35],
        ['label' => '36 a 45 anos', 'max' => 45],
        ['label' => '46 a 55 anos', 'max' => 55],
        ['label' => 'Acima de 55 anos', 'max' => null],
    ];

    /**
     * Classificação de motivo_rescisao_codigo definida pelo negócio (RH) — iniciativa do
     * colaborador. Códigos fora das duas listas (005 Término de Experiência, 008 Término de
     * Contrato Temporário, 016 Acordo entre as Partes, 020 Falecimento) NÃO são forçados em nenhum
     * dos dois lados: continuam em Desligamentos/Turnover Geral, mas ficam de fora do numerador de
     * Voluntário e de Involuntário. Nunca persistida — calculada a cada leitura.
     */
    private const CODIGOS_VOLUNTARIO = ['003', '006'];

    /** Classificação definida pelo negócio — iniciativa da empresa. */
    private const CODIGOS_INVOLUNTARIO = ['001', '002', '007'];

    /**
     * Dimensões do quadro "Turnover e Headcount por dimensão" da aba Turnover (migradas de Indicadores de RH, 2026-12):
     * campo do contrato => rótulo. Empresa e Setor já têm cards próprios (Headcount/Turnover por Empresa e por Setor).
     * Whitelist: também usada pelo controller para validar `dimensao_quadro` — nunca vira nome de coluna de SQL.
     */
    public const DIMENSOES_QUADRO = ['unidade' => 'Unidade', 'cargo' => 'Cargo', 'centro_custo' => 'Centro de custo'];

    private PeopleAnalyticsRepository $repository;
    private RecrutamentoIndicadoresRepository $recrutamentoRepository;
    private ColaboradorMetadadosConsultaRepository $consultaRepository;
    private RecrutamentoIndicadoresService $recrutamentoIndicadoresService;
    private DashboardEntrevistaDesligamentoService $entrevistaDesligamentoService;
    private PeopleAnalyticsAvaliacoesRepository $avaliacoesRepository;
    private DashboardIntegracaoService $integracaoService;
    private UsuarioSetoresGerenciadosService $setoresGerenciados;

    public function __construct(
        ?PeopleAnalyticsRepository $repository = null,
        ?RecrutamentoIndicadoresRepository $recrutamentoRepository = null,
        ?ColaboradorMetadadosConsultaRepository $consultaRepository = null,
        ?RecrutamentoIndicadoresService $recrutamentoIndicadoresService = null,
        ?DashboardEntrevistaDesligamentoService $entrevistaDesligamentoService = null,
        ?PeopleAnalyticsAvaliacoesRepository $avaliacoesRepository = null,
        ?DashboardIntegracaoService $integracaoService = null,
        ?UsuarioSetoresGerenciadosService $setoresGerenciados = null
    ) {
        $this->repository = $repository ?? new PeopleAnalyticsRepository();
        $this->recrutamentoRepository = $recrutamentoRepository ?? new RecrutamentoIndicadoresRepository();
        $this->consultaRepository = $consultaRepository ?? new ColaboradorMetadadosConsultaRepository();
        // Etapa 3 (2026-09): reaproveita os Services JÁ existentes dos dashboards operacionais —
        // nenhum cálculo de Funil/Tempo por Etapa/Entrevista de Desligamento é duplicado aqui.
        $this->recrutamentoIndicadoresService = $recrutamentoIndicadoresService
            ?? new RecrutamentoIndicadoresService($this->recrutamentoRepository);
        $this->entrevistaDesligamentoService = $entrevistaDesligamentoService ?? new DashboardEntrevistaDesligamentoService();
        // Etapa 9 (2026-09): "Avaliações e Desenvolvimento" usa um repositório agregado dedicado
        // (leitura só, snapshot-based); "Integração/Onboarding" reaproveita INTEGRALMENTE
        // DashboardIntegracaoService::montarPainel() — nenhuma fórmula de NPS paralela aqui.
        $this->avaliacoesRepository = $avaliacoesRepository ?? new PeopleAnalyticsAvaliacoesRepository();
        $this->integracaoService = $integracaoService ?? new DashboardIntegracaoService();
        // Bloco 7 (2026-10, pedido do RH): filtro por Gestor — só aplicado onde a dimensão Setor
        // já é respeitada com segurança (ver montarIntegracaoExecutivo() mais abaixo).
        $this->setoresGerenciados = $setoresGerenciados ?? new UsuarioSetoresGerenciadosService();
    }

    public function opcoesFiltro(): array
    {
        $opcoes = $this->repository->opcoesFiltro();
        // Gestor (Bloco 7, 2026-10, pedido do RH) — só usuários ativos com >=1 Setor gerenciado.
        // Fonte independente de PeopleAnalyticsRepository (não vem do METADADOS).
        $opcoes['gestores'] = $this->setoresGerenciados->gestoresElegiveis();
        return $opcoes;
    }

    public function montarPainel(
        array $filtros,
        DateTimeImmutable $inicio,
        DateTimeImmutable $fim,
        ?DateTimeImmutable $compInicio = null,
        ?DateTimeImmutable $compFim = null,
        ?int $anoAcumulado = null,
        array $filtrosDimensao = []
    ): array {
        $codigoEmpresa = $filtros['codigo_empresa'] ?? null;
        $codigoSetor = $filtros['codigo_setor'] ?? null;
        // Bloco 7 (2026-10, pedido do RH): Gestor -> Setores gerenciados -> códigos de Setor.
        // Resolvido aqui (ponto único) e usado SÓ por montarIntegracaoExecutivo() abaixo — nenhum
        // outro bloco (Headcount/Turnover/Admissões/Desligamentos/Recrutamento/Avaliações/etc.)
        // recebe este filtro: a correspondência deles com a dimensão Setor não foi auditada para
        // suportar uma lista de códigos (IN) com segurança nesta rodada — ver relatório do Bloco 7.
        $gestorUsuarioId = trim((string)($filtros['gestor_usuario_id'] ?? ''));
        $gestorFiltroAtivo = $gestorUsuarioId !== '';
        $codigosSetorGestor = $gestorFiltroAtivo ? $this->setoresGerenciados->codigosSetorGerenciadosPor((int)$gestorUsuarioId) : [];
        // Interatividade (Etapa 2, correção de 2026-09): sexo filtra a população INTEIRA (Headcount/
        // Turnover/Admissões/Desligamentos), igual Empresa/Setor — aplicado direto na query.
        // Motivo (categoria do Dashboard de Turnover: Voluntário/Involuntário/Justa Causa/Término
        // de Contrato/Acordo/Outros) só faz sentido para DESLIGAMENTO — nunca filtra Headcount/
        // Admissões (ver §15 da correção: "não aplicar silenciosamente um filtro impossível").
        $filtroSexo = trim((string)($filtros['sexo'] ?? ''));
        $filtroMotivoCategoria = trim((string)($filtros['motivo_categoria'] ?? ''));

        if ($compInicio === null || $compFim === null) {
            [$compInicio, $compFim] = RhIndicadoresService::periodoMesmoIntervaloAnoAnterior($inicio, $fim);
        }

        $contratos = $this->repository->buscarContratos([
            'codigo_empresa' => $codigoEmpresa,
            'codigo_setor' => $codigoSetor,
            'sexo' => $filtroSexo !== '' ? $filtroSexo : null,
        ]);

        // ---- Transferência interempresa (regra de negócio congelada em 2026-09): movimentação
        // interna, nunca Turnover/Admissão/Desligamento real — ver MetadadosMovimentacaoService::
        // classificarMovimentacoes() (ponto único de classificação, Cenário A "contínua"/Cenário B
        // "rescisão + recontratação"). Fonte GLOBAL (nunca filtrada por Empresa/Setor: as duas
        // pontas de uma transferência estão, por definição, em empresas diferentes).
        $paresMovimentacao = $this->repository->buscarContratosParaMovimentacao();
        $classificacao = MetadadosMovimentacaoService::classificarMovimentacoes($paresMovimentacao);
        $excluirAdmissaoIds = $classificacao['excluir_admissao_ids'];
        $excluirDemissaoIds = $classificacao['excluir_demissao_ids'];
        // Motivo (Etapa 2): reaproveita o MESMO conjunto de exclusão já usado por Turnover/
        // Desligamentos por transferência — reforça, por UNIÃO (set, nunca dupla subtração, mesmo
        // padrão já validado na correção de admissões de 2026-09), com o identificador de todo
        // desligamento cuja categoria de motivo NÃO é a selecionada. Nunca reimplementa a
        // classificação Voluntário/Involuntário/Outros — reusa TurnoverDashboardService::
        // categoriaDoMotivo(), ponto único já existente.
        $excluirDemissaoIdsComFiltros = $excluirDemissaoIds;
        if ($filtroMotivoCategoria !== '') {
            foreach ($contratos as $contratoMotivo) {
                $demissaoMotivo = $this->parseData($contratoMotivo['demissao'] ?? null);
                if ($demissaoMotivo === null) {
                    continue;
                }
                if (TurnoverDashboardService::categoriaDoMotivo($contratoMotivo['motivo_rescisao_codigo'] ?? null) !== $filtroMotivoCategoria) {
                    $excluirDemissaoIdsComFiltros[] = (string)($contratoMotivo['identificador'] ?? '');
                }
            }
            $excluirDemissaoIdsComFiltros = array_values(array_unique($excluirDemissaoIdsComFiltros));
        }
        // Admissões REAIS (correção de 2026-09: "admissões duplicadas por transferência
        // contínua") — une Cenário B (excluir_admissao_ids, já existente) com o contrato de
        // ORIGEM de cada transferência contínua (origem_continua_ids, Cenário A): quando a
        // admissão original preservada cai dentro do período consultado, o contrato de origem
        // órfão não pode gerar um segundo evento de Admissão além do já contado pelo contrato de
        // destino. Ver RhIndicadoresService::admissoesReaisNoPeriodo() — nunca aplicado a
        // Desligamentos/Turnover/Headcount, que continuam exatamente como antes desta correção.
        $excluirAdmissaoIdsReais = array_values(array_unique(array_merge($excluirAdmissaoIds, $classificacao['origem_continua_ids'])));

        // Vigência analítica (2026-09, RHCONTRATOS.DATAULTTRANSFERENCIA agora sincronizado em
        // `data_ultima_transferencia`): para os pares do Cenário A com data conhecida, deriva uma
        // CÓPIA com admissao/demissao ajustadas (origem até o dia anterior à transferência,
        // destino a partir do dia da transferência) — nunca muta $contratos/o espelho. Usada SÓ
        // para contar população (ativos do período/headcount), NUNCA para detectar eventos de
        // Admissão/Desligamento (que continuam usando $contratos original — a data de corte
        // analítica não pode virar um admissão/desligamento fantasma).
        $contratosVigenciaAnalitica = MetadadosMovimentacaoService::aplicarVigenciaAnalitica($contratos, $classificacao['continuas']);

        // Cenário A (contínua): o registro de origem (órfão, `ausente_na_origem=1`, nunca
        // demitido) sai da POPULAÇÃO CONSOLIDADA — o sucessor já carrega a admissão original
        // preservada, contar os dois somaria a mesma pessoa duas vezes (ver §13 da correção). Só
        // exclui quando o SUCESSOR também está no escopo atual de $contratos (sem filtro de
        // Empresa, ou um filtro que inclua as duas pontas) — filtrado só pela empresa de origem
        // (ex.: olhando só a Transportes), o registro precisa continuar contando NAQUELA visão,
        // porque não há sucessor "ali" para cobrir a população removida. Continua necessário
        // mesmo com a vigência analítica: um período que atravesse a data da transferência ainda
        // sobrepõe os dois lados (origem até o dia anterior, destino a partir do dia seguinte).
        // Cada quebra por dimensão (Turnover/Headcount por Empresa ou Setor) usa
        // `$contratosVigenciaAnalitica` diretamente (sem este dedup extra): mostrar a pessoa nos
        // dois lados quando o período atravessa a transferência é o comportamento correto ali.
        $contratosConsolidado = $this->filtrarPorIdentificadoresExcluidos(
            $contratosVigenciaAnalitica,
            $this->origemContinuaParaExcluir($contratosVigenciaAnalitica, $classificacao['continuas'])
        );

        // POPULAÇÃO DO HEADCOUNT NA DATA (correção 2026-11-15, "Headcount histórico inflado"): vigência analítica
        // (origem de transferência contínua até o dia anterior, destino a partir do dia da transferência) e, nos
        // pares SEM data conhecida, o contrato de origem sai (o destino já carrega a admissão original — contar os
        // dois somaria a mesma pessoa duas vezes). Antes, o Headcount de qualquer mês histórico lia $contratos BRUTOS e
        // contava origem E destino da mesma transferência (no mês atual o filtro ausente_na_origem=0 escondia o erro).
        $contratosHeadcount = $this->contratosParaHeadcount($contratosVigenciaAnalitica, $classificacao['continuas']);

        // Unidade oficial dos indicadores corporativos de Headcount/movimentação: CONTRATO do
        // METADADOS (não pessoa distinta) — reaproveita a MESMA semântica consolidada em
        // RhIndicadoresService (headcountEm/admissoesNoPeriodo/desligamentosNoPeriodo), nunca uma
        // interpretação paralela. Uma mesma pessoa pode ter múltiplos contratos oficiais válidos —
        // eles não são deduplicados por codigo_pessoa aqui (só o par de transferência acima).
        $headcountFim = RhIndicadoresService::headcountEm($contratosHeadcount, $fim);
        $headcountInicio = RhIndicadoresService::headcountEm($contratosHeadcount, $inicio->modify('-1 day'));
        // Admissões/Desligamentos SEMPRE a partir de $contratos ORIGINAL (nunca de
        // $contratosConsolidado/vigência analítica) — a data de corte da transferência é uma
        // fronteira de POPULAÇÃO, não um evento; usá-la aqui fabricaria uma admissão/desligamento
        // que nunca aconteceu de verdade. Desligamentos: Cenário A nunca precisa de exclusão de
        // evento (origem nunca tem demissao real) — só o Cenário B usa $excluirDemissaoIds.
        // Admissões: usa $excluirAdmissaoIdsReais (Cenário B + origem do Cenário A, correção de
        // 2026-09) — o contrato de destino já preserva a admissão original; contar também o
        // contrato de origem quando essa data cai dentro do período duplicaria o mesmo evento.
        $admissoesContratos = RhIndicadoresService::admissoesReaisNoPeriodo($contratos, $inicio, $fim, $excluirAdmissaoIds, $classificacao['origem_continua_ids']);
        $desligamentos = $this->desligamentosNoPeriodo(
            $this->filtrarPorIdentificadoresExcluidos($contratos, $excluirDemissaoIdsComFiltros),
            $inicio,
            $fim
        );

        // Nova fórmula oficial de Turnover (2026-09): desligados do período / ATIVOS DO PERÍODO
        // (RhIndicadoresService::ativosNoPeriodo/taxaTurnoverPeriodo) — substitui a média de
        // headcount só nesta tela; RhIndicadoresService::taxaTurnover() não muda (continua
        // servindo Indicadores de RH). $headcountInicio/$headcountFim acima seguem calculados só
        // para o card Headcount Atual/Headcount por Empresa (já protegidos de duplicidade pelo
        // filtro `ausente_na_origem` existente, nunca mais como base do Turnover.
        $ativosPeriodo = count(RhIndicadoresService::ativosNoPeriodo($contratosConsolidado, $inicio, $fim));
        $turnoverGeral = RhIndicadoresService::taxaTurnoverPeriodo(count($desligamentos), $ativosPeriodo);
        $voluntarios = $this->contarPorCodigosMotivo($desligamentos, self::CODIGOS_VOLUNTARIO);
        $involuntarios = $this->contarPorCodigosMotivo($desligamentos, self::CODIGOS_INVOLUNTARIO);
        $outros = count($desligamentos) - $voluntarios - $involuntarios;
        $turnoverVoluntario = RhIndicadoresService::taxaTurnoverPeriodo($voluntarios, $ativosPeriodo);
        $turnoverInvoluntario = RhIndicadoresService::taxaTurnoverPeriodo($involuntarios, $ativosPeriodo);

        // Card "Headcount Atual" (fotografia de AGORA, distinta do $headcountFim usado acima como
        // referência de data — ver migration 2026-09-24-colaboradores-metadados-reconciliacao-
        // ausencia.sql): exclui `ausente_na_origem = 1` só quando $fim é realmente hoje (período
        // "Ano anterior", por exemplo, usa $fim = 31/12 do ano passado — nesse caso o card
        // representa uma fotografia histórica, e ausência detectada HOJE não pode reescrever o
        // passado). Registro de origem de uma transferência contínua já é `ausente_na_origem=1`,
        // então já sai daqui pelo filtro existente — nenhuma duplicidade possível neste card.
        // Turnover Geral/Voluntário/Involuntário acima continuam intocados.
        $hoje = DateHelper::hojeOperacional();
        $fimEhHoje = $fim->format('Y-m-d') === $hoje->format('Y-m-d');
        $contratosParaHeadcountAtual = $contratosHeadcount;
        $headcountAtualVigente = $headcountFim;
        if ($fimEhHoje) {
            $contratosParaHeadcountAtual = array_values(array_filter(
                $contratosHeadcount,
                static fn(array $c): bool => (int)($c['ausente_na_origem'] ?? 0) === 0
            ));
            $headcountAtualVigente = RhIndicadoresService::headcountEm($contratosParaHeadcountAtual, $fim);
        }

        // Vagas: filtro de Empresa traduzido de codigo_empresa (METADADOS) para o id local da
        // Empresa (dimensão do recrutamento) — reaproveita EmpresaMetadadosRepository, já oficial.
        // Setor não é suportado pelo módulo de Recrutamento hoje (vagas/solicitações não têm essa
        // dimensão) — não fingimos respeitar esse filtro aqui.
        $vagas = $this->montarVagas($codigoEmpresa, $inicio, $fim);

        $nomesEmpresa = $this->mapaNomesEmpresa($contratos);
        $nomesSetor = $this->mapaNomesSetor();
        // Mesma base de contratos do card Headcount Atual (vigente quando $fim é hoje) — garante
        // que a soma das barras deste gráfico continue exatamente igual ao card acima. Quebra por
        // Empresa: cada empresa já vê só o seu próprio registro (origem/destino de uma
        // transferência caem em grupos diferentes), nenhuma exclusão de população necessária.
        $headcountPorEmpresa = $this->montarHeadcountPorEmpresa($contratosParaHeadcountAtual, $fim, $nomesEmpresa);
        [$turnoverPorEmpresa, $desligamentosPorEmpresa] = $this->montarTurnoverEDesligamentosPorEmpresa(
            $contratos,
            $inicio,
            $fim,
            $nomesEmpresa,
            $headcountPorEmpresa,
            $excluirDemissaoIdsComFiltros,
            $contratosVigenciaAnalitica
        );
        $turnoverPorSetor = $this->montarTurnoverPorSetor($contratos, $inicio, $fim, $nomesSetor, $excluirDemissaoIdsComFiltros, $contratosVigenciaAnalitica);

        // ---- Comparativo (mesmo intervalo ano anterior OU período imediatamente anterior, ver
        // AdminController) — reaproveita o MESMO array $contratos/$contratosConsolidado
        // (histórico completo, sem filtro de data), nenhuma query adicional por indicador.
        // Admissões/Desligamentos sempre de $contratos original (mesma razão do bloco acima).
        $desligamentosComp = $this->desligamentosNoPeriodo(
            $this->filtrarPorIdentificadoresExcluidos($contratos, $excluirDemissaoIdsComFiltros),
            $compInicio,
            $compFim
        );
        $ativosPeriodoComp = count(RhIndicadoresService::ativosNoPeriodo($contratosConsolidado, $compInicio, $compFim));
        $turnoverGeralComp = RhIndicadoresService::taxaTurnoverPeriodo(count($desligamentosComp), $ativosPeriodoComp);
        $admissoesComp = RhIndicadoresService::admissoesReaisNoPeriodo($contratos, $compInicio, $compFim, $excluirAdmissaoIds, $classificacao['origem_continua_ids']);
        $headcountFimComp = RhIndicadoresService::headcountEm($contratosHeadcount, $compFim);

        // ---- Evolução mensal + Admissões×Desligamentos: um único dataset por período, SEMPRE com
        // o mesmo número de pontos nas duas séries (alinhamento por índice de mês, nunca por
        // padding de tamanhos diferentes — ver RhIndicadoresService::serieMensalComparativa()).
        // $contratos original alimenta admissões/desligamentos; $contratosConsolidado (vigência +
        // dedup) alimenta só ativos_periodo de cada mês — nunca fabrica pico de admissão/
        // desligamento na virada da transferência (ver §21 da correção). Admissões usa
        // $excluirAdmissaoIdsReais (correção de 2026-09, admissões duplicadas por transferência
        // contínua) — mesmo conjunto union já aplicado acima, sem reimplementar a regra aqui.
        $serieMensal = RhIndicadoresService::serieMensalComparativa(
            $contratos,
            $inicio,
            $fim,
            $compInicio,
            $excluirAdmissaoIdsReais,
            $excluirDemissaoIdsComFiltros,
            $contratosConsolidado
        );

        // ---- Desligamentos por Motivo: classificação JÁ existente do Dashboard de Turnover
        // (TurnoverDashboardService::MAPA_MOTIVOS) — deliberadamente DIFERENTE da classificação
        // Voluntário/Involuntário/Outros usada acima na Composição do Turnover Geral (mesma nota
        // já documentada em TurnoverDashboardService). Não uniformizar silenciosamente. Rescisões
        // técnicas usadas administrativamente para transferência (Cenário B) ficam de fora deste
        // gráfico de motivos reais — nunca apagadas, só reclassificadas para fora do Turnover.
        $desligamentosPorMotivo = TurnoverDashboardService::desligamentosPorMotivo(
            $this->filtrarPorIdentificadoresExcluidos($contratos, $excluirDemissaoIdsComFiltros),
            $inicio,
            $fim
        );

        // ---- Card "Turnover Geral" (2026-10, regra definitiva do RH): turnover NUNCA é uma média
        // temporal do período filtrado. Com um único mês-calendário no filtro, o card mostra esse
        // mês (idêntico ao comportamento anterior, já que $turnoverGeral/$ativosPeriodo já são
        // calculados sobre esse único mês). Com MAIS de um mês no filtro, o card passa a mostrar o
        // turnover do MÊS MAIS RECENTE da série já calculada por RhIndicadoresService::
        // serieMensalPeriodo() (mês a mês, nunca agregado) — mesma fonte de dado da "Evolução
        // Mensal do Turnover", nenhum cálculo novo/paralelo. O comparativo também passa a ser
        // mês-a-mês (mês mais recente vs. mês anterior na mesma série), nunca mês vs. um período
        // comparativo de duração diferente — os dois lados do "vs." continuam na mesma unidade.
        $mesesSerieAtual = $serieMensal['atual'];
        if (count($mesesSerieAtual) > 1) {
            $ultimoMes = $mesesSerieAtual[count($mesesSerieAtual) - 1];
            $mesAnterior = $mesesSerieAtual[count($mesesSerieAtual) - 2];

            // Composição dos Desligamentos (2026-10, correção pós-auditoria): precisa falar sobre a
            // MESMA competência do card ("Turnover — Out/26"), nunca o período inteiro filtrado —
            // senão o card mostraria "Out/26" ao lado de uma composição somando Jan-Out. A janela do
            // mês mais recente é SEMPRE o mês-calendário de $fim (é também o último mês que
            // serieMensalPeriodo() gera, por construção: itera de $inicio até o mês de $fim).
            // Mesmos filtros/exclusões (Empresa/Setor via $contratos já filtrado, Cenário B via
            // $excluirDemissaoIdsComFiltros) do resto do painel — nenhuma regra paralela.
            $mesCardInicio = $fim->modify('first day of this month');
            $mesCardFim = $mesCardInicio->modify('last day of this month');
            $desligamentosCard = $this->desligamentosNoPeriodo(
                $this->filtrarPorIdentificadoresExcluidos($contratos, $excluirDemissaoIdsComFiltros),
                $mesCardInicio,
                $mesCardFim
            );
            $voluntariosCard = $this->contarPorCodigosMotivo($desligamentosCard, self::CODIGOS_VOLUNTARIO);
            $involuntariosCard = $this->contarPorCodigosMotivo($desligamentosCard, self::CODIGOS_INVOLUNTARIO);
            $outrosCard = count($desligamentosCard) - $voluntariosCard - $involuntariosCard;

            $turnoverCard = [
                'modo' => 'mes_mais_recente',
                'rotulo' => 'Turnover — ' . $ultimoMes['label'],
                'percentual' => $ultimoMes['taxa'],
                'ativos_periodo' => $ultimoMes['ativos_periodo'],
                'desligamentos' => $ultimoMes['desligamentos'],
                'comparativo_percentual' => $mesAnterior['taxa'],
                'comparativo_rotulo' => $mesAnterior['label'],
                'variacao_pontos_percentuais' => round($ultimoMes['taxa'] - $mesAnterior['taxa'], 1),
                'composicao' => [
                    'voluntario' => ['eventos' => $voluntariosCard, 'participacao_desligamentos' => $this->participacaoDesligamentos($voluntariosCard, count($desligamentosCard))],
                    'involuntario' => ['eventos' => $involuntariosCard, 'participacao_desligamentos' => $this->participacaoDesligamentos($involuntariosCard, count($desligamentosCard))],
                    'outros' => ['eventos' => $outrosCard, 'participacao_desligamentos' => $this->participacaoDesligamentos($outrosCard, count($desligamentosCard))],
                ],
            ];
        } else {
            // Com um único mês no filtro, o período JÁ É aquele mês — $voluntarios/$involuntarios/
            // $outros (calculados acima para o período inteiro) já representam exatamente essa
            // competência, sem necessidade de recalcular.
            $turnoverCard = [
                'modo' => 'periodo',
                'rotulo' => 'Turnover Geral',
                'percentual' => $turnoverGeral,
                'ativos_periodo' => $ativosPeriodo,
                'desligamentos' => count($desligamentos),
                'comparativo_percentual' => $turnoverGeralComp,
                'comparativo_rotulo' => null,
                'variacao_pontos_percentuais' => round($turnoverGeral - $turnoverGeralComp, 1),
                'composicao' => [
                    'voluntario' => ['eventos' => $voluntarios, 'participacao_desligamentos' => $this->participacaoDesligamentos($voluntarios, count($desligamentos))],
                    'involuntario' => ['eventos' => $involuntarios, 'participacao_desligamentos' => $this->participacaoDesligamentos($involuntarios, count($desligamentos))],
                    'outros' => ['eventos' => $outros, 'participacao_desligamentos' => $this->participacaoDesligamentos($outros, count($desligamentos))],
                ],
            ];
        }

        $colaboradoresPorSetorComparativo = $this->montarColaboradoresPorSetorComparativo(
            $contratosVigenciaAnalitica,
            $inicio,
            $fim,
            $compInicio,
            $compFim,
            $nomesSetor
        );

        // ---- Consolidação Indicadores de RH → People Analytics (2026-12): blocos migrados da tela antiga, todos em memória
        // sobre os MESMOS $contratos já carregados (nenhuma consulta extra) e sobre a POPULAÇÃO CONSOLIDADA deste painel.
        // As fórmulas são as da tela antiga (RhIndicadoresService — turnoverPrecoce/motivosRescisao/tempoPermanencia/
        // turnoverAcumuladoAnual), apenas alimentadas pela população/desligamentos do People Analytics.
        // Filtros CONTEXTUAIS da aba Turnover (codigo_unidade, cargo, centro_custo — os da tela antiga): aplicam-se SÓ aos blocos migrados, que
        // os suportavam; Headcount/Turnover do Período/Admissões/Desligamentos e demais indicadores do painel NÃO os recebem. A população é filtrada
        // ANTES da vigência analítica/consolidação (como a tela antiga filtrava no SQL), reaproveitando as mesmas regras.
        $filtrosDim = array_filter(array_intersect_key($filtrosDimensao, ['codigo_unidade' => 1, 'cargo' => 1, 'centro_custo' => 1]), static fn($v): bool => (string)$v !== '');
        if ($filtrosDim === []) {
            $contratosMig = $contratos;
            $contratosHeadcountMig = $contratosHeadcount;
            $contratosHeadcountAtualMig = $contratosParaHeadcountAtual;
            $contratosVigenciaMig = $contratosVigenciaAnalitica;
            $desligamentosMig = $desligamentos;
        } else {
            $contratosMig = array_values(array_filter($contratos, static function (array $c) use ($filtrosDim): bool {
                foreach ($filtrosDim as $campo => $valor) {
                    if ((string)($c[$campo] ?? '') !== (string)$valor) {
                        return false;
                    }
                }
                return true;
            }));
            $contratosVigenciaMig = MetadadosMovimentacaoService::aplicarVigenciaAnalitica($contratosMig, $classificacao['continuas']);
            $contratosHeadcountMig = $this->contratosParaHeadcount($contratosVigenciaMig, $classificacao['continuas']);
            $contratosHeadcountAtualMig = $fimEhHoje
                ? array_values(array_filter($contratosHeadcountMig, static fn(array $c): bool => (int)($c['ausente_na_origem'] ?? 0) === 0))
                : $contratosHeadcountMig;
            $desligamentosMig = $this->desligamentosNoPeriodo($this->filtrarPorIdentificadoresExcluidos($contratosMig, $excluirDemissaoIdsComFiltros), $inicio, $fim);
        }
        $turnoverPrecoce = RhIndicadoresService::turnoverPrecoce($desligamentosMig);
        // Turnover Acumulado: metodologia PRÓPRIA (desligamentos jan..M ÷ média dos headcounts de fechamento jan..M) — nunca
        // a do Turnover do Período. Numerador: contratos históricos desligados ($contratos, como na tela antiga, sem a
        // exclusão de rescisões técnicas do Cenário B); denominador: headcount de fechamento da população consolidada
        // (correção D01). Respeita Empresa/Setor/Sexo (população); ignora Motivo/Gestor.
        $turnoverAcumulado = $anoAcumulado !== null
            ? RhIndicadoresService::turnoverAcumuladoAnual($contratosMig, $anoAcumulado, $hoje, $contratosHeadcountMig)
            : null;
        $quadroDimensoes = [];
        foreach (array_keys(self::DIMENSOES_QUADRO) as $campoQuadro) {
            $quadroDimensoes[$campoQuadro] = [
                'headcount' => $this->montarHeadcountPorDimensao($contratosHeadcountAtualMig, $fim, $campoQuadro),
                'turnover' => RhIndicadoresService::turnoverPorDimensaoPeriodo($contratosMig, $campoQuadro, $inicio, $fim, $excluirDemissaoIdsComFiltros, $contratosVigenciaMig),
            ];
        }

        return [
            'periodo' => ['inicio' => $inicio, 'fim' => $fim],
            'headcount' => [
                'atual' => $headcountAtualVigente,
                'comparativo' => $headcountFimComp,
                'variacao_absoluta' => $headcountAtualVigente - $headcountFimComp,
                'variacao_percentual' => $this->variacaoPercentual($headcountAtualVigente, $headcountFimComp),
            ],
            'headcount_por_empresa' => $headcountPorEmpresa,
            'vagas' => $vagas,
            'admissoes' => [
                'periodo' => count($admissoesContratos),
                'comparativo' => count($admissoesComp),
                'variacao_absoluta' => count($admissoesContratos) - count($admissoesComp),
                'variacao_percentual' => $this->variacaoPercentual(count($admissoesContratos), count($admissoesComp)),
            ],
            'desligamentos' => [
                'periodo' => count($desligamentos),
                'comparativo' => count($desligamentosComp),
                'variacao_absoluta' => count($desligamentos) - count($desligamentosComp),
                'variacao_percentual' => $this->variacaoPercentual(count($desligamentos), count($desligamentosComp)),
            ],
            'desligamentos_por_empresa' => $desligamentosPorEmpresa,
            'desligamentos_por_motivo' => $desligamentosPorMotivo,
            'turnover' => [
                'card' => $turnoverCard,
                'geral_percentual' => $turnoverGeral,
                'ativos_periodo' => $ativosPeriodo,
                'headcount_inicio' => $headcountInicio,
                'headcount_fim' => $headcountFim,
                'comparativo' => [
                    'percentual' => $turnoverGeralComp,
                    'ativos_periodo' => $ativosPeriodoComp,
                    'desligamentos' => count($desligamentosComp),
                    'variacao_pontos_percentuais' => round($turnoverGeral - $turnoverGeralComp, 1),
                ],
                'voluntario' => [
                    'percentual' => $turnoverVoluntario,
                    'eventos' => $voluntarios,
                    'participacao_desligamentos' => $this->participacaoDesligamentos($voluntarios, count($desligamentos)),
                ],
                'involuntario' => [
                    'percentual' => $turnoverInvoluntario,
                    'eventos' => $involuntarios,
                    'participacao_desligamentos' => $this->participacaoDesligamentos($involuntarios, count($desligamentos)),
                ],
                'outros' => [
                    'eventos' => $outros,
                    'participacao_desligamentos' => $this->participacaoDesligamentos($outros, count($desligamentos)),
                ],
                'genero' => $this->montarTurnoverPorSexo($contratos, $inicio, $fim, $compInicio, $compFim, $excluirDemissaoIdsComFiltros, $contratosConsolidado),
                'faixa_etaria' => $this->faixaEtariaDesligamentos($desligamentos),
                'por_empresa' => $turnoverPorEmpresa,
                'por_setor' => $turnoverPorSetor,
            ],
            'evolucao_mensal' => [
                'atual' => $serieMensal['atual'],
                'comparativo' => $serieMensal['comparativo'],
            ],
            'comparativo' => [
                'periodo' => ['inicio' => $compInicio, 'fim' => $compFim],
                'headcount' => $headcountFimComp,
                'admissoes' => count($admissoesComp),
                'desligamentos' => count($desligamentosComp),
                'ativos_periodo' => $ativosPeriodoComp,
                'turnover_percentual' => $turnoverGeralComp,
            ],
            'turnover_precoce' => $turnoverPrecoce,
            'motivos_rescisao' => RhIndicadoresService::motivosRescisao($desligamentosMig),
            'permanencia' => RhIndicadoresService::tempoPermanencia($contratosHeadcountAtualMig, $fim),
            'turnover_acumulado_anual' => $turnoverAcumulado,
            'quadro_dimensoes' => $quadroDimensoes,
            'colaboradores_por_setor' => $this->montarDistribuicaoPorSetor($codigoEmpresa),
            'colaboradores_por_setor_comparativo' => $colaboradoresPorSetorComparativo,
            'transferencias' => [
                'continuas' => count($classificacao['continuas']),
                'recontratacoes' => count($classificacao['recontratacoes']),
            ],
            'recrutamento' => $this->montarRecrutamentoExecutivo($codigoEmpresa, $inicio, $fim),
            'entrevista_desligamento' => $this->montarEntrevistaDesligamentoExecutivo($inicio, $fim),
            'avaliacoes_desenvolvimento' => $this->montarAvaliacoesDesenvolvimentoExecutivo($inicio, $fim, $codigoEmpresa, $codigoSetor),
            'integracao_onboarding' => $this->montarIntegracaoExecutivo($inicio, $fim, $compInicio, $compFim, $codigoEmpresa, $codigoSetor, $gestorFiltroAtivo, $codigosSetorGestor),
            'banco_horas' => ['disponivel' => false],
            'horas_extras' => ['disponivel' => false],
            'ferias_programadas' => ['disponivel' => false],
            'ferias_a_vencer' => ['disponivel' => false],
        ];
    }

    /** Quantos desligamentos do período têm `motivo_rescisao_codigo` num dos códigos informados. */
    private function contarPorCodigosMotivo(array $desligamentos, array $codigos): int
    {
        $contagem = 0;
        foreach ($desligamentos as $contrato) {
            if (in_array((string)($contrato['motivo_rescisao_codigo'] ?? ''), $codigos, true)) {
                $contagem++;
            }
        }
        return $contagem;
    }

    /** Participação (%) de uma contagem sobre o total de desligamentos do período — só para a
     *  composição visual da rosca Voluntário×Involuntário×Outros (nunca confundir com a taxa de
     *  Turnover, que usa headcount como base). Sem desligamentos no período, 0.0 (a view decide
     *  omitir a rosca inteira nesse caso, nunca mostrar fatias falsas). */
    private function participacaoDesligamentos(int $eventos, int $totalDesligamentos): float
    {
        if ($totalDesligamentos <= 0) {
            return 0.0;
        }
        return round(($eventos / $totalDesligamentos) * 100, 1);
    }

    /**
     * codigo_empresa -> nome de exibição, a partir dos próprios contratos já carregados (mesma
     * fonte/convenção de PeopleAnalyticsRepository::opcoesFiltro(): coluna de texto `empresa` do
     * METADADOS — nunca a tabela local `empresas` do Recrutamento). Quando mais de um nome
     * aparece para o mesmo código (razão social alterada ao longo do histórico), fica com o maior
     * valor (string), mesmo critério de desempate do `MAX(empresa)` já usado em opcoesFiltro().
     * Código sem nenhum nome associado fica de fora do mapa — quem consome cai no fallback para o
     * próprio código, nunca um nome inventado.
     */
    /**
     * Headcount na data de referência ($fim) agrupado por uma dimensão organizacional (unidade/cargo/centro_custo) — mesma
     * regra de contagem do card Headcount Atual (RhIndicadoresService::headcountEm sobre a população consolidada), de modo
     * que a soma das barras = Headcount. Valor vazio vira "Não informado" (nunca descarta contrato). Ordem: maior primeiro.
     *
     * @return array<int,array{label:string,quantidade:int,percentual:float}>
     */
    private function montarHeadcountPorDimensao(array $contratos, DateTimeImmutable $fim, string $campo): array
    {
        $grupos = [];
        foreach ($contratos as $contrato) {
            $valor = trim((string)($contrato[$campo] ?? ''));
            $grupos[$valor !== '' ? $valor : RhIndicadoresService::NAO_INFORMADO][] = $contrato;
        }
        $contagem = [];
        foreach ($grupos as $label => $lista) {
            $quantidade = RhIndicadoresService::headcountEm($lista, $fim);
            if ($quantidade > 0) {
                $contagem[$label] = $quantidade;
            }
        }
        arsort($contagem);
        $total = array_sum($contagem);
        $resultado = [];
        foreach ($contagem as $label => $quantidade) {
            $resultado[] = ['label' => (string)$label, 'quantidade' => $quantidade, 'percentual' => $total > 0 ? round(($quantidade / $total) * 100, 1) : 0.0];
        }
        return $resultado;
    }

    private function mapaNomesEmpresa(array $contratos): array
    {
        $nomes = [];
        foreach ($contratos as $contrato) {
            $codigo = (string)($contrato['codigo_empresa'] ?? '');
            $nome = trim((string)($contrato['empresa'] ?? ''));
            if ($codigo === '' || $nome === '') {
                continue;
            }
            if (!isset($nomes[$codigo]) || $nome > $nomes[$codigo]) {
                $nomes[$codigo] = $nome;
            }
        }
        return $nomes;
    }

    /**
     * Headcount por Empresa: mesma unidade (CONTRATO) e MESMA data de referência ($fim, o fim do
     * período selecionado) do card "Headcount Atual" — nunca `RhIndicadoresService::distribuicao()`
     * aqui, porque ela avalia sempre em "hoje" (hardcoded), o que divergiria do card superior
     * sempre que o período selecionado não terminar hoje (ex.: filtro "Ano anterior"). A soma das
     * barras deste gráfico é idêntica ao valor do card Headcount Atual, EXCETO quando alguma
     * empresa de CODIGOS_EMPRESA_EXCLUIDOS_VISOES_POR_EMPRESA tem contratos ativos (Bloco 2,
     * 2026-10) — exclusão intencional só desta visualização, nunca do card.
     *
     * @return array Lista ordenada por quantidade desc: [['codigo' , 'label', 'quantidade'], ...]
     */
    private function montarHeadcountPorEmpresa(array $contratos, DateTimeImmutable $fim, array $nomesEmpresa): array
    {
        $porEmpresa = [];
        foreach ($contratos as $contrato) {
            $codigo = (string)($contrato['codigo_empresa'] ?? '');
            if (in_array($codigo, self::CODIGOS_EMPRESA_EXCLUIDOS_VISOES_POR_EMPRESA, true)) {
                continue;
            }
            $chave = $codigo !== '' ? $codigo : RhIndicadoresService::NAO_INFORMADO;
            $porEmpresa[$chave][] = $contrato;
        }

        $resultado = [];
        foreach ($porEmpresa as $codigo => $contratosDaEmpresa) {
            $resultado[] = [
                'codigo' => $codigo,
                'label' => $nomesEmpresa[$codigo] ?? $codigo,
                'quantidade' => RhIndicadoresService::headcountEm($contratosDaEmpresa, $fim),
            ];
        }

        usort($resultado, static fn(array $a, array $b): int => $b['quantidade'] <=> $a['quantidade']);
        return $resultado;
    }

    private function montarTurnoverPorSexo(
        array $contratos,
        DateTimeImmutable $inicio,
        DateTimeImmutable $fim,
        DateTimeImmutable $compInicio,
        DateTimeImmutable $compFim,
        ?array $excluirDemissaoIds = null,
        ?array $contratosParaAtivos = null
    ): array {
        $porSexo = $this->indexarPorLabel(RhIndicadoresService::turnoverPorDimensaoPeriodo($contratos, 'sexo', $inicio, $fim, $excluirDemissaoIds, $contratosParaAtivos));
        $porSexoComp = $this->indexarPorLabel(RhIndicadoresService::turnoverPorDimensaoPeriodo($contratos, 'sexo', $compInicio, $compFim, $excluirDemissaoIds, $contratosParaAtivos));

        $grupoVazio = static fn(string $label): array => [
            'label' => $label, 'desligamentos' => 0, 'ativos_periodo' => 0, 'taxa' => 0.0,
        ];
        $montarGrupo = static function (string $chave) use ($porSexo, $porSexoComp, $grupoVazio): array {
            $atual = $porSexo[$chave] ?? $grupoVazio($chave);
            $atual['comparativo_taxa'] = $porSexoComp[$chave]['taxa'] ?? null;
            return $atual;
        };

        return [
            'disponivel' => true,
            'masculino' => $montarGrupo('M'),
            'feminino' => $montarGrupo('F'),
            'nao_informado' => isset($porSexo[RhIndicadoresService::NAO_INFORMADO]) ? $montarGrupo(RhIndicadoresService::NAO_INFORMADO) : null,
        ];
    }

    /** @return array<string,array> Grupos de turnoverPorDimensaoPeriodo() indexados por label. */
    private function indexarPorLabel(array $grupos): array
    {
        $porLabel = [];
        foreach ($grupos as $grupo) {
            $porLabel[$grupo['label']] = $grupo;
        }
        return $porLabel;
    }

    /** Variação percentual relativa entre um valor atual e um valor comparativo; null sem base (evita divisão por zero). */
    private function variacaoPercentual(float $atual, float $comparativo): ?float
    {
        if ($comparativo <= 0) {
            return null;
        }
        return round((($atual - $comparativo) / $comparativo) * 100, 1);
    }


    /**
     * Remove de `$contratos` qualquer registro cujo `identificador` esteja em `$idsExcluir` — usa
     * o mesmo `identificador` que MetadadosMovimentacaoService devolve em seus pares
     * classificados. `$idsExcluir` vazio devolve `$contratos` sem nenhuma cópia/alocação extra.
     */
    private function filtrarPorIdentificadoresExcluidos(array $contratos, array $idsExcluir): array
    {
        // Regra única em MetadadosMovimentacaoService (compartilhada com Indicadores de RH desde 2026-12).
        return MetadadosMovimentacaoService::filtrarPorIdentificadoresExcluidos($contratos, $idsExcluir);
    }


    /**
     * Dos pares do Cenário A (transferência contínua), só devolve a origem para exclusão quando o
     * SUCESSOR (destino) também está presente no MESMO escopo de `$contratos` — a classificação
     * em si é sempre global (buscarContratosParaMovimentacao()), mas a decisão de excluir depende
     * do que está realmente em jogo na consulta atual (ver comentário em montarPainel()).
     */
    /**
     * População para o Headcount em uma DATA: parte da cópia com vigência analítica e remove o contrato de ORIGEM dos
     * pares de transferência contínua cuja data é desconhecida (sem data não há corte de dia; o destino já tem a
     * admissão original). Só remove quando origem E destino estão no escopo atual. Nunca muta os contratos.
     */
    private function contratosParaHeadcount(array $contratosVigenciaAnalitica, array $paresContinuas): array
    {
        // Regra única em MetadadosMovimentacaoService (compartilhada com Indicadores de RH desde 2026-12).
        return MetadadosMovimentacaoService::contratosParaHeadcount($contratosVigenciaAnalitica, $paresContinuas);
    }

    private function origemContinuaParaExcluir(array $contratos, array $paresContinuas): array
    {
        // Regra única em MetadadosMovimentacaoService (compartilhada com Indicadores de RH desde 2026-12).
        return MetadadosMovimentacaoService::origemContinuaParaExcluir($contratos, $paresContinuas);
    }

    /**
     * codigo_setor -> nome oficial, a partir do catálogo local `setores` (mesma fonte de
     * PeopleAnalyticsRepository::opcoesFiltro(), reaproveitada aqui — nenhuma query nova).
     */
    private function mapaNomesSetor(): array
    {
        $nomes = [];
        foreach ($this->repository->opcoesFiltro()['setores'] as $setor) {
            $codigo = (string)($setor['codigo_setor'] ?? '');
            if ($codigo === '') {
                continue;
            }
            $nomes[$codigo] = (string)($setor['nome'] ?? $codigo);
        }
        return $nomes;
    }

    /**
     * Turnover por Setor — nova fórmula (RhIndicadoresService::turnoverPorDimensaoPeriodo()), nome
     * oficial resolvido pelo catálogo local `setores`. Sem codigo_setor cai em "Setor não
     * informado" — nunca inferido de outra fonte (mesma convenção de Colaboradores por Setor).
     *
     * @param string[]|null $excluirDemissaoIds "Saída por transferência" (Cenário B) nunca entra
     *        no numerador, em nenhum Setor.
     * @param array|null $contratosParaAtivos Vigência analítica (Cenário A) para ativos_periodo —
     *        ver MetadadosMovimentacaoService::aplicarVigenciaAnalitica().
     */
    private function montarTurnoverPorSetor(array $contratos, DateTimeImmutable $inicio, DateTimeImmutable $fim, array $nomesSetor, ?array $excluirDemissaoIds = null, ?array $contratosParaAtivos = null): array
    {
        $resultado = [];
        foreach (RhIndicadoresService::turnoverPorDimensaoPeriodo($contratos, 'codigo_setor', $inicio, $fim, $excluirDemissaoIds, $contratosParaAtivos) as $linha) {
            $codigo = (string)$linha['label'];
            $semCodigo = $codigo === RhIndicadoresService::NAO_INFORMADO;
            $resultado[] = [
                'codigo' => $semCodigo ? '' : $codigo,
                'label' => $semCodigo ? 'Setor não informado' : ($nomesSetor[$codigo] ?? $codigo),
                'desligamentos' => $linha['desligamentos'],
                'ativos_periodo' => $linha['ativos_periodo'],
                'taxa' => $linha['taxa'],
            ];
        }
        return $resultado;
    }

    /**
     * Colaboradores por Setor comparativo (barras duplas): para cada Setor, quantos contratos
     * estiveram ATIVOS EM ALGUM MOMENTO do período selecionado × do período comparativo — nunca a
     * fotografia de "agora" usada por montarDistribuicaoPorSetor()/colaboradores_por_setor (esse
     * card permanece intocado). "Setor não informado" nunca é omitido.
     */
    private function montarColaboradoresPorSetorComparativo(
        array $contratos,
        DateTimeImmutable $inicio,
        DateTimeImmutable $fim,
        DateTimeImmutable $compInicio,
        DateTimeImmutable $compFim,
        array $nomesSetor
    ): array {
        $porAtual = $this->indexarPorLabel(RhIndicadoresService::turnoverPorDimensaoPeriodo($contratos, 'codigo_setor', $inicio, $fim));
        $porComp = $this->indexarPorLabel(RhIndicadoresService::turnoverPorDimensaoPeriodo($contratos, 'codigo_setor', $compInicio, $compFim));

        $codigos = array_unique(array_merge(array_keys($porAtual), array_keys($porComp)));
        $resultado = [];
        foreach ($codigos as $codigo) {
            $semCodigo = $codigo === RhIndicadoresService::NAO_INFORMADO;
            $atual = (int)($porAtual[$codigo]['ativos_periodo'] ?? 0);
            $comparativo = (int)($porComp[$codigo]['ativos_periodo'] ?? 0);
            if ($atual === 0 && $comparativo === 0) {
                continue;
            }
            $resultado[] = [
                'codigo' => $semCodigo ? '' : $codigo,
                'label' => $semCodigo ? 'Setor não informado' : ($nomesSetor[$codigo] ?? $codigo),
                'atual' => $atual,
                'comparativo' => $comparativo,
            ];
        }

        usort($resultado, static fn(array $a, array $b): int => $b['atual'] <=> $a['atual']);
        return $resultado;
    }

    /**
     * Turnover por Empresa e Desligamentos por Empresa a partir de UMA ÚNICA chamada a
     * RhIndicadoresService::turnoverPorDimensaoPeriodo() (nova fórmula oficial: desligados do
     * período / ativos do período, cada Empresa com sua própria população) — nenhuma fórmula
     * reimplementada aqui. O código de Empresa (label bruto de turnoverPorDimensaoPeriodo) é
     * traduzido para o nome de exibição pelo mesmo mapa usado em Headcount por Empresa.
     *
     * Ordem: Turnover por Empresa segue a MESMA ordem (por quantidade de Headcount, maior primeiro)
     * do gráfico de Headcount por Empresa — permite comparar as duas barras lado a lado sem
     * reordenar mentalmente. Desligamentos por Empresa tem ranking próprio, por número de eventos.
     *
     * @param string[]|null $excluirDemissaoIds "Saída por transferência" (Cenário B) nunca entra
     *        no numerador nem no ranking de Desligamentos por Empresa.
     * @param array|null $contratosParaAtivos Vigência analítica (Cenário A) para ativos_periodo —
     *        ver MetadadosMovimentacaoService::aplicarVigenciaAnalitica().
     * @return array{0: array, 1: array} [turnoverPorEmpresa, desligamentosPorEmpresa]
     */
    private function montarTurnoverEDesligamentosPorEmpresa(
        array $contratos,
        DateTimeImmutable $inicio,
        DateTimeImmutable $fim,
        array $nomesEmpresa,
        array $headcountPorEmpresa,
        ?array $excluirDemissaoIds = null,
        ?array $contratosParaAtivos = null
    ): array {
        $porDimensao = RhIndicadoresService::turnoverPorDimensaoPeriodo($contratos, 'codigo_empresa', $inicio, $fim, $excluirDemissaoIds, $contratosParaAtivos);

        $porCodigo = [];
        foreach ($porDimensao as $linha) {
            $codigo = $linha['label'];
            // Bloco 2 (2026-10): mesma exclusão de montarHeadcountPorEmpresa() — só estas 2 visões
            // ("Turnover por Empresa"/"Desligamentos por Empresa"), nunca o Turnover Geral.
            if (in_array($codigo, self::CODIGOS_EMPRESA_EXCLUIDOS_VISOES_POR_EMPRESA, true)) {
                continue;
            }
            $porCodigo[$codigo] = [
                'codigo' => $codigo,
                'label' => $nomesEmpresa[$codigo] ?? $codigo,
                'taxa' => $linha['taxa'],
                'desligamentos' => $linha['desligamentos'],
                'ativos_periodo' => $linha['ativos_periodo'],
            ];
        }

        // Segue a ordem de Headcount por Empresa quando o código existe nos dois (caso normal);
        // qualquer código que só aparece em turnoverPorDimensaoPeriodo (nunca deveria acontecer,
        // mesma base de $contratos) entra no final, sem perder o dado.
        $turnoverPorEmpresa = [];
        foreach ($headcountPorEmpresa as $item) {
            if (isset($porCodigo[$item['codigo']])) {
                $turnoverPorEmpresa[] = $porCodigo[$item['codigo']];
                unset($porCodigo[$item['codigo']]);
            }
        }
        foreach ($porCodigo as $restante) {
            $turnoverPorEmpresa[] = $restante;
        }

        $desligamentosPorEmpresa = $turnoverPorEmpresa;
        usort($desligamentosPorEmpresa, static fn(array $a, array $b): int => $b['desligamentos'] <=> $a['desligamentos']);

        return [$turnoverPorEmpresa, $desligamentosPorEmpresa];
    }

    /**
     * Vagas Abertas/Fechadas com a Empresa (quando filtrada) traduzida de codigo_empresa oficial
     * para o id local via EmpresaMetadadosRepository. Regra: filtro solicitado mas não resolvido
     * (código oficial sem par em `empresas.codigo_empresa`) NUNCA vira "sem filtro" — mostrar o
     * total geral nesse caso ampliaria silenciosamente o universo de um filtro que o usuário pediu
     * explicitamente. `empresa_sem_correspondencia` distingue esse caso de "sem filtro selecionado"
     * (ambos os contadores zerados) e de "filtro resolvido normalmente".
     */
    private function montarVagas(?string $codigoEmpresa, DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        if ($codigoEmpresa === null || $codigoEmpresa === '') {
            $vagasAbertas = $this->recrutamentoRepository->contarSolicitacoesAbertas(null);
            $vagasFechadas = $this->recrutamentoRepository->contarSolicitacoesFechadas($inicio, $fim, null);
            return [
                'abertas' => (int)($vagasAbertas['total'] ?? 0),
                'fechadas_no_periodo' => (int)($vagasFechadas['total'] ?? 0),
                'empresa_sem_correspondencia' => false,
            ] + $this->recrutamentoRepository->resumirAnunciosEPosicoes(null);
        }

        $empresaLocalId = (new EmpresaMetadadosRepository())->findIdByCodigo($codigoEmpresa);
        if ($empresaLocalId === null) {
            return ['abertas' => 0, 'fechadas_no_periodo' => 0, 'empresa_sem_correspondencia' => true, 'anuncios_ativos' => 0, 'anuncios_manuais' => 0, 'posicoes_solicitadas' => 0, 'solicitacoes_com_anuncio' => 0, 'aguardando_publicacao' => 0, 'por_cargo' => []];
        }

        $vagasAbertas = $this->recrutamentoRepository->contarSolicitacoesAbertas($empresaLocalId);
        $vagasFechadas = $this->recrutamentoRepository->contarSolicitacoesFechadas($inicio, $fim, $empresaLocalId);
        return [
            'abertas' => (int)($vagasAbertas['total'] ?? 0),
            'fechadas_no_periodo' => (int)($vagasFechadas['total'] ?? 0),
            'empresa_sem_correspondencia' => false,
        ] + $this->recrutamentoRepository->resumirAnunciosEPosicoes($empresaLocalId);
    }


    /**
     * Recrutamento e Seleção — visão executiva (Etapa 3, 2026-09). Reaproveita INTEGRALMENTE
     * RecrutamentoIndicadoresService::montarPainel() (mesma coorte, Funil, Tempo por Etapa e
     * Vagas do Dashboard de Recrutamento) — nenhum cálculo paralelo. Só Empresa e período se
     * aplicam aqui (mesma tradução codigo_empresa → id local de montarVagas() acima); Setor/Sexo/
     * Motivo não têm relação segura com Recrutamento e não são aplicados (§9 da Etapa 3: "não
     * aplicar silenciosamente um filtro impossível"). "Nota média da avaliação de experiência"
     * fica de fora (§11: refere-se à futura Avaliação 45/90 dias, ainda não implementada).
     */
    private function montarRecrutamentoExecutivo(?string $codigoEmpresa, DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        $empresaLocalId = null;
        if ($codigoEmpresa !== null && $codigoEmpresa !== '') {
            $empresaLocalId = (new EmpresaMetadadosRepository())->findIdByCodigo($codigoEmpresa);
            if ($empresaLocalId === null) {
                return ['disponivel' => false, 'empresa_sem_correspondencia' => true];
            }
        }

        $painelRecrutamento = $this->recrutamentoIndicadoresService->montarPainel(
            ['empresa_id' => $empresaLocalId, 'vaga_id' => null],
            $inicio,
            $fim
        );
        $funil = $painelRecrutamento['funil'];
        $admitidos = $funil !== [] ? (int)end($funil)['quantidade'] : 0;

        return [
            'disponivel' => true,
            'empresa_sem_correspondencia' => false,
            'vagas' => $painelRecrutamento['vagas'],
            'candidatos_cohort' => $painelRecrutamento['total_candidaturas_cohort'],
            'admitidos' => $admitidos,
            'tempo_contratacao' => $painelRecrutamento['tempo_contratacao'],
            'funil' => $funil,
            'tempo_por_etapa' => $painelRecrutamento['tempo_por_etapa'],
        ];
    }

    /**
     * Entrevistas de Desligamento — visão executiva (Etapa 3, 2026-09). Reaproveita INTEGRALMENTE
     * DashboardEntrevistaDesligamentoService::montarPainel() — mesmas duas populações (desligamentos
     * oficiais x entrevistas respondidas), mesmo eNPS, mesmos "motivos DECLARADOS na entrevista"
     * (nunca confundir com `desligamentos_por_motivo`, que é o motivo FORMAL do RHCONTRATOS — ver
     * §16 da Etapa 3). Só o período do People Analytics se aplica: a "Unidade" deste dashboard é
     * empresa+unidade física (mais fina que o codigo_empresa do filtro global de Empresa), sem
     * correspondência segura 1:1 — nunca forçada (§9); fica sempre "consolidado, todas as unidades".
     */
    private function montarEntrevistaDesligamentoExecutivo(DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        $painelEntrevista = $this->entrevistaDesligamentoService->montarPainel([
            'inicio' => $inicio,
            'fim' => $fim,
            'unidade' => null,
            'codigo_cargo' => '',
        ]);

        return [
            'executivo' => $painelEntrevista['executivo'],
            'motivos' => $painelEntrevista['motivos'],
        ];
    }

    /**
     * Desligamentos no período: cada CONTRATO encerrado é um evento real e distinto (não
     * deduplicado por pessoa) — uma pessoa com duas rescisões reais no mesmo período (readmissão
     * seguida de novo desligamento) representa dois eventos de desligamento genuínos, não um
     * "double count" a ser evitado. Mesma convenção de RhIndicadoresService::desligamentosNoPeriodo().
     *
     * @return array Contratos desligados no período (usados também na faixa etária).
     */
    private function desligamentosNoPeriodo(array $contratos, DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        $resultado = [];
        foreach ($contratos as $contrato) {
            $demissao = $this->parseData($contrato['demissao'] ?? null);
            if ($demissao !== null && $demissao >= $inicio && $demissao <= $fim) {
                $resultado[] = $contrato;
            }
        }
        return $resultado;
    }

    /**
     * Distribuição de idade (na data do desligamento) dos desligamentos do período, nas 5 faixas
     * já usadas pelo dashboard legado. Contratos sem `nascimento` ou `demissao` válidos ficam de
     * fora da distribuição (nunca classificados às cegas). `null` quando não há nenhum
     * desligamento classificável — "Dados insuficientes", nunca 0% em todas as faixas.
     */
    private function faixaEtariaDesligamentos(array $desligamentos): ?array
    {
        $contagem = [];
        foreach (self::FAIXAS_ETARIAS as $faixa) {
            $contagem[$faixa['label']] = 0;
        }

        $total = 0;
        foreach ($desligamentos as $contrato) {
            $nascimento = $this->parseData($contrato['nascimento'] ?? null);
            $demissao = $this->parseData($contrato['demissao'] ?? null);
            if ($nascimento === null || $demissao === null) {
                continue;
            }
            $idade = (int)$nascimento->diff($demissao)->y;
            $contagem[$this->rotuloFaixaEtaria($idade)]++;
            $total++;
        }

        if ($total === 0) {
            return null;
        }

        $resultado = [];
        foreach (self::FAIXAS_ETARIAS as $faixa) {
            $qtd = $contagem[$faixa['label']];
            $resultado[] = [
                'label' => $faixa['label'],
                'quantidade' => $qtd,
                'percentual' => round(($qtd / $total) * 100, 1),
            ];
        }
        return ['faixas' => $resultado, 'amostra' => $total];
    }

    private function rotuloFaixaEtaria(int $idade): string
    {
        foreach (self::FAIXAS_ETARIAS as $faixa) {
            if ($faixa['max'] === null || $idade <= $faixa['max']) {
                return $faixa['label'];
            }
        }
        return self::FAIXAS_ETARIAS[count(self::FAIXAS_ETARIAS) - 1]['label'];
    }

    /**
     * Avaliações e Desenvolvimento — visão executiva (Etapa 9, 2026-09). Reaproveita
     * `PeopleAnalyticsAvaliacoesRepository` (agregações dedicadas, snapshot-based, sem N+1) sobre
     * Avaliação de Experiência (45/90), Avaliação de Desempenho, Feedback e PDI — incluindo a
     * "Cobertura de Desenvolvimento" (documentos elegíveis que JÁ geraram PDI via `pdi_origens`,
     * nunca uma taxa inventada sobre a população toda). Empresa/Setor filtram pelo snapshot
     * gravado em cada tabela; Setor do PDI usa `colaboradores_metadados` (único domínio sem
     * snapshot de Setor — ver repositório). Nenhuma regra de negócio dos módulos de origem é
     * recalculada aqui (status/parecer/resultado já vêm prontos).
     */
    private function montarAvaliacoesDesenvolvimentoExecutivo(
        DateTimeImmutable $inicio,
        DateTimeImmutable $fim,
        ?string $codigoEmpresa,
        ?string $codigoSetor
    ): array {
        $hoje = DateHelper::hojeOperacional();
        $r = $this->avaliacoesRepository;

        $coberturaExperiencia = $r->coberturaExperiencia($inicio, $fim, $codigoEmpresa, $codigoSetor);
        $coberturaFeedback = $r->coberturaFeedback($inicio, $fim, $codigoEmpresa, $codigoSetor);
        $coberturaDesempenho = $r->coberturaDesempenho($inicio, $fim, $codigoEmpresa, $codigoSetor);
        $elegiveisTotal = $coberturaExperiencia['elegiveis'] + $coberturaFeedback['elegiveis'] + $coberturaDesempenho['elegiveis'];
        $vinculadosTotal = $coberturaExperiencia['vinculados'] + $coberturaFeedback['vinculados'] + $coberturaDesempenho['vinculados'];

        return [
            'experiencia' => array_merge(
                ['realizadas_por_tipo' => $r->experienciaRealizadasPorTipo($inicio, $fim, $codigoEmpresa, $codigoSetor)],
                $r->experienciaSituacaoAtual($hoje, $codigoEmpresa, $codigoSetor),
                ['pareceres' => $r->experienciaPareceres($inicio, $fim, $codigoEmpresa, $codigoSetor)]
            ),
            'desempenho' => array_merge(
                $r->desempenhoResumo($inicio, $fim, $codigoEmpresa, $codigoSetor),
                ['resultados' => $r->desempenhoResultados($inicio, $fim, $codigoEmpresa, $codigoSetor)]
            ),
            'feedback' => array_merge(
                $r->feedbackResumo($inicio, $fim, $codigoEmpresa, $codigoSetor),
                ['valores_desenvolvimento_necessario' => $r->feedbackValoresDesenvolvimentoNecessario($inicio, $fim, $codigoEmpresa, $codigoSetor)]
            ),
            'pdi' => array_merge(
                $r->pdiSituacaoAtual($codigoEmpresa, $codigoSetor),
                [
                    'concluidos_periodo' => $r->pdiConcluidosPeriodo($inicio, $fim, $codigoEmpresa, $codigoSetor),
                    'vinculos_origem' => $r->pdiVinculosOrigem($codigoEmpresa, $codigoSetor),
                ]
            ),
            'cobertura_desenvolvimento' => [
                'experiencia' => $coberturaExperiencia,
                'feedback' => $coberturaFeedback,
                'desempenho' => $coberturaDesempenho,
                'total' => [
                    'elegiveis' => $elegiveisTotal,
                    'vinculados' => $vinculadosTotal,
                    'percentual' => $elegiveisTotal === 0 ? null : round(($vinculadosTotal / $elegiveisTotal) * 100, 1),
                ],
            ],
        ];
    }

    /**
     * Integração/Onboarding + NPS — visão executiva (Etapa 9, 2026-09). Reaproveita INTEGRALMENTE
     * `DashboardIntegracaoService::montarPainel()` (mesma fórmula de NPS de
     * `PesquisaIntegracaoResultadosService::calcularNps()`, nenhuma reimplementação) — chamado uma
     * vez para o período atual e uma vez para o comparativo, só para o NPS em PONTOS (nunca
     * variação percentual — §27 da Etapa 9: "+12 pontos", não "+35%"). Sem filtro de Unidade (fora
     * do escopo desta tela — ver §22/§40). Gestor (Bloco 7, 2026-10): aplicado aqui porque este
     * bloco já passa `codigo_setor` para `DashboardIntegracaoService`, que já sabe tratar o filtro
     * com segurança (mesmo mecanismo do Dashboard de Integração) — nenhuma lógica nova aqui.
     */
    private function montarIntegracaoExecutivo(
        DateTimeImmutable $inicio,
        DateTimeImmutable $fim,
        DateTimeImmutable $compInicio,
        DateTimeImmutable $compFim,
        ?string $codigoEmpresa,
        ?string $codigoSetor,
        bool $gestorFiltroAtivo = false,
        array $codigosSetorGestor = []
    ): array {
        $filtrosBase = [
            'codigo_empresa' => $codigoEmpresa ?? '',
            'codigo_unidade' => '',
            'codigo_setor' => $codigoSetor ?? '',
            'gestor_filtro_ativo' => $gestorFiltroAtivo,
            'codigos_setor_gestor' => $codigosSetorGestor,
        ];
        $painelAtual = $this->integracaoService->montarPainel(array_merge($filtrosBase, [
            'inicio' => $inicio->format('Y-m-d'),
            'fim' => $fim->format('Y-m-d'),
        ]));
        $painelComp = $this->integracaoService->montarPainel(array_merge($filtrosBase, [
            'inicio' => $compInicio->format('Y-m-d'),
            'fim' => $compFim->format('Y-m-d'),
        ]));

        $npsAtual = $painelAtual['nps']['nps'];
        $npsComp = $painelComp['nps']['nps'];

        return [
            // Bloco 3 (2026-10, pedido do RH): "Integrações realizadas" (fonte oficial
            // colaboradores.integracao_status) é um KPI DISTINTO de "amostra" (pesquisas
            // respondidas) — nunca usar um como substituto do outro na view.
            'integracoes_realizadas' => $painelAtual['integracoes_realizadas'],
            'amostra' => $painelAtual['total_respostas'],
            'nps' => [
                'valor' => $npsAtual,
                'promotores' => $painelAtual['nps']['promotores'],
                'neutros' => $painelAtual['nps']['neutros'],
                'detratores' => $painelAtual['nps']['detratores'],
                'comparativo' => $npsComp,
                'variacao_pontos' => ($npsAtual !== null && $npsComp !== null) ? round($npsAtual - $npsComp, 1) : null,
            ],
            'satisfacao_geral' => $painelAtual['satisfacao_geral'],
            'fluxo_individual' => $painelAtual['fluxo_individual'],
            'mensal' => $painelAtual['mensal'],
        ];
    }

    private function montarDistribuicaoPorSetor(?string $codigoEmpresa): array
    {
        $linhas = $this->repository->distribuicaoAtivosPorSetor([
            'codigo_empresa' => $codigoEmpresa,
        ]);

        $comSetor = [];
        $semSetor = 0;
        foreach ($linhas as $linha) {
            $codigo = $linha['codigo_setor'] ?? null;
            $contratos = (int)($linha['contratos'] ?? 0);
            if ($codigo === null || $codigo === '') {
                $semSetor += $contratos;
                continue;
            }
            $comSetor[] = [
                'label' => (string)($linha['nome_oficial'] ?? $codigo),
                'quantidade' => $contratos,
            ];
        }

        usort($comSetor, static fn(array $a, array $b): int => $b['quantidade'] <=> $a['quantidade']);

        if ($semSetor > 0) {
            $comSetor[] = ['label' => 'Setor não informado', 'quantidade' => $semSetor];
        }

        return $comSetor;
    }

    private function parseData(?string $valor): ?DateTimeImmutable
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($valor);
        } catch (Throwable) {
            return null;
        }
    }


    // -----------------------------------------------------------------------------------------
    // Listagem de Colaboradores (correção de 2026-09) — operacional, não analítica: traz nome e
    // outros dados identificáveis (nunca salário/CPF/dados bancários — ver
    // ColaboradorMetadadosConsultaRepository::paginateExecutivo()/listarExecutivo()). Responde
    // aos MESMOS filtros do topo do dashboard (empresa/setor); população padrão = vigentes
    // (ativo=1, não ausente). Sem interatividade por clique nesta rodada.
    // -----------------------------------------------------------------------------------------

    /**
     * @param array $filtros Chaves aceitas: codigo_empresa, codigo_setor, sexo, motivo_categoria
     *              (só some efeito com contexto_lista='desligados'), contexto_lista
     *              ('ativos'|'desligados'|'admitidos', padrão 'ativos'), mes_evento ('YYYY-MM',
     *              opcional — Etapa 2, restringe o evento a um mês específico dentro do período).
     * @return array{items:array,total:int,page:int,per_page:int,pages:int}
     */
    public function listarColaboradores(array $filtros, DateTimeImmutable $inicio, DateTimeImmutable $fim, int $page, int $perPage): array
    {
        $pagina = $this->consultaRepository->paginateExecutivo($this->mapearFiltrosListagem($filtros, $inicio, $fim), $page, $perPage);
        $pagina['items'] = $this->enriquecerListagemColaboradores($pagina['items']);
        return $pagina;
    }

    /** Mesma população de listarColaboradores(), sem paginação — só para exportação CSV. */
    public function exportarColaboradoresCsv(array $filtros, DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        $linhas = $this->consultaRepository->listarExecutivo($this->mapearFiltrosListagem($filtros, $inicio, $fim));
        return $this->enriquecerListagemColaboradores($linhas);
    }

    /**
     * Traduz os filtros do topo/interativos do People Analytics para as chaves que
     * ColaboradorMetadadosConsultaRepository entende — `empresa` dela é `codigo_empresa` aqui
     * (mesmo nome de coluna, evita ambiguidade com o texto `empresa` do METADADOS).
     *
     * Modo 'ativos' (padrão, população = vigentes hoje) preserva 100% o comportamento anterior a
     * Etapa 2. Modos 'desligados'/'admitidos' (Etapa 2 — People Analytics interativo, correção de
     * 2026-09) trocam para população por EVENTO (admissao/demissao dentro do período, ou de
     * `mes_evento` quando informado) — nunca pelo status atual do contrato (`ativo`), e sempre
     * excluindo os identificadores já classificados como transferência interempresa pela MESMA
     * MetadadosMovimentacaoService::classificarMovimentacoes() usada em montarPainel(), para a
     * listagem nunca mostrar como "admitido"/"desligado" um evento que os KPIs já tratam como
     * movimentação interna.
     */
    private function mapearFiltrosListagem(array $filtros, DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        $mapeado = [];
        if (!empty($filtros['codigo_empresa'])) {
            $mapeado['empresa'] = $filtros['codigo_empresa'];
        }
        if (!empty($filtros['codigo_setor'])) {
            $mapeado['codigo_setor'] = $filtros['codigo_setor'];
        }
        $sexo = trim((string)($filtros['sexo'] ?? ''));
        if ($sexo !== '') {
            $mapeado['sexo'] = $sexo;
        }

        $contexto = (string)($filtros['contexto_lista'] ?? 'ativos');
        if (!in_array($contexto, ['ativos', 'desligados', 'admitidos'], true)) {
            $contexto = 'ativos';
        }

        if ($contexto === 'ativos') {
            $mapeado['situacao'] = 'ativos';
            return $mapeado;
        }

        [$eventoInicio, $eventoFim] = $this->resolverJanelaEvento($filtros, $inicio, $fim);
        $mapeado['evento_campo'] = $contexto === 'desligados' ? 'demissao' : 'admissao';
        $mapeado['evento_inicio'] = $eventoInicio->format('Y-m-d');
        $mapeado['evento_fim'] = $eventoFim->format('Y-m-d');

        $classificacao = MetadadosMovimentacaoService::classificarMovimentacoes($this->repository->buscarContratosParaMovimentacao());
        $excluirIdentificadores = $contexto === 'desligados'
            ? $classificacao['excluir_demissao_ids']
            : array_values(array_unique(array_merge($classificacao['excluir_admissao_ids'], $classificacao['origem_continua_ids'])));

        // Motivo (categoria) só faz sentido em contexto 'desligados' — reaproveita
        // TurnoverDashboardService::categoriaDoMotivo(), nunca reimplementa a classificação.
        $motivoCategoria = $contexto === 'desligados' ? trim((string)($filtros['motivo_categoria'] ?? '')) : '';
        if ($motivoCategoria !== '') {
            foreach ($this->repository->buscarContratos(['codigo_empresa' => $filtros['codigo_empresa'] ?? null]) as $contratoMotivo) {
                if (empty($contratoMotivo['demissao'])) {
                    continue;
                }
                if (TurnoverDashboardService::categoriaDoMotivo($contratoMotivo['motivo_rescisao_codigo'] ?? null) !== $motivoCategoria) {
                    $excluirIdentificadores[] = (string)($contratoMotivo['identificador'] ?? '');
                }
            }
        }

        $mapeado['excluir_identificadores'] = array_values(array_unique($excluirIdentificadores));
        return $mapeado;
    }

    /**
     * Janela de datas do evento (admissão/demissão) da listagem contextual: o período selecionado
     * inteiro por padrão, ou só `mes_evento` ('YYYY-MM') quando o clique veio de um mês específico
     * do gráfico Admissões×Desligamentos (§18/§19 da correção de 2026-09) — nunca altera o período
     * GLOBAL do dashboard, só o recorte desta listagem. `mes_evento` fora do período selecionado ou
     * mal formado é ignorado (cai no período inteiro), nunca lançado como erro para o usuário.
     *
     * @return array{0:DateTimeImmutable,1:DateTimeImmutable}
     */
    private function resolverJanelaEvento(array $filtros, DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        $mesEvento = trim((string)($filtros['mes_evento'] ?? ''));
        if ($mesEvento === '' || !preg_match('/^\d{4}-\d{2}$/', $mesEvento)) {
            return [$inicio, $fim];
        }
        try {
            $inicioMes = new DateTimeImmutable($mesEvento . '-01');
        } catch (Throwable) {
            return [$inicio, $fim];
        }
        $fimMes = $inicioMes->modify('last day of this month');
        if ($fimMes < $inicio || $inicioMes > $fim) {
            return [$inicio, $fim];
        }
        return [max($inicioMes, $inicio), min($fimMes, $fim)];
    }

    /**
     * Enriquece cada linha da listagem com Situação (Ativo/Desligado/Transferido — nunca
     * inventada, vem da MESMA classificação central de MetadadosMovimentacaoService usada no
     * painel) e Tempo de Empresa (a partir da admissão real, já preservada pelo METADADOS nas
     * transferências contínuas — nunca recalculada por vigência analítica, que é só para
     * população agregada, não para o registro individual).
     */
    private function enriquecerListagemColaboradores(array $linhas): array
    {
        if ($linhas === []) {
            return [];
        }

        $paresMovimentacao = $this->repository->buscarContratosParaMovimentacao();
        $classificacao = MetadadosMovimentacaoService::classificarMovimentacoes($paresMovimentacao);
        $origensTransferencia = [];
        foreach ($classificacao['continuas'] as $par) {
            if ($par['contrato_origem'] !== null) {
                $origensTransferencia[$par['contrato_origem']] = true;
            }
        }
        foreach ($classificacao['recontratacoes'] as $par) {
            if ($par['contrato_origem'] !== null) {
                $origensTransferencia[$par['contrato_origem']] = true;
            }
        }

        $hoje = DateHelper::hojeOperacional();

        return array_map(function (array $linha) use ($origensTransferencia, $hoje): array {
            $ativo = (int)($linha['ativo'] ?? 0) === 1;
            $identificador = (string)($linha['identificador'] ?? '');
            if ($ativo) {
                $situacao = 'Ativo';
            } elseif (isset($origensTransferencia[$identificador])) {
                $situacao = 'Transferido';
            } else {
                $situacao = 'Desligado';
            }

            $admissao = $this->parseData($linha['admissao'] ?? null);
            $demissao = $this->parseData($linha['demissao'] ?? null);
            $tempoEmpresa = $admissao !== null ? $this->formatarTempoEmpresa($admissao, $demissao ?? $hoje) : '—';

            $sexo = trim((string)($linha['sexo'] ?? ''));
            $setor = trim((string)($linha['setor'] ?? ''));
            $centroCusto = trim((string)($linha['centro_custo'] ?? ''));
            $gestor = trim((string)($linha['gestor_nome'] ?? ''));

            return [
                'nome' => (string)($linha['nome'] ?? ''),
                'empresa' => trim((string)($linha['empresa'] ?? '')) !== '' ? $linha['empresa'] : (string)($linha['codigo_empresa'] ?? ''),
                'unidade' => (string)($linha['unidade'] ?? ''),
                'setor' => $setor !== '' ? $setor : 'Não informado',
                'cargo' => (string)($linha['cargo'] ?? ''),
                'sexo' => $sexo === 'M' ? 'Masculino' : ($sexo === 'F' ? 'Feminino' : 'Não informado'),
                'admissao' => $admissao?->format('d/m/Y') ?? '—',
                // Data oficial de desligamento DESTE contrato (colaboradores_metadados.demissao, linha a linha — readmissão
                // é outro registro, nunca mistura datas). Sem data = "—": nunca inferida pela Situação nem substituída por hoje.
                'data_desligamento' => $demissao?->format('d/m/Y') ?? '—',
                'situacao' => $situacao,
                'tempo_empresa' => $tempoEmpresa,
                'centro_custo' => $centroCusto !== '' ? $centroCusto : 'Não informado',
                'gestor_imediato' => $gestor !== '' ? $gestor : 'Não informado',
            ];
        }, $linhas);
    }

    /** "3 anos e 4 meses" · sem anos/meses completos, cai para dias · nunca negativo. */
    private function formatarTempoEmpresa(DateTimeImmutable $admissao, DateTimeImmutable $referencia): string
    {
        if ($referencia < $admissao) {
            return '—';
        }
        $diff = $admissao->diff($referencia);
        $partes = [];
        if ($diff->y > 0) {
            $partes[] = $diff->y . ' ano' . ($diff->y > 1 ? 's' : '');
        }
        if ($diff->m > 0) {
            $partes[] = $diff->m . ' ' . ($diff->m > 1 ? 'meses' : 'mês');
        }
        if ($partes === []) {
            return $diff->d . ' dia' . ($diff->d !== 1 ? 's' : '');
        }
        return implode(' e ', $partes);
    }
}

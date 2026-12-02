<?php
class AdminController extends Controller
{
/** Mesmo conjunto de períodos já usado nos demais dashboards desta geração (Indicadores de RH,
     *  Dashboard de Recrutamento) — consistência de UI entre as telas. */
    private const PERIODOS = [
        '12m' => 'Últimos 12 meses',
        '6m' => 'Últimos 6 meses',
        'mes_atual' => 'Mês atual',
        'ano_atual' => 'Ano atual',
        'ano_anterior' => 'Ano anterior',
        '12m_anteriores' => '12 meses anteriores',
        'mes' => 'Mês específico',
        'ano_especifico' => 'Ano específico',
        'personalizado' => 'Intervalo personalizado',
    ];

    /**
     * Abas do People Analytics (readequação de UI, Etapa A — 2026-11): só NAVEGAÇÃO/apresentação; nenhuma aba muda
     * cálculo, consulta ou permissão. "colaboradores" (lista nominal) existe só para quem pode ver a lista nominal.
     */
    private const ABAS = [
        'visao-geral' => 'Visão geral',
        'turnover' => 'Turnover e desligamentos',
        'recrutamento' => 'Recrutamento',
        'desenvolvimento' => 'Desenvolvimento',
        'integracao' => 'Integração',
        'colaboradores' => 'Colaboradores',
    ];

    private const COMPARATIVOS = [
        'ano_anterior' => 'Mesmo período do ano anterior',
        'anterior' => 'Período imediatamente anterior',
    ];

    public function index(): void
    {
        Auth::requireRole(['admin', 'rh', 'viewer']);
        Authorization::requirePermissao('dashboard.visualizar');

        $periodoSelecionado = Security::sanitizeString($_GET['periodo'] ?? '12m');
        if (!array_key_exists($periodoSelecionado, self::PERIODOS)) {
            $periodoSelecionado = '12m';
        }
        $periodoParams = [
            'mes' => Security::sanitizeString($_GET['mes'] ?? ''),
            'ano' => Security::sanitizeString($_GET['ano'] ?? ''),
            'data_inicio' => Security::sanitizeString($_GET['data_inicio'] ?? ''),
            'data_fim' => Security::sanitizeString($_GET['data_fim'] ?? ''),
        ];
        [$inicio, $fim] = $this->resolverPeriodo($periodoSelecionado, $periodoParams);

        $comparativoSelecionado = Security::sanitizeString($_GET['comparativo'] ?? 'ano_anterior');
        if (!array_key_exists($comparativoSelecionado, self::COMPARATIVOS)) {
            $comparativoSelecionado = 'ano_anterior';
        }
        [$compInicio, $compFim] = $comparativoSelecionado === 'anterior'
            ? RhIndicadoresService::periodoImediatamenteAnterior($inicio, $fim)
            : RhIndicadoresService::periodoMesmoIntervaloAnoAnterior($inicio, $fim);

        $filtrosInterativos = $this->filtrosInterativosDoRequest();
        $filtros = [
            'codigo_empresa' => Security::sanitizeString($_GET['empresa'] ?? ''),
            'codigo_setor' => Security::sanitizeString($_GET['setor'] ?? ''),
            'sexo' => $filtrosInterativos['sexo'],
            'motivo_categoria' => $filtrosInterativos['motivo_categoria'],
            // Gestor (Bloco 7, 2026-10, pedido do RH): só aplicado ao bloco Integração/Onboarding —
            // ver PeopleAnalyticsService::montarIntegracaoExecutivo().
            'gestor_usuario_id' => Security::sanitizeString($_GET['gestor'] ?? ''),
        ];
        $filtros = array_filter($filtros, static fn(string $v): bool => $v !== '');

        // Paginação da listagem de Colaboradores — 20/50, padrão 20 (§15 da correção de 2026-09).
        $porPagina = (int)($_GET['por_pagina'] ?? 20);
        if (!in_array($porPagina, [20, 50], true)) {
            $porPagina = 20;
        }
        $pagina = max(1, (int)($_GET['pagina'] ?? 1));

        $podeVerIndicadoresRh = $this->podeVerIndicadoresRh();
        $contextoTurnover = $this->contextoTurnoverDoRequest($periodoSelecionado, $podeVerIndicadoresRh);

        $filtrosListagem = $filtros;
        $filtrosListagem['contexto_lista'] = $filtrosInterativos['contexto_lista'];
        $filtrosListagem['mes_evento'] = $filtrosInterativos['mes_evento'];

        $service = new PeopleAnalyticsService();
        $painel = null;
        $listagem = null;
        $erro = null;
        try {
            $painel = $service->montarPainel($filtros, $inicio, $fim, $compInicio, $compFim, $podeVerIndicadoresRh ? $contextoTurnover['ano_acumulado'] : null, $this->filtrosServicoDimensao($contextoTurnover));
            $opcoesFiltro = $service->opcoesFiltro();
            // Lista nominal só para admin/RH; viewer recebe só os agregados (a lista nem é consultada).
            $listagem = $this->podeVerListaNominal() ? $service->listarColaboradores($filtrosListagem, $inicio, $fim, $pagina, $porPagina) : null;
        } catch (Throwable $e) {
            Logger::exception($e, 'ERROR', ['controller' => 'AdminController']);
            $erro = 'Não foi possível carregar o painel de People Analytics agora. Tente novamente em instantes.';
            $opcoesFiltro = ['empresas' => [], 'setores' => [], 'gestores' => []];
        }

        // Mesma fonte/convenção de "Última atualização" do Indicadores de RH
        // (AdminRhIndicadoresController::index()) — nunca deriva de updated_at de colaborador,
        // nunca cria mecanismo novo de sincronização aqui.
        $ultimaSincronizacao = null;
        try {
            $ultima = (new MetadadosSyncExecucaoRepository())->ultimaSincronizacaoValida();
            if ($ultima !== null && !empty($ultima['concluido_em'])) {
                $d = new DateTimeImmutable((string)$ultima['concluido_em']);
                $ultimaSincronizacao = $d->format('d/m/Y') . ' às ' . $d->format('H:i');
            }
        } catch (Throwable $e) {
            Logger::warning('Não foi possível ler a última sincronização do METADADOS', ['erro' => $e->getMessage()]);
        }

        // Botão "Atualizar dados" (sincronização sob demanda do METADADOS) — migrado de Indicadores de RH (2026-12). Mesmos
        // endpoints (/admin/indicadores-rh/sincronizar[/status], só admin/RH, CSRF e rate limit do AdminMetadadosSyncController).
        $syncConfig = Config::get()['metadados_sync'] ?? [];
        $orquestradorConfigurado = preg_match('#^https://#i', (string)($syncConfig['orchestrator_url'] ?? '')) === 1
            && (string)($syncConfig['orchestrator_secret'] ?? '') !== '';
        $podeSincronizar = in_array(strtolower((string)(Auth::role() ?? '')), ['admin', 'rh'], true)
            || !empty($_SESSION['user_is_supervisor']);

        $this->view->render('admin/dashboard', [
            'painel' => $painel,
            'erro' => $erro,
            'opcoesFiltro' => $opcoesFiltro,
            'periodos' => self::PERIODOS,
            'periodoSelecionado' => $periodoSelecionado,
            'periodoParams' => $periodoParams,
            'comparativos' => self::COMPARATIVOS,
            'comparativoSelecionado' => $comparativoSelecionado,
            'filtrosSelecionados' => [
                'empresa' => $filtros['codigo_empresa'] ?? '',
                'setor' => $filtros['codigo_setor'] ?? '',
                'gestor' => $filtros['gestor_usuario_id'] ?? '',
            ],
            'filtrosInterativos' => $filtrosInterativos,
            'periodoInicio' => $inicio,
            'periodoFim' => $fim,
            'ultimaSincronizacao' => $ultimaSincronizacao,
            'listagem' => $listagem,
            'abas' => $this->abasPermitidas(),
            'abaSelecionada' => $this->abaDoRequest(),
            'contextoTurnover' => $contextoTurnover,
            'podeVerIndicadoresRh' => $podeVerIndicadoresRh,
            'podeSincronizar' => $podeSincronizar,
            'orquestradorConfigurado' => $orquestradorConfigurado,
        ], 'layouts/app-shell');
    }

    /**
     * Dados atualizados do painel (Etapa 2 — People Analytics interativo, correção de 2026-09):
     * mesmo cálculo de index(), devolvendo o HTML já renderizado do bloco de resultado (reaproveita
     * o MESMO partial, nunca uma versão paralela em JSON+JS) — o front só troca o innerHTML de um
     * container. Nunca recalcula Turnover/Headcount/Admissões/Desligamentos no JavaScript (§9).
     */
    public function dadosDashboard(): void
    {
        Auth::requireRole(['admin', 'rh', 'viewer']);
        Authorization::requirePermissao('dashboard.visualizar');

        $periodoSelecionado = Security::sanitizeString($_GET['periodo'] ?? '12m');
        if (!array_key_exists($periodoSelecionado, self::PERIODOS)) {
            $periodoSelecionado = '12m';
        }
        $periodoParams = [
            'mes' => Security::sanitizeString($_GET['mes'] ?? ''),
            'ano' => Security::sanitizeString($_GET['ano'] ?? ''),
            'data_inicio' => Security::sanitizeString($_GET['data_inicio'] ?? ''),
            'data_fim' => Security::sanitizeString($_GET['data_fim'] ?? ''),
        ];
        [$inicio, $fim] = $this->resolverPeriodo($periodoSelecionado, $periodoParams);

        $comparativoSelecionado = Security::sanitizeString($_GET['comparativo'] ?? 'ano_anterior');
        if (!array_key_exists($comparativoSelecionado, self::COMPARATIVOS)) {
            $comparativoSelecionado = 'ano_anterior';
        }
        [$compInicio, $compFim] = $comparativoSelecionado === 'anterior'
            ? RhIndicadoresService::periodoImediatamenteAnterior($inicio, $fim)
            : RhIndicadoresService::periodoMesmoIntervaloAnoAnterior($inicio, $fim);

        $filtrosInterativos = $this->filtrosInterativosDoRequest();
        $filtros = [
            'codigo_empresa' => Security::sanitizeString($_GET['empresa'] ?? ''),
            'codigo_setor' => Security::sanitizeString($_GET['setor'] ?? ''),
            'sexo' => $filtrosInterativos['sexo'],
            'motivo_categoria' => $filtrosInterativos['motivo_categoria'],
            // Gestor (Bloco 7, 2026-10, pedido do RH): só aplicado ao bloco Integração/Onboarding —
            // ver PeopleAnalyticsService::montarIntegracaoExecutivo().
            'gestor_usuario_id' => Security::sanitizeString($_GET['gestor'] ?? ''),
        ];
        $filtros = array_filter($filtros, static fn(string $v): bool => $v !== '');

        $porPagina = (int)($_GET['por_pagina'] ?? 20);
        if (!in_array($porPagina, [20, 50], true)) {
            $porPagina = 20;
        }
        $pagina = max(1, (int)($_GET['pagina'] ?? 1));

        $podeVerIndicadoresRh = $this->podeVerIndicadoresRh();
        $contextoTurnover = $this->contextoTurnoverDoRequest($periodoSelecionado, $podeVerIndicadoresRh);

        $filtrosListagem = $filtros;
        $filtrosListagem['contexto_lista'] = $filtrosInterativos['contexto_lista'];
        $filtrosListagem['mes_evento'] = $filtrosInterativos['mes_evento'];

        header('Content-Type: application/json; charset=UTF-8');
        try {
            $service = new PeopleAnalyticsService();
            $painel = $service->montarPainel($filtros, $inicio, $fim, $compInicio, $compFim, $podeVerIndicadoresRh ? $contextoTurnover['ano_acumulado'] : null, $this->filtrosServicoDimensao($contextoTurnover));
            $listagem = $this->podeVerListaNominal() ? $service->listarColaboradores($filtrosListagem, $inicio, $fim, $pagina, $porPagina) : null;
            $opcoesFiltro = $service->opcoesFiltro();

            $html = $this->view->renderPartial('admin/partials/dashboard/resultado', [
                'painel' => $painel,
                'erro' => null,
                'listagem' => $listagem,
                'opcoesFiltro' => $opcoesFiltro,
                'filtrosSelecionados' => [
                    'empresa' => $filtros['codigo_empresa'] ?? '',
                    'setor' => $filtros['codigo_setor'] ?? '',
                    'gestor' => $filtros['gestor_usuario_id'] ?? '',
                ],
                'filtrosInterativos' => $filtrosInterativos,
                'comparativos' => self::COMPARATIVOS,
                'comparativoSelecionado' => $comparativoSelecionado,
                'periodoSelecionado' => $periodoSelecionado,
                'periodoParams' => $periodoParams,
                'porPagina' => $porPagina,
                'abas' => $this->abasPermitidas(),
                'abaSelecionada' => $this->abaDoRequest(),
                'contextoTurnover' => $contextoTurnover,
                'podeVerIndicadoresRh' => $podeVerIndicadoresRh,
            ]);

            echo json_encode(['ok' => true, 'html' => $html], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            Logger::exception($e, 'ERROR', ['controller' => 'AdminController', 'action' => 'dadosDashboard']);
            http_response_code(500);
            echo json_encode(['ok' => false, 'mensagem' => 'Não foi possível atualizar o painel agora. Tente novamente em instantes.'], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * Contexto PRÓPRIO da aba Turnover (migrado de Indicadores de RH, 2026-12) — filtros contextuais, não globais:
     *   - `ano_acumulado`: ano de referência do Turnover Acumulado (sempre jan → mês de referência), só ano atual ou anterior
     *     (whitelist). Sem escolha explícita: o ano atual, ou o anterior quando o período geral é "Ano anterior" (regra da
     *     tela antiga — "Últimos 6/12 meses" nunca fazem o acumulado começar no meio do ano);
     *   - `dimensao_quadro`: dimensão do quadro por Unidade/Cargo/Centro de custo (whitelist de PeopleAnalyticsService).
     * `*_explicito` só é verdadeiro quando o pedido trouxe um valor válido — é o que vai para a URL (padrões ficam fora dela).
     *
     * @return array{ano_acumulado:int,anos_acumulado:array<int,string>,ano_acumulado_explicito:bool,dimensao_quadro:string,dimensao_quadro_explicita:bool}
     */
    private function contextoTurnoverDoRequest(string $periodoSelecionado, bool $pode = false): array
    {
        $anoAtual = (int)DateHelper::hojeOperacional()->format('Y');
        $anos = [$anoAtual => "{$anoAtual} (ano atual)", $anoAtual - 1 => ($anoAtual - 1) . ' (ano anterior)'];
        $bruto = $_GET['ano_acumulado'] ?? '';
        $pedido = is_string($bruto) && preg_match('/^\d{4}$/', $bruto) === 1 ? (int)$bruto : 0;
        $anoExplicito = array_key_exists($pedido, $anos);

        $dimensaoBruta = $_GET['dimensao_quadro'] ?? '';
        $dimensaoExplicita = is_string($dimensaoBruta) && array_key_exists($dimensaoBruta, PeopleAnalyticsService::DIMENSOES_QUADRO);
        return [
            'ano_acumulado' => $anoExplicito ? $pedido : ($periodoSelecionado === 'ano_anterior' ? $anoAtual - 1 : $anoAtual),
            'anos_acumulado' => $anos,
            'ano_acumulado_explicito' => $anoExplicito,
            'dimensao_quadro' => $dimensaoExplicita ? $dimensaoBruta : 'unidade',
            'dimensao_quadro_explicita' => $dimensaoExplicita,
        ] + $this->filtrosDimensaoDoRequest($pode);
    }

    /**
     * Filtros CONTEXTUAIS da aba Turnover herdados da tela antiga: Unidade (codigo_unidade), Cargo e Centro de custo. Valem só para os blocos
     * migrados (que os suportavam) e só para quem pode vê-los. Cada valor é validado contra as opções reais (RhIndicadoresService::opcoesFiltro,
     * a mesma fonte da tela antiga) — o que não está na lista é ignorado. Sem permissão: nada é lido, nada é aplicado.
     *
     * @return array{unidade:string,cargo:string,centro_custo:string,opcoes_dimensao:array{unidades:array,cargos:array,centrosCusto:array}}
     */
    private function filtrosDimensaoDoRequest(bool $pode): array
    {
        $vazio = ['unidade' => '', 'cargo' => '', 'centro_custo' => '', 'opcoes_dimensao' => ['unidades' => [], 'cargos' => [], 'centrosCusto' => []]];
        if (!$pode) {
            return $vazio;
        }
        try {
            $opcoes = (new RhIndicadoresService())->opcoesFiltro();
        } catch (Throwable $e) {
            Logger::warning('Opções de Unidade/Cargo/Centro de custo indisponíveis', ['erro' => $e->getMessage()]);
            return $vazio;
        }
        $unidades = array_values(array_filter($opcoes['unidades'] ?? [], static fn(array $u): bool => (string)($u['codigo_unidade'] ?? '') !== ''));
        $cargos = array_values(array_map('strval', $opcoes['cargos'] ?? []));
        $centros = array_values(array_map('strval', $opcoes['centrosCusto'] ?? []));
        $pedido = static fn(string $k): string => is_string($_GET[$k] ?? null) ? trim($_GET[$k]) : '';
        $unidade = $pedido('unidade');
        $cargo = $pedido('cargo');
        $centro = $pedido('centro_custo');
        return [
            'unidade' => in_array($unidade, array_map(static fn(array $u): string => (string)$u['codigo_unidade'], $unidades), true) ? $unidade : '',
            'cargo' => in_array($cargo, $cargos, true) ? $cargo : '',
            'centro_custo' => in_array($centro, $centros, true) ? $centro : '',
            'opcoes_dimensao' => ['unidades' => $unidades, 'cargos' => $cargos, 'centrosCusto' => $centros],
        ];
    }

    /** Filtros do contexto no formato do service (codigo_unidade/cargo/centro_custo); vazios ficam de fora. */
    private function filtrosServicoDimensao(array $ctx): array
    {
        return array_filter(['codigo_unidade' => $ctx['unidade'] ?? '', 'cargo' => $ctx['cargo'] ?? '', 'centro_custo' => $ctx['centro_custo'] ?? ''], static fn(string $v): bool => $v !== '');
    }

    /**
     * Indicadores migrados de "Indicadores de RH" (Turnover Acumulado, Turnover Precoce, Motivos de rescisão, Tempo de permanência e o quadro por
     * Unidade/Cargo/Centro de custo) continuam atrás da MESMA permissão de antes (`indicadores_rh.visualizar`, classificada de reidentificação ALTA
     * em PermissaoPerfilPolicy): quem só tinha `dashboard.visualizar` NÃO ganha esses recortes com a consolidação (nenhuma permissão foi alterada).
     * Admin e RH passam pelo bypass central de Authorization. Decisão de BACKEND: sem a permissão, o acumulado nem é calculado e o HTML não os contém.
     */
    private function podeVerIndicadoresRh(): bool
    {
        return Authorization::temPermissao('indicadores_rh.visualizar');
    }

    /** Abas visíveis para o usuário atual: sem permissão de lista nominal, a aba "colaboradores" nem existe. */
    private function abasPermitidas(): array
    {
        $abas = self::ABAS;
        if (!$this->podeVerListaNominal()) {
            unset($abas['colaboradores']);
        }
        return $abas;
    }

    /** `?aba=` contra whitelist (e contra a permissão de lista nominal); qualquer outro valor = "visao-geral". */
    private function abaDoRequest(): string
    {
        $aba = $_GET['aba'] ?? '';
        return is_string($aba) && array_key_exists($aba, $this->abasPermitidas()) ? $aba : 'visao-geral';
    }

    /**
     * Dados NOMINAIS de colaboradores (lista e CSV) só para admin/RH (Etapa 2A, 2026-11). Viewer com `dashboard.visualizar`
     * vê apenas o painel agregado. A decisão é de BACKEND: o HTML/JSON de viewer nem contém a lista.
     */
    private function podeVerListaNominal(): bool
    {
        return in_array(strtolower(trim((string)(Auth::role() ?? ''))), ['admin', 'rh'], true);
    }

    /**
     * Filtros interativos (Etapa 2 — People Analytics interativo, correção de 2026-09): sexo,
     * motivo (categoria do Dashboard de Turnover), contexto da listagem e mês de evento — ponto
     * único de leitura/sanitização, reaproveitado por index(), dadosDashboard() e
     * exportarColaboradores(). Mapeamento sempre contra whitelist — nunca um texto livre do
     * request vira coluna/condição dinâmica na query (§14 da correção).
     */
    private function filtrosInterativosDoRequest(): array
    {
        $sexo = Security::sanitizeString($_GET['sexo'] ?? '');
        if (!in_array($sexo, ['M', 'F', 'nao_informado'], true)) {
            $sexo = '';
        }

        $motivoCategoria = Security::sanitizeString($_GET['motivo'] ?? '');
        if (!in_array($motivoCategoria, TurnoverDashboardService::ORDEM_CATEGORIAS, true)) {
            $motivoCategoria = '';
        }

        $contextoLista = Security::sanitizeString($_GET['contexto_lista'] ?? 'ativos');
        if (!in_array($contextoLista, ['ativos', 'desligados', 'admitidos'], true)) {
            $contextoLista = 'ativos';
        }

        $mesEvento = Security::sanitizeString($_GET['mes_evento'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}$/', $mesEvento)) {
            $mesEvento = '';
        }

        return [
            'sexo' => $sexo,
            'motivo_categoria' => $motivoCategoria,
            'contexto_lista' => $contextoLista,
            'mes_evento' => $mesEvento,
        ];
    }

    /**
     * Exportação CSV da listagem de Colaboradores (§16 da correção de 2026-09) — mesma população
     * filtrada da tela (nunca paginada), nunca salário/CPF/dados bancários. GET (download de
     * arquivo, sem mudança de estado — não exige CSRF, mesmo padrão de outras exportações do
     * Portal, ex.: AdminIndicacoesController::export()).
     */
    public function exportarColaboradores(): void
    {
        // Exporta NOMES: só admin/RH (Etapa 2A). Viewer, mesmo com dashboard.visualizar, recebe 403 antes de qualquer consulta.
        Auth::requireRole(['admin', 'rh']);
        Authorization::requirePermissao('dashboard.visualizar');

        $periodoSelecionado = Security::sanitizeString($_GET['periodo'] ?? '12m');
        if (!array_key_exists($periodoSelecionado, self::PERIODOS)) {
            $periodoSelecionado = '12m';
        }
        $periodoParams = [
            'mes' => Security::sanitizeString($_GET['mes'] ?? ''),
            'ano' => Security::sanitizeString($_GET['ano'] ?? ''),
            'data_inicio' => Security::sanitizeString($_GET['data_inicio'] ?? ''),
            'data_fim' => Security::sanitizeString($_GET['data_fim'] ?? ''),
        ];
        [$inicio, $fim] = $this->resolverPeriodo($periodoSelecionado, $periodoParams);

        $filtrosInterativos = $this->filtrosInterativosDoRequest();
        $filtros = [
            'codigo_empresa' => Security::sanitizeString($_GET['empresa'] ?? ''),
            'codigo_setor' => Security::sanitizeString($_GET['setor'] ?? ''),
            'sexo' => $filtrosInterativos['sexo'],
            'motivo_categoria' => $filtrosInterativos['motivo_categoria'],
            'contexto_lista' => $filtrosInterativos['contexto_lista'],
            'mes_evento' => $filtrosInterativos['mes_evento'],
        ];
        $filtros = array_filter($filtros, static fn(string $v): bool => $v !== '');

        $service = new PeopleAnalyticsService();
        $linhas = $service->exportarColaboradoresCsv($filtros, $inicio, $fim);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="people-analytics-colaboradores-' . date('Ymd-His') . '.csv"');
        $saida = fopen('php://output', 'w');
        fwrite($saida, "\xEF\xBB\xBF"); // BOM UTF-8 — Excel abre acentuação corretamente.
        fputcsv($saida, ['Nome', 'Empresa', 'Unidade', 'Setor', 'Cargo', 'Sexo', 'Admissão', 'Data de Desligamento', 'Situação', 'Tempo de Empresa', 'Centro de Custo', 'Gestor Imediato'], ';');
        foreach ($linhas as $linha) {
            fputcsv($saida, [
                $linha['nome'], $linha['empresa'], $linha['unidade'], $linha['setor'], $linha['cargo'],
                $linha['sexo'], $linha['admissao'], $linha['data_desligamento'], $linha['situacao'], $linha['tempo_empresa'],
                $linha['centro_custo'], $linha['gestor_imediato'],
            ], ';');
        }
        fclose($saida);
    }

    /**
     * @param array{mes?:string,ano?:string,data_inicio?:string,data_fim?:string} $params Vindos do
     *        $_GET, só usados pelos modos 'mes'/'ano_especifico'/'personalizado'.
     * @return array{0:DateTimeImmutable,1:DateTimeImmutable}
     */
    private function resolverPeriodo(string $periodo, array $params = []): array
    {
        $hoje = DateHelper::hojeOperacional();
        $padrao = static fn(): array => [$hoje->modify('first day of this month')->modify('-11 months'), $hoje];

        switch ($periodo) {
            case '6m':
                return [$hoje->modify('first day of this month')->modify('-5 months'), $hoje];
            case 'mes_atual':
                return [$hoje->modify('first day of this month'), $hoje];
            case 'ano_atual':
                return [new DateTimeImmutable($hoje->format('Y') . '-01-01'), $hoje];
            case 'ano_anterior':
                $anoAnterior = (int)$hoje->format('Y') - 1;
                return [new DateTimeImmutable("{$anoAnterior}-01-01"), new DateTimeImmutable("{$anoAnterior}-12-31")];
            case '12m_anteriores':
                $inicio12m = $hoje->modify('first day of this month')->modify('-11 months');
                return [$inicio12m->modify('-12 months'), $inicio12m->modify('-1 day')];
            case 'mes':
                $ano = $this->anoValido($params['ano'] ?? '', (int)$hoje->format('Y'));
                $mes = $this->mesValido($params['mes'] ?? '', (int)$hoje->format('n'));
                $inicioMes = new DateTimeImmutable(sprintf('%04d-%02d-01', $ano, $mes));
                $fimMes = $inicioMes->modify('last day of this month');
                return [$inicioMes, $fimMes > $hoje ? $hoje : $fimMes];
            case 'ano_especifico':
                $ano = $this->anoValido($params['ano'] ?? '', (int)$hoje->format('Y'));
                $inicioAno = new DateTimeImmutable(sprintf('%04d-01-01', $ano));
                $fimAno = new DateTimeImmutable(sprintf('%04d-12-31', $ano));
                return [$inicioAno, $fimAno > $hoje ? $hoje : $fimAno];
            case 'personalizado':
                $inicioCustom = $this->dataValida($params['data_inicio'] ?? '');
                $fimCustom = $this->dataValida($params['data_fim'] ?? '');
                if ($inicioCustom === null || $fimCustom === null || $inicioCustom > $fimCustom) {
                    return $padrao();
                }
                return [$inicioCustom, $fimCustom > $hoje ? $hoje : $fimCustom];
            case '12m':
            default:
                return $padrao();
        }
    }

    /** Ano dentro de uma janela sensata (2015 até o ano atual); fora disso, cai no fallback. */
    private function anoValido(string $valor, int $fallback): int
    {
        if ($valor === '' || !ctype_digit($valor)) {
            return $fallback;
        }
        $ano = (int)$valor;
        $anoAtual = (int)(DateHelper::hojeOperacional())->format('Y');
        return ($ano >= 2015 && $ano <= $anoAtual) ? $ano : $fallback;
    }

    /** Mês 1-12; fora disso, cai no fallback. */
    private function mesValido(string $valor, int $fallback): int
    {
        if ($valor === '' || !ctype_digit($valor)) {
            return $fallback;
        }
        $mes = (int)$valor;
        return ($mes >= 1 && $mes <= 12) ? $mes : $fallback;
    }

    private function dataValida(string $valor): ?DateTimeImmutable
    {
        if ($valor === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($valor);
        } catch (Throwable) {
            return null;
        }
    }

}

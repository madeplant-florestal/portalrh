<?php

/**
 * Módulos da CENTRAL DO PORTAL RH (Nova UI, Fase 3A) — camada de NAVEGAÇÃO, nunca de autorização.
 *
 * Cada módulo é uma área funcional de alto nível (não um item de menu) e reúne destinos REAIS já existentes. O card
 * aparece se pelo menos UM destino for visível ao usuário e aponta para o PRIMEIRO destino visível (a entrada lógica da área).
 * Esconder/mostrar card é só representação: o backend de cada rota continua sendo a autoridade final (403 direto).
 *
 * FONTE ÚNICA DE NAVEGAÇÃO (publicação consolidada): a antiga sidebar (`layouts/sidebar.php`) foi removida — este serviço é
 * agora a ÚNICA fonte da navegação administrativa, consumido pela Central (`modulos()`) e pelas abas de cada módulo já
 * migrado (`abas()`). As regras usam as mesmas fontes de autorização do backend (`Authorization::temPermissao`, role,
 * supervisor), nunca uma matriz paralela por perfil. `integration_portal_central.php` prova, contra os gates reais dos
 * controllers, que nenhum card visível leva a um destino que devolveria 403.
 *
 * Regras (chaves de `regra`):
 *   - `aberto`            sempre visível a qualquer usuário autenticado (a sidebar não gateia por permissão);
 *   - `perm:<codigo>`     `Authorization::temPermissao(<codigo>)` (Admin pelo bypass central desse resolver);
 *   - `staff_ou:<codigo>` admin/supervisor/rh OU a permissão (`$veAdminRh` da sidebar);
 *   - `pedidos_vaga`      staff OU usuarios.pode_solicitar_vaga (2026-10, correção — o mesmo
 *                         flag que já é o caminho de autorização de canCreate() precisa também
 *                         abrir o menu, senão o backend libera mas o link nunca aparece) OU
 *                         solicitacao_vaga.visualizar/criar OU kanban_vagas.visualizar
 *                         (`$vePedidosDeVaga`) — NUNCA `vagas.criar` (permissão de um módulo
 *                         diferente: cadastro direto de Vaga publicada via AdminVagasController,
 *                         sempre admin/rh — não dá acesso a Solicitação de Vaga);
 *   - `admin_supervisor`  só admin ou supervisor (`$isAdminOuSupervisor`);
 *   - `perm_qualquer:<a>,<b>` qualquer uma das permissões individuais (a Central de Pesquisas de Integração abre com a de Reação OU
 *                         a da Integração — ver AdminPesquisaReacaoIntegracaoController::index);
 *   - `staff`             admin/supervisor/rh, SEM permissão individual: espelha um gate de backend deliberadamente restrito por
 *                         regra funcional documentada (ex.: endpoints que proíbem `viewer` mesmo com a permissão individual).
 *   - `staff_ou_gestor_perm:<codigo>` admin/supervisor/rh OU (role gestor E a permissão individual) — Viewer nunca (P0-INT-A, Movimentação de Pessoal);
 *   - `staff_ou_setor_gerenciado:<codigo>` staff OU (a permissão individual E pelo menos 1 Setor Gerenciado em
 *                         `usuario_setores_gerenciados` — correção de 2026-11, caso Odair Pedro Tonin). Espelha
 *                         EXATAMENTE o gate de `AdminColaboradoresController::index()`: setor PRINCIPAL ou ADICIONAL de
 *                         atuação (`usuario_setores`) nunca conta aqui, só Setor Gerenciado. Usado por Colaboradores —
 *                         ver `integration_colaboradores_navegacao_gestor.php`.
 *
 * ABAS DE MÓDULO (`definicaoAbas`/`abas`): navegação interna de um módulo migrado. Regra de ouro: uma aba só aparece se o
 * usuário REALMENTE consegue abrir o destino (nunca uma aba que leva a 403). As regras das abas são as MESMAS da sidebar e da
 * Central porque os controllers de entrada (Pipeline, Indicações, Integrações) passaram a usar
 * `Authorization::requireRoleOuPermissao()` — role admin/rh OU a permissão individual `<módulo>.visualizar` —, exatamente o que
 * `staff_ou:<código>` expressa. `integration_portal_modulo_recrutamento.php` e
 * `integration_portal_configuracoes_integracoes.php` leem o gate de cada destino e falham se divergirem.
 */
class PortalNavegacaoService
{
    /** @var callable(string):bool */
    private $temPermissao;
    private ?string $role;
    private bool $supervisor;
    private bool $podeSolicitarVaga;
    /** @var callable():bool */
    private $temSetorGerenciado;

    /**
     * Sem argumentos usa a SESSÃO atual (o normal). Os parâmetros existem para testar sem depender de `$_SESSION`.
     *
     * @param (callable(string):bool)|null $temPermissao
     * @param (callable():bool)|null $temSetorGerenciado true se a sessão atual gerencia >=1 Setor
     *        (`usuario_setores_gerenciados` — nunca `usuario_setores`/setor de atuação).
     */
    public function __construct(?callable $temPermissao = null, ?string $role = null, ?bool $supervisor = null, ?bool $podeSolicitarVaga = null, ?callable $temSetorGerenciado = null)
    {
        $this->temPermissao = $temPermissao ?? static fn(string $codigo): bool => Authorization::temPermissao($codigo);
        $this->role = $role ?? Auth::role();
        if ($supervisor === null) {
            Auth::normalizarSupervisorDaSessao(); // is_supervisor só vale com role admin (Etapa 2A)
        }
        $this->supervisor = $supervisor ?? !empty($_SESSION['user_is_supervisor']);
        $this->podeSolicitarVaga = $podeSolicitarVaga ?? self::resolverPodeSolicitarVagaDaSessao();
        $this->temSetorGerenciado = $temSetorGerenciado ?? static function (): bool {
            $usuarioId = (int)($_SESSION['user_id'] ?? 0);
            return $usuarioId > 0 && (new UsuarioSetoresGerenciadosService())->codigosSetorGerenciadosPor($usuarioId) !== [];
        };
    }

    /**
     * Mesma fonte/regra de AdminSolicitacoesVagaController::canCreate() (usuarios.ativo via
     * email_verified_at + usuarios.pode_solicitar_vaga) — nunca uma segunda interpretação. Usuário
     * não autenticado (sem user_id na sessão) nunca libera por aqui.
     */
    private static function resolverPodeSolicitarVagaDaSessao(): bool
    {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }
        $acesso = SolicitacaoVaga::userAccessProfilePublic($userId);
        return is_array($acesso) && (int)($acesso['ativo'] ?? 0) === 1 && (int)($acesso['pode_solicitar_vaga'] ?? 0) === 1;
    }

    /**
     * Definição dos módulos: ordem = ordem de exibição; `itens` em ordem de preferência de entrada. Só destinos reais.
     *
     * @return array<int,array{chave:string,titulo:string,descricao:string,icone:string,itens:array<int,array{href:string,regra:string}>}>
     */
    public static function definicao(): array
    {
        return [
            ['chave' => 'indicadores', 'titulo' => 'Indicadores de RH', 'icone' => 'indicadores',
                'descricao' => 'Dashboard de People Analytics e indicadores gerenciais de pessoas.',
                'itens' => [
                    ['href' => '/admin/dashboard', 'regra' => 'perm:dashboard.visualizar'], // People Analytics (antigo /admin); Indicadores de RH foi consolidado nele (2026-12)
                ]],
            ['chave' => 'recrutamento', 'titulo' => 'Recrutamento e Seleção', 'icone' => 'recrutamento',
                'descricao' => 'Dashboard, candidaturas, pipeline, vagas e indicações.',
                'itens' => [
                    ['href' => '/admin/dashboard-recrutamento', 'regra' => 'perm:dashboard_recrutamento.visualizar'],
                    ['href' => '/admin/candidaturas', 'regra' => 'staff_ou:candidaturas.visualizar'],
                    ['href' => '/admin/pipeline', 'regra' => 'staff'],
                    ['href' => '/admin/vagas', 'regra' => 'staff_ou:vagas.visualizar'],
                    ['href' => '/admin/indicacoes', 'regra' => 'staff'],
                    ['href' => '/admin/banco-de-talentos', 'regra' => 'staff'],
                ]],
            ['chave' => 'solicitacoes-vaga', 'titulo' => 'Solicitações de Vaga', 'icone' => 'vagas',
                'descricao' => 'Abra e acompanhe solicitações de vaga.',
                'itens' => [
                    ['href' => '/admin/solicitacoes-vaga', 'regra' => 'pedidos_vaga'],
                ]],
            ['chave' => 'colaboradores', 'titulo' => 'Colaboradores', 'icone' => 'colaboradores',
                'descricao' => 'Cadastro de colaboradores e movimentações de pessoal.',
                'itens' => [
                    ['href' => '/admin/colaboradores', 'regra' => 'staff_ou_setor_gerenciado:colaboradores.visualizar'], // correção de 2026-11: espelha o gate real de AdminColaboradoresController::index()
                    ['href' => '/admin/movimentacoes-pessoal', 'regra' => 'staff_ou_gestor_perm:movimentacao_pessoal.visualizar'], // P0-INT-A: Viewer fora; Gestor só com a permissão (escopo oficial no backend)
                ]],
            ['chave' => 'avaliacoes-desenvolvimento', 'titulo' => 'Avaliações e Desenvolvimento', 'icone' => 'avaliacoes-desenvolvimento',
                'descricao' => 'Avaliações, feedbacks, período de experiência, PDI e desenvolvimento dos colaboradores.',
                'itens' => [
                    // Entrada única: a landing decide o que mostrar por permissão (nunca pula direto para um submódulo — Etapa 5).
                    // 'aberto' porque Avaliação de Desempenho (legada, /admin/avaliacoes) já é 'aberto' hoje em Cadastros — o hub
                    // não pode esconder algo que o usuário já enxerga por outro caminho.
                    ['href' => '/admin/avaliacoes-desenvolvimento', 'regra' => 'aberto_ou_perm:avaliacao_experiencia.visualizar,feedback.visualizar,pdi.visualizar,avaliacao_desempenho.visualizar'],
                ]],
            ['chave' => 'integracao', 'titulo' => 'Integração', 'icone' => 'integracao',
                'descricao' => 'Pesquisas de reação e de integração de novos colaboradores.',
                'itens' => [
                    ['href' => '/admin/pesquisas-reacao-integracao', 'regra' => 'perm:pesquisa_reacao_integracao.visualizar'],
                    ['href' => '/admin/pesquisa-integracao-qr', 'regra' => 'perm:integracao_colaborador.visualizar'],
                    // Etapa 2C.2C: visão AGREGADA do Gestor (regra só para o perfil gestor; Admin/RH seguem com o painel operacional).
                    ['href' => '/admin/dashboard-integracao-agregado', 'regra' => 'gestor_perm:dashboard_integracao_agregado.visualizar'],
                ]],
            ['chave' => 'desligamento', 'titulo' => 'Turnover e Desligamento', 'icone' => 'desligamento',
                'descricao' => 'Dashboards de turnover e entrevistas de desligamento.',
                'itens' => [
                    ['href' => '/admin/dashboard-turnover', 'regra' => 'perm:dashboard_turnover.visualizar'],
                    ['href' => '/admin/dashboard-entrevista-desligamento', 'regra' => 'perm:dashboard_entrevista_desligamento.visualizar'],
                    ['href' => '/admin/entrevistas-desligamento', 'regra' => 'perm:entrevista_desligamento.visualizar'],
                ]],
            ['chave' => 'cadastros', 'titulo' => 'Cadastros', 'icone' => 'cadastros',
                'descricao' => 'Empresas, setores, cargos, jornadas de trabalho, benefícios e avaliações.',
                'itens' => [
                    ['href' => '/admin/empresas', 'regra' => 'aberto'],
                    ['href' => '/admin/setores', 'regra' => 'aberto'],
                    ['href' => '/admin/cargos', 'regra' => 'aberto'],
                    ['href' => '/admin/jornadas-trabalho', 'regra' => 'aberto'],
                    ['href' => '/admin/beneficios', 'regra' => 'aberto'],
                    ['href' => '/admin/avaliacoes', 'regra' => 'staff'],
                ]],
            ['chave' => 'usuarios', 'titulo' => 'Usuários e Acessos', 'icone' => 'usuarios',
                'descricao' => 'Usuários do Portal, perfis e permissões.',
                'itens' => [
                    ['href' => '/admin/usuarios', 'regra' => 'admin_supervisor'],
                ]],
            // Configurações (2026-10): área administrativa genérica — "Mensagens" (Etapa 3.1) saiu
            // de módulo principal próprio para viver aqui, ao lado de "Integrações" (Etapa 2), que
            // passou a ser pensada para futuras integrações do Portal, não exclusiva de Webhooks.
            // Mesmas regras de antes (`mensagens.visualizar`/`recruitment_webhooks.visualizar`) —
            // preservadas de propósito para não quebrar acessos já concedidos (débito técnico de
            // nomenclatura/permissão documentado).
            ['chave' => 'configuracoes', 'titulo' => 'Configurações', 'icone' => 'configuracoes',
                'descricao' => 'Mensagens, integrações e configurações gerais do Portal.',
                'itens' => [
                    ['href' => '/admin/configuracoes/mensagens', 'regra' => 'perm:mensagens.visualizar'],
                    ['href' => '/admin/configuracoes/integracoes', 'regra' => 'staff_ou:recruitment_webhooks.visualizar'],
                    ['href' => '/admin/configuracoes/sobre', 'regra' => 'admin_supervisor'], // Sobre o sistema: versão, notas e monitoramento (só Admin)
                ]],
        ];
    }

    /**
     * Abas dos módulos já migrados para o AppShell V2 (por chave de módulo). Só destinos reais. `regra` como em `visivel()`.
     *
     * @return array<string,array{titulo:string,abas:array<int,array{chave:string,label:string,href:string,regra:string}>}>
     */
    public static function definicaoAbas(): array
    {
        return [
            // Bloco C — Pessoas. `trilha_modulo` false: o breadcrumb é Portal RH › <Aba> (sem nível de módulo intermediário).
            'pessoas' => ['titulo' => 'Pessoas', 'trilha_modulo' => false, 'abas' => [
                ['chave' => 'colaboradores', 'label' => 'Colaboradores', 'href' => '/admin/colaboradores', 'regra' => 'staff_ou_setor_gerenciado:colaboradores.visualizar'],
                ['chave' => 'usuarios', 'label' => 'Usuários e Acessos', 'href' => '/admin/usuarios', 'regra' => 'admin_supervisor'],
            ]],
            // Bloco F — Indicadores de RH: hoje uma única tela, o People Analytics (/admin/dashboard, gate dashboard.visualizar). A antiga
            // tela /admin/indicadores-rh foi consolidada nele em 2026-12 (a rota só redireciona) e saiu da navegação.
            'indicadores' => ['titulo' => 'Indicadores de RH', 'trilha_modulo' => false, 'abas' => [
                ['chave' => 'people-analytics', 'label' => 'People Analytics', 'href' => '/admin/dashboard', 'regra' => 'perm:dashboard.visualizar'],
            ]],
            // Bloco G — Cadastros: seis áreas irmãs reais (mesmo agrupamento do card da Central; Jornadas de
            // Trabalho entrou no Bloco 1, 2026-10). Todas abertas às roles admin/rh/viewer no backend
            // (a listagem de cada uma só exige `Auth::requireRole`), como a sidebar antiga e a Central. Escrita continua gateada por controller.
            'cadastros' => ['titulo' => 'Cadastros', 'abas' => [
                ['chave' => 'empresas', 'label' => 'Empresas', 'href' => '/admin/empresas', 'regra' => 'aberto'],
                ['chave' => 'setores', 'label' => 'Setores', 'href' => '/admin/setores', 'regra' => 'aberto'],
                ['chave' => 'cargos', 'label' => 'Cargos', 'href' => '/admin/cargos', 'regra' => 'aberto'],
                ['chave' => 'jornadas-trabalho', 'label' => 'Jornadas de Trabalho', 'href' => '/admin/jornadas-trabalho', 'regra' => 'aberto'],
                ['chave' => 'beneficios', 'label' => 'Benefícios', 'href' => '/admin/beneficios', 'regra' => 'aberto'],
                ['chave' => 'avaliacoes', 'label' => 'Avaliações', 'href' => '/admin/avaliacoes', 'regra' => 'staff'],
            ]],
            // Bloco E — Integração e Turnover/Desligamento: dois agrupamentos pequenos e reais (os mesmos cards da Central). Sem "megabarra":
            // as pesquisas públicas e as telas de detalhe (resultados) ficam sob a aba de origem.
            'integracao' => ['titulo' => 'Integração', 'abas' => [
                ['chave' => 'pesquisas', 'label' => 'Pesquisas e resultados', 'href' => '/admin/pesquisas-reacao-integracao', 'regra' => 'perm_qualquer:pesquisa_reacao_integracao.visualizar,integracao_colaborador.visualizar'],
                ['chave' => 'qr', 'label' => 'QR Code da Integração', 'href' => '/admin/pesquisa-integracao-qr', 'regra' => 'perm:integracao_colaborador.visualizar'],
                // Dashboard de Integração/Onboarding (Etapa 8, 2026-10) — mesma permissão dos resultados
                // (integracao_colaborador.visualizar); não é uma capacidade nova, é a visão agregada dos
                // mesmos dados já existentes.
                ['chave' => 'dashboard', 'label' => 'Dashboard', 'href' => '/admin/pesquisas-reacao-integracao/integracao/dashboard', 'regra' => 'perm:integracao_colaborador.visualizar'],
                ['chave' => 'agregado', 'label' => 'Dashboard agregado', 'href' => '/admin/dashboard-integracao-agregado', 'regra' => 'gestor_perm:dashboard_integracao_agregado.visualizar'],
            ]],
            'desligamento' => ['titulo' => 'Turnover e Desligamento', 'abas' => [
                ['chave' => 'turnover', 'label' => 'Turnover', 'href' => '/admin/dashboard-turnover', 'regra' => 'perm:dashboard_turnover.visualizar'],
                ['chave' => 'dashboard-entrevista', 'label' => 'Dashboard da Entrevista', 'href' => '/admin/dashboard-entrevista-desligamento', 'regra' => 'perm:dashboard_entrevista_desligamento.visualizar'],
                ['chave' => 'entrevistas', 'label' => 'Entrevistas de Desligamento', 'href' => '/admin/entrevistas-desligamento', 'regra' => 'perm:entrevista_desligamento.visualizar'],
            ]],
            // Bloco H — Avaliações e Desenvolvimento (Etapa 5/6): PDI deixa de ser card isolado da Central e passa a ser
            // submódulo aqui. Ordem das abas segue a hierarquia conceitual aprovada — Avaliar/Feedback primeiro (geram
            // resultados/GAPs), PDI por último (camada de desenvolvimento resultante). Avaliação de Desempenho (Etapa 6)
            // aponta para a implementação NATIVA (/admin/avaliacoes-desempenho, AvaliacaoDesempenhoService/
            // colaboradores_metadados) — o legado /admin/avaliacoes (model AvaliacaoDesempenho sobre o Colaborador
            // antigo) permanece só em Cadastros, sem relação de código com este módulo.
            'avaliacoes-desenvolvimento' => ['titulo' => 'Avaliações e Desenvolvimento', 'abas' => [
                ['chave' => 'resumo', 'label' => 'Resumo', 'href' => '/admin/avaliacoes-desenvolvimento', 'regra' => 'aberto_ou_perm:avaliacao_experiencia.visualizar,feedback.visualizar,pdi.visualizar,avaliacao_desempenho.visualizar'],
                ['chave' => 'avaliacao-experiencia', 'label' => 'Avaliação de Experiência', 'href' => '/admin/avaliacoes-experiencia', 'regra' => 'perm:avaliacao_experiencia.visualizar'],
                ['chave' => 'avaliacao-desempenho', 'label' => 'Avaliação de Desempenho', 'href' => '/admin/avaliacoes-desempenho', 'regra' => 'perm:avaliacao_desempenho.visualizar'],
                ['chave' => 'feedback', 'label' => 'Feedback', 'href' => '/admin/feedbacks', 'regra' => 'perm:feedback.visualizar'],
                ['chave' => 'pdi', 'label' => 'PDI', 'href' => '/admin/pdis', 'regra' => 'perm:pdi.visualizar'],
            ]],
            'recrutamento' => ['titulo' => 'Recrutamento e Seleção', 'abas' => [
                ['chave' => 'dashboard', 'label' => 'Dashboard', 'href' => '/admin/dashboard-recrutamento', 'regra' => 'perm:dashboard_recrutamento.visualizar'],
                ['chave' => 'solicitacoes', 'label' => 'Solicitações de Vaga', 'href' => '/admin/solicitacoes-vaga', 'regra' => 'pedidos_vaga'],
                ['chave' => 'vagas', 'label' => 'Vagas', 'href' => '/admin/vagas', 'regra' => 'staff_ou:vagas.visualizar'],
                ['chave' => 'candidaturas', 'label' => 'Candidaturas', 'href' => '/admin/candidaturas', 'regra' => 'staff_ou:candidaturas.visualizar'],
                ['chave' => 'pipeline', 'label' => 'Pipeline Kanban', 'href' => '/admin/pipeline', 'regra' => 'staff'],
                ['chave' => 'indicacoes', 'label' => 'Indicações', 'href' => '/admin/indicacoes', 'regra' => 'staff'],
                ['chave' => 'banco-talentos', 'label' => 'Banco de Talentos', 'href' => '/admin/banco-de-talentos', 'regra' => 'staff'], // BT-01; gate real: admin/RH + banco_talentos.visualizar (bypass central)
            ]],
            // Configurações → Integrações (2026-10): ver o comentário equivalente em definicao().
            'configuracoes' => ['titulo' => 'Configurações', 'abas' => [
                ['chave' => 'mensagens', 'label' => 'Mensagens', 'href' => '/admin/configuracoes/mensagens', 'regra' => 'perm:mensagens.visualizar'],
                ['chave' => 'integracoes', 'label' => 'Integrações', 'href' => '/admin/configuracoes/integracoes', 'regra' => 'staff_ou:recruitment_webhooks.visualizar'],
                ['chave' => 'sobre', 'label' => 'Sobre o sistema', 'href' => '/admin/configuracoes/sobre', 'regra' => 'admin_supervisor'],
            ]],
        ];
    }

    /**
     * Abas visíveis do módulo para o usuário atual (caminhos relativos). A aba da página em que o usuário JÁ está (`$ativa`)
     * sempre aparece — ele chegou nela, então o backend a permitiu — e vem marcada como `ativo`.
     *
     * `acessivel` = a regra da aba libera o usuário (a aba ATIVA pode aparecer sem ser acessível — ex.: RH no detalhe de um
     * usuário, que a role admin/rh abre mas cuja lista é só admin; nesse caso o topo a mostra sem link).
     *
     * @return array<int,array{chave:string,label:string,href:string,ativo:bool,acessivel:bool}>
     */
    public function abas(string $modulo, ?string $ativa = null): array
    {
        $saida = [];
        foreach ((self::definicaoAbas()[$modulo]['abas'] ?? []) as $aba) {
            $acessivel = $this->visivel($aba['regra']);
            if ($aba['chave'] === $ativa || $acessivel) {
                $saida[] = ['chave' => $aba['chave'], 'label' => $aba['label'], 'href' => $aba['href'], 'ativo' => $aba['chave'] === $ativa, 'acessivel' => $acessivel];
            }
        }
        return $saida;
    }

    /** Título do módulo e primeira aba visível (entrada lógica), para o breadcrumb. */
    public function entradaDoModulo(string $modulo): ?string
    {
        foreach ($this->abas($modulo) as $aba) {
            return $aba['href'];
        }
        return null;
    }

    /**
     * Cards do usuário atual: só módulos com pelo menos um destino visível, apontando para o primeiro visível.
     * Caminhos relativos (`/admin/...`): quem renderiza aplica o `$base`.
     *
     * @return array<int,array{chave:string,titulo:string,descricao:string,icone:string,href:string}>
     */
    public function modulos(): array
    {
        $cards = [];
        foreach (self::definicao() as $modulo) {
            foreach ($modulo['itens'] as $item) {
                if ($this->visivel($item['regra'])) {
                    $cards[] = [
                        'chave' => $modulo['chave'],
                        'titulo' => $modulo['titulo'],
                        'descricao' => $modulo['descricao'],
                        'icone' => $modulo['icone'],
                        'href' => $item['href'],
                    ];
                    break;
                }
            }
        }
        return $cards;
    }

    /** Destino visível ao usuário? (mesma lógica da sidebar — ver o cabeçalho da classe) */
    public function visivel(string $regra): bool
    {
        $adminOuSupervisor = $this->role === 'admin' || $this->supervisor;
        $staff = $adminOuSupervisor || $this->role === 'rh';
        $perm = fn(string $codigo): bool => (bool)($this->temPermissao)($codigo);

        // Etapa 2C.1: 'aberto' = rotas que só exigem a ROLE admin/rh/viewer; o Gestor NÃO entra nelas (acesso só ao explicitamente
        // autorizado) — mostrar o destino levaria a 403. Role desconhecida também não vê nada 'aberto'.
        if ($regra === 'aberto') {
            return $adminOuSupervisor || in_array($this->role, ['admin', 'rh', 'viewer'], true);
        }
        // Etapa 2C.1: 'aberto' para admin/RH/viewer (como sempre) OU qualquer permissão da lista (o Gestor entra só por permissão efetiva).
        // Uso: o hub Avaliações e Desenvolvimento, cuja landing só exige login e mostra cada seção conforme a permissão.
        if (str_starts_with($regra, 'aberto_ou_perm:')) {
            if ($adminOuSupervisor || in_array($this->role, ['admin', 'rh', 'viewer'], true)) {
                return true;
            }
            foreach (explode(',', substr($regra, 15)) as $codigo) {
                if ($perm(trim($codigo))) {
                    return true;
                }
            }
            return false;
        }
        if ($regra === 'admin_supervisor') {
            return $adminOuSupervisor;
        }
        if ($regra === 'staff') {
            return $staff;
        }
        if ($regra === 'pedidos_vaga') {
            if ($this->role === 'gestor') {
                // Etapa 2C.2B: o Gestor só vê o menu com permissão individual (nunca pelo flag pode_solicitar_vaga); o escopo é imposto no backend.
                return $perm('solicitacao_vaga.visualizar') || $perm('solicitacao_vaga.criar') || $perm('kanban_vagas.visualizar');
            }
            // 2026-10: usuarios.pode_solicitar_vaga precisa abrir o menu — é o mesmo flag que já
            // libera o backend (canCreate()). `vagas.criar` (outro módulo) deliberadamente NÃO
            // entra aqui.
            return $staff || $this->podeSolicitarVaga || $perm('solicitacao_vaga.visualizar') || $perm('solicitacao_vaga.criar') || $perm('kanban_vagas.visualizar');
        }
        if (str_starts_with($regra, 'staff_ou_gestor_perm:')) {
            return $staff || ($this->role === 'gestor' && $perm(substr($regra, 21)));
        }
        if (str_starts_with($regra, 'gestor_perm:')) {
            return $this->role === 'gestor' && $perm(substr($regra, 12));
        }
        if (str_starts_with($regra, 'perm:')) {
            return $perm(substr($regra, 5));
        }
        if (str_starts_with($regra, 'perm_qualquer:')) {
            foreach (explode(',', substr($regra, 14)) as $codigo) {
                if ($perm(trim($codigo))) {
                    return true;
                }
            }
            return false;
        }
        if (str_starts_with($regra, 'staff_ou:')) {
            return $staff || $perm(substr($regra, 9));
        }
        if (str_starts_with($regra, 'staff_ou_setor_gerenciado:')) {
            // Espelha EXATAMENTE AdminColaboradoresController::index(): staff OU (permissão E >=1
            // Setor Gerenciado) — setor principal/adicional de atuação nunca conta. `&&` já evita a
            // consulta de setores gerenciados quando a permissão nem existe.
            return $staff || ($perm(substr($regra, 26)) && ($this->temSetorGerenciado)());
        }
        return false; // regra desconhecida nunca libera nada
    }
}

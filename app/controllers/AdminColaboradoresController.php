<?php
class AdminColaboradoresController extends Controller
{
    public function index(): void
    {
        // Correção de autorização (2026-11): a listagem expõe salário individual, por isso
        // continua vedada a edição/exclusão/ações administrativas para quem não é admin/RH — mas
        // agora um "Gestor" (viewer com a permissão `colaboradores.visualizar` E pelo menos um
        // Setor Gerenciado em `usuario_setores_gerenciados`) pode CONSULTAR, só dentro do próprio
        // escopo, sem salário. Mesmo padrão já usado em AvaliacaoExperienciaService::escopoTotal()/
        // escopoSetores() — nenhum mecanismo paralelo, nenhum perfil novo armazenado.
        Auth::requireRole(['admin', 'rh', 'gestor', 'viewer']);

        $usuarioId = (int)($_SESSION['user_id'] ?? 0);
        // Etapa 2C.1: o escopo vem do RESOLVEDOR CENTRAL (EscopoSetorial) — global (admin/RH/Supervisor Geral), restrito aos
        // Setores Gerenciados (gestor) ou nenhum. Conjunto vazio de setores NUNCA vira "sem restrição".
        $escopo = EscopoSetorial::resolver(['id' => $usuarioId, 'role' => Auth::role()]);
        $ehGlobal = $escopo->ehGlobal();

        if (!$ehGlobal) {
            if ($escopo->semAutorizacao() || !Authorization::usuarioTemPermissao($usuarioId, 'colaboradores.visualizar')) {
                http_response_code(403);
                echo 'Acesso negado';
                return;
            }
        }

        // null = sem restrição (escopo global). Array = só os Setores Gerenciados do ator; [] quando ele não gerencia nenhum.
        $setoresGerenciados = $ehGlobal ? null : (new UsuarioSetoresGerenciadosService())->setoresDoUsuario($usuarioId);
        $codigosSetorPermitidos = $escopo->codigosOuNull();
        $podeVerSalario = $ehGlobal;
        $podeGerenciar = $ehGlobal;

        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = ctype_digit((string)($_GET['per_page'] ?? '')) ? (int)$_GET['per_page'] : 20;

        // Fonte oficial da tela: o espelho `colaboradores_metadados` (sincronizado do METADADOS).
        // A tabela hub legada `colaboradores` só é consultada via LEFT JOIN, para as ações que
        // ainda dependem de `colaboradores.id` (ver ColaboradorMetadadosConsultaRepository).
        // Filtros de múltipla seleção (`campo[]=a&campo[]=b`; o escalar `campo=a` dos links antigos continua valendo). Dentro do campo: OR;
        // entre campos: AND; vazio = sem restrição. O escopo de setor (`$codigosSetorPermitidos`) é aplicado depois, no repositório,
        // e nunca depende destes valores.
        $filtros = [
            'q' => Security::sanitizeString(is_string($_GET['q'] ?? null) ? $_GET['q'] : ''),
            'empresa' => self::filtroLista('empresa'),
            'setor' => self::filtroLista('setor'),
            'cargo' => self::filtroLista('cargo'),
            'situacao' => self::filtroLista('situacao'),
            'sexo' => self::filtroLista('sexo'),
            'situacao_metadados' => self::filtroLista('situacao_metadados'),
        ];

        $repo = new ColaboradorMetadadosConsultaRepository();
        $erro = null;
        try {
            $resultado = $repo->paginate($filtros, $page, $perPage, $codigosSetorPermitidos);
            $summary = $repo->summary($codigosSetorPermitidos);
            $opcoesFiltro = $repo->opcoesFiltro($codigosSetorPermitidos);
        } catch (Throwable $e) {
            Logger::exception($e, 'ERROR', ['controller' => __CLASS__, 'action' => __FUNCTION__]);
            $erro = 'Não foi possível carregar a base de colaboradores agora. Tente novamente em instantes.';
            $resultado = ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'per_page' => 20];
            $summary = [
                'contratos' => 0, 'ativos' => 0, 'desligados' => 0,
                'empresas' => 0, 'cargos_distintos' => 0, 'pessoas_distintas' => 0,
            ];
            $opcoesFiltro = ['empresas' => [], 'setores' => [], 'cargos' => []];
        }

        $this->view->render('admin/colaboradores/index', [
            'csrf' => Security::csrfToken(),
            'colaboradores' => $resultado['items'],
            'total' => $resultado['total'],
            'page' => $resultado['page'],
            'pages' => $resultado['pages'],
            'perPage' => $resultado['per_page'],
            'filters' => $filtros,
            'summary' => $summary,
            'opcoesFiltro' => $opcoesFiltro,
            'erro' => $erro,
            'flashError' => Security::sanitizeString($_GET['erro'] ?? ''),
            'flashSuccess' => Security::sanitizeString($_GET['ok'] ?? ''),
            'podeVerSalario' => $podeVerSalario,
            'podeGerenciar' => $podeGerenciar,
            'setoresGerenciados' => $setoresGerenciados,
        ], 'layouts/app-shell');
    }


    /** @return string[] valores do filtro de lista `$chave` na query string (escalar ou array), sem tags e sem repetições. */
    private static function filtroLista(string $chave): array
    {
        return ColaboradorMetadadosConsultaRepository::lista(
            array_map(
                static fn($v): string => Security::sanitizeString(is_scalar($v) ? (string)$v : ''),
                (array)($_GET[$chave] ?? [])
            )
        );
    }

    /**
     * Materializa (ou reaproveita, se já existir) a extensão local de um contrato oficial e
     * prossegue para a funcionalidade solicitada — corrige o bloqueio "Sem extensão local" que
     * impedia usar Acesso/Dados RH/Avaliações para um contrato oficial só porque nenhuma ação
     * havia sido feita nele antes. Idempotente e nunca usa CPF (ver ColaboradorExtensaoLocalService).
     */
    public function materializarExtensaoLocal(string $metadadosId): void
    {
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'CSRF inválido';
            return;
        }

        $resultado = ColaboradorExtensaoLocalService::obterOuCriar((int)$metadadosId);
        if (!($resultado['ok'] ?? false)) {
            redirect('/admin/colaboradores?erro=' . urlencode((string)($resultado['error'] ?? 'Não foi possível habilitar as ações locais para este contrato.')));
        }

        $localId = (int)$resultado['id'];
        $proximo = Security::sanitizeString($_POST['proximo'] ?? '');
        switch ($proximo) {
            case 'acesso':
                redirect('/admin/colaboradores/' . $localId . '/acesso');
                break;
            case 'avaliacoes':
                redirect('/admin/avaliacoes?colaborador_id=' . $localId);
                break;
            case 'rh':
            default:
                redirect('/admin/colaboradores/rh/editar/' . $localId);
                break;
        }
    }

    public function editRh(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        $dados = $this->buildEditRhViewData((int)$id);
        if ($dados === null) {
            http_response_code(404);
            echo 'Colaborador não encontrado.';
            return;
        }

        $this->view->render('admin/colaboradores/rh-form', $dados, 'layouts/app-shell');
    }

    /**
     * Integração (onboarding) do colaborador — Sprint "Integração do Colaborador". Dado
     * operacional do Portal, nunca escrito no METADADOS/colaboradores_metadados.
     */
    public function updateIntegracao(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        Authorization::requirePermissao('integracao_colaborador.editar');
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'CSRF inválido';
            return;
        }

        $colaborador = Colaborador::find((int)$id);
        if (!$colaborador) {
            http_response_code(404);
            echo 'Colaborador não encontrado.';
            return;
        }

        $payload = [
            'integracao_status' => Security::sanitizeString($_POST['integracao_status'] ?? 'pendente'),
            'integracao_data' => Security::sanitizeString($_POST['integracao_data'] ?? ''),
            'integracao_responsavel_usuario_id' => Security::sanitizeString($_POST['integracao_responsavel_usuario_id'] ?? ''),
        ];
        $result = Colaborador::updateIntegracao((int)$id, $payload);
        if (!($result['ok'] ?? false)) {
            redirect('/admin/colaboradores/rh/editar/' . (int)$id . '?erro=' . urlencode((string)($result['error'] ?? 'Falha ao salvar a integração.')));
        }

        redirect('/admin/colaboradores/rh/editar/' . (int)$id . '?ok=' . urlencode('Integração do colaborador atualizada.'));
    }

    /**
     * Gera a Pesquisa de Integração para este colaborador (idempotente — ver
     * PesquisaIntegracaoService::criarParaIntegracao()). Reaproveita a mesma permissão de escrita
     * de Integração (`integracao_colaborador.editar`) — é a mesma operação administrativa, não
     * uma capacidade nova. Renderiza a tela diretamente (em vez de redirecionar) para poder
     * exibir o link gerado UMA ÚNICA VEZ — o token bruto não é recuperável depois (mesmo padrão
     * de PasswordReset/PesquisaExperiencia).
     */
    public function gerarPesquisaIntegracao(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        Authorization::requirePermissao('integracao_colaborador.editar');
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'CSRF inválido';
            return;
        }

        $resultado = PesquisaIntegracaoService::criarParaIntegracao((int)$id);

        $dados = $this->buildEditRhViewData((int)$id);
        if ($dados === null) {
            http_response_code(404);
            echo 'Colaborador não encontrado.';
            return;
        }

        if (!($resultado['ok'] ?? false)) {
            $dados['error'] = (string)($resultado['error'] ?? 'Não foi possível gerar a pesquisa de integração.');
        } elseif (!($resultado['ja_existia'] ?? true) && !empty($resultado['token'])) {
            $baseUrl = rtrim((string)(Config::app()['base_url'] ?? ''), '/');
            $dados['linkPesquisaIntegracaoGerado'] = $baseUrl . '/integracao/' . $resultado['token'];
        }

        $this->view->render('admin/colaboradores/rh-form', $dados, 'layouts/app-shell');
    }


    /**
     * Libera manualmente a Entrevista de Desligamento (2026-10) — só Admin/RH (mesmo gate de
     * editRh/updateRh desta tela, nunca uma permissão nova). NÃO altera nenhum dado do colaborador
     * nem do METADADOS; só remove o bloqueio de elegibilidade (ver EntrevistaDesligamentoService::
     * elegibilidade()). Renderiza a mesma tela (mesmo padrão de gerarPesquisaIntegracao()) — sem
     * redirect, para a mensagem de sucesso/erro aparecer direto, sem depender de query string.
     */
    public function liberarEntrevistaDesligamento(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'CSRF inválido';
            return;
        }

        $colaborador = Colaborador::find((int)$id);
        $metadadosId = $colaborador['metadados_id'] ?? null;
        if ($colaborador === null || $metadadosId === null) {
            http_response_code(404);
            echo 'Colaborador não encontrado ou sem vínculo com o METADADOS.';
            return;
        }

        $resultado = (new EntrevistaDesligamentoService())->liberarManualmente((int)$metadadosId, (int)($_SESSION['user_id'] ?? 0), new DateTimeImmutable('now'));

        $dados = $this->buildEditRhViewData((int)$id);
        if ($dados === null) {
            http_response_code(404);
            echo 'Colaborador não encontrado.';
            return;
        }
        if (!($resultado['ok'] ?? false)) {
            $dados['error'] = (string)($resultado['error'] ?? 'Não foi possível liberar a Entrevista de Desligamento.');
        } else {
            $dados['flashSuccess'] = 'Entrevista de Desligamento liberada manualmente. Nenhum dado do METADADOS foi alterado.';
        }
        $this->view->render('admin/colaboradores/rh-form', $dados, 'layouts/app-shell');
    }

    /** Cancela a liberação manual (nunca a entrevista em si, se já tiver sido gerada — ver cancelar() do módulo). */
    public function cancelarLiberacaoEntrevistaDesligamento(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'CSRF inválido';
            return;
        }

        $colaborador = Colaborador::find((int)$id);
        $metadadosId = $colaborador['metadados_id'] ?? null;
        if ($colaborador === null || $metadadosId === null) {
            http_response_code(404);
            echo 'Colaborador não encontrado ou sem vínculo com o METADADOS.';
            return;
        }

        $resultado = (new EntrevistaDesligamentoService())->cancelarLiberacaoManual((int)$metadadosId, (int)($_SESSION['user_id'] ?? 0), new DateTimeImmutable('now'));

        $dados = $this->buildEditRhViewData((int)$id);
        if ($dados === null) {
            http_response_code(404);
            echo 'Colaborador não encontrado.';
            return;
        }
        if (!($resultado['ok'] ?? false)) {
            $dados['error'] = (string)($resultado['error'] ?? 'Não foi possível cancelar a liberação.');
        } else {
            $dados['flashSuccess'] = 'Liberação manual da Entrevista de Desligamento cancelada.';
        }
        $this->view->render('admin/colaboradores/rh-form', $dados, 'layouts/app-shell');
    }

    /**
     * Dados da tela "Editar dados RH"/Integração — extraído para ser reaproveitado por editRh()
     * (GET) e gerarPesquisaIntegracao() (POST, precisa re-renderizar a mesma tela).
     */
    private function buildEditRhViewData(int $id): ?array
    {
        $colaborador = Colaborador::find($id);
        if (!$colaborador) {
            return null;
        }

        // Seção "Integração" (Sprint "Integração do Colaborador") é permission-gated de verdade:
        // sem a permissão, o campo nem é passado à view — não é só esconder HTML.
        $podeVerIntegracao = Authorization::temPermissao('integracao_colaborador.visualizar');
        if (!$podeVerIntegracao) {
            unset($colaborador['integracao_status'], $colaborador['integracao_data'], $colaborador['integracao_responsavel_usuario_id'], $colaborador['integracao_responsavel_nome']);
        }

        $pesquisaIntegracao = null;
        if ($podeVerIntegracao && strtolower((string)($colaborador['integracao_status'] ?? '')) === 'realizada' && !empty($colaborador['integracao_data'])) {
            $pesquisaIntegracao = PesquisaIntegracao::findByColaboradorEData($id, (string)$colaborador['integracao_data']);
        }

        // Entrevista de Desligamento — liberação manual (2026-10; ajuste 2026-10). A seção NUNCA
        // desaparece silenciosamente: `entrevistaDesligamento` é SEMPRE um array (nunca null) nesta
        // tela — `disponivel` distingue "tem vínculo oficial válido com o METADADOS" (fluxo normal:
        // liberar/gerar) de "sem vínculo ou contrato não localizado" (estado informativo, sem botão
        // de liberar, nunca inventa vínculo por nome). A elegibilidade (gerar() já exige demissão
        // efetivada) só governa as AÇÕES internas, nunca se a seção aparece.
        $edRepo = new EntrevistaDesligamentoRepository();
        $metadadosId = $colaborador['metadados_id'] ?? null;
        $contratoEd = $metadadosId !== null ? $edRepo->buscarContrato((int)$metadadosId) : null;
        $entrevistaDesligamento = [
            'disponivel' => $contratoEd !== null,
            'elegibilidade' => $contratoEd !== null ? EntrevistaDesligamentoService::elegibilidade($contratoEd, DateHelper::hojeOperacional()) : null,
            'liberacao' => $contratoEd !== null && !empty($contratoEd['liberacao_ativa']) ? [
                'liberada_em' => $contratoEd['liberada_em'],
            ] : null,
            'entrevista_existente' => $contratoEd !== null ? $edRepo->buscarPorMetadadosId((int)$metadadosId) : null,
        ];

        return [
            'csrf' => Security::csrfToken(),
            'colaborador' => $colaborador,
            'error' => '',
            'podeVerIntegracao' => $podeVerIntegracao,
            'podeEditarIntegracao' => Authorization::temPermissao('integracao_colaborador.editar'),
            'usuariosOptions' => User::candidatosAprovador(0),
            'pesquisaIntegracao' => $pesquisaIntegracao,
            'linkPesquisaIntegracaoGerado' => '',
            'entrevistaDesligamento' => $entrevistaDesligamento,
            'flashError' => Security::sanitizeString($_GET['erro'] ?? ''),
            'flashSuccess' => Security::sanitizeString($_GET['ok'] ?? ''),
        ];
    }

    public function updateRh(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'CSRF inválido';
            return;
        }

        $colaborador = Colaborador::find((int)$id);
        if (!$colaborador) {
            http_response_code(404);
            echo 'Colaborador não encontrado.';
            return;
        }

        $payload = [
            'matricula' => Security::sanitizeString($_POST['matricula'] ?? ''),
            'codigo' => Security::sanitizeString($_POST['codigo'] ?? ''),
            'cpf' => Security::sanitizeString($_POST['cpf'] ?? ''),
            'salario_atual' => Security::sanitizeString($_POST['salario_atual'] ?? ''),
            'data_admissao' => Security::sanitizeString($_POST['data_admissao'] ?? ''),
            'data_inicio_cargo' => Security::sanitizeString($_POST['data_inicio_cargo'] ?? ''),
            'data_nascimento' => Security::sanitizeString($_POST['data_nascimento'] ?? ''),
            'data_demissao' => Security::sanitizeString($_POST['data_demissao'] ?? ''),
            'motivo_rescisao' => Security::sanitizeString($_POST['motivo_rescisao'] ?? ''),
        ];
        $result = Colaborador::updateRhData((int)$id, $payload);
        if (!($result['ok'] ?? false)) {
            $dados = $this->buildEditRhViewData((int)$id);
            if ($dados === null) {
                http_response_code(404);
                echo 'Colaborador não encontrado.';
                return;
            }
            $dados['error'] = $result['error'] ?? 'Falha ao atualizar os dados de RH do colaborador.';
            // Contrato oficial vinculado: os campos oficiais são somente leitura na view (vêm do
            // espelho, nunca do POST); só "Código" pode refletir a tentativa do usuário.
            if (!empty($dados['colaborador']['tem_extensao_oficial'])) {
                $dados['colaborador']['codigo'] = $payload['codigo'];
            } else {
                $dados['colaborador'] = array_merge($dados['colaborador'], $payload);
            }
            $this->view->render('admin/colaboradores/rh-form', $dados, 'layouts/app-shell');
            return;
        }

        redirect('/admin/colaboradores?ok=' . urlencode('Dados de RH do colaborador atualizados com sucesso.'));
    }

    /**
     * Tela de Acesso/Liderança de um colaborador oficial: vincula (ou cria) o usuário de login,
     * define os papéis do Portal (é líder / pode solicitar vaga / RH / líder imediato) e o estado
     * de acesso. Nada aqui é inferido do METADADOS.
     */
    public function acesso(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        $colaborador = Colaborador::find((int)$id);
        if (!$colaborador) {
            http_response_code(404);
            echo 'Colaborador não encontrado.';
            return;
        }

        $repo = new UsuarioColaboradorRepository();
        $vinculo = $repo->findByColaboradorId((int)$id);
        $usuario = $vinculo ? User::findById((int)$vinculo['usuario_id']) : null;

        $senhaTemp = $_SESSION['flash_acesso_senha_temp'] ?? null;
        unset($_SESSION['flash_acesso_senha_temp']);

        $this->view->render('admin/colaboradores/acesso', [
            'csrf' => Security::csrfToken(),
            'colaborador' => $colaborador,
            'vinculo' => $vinculo,
            'usuario' => $usuario,
            'lideres' => $repo->colaboradoresComAcessoAtivo(),
            'isAdmin' => strtolower(trim((string)(Auth::role() ?? ''))) === 'admin' || !empty($_SESSION['user_is_supervisor']),
            'senhaTemp' => is_string($senhaTemp) ? $senhaTemp : null,
            'flashError' => Security::sanitizeString($_GET['erro'] ?? ''),
            'flashSuccess' => Security::sanitizeString($_GET['ok'] ?? ''),
        ], 'layouts/app-shell');
    }

    public function updateAcesso(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'CSRF inválido';
            return;
        }
        $colaboradorId = (int)$id;
        $colaborador = Colaborador::find($colaboradorId);
        if (!$colaborador) {
            http_response_code(404);
            echo 'Colaborador não encontrado.';
            return;
        }

        $isAdmin = strtolower(trim((string)(Auth::role() ?? ''))) === 'admin' || !empty($_SESSION['user_is_supervisor']);
        $acao = Security::sanitizeString($_POST['acao'] ?? '');
        $repo = new UsuarioColaboradorRepository();
        $vinculo = $repo->findByColaboradorId($colaboradorId);
        $ip = Security::clientIp();
        $back = '/admin/colaboradores/' . $colaboradorId . '/acesso';

        $flagsFromPost = static function (array $post): array {
            $lider = ctype_digit((string)($post['lider_colaborador_id'] ?? '')) ? (int)$post['lider_colaborador_id'] : null;
            return [
                'is_gestor' => !empty($post['is_gestor']) ? 1 : 0,
                'is_rh' => !empty($post['is_rh']) ? 1 : 0,
                'pode_solicitar_vaga' => !empty($post['pode_solicitar_vaga']) ? 1 : 0,
                'lider_colaborador_id' => $lider,
            ];
        };

        try {
            if ($acao === 'criar_acesso' || $acao === 'vincular_existente') {
                if (!$isAdmin) {
                    http_response_code(403);
                    echo 'Apenas administradores podem criar ou vincular acessos.';
                    return;
                }
                $email = Security::sanitizeString($_POST['email'] ?? '');
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    redirect($back . '?erro=' . urlencode('Informe um e-mail válido para o acesso.'));
                }
                $supervisorEmail = (string)(Config::app()['security']['supervisor_email'] ?? '');
                if ($supervisorEmail !== '' && strcasecmp($email, $supervisorEmail) === 0) {
                    redirect($back . '?erro=' . urlencode('Este e-mail é reservado ao usuário Supervisor.'));
                }

                $existing = User::findByEmail($email);
                if ($acao === 'vincular_existente') {
                    if (!$existing) {
                        redirect($back . '?erro=' . urlencode('Nenhum usuário encontrado com esse e-mail.'));
                    }
                    $repo->vincular($colaboradorId, (int)$existing->id);
                    $repo->atualizarPapeis($colaboradorId, $flagsFromPost($_POST));
                    redirect($back . '?ok=' . urlencode('Usuário existente vinculado ao colaborador.'));
                }

                // criar_acesso
                if ($existing) {
                    redirect($back . '?erro=' . urlencode('Já existe um usuário com esse e-mail. Use "Vincular usuário existente".'));
                }
                $senhaTemp = self::senhaTemporaria();
                $usuarioId = User::create((string)$colaborador['nome'], $email, password_hash($senhaTemp, PASSWORD_BCRYPT), 'viewer');
                User::setActiveStatus($usuarioId, true);
                $repo->vincular($colaboradorId, $usuarioId);
                $repo->atualizarPapeis($colaboradorId, $flagsFromPost($_POST));
                $_SESSION['flash_acesso_senha_temp'] = $senhaTemp;
                Logger::info('Acesso de líder provisionado', ['colaborador_id' => $colaboradorId, 'usuario_id' => $usuarioId, 'ator' => (int)($_SESSION['user_id'] ?? 0)]);
                redirect($back . '?ok=' . urlencode('Acesso criado. Copie a senha temporária exibida e entregue ao líder.'));
            }

            if (!$vinculo) {
                redirect($back . '?erro=' . urlencode('Este colaborador ainda não tem acesso. Crie ou vincule um usuário primeiro.'));
            }

            if ($acao === 'atualizar') {
                $repo->atualizarPapeis($colaboradorId, $flagsFromPost($_POST));
                redirect($back . '?ok=' . urlencode('Permissões atualizadas.'));
            }

            if ($acao === 'reativar') {
                $repo->atualizarPapeis($colaboradorId, ['ativo' => 1]);
                redirect($back . '?ok=' . urlencode('Acesso reativado.'));
            }

            if ($acao === 'desativar_acesso') {
                $repo->atualizarPapeis($colaboradorId, ['ativo' => 0]);
                redirect($back . '?ok=' . urlencode('Acesso desativado. O vínculo e o histórico são preservados.'));
            }

            if ($acao === 'redefinir_senha') {
                if (!$isAdmin) {
                    http_response_code(403);
                    echo 'Apenas administradores podem redefinir senhas.';
                    return;
                }
                // Etapa 2A-bis: a conta vinculada só tem a senha redefinida (e é reativada) por quem a pode gerenciar pela hierarquia —
                // Administrador não toca em Supervisor Geral; RH nunca chega aqui; viewer/gestor nunca.
                $atorSenha = Autoridade::atorDaSessao();
                $alvoSenha = User::findById((int)$vinculo['usuario_id']);
                if (!$alvoSenha || !Autoridade::ehAdministrativo($atorSenha) || !Autoridade::podeGerenciar($atorSenha, $alvoSenha)) {
                    AuditLog::log($atorSenha?->id, $alvoSenha?->id, 'blocked_password_change', 'Tentativa bloqueada de redefinir senha (Colaboradores → Acesso)', Security::clientIp());
                    http_response_code(403);
                    echo 'Operação não permitida para esta conta.';
                    return;
                }
                $senhaTemp = self::senhaTemporaria();
                User::definirSenhaHash((int)$vinculo['usuario_id'], password_hash($senhaTemp, PASSWORD_BCRYPT));
                User::setActiveStatus((int)$vinculo['usuario_id'], true);
                AuditLog::log($atorSenha?->id, (int)$vinculo['usuario_id'], 'admin_password_change', 'Senha temporária gerada (Colaboradores → Acesso)', Security::clientIp());
                $_SESSION['flash_acesso_senha_temp'] = $senhaTemp;
                Logger::info('Senha de acesso de líder redefinida', ['colaborador_id' => $colaboradorId, 'usuario_id' => (int)$vinculo['usuario_id'], 'ator' => (int)($_SESSION['user_id'] ?? 0)]);
                redirect($back . '?ok=' . urlencode('Nova senha temporária gerada. Copie e entregue ao líder.'));
            }

            redirect($back . '?erro=' . urlencode('Ação não reconhecida.'));
        } catch (\RuntimeException $e) {
            redirect($back . '?erro=' . urlencode($e->getMessage()));
        } catch (\Throwable $e) {
            Logger::exception($e, 'ERROR', ['controller' => __CLASS__, 'action' => 'updateAcesso', 'colaborador_id' => $colaboradorId]);
            redirect($back . '?erro=' . urlencode('Falha ao atualizar o acesso do colaborador.'));
        }
    }

    /** Senha temporária forte, compatível com PasswordPolicy (>=12, maiúscula, minúscula, dígito, especial). */
    private static function senhaTemporaria(): string
    {
        $maiusculas = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $minusculas = 'abcdefghijkmnpqrstuvwxyz';
        $digitos = '23456789';
        $especiais = '!@#$%&*?';
        $todos = $maiusculas . $minusculas . $digitos . $especiais;
        $senha = $maiusculas[random_int(0, strlen($maiusculas) - 1)]
            . $minusculas[random_int(0, strlen($minusculas) - 1)]
            . $digitos[random_int(0, strlen($digitos) - 1)]
            . $especiais[random_int(0, strlen($especiais) - 1)];
        for ($i = 0; $i < 12; $i++) {
            $senha .= $todos[random_int(0, strlen($todos) - 1)];
        }
        return str_shuffle($senha);
    }
}

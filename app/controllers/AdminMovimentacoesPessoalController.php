<?php
class AdminMovimentacoesPessoalController extends Controller
{
    public function index(): void
    {
        Auth::requireRole(['admin', 'rh', 'gestor']);
        $this->exigirPermissaoDoGestor('movimentacao_pessoal.visualizar');
        $this->view->render('admin/movimentacoes_pessoal/index', [
            'items' => MovimentacaoPessoal::listForUser(
                (int)($_SESSION['user_id'] ?? 0),
                Auth::role(),
                !empty($_SESSION['user_is_supervisor'])
            ),
            'flashError' => Security::sanitizeString($_GET['erro'] ?? ''),
            'flashSuccess' => Security::sanitizeString($_GET['ok'] ?? ''),
        ], 'layouts/app-shell');
    }

    public function create(): void
    {
        Auth::requireRole(['admin', 'rh', 'gestor']);
        $this->exigirPermissaoDoGestor('movimentacao_pessoal.criar');
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $role = Auth::role();
        $isSupervisor = $this->supervisorEfetivo();
        if (!$this->canCreate($userId, $role, $isSupervisor)) {
            http_response_code(403);
            echo 'Apenas gestores, RH ou administradores podem registrar movimentações de pessoal.';
            return;
        }

        $this->view->render('admin/movimentacoes_pessoal/form', [
            'mode' => 'create',
            'csrf' => Security::csrfToken(),
            'form' => $this->defaultFormValues(),
            'record' => null,
            'dependencies' => MovimentacaoPessoal::formDependencies($userId, $isSupervisor),
            'error' => '',
            'success' => '',
            'canEditRh' => MovimentacaoPessoal::userCanEditRh($role, $isSupervisor),
            'currentRole' => $role,
            'currentUserId' => $userId,
            'isSupervisor' => $isSupervisor,
        ], 'layouts/app-shell');
    }

    public function store(): void
    {
        Auth::requireRole(['admin', 'rh', 'gestor']);
        $this->exigirPermissaoDoGestor('movimentacao_pessoal.criar');
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'CSRF inválido';
            return;
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $role = Auth::role();
        $isSupervisor = $this->supervisorEfetivo();
        if (!$this->canCreate($userId, $role, $isSupervisor)) {
            http_response_code(403);
            echo 'Apenas gestores, RH ou administradores podem registrar movimentações de pessoal.';
            return;
        }

        $action = (string)($_POST['submit_action'] ?? 'save_draft');
        if ($action === 'sign_manager') {
            $this->exigirPermissaoDoGestor('movimentacao_pessoal.assinar');
            $result = MovimentacaoPessoal::signManager($_POST, $userId, $isSupervisor, null, Security::clientIp());
            if ($result['ok'] ?? false) {
                redirect('/admin/movimentacoes-pessoal/' . (int)$result['id'] . '?ok=' . urlencode('Movimentação assinada pelo gestor e encaminhada ao RH.'));
            }
            $this->renderFormError('create', $_POST, $result['error'] ?? 'Falha ao assinar a movimentação.', $userId, $role, $isSupervisor);
            return;
        }

        $result = MovimentacaoPessoal::saveDraft($_POST, $userId, null, Security::clientIp(), $isSupervisor);
        if ($result['ok'] ?? false) {
            redirect('/admin/movimentacoes-pessoal/' . (int)$result['id'] . '?ok=' . urlencode('Rascunho salvo com sucesso.'));
        }

        $this->renderFormError('create', $_POST, $result['error'] ?? 'Falha ao salvar o rascunho.', $userId, $role, $isSupervisor);
    }

    public function show(string $id): void
    {
        Auth::requireRole(['admin', 'rh', 'gestor']);
        $this->exigirPermissaoDoGestor('movimentacao_pessoal.visualizar');
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $role = Auth::role();
        $isSupervisor = $this->supervisorEfetivo();
        $record = MovimentacaoPessoal::findAccessible((int)$id, $userId, $role, $isSupervisor);
        if (!$record) {
            http_response_code(404);
            echo 'Movimentação de pessoal não encontrada.';
            return;
        }

        $this->view->render('admin/movimentacoes_pessoal/form', [
            'mode' => 'show',
            'csrf' => Security::csrfToken(),
            'form' => $record,
            'record' => $record,
            'dependencies' => MovimentacaoPessoal::formDependencies($userId, $isSupervisor),
            'error' => Security::sanitizeString($_GET['erro'] ?? ''),
            'success' => Security::sanitizeString($_GET['ok'] ?? ''),
            'canEditRh' => MovimentacaoPessoal::userCanEditRh($role, $isSupervisor),
            'currentRole' => $role,
            'currentUserId' => $userId,
            'isSupervisor' => $isSupervisor,
        ], 'layouts/app-shell');
    }

    public function update(string $id): void
    {
        Auth::requireRole(['admin', 'rh', 'gestor']);
        $this->exigirPermissaoDoGestor('movimentacao_pessoal.editar');
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'CSRF inválido';
            return;
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $role = Auth::role();
        $isSupervisor = $this->supervisorEfetivo();
        $recordId = (int)$id;
        $action = (string)($_POST['submit_action'] ?? 'save_draft');

        if ($action === 'sign_manager') {
            $this->exigirPermissaoDoGestor('movimentacao_pessoal.assinar');
            $result = MovimentacaoPessoal::signManager($_POST, $userId, $isSupervisor, $recordId, Security::clientIp());
            if ($result['ok'] ?? false) {
                redirect('/admin/movimentacoes-pessoal/' . $recordId . '?ok=' . urlencode('Movimentação assinada pelo gestor e encaminhada ao RH.'));
            }
            redirect('/admin/movimentacoes-pessoal/' . $recordId . '?erro=' . urlencode((string)($result['error'] ?? 'Falha ao assinar como gestor.')));
        }

        $result = MovimentacaoPessoal::saveDraft($_POST, $userId, $recordId, Security::clientIp(), $isSupervisor);
        if ($result['ok'] ?? false) {
            redirect('/admin/movimentacoes-pessoal/' . $recordId . '?ok=' . urlencode('Rascunho atualizado com sucesso.'));
        }
        redirect('/admin/movimentacoes-pessoal/' . $recordId . '?erro=' . urlencode((string)($result['error'] ?? 'Falha ao atualizar o rascunho.')));
    }

    public function signRh(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'CSRF inválido';
            return;
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $role = Auth::role();
        $isSupervisor = $this->supervisorEfetivo();
        $result = MovimentacaoPessoal::signRh((int)$id, $userId, MovimentacaoPessoal::userCanEditRh($role, $isSupervisor), Security::clientIp());
        if ($result['ok'] ?? false) {
            redirect('/admin/movimentacoes-pessoal/' . (int)$id . '?ok=' . urlencode('Movimentação aprovada e assinada pelo RH.'));
        }
        redirect('/admin/movimentacoes-pessoal/' . (int)$id . '?erro=' . urlencode((string)($result['error'] ?? 'Falha ao assinar como RH.')));
    }

    private function renderFormError(string $mode, array $input, string $error, int $userId, ?string $role, bool $isSupervisor): void
    {
        $this->view->render('admin/movimentacoes_pessoal/form', [
            'mode' => $mode,
            'csrf' => Security::csrfToken(),
            'form' => $this->sanitizeFormInput($input),
            'record' => null,
            'dependencies' => MovimentacaoPessoal::formDependencies($userId, $isSupervisor),
            'error' => $error,
            'success' => '',
            'canEditRh' => MovimentacaoPessoal::userCanEditRh($role, $isSupervisor),
            'currentRole' => $role,
            'currentUserId' => $userId,
            'isSupervisor' => $isSupervisor,
        ], 'layouts/app-shell');
    }

    /** Supervisor só vale com a role admin (política central); o flag isolado nunca eleva rh/gestor/viewer. */
    private function supervisorEfetivo(): bool
    {
        return !empty($_SESSION['user_is_supervisor']) && strtolower((string)Auth::role()) === 'admin';
    }

    private function exigirPermissaoDoGestor(string $codigo): void
    {
        if (Auth::role() === 'gestor') {
            Authorization::requirePermissao($codigo);
        }
    }

    /** Perfil permitido + escopo oficial (Admin/RH/supervisor global; Gestor com Setores Gerenciados). O vínculo local de gestor não conta. */
    private function canCreate(int $userId, ?string $role, bool $isSupervisor): bool
    {
        if (!MovimentacaoPessoal::userCanCreate($role, $isSupervisor)) {
            return false;
        }
        return MovimentacaoPessoalColaboradorService::escopoDoAtor($userId, $isSupervisor)->enxergaAlgo();
    }

    /** GET /admin/movimentacoes-pessoal/colaboradores?q= — busca sob demanda (sem salário, sem CPF), só contratos ativos do escopo do ator. */
    public function buscarColaboradores(): void
    {
        Auth::requireRole(['admin', 'rh', 'gestor']);
        $this->exigirPermissaoDoGestor('movimentacao_pessoal.criar');
        header('Content-Type: application/json; charset=UTF-8');
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $isSupervisor = $this->supervisorEfetivo();
        if (!$this->canCreate($userId, Auth::role(), $isSupervisor)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Sem permissão.'], JSON_UNESCAPED_UNICODE);
            return;
        }
        try {
            $r = MovimentacaoPessoalColaboradorService::buscar(
                MovimentacaoPessoalColaboradorService::escopoDoAtor($userId, $isSupervisor),
                mb_substr(Security::sanitizeString($_GET['q'] ?? ''), 0, 80)
            );
        } catch (Throwable $e) {
            Logger::exception($e, 'ERROR', ['contexto' => 'Movimentação de Pessoal: busca de colaboradores']);
            http_response_code(503);
            echo json_encode(['ok' => false, 'error' => 'Lista de colaboradores temporariamente indisponível.'], JSON_UNESCAPED_UNICODE);
            return;
        }
        echo json_encode(['ok' => true] + $r, JSON_UNESCAPED_UNICODE);
    }

    /** GET /admin/movimentacoes-pessoal/colaboradores/{metadadosId} — detalhe INDIVIDUAL autorizado. Salário só para escopo global e se constar no cadastro oficial. */
    public function detalheColaborador(string $metadadosId): void
    {
        Auth::requireRole(['admin', 'rh', 'gestor']);
        $this->exigirPermissaoDoGestor('movimentacao_pessoal.criar');
        header('Content-Type: application/json; charset=UTF-8');
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $isSupervisor = $this->supervisorEfetivo();
        if (!$this->canCreate($userId, Auth::role(), $isSupervisor)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Sem permissão.'], JSON_UNESCAPED_UNICODE);
            return;
        }
        try {
            $escopo = MovimentacaoPessoalColaboradorService::escopoDoAtor($userId, $isSupervisor);
            $v = MovimentacaoPessoalColaboradorService::validar($escopo, ctype_digit($metadadosId) ? (int)$metadadosId : 0);
            if (!$v['ok']) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => $v['mensagem']], JSON_UNESCAPED_UNICODE);
                return;
            }
            $c = $v['contrato'];
            $catalogo = MovimentacaoPessoalColaboradorService::catalogoLocal($c);
            $mesesCargo = MovimentacaoPessoalColaboradorService::mesesDesde($c['data_inicio_cargo'] ?? null);
            $mesesEmpresa = MovimentacaoPessoalColaboradorService::mesesDesde($c['admissao'] ?? null);
            $salario = MovimentacaoPessoalColaboradorService::salarioOficial($c);
            $dados = [
                'metadados_id' => (int)$c['metadados_id'],
                'nome' => (string)$c['nome'],
                'matricula' => (string)($c['numero_contrato'] ?? ''),
                'cargo_atual_id' => $catalogo['cargo_id'],
                'cargo' => (string)($c['cargo'] ?? ''),
                'setor_id' => $catalogo['setor_id'],
                'setor' => (string)($c['setor'] ?? ''),
                'tempo_cargo_label' => MovimentacaoPessoalColaboradorService::rotuloMeses($mesesCargo),
                'tempo_empresa_label' => MovimentacaoPessoalColaboradorService::rotuloMeses($mesesEmpresa),
                'avaliacoes' => MovimentacaoPessoalColaboradorService::avaliacoes((int)$c['metadados_id']),
                'pode_ver_salario' => $escopo->ehGlobal(),
                'salario_informado' => $salario !== null,
            ];
            if ($escopo->ehGlobal() && $salario !== null) {
                $dados['salario_atual'] = $salario;
            }
            echo json_encode(['ok' => true, 'colaborador' => $dados], JSON_UNESCAPED_UNICODE);
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            Logger::exception($e, 'ERROR', ['contexto' => 'Movimentação de Pessoal: detalhe do colaborador']);
            http_response_code(503);
            echo json_encode(['ok' => false, 'error' => 'Dados do colaborador temporariamente indisponíveis.'], JSON_UNESCAPED_UNICODE);
        }
    }

    private function defaultFormValues(): array
    {
        return [
            'tipo_movimentacao' => '',
            'data_solicitacao' => date('d/m/Y'),
            'gestor_solicitante_usuario_id' => '',
            'setor_id' => '',
            'colaborador_id' => '',
            'colaborador_metadados_id' => '',
            'matricula_snapshot' => '',
            'cargo_atual_id' => '',
            'tempo_cargo_meses' => 0,
            'tempo_empresa_meses' => 0,
            'tempo_cargo_label' => '',
            'tempo_empresa_label' => '',
            'salario_atual_snapshot' => '',
            'novo_cargo_id' => '',
            'nova_area_setor_id' => '',
            'novo_salario' => '',
            'percentual_aumento' => '',
            'data_prevista_mudanca' => '',
            'justificativa' => '',
            'entregas_ultimos_6_meses' => '',
            'resultados_atingidos' => '',
            'avaliacao_desempenho_id' => '',
            'pronto_proximo_nivel' => '',
            'competencias_tecnicas' => '',
            'competencias_comportamentais' => '',
            'pontos_desenvolvimento' => '',
            'aumento_mensal' => '',
            'impacto_anual' => '',
            'existe_orcamento_aprovado' => '',
            'posicao_atual_sera' => '',
            'existe_candidato_interno' => '',
            'necessita_recrutamento_externo' => '',
            'existe_risco_perda' => '',
            'impacto_nao_aprovado' => '',
            'status_fluxo' => 'rascunho',
            'gestor_assinado_em' => '',
            'rh_assinado_em' => '',
            'data_decisao_br' => '',
            'auditoria' => [],
        ];
    }

    private function sanitizeFormInput(array $input): array
    {
        $data = $this->defaultFormValues();
        foreach ($data as $key => $value) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $data[$key] = is_array($input[$key]) ? array_map('strval', $input[$key]) : Security::sanitizeString((string)$input[$key]);
        }
        return $data;
    }
}

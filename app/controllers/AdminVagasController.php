<?php
class AdminVagasController extends Controller
{
    private EmpresaRepository $empresaRepository;

    public function __construct()
    {
        parent::__construct();
        RecruitmentWebhookSchemaService::ensureSchema();
        $this->empresaRepository = new EmpresaRepository();
    }

    public function index(): void
    {
        // Etapa 3.2C.1: listagem ADMINISTRATIVA de vagas = Admin/RH/Supervisor (global, todas as situações, inclusive rascunhos) ou Gestor com
        // `vagas.visualizar` EFETIVA (somente vagas publicadas dos Setores Gerenciados, projeção explícita, sem ações). O Viewer não entra
        // (perfil restrito aos dashboards autorizados; `vagas.visualizar` é incompatível com ele). A página pública de vagas não passa por aqui.
        Authorization::requireRoleOuPermissao(['admin', 'rh'], 'vagas.visualizar');
        $acesso = RecrutamentoLeituraSetorialService::paraVagas((int)($_SESSION['user_id'] ?? 0), !empty($_SESSION['user_is_supervisor']), Auth::role());
        if ($acesso['modo'] === RecrutamentoLeituraSetorialService::MODO_NEGADO) {
            http_response_code(403);
            echo 'Acesso negado';
            return;
        }
        $setorial = $acesso['modo'] === RecrutamentoLeituraSetorialService::MODO_SETORIAL;
        $vagas = $setorial ? Vaga::listarSetorial($acesso['escopo']) : Vaga::all();
        // VC-01: filtro de visibilidade (só Admin/RH, que são quem enxerga confidenciais) e situação do link de cada vaga confidencial.
        $filtroVisibilidade = '';
        $linksPorVaga = [];
        $suporteConfidencial = !$setorial && VagaVisibilidadeService::schemaSuporta() && VagaVisibilidadeService::podeGerenciar();
        if ($suporteConfidencial) {
            $f = (string)($_GET['visibilidade'] ?? '');
            $filtroVisibilidade = in_array($f, [VagaVisibilidadeService::PUBLICA, VagaVisibilidadeService::CONFIDENCIAL], true) ? $f : '';
            if ($filtroVisibilidade !== '') {
                $vagas = array_values(array_filter($vagas, static fn(array $v): bool => ($v['visibilidade'] ?? 'publica') === $filtroVisibilidade));
            }
            foreach ($vagas as $v) {
                if (($v['visibilidade'] ?? '') === VagaVisibilidadeService::CONFIDENCIAL) {
                    $linksPorVaga[(int)$v['id']] = VagaLinkConfidencialService::linkDaVaga((int)$v['id']);
                }
            }
        }
        $podeTalentos = !$setorial && $this->podeVerTalentos();
        $vagaCriada = $podeTalentos ? (int)($_SESSION['vaga_criada_id'] ?? 0) : 0;
        unset($_SESSION['vaga_criada_id']);
        $this->view->render('admin/vagas/index', [
            'podeTalentos' => $podeTalentos,
            'vagaCriada' => $vagaCriada,
            'vagas' => $vagas,
            'somenteLeitura' => $setorial,
            'suporteConfidencial' => $suporteConfidencial,
            'filtroVisibilidade' => $filtroVisibilidade,
            'linksPorVaga' => $linksPorVaga,
            'prontoLinks' => $suporteConfidencial ? VagaLinkConfidencialService::prontoParaLinks() : ['ok' => false, 'erro' => null],
            // Gestor sem Setor gerenciado: a lista vem vazia (escopo vazio nunca é global) — a tela explica o motivo.
            'semSetorGerenciado' => $setorial && $acesso['escopo']->codigos() === [],
            'flashSuccess' => Security::sanitizeString($_GET['ok'] ?? ''),
            'flashError' => Security::sanitizeString($_GET['erro'] ?? ''),
        ], 'layouts/app-shell');
    }

    public function create(): void
    {
        Auth::requireRole(['admin', 'rh']);
        $csrf = Security::csrfToken();
        $this->view->render('admin/vagas/form', [
            'csrf' => $csrf,
            'vaga' => null,
            'empresas' => $this->empresaRepository->allOptions(),
            'beneficiosCatalogo' => Beneficio::allActive(),
            'beneficioIdsSelecionados' => [],
        ] + $this->setorView(null) + $this->cargoView(null) + $this->visibilidadeView(null), 'layouts/app-shell');
    }

    public function store(): void
    {
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) { http_response_code(400); echo 'CSRF inválido'; return; }
        $data = [
            'titulo' => Security::sanitizeString($_POST['titulo'] ?? ''),
            'descricao' => Security::sanitizeString($_POST['descricao'] ?? ''),
            'requisitos' => Security::sanitizeString($_POST['requisitos'] ?? ''),
            'area' => Security::sanitizeString($_POST['area'] ?? ''),
            'local' => Security::sanitizeString($_POST['local'] ?? ''),
            'empresa_id' => $_POST['empresa_id'] ?? null,
            'ativo' => isset($_POST['ativo']) ? 1 : 0,
        ];
        $comVisibilidade = VagaVisibilidadeService::schemaSuporta() && VagaVisibilidadeService::podeGerenciar();
        if ($comVisibilidade) {
            $data['visibilidade'] = VagaVisibilidadeService::normalizar($_POST['visibilidade'] ?? '');
        }
        $beneficioIds = array_map('intval', $_POST['beneficio_ids'] ?? []);
        $postadoSetor = $_POST['setor_id'] ?? '';
        $postadoCargo = $_POST['cargo_id'] ?? '';
        $renderErro = function (string $erro) use ($data, $beneficioIds, $postadoSetor, $postadoCargo): void {
            $this->view->render('admin/vagas/form', [
                'csrf' => Security::csrfToken(),
                'vaga' => $data,
                'error' => $erro,
                'empresas' => $this->empresaRepository->allOptions(),
                'beneficiosCatalogo' => Beneficio::allActive(),
                'beneficioIdsSelecionados' => $beneficioIds,
            ] + $this->setorView(null, $postadoSetor) + $this->cargoView(null, $postadoCargo) + $this->visibilidadeView(null), 'layouts/app-shell');
        };
        if (!$data['titulo'] || !$data['descricao'] || !$data['requisitos']) {
            $renderErro('Preencha os campos obrigatórios');
            return;
        }
        // VC-01: vaga confidencial só nasce se o link exclusivo puder ser criado (chave + base_url configuradas) — nunca fica "confidencial sem link".
        if (($data['visibilidade'] ?? '') === VagaVisibilidadeService::CONFIDENCIAL) {
            $pronto = VagaLinkConfidencialService::prontoParaLinks();
            if (!$pronto['ok']) {
                $renderErro((string)$pronto['erro']);
                return;
            }
        }
        // Etapa 3.2A: setor responsável OBRIGATÓRIO e validado no servidor (nunca só pelo HTML): o id do POST é revalidado contra o cadastro oficial.
        $svc = new VagaSetorService();
        $validacaoSetor = $svc->validarParaCriacao($postadoSetor);
        if (!$validacaoSetor['ok']) {
            $renderErro((string)$validacaoSetor['error']);
            return;
        }
        if (VagaCargoService::schemaSuportaCargo()) {
            $validacaoCargo = (new VagaCargoService())->validar($postadoCargo, null, $validacaoSetor['setor_id'] ?? null);
            if (!$validacaoCargo['ok']) {
                $renderErro((string)$validacaoCargo['error']);
                return;
            }
            $data['cargo_id'] = $validacaoCargo['cargo_id'];
        }
        try {
            $this->assertEmpresaValida($data['empresa_id']);
            $data['setor_id'] = $validacaoSetor['setor_id'];
            $vagaId = Vaga::create($data);
            if (($data['visibilidade'] ?? '') === VagaVisibilidadeService::CONFIDENCIAL) {
                $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;
                VagaVisibilidadeService::auditar($vagaId, 'vaga_confidencial_criada', $uid, 'ativo=' . (int)$data['ativo']);
                $link = VagaLinkConfidencialService::garantirLink($vagaId, $uid);
                if (!$link['ok']) {
                    // sem link a vaga não pode ficar publicada: nunca expor por engano
                    Database::conn()->prepare('UPDATE vagas SET ativo = 0, recebimento_confidencial = 0 WHERE id = ?')->execute([$vagaId]);
                    throw new RuntimeException('A vaga foi salva como rascunho confidencial, mas o link exclusivo não pôde ser criado: ' . (string)$link['erro']);
                }
            }
            $_SESSION['vaga_criada_id'] = $vagaId; // a listagem oferece a consulta de talentos compatíveis
            Vaga::syncBeneficios($vagaId, $beneficioIds);
            if ($validacaoSetor['setor_id'] !== null) {
                $svc->registrarAlteracao($vagaId, null, $validacaoSetor['setor_id'], (int)($_SESSION['user_id'] ?? 0) ?: null, Security::clientIp(), 'definido');
            }
            redirect('/admin/vagas');
        } catch (Throwable $e) {
            $renderErro($e->getMessage());
        }
    }

    public function edit(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        $vaga = Vaga::find((int)$id);
        if (!$vaga) { http_response_code(404); echo 'Vaga não encontrada'; return; }
        $csrf = Security::csrfToken();
        $this->view->render('admin/vagas/form', [
            'csrf' => $csrf,
            'vaga' => $vaga,
            'empresas' => $this->empresaRepository->allOptions(),
            'beneficiosCatalogo' => Beneficio::allActive(),
            'beneficioIdsSelecionados' => Vaga::beneficioIdsSelecionados((int)$vaga['id']),
            'talentos' => $this->resumoTalentos($vaga),
        ] + $this->setorView($vaga) + $this->cargoView($vaga) + $this->visibilidadeView($vaga), 'layouts/app-shell');
    }

    public function update(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) { http_response_code(400); echo 'CSRF inválido'; return; }
        $data = [
            'titulo' => Security::sanitizeString($_POST['titulo'] ?? ''),
            'descricao' => Security::sanitizeString($_POST['descricao'] ?? ''),
            'requisitos' => Security::sanitizeString($_POST['requisitos'] ?? ''),
            'area' => Security::sanitizeString($_POST['area'] ?? ''),
            'local' => Security::sanitizeString($_POST['local'] ?? ''),
            'empresa_id' => $_POST['empresa_id'] ?? null,
            'ativo' => isset($_POST['ativo']) ? 1 : 0,
        ];
        $beneficioIds = array_map('intval', $_POST['beneficio_ids'] ?? []);
        $atual = Vaga::find((int)$id);
        if (!$atual) { http_response_code(404); echo 'Vaga não encontrada'; return; }
        // VC-01: visibilidade só muda por Admin/RH; mudar com a vaga publicada exige confirmação explícita (sai do/entra no site).
        $visibilidadeAtual = (string)($atual['visibilidade'] ?? VagaVisibilidadeService::PUBLICA);
        $visibilidadeNova = $visibilidadeAtual;
        if (VagaVisibilidadeService::schemaSuporta() && VagaVisibilidadeService::podeGerenciar() && isset($_POST['visibilidade'])) {
            $visibilidadeNova = VagaVisibilidadeService::normalizar($_POST['visibilidade']);
            $data['visibilidade'] = $visibilidadeNova;
        }
        $mudouVisibilidade = $visibilidadeNova !== $visibilidadeAtual;
        $postadoSetor = $_POST['setor_id'] ?? '';
        $svc = new VagaSetorService();
        // Etapa 3.2A: o setor ATUAL vem do banco (nunca do POST); trocar o setor de vaga com candidaturas exige confirmação explícita;
        // vaga originada de solicitação nunca diverge do setor da solicitação.
        $validacaoSetor = $svc->validarParaEdicao($atual, $postadoSetor, !empty($_POST['confirmar_mudanca_setor']));
        try {
            if (!$validacaoSetor['ok']) {
                throw new InvalidArgumentException((string)$validacaoSetor['error']);
            }
            if ($mudouVisibilidade) {
                if ($visibilidadeNova === VagaVisibilidadeService::PUBLICA && empty($_POST['confirmar_visibilidade'])) {
                    // sempre exige confirmação: a vaga passa a ser divulgada publicamente (e o link exclusivo é invalidado)
                    throw new InvalidArgumentException('Ao tornar a vaga pública ela será divulgada publicamente no site e o link exclusivo deixará de funcionar. Marque a confirmação para continuar.');
                }
                if ($visibilidadeNova === VagaVisibilidadeService::CONFIDENCIAL && VagaVisibilidadeService::estaAberta($atual) && empty($_POST['confirmar_visibilidade'])) {
                    throw new InvalidArgumentException('Esta vaga está publicada: ao torná-la confidencial ela sai do site e a divulgação passa a ser só pelo link exclusivo. Marque a confirmação para continuar.');
                }
                if ($visibilidadeNova === VagaVisibilidadeService::CONFIDENCIAL && !empty($atual['solicitacao_vaga_id']) && empty($_POST['confirmar_origem_solicitacao'])) {
                    throw new InvalidArgumentException('A solicitação de origem permanece visível aos usuários autorizados no fluxo de aprovação. Para processos totalmente sigilosos, crie uma vaga diretamente pelo RH. Marque a confirmação para continuar.');
                }
                if ($visibilidadeNova === VagaVisibilidadeService::CONFIDENCIAL) {
                    $pronto = VagaLinkConfidencialService::prontoParaLinks();
                    if (!$pronto['ok']) {
                        throw new InvalidArgumentException((string)$pronto['erro']);
                    }
                }
            }
            $this->assertEmpresaValida($data['empresa_id']);
            if (VagaSetorService::schemaSuportaSetor()) {
                $data['setor_id'] = $validacaoSetor['setor_id'];
            }
            // Cargo só é tocado quando o campo vem no formulário (vaga de solicitação usa o da solicitação e não o envia).
            // Trocar o setor revalida também o cargo atual (um cargo local autorizado em outro setor não acompanha a vaga).
            $cargoAtual = !empty($atual['cargo_id']) ? (int)$atual['cargo_id'] : null;
            $cargoPostado = $_POST['cargo_id'] ?? (!empty($validacaoSetor['mudou']) && $cargoAtual !== null ? (string)$cargoAtual : null);
            if ($cargoPostado !== null && empty($atual['solicitacao_vaga_id']) && VagaCargoService::schemaSuportaCargo()) {
                $setorAtualId = isset($atual['setor_id']) && $atual['setor_id'] !== null && $atual['setor_id'] !== '' ? (int)$atual['setor_id'] : null;
                $validacaoCargo = (new VagaCargoService())->validar($cargoPostado, $cargoAtual, $validacaoSetor['setor_id'] ?? null, $setorAtualId);
                if (!$validacaoCargo['ok']) {
                    throw new InvalidArgumentException((string)$validacaoCargo['error']);
                }
                $data['cargo_id'] = $validacaoCargo['cargo_id'];
            }
            // Ativação (rascunho/inativa -> ativa): a autorização do cargo LOCAL é revalidada na mesma transação que grava (linha travada).
            $ativando = (int)$data['ativo'] === 1 && !VagaVisibilidadeService::estaAberta($atual);
            RecruitmentWebhookSchemaService::ensureSchema(); // DDL (se houver) antes da transação: ele faria commit implícito
            $pdo = Database::conn();
            $pdo->beginTransaction();
            try {
                // cargo removido nesta mesma edição (sem cargo) não tem o que revalidar
                if ($ativando && !(array_key_exists('cargo_id', $data) && $data['cargo_id'] === null)) {
                    $pdo->prepare('SELECT ativo FROM vagas WHERE id = ? FOR UPDATE')->execute([(int)$id]);
                    $permitido = (new VagaCargoService())->podeAtivar(
                        $atual,
                        isset($data['cargo_id']) ? (int)$data['cargo_id'] : null,
                        isset($data['setor_id']) && $data['setor_id'] !== null ? (int)$data['setor_id'] : null
                    );
                    if (!$permitido['ok']) {
                        throw new InvalidArgumentException((string)$permitido['error']);
                    }
                }
                if (!Vaga::update((int)$id, $data)) { throw new RuntimeException('Falha ao atualizar'); }
                Vaga::syncBeneficios((int)$id, $beneficioIds);
                $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;
                if ($visibilidadeNova === VagaVisibilidadeService::CONFIDENCIAL) {
                    $link = VagaLinkConfidencialService::garantirLink((int)$id, $uid);
                    if (!$link['ok']) {
                        throw new RuntimeException((string)$link['erro']);
                    }
                } elseif ($mudouVisibilidade) {
                    VagaLinkConfidencialService::revogarTodos((int)$id, $uid, 'vaga voltou a ser pública');
                }
                if ($mudouVisibilidade) {
                    VagaVisibilidadeService::auditar((int)$id, 'visibilidade_alterada', $uid, $visibilidadeAtual . ' -> ' . $visibilidadeNova);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }            if (VagaSetorService::schemaSuportaSetor() && ($validacaoSetor['mudou'] || $validacaoSetor['regularizou'])) {
                $svc->registrarAlteracao((int)$id, $validacaoSetor['anterior'], $validacaoSetor['setor_id'], (int)($_SESSION['user_id'] ?? 0) ?: null, Security::clientIp(), $validacaoSetor['mudou'] ? 'alterado' : 'regularizado');
            }
            redirect('/admin/vagas');
        } catch (Throwable $e) {
            $data['id'] = (int)$id;
            $data['setor_id'] = $atual['setor_id'] ?? null;
            $data['solicitacao_vaga_id'] = $atual['solicitacao_vaga_id'] ?? null;
            $data['visibilidade'] = $visibilidadeAtual;
            $this->view->render('admin/vagas/form', [
                'csrf' => Security::csrfToken(),
                'vaga' => $data,
                'error' => $e->getMessage(),
                'empresas' => $this->empresaRepository->allOptions(),
                'beneficiosCatalogo' => Beneficio::allActive(),
                'beneficioIdsSelecionados' => $beneficioIds,
            ] + $this->setorView($data, $postadoSetor) + $this->visibilidadeView($atual) + $this->cargoView($atual, $_POST['cargo_id'] ?? null) + ['setorMudancaPendente' => !empty($validacaoSetor['mudou'])], 'layouts/app-shell');
        }
    }

    public function delete(string $id): void
    {
        // Bloco 4 (2026-10, pedido do RH): ver AdminAvaliacoesController::delete().
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) { http_response_code(400); echo 'CSRF inválido'; return; }
        if (!VagaVisibilidadeService::usuarioPodeVerVagaId((int)$id)) { http_response_code(404); echo 'Vaga não encontrada'; return; } // VC-01
        $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;
        if (VagaVisibilidadeService::vagaIdEhConfidencial((int)$id)) {
            VagaVisibilidadeService::auditar((int)$id, 'vaga_confidencial_excluida', $uid);
        }
        Vaga::delete((int)$id);
        redirect('/admin/vagas');
    }

    /**
     * Publica um rascunho de vaga (originado de Solicitação de Vaga aprovada): `ativo = 1`,
     * `publicada_em` carimbado. A partir daí a vaga aparece na página pública. Idempotente.
     */
    public function publicar(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) { http_response_code(400); echo 'CSRF inválido'; return; }

        if (!VagaVisibilidadeService::usuarioPodeVerVagaId((int)$id)) { http_response_code(404); echo 'Vaga não encontrada'; return; } // VC-01
        $result = (new SolicitacaoVagaPublicacaoService())->publicar(
            (int)$id,
            (int)($_SESSION['user_id'] ?? 0) ?: null,
            Security::clientIp()
        );
        if (!($result['ok'] ?? false)) {
            redirect('/admin/vagas?erro=' . urlencode((string)($result['error'] ?? 'Falha ao publicar a vaga.')));
        }
        $msg = ($result['ja_publicada'] ?? false) ? 'Esta vaga já estava publicada.' : 'Vaga publicada. Já está no site.';
        redirect('/admin/vagas?ok=' . urlencode($msg));
    }

    // ---- VC-01: gerenciamento do link exclusivo (Admin/RH; POST + CSRF; o token nunca vai no HTML da listagem) ----

    private function guardaLink(string $id): ?array
    {
        Auth::requireRole(['admin', 'rh']);
        if (!VagaVisibilidadeService::podeGerenciar()) { http_response_code(403); echo 'Acesso negado'; return null; } // supervisor de outra role não entra
        $vaga = Vaga::find((int)$id);
        if (!$vaga || ($vaga['visibilidade'] ?? '') !== VagaVisibilidadeService::CONFIDENCIAL) { http_response_code(404); echo 'Vaga não encontrada'; return null; }
        return $vaga;
    }

    /** Devolve a URL do link para o botão "Copiar link" (JSON, sem cache). */
    public function linkCopiar(string $id): void
    {
        $vaga = $this->guardaLink($id);
        if ($vaga === null) { return; }
        header('Content-Type: application/json');
        header('Cache-Control: no-store, private');
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) { http_response_code(400); echo json_encode(['ok' => false, 'erro' => 'Sessão expirada. Recarregue a página.']); return; }
        $link = VagaLinkConfidencialService::linkDaVaga((int)$vaga['id']);
        if ($link === null) { echo json_encode(['ok' => false, 'erro' => 'Esta vaga ainda não tem link. Use "Gerar novo link".']); return; }
        $url = VagaLinkConfidencialService::urlParaCopiar((int)$vaga['id']);
        if ($url === null) { echo json_encode(['ok' => false, 'erro' => 'Não foi possível recuperar o link. Gere um novo link.']); return; }
        VagaVisibilidadeService::auditar((int)$vaga['id'], 'link_copiado', (int)($_SESSION['user_id'] ?? 0) ?: null);
        echo json_encode(['ok' => true, 'url' => $url, 'situacao' => $link['situacao']]);
    }

    /** Abre o formulário público do link (para o RH conferir). Só enquanto o link está ativo e a vaga publicada. */
    public function linkFormulario(string $id): void
    {
        $vaga = $this->guardaLink($id);
        if ($vaga === null) { return; }
        header('Cache-Control: no-store, private');
        $link = VagaLinkConfidencialService::linkDaVaga((int)$vaga['id']);
        $url = VagaLinkConfidencialService::urlParaCopiar((int)$vaga['id']);
        if ($link === null || $link['situacao'] !== VagaLinkConfidencialService::ATIVO || !VagaVisibilidadeService::estaAberta($vaga) || $url === null) {
            redirect('/admin/vagas?erro=' . urlencode('O formulário só abre com o link ativo e a vaga publicada.'));
        }
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $url, true, 302);
    }

    public function linkSuspender(string $id): void { $this->alterarLink($id, 'suspender'); }
    public function linkReativar(string $id): void { $this->alterarLink($id, 'reativar'); }
    public function linkRegenerar(string $id): void { $this->alterarLink($id, 'regenerar'); }

    private function alterarLink(string $id, string $acao): void
    {
        $vaga = $this->guardaLink($id);
        if ($vaga === null) { return; }
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) { http_response_code(400); echo 'CSRF inválido'; return; }
        $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;
        $vagaId = (int)$vaga['id'];
        if ($acao === 'regenerar') {
            $r = VagaLinkConfidencialService::regenerar($vagaId, $uid);
            $okMsg = 'Novo link gerado. O link anterior deixou de funcionar.';
        } elseif ($acao === 'suspender') {
            $r = VagaLinkConfidencialService::alterarSituacao($vagaId, VagaLinkConfidencialService::SUSPENSO, $uid);
            $okMsg = 'Divulgação suspensa. O link não aceita candidaturas até ser reativado.';
        } else {
            $r = VagaLinkConfidencialService::alterarSituacao($vagaId, VagaLinkConfidencialService::ATIVO, $uid);
            $okMsg = 'Divulgação reativada. O mesmo link voltou a funcionar.';
        }
        redirect('/admin/vagas?' . ($r['ok'] ? 'ok=' . urlencode($okMsg) : 'erro=' . urlencode((string)$r['erro'])));
    }

    /** Dados do campo "Visibilidade" do formulário (só Admin/RH, e só com a migration aplicada). */
    private function visibilidadeView(?array $vaga): array
    {
        $suporta = VagaVisibilidadeService::schemaSuporta() && VagaVisibilidadeService::podeGerenciar();
        if (!$suporta) {
            return ['visibilidadeSuportada' => false];
        }
        $id = isset($vaga['id']) ? (int)$vaga['id'] : 0;
        return [
            'visibilidadeSuportada' => true,
            'visibilidadeAtual' => (string)($vaga['visibilidade'] ?? VagaVisibilidadeService::PUBLICA),
            'visibilidadeHistorico' => $id > 0 ? VagaVisibilidadeService::historico($id, 10) : [],
            'visibilidadeProntoLinks' => VagaLinkConfidencialService::prontoParaLinks(),
            'visibilidadeVagaPublicada' => $id > 0 && VagaVisibilidadeService::estaAberta($vaga),
            'visibilidadeComSolicitacao' => !empty($vaga['solicitacao_vaga_id']),
        ];
    }

    /**
     * BT-02 — talentos do Banco de Talentos potencialmente compatíveis com a vaga (somente leitura). Dado pessoal nominal:
     * Admin/RH com `banco_talentos.visualizar`. Não cria candidatura, não convida e não altera cadastro.
     */
    public function talentos(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        Authorization::requirePermissao('banco_talentos.visualizar');
        if (!BancoTalentosRepository::disponivel()) {
            http_response_code(503);
            echo 'O Banco de Talentos ainda não está disponível neste ambiente (migration pendente).';
            return;
        }
        $vaga = Vaga::find((int)$id);
        if (!$vaga) { http_response_code(404); echo 'Vaga não encontrada'; return; }
        $service = new BancoTalentosCompatibilidadeService();
        $contexto = $service->contexto($vaga);
        $corresp = is_string($_GET['correspondencia'] ?? null) ? $_GET['correspondencia'] : '';
        $filtros = [
            'q' => mb_substr(Security::sanitizeString($_GET['q'] ?? ''), 0, 120),
            'correspondencia' => isset(BancoTalentosCompatibilidadeService::FILTROS[$corresp]) ? $corresp : '',
        ];
        $pagina = max(1, (int)($_GET['pagina'] ?? 1));
        $resultado = $service->buscar($contexto, $filtros, $pagina, 20);
        if (!headers_sent()) {
            header('Cache-Control: private, no-store');
        }
        $this->view->render('admin/vagas/talentos', [
            'vaga' => $vaga, 'contexto' => $contexto, 'resultado' => $resultado,
            'filtros' => $filtros, 'pagina' => $pagina, 'porPagina' => 20,
        ], 'layouts/app-shell');
    }

    private function podeVerTalentos(): bool
    {
        return in_array(Auth::role(), ['admin', 'rh'], true) && Authorization::temPermissao('banco_talentos.visualizar') && BancoTalentosRepository::disponivel();
    }

    /** Resumo (sem dado nominal) exibido na edição da vaga; null quando quem edita não pode ver o Banco de Talentos. */
    private function resumoTalentos(array $vaga): ?array
    {
        if (!$this->podeVerTalentos()) {
            return null;
        }
        $service = new BancoTalentosCompatibilidadeService();
        $contexto = $service->contexto($vaga);
        $r = $service->buscar($contexto, [], 1, 1);
        return ['contexto' => $contexto, 'total' => $r['total'], 'indisponiveis' => $r['indisponiveis']];
    }

    /** Dados do campo "Cargo oficial" do formulário (BT-02). */
    private function cargoView(?array $vaga, mixed $postado = null): array
    {
        $service = new VagaCargoService();
        $efetivo = $vaga !== null ? $service->efetivo($vaga) : ['id' => null, 'nome' => null, 'origem' => null];
        if ($efetivo['origem'] === 'solicitacao') {
            return ['cargoDaSolicitacao' => $efetivo['nome']];
        }
        if (!VagaCargoService::schemaSuportaCargo()) {
            return [];
        }
        $atual = !empty($vaga['cargo_id']) ? (int)$vaga['cargo_id'] : null;
        return [
            'cargoOpcoes' => $service->opcoes($atual),
            'cargoLocaisPorSetor' => $service->opcoesLocaisPorSetor(),
            'cargoSelecionado' => $postado !== null ? (is_scalar($postado) && ctype_digit((string)$postado) ? (int)$postado : null) : $atual,
        ];
    }

    /**
     * Dados do campo "Setor responsável" para o formulário (Etapa 3.2A): setores oficiais ativos + o setor atual da vaga (mesmo que
     * hoje inativo, para não sumir) + dependências que tornam a troca sensível. A tela só reflete; a validação é do VagaSetorService.
     */
    private function setorView(?array $vaga, mixed $postado = null): array
    {
        if (!VagaSetorService::schemaSuportaSetor()) {
            return ['setorAtivoNoSchema' => false];
        }
        $svc = new VagaSetorService();
        $opcoes = [];
        foreach ($svc->setoresElegiveis() as $o) {
            $opcoes[(int)$o['id']] = VagaSetorService::rotulo($o);
        }
        $atual = isset($vaga['setor_id']) && $vaga['setor_id'] !== null && $vaga['setor_id'] !== '' ? (int)$vaga['setor_id'] : null;
        if ($atual !== null && !isset($opcoes[$atual])) {
            $s = $svc->setorPorId($atual);
            if ($s !== null) {
                $opcoes[$atual] = VagaSetorService::rotulo($s) . ' (inativo/fora do cadastro oficial)';
            }
        }
        $vagaId = isset($vaga['id']) ? (int)$vaga['id'] : 0;
        $deps = $vagaId > 0 ? $svc->dependencias($vagaId) : ['candidaturas' => 0, 'solicitacao' => false, 'beneficios' => 0];
        $solicitacaoSetor = $deps['solicitacao'] && !empty($vaga['solicitacao_vaga_id']) ? $svc->setorDaSolicitacao((int)$vaga['solicitacao_vaga_id']) : null;
        if ($solicitacaoSetor !== null && !isset($opcoes[$solicitacaoSetor]) && ($s = $svc->setorPorId($solicitacaoSetor)) !== null) {
            $opcoes[$solicitacaoSetor] = VagaSetorService::rotulo($s);
        }
        return [
            'setorAtivoNoSchema' => true,
            'setorOpcoes' => $opcoes,
            'setorSelecionado' => $postado !== null ? (ctype_digit((string)$postado) && (int)$postado > 0 ? (int)$postado : null) : $atual,
            'setorAtualId' => $atual,
            'setorDependencias' => $deps,
            'setorDaSolicitacao' => $solicitacaoSetor,
        ];
    }

    private function assertEmpresaValida($empresaId): void
    {
        if ($empresaId === null || $empresaId === '') {
            return;
        }
        $normalized = (int)$empresaId;
        if ($normalized <= 0 || !$this->empresaRepository->exists($normalized)) {
            throw new InvalidArgumentException('Empresa inválida para vincular à vaga.');
        }
    }
}

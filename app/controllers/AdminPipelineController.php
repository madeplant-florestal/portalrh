<?php
class AdminPipelineController extends Controller
{
    public function index(): void
    {
        // Kanban de CANDIDATOS (nome/CPF/etapa): só admin/RH (Etapa 2A); pipeline.visualizar não abre mais a tela para viewer.
        Auth::requireRole(['admin', 'rh']);

        $vagaId = isset($_GET['vaga_id']) ? (int)$_GET['vaga_id'] : null;
        $setorIdRaw = trim((string)($_GET['setor_id'] ?? ''));
        $setorId = $setorIdRaw === Candidatura::SETOR_NAO_INFORMADO ? Candidatura::SETOR_NAO_INFORMADO : ($setorIdRaw !== '' ? (int)$setorIdRaw : null);

        $stages = PipelineStage::all();

        $filters = [];
        if ($vagaId) {
            $filters['vaga_id'] = $vagaId;
        }
        if ($setorId !== null) {
            $filters['setor_id'] = $setorId;
        }
        $candidaturas = Candidatura::all($filters);

        $kanban = [];
        foreach ($stages as $stage) {
            $kanban[$stage['id']] = [
                'stage' => $stage,
                'items' => []
            ];
        }

        foreach ($candidaturas as $c) {
            $sid = $c['stage_id'] ?? PipelineStage::defaultStageId(); // Rede de segurança para candidaturas legadas sem etapa atribuída
            if (isset($kanban[$sid])) {
                $kanban[$sid]['items'][] = $c;
            } else {
                $first = array_key_first($kanban);
                $kanban[$first]['items'][] = $c;
            }
        }

        $vagas = Vaga::all();
        $setores = Candidatura::setoresDisponiveis();

        // Banco de Talentos (BT-01): coluna própria de cadastros espontâneos DISPONÍVEIS (com filtro de vaga, sem quem já está nela) e só para
        // quem tem banco_talentos.visualizar. Só vira candidatura quando o RH movimenta o talento para uma vaga/etapa. Só a ausência do módulo
        // (migration do Banco de Talentos não aplicada) omite a coluna — o Kanban de candidaturas segue idêntico.
        // Cartões e movimentação são carregados SEPARADAMENTE: falha numa funcionalidade nova (seletores de vaga/cargo/etapa) desabilita só a
        // movimentação; falha nos cartões mantém a coluna visível com aviso de indisponibilidade (nunca disfarçada de "nenhum talento"). A causa vai ao log.
        $talentos = null;
        $colunaTalentos = false;
        $podeVerTalentos = Authorization::temPermissao('banco_talentos.visualizar');
        try {
            $colunaTalentos = $podeVerTalentos && BancoTalentosRepository::disponivel();
        } catch (Throwable $e) {
            Logger::exception($e, 'ERROR', ['contexto' => 'Kanban: verificação da coluna do Banco de Talentos']);
            $talentos = ['itens' => [], 'total' => 0, 'porPagina' => self::TALENTOS_POR_PAGINA, 'podeCpf' => false, 'erro' => true, 'podeMovimentar' => false, 'aviso' => null];
            $talentos = $podeVerTalentos ? $talentos : null;
        }
        if ($colunaTalentos) {
            $talentos = ['itens' => [], 'total' => 0, 'porPagina' => self::TALENTOS_POR_PAGINA, 'podeCpf' => false, 'erro' => false,
                         'podeMovimentar' => false, 'aviso' => null, 'cargos' => [], 'vagas' => [], 'etapas' => [], 'semCargos' => false];
            try {
                $repoTalentos = new BancoTalentosRepository();
                $podeCpf = CpfApresentacao::podeVerCompleto();
                $talentos['podeCpf'] = $podeCpf;
                $talentos['itens'] = $repoTalentos->paraKanban(self::TALENTOS_POR_PAGINA, $vagaId ?: null, '', $podeCpf);
                $talentos['total'] = $repoTalentos->totalKanban($vagaId ?: null, '', $podeCpf);
            } catch (Throwable $e) {
                Logger::exception($e, 'ERROR', ['contexto' => 'Kanban: cartões da coluna Talentos disponíveis']);
                $talentos['itens'] = [];
                $talentos['total'] = 0;
                $talentos['erro'] = true;
            }
            // Movimentar (arrastar/botão) = banco_talentos.gerenciar + admin/rh (o endpoint exige os dois). Sem isso a coluna é só leitura.
            try {
                $gerencia = Authorization::temPermissao('banco_talentos.gerenciar') && BancoTalentosProcessoService::disponivel();
            } catch (Throwable $e) {
                Logger::exception($e, 'ERROR', ['contexto' => 'Kanban: disponibilidade da movimentação de talentos']);
                $gerencia = false;
                $talentos['aviso'] = 'Movimentação de talentos indisponível no momento.';
            }
            if ($gerencia && !$talentos['erro']) {
                $proc = new BancoTalentosProcessoService();
                $falhou = [];
                foreach (['vagas' => 'opcoesVagas', 'etapas' => 'opcoesEtapas', 'cargos' => 'opcoesCargos'] as $chave => $metodo) {
                    try {
                        $talentos[$chave] = $proc->{$metodo}();
                    } catch (Throwable $e) {
                        Logger::exception($e, 'ERROR', ['contexto' => 'Kanban: seletor de ' . $chave . ' da movimentação de talentos']);
                        $talentos[$chave] = [];
                        $falhou[] = $chave;
                    }
                }
                $talentos['semCargos'] = in_array('cargos', $falhou, true);
                $talentos['podeMovimentar'] = !in_array('vagas', $falhou, true) && !in_array('etapas', $falhou, true);
                if (!$talentos['podeMovimentar']) {
                    $talentos['aviso'] = 'Movimentação de talentos indisponível no momento (os cadastros continuam acessíveis).';
                } elseif ($talentos['semCargos']) {
                    $talentos['aviso'] = 'A atribuição de cargo está indisponível no momento; a movimentação para vagas continua funcionando.';
                }
            }
        }

        $this->view->render('admin/pipeline/index', [
            'kanban' => $kanban,
            'vagas' => $vagas,
            'selectedVaga' => $vagaId,
            'setores' => $setores,
            'selectedSetor' => $setorId,
            'talentos' => $talentos,
            'csrf' => Security::csrfToken(),
            'stageCount' => count($stages),
            // Só exibição: mover cards segue exigindo admin/rh (move()); quem entrou pela permissão pipeline.visualizar vê o quadro sem arrastar.
            'podeMovimentar' => !empty($_SESSION['user_is_supervisor']) || in_array(Auth::role(), ['admin', 'rh'], true),
        ], 'layouts/app-shell');
    }

    private const TALENTOS_POR_PAGINA = 50;

    /**
     * Coluna "Talentos disponíveis": página seguinte/busca (JSON com o HTML dos cartões — mesma partial da página, tudo escapado).
     * Paginação no servidor; busca por nome, cargo/função e, só Admin/RH, CPF EXATO (nunca devolvido). Sem currículos.
     */
    public function talentos(): void
    {
        Auth::requireRole(['admin', 'rh']);
        Authorization::requirePermissao('banco_talentos.visualizar');
        header('Content-Type: application/json; charset=utf-8');
        if (!BancoTalentosRepository::disponivel()) {
            http_response_code(503);
            echo json_encode(['error' => 'Banco de Talentos indisponível']);
            return;
        }
        $q = mb_substr(Security::sanitizeString($_GET['q'] ?? ''), 0, 120);
        $vagaId = (int)($_GET['vaga_id'] ?? 0) ?: null;
        $pagina = max(1, min(1000, (int)($_GET['pagina'] ?? 1)));
        $podeCpf = CpfApresentacao::podeVerCompleto();
        try {
            $repo = new BancoTalentosRepository();
            $total = $repo->totalKanban($vagaId, $q, $podeCpf);
            $itens = $repo->paraKanban(self::TALENTOS_POR_PAGINA, $vagaId, $q, $podeCpf, ($pagina - 1) * self::TALENTOS_POR_PAGINA);
        } catch (Throwable $e) {
            Logger::exception($e, 'ERROR', ['contexto' => 'Kanban: busca/paginação de talentos']);
            http_response_code(503);
            echo json_encode(['error' => 'Talentos temporariamente indisponíveis']);
            return;
        }
        try {
            $talPode = Authorization::temPermissao('banco_talentos.gerenciar') && BancoTalentosProcessoService::disponivel();
        } catch (Throwable $e) {
            Logger::exception($e, 'ERROR', ['contexto' => 'Kanban: disponibilidade da movimentação (paginação)']);
            $talPode = false;
        }
        $base = Config::app()['base_url'] ?? '';
        ob_start();
        foreach ($itens as $t) {
            require APP_PATH . '/views/admin/pipeline/_talento_card.php';
        }
        $html = (string)ob_get_clean();
        echo json_encode(['html' => $html, 'total' => $total, 'mostrados' => min($total, ($pagina - 1) * self::TALENTOS_POR_PAGINA + count($itens)), 'tem_mais' => $pagina * self::TALENTOS_POR_PAGINA < $total]);
    }

    public function move(): void
    {
        Auth::requireRole(['admin', 'rh']);

        // JSON Input
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        if (!Security::csrfCheck($input['csrf'] ?? '')) {
            http_response_code(400);
            echo json_encode(['error' => 'CSRF inválido']);
            return;
        }

        $candidaturaId = (int)($input['candidatura_id'] ?? 0);
        $stageId = (int)($input['stage_id'] ?? 0);

        if (!$candidaturaId || !$stageId) {
            http_response_code(400);
            echo json_encode(['error' => 'Dados inválidos']);
            return;
        }

        $checkConcurrency = array_key_exists('expected_current_stage_id', $input);
        $expectedCurrentStageId = null;
        if ($checkConcurrency && $input['expected_current_stage_id'] !== null && $input['expected_current_stage_id'] !== '') {
            $expectedCurrentStageId = (int)$input['expected_current_stage_id'];
        }

        if (!VagaVisibilidadeService::usuarioPodeVerCandidatura($candidaturaId)) { // VC-01: candidatura de vaga confidencial só para Admin/RH
            http_response_code(404);
            echo json_encode(['error' => 'Candidatura não encontrada']);
            return;
        }

        $metadata = is_array($input['metadata'] ?? null) ? $input['metadata'] : [];

        $userId = $_SESSION['user_id'] ?? null;
        $result = Candidatura::updateStage($candidaturaId, $stageId, $userId, $metadata, $checkConcurrency, $expectedCurrentStageId);

        if ($result['ok'] ?? false) {
            echo json_encode(['success' => true]);
            return;
        }

        $error = (string)($result['error'] ?? 'exception');
        $message = (string)($result['message'] ?? 'Erro ao mover candidato');

        switch ($error) {
            case 'validation':
                http_response_code(422);
                echo json_encode(['error' => $message, 'missing_fields' => $result['missing_fields'] ?? []]);
                return;
            case 'conflict':
                http_response_code(409);
                echo json_encode(['error' => $message]);
                return;
            case 'not_found':
                http_response_code(404);
                echo json_encode(['error' => $message]);
                return;
            default:
                http_response_code(500);
                echo json_encode(['error' => $message]);
        }
    }
}

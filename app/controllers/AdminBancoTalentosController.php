<?php

/**
 * Banco de Talentos — gestão pelo RH (BT-01), integrada ao módulo Recrutamento e Seleção.
 *
 * Autorização: papel admin/RH (como o Kanban de candidatos; viewer/gestor são INCOMPATÍVEIS na política central) + permissão explícita
 * `banco_talentos.visualizar` (leitura, currículo) / `banco_talentos.gerenciar` (intervenções). Admin e RH usam o bypass central de
 * Authorization — nenhuma permissão é concedida automaticamente a ninguém. Dado pessoal é nominal: CPF completo só para Admin/RH
 * (CpfApresentacao; esta área já é só deles) e a busca aceita o CPF com ou sem pontuação; download de currículo só por esta rota autorizada e auditado. Nenhuma exclusão física.
 */
class AdminBancoTalentosController extends Controller
{
    private const SITUACOES = ['', 'ativos', 'vencendo', 'inativos', 'retirados', 'pendentes'];
    private const POR_PAGINA = 20;

    public function index(): void
    {
        Auth::requireRole(['admin', 'rh']);
        Authorization::requirePermissao('banco_talentos.visualizar');
        if (!BancoTalentosRepository::disponivel()) {
            $this->indisponivel();
            return;
        }
        $service = new BancoTalentosService();
        $repo = $service->repositorio();
        $agora = new DateTimeImmutable('now');
        $dias = max(BancoTalentosService::configuracao()['avisos_dias']);
        $situacao = Security::sanitizeString($_GET['situacao'] ?? '');
        $disp = Security::sanitizeString($_GET['disponibilidade'] ?? '');
        $filtros = [
            'q' => mb_substr(Security::sanitizeString($_GET['q'] ?? ''), 0, 120),
            'cargo_id' => (int)($_GET['cargo_id'] ?? 0),
            'funcao_id' => (int)($_GET['funcao_id'] ?? 0),
            'disponibilidade' => in_array($disp, ['disponivel', 'indisponivel'], true) ? $disp : '',
            'situacao' => in_array($situacao, self::SITUACOES, true) ? $situacao : '',
        ];
        $pagina = max(1, (int)($_GET['pagina'] ?? 1));
        $lista = $repo->listar($filtros, $pagina, self::POR_PAGINA, $agora, $dias);

        $this->view->render('admin/banco_talentos/index', [
            'itens' => $lista['itens'], 'total' => $lista['total'], 'pagina' => $pagina, 'porPagina' => self::POR_PAGINA,
            'filtros' => $filtros, 'contagens' => $repo->contagens($agora, $dias), 'diasAviso' => $dias,
            'cargos' => (new CatalogoMetadadosRepository('cargos'))->listarOficiais(),
            'agora' => $agora,
            'funcoes' => BancoTalentosFuncaoRepository::disponivel() ? (BancoTalentosFuncaoRepository::emUso() ? (new BancoTalentosFuncaoRepository())->todas() : []) : null,
        ], 'layouts/app-shell');
    }

    public function show(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        Authorization::requirePermissao('banco_talentos.visualizar');
        if (!BancoTalentosRepository::disponivel()) {
            $this->indisponivel();
            return;
        }
        $repo = (new BancoTalentosService())->repositorio();
        $c = $repo->find((int)$id);
        if ($c === null) {
            http_response_code(404);
            echo 'Cadastro não encontrado';
            return;
        }
        if (!empty($c['cargo_atribuido_id'])) {
            try {
                $st = $repo->pdo()->prepare('SELECT nome FROM cargos WHERE id = ?');
                $st->execute([(int)$c['cargo_atribuido_id']]);
                $c['cargo_atribuido_nome'] = $st->fetchColumn() ?: null;
            } catch (Throwable $e) {
                Logger::exception($e, 'ERROR', ['contexto' => 'Detalhe do talento: nome do cargo atribuído']);
                $c['cargo_atribuido_nome'] = null;
            }
        }
        $this->view->render('admin/banco_talentos/show', [
            'funcoes' => BancoTalentosFuncaoRepository::disponivel() ? (new BancoTalentosFuncaoRepository())->interessesDoCadastro((int)$c['id']) : [],
            'c' => $c, 'cargos' => $repo->cargosDoCadastro((int)$c['id']), 'consentimentos' => $repo->consentimentos((int)$c['id']),
            'historico' => $repo->historico((int)$c['id']), 'avisos' => $repo->avisos((int)$c['id']),
            'situacao' => BancoTalentosService::situacao($c), 'csrf' => Security::csrfToken(),
            'podeGerenciar' => Authorization::temPermissao('banco_talentos.gerenciar'),
            'processo' => $this->processoSeguro($c),
            'flash' => $_SESSION['bt_admin_flash'] ?? null,
        ], 'layouts/app-shell');
        unset($_SESSION['bt_admin_flash']);
    }

    public function curriculo(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        Authorization::requirePermissao('banco_talentos.visualizar');
        $c = BancoTalentosRepository::disponivel() ? (new BancoTalentosService())->repositorio()->find((int)$id) : null;
        $arquivo = $c !== null ? basename((string)($c['curriculo_arquivo'] ?? '')) : '';
        $dir = realpath(Upload::dirCurriculosBancoTalentos());
        $caminho = $arquivo !== '' && $dir !== false ? realpath($dir . DIRECTORY_SEPARATOR . $arquivo) : false;
        if ($caminho === false || strncmp($caminho, $dir . DIRECTORY_SEPARATOR, strlen($dir) + 1) !== 0 || !is_file($caminho)) {
            http_response_code(404);
            echo 'Currículo não encontrado';
            return;
        }
        AuditLog::log((int)($_SESSION['user_id'] ?? 0) ?: null, null, 'banco_talentos.curriculo_baixado', 'cadastro_id=' . (int)$c['id'], Security::clientIp());
        if (!headers_sent()) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="curriculo-' . (int)$c['id'] . '.pdf"');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
            header('Content-Length: ' . filesize($caminho));
        }
        readfile($caminho);
    }

    public function disponibilidade(string $id): void
    {
        $uid = $this->acao($id, 'banco_talentos.gerenciar');
        $ok = (new BancoTalentosService())->definirDisponibilidade((int)$id, (string)($_POST['disponibilidade'] ?? ''), $uid);
        $this->concluir((int)$id, $ok ? 'Disponibilidade atualizada.' : 'Não foi possível atualizar a disponibilidade deste cadastro.', 'banco_talentos.disponibilidade');
    }

    public function inativar(string $id): void
    {
        $uid = $this->acao($id, 'banco_talentos.gerenciar');
        $ok = (new BancoTalentosService())->inativarPeloRh((int)$id, $uid, (string)($_POST['motivo'] ?? ''));
        $this->concluir((int)$id, $ok ? 'Cadastro inativado. Futuros convites ficam bloqueados; o candidato não consegue reativá-lo sozinho — só o RH (Reativar).' : 'Só cadastros ativos podem ser inativados.', 'banco_talentos.inativar');
    }

    /** Reativação MANUAL de cadastro inativado pelo RH: exige permissão de gerenciar, motivo obrigatório (vai ao histórico) e gera trilha de auditoria. */
    public function reativar(string $id): void
    {
        $uid = $this->acao($id, 'banco_talentos.gerenciar');
        $motivo = trim((string)($_POST['motivo'] ?? ''));
        $ok = $motivo !== '' && (new BancoTalentosService())->reativarPeloRh((int)$id, $uid, $motivo);
        $this->concluir((int)$id, $ok ? 'Cadastro reativado pelo RH.' : ($motivo === '' ? 'Informe o motivo da reativação.' : 'Este cadastro não está inativado pelo RH.'), 'banco_talentos.reativar');
    }

    public function nota(string $id): void
    {
        $uid = $this->acao($id, 'banco_talentos.gerenciar');
        $ok = (new BancoTalentosService())->registrarNota((int)$id, $uid, (string)($_POST['nota'] ?? ''));
        $this->concluir((int)$id, $ok ? 'Anotação registrada no histórico.' : 'Escreva a anotação.', 'banco_talentos.nota');
    }

    // ---- funções de interesse (catálogo simples apresentado ao candidato) ------------------------------------------------------

    public function funcoes(): void
    {
        $this->exigirLeituraFuncoes();
        $service = new BancoTalentosFuncaoService();
        $repo = $service->repositorio();
        $todas = $repo->todas();
        $sugestoes = $service->sugestoes();
        $etapa = max(1, min(4, (int)($_GET['etapa'] ?? 1)));
        $this->view->render('admin/banco_talentos/funcoes', [
            'etapa' => $etapa, 'ver' => ($_GET['ver'] ?? '') === 'sugestoes' ? 'sugestoes' : 'cargos', 'cargosPorFuncao' => $repo->cargosPorFuncao(),
            'funcoes' => $todas, 'semFuncao' => $repo->cargosPendentes(), 'sugestoes' => $sugestoes,
            'naoOfertados' => $repo->cargosNaoOfertados(), 'ativado' => BancoTalentosFuncaoRepository::emUso(), 'assinatura' => $repo->assinatura(),
            'impedimento' => $service->impedimentoAtivacao(), 'historicoCatalogo' => $repo->historicoCatalogo(),
            'duplicidades' => BancoTalentosFuncaoService::possiveisDuplicidades(array_merge(array_column($todas, 'nome'), array_column($sugestoes, 'nome'))),
            'csrf' => Security::csrfToken(), 'podeGerenciar' => Authorization::temPermissao('banco_talentos.gerenciar'),
            'flash' => $_SESSION['bt_admin_flash'] ?? null,
        ], 'layouts/app-shell');
        unset($_SESSION['bt_admin_flash']);
    }

    public function funcao(string $id): void
    {
        $this->exigirLeituraFuncoes();
        $repo = new BancoTalentosFuncaoRepository();
        $f = $repo->find((int)$id);
        if ($f === null) {
            http_response_code(404);
            echo 'Função não encontrada';
            return;
        }
        $this->view->render('admin/banco_talentos/funcao', [
            'f' => $f, 'cargos' => $repo->cargosDaFuncao((int)$f['id']), 'semFuncao' => $repo->cargosSemFuncao(),
            'historico' => $repo->historico((int)$f['id']), 'csrf' => Security::csrfToken(),
            'podeGerenciar' => Authorization::temPermissao('banco_talentos.gerenciar'),
            'flash' => $_SESSION['bt_admin_flash'] ?? null,
        ], 'layouts/app-shell');
        unset($_SESSION['bt_admin_flash']);
    }

    public function funcaoCriar(): void
    {
        $uid = $this->acaoFuncao();
        $r = (new BancoTalentosFuncaoService())->salvar(null, (string)($_POST['nome'] ?? ''), (string)($_POST['descricao'] ?? ''), (int)($_POST['ordem'] ?? 0), $uid);
        $this->concluirFuncao($r['ok'] ? $r['id'] : null, $r['ok'] ? 'Função criada. Vincule os cargos oficiais.' : (string)$r['erro'], 'criar');
    }

    public function funcaoSalvar(string $id): void
    {
        $uid = $this->acaoFuncao((int)$id);
        $r = (new BancoTalentosFuncaoService())->salvar((int)$id, (string)($_POST['nome'] ?? ''), (string)($_POST['descricao'] ?? ''), (int)($_POST['ordem'] ?? 0), $uid);
        $this->concluirFuncao((int)$id, $r['ok'] ? 'Função atualizada.' : (string)$r['erro'], 'editar');
    }

    public function funcaoSituacao(string $id): void
    {
        $uid = $this->acaoFuncao((int)$id);
        $ativar = ($_POST['ativo'] ?? '') === '1';
        $ok = (new BancoTalentosFuncaoService())->definirAtivo((int)$id, $ativar, $uid);
        $this->concluirFuncao(($_POST['voltar'] ?? '') === 'lista' ? null : (int)$id, $ok ? ($ativar ? 'Função ativada.' : 'Função inativada. Os interesses já registrados foram preservados.') : 'Nada alterado (com o catálogo ativo, a última função ativa não pode ser inativada).', 'situacao');
    }

    public function funcaoVincular(string $id): void
    {
        $uid = $this->acaoFuncao((int)$id);
        $service = new BancoTalentosFuncaoService();
        $n = 0;
        foreach ((array)($_POST['cargos'] ?? []) as $cargoId) {
            $n += $service->vincular((int)$id, (int)$cargoId, $uid) ? 1 : 0;
        }
        $this->concluirFuncao((int)$id, $n > 0 ? "{$n} cargo(s) vinculado(s)." : 'Selecione um cargo ainda sem função.', 'vincular');
    }

    public function funcaoDesvincular(string $id): void
    {
        $uid = $this->acaoFuncao((int)$id);
        $ok = (new BancoTalentosFuncaoService())->desvincular((int)$id, (int)($_POST['cargo_id'] ?? 0), $uid);
        $this->concluirFuncao((int)$id, $ok ? 'Cargo desvinculado. Os interesses dos candidatos foram preservados.' : 'Cargo não vinculado a esta função.', 'desvincular');
    }

    public function funcaoSugestoes(): void
    {
        $uid = $this->acaoFuncao();
        $chaves = array_values(array_filter((array)($_POST['chaves'] ?? []), 'is_string'));
        $service = new BancoTalentosFuncaoService();
        $revisar = array_filter(array_intersect_key($service->sugestoes(), array_flip($chaves)), static fn(array $s): bool => $s['situacao'] === 'revisar');
        if ($revisar !== []) {
            sort($chaves);
            $marca = sha1(implode('|', $chaves));
            if (($_POST['confirmacao'] ?? '') !== $marca) {
                $this->confirmar(
                    'Confirmar criação das funções',
                    count($chaves) . ' sugestão(ões) marcada(s), das quais ' . count($revisar) . ' precisam de decisão do RH. Confira estas antes de criar:',
                    array_column($revisar, 'nome'),
                    '/admin/banco-de-talentos/funcoes/sugestoes',
                    ['chaves' => $chaves],
                    $marca,
                    '/admin/banco-de-talentos/funcoes?etapa=2&ver=sugestoes',
                    'Criar mesmo assim'
                );
                return;
            }
        }
        $r = $service->aplicarSugestoes($chaves, $uid);
        $this->concluirFuncao(null, "Preparado: {$r['funcoes']} função(ões) nova(s), {$r['cargos']} cargo(s) vinculado(s).", 'sugestoes', '?etapa=2&ver=sugestoes');
    }

    public function catalogoAtivar(): void
    {
        $uid = $this->acaoFuncao();
        $r = empty($_POST['revisado'])
            ? ['ok' => false, 'mensagem' => 'Confirme que o conjunto foi revisado.']
            : (new BancoTalentosFuncaoService())->ativarCatalogo((string)($_POST['assinatura'] ?? ''), $uid);
        $this->concluirFuncao(null, $r['mensagem'], $r['ok'] ? 'catalogo_ativado' : 'catalogo_recusado', '?etapa=4');
    }

    public function catalogoVoltar(): void
    {
        $uid = $this->acaoFuncao();
        $r = (new BancoTalentosFuncaoService())->voltarCatalogoAnterior($uid);
        $this->concluirFuncao(null, $r['mensagem'], $r['ok'] ? 'catalogo_desativado' : 'catalogo_recusado', '?etapa=4');
    }

    public function cargosNaoOfertar(): void
    {
        $uid = $this->acaoFuncao();
        $service = new BancoTalentosFuncaoService();
        $pendentes = array_column($service->repositorio()->cargosPendentes(), 'nome', 'id');
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['cargos'] ?? [])), static fn(int $id): bool => isset($pendentes[$id]))));
        sort($ids);
        if ($ids === []) {
            $this->concluirFuncao(null, 'Selecione ao menos um cargo pendente.', 'nao_ofertar', '?etapa=2');
            return;
        }
        // Só executa quando a confirmação corresponde EXATAMENTE ao conjunto mostrado na tela de confirmação.
        $marca = sha1(implode(',', $ids));
        if (($_POST['confirmacao'] ?? '') !== $marca) {
            $this->confirmar(
                'Não oferecer ao público',
                count($ids) . ' cargo(s) deixarão de ser oferecidos ao candidato. É possível reconsiderar depois.',
                array_map(static fn(int $id): string => $pendentes[$id], $ids),
                '/admin/banco-de-talentos/funcoes/nao-ofertar',
                ['cargos' => $ids],
                $marca,
                '/admin/banco-de-talentos/funcoes?etapa=2',
                'Confirmar ' . count($ids) . ' cargo(s)'
            );
            return;
        }
        $n = $service->naoOfertar($ids, $uid);
        $this->concluirFuncao(null, "{$n} cargo(s) marcado(s) como não ofertado(s).", 'nao_ofertar', '?etapa=2');
    }

    public function cargosVincularPendentes(): void
    {
        $uid = $this->acaoFuncao();
        $funcaoId = (int)($_POST['funcao_id'] ?? 0);
        $service = new BancoTalentosFuncaoService();
        $n = 0;
        foreach ((array)($_POST['cargos'] ?? []) as $cargoId) {
            $n += $service->vincular($funcaoId, (int)$cargoId, $uid) ? 1 : 0;
        }
        $this->concluirFuncao(null, $n > 0 ? "{$n} cargo(s) vinculado(s)." : 'Marque os cargos e escolha a função.', 'vincular_pendentes', '?etapa=2');
    }

    private function confirmar(string $titulo, string $texto, array $itens, string $acaoUrl, array $campos, string $confirmacao, string $voltarUrl, string $botaoRotulo): void
    {
        $this->view->render('admin/banco_talentos/confirmar', compact('titulo', 'texto', 'itens', 'acaoUrl', 'campos', 'confirmacao', 'voltarUrl', 'botaoRotulo') + ['csrf' => Security::csrfToken()], 'layouts/app-shell');
    }

    public function cargosReofertar(): void
    {
        $uid = $this->acaoFuncao();
        $ok = (new BancoTalentosFuncaoService())->reofertar((int)($_POST['cargo_id'] ?? 0), $uid);
        $this->concluirFuncao(null, $ok ? 'Cargo voltou à lista de pendentes.' : 'Cargo não encontrado.', 'reofertar', '?etapa=2');
    }

    private function exigirLeituraFuncoes(): void
    {
        Auth::requireRole(['admin', 'rh']);
        Authorization::requirePermissao('banco_talentos.visualizar');
        if (!BancoTalentosRepository::disponivel() || !BancoTalentosFuncaoRepository::disponivel()) {
            http_response_code(503);
            echo 'As funções de interesse ainda não estão disponíveis neste ambiente (migration pendente).';
            exit;
        }
    }

    /** Gate das ações de funções (papel + gerenciar + CSRF + tabelas + função existente). @return int id do usuário */
    private function acaoFuncao(?int $funcaoId = null): int
    {
        Auth::requireRole(['admin', 'rh']);
        Authorization::requirePermissao('banco_talentos.gerenciar');
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'Falha na verificação de segurança (CSRF).';
            exit;
        }
        if (!BancoTalentosFuncaoRepository::disponivel() || ($funcaoId !== null && (new BancoTalentosFuncaoRepository())->find($funcaoId) === null)) {
            http_response_code(404);
            echo 'Função não encontrada';
            exit;
        }
        return (int)($_SESSION['user_id'] ?? 0);
    }

    private function concluirFuncao(?int $funcaoId, string $mensagem, string $acao, string $consulta = ''): void
    {
        AuditLog::log((int)($_SESSION['user_id'] ?? 0) ?: null, null, 'banco_talentos.funcao_' . $acao, 'funcao_id=' . (int)$funcaoId, Security::clientIp());
        $_SESSION['bt_admin_flash'] = $mensagem;
        redirect('/admin/banco-de-talentos/funcoes' . ($funcaoId !== null ? '/' . $funcaoId : $consulta));
    }

    /** Gestão do processo seletivo (formulário do detalhe): cargo e/ou vaga + etapa. */
    public function processo(string $id): void
    {
        $usuario = $this->acao($id, 'banco_talentos.gerenciar');
        $r = $this->executarProcesso((int)$id, $_POST, $usuario);
        $_SESSION['bt_admin_flash'] = ($r['ok'] ? '' : 'Não foi salvo: ') . $r['message'];
        redirect('/admin/banco-de-talentos/' . (int)$id);
    }

    /** Mesma ação para o Kanban (arrastar/“Movimentar”): corpo JSON, resposta JSON. */
    public function processoJson(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        Authorization::requirePermissao('banco_talentos.gerenciar');
        $in = json_decode(file_get_contents('php://input'), true);
        $in = is_array($in) ? $in : [];
        if (!Security::csrfCheck((string)($in['csrf'] ?? ''))) {
            http_response_code(400);
            echo json_encode(['error' => 'CSRF inválido']);
            return;
        }
        $r = $this->executarProcesso((int)$id, $in, (int)($_SESSION['user_id'] ?? 0));
        if ($r['ok']) {
            echo json_encode(['success' => true, 'message' => $r['message'], 'candidatura_id' => $r['candidatura_id'] ?? null]);
            return;
        }
        $erro = (string)($r['error'] ?? '');
        http_response_code(match (true) {
            $erro === 'nao_encontrado' => 404,
            $erro === 'exception' => 500,
            $erro === 'inelegivel' || $erro === 'conflict' => 409,
            default => 422, // validação (campos da etapa, vaga/cargo/etapa inválidos, e-mail/telefone do cadastro)
        });
        echo json_encode(['error' => $r['message'], 'missing_fields' => $r['missing_fields'] ?? []]);
    }

    // ---- internos --------------------------------------------------------------------------------------------------------------

    /** Gate de uma ação POST (papel + permissão + CSRF + cadastro existente). @return int id do usuário */
    private function acao(string $id, string $permissao): int
    {
        Auth::requireRole(["admin", "rh"]);
        Authorization::requirePermissao($permissao);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'Falha na verificação de segurança (CSRF).';
            exit;
        }
        if (!BancoTalentosRepository::disponivel() || (new BancoTalentosService())->repositorio()->find((int)$id) === null) {
            http_response_code(404);
            echo 'Cadastro não encontrado';
            exit;
        }
        return (int)($_SESSION['user_id'] ?? 0);
    }

    /** @return array{ok:bool,message:string,error?:string,missing_fields?:array,candidatura_id?:int} */
    private function executarProcesso(int $id, array $in, int $usuarioId): array
    {
        $int = static fn($v): ?int => ($n = (int)$v) > 0 ? $n : null;
        $metadata = [];
        foreach (['interview_date', 'interview_time', 'interview_location', 'interview_link', 'test_name', 'deadline', 'admission_date', 'admission_notes', 'observacoes', 'confirm'] as $k) {
            if (isset($in[$k]) && is_scalar($in[$k])) {
                $metadata[$k] = trim((string)$in[$k]);
            }
        }
        if (isset($in['metadata']) && is_array($in['metadata'])) { // formato do Kanban
            foreach ($in['metadata'] as $k => $v) {
                if (is_string($k) && is_scalar($v)) {
                    $metadata[$k] = trim((string)$v);
                }
            }
        }
        $r = (new BancoTalentosProcessoService())->aplicar($id, $int($in['cargo_id'] ?? 0), $int($in['vaga_id'] ?? 0), $int($in['stage_id'] ?? 0), $metadata, $usuarioId);
        if ($r['ok']) {
            AuditLog::log($usuarioId ?: null, null, 'banco_talentos.processo', 'cadastro_id=' . $id . (isset($r['candidatura_id']) ? ' candidatura_id=' . (int)$r['candidatura_id'] : ''), Security::clientIp());
        }
        return $r;
    }

    /**
     * Bloco "Gestão do processo seletivo": NUNCA derruba o detalhe (dados cadastrais, currículo, histórico e intervenções seguem). Qualquer falha de
     * carregamento é registrada no log e só desabilita a parte afetada (chaves em 'falhas': cargos, vagas, etapas, candidaturas; 'indisponivel' = bloco todo).
     */
    private function processoSeguro(array $c): ?array
    {
        try {
            if (!BancoTalentosProcessoService::disponivel() || !Authorization::temPermissao('banco_talentos.gerenciar')) {
                return null;
            }
            return $this->dadosProcesso($c);
        } catch (Throwable $e) {
            Logger::exception($e, 'ERROR', ['contexto' => 'Detalhe do talento: bloco de gestão do processo']);
            return ['cargos' => [], 'vagas' => [], 'etapas' => [], 'candidaturas' => [], 'elegivel' => false, 'falhas' => ['cargos' => true, 'vagas' => true, 'etapas' => true, 'candidaturas' => true], 'indisponivel' => true];
        }
    }

    /** @return array<string,mixed> */
    private function dadosProcesso(array $c): array
    {
        $s = new BancoTalentosProcessoService();
        $p = ['cargos' => [], 'vagas' => [], 'etapas' => [], 'candidaturas' => [], 'elegivel' => BancoTalentosProcessoService::elegivel($c), 'falhas' => []];
        $cargaDe = [
            'cargos' => static fn() => $s->opcoesCargos(),
            'vagas' => static fn() => $s->opcoesVagas(),
            'etapas' => static fn() => $s->opcoesEtapas(),
            'candidaturas' => static fn() => $s->candidaturasDoCpf((string)$c['cpf']),
        ];
        foreach ($cargaDe as $chave => $carga) {
            try {
                $p[$chave] = $carga();
            } catch (Throwable $e) {
                Logger::exception($e, 'ERROR', ['contexto' => 'Detalhe do talento: carregamento de ' . $chave]);
                $p['falhas'][$chave] = true;
            }
        }
        return $p;
    }

    private function concluir(int $id, string $mensagem, string $acaoAuditoria): void
    {
        AuditLog::log((int)($_SESSION['user_id'] ?? 0) ?: null, null, $acaoAuditoria, 'cadastro_id=' . $id, Security::clientIp());
        $_SESSION['bt_admin_flash'] = $mensagem;
        redirect('/admin/banco-de-talentos/' . $id);
    }

    private function indisponivel(): void
    {
        http_response_code(503);
        echo 'O Banco de Talentos ainda não está disponível neste ambiente (migration pendente).';
    }
}

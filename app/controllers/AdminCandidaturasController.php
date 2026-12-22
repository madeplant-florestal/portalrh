<?php
class AdminCandidaturasController extends Controller
{
    public function index(): void
    {
        // Nome/e-mail/CPF de candidatos: Admin/RH (visão completa, inalterada). Etapa 3.2C.1: Gestor com `candidaturas.visualizar` EFETIVA
        // consulta só a LISTAGEM das candidaturas das vagas dos seus Setores Gerenciados, com projeção sem dados pessoais (view própria).
        // Viewer segue com 403 mesmo com candidaturas.visualizar gravada (permissão incompatível com o perfil).
        Authorization::requireRoleOuPermissao(['admin', 'rh'], 'candidaturas.visualizar');
        $acesso = RecrutamentoLeituraSetorialService::paraCandidaturas((int)($_SESSION['user_id'] ?? 0), !empty($_SESSION['user_is_supervisor']), Auth::role());
        if ($acesso['modo'] === RecrutamentoLeituraSetorialService::MODO_NEGADO) {
            http_response_code(403);
            echo 'Acesso negado';
            return;
        }
        if ($acesso['modo'] === RecrutamentoLeituraSetorialService::MODO_SETORIAL) {
            $this->indexSetorial($acesso['escopo']);
            return;
        }
        $filters = [
            'vaga_id' => isset($_GET['vaga_id']) ? (int)$_GET['vaga_id'] : null,
            'stage_id' => isset($_GET['stage_id']) ? (int)$_GET['stage_id'] : null,
            'data_de' => Security::sanitizeString($_GET['data_de'] ?? ''),
            'data_ate' => Security::sanitizeString($_GET['data_ate'] ?? ''),
        ];
        $candidaturas = Candidatura::all(array_filter($filters, fn($v) => $v !== null && $v !== ''));
        $vagas = Vaga::all();
        $stages = PipelineStage::all();
        $this->view->render('admin/candidaturas/index', [
            'candidaturas' => $candidaturas,
            'vagas' => $vagas,
            'stages' => $stages,
            'filters' => $filters,
            'csrf' => Security::csrfToken(),
        ], 'layouts/app-shell');
    }

    /**
     * Listagem do Gestor (somente leitura): TODOS os filtros/busca/paginação/contador passam por Candidatura::listarEscopo/contarEscopo
     * (escopo no SQL, `vagas.setor_id`); a projeção não carrega CPF, e-mail, telefone, currículo, indicação, observações nem metadados.
     */
    private function indexSetorial(EscopoSetorial $escopo): void
    {
        $data = static function (string $k): string {
            $v = trim((string)($_GET[$k] ?? ''));
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v) !== false ? $v : '';
        };
        $filters = [
            'vaga_id' => max(0, (int)($_GET['vaga_id'] ?? 0)),
            'setor_id' => max(0, (int)($_GET['setor_id'] ?? 0)),
            'stage_id' => max(0, (int)($_GET['stage_id'] ?? 0)),
            'data_de' => $data('data_de'),
            'data_ate' => $data('data_ate'),
            'busca' => mb_substr(trim((string)($_GET['busca'] ?? '')), 0, 100),
        ];
        $consulta = array_filter($filters, static fn($v) => $v !== 0 && $v !== '');
        if (!empty($consulta['data_ate'])) {
            $consulta['data_ate'] .= ' 23:59:59'; // o dia final inclusivo
        }
        $porPagina = 20;
        $total = Candidatura::contarEscopo($escopo, $consulta);
        $paginas = max(1, (int)ceil($total / $porPagina));
        $pagina = min(max(1, (int)($_GET['page'] ?? 1)), $paginas);
        $candidaturas = Candidatura::listarEscopo($escopo, $consulta, $porPagina, ($pagina - 1) * $porPagina);
        $this->view->render('admin/candidaturas/index-setorial', [
            'candidaturas' => $candidaturas,
            'vagas' => Vaga::listarSetorial($escopo), // só vagas publicadas do escopo (rascunhos nunca aparecem como opção)
            'setores' => Candidatura::setoresDisponiveisEscopo($escopo),
            'stages' => PipelineStage::all(),
            'filters' => $filters,
            'total' => $total,
            'pagina' => $pagina,
            'paginas' => $paginas,
        ], 'layouts/app-shell');
    }

    public function show(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        $c = Candidatura::find((int)$id);
        if (!$c) { http_response_code(404); echo 'Candidatura não encontrada'; return; }
        $historico = Candidatura::getHistorico((int)$id);
        $stages = PipelineStage::all();
        $csrf = Security::csrfToken();

        $cartaPropostaRepository = new CartaPropostaRepository();
        $cartasPropostas = $cartaPropostaRepository->listarPorCandidatura((int)$id);

        // Seções novas (Sprint "Histórico de Comunicação + Experiência do Candidato") são
        // permission-gated de verdade: sem a permissão, nem os dados são buscados — não é só a
        // view escondendo HTML.
        $podeVerComunicacoes = Authorization::temPermissao('comunicacoes.visualizar');
        $comunicacoes = [];
        if ($podeVerComunicacoes) {
            // Timeline unificada: eventos de emissão/envio/aceite/recusa/substituição da Carta
            // Proposta são projetados a partir de `cartas_propostas` (nenhum armazenamento novo,
            // nenhuma comunicação artificial inserida) e mesclados com as mensagens reais de
            // `comunicacoes`.
            $comunicacoes = array_merge(
                Comunicacao::allByCandidatura((int)$id),
                $this->eventosCartaProposta($cartasPropostas)
            );
            usort($comunicacoes, static fn(array $a, array $b): int => strtotime((string)$b['created_at']) <=> strtotime((string)$a['created_at']));
        }

        $podeVerPesquisa = Authorization::temPermissao('pesquisa_experiencia.visualizar');
        $pesquisa = $podeVerPesquisa ? PesquisaExperiencia::findByCandidatura((int)$id) : null;

        // Documentos: listagem UNIFICADA (correção de homologação de 2026-11) — o PDF original da
        // Carta Proposta e a via com comprovante de aceite aparecem ao lado dos documentos reais,
        // sem copiar nenhum arquivo para candidatura_documentos (sempre lidos de
        // storage/cartas_propostas/ pelos endpoints já existentes e protegidos).
        $documentos = $this->documentosUnificados(
            CandidaturaDocumento::allByCandidatura((int)$id),
            $cartasPropostas
        );
        $cartaPropostaAtual = $cartaPropostaRepository->buscarUltimaPorCandidatura((int)$id);
        $podeAgendarExame = $cartaPropostaRepository->existeVersaoAceita((int)$id);
        $exameAdmissional = (new ExameAdmissionalRepository())->buscarPorCandidatura((int)$id);

        $this->view->render('admin/candidaturas/show', [
            'c' => $c,
            'historico' => $historico,
            'stages' => $stages,
            'csrf' => $csrf,
            'podeVerComunicacoes' => $podeVerComunicacoes,
            'comunicacoes' => $comunicacoes,
            'podeVerPesquisa' => $podeVerPesquisa,
            'pesquisa' => $pesquisa,
            'documentos' => $documentos,
            'cartaPropostaAtual' => $cartaPropostaAtual,
            'podeGerenciarDocumentos' => in_array(Auth::role(), ['admin', 'rh'], true),
            'podeAgendarExame' => $podeAgendarExame,
            'exameAdmissional' => $exameAdmissional,
        ], 'layouts/app-shell');
    }

    /**
     * Mescla os documentos reais (candidatura_documentos) com os PDFs da Carta Proposta (original
     * e via com comprovante de aceite), no mesmo formato de card usado pela view — cada um aponta
     * para o endpoint protegido já existente (nunca uma cópia física do arquivo).
     */
    private function documentosUnificados(array $documentosReais, array $cartasPropostas): array
    {
        $unificados = array_map(static function (array $doc): array {
            $urlBase = '/admin/candidaturas/' . (int)$doc['candidatura_id'] . '/documentos/' . (int)$doc['id'];
            return [
                'nome_original' => $doc['nome_original'],
                'mime' => $doc['mime'],
                'tamanho_bytes' => $doc['tamanho_bytes'],
                'criado_em' => $doc['criado_em'],
                'enviado_por_nome' => $doc['enviado_por_nome'] ?? null,
                'url_visualizar' => $urlBase . '?inline=1',
                'url_baixar' => $urlBase,
            ];
        }, $documentosReais);

        foreach ($cartasPropostas as $cp) {
            if (!empty($cp['pdf_nome_armazenado'])) {
                $urlBase = '/admin/cartas-propostas/' . (int)$cp['id'] . '/pdf';
                $unificados[] = [
                    'nome_original' => 'Carta Proposta — Versão ' . (int)$cp['versao'] . '.pdf',
                    'mime' => 'application/pdf',
                    'tamanho_bytes' => self::tamanhoArquivoCartaProposta($cp['pdf_nome_armazenado']),
                    'criado_em' => $cp['gerada_em'],
                    'enviado_por_nome' => $cp['gerada_por_nome'] ?? null,
                    'url_visualizar' => $urlBase . '?inline=1',
                    'url_baixar' => $urlBase,
                ];
            }
            if (!empty($cp['comprovante_pdf_nome_armazenado'])) {
                $urlBase = '/admin/cartas-propostas/' . (int)$cp['id'] . '/comprovante';
                $unificados[] = [
                    'nome_original' => 'Carta Proposta Aceita — Versão ' . (int)$cp['versao'] . '.pdf',
                    'mime' => 'application/pdf',
                    'tamanho_bytes' => self::tamanhoArquivoCartaProposta($cp['comprovante_pdf_nome_armazenado']),
                    'criado_em' => $cp['comprovante_gerado_em'],
                    'enviado_por_nome' => 'Sistema (gerado após o aceite do candidato)',
                    'url_visualizar' => $urlBase . '?inline=1',
                    'url_baixar' => $urlBase,
                ];
            }
        }

        usort($unificados, static fn(array $a, array $b): int => strtotime((string)$b['criado_em']) <=> strtotime((string)$a['criado_em']));
        return $unificados;
    }

    private static function tamanhoArquivoCartaProposta(string $nomeArmazenado): ?int
    {
        $file = STORAGE_PATH . DIRECTORY_SEPARATOR . 'cartas_propostas' . DIRECTORY_SEPARATOR . basename($nomeArmazenado);
        return is_file($file) ? filesize($file) : null;
    }

    /**
     * Projeta eventos de emissão/envio/aceite/recusa/substituição da Carta Proposta no mesmo
     * formato usado pela timeline de `comunicacoes` (correção de homologação de 2026-11) — sem
     * gravar nada novo. Aceite/recusa já têm evidências completas em `cartas_propostas` (status,
     * IP, user agent, motivo); aqui só reaproveitamos para exibição, deixando explícito que a
     * decisão é do candidato, nunca do RH.
     */
    private function eventosCartaProposta(array $cartas): array
    {
        $eventos = [];
        foreach ($cartas as $cp) {
            if (!empty($cp['gerada_em'])) {
                $eventos[] = [
                    'id' => 'cp-' . (int)$cp['id'] . '-emitida',
                    'mensagem_titulo' => 'Carta Proposta emitida (versão ' . (int)$cp['versao'] . ')',
                    'situacao' => 'emitida',
                    'canal' => 'Carta Proposta',
                    'origem' => 'MANUAL',
                    'usuario_nome' => $cp['gerada_por_nome'] ?? null,
                    'conteudo' => 'PDF da Carta Proposta (versão ' . (int)$cp['versao'] . ') emitido.',
                    'erro_mensagem' => null,
                    'created_at' => $cp['gerada_em'],
                ];
            }
            if (!empty($cp['enviada_em'])) {
                $eventos[] = [
                    'id' => 'cp-' . (int)$cp['id'] . '-enviada',
                    'mensagem_titulo' => 'Carta Proposta enviada (versão ' . (int)$cp['versao'] . ')',
                    'situacao' => 'enviada',
                    'canal' => 'Carta Proposta',
                    'origem' => 'MANUAL',
                    'usuario_nome' => $cp['enviada_por_nome'] ?? null,
                    'conteudo' => 'Carta Proposta (versão ' . (int)$cp['versao'] . ') enviada ao candidato para aceite eletrônico.',
                    'erro_mensagem' => null,
                    'created_at' => $cp['enviada_em'],
                ];
            }
            if (in_array($cp['status'], ['aceita', 'recusada'], true) && !empty($cp['decisao_em'])) {
                $eventos[] = [
                    'id' => 'cp-' . (int)$cp['id'] . '-decisao',
                    'mensagem_titulo' => $cp['status'] === 'aceita'
                        ? 'Carta Proposta aceita pelo candidato (versão ' . (int)$cp['versao'] . ')'
                        : 'Carta Proposta recusada pelo candidato (versão ' . (int)$cp['versao'] . ')',
                    'situacao' => $cp['status'],
                    'canal' => 'Carta Proposta — decisão do candidato',
                    'origem' => 'CANDIDATO',
                    'usuario_nome' => 'Candidato',
                    'conteudo' => $cp['status'] === 'recusada'
                        ? (string)($cp['motivo_recusa'] ?? '')
                        : 'Aceite eletrônico registrado pelo candidato através do link seguro da Carta Proposta.',
                    'erro_mensagem' => null,
                    'created_at' => $cp['decisao_em'],
                ];
            }
            if ($cp['status'] === 'substituida') {
                $eventos[] = [
                    'id' => 'cp-' . (int)$cp['id'] . '-substituida',
                    'mensagem_titulo' => 'Carta Proposta substituída (versão ' . (int)$cp['versao'] . ')',
                    'situacao' => 'substituida',
                    'canal' => 'Carta Proposta',
                    'origem' => 'MANUAL',
                    'usuario_nome' => null,
                    'conteudo' => 'Esta versão foi substituída por uma nova versão emitida pelo RH antes de uma decisão do candidato.',
                    'erro_mensagem' => null,
                    'created_at' => $cp['updated_at'],
                ];
            }
        }
        return $eventos;
    }

    public function download(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        try {
            $c = Candidatura::find((int)$id);
            if (!$c) { http_response_code(404); echo 'Candidatura não encontrada'; return; }
            $name = basename((string)($c['pdf_path'] ?? ''));
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($ext !== 'pdf') { http_response_code(400); echo 'Arquivo inválido.'; return; }
            $downloadName = self::buildDownloadFilename($c);
            $dir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'resumes';
            $file = $dir . DIRECTORY_SEPARATOR . $name;
            $real = realpath($file);
            $realDir = realpath($dir);
            if ($real === false || $realDir === false || strpos($real, $realDir) !== 0 || !is_file($real)) {
                http_response_code(404); echo 'Arquivo não encontrado'; return;
            }
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $downloadName . '"');
            header('Content-Length: ' . filesize($real));
            readfile($real);
            exit;
        } catch (\Throwable $e) {
            http_response_code(422);
            echo 'Dados insuficientes para gerar nome do currículo.';
        }
    }

    private static function buildDownloadFilename(array $candidatura): string
    {
        $nome = trim((string)($candidatura['nome'] ?? ''));
        $vaga = trim((string)($candidatura['vaga_titulo'] ?? $candidatura['cargo_pretendido'] ?? ''));
        if ($nome === '' || $vaga === '') {
            throw new \RuntimeException('Nome do candidato e vaga são obrigatórios.');
        }
        $nomeSeguro = self::sanitizeFilenamePart($nome);
        $vagaSegura = self::sanitizeFilenamePart($vaga);
        if ($nomeSeguro === '' || $vagaSegura === '') {
            throw new \RuntimeException('Nome do candidato e vaga inválidos para arquivo.');
        }
        return $nomeSeguro . '_' . $vagaSegura . '.pdf';
    }

    private static function sanitizeFilenamePart(string $value): string
    {
        $value = strtr($value, [
            'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A',
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
            'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'Ó' => 'O', 'Ò' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'Ç' => 'C', 'ç' => 'c', 'Ñ' => 'N', 'ñ' => 'n',
        ]);
        $normalized = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($normalized === false) {
            $normalized = $value;
        }
        $normalized = preg_replace('/[^A-Za-z0-9]+/', '_', $normalized) ?? '';
        $normalized = trim($normalized, '_');
        $normalized = preg_replace('/_+/', '_', $normalized) ?? '';
        return $normalized;
    }

    /**
     * Documentos de contratação (correção de 2026-11): upload de múltiplos arquivos, disponível
     * na tela de detalhamento a qualquer momento (não um gatilho de etapa — pipeline_stages é
     * dirigido por dados, sem constante "Aprovado" no código). Mesmo controle de acesso do resto
     * do módulo (admin/rh), sem regra de setor nova — ver decisão registrada na correção.
     */
    public function uploadDocumento(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'Falha na verificação de segurança (CSRF).';
            return;
        }
        $candidaturaId = (int)$id;
        $c = Candidatura::find($candidaturaId);
        if (!$c) { http_response_code(404); echo 'Candidatura não encontrada'; return; }

        $arquivos = $_FILES['documentos'] ?? null;
        if (!is_array($arquivos) || !is_array($arquivos['name'] ?? null) || count(array_filter($arquivos['name'])) === 0) {
            http_response_code(422);
            echo 'Selecione ao menos um arquivo.';
            return;
        }
        $usuarioId = (int)($_SESSION['user_id'] ?? 0);
        $erros = [];
        foreach ($arquivos['name'] as $i => $nomeOriginal) {
            if ($nomeOriginal === '' || ($arquivos['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $arquivo = [
                'name' => $arquivos['name'][$i],
                'type' => $arquivos['type'][$i],
                'tmp_name' => $arquivos['tmp_name'][$i],
                'error' => $arquivos['error'][$i],
                'size' => $arquivos['size'][$i],
            ];
            try {
                $salvo = Upload::saveDocumento($arquivo);
                CandidaturaDocumento::create([
                    'candidatura_id' => $candidaturaId,
                    'nome_original' => Security::sanitizeString((string)$nomeOriginal),
                    'nome_armazenado' => $salvo['nome_armazenado'],
                    'mime' => $salvo['mime'],
                    'tamanho_bytes' => $salvo['tamanho'],
                    'enviado_por_usuario_id' => $usuarioId,
                ]);
            } catch (\Throwable $e) {
                $erros[] = Security::sanitizeString((string)$nomeOriginal) . ': ' . $e->getMessage();
            }
        }

        if ($erros !== []) {
            Logger::error('Falha ao anexar documento(s) de candidatura', ['candidatura_id' => $candidaturaId, 'erros' => $erros]);
            http_response_code(422);
            echo implode(' | ', $erros);
            return;
        }
        redirect('/admin/candidaturas/' . $candidaturaId);
    }

    public function downloadDocumento(string $id, string $docId): void
    {
        Auth::requireRole(['admin', 'rh']);
        $documento = CandidaturaDocumento::find((int)$docId);
        // Nunca confiar só no id do documento: precisa pertencer à candidatura da URL.
        if (!$documento || (int)$documento['candidatura_id'] !== (int)$id || !VagaVisibilidadeService::usuarioPodeVerCandidatura((int)$id)) { // VC-01: documento de vaga confidencial só para Admin/RH
            http_response_code(404); echo 'Documento não encontrado'; return;
        }
        $dir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'candidatura_documentos';
        $file = $dir . DIRECTORY_SEPARATOR . basename((string)$documento['nome_armazenado']);
        $real = realpath($file);
        $realDir = realpath($dir);
        if ($real === false || $realDir === false || strpos($real, $realDir) !== 0 || !is_file($real)) {
            http_response_code(404); echo 'Arquivo não encontrado'; return;
        }
        // ?inline=1: visualização (miniatura/abrir no navegador) pelo MESMO endpoint autorizado —
        // seguro porque o MIME já é validado contra allowed_document_mime no upload (Upload::
        // saveDocumento()), nunca HTML/SVG/script. Sem o parâmetro, mantém o comportamento padrão
        // de download (attachment).
        $disposicao = ($_GET['inline'] ?? '') === '1' ? 'inline' : 'attachment';
        header('Content-Type: ' . $documento['mime']);
        header('Content-Disposition: ' . $disposicao . '; filename="' . Security::sanitizeString((string)$documento['nome_original']) . '"');
        header('Content-Length: ' . filesize($real));
        readfile($real);
        exit;
    }

    public function update(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'Falha na verificação de segurança (CSRF).';
            return;
        }
        
        $stageId = (int)($_POST['stage_id'] ?? 0);
        $observacoes = Security::sanitizeString($_POST['observacoes'] ?? '');
        $indicacaoColaborador = isset($_POST['indicacao_colaborador']) && (string)$_POST['indicacao_colaborador'] === '1';
        $indicacaoNomeColaborador = Security::sanitizeString($_POST['indicacao_colaborador_nome'] ?? '');
        $usuarioId = $_SESSION['user_id'] ?? null;
        $stageMetadata = [
            'interview_date' => Security::sanitizeString($_POST['interview_date'] ?? ''),
            'interview_time' => Security::sanitizeString($_POST['interview_time'] ?? ''),
            'interview_location' => Security::sanitizeString($_POST['interview_location'] ?? ''),
            'interview_link' => trim((string)($_POST['interview_link'] ?? '')),
            'admission_date' => Security::sanitizeString($_POST['admission_date'] ?? ''),
            'admission_notes' => Security::sanitizeString($_POST['admission_notes'] ?? ''),
            'test_name' => Security::sanitizeString($_POST['test_name'] ?? ''),
            'deadline' => Security::sanitizeString($_POST['deadline'] ?? ''),
        ];
        
        try {
            $indicacaoUpdated = Candidatura::updateIndicacaoColaborador((int)$id, $indicacaoColaborador, $indicacaoNomeColaborador);
            if (!$indicacaoUpdated) {
                http_response_code(422);
                echo 'Informe o nome do colaborador que realizou a indicação.';
                return;
            }

            $candidaturaAtual = Candidatura::find((int)$id);
            $currentStageId = (int)($candidaturaAtual['stage_id'] ?? 0);
            $isTransition = $stageId > 0 && $stageId !== $currentStageId;

            if ($isTransition) {
                // Movimentação real de etapa: validação, metadados, histórico e evento de webhook são
                // tratados como uma única operação atômica dentro de RecruitmentPipelineService — mesma
                // fonte de validação usada pelo Kanban (RecruitmentStageMetadataValidator). O envio
                // deliberado deste formulário conta como a confirmação explícita exigida por algumas etapas.
                $metadataForMove = $stageMetadata;
                $metadataForMove['observacoes'] = $observacoes;
                $metadataForMove['confirm'] = true;

                $result = Candidatura::updateStage((int)$id, $stageId, $usuarioId, $metadataForMove);
                if (!($result['ok'] ?? false)) {
                    $errorType = (string)($result['error'] ?? 'exception');
                    http_response_code($errorType === 'validation' ? 422 : ($errorType === 'conflict' ? 409 : 500));
                    echo (string)($result['message'] ?? 'Falha ao atualizar candidatura.');
                    return;
                }
            } else {
                // Sem transição de etapa: apenas atualização pontual dos metadados (capacidade já existente
                // desde a Fase 1, para editar dados da etapa atual sem mover o candidato).
                if (!Candidatura::upsertStageMetadata((int)$id, $stageMetadata)) {
                    throw new \RuntimeException('Falha ao salvar metadados da etapa da candidatura.');
                }
                if (!empty($observacoes)) {
                    $notesUpdated = Candidatura::updateStatusNotes((int)$id, $candidaturaAtual['status'] ?? 'custom', $observacoes, $usuarioId);
                    if (!$notesUpdated) {
                        throw new \RuntimeException('Falha ao salvar observações da candidatura.');
                    }
                }
            }
        } catch (\Throwable $e) {
            http_response_code(500);
            echo 'Falha ao atualizar candidatura.';
            return;
        }

        // Redireciona usando base_url da aplicação
        redirect('/admin/candidaturas/' . (int)$id);
    }

    public function updateIndicacao(string $id): void
    {
        Auth::requireRole(['admin', 'rh']);
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'Falha na verificação de segurança (CSRF).';
            return;
        }
        if (!VagaVisibilidadeService::usuarioPodeVerCandidatura((int)$id)) { // VC-01
            http_response_code(404);
            echo 'Candidatura não encontrada.';
            return;
        }
        $checked = isset($_POST['indicacao_colaborador']) && (string)$_POST['indicacao_colaborador'] === '1';
        $indicacaoNomeColaborador = Security::sanitizeString($_POST['indicacao_colaborador_nome'] ?? '');
        $ok = Candidatura::updateIndicacaoColaborador((int)$id, $checked, $indicacaoNomeColaborador);
        if (!$ok) {
            http_response_code(422);
            echo 'Informe o nome do colaborador que realizou a indicação.';
            return;
        }
        redirect('/admin/candidaturas');
    }
}

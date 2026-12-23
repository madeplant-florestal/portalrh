<?php
require_once __DIR__ . '/app/core/bootstrap.php';

try {
    $cfg = Config::get();
    $baseUrl = (string)($cfg['app']['base_url'] ?? '');
    $basePath = (string)parse_url($baseUrl, PHP_URL_PATH);
    $basePath = rtrim($basePath, '/');
    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    if ($scriptDir !== '' && $scriptDir !== '/' && strncmp($requestPath, $scriptDir, strlen($scriptDir)) === 0) {
        $requestPath = substr($requestPath, strlen($scriptDir)) ?: '/';
    }

    if ($requestPath === '/' || $requestPath === '') {
        redirect('/login');
    }

    $isAdminPath = strpos($requestPath, '/admin') === 0;
    $isAdminAuthRoute = preg_match('#^/admin/(login|logout|forgot-password|reset-password(?:/[^/]+)?)$#', $requestPath) === 1;
    if ($isAdminPath && !$isAdminAuthRoute && !Auth::check()) {
        redirect('/login');
    }

    $router = new Router($basePath);

    // Banco de Talentos (BT-01): inscrição espontânea SEM vaga, confirmação por e-mail e área do candidato. Páginas públicas seguras (ver BancoTalentosPublicController).
    $router->get('/banco-de-talentos', [BancoTalentosPublicController::class, 'form']);
    $router->post('/banco-de-talentos', [BancoTalentosPublicController::class, 'enviar']);
    $router->get('/banco-de-talentos/enviado', [BancoTalentosPublicController::class, 'enviado']);
    $router->get('/banco-de-talentos/acesso', [BancoTalentosPublicController::class, 'acessoForm']);
    $router->post('/banco-de-talentos/acesso', [BancoTalentosPublicController::class, 'acessoSolicitar']);
    $router->get('/banco-de-talentos/verificar/{token}', [BancoTalentosPublicController::class, 'verificarForm']);
    $router->post('/banco-de-talentos/verificar/{token}', [BancoTalentosPublicController::class, 'verificarConfirmar']);
    $router->get('/banco-de-talentos/minha-area', [BancoTalentosPublicController::class, 'minhaArea']);
    $router->post('/banco-de-talentos/minha-area/atualizar', [BancoTalentosPublicController::class, 'atualizar']);
    $router->post('/banco-de-talentos/minha-area/disponibilidade', [BancoTalentosPublicController::class, 'disponibilidade']);
    $router->post('/banco-de-talentos/minha-area/renovar', [BancoTalentosPublicController::class, 'renovar']);
    $router->post('/banco-de-talentos/minha-area/retirar', [BancoTalentosPublicController::class, 'retirar']);
    $router->post('/banco-de-talentos/minha-area/sair', [BancoTalentosPublicController::class, 'sair']);

    $router->get('/vagas', [HomeController::class, 'index']);
    $router->get('/vaga/{id}', [HomeController::class, 'vaga']);
    // VC-01: vagas confidenciais — acesso externo SÓ pelo link exclusivo (sem login do candidato)
    $router->get('/oportunidade/{token}', [OportunidadeController::class, 'ver']);
    $router->post('/oportunidade/{token}/candidatar', [OportunidadeController::class, 'candidatar']);
    $router->post('/oportunidade/{token}/check-cpf', [OportunidadeController::class, 'checkCpf']);
    // API pública somente-leitura das vagas abertas (consumida por madeplant.com.br/trabalhe-conosco).
    // Mesma fonte de /vagas (Vaga::allActive()); só GET — qualquer outro método cai no 404 do Router.
    $router->get('/api/public/vagas', [PublicVagasApiController::class, 'index']);
    $router->post('/candidatar/{id}', [HomeController::class, 'candidatar']);

    // Pesquisa de Experiência do Candidato — página pública, sem login, acessada por token
    // aleatório (nunca sequencial/derivado de CPF). Ver PesquisaExperienciaController.
    $router->get('/experiencia/{token}', [PesquisaExperienciaController::class, 'show']);
    $router->post('/experiencia/{token}', [PesquisaExperienciaController::class, 'store']);

    // Pesquisa de Integração (onboarding) do Colaborador — página pública, sem login, acessada
    // por token aleatório (nunca sequencial/derivado de CPF/ID/e-mail). Ver
    // PesquisaIntegracaoController. Distinta de /experiencia (processo seletivo).
    $router->get('/integracao/{token}', [PesquisaIntegracaoController::class, 'show']);
    $router->post('/integracao/{token}', [PesquisaIntegracaoController::class, 'store']);

    // Pesquisa de Integração — fluxo COLETIVO via QR Code único e reutilizável (CPF + data de
    // nascimento -> contrato oficial -> pesquisa). Rotas estáticas: o Router as resolve ANTES de
    // `/integracao/{token}`, que continua atendendo os links individuais já distribuídos.
    // Ver PesquisaIntegracaoQrController.
    $router->get('/integracao', [PesquisaIntegracaoQrController::class, 'inicio']);
    $router->post('/integracao/identificar', [PesquisaIntegracaoQrController::class, 'identificar']);
    $router->get('/integracao/confirmar', [PesquisaIntegracaoQrController::class, 'confirmar']);
    $router->post('/integracao/confirmar', [PesquisaIntegracaoQrController::class, 'confirmarSelecao']);
    $router->get('/integracao/responder', [PesquisaIntegracaoQrController::class, 'responder']);
    $router->post('/integracao/responder', [PesquisaIntegracaoQrController::class, 'enviar']);
    $router->get('/integracao/obrigado', [PesquisaIntegracaoQrController::class, 'obrigado']);

    // Pesquisa de Reação — Treinamento de Integração — página pública, sem login, acessada por
    // token aleatório. Instrumento DIFERENTE de /integracao (não é a mesma pesquisa/tabela): 1
    // Campanha -> N Respostas, participação anônima opcional. Ver PesquisaReacaoIntegracaoController.
    $router->get('/pesquisa-reacao/{token}', [PesquisaReacaoIntegracaoController::class, 'show']);
    $router->post('/pesquisa-reacao/{token}', [PesquisaReacaoIntegracaoController::class, 'store']);

    // Entrevista de Desligamento — página pública, sem login, acessada por token aleatório de 256 bits
    // (só o hash é persistido). Domínio próprio: sem relação com /integracao nem /pesquisa-reacao.
    // Layout sem recursos de terceiros, Referrer-Policy no-referrer e rate limit. Ver EntrevistaDesligamentoController.
    $router->get('/entrevista-desligamento/{token}', [EntrevistaDesligamentoController::class, 'show']);
    $router->post('/entrevista-desligamento/{token}', [EntrevistaDesligamentoController::class, 'store']);
    // Layout sem recursos de terceiros, Referrer-Policy no-referrer e rate limit. Ver CartaPropostaController.
    $router->get('/carta-proposta/{token}', [CartaPropostaController::class, 'show']);
    $router->post('/carta-proposta/{token}', [CartaPropostaController::class, 'decidir']);
    $router->get('/carta-proposta/{token}/pdf', [CartaPropostaController::class, 'pdf']);

    $router->post('/api/check-cpf', [ApiController::class, 'checkCpf']);
    $router->post('/api/pipeline/move', [AdminPipelineController::class, 'move']);
    $router->post('/api/solicitacoes-vaga/move', [AdminSolicitacoesVagaKanbanController::class, 'move']);
    $router->post('/api/admin/usuarios/{id}/password', [AdminUsuariosController::class, 'adminChangePasswordApi']);

    $router->get('/login', [AuthController::class, 'login']);
    $router->post('/login', [AuthController::class, 'doLogin']);
    $router->get('/logout', [AuthController::class, 'logout']);
    $router->get('/forgot-password', [PasswordRecoveryController::class, 'requestForm']);
    $router->post('/forgot-password', [PasswordRecoveryController::class, 'sendToken']);
    $router->get('/reset-password/{token}', [PasswordRecoveryController::class, 'resetForm']);
    $router->post('/reset-password/{token}', [PasswordRecoveryController::class, 'performReset']);

    $router->get('/admin/login', [AuthController::class, 'login']);
    $router->post('/admin/login', [AuthController::class, 'doLogin']);
    $router->get('/admin/logout', [AuthController::class, 'logout']);
    $router->get('/admin/forgot-password', [PasswordRecoveryController::class, 'requestForm']);
    $router->post('/admin/forgot-password', [PasswordRecoveryController::class, 'sendToken']);
    $router->get('/admin/reset-password/{token}', [PasswordRecoveryController::class, 'resetForm']);
    $router->post('/admin/reset-password/{token}', [PasswordRecoveryController::class, 'performReset']);
    // Nova UI: /admin é a CENTRAL DO PORTAL RH (AppShell V2; sem permissão própria — só navega). O dashboard que ocupava /admin
    // (People Analytics, gate dashboard.visualizar) passou a ser uma funcionalidade própria em /admin/dashboard.
    $router->get('/admin', [AdminCentralController::class, 'index']);
    $router->get('/admin/dashboard', [AdminController::class, 'index']);
    $router->get('/admin/dashboard/dados', [AdminController::class, 'dadosDashboard']);
    $router->get('/admin/dashboard/colaboradores/exportar', [AdminController::class, 'exportarColaboradores']);
    // Rota de desenvolvimento da Central (nunca publicada): mantida só como redirecionamento para a URL canônica.
    $router->get('/admin/central', static fn() => redirect('/admin'));
    $router->get('/admin/indicadores-rh', [AdminRhIndicadoresController::class, 'index']);
    $router->get('/admin/dashboard-recrutamento', [AdminDashboardRecrutamentoController::class, 'index']);
    // Dashboard de Turnover — seis análises sobre os contratos oficiais do METADADOS. Permissão
    // individual dashboard_turnover.visualizar (ver AdminDashboardTurnoverController).
    $router->get('/admin/dashboard-turnover', [AdminDashboardTurnoverController::class, 'index']);
    // Sincronização operacional do METADADOS sob demanda (Etapa 1). O Portal só aciona a camada
    // de orquestração interna e consulta o andamento — nunca acessa o SQL Server. Ver
    // AdminMetadadosSyncController e docs/claude/roadmap-tecnico.md.
    $router->post('/admin/indicadores-rh/sincronizar', [AdminMetadadosSyncController::class, 'solicitar']);
    $router->get('/admin/indicadores-rh/sincronizar/status', [AdminMetadadosSyncController::class, 'status']);
    $router->get('/admin/colaboradores', [AdminColaboradoresController::class, 'index']);
    // Materialização sob demanda da extensão local de um contrato oficial — corrige o bloqueio
    // "Sem extensão local" (idempotente, nunca por CPF, nunca escreve em colaboradores_metadados).
    $router->post('/admin/colaboradores/materializar/{metadadosId}', [AdminColaboradoresController::class, 'materializarExtensaoLocal']);
    $router->get('/admin/colaboradores/rh/editar/{id}', [AdminColaboradoresController::class, 'editRh']);
    $router->post('/admin/colaboradores/rh/editar/{id}', [AdminColaboradoresController::class, 'updateRh']);
    // Acesso / Liderança do colaborador (sprint Solicitação/Publicação de Vagas): vincula o
    // usuário de login e define os papéis do Portal (é líder / pode solicitar vaga / líder imediato).
    $router->get('/admin/colaboradores/{id}/acesso', [AdminColaboradoresController::class, 'acesso']);
    $router->post('/admin/colaboradores/{id}/acesso', [AdminColaboradoresController::class, 'updateAcesso']);
    // Integração (onboarding) do colaborador — Sprint "Integração do Colaborador". Dado
    // operacional do Portal, nunca escrito no METADADOS.
    $router->post('/admin/colaboradores/{id}/integracao', [AdminColaboradoresController::class, 'updateIntegracao']);
    // Geração da Pesquisa de Integração (onboarding) — Sprint "Fundação do Dashboard de
    // Integração". Só permitida quando a integração já está 'realizada'.
    $router->post('/admin/colaboradores/{id}/pesquisa-integracao/gerar', [AdminColaboradoresController::class, 'gerarPesquisaIntegracao']);
    // Liberação manual da Entrevista de Desligamento (2026-10) — permite liberar a Entrevista antes
    // de o contrato aparecer rescindido no METADADOS, sem alterar nenhum dado oficial.
    $router->post('/admin/colaboradores/{id}/entrevista-desligamento/liberar', [AdminColaboradoresController::class, 'liberarEntrevistaDesligamento']);
    $router->post('/admin/colaboradores/{id}/entrevista-desligamento/cancelar-liberacao', [AdminColaboradoresController::class, 'cancelarLiberacaoEntrevistaDesligamento']);

    $router->get('/admin/avaliacoes', [AdminAvaliacoesController::class, 'index']);
    $router->get('/admin/avaliacoes/novo', [AdminAvaliacoesController::class, 'create']);
    $router->post('/admin/avaliacoes/novo', [AdminAvaliacoesController::class, 'store']);
    $router->get('/admin/avaliacoes/editar/{id}', [AdminAvaliacoesController::class, 'edit']);
    $router->post('/admin/avaliacoes/editar/{id}', [AdminAvaliacoesController::class, 'update']);
    $router->post('/admin/avaliacoes/excluir/{id}', [AdminAvaliacoesController::class, 'delete']);
    $router->get('/admin/manual', [AdminManualController::class, 'index']);
    // Sobre o sistema / versão (2026-12): painel completo só para Admin; notas de versão para todo perfil autenticado.
    $router->get('/admin/configuracoes/sobre', [AdminSobreController::class, 'index']);
    $router->post('/admin/configuracoes/sobre/verificar', [AdminSobreController::class, 'verificar']);
    $router->get('/admin/novidades', [AdminSobreController::class, 'novidades']);
    $router->post('/admin/novidades/marcar-lida', [AdminSobreController::class, 'marcarLida']);
    $router->get('/admin/pipeline', [AdminPipelineController::class, 'index']);
    $router->get('/admin/pipeline/talentos', [AdminPipelineController::class, 'talentos']);
    // Banco de Talentos (BT-01) — gestão pelo RH (admin/RH + banco_talentos.visualizar|gerenciar).
    $router->get('/admin/banco-de-talentos', [AdminBancoTalentosController::class, 'index']);
    $router->get('/admin/banco-de-talentos/funcoes', [AdminBancoTalentosController::class, 'funcoes']);
    $router->post('/admin/banco-de-talentos/funcoes', [AdminBancoTalentosController::class, 'funcaoCriar']);
    $router->post('/admin/banco-de-talentos/funcoes/sugestoes', [AdminBancoTalentosController::class, 'funcaoSugestoes']);
    $router->post('/admin/banco-de-talentos/funcoes/vincular-pendentes', [AdminBancoTalentosController::class, 'cargosVincularPendentes']);
    $router->post('/admin/banco-de-talentos/funcoes/ativar', [AdminBancoTalentosController::class, 'catalogoAtivar']);
    $router->post('/admin/banco-de-talentos/funcoes/voltar', [AdminBancoTalentosController::class, 'catalogoVoltar']);
    $router->post('/admin/banco-de-talentos/funcoes/nao-ofertar', [AdminBancoTalentosController::class, 'cargosNaoOfertar']);
    $router->post('/admin/banco-de-talentos/funcoes/reofertar', [AdminBancoTalentosController::class, 'cargosReofertar']);
    $router->get('/admin/banco-de-talentos/funcoes/{id}', [AdminBancoTalentosController::class, 'funcao']);
    $router->post('/admin/banco-de-talentos/funcoes/{id}', [AdminBancoTalentosController::class, 'funcaoSalvar']);
    $router->post('/admin/banco-de-talentos/funcoes/{id}/situacao', [AdminBancoTalentosController::class, 'funcaoSituacao']);
    $router->post('/admin/banco-de-talentos/funcoes/{id}/vincular', [AdminBancoTalentosController::class, 'funcaoVincular']);
    $router->post('/admin/banco-de-talentos/funcoes/{id}/desvincular', [AdminBancoTalentosController::class, 'funcaoDesvincular']);
    $router->get('/admin/banco-de-talentos/{id}', [AdminBancoTalentosController::class, 'show']);
    $router->get('/admin/banco-de-talentos/{id}/curriculo', [AdminBancoTalentosController::class, 'curriculo']);
    $router->post('/admin/banco-de-talentos/{id}/processo', [AdminBancoTalentosController::class, 'processo']);
    $router->post('/admin/banco-de-talentos/{id}/processo-json', [AdminBancoTalentosController::class, 'processoJson']);
    $router->post('/admin/banco-de-talentos/{id}/disponibilidade', [AdminBancoTalentosController::class, 'disponibilidade']);
    $router->post('/admin/banco-de-talentos/{id}/inativar', [AdminBancoTalentosController::class, 'inativar']);
    $router->post('/admin/banco-de-talentos/{id}/reativar', [AdminBancoTalentosController::class, 'reativar']);
    $router->post('/admin/banco-de-talentos/{id}/nota', [AdminBancoTalentosController::class, 'nota']);
    // Máquina-a-máquina, autenticado via HMAC (nunca sessão/CSRF) — ver
    // InternalMetadadosSyncController e docs/claude/roadmap-tecnico.md (Fase 4 - sincronização
    // segura de produção). Fora do prefixo /admin de propósito: não é tela administrativa.
    $router->post('/internal/metadados/colaboradores/sync', [InternalMetadadosSyncController::class, 'sync']);
    // Fase 5.1A — Estrutura Organizacional: Empresas (RHEMPRESAS) e Unidades (RHUNIDADES) como
    // dimensões oficiais sincronizadas. Mesma auth HMAC, mesmo padrão de resposta.
    $router->post('/internal/metadados/empresas/sync', [InternalMetadadosSyncController::class, 'empresas']);
    $router->post('/internal/metadados/unidades/sync', [InternalMetadadosSyncController::class, 'unidades']);
    // Fase 5.2 — Setores (RHSETORES) e Cargos (RHCARGOS) como dimensões oficiais. Chave global,
    // código string opaca. Mesma auth HMAC.
    $router->post('/internal/metadados/setores/sync', [InternalMetadadosSyncController::class, 'setores']);
    $router->post('/internal/metadados/cargos/sync', [InternalMetadadosSyncController::class, 'cargos']);

    // Configurações → Integrações (2026-10): realoca a administração da integração de Webhooks do
    // Recrutamento com o n8n, antes hospedada em /admin/recruitment-webhooks (ver auditoria técnica
    // da Etapa 1). A rota antiga GET só redireciona — as rotas POST antigas não têm uso externo
    // conhecido (só os próprios formulários da tela, já atualizados para a nova URL) e por isso não
    // foram replicadas como alias.
    $router->get('/admin/recruitment-webhooks', static fn() => redirect('/admin/configuracoes/integracoes'));
    $router->get('/admin/configuracoes/integracoes', [AdminIntegracoesController::class, 'index']);
    $router->post('/admin/configuracoes/integracoes/webhook/salvar', [AdminIntegracoesController::class, 'saveSetting']);
    $router->post('/admin/configuracoes/integracoes/webhook/regenerar-segredo', [AdminIntegracoesController::class, 'regenerateSecret']);
    $router->post('/admin/configuracoes/integracoes/webhook/testar', [AdminIntegracoesController::class, 'testWebhook']);
    $router->post('/admin/configuracoes/integracoes/webhook/processar-pendentes', [AdminIntegracoesController::class, 'processPending']);
    $router->post('/admin/configuracoes/integracoes/webhook/reenviar/{id}', [AdminIntegracoesController::class, 'retryEvent']);
    // Regras de comunicação (Etapa 3, 2026-10): associação evento/etapa -> modelo de mensagem já
    // cadastrado em Mensagens. Mesma área (Configurações -> Integrações), rotas próprias de
    // criação/edição seguindo o mesmo padrão de Empresas/Setores/Cargos (/novo, /editar/{id}).
    $router->get('/admin/configuracoes/integracoes/regras/nova', [AdminIntegracoesController::class, 'novaRegraComunicacao']);
    $router->post('/admin/configuracoes/integracoes/regras/nova', [AdminIntegracoesController::class, 'criarRegraComunicacao']);
    $router->get('/admin/configuracoes/integracoes/regras/{id}/editar', [AdminIntegracoesController::class, 'editarRegraComunicacao']);
    $router->post('/admin/configuracoes/integracoes/regras/{id}/editar', [AdminIntegracoesController::class, 'atualizarRegraComunicacao']);
    // Configurações → Mensagens (Etapa 3.1, 2026-10): realoca a administração dos modelos de
    // mensagem de /admin/mensagens para dentro de Configurações (mesmo padrão já aplicado aos
    // Webhooks na Etapa 2). Rotas GET antigas redirecionam; as rotas POST antigas não têm uso
    // externo conhecido (só os próprios formulários da tela, já atualizados para a nova URL) e por
    // isso não foram replicadas como alias.
    $router->get('/admin/mensagens', static fn() => redirect('/admin/configuracoes/mensagens'));
    $router->get('/admin/mensagens/novo', static fn() => redirect('/admin/configuracoes/mensagens/novo'));
    $router->get('/admin/mensagens/editar/{id}', static fn(string $id) => redirect('/admin/configuracoes/mensagens/editar/' . $id));
    $router->get('/admin/configuracoes/mensagens', [AdminMensagensController::class, 'index']);
    $router->get('/admin/configuracoes/mensagens/novo', [AdminMensagensController::class, 'create']);
    $router->post('/admin/configuracoes/mensagens/novo', [AdminMensagensController::class, 'store']);
    $router->get('/admin/configuracoes/mensagens/editar/{id}', [AdminMensagensController::class, 'edit']);
    $router->post('/admin/configuracoes/mensagens/editar/{id}', [AdminMensagensController::class, 'update']);
    $router->get('/admin/empresas', [AdminEmpresasController::class, 'index']);
    $router->get('/admin/empresas/novo', [AdminEmpresasController::class, 'create']);
    $router->post('/admin/empresas/novo', [AdminEmpresasController::class, 'store']);
    $router->get('/admin/empresas/editar/{id}', [AdminEmpresasController::class, 'edit']);
    $router->post('/admin/empresas/editar/{id}', [AdminEmpresasController::class, 'update']);
    $router->post('/admin/empresas/excluir/{id}', [AdminEmpresasController::class, 'delete']);
    $router->get('/admin/setores', [AdminSetoresController::class, 'index']);
    $router->get('/admin/setores/export', [AdminSetoresController::class, 'export']);
    $router->get('/admin/setores/novo', [AdminSetoresController::class, 'create']);
    $router->post('/admin/setores/novo', [AdminSetoresController::class, 'store']);
    $router->get('/admin/setores/editar/{id}', [AdminSetoresController::class, 'edit']);
    $router->post('/admin/setores/editar/{id}', [AdminSetoresController::class, 'update']);
    $router->post('/admin/setores/excluir/{id}', [AdminSetoresController::class, 'delete']);
    $router->post('/admin/setores/saneamento/empresa', [AdminSetoresController::class, 'sanitizeLegacy']);
    $router->post('/admin/setores/{setorId}/cargos/vincular', [AdminCargoSetoresController::class, 'storeBySetor']);
    $router->post('/admin/setores/{setorId}/cargos/{cargoId}/desvincular', [AdminCargoSetoresController::class, 'destroyBySetor']);
    $router->get('/admin/cargos', [AdminCargosController::class, 'index']);
    $router->get('/admin/cargos/novo', [AdminCargosController::class, 'create']);
    $router->post('/admin/cargos/novo', [AdminCargosController::class, 'store']);
    $router->get('/admin/cargos/editar/{id}', [AdminCargosController::class, 'edit']);
    $router->post('/admin/cargos/editar/{id}', [AdminCargosController::class, 'update']);
    $router->post('/admin/cargos/excluir/{id}', [AdminCargosController::class, 'delete']);
    $router->post('/admin/cargos/{cargoId}/setores/vincular', [AdminCargoSetoresController::class, 'storeByCargo']);
    $router->post('/admin/cargos/{cargoId}/setores/{setorId}/desvincular', [AdminCargoSetoresController::class, 'destroyByCargo']);
    $router->get('/admin/jornadas-trabalho', [AdminJornadasTrabalhoController::class, 'index']);
    $router->get('/admin/jornadas-trabalho/novo', [AdminJornadasTrabalhoController::class, 'create']);
    $router->post('/admin/jornadas-trabalho/novo', [AdminJornadasTrabalhoController::class, 'store']);
    $router->get('/admin/jornadas-trabalho/editar/{id}', [AdminJornadasTrabalhoController::class, 'edit']);
    $router->post('/admin/jornadas-trabalho/editar/{id}', [AdminJornadasTrabalhoController::class, 'update']);
    $router->post('/admin/jornadas-trabalho/excluir/{id}', [AdminJornadasTrabalhoController::class, 'delete']);

    $router->get('/admin/vagas', [AdminVagasController::class, 'index']);
    $router->get('/admin/vagas/novo', [AdminVagasController::class, 'create']);
    $router->post('/admin/vagas/novo', [AdminVagasController::class, 'store']);
    $router->get('/admin/vagas/editar/{id}', [AdminVagasController::class, 'edit']);
    $router->post('/admin/vagas/editar/{id}', [AdminVagasController::class, 'update']);
    $router->post('/admin/vagas/excluir/{id}', [AdminVagasController::class, 'delete']);
    // Publica um rascunho de vaga (originado de Solicitação de Vaga aprovada) — a partir daí
    // aparece na página pública.
    $router->post('/admin/vagas/{id}/publicar', [AdminVagasController::class, 'publicar']);
    // VC-01: gerenciamento do link exclusivo das vagas confidenciais (Admin/RH)
    $router->post('/admin/vagas/{id}/link/copiar', [AdminVagasController::class, 'linkCopiar']);
    $router->get('/admin/vagas/{id}/link/formulario', [AdminVagasController::class, 'linkFormulario']);
    $router->post('/admin/vagas/{id}/link/suspender', [AdminVagasController::class, 'linkSuspender']);
    $router->post('/admin/vagas/{id}/link/reativar', [AdminVagasController::class, 'linkReativar']);
    $router->post('/admin/vagas/{id}/link/regenerar', [AdminVagasController::class, 'linkRegenerar']);
    $router->get('/admin/vagas/{id}/talentos', [AdminVagasController::class, 'talentos']);
    $router->get('/admin/solicitacoes-vaga', [AdminSolicitacoesVagaController::class, 'index']);
    $router->get('/admin/solicitacoes-vaga/kanban', [AdminSolicitacoesVagaKanbanController::class, 'index']);
    $router->get('/admin/solicitacoes-vaga/nova', [AdminSolicitacoesVagaController::class, 'create']);
    $router->post('/admin/solicitacoes-vaga/nova', [AdminSolicitacoesVagaController::class, 'store']);
    $router->get('/admin/solicitacoes-vaga/substituicao/colaboradores', [AdminSolicitacoesVagaController::class, 'colaboradoresSubstituicao']);
    $router->get('/admin/solicitacoes-vaga/solicitante-contexto/{usuarioId}', [AdminSolicitacoesVagaController::class, 'solicitanteContexto']);
    $router->get('/admin/solicitacoes-vaga/{id}', [AdminSolicitacoesVagaController::class, 'show']);
    $router->post('/admin/solicitacoes-vaga/{id}/aprovar-lider', [AdminSolicitacoesVagaController::class, 'approveLeader']);
    $router->post('/admin/solicitacoes-vaga/{id}/aprovar-rh', [AdminSolicitacoesVagaController::class, 'approveRh']);
    $router->post('/admin/solicitacoes-vaga/{id}/controle-rh', [AdminSolicitacoesVagaController::class, 'updateRh']);
    $router->post('/admin/solicitacoes-vaga/{id}/substituido', [AdminSolicitacoesVagaController::class, 'corrigirSubstituido']);
    $router->post('/admin/solicitacoes-vaga/{id}/anotacao', [AdminSolicitacoesVagaController::class, 'addNota']);
    // Rede de segurança / disparo manual da geração do rascunho da vaga (solicitação já aprovada).
    $router->post('/admin/solicitacoes-vaga/{id}/gerar-vaga', [AdminSolicitacoesVagaController::class, 'gerarVaga']);
    $router->get('/admin/movimentacoes-pessoal', [AdminMovimentacoesPessoalController::class, 'index']);
    $router->get('/admin/movimentacoes-pessoal/nova', [AdminMovimentacoesPessoalController::class, 'create']);
    $router->post('/admin/movimentacoes-pessoal/nova', [AdminMovimentacoesPessoalController::class, 'store']);
    $router->get('/admin/movimentacoes-pessoal/colaboradores', [AdminMovimentacoesPessoalController::class, 'buscarColaboradores']);
    $router->get('/admin/movimentacoes-pessoal/colaboradores/{metadadosId}', [AdminMovimentacoesPessoalController::class, 'detalheColaborador']);
    $router->get('/admin/movimentacoes-pessoal/{id}', [AdminMovimentacoesPessoalController::class, 'show']);
    $router->post('/admin/movimentacoes-pessoal/{id}/editar', [AdminMovimentacoesPessoalController::class, 'update']);
    $router->post('/admin/movimentacoes-pessoal/{id}/assinar-rh', [AdminMovimentacoesPessoalController::class, 'signRh']);

    $router->get('/admin/candidaturas', [AdminCandidaturasController::class, 'index']);
    $router->get('/admin/candidaturas/{id}', [AdminCandidaturasController::class, 'show']);
    $router->get('/admin/candidaturas/{id}/download', [AdminCandidaturasController::class, 'download']);
    $router->post('/admin/candidaturas/{id}/atualizar', [AdminCandidaturasController::class, 'update']);
    $router->post('/admin/candidaturas/{id}/indicacao', [AdminCandidaturasController::class, 'updateIndicacao']);
    $router->post('/admin/candidaturas/{id}/documentos', [AdminCandidaturasController::class, 'uploadDocumento']);
    $router->get('/admin/candidaturas/{id}/documentos/{docId}', [AdminCandidaturasController::class, 'downloadDocumento']);
    $router->post('/admin/candidaturas/{id}/carta-proposta', [AdminCartaPropostaController::class, 'criar']);
    $router->get('/admin/cartas-propostas/{id}/editar', [AdminCartaPropostaController::class, 'editar']);
    $router->post('/admin/cartas-propostas/{id}', [AdminCartaPropostaController::class, 'atualizar']);
    $router->post('/admin/cartas-propostas/{id}/emitir', [AdminCartaPropostaController::class, 'emitir']);
    $router->post('/admin/cartas-propostas/{id}/preparar-envio', [AdminCartaPropostaController::class, 'prepararEnvio']);
    $router->post('/admin/cartas-propostas/{id}/confirmar-envio', [AdminCartaPropostaController::class, 'confirmarEnvio']);
    $router->get('/admin/cartas-propostas/{id}/pdf', [AdminCartaPropostaController::class, 'pdf']);
    $router->get('/admin/cartas-propostas/{id}/comprovante', [AdminCartaPropostaController::class, 'comprovante']);
    $router->post('/admin/candidaturas/{id}/exame-admissional', [AdminExameAdmissionalController::class, 'criar']);
    $router->get('/admin/exames-admissionais/{id}/editar', [AdminExameAdmissionalController::class, 'editar']);
    $router->post('/admin/exames-admissionais/{id}', [AdminExameAdmissionalController::class, 'atualizar']);
    $router->post('/admin/exames-admissionais/{id}/preparar-envio', [AdminExameAdmissionalController::class, 'prepararEnvio']);
    $router->post('/admin/exames-admissionais/{id}/confirmar-envio', [AdminExameAdmissionalController::class, 'confirmarEnvio']);
    $router->get('/admin/indicacoes', [AdminIndicacoesController::class, 'index']);
    $router->get('/admin/indicacoes/export', [AdminIndicacoesController::class, 'export']);
    $router->post('/admin/indicacoes/{id}/pagar', [AdminIndicacoesController::class, 'markPago']);
    $router->post('/admin/indicacoes/{id}/pagar/editar-data', [AdminIndicacoesController::class, 'updatePaymentDate']);
    $router->get('/api/indicacoes/{id}/status', [AdminIndicacoesController::class, 'statusApi']);
    $router->get('/api/financeiro/contas-receber/indicacoes', [AdminIndicacoesController::class, 'contasReceberApi']);
    $router->get('/api/financeiro/conciliacao/indicacoes', [AdminIndicacoesController::class, 'conciliacaoApi']);
    $router->get('/api/financeiro/relatorios/indicacoes', [AdminIndicacoesController::class, 'relatoriosFinanceirosApi']);

    $router->get('/admin/beneficios', [AdminBeneficiosController::class, 'index']);
    $router->get('/admin/beneficios/novo', [AdminBeneficiosController::class, 'create']);
    $router->post('/admin/beneficios/novo', [AdminBeneficiosController::class, 'store']);
    $router->get('/admin/beneficios/editar/{id}', [AdminBeneficiosController::class, 'edit']);
    $router->post('/admin/beneficios/editar/{id}', [AdminBeneficiosController::class, 'update']);
    $router->post('/admin/beneficios/excluir/{id}', [AdminBeneficiosController::class, 'delete']);

    $router->get('/admin/pesquisas-reacao-integracao', [AdminPesquisaReacaoIntegracaoController::class, 'index']);
    $router->post('/admin/pesquisas-reacao-integracao', [AdminPesquisaReacaoIntegracaoController::class, 'store']);
    $router->post('/admin/pesquisas-reacao-integracao/{id}/desativar', [AdminPesquisaReacaoIntegracaoController::class, 'desativar']);
    $router->get('/admin/pesquisas-reacao-integracao/{id}/resultados', [AdminPesquisaReacaoIntegracaoController::class, 'resultados']);
    // Resultados da Pesquisa de Integração (via QR) por data de integração — permissão da Integração.
    $router->get('/admin/pesquisas-reacao-integracao/integracao/{data}/resultados', [AdminPesquisaIntegracaoResultadosController::class, 'resultados']);
    // Dashboard de Integração/Onboarding (Etapa 8, 2026-10) — painel agregado, mesma permissão.
    $router->get('/admin/pesquisas-reacao-integracao/integracao/dashboard', [AdminPesquisaIntegracaoResultadosController::class, 'dashboard']);
    // Dashboard AGREGADO (Etapa 2C.2C, Gestor): só os Setores Gerenciados, mínimo de 5 respondentes, sem comentários/individuais — permissão própria.
    $router->get('/admin/dashboard-integracao-agregado', [AdminDashboardIntegracaoAgregadoController::class, 'index']);
    $router->get('/admin/dashboard-integracao-agregado/dados', [AdminDashboardIntegracaoAgregadoController::class, 'dados']);

    $router->get('/admin/pesquisa-integracao-qr', [AdminPesquisaIntegracaoQrController::class, 'index']);
    $router->post('/admin/pesquisa-integracao-qr/sessao', [AdminPesquisaIntegracaoQrController::class, 'abrir']);
    $router->post('/admin/pesquisa-integracao-qr/sessao/{id}/encerrar', [AdminPesquisaIntegracaoQrController::class, 'encerrar']);
    // Entrevista de Desligamento (administração) — permissões individuais entrevista_desligamento.*.
    $router->get('/admin/entrevistas-desligamento', [AdminEntrevistaDesligamentoController::class, 'index']);
    $router->post('/admin/entrevistas-desligamento/gerar', [AdminEntrevistaDesligamentoController::class, 'gerar']);
    $router->post('/admin/entrevistas-desligamento/{id}/regenerar', [AdminEntrevistaDesligamentoController::class, 'regenerar']);
    $router->post('/admin/entrevistas-desligamento/{id}/cancelar', [AdminEntrevistaDesligamentoController::class, 'cancelar']);
    $router->get('/admin/entrevistas-desligamento/{id}/resultado', [AdminEntrevistaDesligamentoController::class, 'resultado']);
    // PDI — Plano de Desenvolvimento Individual (V1 assistida por RH/Gestor; o colaborador NÃO tem rota/portal).
    // Permissões pdi.visualizar/gerenciar/acompanhar + escopo por linha (gestor só vê os próprios). Rotas estáticas
    // (/novo) antes de /{id}. Ver AdminPdisController.
    $router->get('/admin/pdis', [AdminPdisController::class, 'index']);
    $router->get('/admin/pdis/novo', [AdminPdisController::class, 'novo']);
    $router->post('/admin/pdis', [AdminPdisController::class, 'store']);
    // Etapa 7 — Avaliações/Feedback → PDI: rotas estáticas antes de /{id}.
    $router->get('/admin/pdis/origem', [AdminPdisController::class, 'origem']);
    $router->post('/admin/pdis/origem/criar', [AdminPdisController::class, 'criarDeOrigem']);
    $router->post('/admin/pdis/origem/vincular', [AdminPdisController::class, 'vincularExistente']);
    $router->get('/admin/pdis/{id}', [AdminPdisController::class, 'show']);
    $router->get('/admin/pdis/{id}/editar', [AdminPdisController::class, 'editar']);
    $router->post('/admin/pdis/{id}/editar', [AdminPdisController::class, 'atualizar']);
    $router->post('/admin/pdis/{id}/acompanhamentos', [AdminPdisController::class, 'acompanhar']);
    $router->post('/admin/pdis/{id}/espaco-colaborador', [AdminPdisController::class, 'espacoColaborador']);
    $router->post('/admin/pdis/{id}/evidencias', [AdminPdisController::class, 'evidencias']);
    $router->post('/admin/pdis/{id}/acoes/{ordem}/status', [AdminPdisController::class, 'statusAcao']);
    $router->post('/admin/pdis/{id}/liberar', [AdminPdisController::class, 'liberar']);
    $router->post('/admin/pdis/{id}/iniciar', [AdminPdisController::class, 'iniciar']);
    $router->post('/admin/pdis/{id}/concluir', [AdminPdisController::class, 'concluir']);
    $router->post('/admin/pdis/{id}/reabrir', [AdminPdisController::class, 'reabrir']);
    $router->post('/admin/pdis/{id}/cancelar', [AdminPdisController::class, 'cancelar']);
    $router->post('/admin/pdis/{id}/manter-desligado', [AdminPdisController::class, 'manterDesligado']);
    // Dashboard da Entrevista de Desligamento (agregado) — permissão própria dashboard_entrevista_desligamento.visualizar.
    $router->get('/admin/dashboard-entrevista-desligamento', [AdminDashboardEntrevistaDesligamentoController::class, 'index']);

    // Avaliações e Desenvolvimento (Etapa 4, 2026-09) — Avaliação do Período de Experiência (45/90) +
    // Feedback. Mesmo padrão de autorização do PDI (permissão individual + escopo por linha via
    // gestor_usuario_id). Pendências 45/90 são DERIVADAS (ver AvaliacaoExperienciaService) — a
    // avaliação só ganha linha própria quando salva/concluída, por isso a rota do formulário é
    // chaveada por {metadadosId}/{tipo}, não por um id que ainda pode não existir.
    $router->get('/admin/avaliacoes-desenvolvimento', [AdminAvaliacoesDesenvolvimentoController::class, 'index']);
    $router->get('/admin/avaliacoes-experiencia', [AdminAvaliacoesExperienciaController::class, 'index']);
    $router->get('/admin/avaliacoes-experiencia/{metadadosId}/{tipo}', [AdminAvaliacoesExperienciaController::class, 'form']);
    $router->post('/admin/avaliacoes-experiencia/{metadadosId}/{tipo}/salvar', [AdminAvaliacoesExperienciaController::class, 'salvar']);
    $router->post('/admin/avaliacoes-experiencia/{id}/concluir', [AdminAvaliacoesExperienciaController::class, 'concluir']);
    $router->post('/admin/avaliacoes-experiencia/{id}/ciencia', [AdminAvaliacoesExperienciaController::class, 'ciencia']);
    $router->post('/admin/avaliacoes-experiencia/{id}/reabrir', [AdminAvaliacoesExperienciaController::class, 'reabrir']);

    $router->get('/admin/feedbacks', [AdminFeedbacksController::class, 'index']);
    $router->get('/admin/feedbacks/novo', [AdminFeedbacksController::class, 'novo']);
    $router->post('/admin/feedbacks', [AdminFeedbacksController::class, 'store']);
    $router->get('/admin/feedbacks/{id}/editar', [AdminFeedbacksController::class, 'editar']);
    $router->post('/admin/feedbacks/{id}/editar', [AdminFeedbacksController::class, 'atualizar']);
    $router->post('/admin/feedbacks/{id}/concluir', [AdminFeedbacksController::class, 'concluir']);
    $router->post('/admin/feedbacks/{id}/espaco-colaborador', [AdminFeedbacksController::class, 'espacoColaborador']);
    $router->post('/admin/feedbacks/{id}/ciencia', [AdminFeedbacksController::class, 'ciencia']);
    $router->post('/admin/feedbacks/{id}/reabrir', [AdminFeedbacksController::class, 'reabrir']);

    // Avaliação de Desempenho NATIVA (Etapa 6, 2026-09) — NÃO usa/depende do legado /admin/avaliacoes.
    // Vários ciclos por contrato são permitidos (sem UNIQUE), por isso o formulário é chaveado pelo
    // {id} da avaliação já criada, com um fluxo /novo de busca de colaborador (mesmo padrão de feedbacks).
    $router->get('/admin/avaliacoes-desempenho', [AdminAvaliacoesDesempenhoController::class, 'index']);
    $router->get('/admin/avaliacoes-desempenho/novo', [AdminAvaliacoesDesempenhoController::class, 'novo']);
    $router->post('/admin/avaliacoes-desempenho', [AdminAvaliacoesDesempenhoController::class, 'store']);
    $router->get('/admin/avaliacoes-desempenho/{id}/editar', [AdminAvaliacoesDesempenhoController::class, 'editar']);
    $router->post('/admin/avaliacoes-desempenho/{id}/editar', [AdminAvaliacoesDesempenhoController::class, 'atualizar']);
    $router->post('/admin/avaliacoes-desempenho/{id}/concluir', [AdminAvaliacoesDesempenhoController::class, 'concluir']);
    $router->post('/admin/avaliacoes-desempenho/{id}/cancelar', [AdminAvaliacoesDesempenhoController::class, 'cancelar']);
    $router->post('/admin/avaliacoes-desempenho/{id}/ciencia', [AdminAvaliacoesDesempenhoController::class, 'ciencia']);
    $router->post('/admin/avaliacoes-desempenho/{id}/reabrir', [AdminAvaliacoesDesempenhoController::class, 'reabrir']);

    $router->get('/admin/usuarios', [AdminUsuariosController::class, 'index']);
    $router->get('/admin/usuarios/novo', [AdminUsuariosController::class, 'create']);
    $router->get('/admin/usuarios/metadados/buscar', [AdminUsuariosController::class, 'buscarMetadados']);
    $router->get('/admin/usuarios/{id}', [AdminUsuariosController::class, 'show']);
    $router->post('/admin/usuarios/novo', [AdminUsuariosController::class, 'store']);
    $router->post('/admin/usuarios/supervisor/garantir', [AdminSupervisorController::class, 'ensure']);
    // Diagnóstico somente leitura da sessão no servidor web (Supervisor Geral) — prova na hospedagem que o prazo configurado é cumprido.
    $router->get('/admin/usuarios/supervisor/sessao', [AdminSupervisorController::class, 'sessao']);
    // TEMPORÁRIO: diagnóstico do IP do visitante (Supervisor Geral, somente leitura). Remover após a verificação em produção.
    $router->get('/admin/usuarios/supervisor/ip', [AdminSupervisorController::class, 'ipDiagnostico']);
    // Diagnóstico de envio de e-mail (SMTP) — exclusivo do Supervisor Geral; o POST exige CSRF e é limitado.
    $router->get('/admin/usuarios/supervisor/email', [AdminSupervisorController::class, 'emailDiagnostico']);
    $router->post('/admin/usuarios/supervisor/email/testar', [AdminSupervisorController::class, 'emailTestar']);
    $router->post('/admin/usuarios/{id}/supervisor-geral', [AdminUsuariosController::class, 'alterarSupervisorGeral']);
    $router->post('/admin/usuarios/{id}/role', [AdminUsuariosController::class, 'updateRole']);
    $router->post('/admin/usuarios/{id}/status', [AdminUsuariosController::class, 'updateStatus']);
    $router->post('/admin/usuarios/{id}/vaga-acesso', [AdminUsuariosController::class, 'updateVagaAcesso']);
    // Gestor Imediato (usuarios.gestor_usuario_id) — hierarquia própria do Portal, independente do aprovador de vaga.
    $router->post('/admin/usuarios/{id}/gestor', [AdminUsuariosController::class, 'updateGestor']);
    $router->post('/admin/usuarios/{id}/metadados-vinculo', [AdminUsuariosController::class, 'vincularMetadados']);
    $router->post('/admin/usuarios/{id}/contexto-organizacional', [AdminUsuariosController::class, 'updateContextoOrganizacional']);
    // Setores gerenciados (Bloco 7) — base do filtro por Gestor; independente de Contexto Organizacional/Gestor Imediato.
    $router->post('/admin/usuarios/{id}/setores-gerenciados', [AdminUsuariosController::class, 'updateSetoresGerenciados']);
    $router->post('/admin/usuarios/{id}/permissoes', [AdminUsuariosController::class, 'updatePermissoes']);
    $router->post('/admin/usuarios/{id}/excluir', [AdminUsuariosController::class, 'delete']);

    $router->dispatch();
} catch (\Throwable $e) {
    error_log((string)$e);
    http_response_code(500);
    echo "Erro interno do sistema.";
}

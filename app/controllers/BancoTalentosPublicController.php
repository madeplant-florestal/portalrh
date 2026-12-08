<?php

/**
 * Banco de Talentos — páginas PÚBLICAS (BT-01): inscrição espontânea (sem vaga), confirmação por e-mail, acesso do candidato ao próprio cadastro
 * (consultar, atualizar, disponibilidade, renovar consentimento, retirar consentimento).
 *
 * Segurança: layout `publico-seguro` (sem recurso de terceiro), CSP restritiva, Referrer-Policy no-referrer, no-store, CSRF em todo POST,
 * rate limit (IP e CPF), token de e-mail de uso único trocado por SESSÃO curta (o token não fica na URL da área do candidato), respostas
 * idênticas para CPF novo/existente/desconhecido (sem enumeração) e o link de acesso SEMPRE para o e-mail já cadastrado. CPF, e-mail e token nunca
 * vão a log nem a parâmetro de URL. A inscrição NÃO cria candidatura e não depende de vaga aberta.
 */
class BancoTalentosPublicController extends Controller
{
    private const SESSAO_ID = 'bt_cadastro_id';
    private const SESSAO_ATE = 'bt_sessao_ate';

    /** @var callable|null Só em CLI (testes): substitui o envio real de e-mail. (para, assunto, corpo) => ['ok'=>bool,'etapa'=>string] */
    public static $enviadorParaTeste = null;
    /** @var array<int,string>|null Só em CLI (testes): quando array, os redirecionamentos são registrados em vez de executados (sem exit). */
    public static ?array $redirecionamentos = null;
    /** Último status HTTP renderizado (testes em CLI, onde o cabeçalho real não é observável). */
    public static int $ultimoStatus = 200;

    public static function enviarCabecalhosSeguros(bool $indexavel = false): void
    {
        if (headers_sent()) {
            return;
        }
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        if (!$indexavel) {
            header('X-Robots-Tag: noindex, nofollow, noarchive');
        }
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self' data:; font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    }

    // ---- inscrição -----------------------------------------------------------------------------------------------------------

    public function form(): void
    {
        self::enviarCabecalhosSeguros(true);
        if (!BancoTalentosRepository::disponivel()) {
            $this->mensagem('Banco de Talentos indisponível', 'O cadastro no Banco de Talentos ainda não está disponível. Volte em breve.', 503);
            return;
        }
        $this->renderForm([], [], 200);
    }

    public function enviar(): void
    {
        self::enviarCabecalhosSeguros();
        if (!BancoTalentosRepository::disponivel()) {
            $this->mensagem('Banco de Talentos indisponível', 'O cadastro no Banco de Talentos ainda não está disponível. Volte em breve.', 503);
            return;
        }
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            $this->renderForm(['_geral' => 'Sua sessão expirou. Recarregue a página e tente novamente.'], $_POST, 400);
            return;
        }
        $cpfBruto = BancoTalentosService::normalizarCpf((string)($_POST['cpf'] ?? ''));
        if (!Security::rateLimitConsume('bt_cadastro_ip', hash('sha256', Security::clientIp()), 8, 900)
            || !Security::rateLimitConsume('bt_cadastro_cpf', hash('sha256', $cpfBruto), 5, 900)) {
            $this->mensagem('Muitas tentativas', 'Recebemos muitas tentativas em pouco tempo. Aguarde alguns minutos e tente novamente.', 429);
            return;
        }
        // Honeypot: campo invisível que pessoas não preenchem; robôs sim. Resposta idêntica à de sucesso (sem pista).
        if (trim((string)($_POST['website'] ?? '')) !== '') {
            $this->redirecionar('/banco-de-talentos/enviado');
            return;
        }
        if (!self::emailDisponivel()) {
            $this->renderForm(['_geral' => 'O envio do e-mail de confirmação está indisponível no momento. Tente novamente mais tarde — sua inscrição não foi registrada.'], $_POST, 503);
            return;
        }

        $service = new BancoTalentosService();
        $v = $service->validar($_POST, true);
        if ($v['erros'] !== []) {
            $this->renderForm($v['erros'], $_POST, 422);
            return;
        }
        // Limite por DESTINATÁRIO (além de IP e CPF): CPFs diferentes não podem encher a caixa de um mesmo e-mail digitado.
        $digitado = (string)$v['dados']['email'];
        if (!self::destinoPermitido($digitado)) {
            $this->mensagem('Muitas tentativas', 'Recebemos muitas tentativas em pouco tempo. Aguarde alguns minutos e tente novamente.', 429);
            return;
        }
        // CPF já cadastrado: o link vai para o e-mail CADASTRADO, que também passa pelo limite por destinatário (o digitado já foi contado acima).
        $autorizar = static fn(string $cadastrado): bool => mb_strtolower($cadastrado) === mb_strtolower($digitado) || self::destinoPermitido($cadastrado);
        try {
            $r = $service->cadastrar($v['dados'], $_FILES['curriculo'] ?? null, $autorizar);
        } catch (RuntimeException $e) {
            $this->renderForm(['curriculo' => $e->getMessage()], $_POST, 422); // mensagens de RuntimeException são seguras (upload)
            return;
        } catch (Throwable $e) {
            Logger::exception($e, 'ERROR', ['controller' => 'BancoTalentosPublicController', 'acao' => 'enviar']);
            $this->mensagem('Não foi possível concluir', 'Não foi possível registrar sua inscrição agora. Tente novamente em instantes.', 500);
            return;
        }
        // 'criado' e 'existente' terminam IGUAIS para o visitante (sem enumeração de CPF/e-mail).
        if (empty($r['bloqueado'])) {
            $this->enviarEmailVerificacao($service, $r['cadastro_id'], $r['email'], $r['token'], $r['proposito']);
        }
        $this->redirecionar('/banco-de-talentos/enviado');
    }

    public function enviado(): void
    {
        self::enviarCabecalhosSeguros();
        $this->mensagem('Verifique seu e-mail', 'Se os dados estiverem corretos, enviamos um e-mail com o link para CONFIRMAR sua inscrição (e, se você já tinha cadastro, um link para acessá-lo). '
            . 'Confira também a caixa de spam. A inscrição só vale depois da confirmação. Se o e-mail não chegar em alguns minutos, use “Já me inscrevi” para pedir um novo link.', 200, true);
    }

    // ---- acesso do candidato ---------------------------------------------------------------------------------------------------

    public function acessoForm(): void
    {
        self::enviarCabecalhosSeguros();
        $this->render('banco_talentos/acesso', ['erro' => null, 'titulo' => 'Acessar meu cadastro — Banco de Talentos Madeplant']);
    }

    public function acessoSolicitar(): void
    {
        self::enviarCabecalhosSeguros();
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            $this->render('banco_talentos/acesso', ['erro' => 'Sua sessão expirou. Recarregue a página e tente novamente.', 'titulo' => 'Acessar meu cadastro — Banco de Talentos Madeplant'], 400);
            return;
        }
        $cpf = BancoTalentosService::normalizarCpf((string)($_POST['cpf'] ?? ''));
        if (!Security::rateLimitConsume('bt_acesso_ip', hash('sha256', Security::clientIp()), 10, 900)
            || !Security::rateLimitConsume('bt_acesso_cpf', hash('sha256', $cpf), 3, 900)) {
            $this->mensagem('Muitas tentativas', 'Recebemos muitas tentativas em pouco tempo. Aguarde alguns minutos e tente novamente.', 429);
            return;
        }
        if (BancoTalentosRepository::disponivel() && self::emailDisponivel()) {
            $service = new BancoTalentosService();
            $r = $service->solicitarAcessoPorCpf($cpf, static fn(string $cadastrado): bool => self::destinoPermitido($cadastrado));
            if ($r !== null && empty($r['bloqueado'])) {
                $this->enviarEmailVerificacao($service, $r['cadastro_id'], $r['email'], $r['token'], $r['proposito']);
            }
        }
        // Resposta idêntica para CPF conhecido, desconhecido, inválido ou e-mail indisponível.
        $this->mensagem('Verifique seu e-mail', 'Se existir um cadastro com este CPF, enviamos um link de acesso para o e-mail cadastrado. O link vale por poucos minutos.', 200);
    }

    public function verificarForm(string $token): void
    {
        self::enviarCabecalhosSeguros();
        if ($this->moduloIndisponivel()) {
            return;
        }
        if ($this->tokenBloqueado()) {
            $this->mensagem('Muitas tentativas', 'Aguarde alguns minutos e tente novamente.', 429);
            return;
        }
        $info = (new BancoTalentosService())->inspecionarToken($token);
        if ($info === null) {
            $this->registrarTokenInvalido();
            $this->mensagem('Link inválido ou expirado', 'Este link não é mais válido. Solicite um novo em “Já me inscrevi”.', 410, true);
            return;
        }
        // Interstitial: o GET nunca consome o token (leitores de e-mail/antivírus que "abrem" links não o gastam).
        $this->render('banco_talentos/verificar', ['proposito' => $info['proposito'], 'novoEmail' => $info['novo_email_mascarado'], 'token' => $token, 'csrf' => Security::csrfToken(), 'titulo' => 'Confirmação — Banco de Talentos Madeplant']);
    }

    public function verificarConfirmar(string $token): void
    {
        self::enviarCabecalhosSeguros();
        if ($this->moduloIndisponivel()) {
            return;
        }
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            $this->mensagem('Sessão expirada', 'Recarregue a página do link e tente novamente.', 400);
            return;
        }
        if ($this->tokenBloqueado()) {
            $this->mensagem('Muitas tentativas', 'Aguarde alguns minutos e tente novamente.', 429);
            return;
        }
        $r = (new BancoTalentosService())->usarToken($token);
        if ($r === null) {
            $this->registrarTokenInvalido();
            $this->mensagem('Link inválido ou expirado', 'Este link não é mais válido. Solicite um novo em “Já me inscrevi”.', 410, true);
            return;
        }
        if ($r['proposito'] === 'email') {
            // Troca confirmada no novo endereço. Não abre sessão (quem confirmou provou o NOVO e-mail, não pediu acesso à área); avisa o endereço anterior.
            $service = new BancoTalentosService();
            $base = self::linkBase();
            $this->enviarEmail($service, $r['cadastro_id'], (string)$r['email_antigo'], 'O e-mail do seu cadastro no Banco de Talentos foi alterado',
                $service->corpoEmailAlterado(BancoTalentosService::mascararEmail((string)$r['email_novo'])), 'aviso ao e-mail anterior');
            $this->mensagem('E-mail atualizado', 'O e-mail do seu cadastro no Banco de Talentos foi alterado. Para consultar ou atualizar seus dados, peça um link de acesso em “Já me inscrevi”.', 200, $base !== null);
            return;
        }
        if ($r['proposito'] === 'confirmar') {
            $this->abrirSessao($r['cadastro_id']);
            $this->mensagem('Inscrição confirmada', 'Seu cadastro no Banco de Talentos está ATIVO. Nossa equipe de RH poderá considerar seu perfil em futuras oportunidades. '
                . 'Você pode consultar ou atualizar seus dados, mudar sua disponibilidade e renovar ou retirar seu consentimento quando quiser.', 200, false, true);
            return;
        }
        $this->abrirSessao($r['cadastro_id']);
        $this->redirecionar('/banco-de-talentos/minha-area');
    }

    // ---- área do candidato (sessão) ---------------------------------------------------------------------------------------------

    public function minhaArea(): void
    {
        self::enviarCabecalhosSeguros();
        if ($this->moduloIndisponivel()) {
            return;
        }
        $id = $this->sessaoCadastroId();
        if ($id === null) {
            $this->mensagem('Sessão expirada', 'Para acessar seu cadastro, solicite um novo link.', 401, true);
            return;
        }
        $this->renderMinhaArea($id, [], $_SESSION['bt_flash'] ?? null);
        unset($_SESSION['bt_flash']);
    }

    public function atualizar(): void
    {
        $id = $this->acaoAutenticada();
        if ($id === null) {
            return;
        }
        $service = new BancoTalentosService();
        $v = $service->validar($_POST, false);
        if ($v['erros'] !== []) {
            $this->renderMinhaArea($id, $v['erros'], null, 422, $_POST);
            return;
        }
        try {
            $service->atualizarDados($id, $v['dados'], $_FILES['curriculo'] ?? null);
        } catch (RuntimeException $e) {
            $this->renderMinhaArea($id, ['curriculo' => $e->getMessage()], null, 422, $_POST);
            return;
        }
        $_SESSION['bt_flash'] = 'Seus dados foram atualizados.' . $this->tratarTrocaEmail($service, $id, (string)$v['dados']['email']);
        $this->redirecionar('/banco-de-talentos/minha-area');
    }

    public function disponibilidade(): void
    {
        $id = $this->acaoAutenticada();
        if ($id === null) {
            return;
        }
        $ok = (new BancoTalentosService())->definirDisponibilidade($id, (string)($_POST['disponibilidade'] ?? ''));
        $_SESSION['bt_flash'] = $ok ? 'Disponibilidade atualizada.' : 'Não foi possível atualizar a disponibilidade.';
        $this->redirecionar('/banco-de-talentos/minha-area');
    }

    public function renovar(): void
    {
        $id = $this->acaoAutenticada();
        if ($id === null) {
            return;
        }
        $service = new BancoTalentosService();
        $ok = $service->renovar($id, !empty($_POST['consentimento']));
        $cad = $ok ? null : $service->repositorio()->find($id);
        $_SESSION['bt_flash'] = $ok ? 'Consentimento renovado: seu cadastro está ativo.'
            : (($cad !== null && BancoTalentosService::bloqueadoPeloRh($cad))
                ? 'Seu cadastro foi inativado pelo RH da Madeplant e não pode ser reativado por aqui. Entre em contato com o RH.'
                : 'Para renovar é necessário marcar o consentimento.');
        $this->redirecionar('/banco-de-talentos/minha-area');
    }

    public function retirar(): void
    {
        $id = $this->acaoAutenticada();
        if ($id === null) {
            return;
        }
        $ok = (new BancoTalentosService())->retirarConsentimento($id);
        $_SESSION['bt_flash'] = $ok ? 'Consentimento retirado. Seu cadastro não será mais considerado em novos convites. Candidaturas a vagas que você já iniciou não foram alteradas.' : null;
        $this->redirecionar('/banco-de-talentos/minha-area');
    }

    public function sair(): void
    {
        self::enviarCabecalhosSeguros();
        if (Security::csrfCheck($_POST['csrf'] ?? '')) {
            unset($_SESSION[self::SESSAO_ID], $_SESSION[self::SESSAO_ATE], $_SESSION['bt_flash']);
        }
        $this->mensagem('Você saiu', 'Sua sessão no Banco de Talentos foi encerrada.', 200);
    }

    // ---- internos --------------------------------------------------------------------------------------------------------------

    private function acaoAutenticada(): ?int
    {
        self::enviarCabecalhosSeguros();
        if ($this->moduloIndisponivel()) {
            return null;
        }
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            $this->mensagem('Sessão expirada', 'Recarregue a página e tente novamente.', 400, true);
            return null;
        }
        $id = $this->sessaoCadastroId();
        if ($id === null) {
            $this->mensagem('Sessão expirada', 'Para acessar seu cadastro, solicite um novo link.', 401, true);
            return null;
        }
        if (!Security::rateLimitConsume('bt_area_ip', hash('sha256', Security::clientIp()), 60, 600)) {
            $this->mensagem('Muitas tentativas', 'Aguarde alguns minutos e tente novamente.', 429);
            return null;
        }
        return $id;
    }

    /** Código publicado antes da migration: responde 503 genérico SEM tocar nas tabelas (nenhum token é consultado). */
    private function moduloIndisponivel(): bool
    {
        if (BancoTalentosRepository::disponivel()) {
            return false;
        }
        $this->mensagem('Banco de Talentos indisponível', 'O Banco de Talentos ainda não está disponível. Volte em breve.', 503);
        return true;
    }

    private function sessaoCadastroId(): ?int
    {
        $id = (int)($_SESSION[self::SESSAO_ID] ?? 0);
        $ate = (int)($_SESSION[self::SESSAO_ATE] ?? 0);
        if ($id <= 0 || $ate < time()) {
            unset($_SESSION[self::SESSAO_ID], $_SESSION[self::SESSAO_ATE]);
            return null;
        }
        $_SESSION[self::SESSAO_ATE] = time() + BancoTalentosService::SESSAO_MINUTOS * 60; // janela deslizante
        return $id;
    }

    private function abrirSessao(int $cadastroId): void
    {
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true); // anti fixação de sessão
        }
        $_SESSION[self::SESSAO_ID] = $cadastroId;
        $_SESSION[self::SESSAO_ATE] = time() + BancoTalentosService::SESSAO_MINUTOS * 60;
    }

    /** URL-base dos links dos e-mails: SÓ a configurada no servidor (app.base_url). Nunca derivada de Host/X-Forwarded-*. null = indisponível. */
    private static function linkBase(): ?string
    {
        return Config::baseUrlParaLinks();
    }

    /** Limite por destinatário: no máximo 4 e-mails por hora para o mesmo endereço, qualquer que seja o CPF/IP/fluxo. */
    private static function destinoPermitido(string $email): bool
    {
        return Security::rateLimitConsume('bt_email_destino', hash('sha256', mb_strtolower(trim($email))), 4, 3600);
    }

    private function enviarEmailVerificacao(BancoTalentosService $service, int $cadastroId, string $email, string $token, string $proposito): void
    {
        $base = self::linkBase();
        if ($base === null) {
            Logger::error('Banco de Talentos: app.base_url ausente ou inválida; e-mail de verificação NÃO enviado', ['cadastro_id' => $cadastroId]);
            return;
        }
        $assunto = $proposito === 'confirmar' ? 'Confirme sua inscrição no Banco de Talentos Madeplant' : 'Acesso ao seu cadastro no Banco de Talentos Madeplant';
        $this->enviarEmail($service, $cadastroId, $email, $assunto, $service->corpoVerificacao($proposito, $base . '/banco-de-talentos/verificar/' . $token), 'e-mail de ' . $proposito);
    }

    /**
     * Envia e registra no histórico o que de fato sabemos: "aceito pelo SMTP" NÃO é "entregue" (não há confirmação de entrega). No log e no histórico só vão
     * o id do cadastro e a etapa da falha — nunca endereço, link, token ou mensagem do servidor.
     */
    private function enviarEmail(BancoTalentosService $service, int $cadastroId, string $para, string $assunto, string $corpo, string $contexto): bool
    {
        $envio = (PHP_SAPI === 'cli' && is_callable(self::$enviadorParaTeste))
            ? (self::$enviadorParaTeste)($para, $assunto, $corpo)
            : Mailer::enviar($para, $assunto, $corpo);
        $ok = !empty($envio['ok']);
        $etapa = (string)($envio['etapa'] ?? '');
        $service->repositorio()->registrarHistorico($cadastroId, $ok ? 'email_aceito_smtp' : 'email_falhou',
            $contexto . ($ok ? ': aceito pelo servidor SMTP (entrega não confirmada).' : ': não enviado (etapa ' . $etapa . ').'), null);
        if (!$ok) {
            Logger::warning('Banco de Talentos: e-mail não enviado', ['cadastro_id' => $cadastroId, 'etapa' => $etapa]);
        }
        return $ok;
    }

    /**
     * E-mail diferente do cadastrado na área do candidato: NÃO troca. Envia o link de confirmação ao NOVO endereço e um aviso ao atual.
     * Retorna o complemento da mensagem ao candidato ('' se o e-mail não mudou).
     */
    private function tratarTrocaEmail(BancoTalentosService $service, int $id, string $novoEmail): string
    {
        $cad = $service->repositorio()->find($id);
        if ($cad === null || mb_strtolower(trim($novoEmail)) === mb_strtolower((string)$cad['email'])) {
            return '';
        }
        $base = self::linkBase();
        if ($base === null || !self::emailDisponivel()) {
            return ' O e-mail NÃO foi alterado: o envio de e-mails está indisponível no momento. Tente novamente mais tarde.';
        }
        if (!Security::rateLimitConsume('bt_troca_email', hash('sha256', (string)$id), 3, 86400)) {
            return ' O e-mail NÃO foi alterado: há muitos pedidos de troca hoje. Tente novamente amanhã.';
        }
        $r = $service->solicitarTrocaEmail($id, $novoEmail, static fn(string $novo): bool => self::destinoPermitido($novo));
        switch ($r['situacao']) {
            case 'enviado':
                $this->enviarEmail($service, $id, $r['email_novo'], 'Confirme o novo e-mail do seu cadastro no Banco de Talentos Madeplant',
                    $service->corpoTrocaEmailNovo($base . '/banco-de-talentos/verificar/' . $r['token']), 'confirmação de troca ao novo e-mail');
                $this->enviarEmail($service, $id, $r['email_antigo'], 'Pedido de troca do e-mail do seu cadastro no Banco de Talentos',
                    $service->corpoTrocaEmailAntigo(BancoTalentosService::mascararEmail($r['email_novo'])), 'aviso ao e-mail atual');
                return ' O e-mail ainda NÃO foi alterado: enviamos um link de confirmação para o novo endereço (válido por 2 horas). Até a confirmação, o e-mail atual continua valendo.';
            case 'limite':
                return ' O e-mail NÃO foi alterado: há muitos pedidos para esse endereço. Tente novamente mais tarde.';
            default:
                return ' O e-mail NÃO foi alterado: não foi possível processar a troca agora.';
        }
    }

    /** O envio precisa estar pronto de verdade (SMTP completo, não só "enabled") e haver URL-base confiável: sem isso ninguém confirma, e não fingimos envio. */
    private static function emailDisponivel(): bool
    {
        if (self::linkBase() === null) {
            return false;
        }
        if (PHP_SAPI === 'cli' && is_callable(self::$enviadorParaTeste)) {
            return true;
        }
        return Mailer::pronto()['ok'];
    }

    private function tokenBloqueado(): bool
    {
        return Security::rateLimitCheck('bt_token_invalido', hash('sha256', Security::clientIp()), 10, 600, 900)['blocked'];
    }

    private function registrarTokenInvalido(): void
    {
        $rl = Security::rateLimitCheck('bt_token_invalido', hash('sha256', Security::clientIp()), 10, 600, 900);
        Security::rateLimitHit($rl['file'], $rl['data'], false, 900, 10, 600);
    }

    private function redirecionar(string $caminho): void
    {
        if (PHP_SAPI === 'cli' && self::$redirecionamentos !== null) {
            self::$redirecionamentos[] = $caminho;
            return;
        }
        redirect($caminho);
    }

    private function render(string $template, array $params, int $status = 200): void
    {
        self::$ultimoStatus = $status;
        if ($status !== 200 && !headers_sent()) {
            http_response_code($status);
        }
        $params += ['noIndex' => true];
        $this->view->render($template, $params, 'layouts/publico-seguro');
    }

    private function mensagem(string $titulo, string $texto, int $status, bool $linkAcesso = false, bool $linkMinhaArea = false): void
    {
        $this->render('banco_talentos/mensagem', ['titulo' => $titulo . ' — Banco de Talentos Madeplant', 'tituloMensagem' => $titulo, 'texto' => $texto, 'linkAcesso' => $linkAcesso, 'linkMinhaArea' => $linkMinhaArea], $status);
    }

    private function renderForm(array $erros, array $valores, int $status): void
    {
        $this->render('banco_talentos/form', [
            'titulo' => 'Banco de Talentos — Madeplant',
            'erros' => $erros, 'v' => $valores, 'csrf' => Security::csrfToken(),
            'finalidade' => BancoTalentosService::FINALIDADE, 'validadeMeses' => BancoTalentosService::configuracao()['validade_meses'],
            'termoVersao' => BancoTalentosService::TERMO_VERSAO,
        ] + $this->opcoesDeInteresse(), $status);
    }

    private function renderMinhaArea(int $id, array $erros, ?string $flash, int $status = 200, array $valores = []): void
    {
        $service = new BancoTalentosService();
        $repo = $service->repositorio();
        $c = $repo->find($id);
        if ($c === null) {
            $this->mensagem('Cadastro indisponível', 'Não foi possível carregar seu cadastro.', 404, true);
            return;
        }
        $this->render('banco_talentos/minha_area', [
            'titulo' => 'Meu cadastro — Banco de Talentos Madeplant', 'c' => $c, 'erros' => $erros, 'flash' => $flash, 'v' => $valores, 'csrf' => Security::csrfToken(),
            'cargosSelecionados' => array_column($repo->cargosDoCadastro($id), 'id'),
            'funcoesSelecionadas' => BancoTalentosFuncaoRepository::disponivel() ? array_column((new BancoTalentosFuncaoRepository())->interessesDoCadastro($id), 'id') : [],
            'cargosAnteriores' => array_column($repo->cargosDoCadastro($id), 'nome'),
            'consentimentos' => $repo->consentimentos($id), 'situacao' => BancoTalentosService::situacao($c),
            'finalidade' => BancoTalentosService::FINALIDADE, 'validadeMeses' => BancoTalentosService::configuracao()['validade_meses'],
        ] + $this->opcoesDeInteresse(), $status);
    }

    /** Funções publicadas (modo função) ou, na falta delas, os cargos oficiais. */
    private function opcoesDeInteresse(): array
    {
        return BancoTalentosFuncaoRepository::emUso()
            ? ['funcoes' => (new BancoTalentosFuncaoRepository())->ativas(), 'cargos' => []]
            : ['funcoes' => null, 'cargos' => (new CatalogoMetadadosRepository('cargos'))->listarOficiais()];
    }
}

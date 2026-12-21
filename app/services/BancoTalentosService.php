<?php

/**
 * Banco de Talentos (BT-01) — regras de negócio do cadastro espontâneo.
 *
 * Identidade: CPF normalizado (11 dígitos, UNIQUE). Nenhuma candidatura é criada nem alterada aqui; o cadastro é independente das
 * candidaturas a vagas (BT-03 criará candidaturas independentes SEM remover este registro). Interesses = FUNÇÕES de interesse (nomes
 * simples ligados a cargos oficiais) quando houver função ativa; sem elas, cargos oficiais (`cargos.id`). Sem matching/convites (BT-02/BT-03).
 *
 * Segurança: o token de verificação (e-mail) só existe em claro no e-mail; no banco fica o SHA-256. Quem informa um CPF que já existe NUNCA
 * recebe dado algum do cadastro existente: o link de acesso vai para o e-mail JÁ cadastrado e a resposta pública é idêntica. Nada aqui registra
 * CPF, e-mail, token ou currículo em log.
 *
 * Situações (`status`): pendente (e-mail ainda não confirmado) · ativo · inativo (vencido) · retirado (consentimento retirado).
 * Disponibilidade (`disponibilidade`): disponivel | indisponivel (temporária) — só `ativo`+`disponivel` aparece na coluna do Kanban.
 */
class BancoTalentosService
{
    public const TERMO_VERSAO = '2026-12-v1';
    public const FINALIDADE = 'Manter meu cadastro e currículo no Banco de Talentos da Madeplant para ser considerado(a) em oportunidades futuras.';
    public const TOKEN_CONFIRMAR_MINUTOS = 2880; // 48 h
    public const TOKEN_ACESSO_MINUTOS = 30;
    public const TOKEN_EMAIL_MINUTOS = 120; // confirmação de TROCA de e-mail (enviada ao NOVO endereço)
    /** Cadastro PENDENTE (e-mail nunca confirmado) há mais que isto é considerado abandonado: uma nova inscrição com o mesmo CPF o substitui. */
    public const PENDENTE_ABANDONO_DIAS = 7;
    public const SESSAO_MINUTOS = 30;
    public const MAX_CARGOS = 10;

    /** Só em CLI (testes): substitui `banco_talentos.*` sem tocar em local.php. */
    public static ?array $configParaTeste = null;

    private BancoTalentosRepository $repo;

    public function __construct(?BancoTalentosRepository $repo = null)
    {
        $this->repo = $repo ?? new BancoTalentosRepository();
    }

    public function repositorio(): BancoTalentosRepository
    {
        return $this->repo;
    }

    /**
     * Configuração efetiva (`banco_talentos.*` em app/config/local.php, FORA do Git): validade_meses (padrão 12) e avisos_dias (padrão [30, 7]).
     *
     * @return array{validade_meses:int,avisos_dias:int[]}
     */
    public static function configuracao(?array $cfgBruto = null): array
    {
        $cfg = $cfgBruto ?? (PHP_SAPI === 'cli' && self::$configParaTeste !== null ? self::$configParaTeste : (array)(Config::app()['banco_talentos'] ?? []));
        $meses = (int)($cfg['validade_meses'] ?? 12);
        $avisos = array_values(array_unique(array_filter(array_map('intval', (array)($cfg['avisos_dias'] ?? [30, 7])), static fn(int $d): bool => $d >= 1 && $d <= 365)));
        rsort($avisos);
        return ['validade_meses' => ($meses >= 1 && $meses <= 60) ? $meses : 12, 'avisos_dias' => $avisos === [] ? [30, 7] : $avisos];
    }

    public static function normalizarCpf(string $cpf): string
    {
        return preg_replace('/\D/', '', $cpf) ?? '';
    }

    public static function mascararCpf(string $cpf): string
    {
        $c = self::normalizarCpf($cpf);
        // Máscara fixa: usada onde o CPF NUNCA deve aparecer completo (área do próprio candidato, e-mails). Telas do RH usam CpfApresentacao.
        return strlen($c) === 11 ? '***.***.***-' . substr($c, 9, 2) : '***';
    }

    // ---- validação -----------------------------------------------------------------------------------------------------------

    /**
     * Valida no BACKEND (JavaScript é só conveniência).
     *
     * @return array{erros:array<string,string>,dados:array<string,mixed>}
     */
    public function validar(array $in, bool $cadastroNovo): array
    {
        $erros = [];
        $nome = trim((string)preg_replace('/\s+/u', ' ', Security::sanitizeString($in['nome'] ?? '')));
        if (mb_strlen($nome) < 3 || mb_strlen($nome) > 120) {
            $erros['nome'] = 'Informe seu nome completo.';
        }
        $email = trim((string)($in['email'] ?? ''));
        if ($email === '' || mb_strlen($email) > 160 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $erros['email'] = 'Informe um e-mail válido.';
        }
        $telefone = Phone::normalize((string)($in['telefone'] ?? ''));
        if ($telefone === null) {
            $erros['telefone'] = 'Telefone inválido. Informe DDD + número (11 dígitos).';
        }
        $experiencia = trim(Security::sanitizeString($in['experiencia'] ?? ''));
        if (mb_strlen($experiencia) < 10 || mb_strlen($experiencia) > 3000) {
            $erros['experiencia'] = 'Descreva sua experiência (entre 10 e 3000 caracteres).';
        }
        $qualificacoes = trim(Security::sanitizeString($in['qualificacoes'] ?? ''));
        if (mb_strlen($qualificacoes) > 2000) {
            $erros['qualificacoes'] = 'Qualificações: no máximo 2000 caracteres.';
        }
        $disponibilidade = (string)($in['disponibilidade'] ?? 'disponivel');
        if (!in_array($disponibilidade, ['disponivel', 'indisponivel'], true)) {
            $erros['disponibilidade'] = 'Escolha uma opção de disponibilidade.';
        }
        // Interesses: ids de funções ativas ou, sem funções publicadas, do catálogo OFICIAL ativo; nada de texto livre.
        $porFuncao = BancoTalentosFuncaoRepository::emUso();
        $campoInteresse = $porFuncao ? 'funcoes' : 'cargos';
        $brutos = is_array($in[$campoInteresse] ?? null) ? $in[$campoInteresse] : [];
        $ids = [];
        foreach ($brutos as $v) {
            if (is_scalar($v) && preg_match('/^\d{1,9}$/', (string)$v) === 1) {
                $ids[(int)$v] = (int)$v;
            }
        }
        $ids = array_values($ids);
        $validos = array_map('intval', array_column($porFuncao
            ? (new BancoTalentosFuncaoRepository())->ativas()
            : (new CatalogoMetadadosRepository('cargos'))->listarOficiais(), 'id'));
        if ($ids === [] || count($ids) > self::MAX_CARGOS) {
            $erros[$campoInteresse] = 'Selecione de 1 a ' . self::MAX_CARGOS . ($porFuncao ? ' funções' : ' cargos') . ' de interesse.';
        } elseif (array_diff($ids, $validos) !== []) {
            $erros[$campoInteresse] = $porFuncao ? 'Uma das funções selecionadas não está disponível.' : 'Um dos cargos selecionados não é válido.';
        }
        $cpf = '';
        if ($cadastroNovo) {
            $cpf = self::normalizarCpf((string)($in['cpf'] ?? ''));
            if (!Security::isValidCpf($cpf)) {
                $erros['cpf'] = 'CPF inválido. Verifique os dígitos.';
            }
            if (empty($in['consentimento'])) {
                $erros['consentimento'] = 'Para entrar no Banco de Talentos é necessário aceitar o consentimento. Sem ele não conseguimos manter seu cadastro.';
            }
        }
        return ['erros' => $erros, 'dados' => [
            'cpf' => $cpf, 'nome' => $nome, 'email' => $email, 'telefone' => (string)$telefone, 'experiencia' => $experiencia,
            'qualificacoes' => $qualificacoes !== '' ? $qualificacoes : null, 'disponibilidade' => $disponibilidade,
            'cargos' => $porFuncao ? [] : $ids, 'funcoes' => $porFuncao ? $ids : [],
        ]];
    }

    // ---- inscrição -----------------------------------------------------------------------------------------------------------

    /**
     * @param array<string,mixed>|null $arquivo $_FILES['curriculo'] (obrigatório para cadastro novo)
     * @param callable(string):bool|null $autorizarEnvio chamado com o e-mail JÁ CADASTRADO antes de emitir um token para ele (limite por destinatário);
     *        false = nenhum token é emitido e o resultado traz bloqueado=true. A inscrição NOVA não passa por aqui: o chamador limita o e-mail informado.
     * @return array{resultado:string,cadastro_id:int,token:string,proposito:string,email:string,bloqueado:bool}
     *         resultado: 'criado' | 'existente' — o chamador NUNCA mostra ao visitante qual dos dois ocorreu.
     * @throws RuntimeException currículo inválido (mensagem segura para exibir)
     */
    public function cadastrar(array $dados, ?array $arquivo, ?callable $autorizarEnvio = null): array
    {
        // Currículo validado ANTES de consultar o CPF: o erro (ou o sucesso) é o mesmo para CPF novo e existente — nenhuma pista de existência.
        if ($arquivo === null || ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new RuntimeException('Anexe seu currículo em PDF.');
        }
        Upload::validarCurriculoBancoTalentos($arquivo);
        $existente = $this->repo->findByCpf($dados['cpf']);
        if ($existente !== null && $this->pendenteAbandonado($existente)) {
            return $this->reaproveitarPendente($existente, $dados, $arquivo);
        }
        if ($existente !== null) {
            $proposito = $existente['status'] === 'pendente' ? 'confirmar' : 'acesso';
            $this->repo->registrarHistorico((int)$existente['id'], 'nova_tentativa_cpf', 'Nova inscrição com o mesmo CPF; link enviado ao e-mail já cadastrado.', null);
            $resp = ['resultado' => 'existente', 'cadastro_id' => (int)$existente['id'], 'proposito' => $proposito, 'token' => '', 'email' => (string)$existente['email'], 'bloqueado' => false];
            if ($autorizarEnvio !== null && !$autorizarEnvio((string)$existente['email'])) {
                return ['bloqueado' => true] + $resp;
            }
            return ['token' => $this->emitirToken((int)$existente['id'], $proposito)] + $resp;
        }
        $nomeArquivo = Upload::saveCurriculoBancoTalentos($arquivo);
        $pdo = $this->repo->pdo();
        try {
            $pdo->beginTransaction();
            $id = $this->repo->inserir($dados + ['termo_versao' => self::TERMO_VERSAO, 'curriculo_arquivo' => $nomeArquivo]);
            $this->gravarInteresses($id, $dados);
            $this->repo->registrarConsentimento($id, 'concedido', self::TERMO_VERSAO, self::FINALIDADE, 'publico', null);
            $this->repo->registrarHistorico($id, 'cadastro_criado', 'Inscrição espontânea; aguardando confirmação do e-mail.', null);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            @unlink(Upload::dirCurriculosBancoTalentos() . DIRECTORY_SEPARATOR . $nomeArquivo);
            // Corrida entre dois envios simultâneos com o mesmo CPF: o UNIQUE barra o segundo — trata como "existente" (resposta idêntica).
            $corrida = $this->repo->findByCpf($dados['cpf']);
            if ($corrida !== null) {
                return $this->cadastrar($dados, $arquivo, $autorizarEnvio);
            }
            throw $e;
        }
        return ['resultado' => 'criado', 'cadastro_id' => $id, 'proposito' => 'confirmar', 'token' => $this->emitirToken($id, 'confirmar'), 'email' => $dados['email'], 'bloqueado' => false];
    }

    /** Pendente (e-mail nunca confirmado) há mais de PENDENTE_ABANDONO_DIAS: ninguém provou controlar nem o e-mail informado. */
    private function pendenteAbandonado(array $c, ?DateTimeImmutable $agora = null): bool
    {
        if ($c['status'] !== 'pendente') {
            return false;
        }
        $agora = $agora ?? new DateTimeImmutable('now');
        return strtotime((string)$c['created_at']) < $agora->modify('-' . self::PENDENTE_ABANDONO_DIAS . ' days')->getTimestamp();
    }

    /**
     * Regulariza um cadastro PENDENTE ABANDONADO: o CPF informado num formulário não prova identidade, então um registro que nunca teve o e-mail confirmado
     * não pode bloquear para sempre o legítimo interessado. Os dados (não verificados) são substituídos pelos da nova inscrição — que, por sua vez, só vale
     * depois da confirmação do e-mail. NUNCA se aplica a cadastro ativo, inativo ou com consentimento retirado (esses só mudam por confirmação do próprio e-mail
     * cadastrado ou pelo RH).
     *
     * @return array{resultado:string,cadastro_id:int,token:string,proposito:string,email:string,bloqueado:bool}
     */
    private function reaproveitarPendente(array $existente, array $dados, array $arquivo): array
    {
        $id = (int)$existente['id'];
        $novoArquivo = Upload::saveCurriculoBancoTalentos($arquivo);
        $pdo = $this->repo->pdo();
        try {
            $pdo->beginTransaction();
            $this->repo->atualizar($id, [
                'nome' => $dados['nome'], 'email' => $dados['email'], 'telefone' => $dados['telefone'], 'experiencia' => $dados['experiencia'],
                'qualificacoes' => $dados['qualificacoes'], 'disponibilidade' => $dados['disponibilidade'], 'termo_versao' => self::TERMO_VERSAO,
                'curriculo_arquivo' => $novoArquivo, 'curriculo_atualizado_em' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s'),
            ]);
            $this->gravarInteresses($id, $dados);
            $this->repo->registrarConsentimento($id, 'concedido', self::TERMO_VERSAO, self::FINALIDADE, 'publico', null);
            $this->repo->registrarHistorico($id, 'pendente_substituido', 'Inscrição nunca confirmada há mais de ' . self::PENDENTE_ABANDONO_DIAS . ' dias; dados substituídos por uma nova inscrição com o mesmo CPF (aguardando confirmação do e-mail).', null);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            @unlink(Upload::dirCurriculosBancoTalentos() . DIRECTORY_SEPARATOR . $novoArquivo);
            throw $e;
        }
        if (!empty($existente['curriculo_arquivo']) && $existente['curriculo_arquivo'] !== $novoArquivo) {
            @unlink(Upload::dirCurriculosBancoTalentos() . DIRECTORY_SEPARATOR . basename((string)$existente['curriculo_arquivo']));
        }
        $this->repo->invalidarVerificacoesAbertas($id);
        return ['resultado' => 'criado', 'cadastro_id' => $id, 'proposito' => 'confirmar', 'token' => $this->emitirToken($id, 'confirmar'), 'email' => $dados['email'], 'bloqueado' => false];
    }

    /** Por função: grava em banco_talentos_interesses e PRESERVA os vínculos antigos por cargo. Sem funções: comportamento por cargo. */
    private function gravarInteresses(int $cadastroId, array $dados): void
    {
        if (!empty($dados['funcoes'])) {
            $funcoes = new BancoTalentosFuncaoRepository($this->repo->pdo());
            $funcoes->substituirInteresses($cadastroId, $dados['funcoes']);
            $this->repo->registrarHistorico($cadastroId, 'funcoes_interesse', implode(', ', array_column($funcoes->interessesDoCadastro($cadastroId), 'nome')), null);
            return;
        }
        $this->repo->substituirCargos($cadastroId, $dados['cargos'] ?? []);
    }

    // ---- tokens e acesso -----------------------------------------------------------------------------------------------------

    public function emitirToken(int $cadastroId, string $proposito): string
    {
        $token = bin2hex(random_bytes(32));
        $minutos = $proposito === 'confirmar' ? self::TOKEN_CONFIRMAR_MINUTOS : self::TOKEN_ACESSO_MINUTOS;
        $expira = (new DateTimeImmutable('now'))->modify("+{$minutos} minutes")->format('Y-m-d H:i:s');
        $this->repo->criarVerificacao($cadastroId, $proposito, hash('sha256', $token), $expira);
        return $token;
    }

    /**
     * "Esqueci / quero consultar": o link vai SEMPRE para o e-mail já cadastrado. null = CPF desconhecido (o chamador responde igual).
     *
     * @param callable(string):bool|null $autorizarEnvio limite por destinatário, consultado com o e-mail cadastrado ANTES de emitir o token
     *        (um pedido bloqueado não invalida o link anterior): false = bloqueado=true e token vazio.
     * @return array{cadastro_id:int,token:string,proposito:string,email:string,bloqueado:bool}|null
     */
    public function solicitarAcessoPorCpf(string $cpf, ?callable $autorizarEnvio = null): ?array
    {
        $cpf = self::normalizarCpf($cpf);
        if (!Security::isValidCpf($cpf)) {
            return null;
        }
        $c = $this->repo->findByCpf($cpf);
        if ($c === null) {
            return null;
        }
        $proposito = $c['status'] === 'pendente' ? 'confirmar' : 'acesso';
        $resp = ['cadastro_id' => (int)$c['id'], 'token' => '', 'proposito' => $proposito, 'email' => (string)$c['email'], 'bloqueado' => false];
        if ($autorizarEnvio !== null && !$autorizarEnvio((string)$c['email'])) {
            return ['bloqueado' => true] + $resp;
        }
        $this->repo->registrarHistorico((int)$c['id'], 'acesso_solicitado', 'Link de acesso solicitado por CPF; enviado ao e-mail cadastrado.', null);
        return ['token' => $this->emitirToken((int)$c['id'], $proposito)] + $resp;
    }

    /** Token válido (existe, não usado, não expirado)? Não consome. @return array{proposito:string,cadastro_id:int,novo_email_mascarado:?string}|null */
    public function inspecionarToken(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $v = $this->repo->buscarVerificacao(hash('sha256', $token));
        if ($v === null || $v['usado_em'] !== null || strtotime((string)$v['expira_em']) <= time()) {
            return null;
        }
        return [
            'proposito' => (string)$v['proposito'], 'cadastro_id' => (int)$v['cadastro_id'],
            'novo_email_mascarado' => !empty($v['novo_email']) ? self::mascararEmail((string)$v['novo_email']) : null,
        ];
    }

    /**
     * Consome o token (uso único) e aplica o efeito: 'confirmar' ativa o cadastro; 'acesso' só devolve a identidade para a sessão; 'email' troca o e-mail do
     * cadastro pelo endereço que recebeu o link (devolve email_antigo/email_novo para o aviso ao endereço anterior). Token expirado, usado ou inexistente
     * nunca altera nada.
     *
     * @return array{proposito:string,cadastro_id:int,email_antigo?:string,email_novo?:string}|null
     */
    public function usarToken(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $v = $this->repo->buscarVerificacao(hash('sha256', $token));
        if ($v === null || !$this->repo->consumirVerificacao((int)$v['id'])) {
            return null;
        }
        $id = (int)$v['cadastro_id'];
        if ($v['proposito'] === 'email') {
            return $this->aplicarTrocaEmail($id, (string)($v['novo_email'] ?? ''));
        }
        if ($v['proposito'] === 'confirmar') {
            $this->confirmarCadastro($id);
        }
        return ['proposito' => (string)$v['proposito'], 'cadastro_id' => $id];
    }

    /** Aplica a troca de e-mail DEPOIS do token ter sido consumido. O e-mail antigo vale até aqui; os outros links abertos do cadastro são invalidados. */
    private function aplicarTrocaEmail(int $id, string $novo): ?array
    {
        $c = $this->repo->find($id);
        if ($c === null || !in_array($c['status'], ['ativo', 'inativo'], true) || filter_var($novo, FILTER_VALIDATE_EMAIL) === false || mb_strlen($novo) > 160) {
            return null;
        }
        $antigo = (string)$c['email'];
        $this->repo->atualizar($id, ['email' => $novo, 'email_verificado_em' => date('Y-m-d H:i:s')]);
        $this->repo->invalidarVerificacoesAbertas($id);
        $this->repo->registrarHistorico($id, 'email_alterado', self::mascararEmail($antigo) . ' → ' . self::mascararEmail($novo) . ' (novo endereço confirmado).', null);
        return ['proposito' => 'email', 'cadastro_id' => $id, 'email_antigo' => $antigo, 'email_novo' => $novo];
    }

    /**
     * Pede a troca do e-mail do cadastro. NÃO altera nada agora: gera um token temporário (uso único, TOKEN_EMAIL_MINUTOS) vinculado ao NOVO endereço, que
     * precisa ser confirmado nele. O endereço atual segue valendo até lá. Auditoria no histórico, só com endereços mascarados.
     *
     * @param callable(string):bool|null $autorizarEnvio limite por destinatário aplicado ao NOVO endereço
     * @return array{situacao:string,token?:string,email_novo?:string,email_antigo?:string}
     *         situacao: enviado | igual | invalido | indisponivel | limite
     */
    public function solicitarTrocaEmail(int $id, string $novoEmail, ?callable $autorizarEnvio = null): array
    {
        $c = $this->repo->find($id);
        $novoEmail = trim($novoEmail);
        if ($c === null || !in_array($c['status'], ['ativo', 'inativo'], true)) {
            return ['situacao' => 'indisponivel'];
        }
        if (filter_var($novoEmail, FILTER_VALIDATE_EMAIL) === false || mb_strlen($novoEmail) > 160) {
            return ['situacao' => 'invalido'];
        }
        if (mb_strtolower($novoEmail) === mb_strtolower((string)$c['email'])) {
            return ['situacao' => 'igual'];
        }
        if (!BancoTalentosRepository::recursos()['troca_email']) {
            return ['situacao' => 'indisponivel']; // sem a migration: o e-mail NÃO é trocado sem confirmação
        }
        if ($autorizarEnvio !== null && !$autorizarEnvio($novoEmail)) {
            return ['situacao' => 'limite'];
        }
        $token = bin2hex(random_bytes(32));
        $expira = (new DateTimeImmutable('now'))->modify('+' . self::TOKEN_EMAIL_MINUTOS . ' minutes')->format('Y-m-d H:i:s');
        $this->repo->criarVerificacao($id, 'email', hash('sha256', $token), $expira, $novoEmail);
        $this->repo->registrarHistorico($id, 'troca_email_solicitada', 'Troca de ' . self::mascararEmail((string)$c['email']) . ' para ' . self::mascararEmail($novoEmail) . ' aguardando confirmação no novo endereço.', null);
        return ['situacao' => 'enviado', 'token' => $token, 'email_novo' => $novoEmail, 'email_antigo' => (string)$c['email']];
    }

    /** "joao.silva@empresa.com.br" → "j***@empresa.com.br" (a parte local nunca sai inteira; o domínio ajuda o titular a reconhecer o endereço). */
    public static function mascararEmail(string $email): string
    {
        $pos = strrpos($email, '@');
        if ($pos === false || $pos === 0) {
            return '***';
        }
        return mb_substr($email, 0, 1) . '***' . substr($email, $pos);
    }

    public function confirmarCadastro(int $id, ?DateTimeImmutable $agora = null): void
    {
        $c = $this->repo->find($id);
        if ($c === null || $c['status'] !== 'pendente') {
            return;
        }
        $agora = $agora ?? new DateTimeImmutable('now');
        $this->repo->atualizar($id, [
            'status' => 'ativo', 'email_verificado_em' => $agora->format('Y-m-d H:i:s'),
            'expira_em' => $this->novaValidade($agora)->format('Y-m-d H:i:s'),
        ]);
        $this->repo->registrarHistorico($id, 'cadastro_confirmado', 'E-mail confirmado; cadastro ativo.', null);
    }

    public function novaValidade(DateTimeImmutable $base): DateTimeImmutable
    {
        return $base->modify('+' . self::configuracao()['validade_meses'] . ' months');
    }

    // ---- ações do candidato (autenticado por token/sessão) ---------------------------------------------------------------------

    /**
     * Atualiza os dados do candidato. O e-mail NÃO é alterado aqui (nem o enviado em $dados['email'] é gravado): a troca exige confirmação no novo
     * endereço — ver solicitarTrocaEmail().
     *
     * @param array<string,mixed>|null $arquivo substitui o currículo quando enviado
     */
    public function atualizarDados(int $id, array $dados, ?array $arquivo): void
    {
        $c = $this->repo->find($id);
        if ($c === null || !in_array($c['status'], ['ativo', 'inativo'], true)) {
            throw new RuntimeException('Cadastro indisponível para atualização.');
        }
        $campos = [
            'nome' => $dados['nome'], 'telefone' => $dados['telefone'], 'experiencia' => $dados['experiencia'],
            'qualificacoes' => $dados['qualificacoes'], 'disponibilidade' => $dados['disponibilidade'],
        ];
        $novoArquivo = null;
        if ($arquivo !== null && ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $novoArquivo = Upload::saveCurriculoBancoTalentos($arquivo);
            $campos['curriculo_arquivo'] = $novoArquivo;
            $campos['curriculo_atualizado_em'] = date('Y-m-d H:i:s');
        }
        $this->repo->atualizar($id, $campos);
        $this->gravarInteresses($id, $dados);
        if ($c['disponibilidade'] !== $dados['disponibilidade']) {
            $this->repo->registrarHistorico($id, 'disponibilidade', "{$c['disponibilidade']} → {$dados['disponibilidade']} (pelo candidato)", null);
        }
        $this->repo->registrarHistorico($id, 'dados_atualizados', $novoArquivo !== null ? 'Dados e currículo atualizados pelo candidato.' : 'Dados atualizados pelo candidato.', null);
        if ($novoArquivo !== null && !empty($c['curriculo_arquivo']) && $c['curriculo_arquivo'] !== $novoArquivo) {
            @unlink(Upload::dirCurriculosBancoTalentos() . DIRECTORY_SEPARATOR . basename((string)$c['curriculo_arquivo'])); // só o substituído
        }
    }

    public function definirDisponibilidade(int $id, string $valor, ?int $usuarioId = null): bool
    {
        $c = $this->repo->find($id);
        if ($c === null || !in_array($valor, ['disponivel', 'indisponivel'], true) || !in_array($c['status'], ['ativo', 'inativo'], true)) {
            return false;
        }
        if ($c['disponibilidade'] === $valor) {
            return true;
        }
        $this->repo->atualizar($id, ['disponibilidade' => $valor]);
        $this->repo->registrarHistorico($id, 'disponibilidade', "{$c['disponibilidade']} → {$valor}" . ($usuarioId !== null ? ' (pelo RH)' : ' (pelo candidato)'), $usuarioId);
        return true;
    }

    /**
     * Renovação / reativação: exige o consentimento explícito NO ato (caixa desmarcada por padrão na tela). Cadastro inativado manualmente pelo RH
     * (bloqueio_rh) NÃO volta a ativo por aqui, em nenhum status: só o RH o reativa (reativarPeloRh).
     */
    public function renovar(int $id, bool $consentimento, ?DateTimeImmutable $agora = null): bool
    {
        $c = $this->repo->find($id);
        if ($c === null || !$consentimento || !in_array($c['status'], ['ativo', 'inativo', 'retirado'], true) || self::bloqueadoPeloRh($c)) {
            return false;
        }
        $agora = $agora ?? new DateTimeImmutable('now');
        $expira = $this->novaValidade($agora)->format('Y-m-d H:i:s');
        $this->repo->atualizar($id, ['status' => 'ativo', 'expira_em' => $expira, 'termo_versao' => self::TERMO_VERSAO]);
        $this->repo->registrarConsentimento($id, $c['status'] === 'retirado' ? 'concedido' : 'renovado', self::TERMO_VERSAO, self::FINALIDADE, 'minha_area', $expira);
        $this->repo->registrarHistorico($id, $c['status'] === 'ativo' ? 'renovado' : 'reativado', "Validade até {$expira}.", null);
        return true;
    }

    /** Cadastro inativado manualmente pelo RH e ainda não reativado por ele? */
    public static function bloqueadoPeloRh(array $c): bool
    {
        return (int)($c['bloqueio_rh'] ?? 0) === 1;
    }

    /**
     * Reativação MANUAL pelo RH (o chamador exige banco_talentos.gerenciar). Remove o bloqueio. Volta a 'ativo' só se a validade ainda não venceu
     * (consentimento do candidato continua válido); vencido, permanece inativo e o candidato renova normalmente. Retirado: só remove o bloqueio
     * (o consentimento retirado nunca é restabelecido pelo RH).
     */
    public function reativarPeloRh(int $id, int $usuarioId, string $motivo): bool
    {
        $c = $this->repo->find($id);
        if ($c === null || !self::bloqueadoPeloRh($c)) {
            return false;
        }
        $campos = ['bloqueio_rh' => 0, 'bloqueio_rh_em' => null];
        $ativa = $c['status'] === 'inativo' && !empty($c['expira_em']) && strtotime((string)$c['expira_em']) > time();
        if ($ativa) {
            $campos['status'] = 'ativo';
        }
        $this->repo->atualizar($id, $campos);
        $this->repo->registrarHistorico($id, 'reativado_rh', ($ativa ? 'Cadastro reativado. ' : 'Bloqueio removido (cadastro segue ' . $c['status'] . '). ') . mb_substr(trim($motivo), 0, 300), $usuarioId);
        return true;
    }

    /** Retira o consentimento do Banco de Talentos. NÃO altera candidaturas (nenhuma consulta a elas) e NÃO apaga registro nem arquivo. */
    public function retirarConsentimento(int $id): bool
    {
        $c = $this->repo->find($id);
        if ($c === null || $c['status'] === 'retirado') {
            return false;
        }
        $this->repo->atualizar($id, ['status' => 'retirado']);
        $this->repo->registrarConsentimento($id, 'retirado', self::TERMO_VERSAO, self::FINALIDADE, 'minha_area', null);
        $this->repo->registrarHistorico($id, 'consentimento_retirado', 'Consentimento retirado pelo candidato; futuros convites bloqueados.', null);
        return true;
    }

    // ---- ações do RH ----------------------------------------------------------------------------------------------------------

    public function inativarPeloRh(int $id, int $usuarioId, string $motivo): bool
    {
        $c = $this->repo->find($id);
        if ($c === null || $c['status'] !== 'ativo') {
            return false;
        }
        $campos = ['status' => 'inativo'];
        if (BancoTalentosRepository::recursos()['bloqueio_rh']) {
            $campos['bloqueio_rh'] = 1;
            $campos['bloqueio_rh_em'] = date('Y-m-d H:i:s');
        }
        $this->repo->atualizar($id, $campos);
        $this->repo->registrarHistorico($id, 'inativado_rh', mb_substr(trim($motivo), 0, 300) ?: null, $usuarioId);
        return true;
    }

    public function registrarNota(int $id, int $usuarioId, string $texto): bool
    {
        $texto = trim(Security::sanitizeString($texto));
        if ($texto === '' || $this->repo->find($id) === null) {
            return false;
        }
        $this->repo->registrarHistorico($id, 'nota_rh', mb_substr($texto, 0, 500), $usuarioId);
        return true;
    }

    // ---- vencimento e avisos ---------------------------------------------------------------------------------------------------

    /**
     * Inativa cadastros vencidos e emite os avisos de vencimento configurados. IDEMPOTENTE. Um aviso só é registrado como enviado quando o
     * canal (Mailer) realmente aceitou a mensagem; com o envio desativado/inválido nada é registrado nem apresentado como enviado.
     *
     * @param callable(string,string,string):array{ok:bool,etapa:string}|null $enviador (para, assunto, corpo) — padrão: Mailer::enviar
     * @return array{inativados:int,avisos_enviados:int,avisos_nao_enviados:int,avisos_dispensados:int}
     */
    public function processarVencimentos(?DateTimeImmutable $agora = null, ?callable $enviador = null): array
    {
        $agora = $agora ?? new DateTimeImmutable('now');
        $enviador = $enviador ?? static fn(string $para, string $assunto, string $corpo): array => Mailer::enviar($para, $assunto, $corpo);
        $res = ['inativados' => 0, 'avisos_enviados' => 0, 'avisos_nao_enviados' => 0, 'avisos_dispensados' => 0];

        foreach ($this->repo->ativosVencidos($agora) as $c) {
            $this->repo->atualizar((int)$c['id'], ['status' => 'inativo']);
            $this->repo->registrarHistorico((int)$c['id'], 'vencido', 'Validade do cadastro expirada sem renovação; cadastro inativo e convites bloqueados.', null);
            $res['inativados']++;
        }

        $baseUrl = Config::baseUrlParaLinks();
        if ($baseUrl === null) {
            // Sem URL-base confiável o link do aviso não pode ser montado (nunca derivar do Host): nada é enviado nem registrado como enviado.
            Logger::error('Banco de Talentos: app.base_url ausente ou inválida; avisos de vencimento NÃO enviados');
            return $res;
        }
        $janelas = self::configuracao()['avisos_dias'];
        sort($janelas); // do menor para o maior: cada cadastro recebe só o aviso da MENOR janela em que está
        $tratados = [];
        foreach ($janelas as $dias) {
            foreach ($this->repo->ativosAVencer($agora, $dias) as $c) {
                $cid = (int)$c['id'];
                $tipo = 'd' . $dias;
                $ref = (string)$c['expira_em'];
                if (isset($tratados[$cid])) {
                    if ($this->repo->registrarAviso($cid, $tipo, $ref, null, 'dispensado_janela_menor')) {
                        $res['avisos_dispensados']++;
                    }
                    continue;
                }
                $tratados[$cid] = true;
                if ($this->repo->avisoJaRegistrado($cid, $tipo, $ref)) {
                    continue;
                }
                $r = $enviador((string)$c['email'], 'Seu cadastro no Banco de Talentos Madeplant vence em breve', $this->corpoAviso((string)$c['nome'], (string)$c['expira_em'], $dias, $baseUrl));
                if (!empty($r['ok'])) {
                    $this->repo->registrarAviso($cid, $tipo, $ref, $agora->format('Y-m-d H:i:s'), 'enviado');
                    $res['avisos_enviados']++;
                } else {
                    $res['avisos_nao_enviados']++; // nada registrado: tenta de novo quando o canal estiver disponível
                }
            }
        }
        return $res;
    }

    public function corpoAviso(string $nome, string $expiraEm, int $dias, string $baseUrl = ''): string
    {
        $primeiro = explode(' ', trim($nome))[0] ?: 'candidato(a)';
        $data = (new DateTimeImmutable($expiraEm))->format('d/m/Y');
        return "Olá, {$primeiro}!\n\nSeu cadastro no Banco de Talentos da Madeplant vence em {$data} (cerca de {$dias} dias). "
            . "Para continuar sendo considerado(a) em oportunidades futuras, renove o seu consentimento:\n\n"
            . $baseUrl . "/banco-de-talentos/acesso\n\nSem a renovação, o cadastro fica inativo e deixamos de considerá-lo(a) em novos convites. "
            . "Se não quiser mais participar, basta não renovar ou retirar o consentimento no mesmo endereço.";
    }

    public function corpoVerificacao(string $proposito, string $link): string
    {
        if ($proposito === 'confirmar') {
            return "Olá!\n\nRecebemos uma inscrição no Banco de Talentos da Madeplant com este e-mail. Para confirmar o cadastro, acesse o link abaixo "
                . "(válido por 48 horas):\n{$link}\n\nSe você não fez essa inscrição, ignore esta mensagem.";
        }
        return "Olá!\n\nRecebemos um pedido de acesso ao seu cadastro no Banco de Talentos da Madeplant. Para consultar, atualizar, renovar ou "
            . "retirar o consentimento, acesse o link abaixo (válido por " . self::TOKEN_ACESSO_MINUTOS . " minutos):\n{$link}\n\nSe você não fez esse pedido, ignore esta mensagem; ninguém acessa seus dados sem este link.";
    }

    /** Enviado ao NOVO endereço: confirmar a troca do e-mail do cadastro. */
    public function corpoTrocaEmailNovo(string $link): string
    {
        return "Olá!\n\nFoi pedida a troca do e-mail de um cadastro no Banco de Talentos da Madeplant para este endereço. Para confirmar, acesse o link abaixo "
            . "(válido por " . (self::TOKEN_EMAIL_MINUTOS / 60) . " horas, uso único):\n{$link}\n\nSe você não pediu essa troca, ignore esta mensagem: nada será alterado.";
    }

    /** Enviado ao endereço ATUAL: há um pedido de troca em andamento (nada mudou ainda). */
    public function corpoTrocaEmailAntigo(string $emailNovoMascarado): string
    {
        return "Olá!\n\nFoi solicitada a troca do e-mail do seu cadastro no Banco de Talentos da Madeplant para {$emailNovoMascarado}. "
            . "O endereço atual continua valendo até a confirmação no novo endereço. Se não foi você, ignore esta mensagem: sem a confirmação nada é alterado.";
    }

    /** Enviado ao endereço ANTERIOR depois que a troca foi confirmada. */
    public function corpoEmailAlterado(string $emailNovoMascarado): string
    {
        return "Olá!\n\nO e-mail do seu cadastro no Banco de Talentos da Madeplant foi alterado para {$emailNovoMascarado}, após confirmação nesse endereço. "
            . "Se não foi você, entre em contato com o RH da Madeplant.";
    }

    /** Situação para exibição: depende da data de referência (vencendo = dentro da maior janela de aviso). */
    public static function situacao(array $c, ?DateTimeImmutable $agora = null): array
    {
        $agora = $agora ?? new DateTimeImmutable('now');
        switch ($c['status']) {
            case 'pendente':
                return ['chave' => 'pendente', 'rotulo' => 'Aguardando confirmação do e-mail'];
            case 'inativo':
                return self::bloqueadoPeloRh($c)
                    ? ['chave' => 'inativo_rh', 'rotulo' => 'Inativado pelo RH']
                    : ['chave' => 'inativo', 'rotulo' => 'Inativo (vencido)'];
            case 'retirado':
                return ['chave' => 'retirado', 'rotulo' => 'Consentimento retirado'];
        }
        if (!empty($c['expira_em'])) {
            $dias = (int)floor((strtotime((string)$c['expira_em']) - $agora->getTimestamp()) / 86400);
            if ($dias <= max(self::configuracao()['avisos_dias'])) {
                return ['chave' => 'vencendo', 'rotulo' => 'Vence em ' . max(0, $dias) . ' dia(s)'];
            }
        }
        return ['chave' => 'ativo', 'rotulo' => 'Ativo'];
    }
}

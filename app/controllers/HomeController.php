<?php
class HomeController extends Controller
{
    public function index(): void
    {
        try {
            $vagas = Vaga::allActive();
        } catch (\Throwable $e) {
            $vagas = [];
            $erro = 'Falha ao consultar vagas: ' . $e->getMessage();
        }
        $this->view->render('home/index', ['vagas' => $vagas, 'erro' => $erro ?? null, 'isFullBleed' => true]);
    }

    public function vaga(string $id): void
    {
        $vaga = Vaga::find((int)$id);
        // VC-01: vaga confidencial nunca é exibida por /vaga/{id} (nem para RH logado) — só pelo link exclusivo.
        if (!$vaga || (int)$vaga['ativo'] !== 1 || VagaVisibilidadeService::ehConfidencial($vaga)) {
            http_response_code(404);
            echo 'Vaga não encontrada';
            return;
        }
        $csrf = Security::csrfToken();
        $beneficios = [];
        try {
            // Correção 2026-10: só os benefícios explicitamente associados A ESTA vaga pelo RH/Admin
            // (vaga_beneficios) — nunca mais o catálogo inteiro (Beneficio::allActive()), que exibia
            // benefícios de outras vagas/empresas sem relação com a oportunidade sendo vista.
            $beneficios = Vaga::beneficiosPublicos((int)$vaga['id']);
        } catch (\Throwable $e) {
            $beneficios = [];
        }
        $this->view->render('home/vaga', ['vaga' => $vaga, 'csrf' => $csrf, 'beneficios' => $beneficios, 'isFullBleed' => true]);
    }

    public function candidatar(string $id): void
    {
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'Falha na verificação de segurança (CSRF).';
            return;
        }
        $vaga = Vaga::find((int)$id);
        if (!$vaga || (int)$vaga['ativo'] !== 1 || VagaVisibilidadeService::ehConfidencial($vaga)) { // VC-01: confidencial só pelo link exclusivo
            http_response_code(404);
            echo 'Vaga não encontrada';
            return;
        }
        $this->processarCandidatura($vaga, false);
    }

    /**
     * Fluxo ÚNICO de candidatura (vaga pública e vaga confidencial pelo link): o chamador já validou CSRF e a vaga (pública ativa, ou
     * confidencial resolvida pelo token). `$confidencial` só ajusta a confirmação (sem links para a vitrine pública).
     */
    public function processarCandidatura(array $vaga, bool $confidencial): void
    {
        $id = (int)$vaga['id'];
        // Sanitização
        $nome = Security::sanitizeString($_POST['nome'] ?? '');
        $email = Security::sanitizeString($_POST['email'] ?? '');
        $telefoneRaw = Security::sanitizeString($_POST['telefone'] ?? '');
        $cpf = preg_replace('/\D/', '', Security::sanitizeString($_POST['cpf'] ?? ''));
        $cargo = Security::sanitizeString($_POST['cargo_pretendido'] ?? '');
        $exp = Security::sanitizeString($_POST['experiencia'] ?? '');
        if (!$nome || !$email || !$telefoneRaw || !$cpf || !$cargo || !$exp) {
            http_response_code(422);
            echo 'Campos obrigatórios não preenchidos.';
            return;
        }

        $telefone = Phone::normalize($telefoneRaw);
        if ($telefone === null) {
            http_response_code(422);
            echo 'Telefone inválido. Informe 11 dígitos (DDD + número).';
            return;
        }
        // Validação do CPF
        if (!Security::isValidCpf($cpf)) {
            http_response_code(422);
            echo 'CPF inválido (formato ou dígitos verificadores).';
            return;
        }
        if (Candidatura::existeParaVaga($cpf, (int)$id)) {
            http_response_code(422);
            echo 'Você já se candidatou a esta vaga. Acompanhe o resultado ou candidate-se a outra vaga.';
            return;
        }
        // Upload seguro
        try {
            $pdfName = Upload::savePdf($_FILES['curriculo'] ?? [], $nome, $vaga['titulo']);
        } catch (\Throwable $e) {
            http_response_code(400);
            echo Security::e($e->getMessage());
            return;
        }
        // Persistência
        try {
            $cid = Candidatura::create([
                'vaga_id' => (int)$id,
                'nome' => $nome,
                'email' => $email,
                'telefone' => $telefone,
                'cpf' => $cpf,
                'cargo_pretendido' => $cargo,
                'experiencia' => $exp,
                'pdf_path' => $pdfName,
                'status' => 'novo',
            ]);
        } catch (PDOException $e) {
            // Corrida entre a checagem acima e o INSERT: o UNIQUE (vaga + CPF) é a barreira final contra duas candidaturas na mesma vaga.
            @unlink(STORAGE_PATH . DIRECTORY_SEPARATOR . 'resumes' . DIRECTORY_SEPARATOR . basename((string)$pdfName));
            if ((string)$e->getCode() === '23000') {
                http_response_code(422);
                echo 'Você já se candidatou a esta vaga. Acompanhe o resultado ou candidate-se a outra vaga.';
                return;
            }
            throw $e;
        }

        // Notificação RH: responsabilidade exclusiva do evento recrutamento.candidatura.criada,
        // entregue via webhook (n8n monta e envia o e-mail institucional) — nunca via mail() nativo
        // nem misturado com recrutamento.candidato.etapa_alterada (ver RecruitmentEventDispatcher).
        $registro = Candidatura::find($cid, true); // VC-01: fluxo público (sem sessão) lê a própria candidatura recém-criada
        $createdAt = (string)($registro['created_at'] ?? '');
        $nomeCandidatura = (string)($registro['nome'] ?? $nome);

        $dispatcher = new RecruitmentEventDispatcher();
        $dispatcher->dispatchCandidaturaCriada([
            'candidate' => $registro ?? [],
            'occurred_at' => (new DateTimeImmutable())->format(DATE_ATOM),
        ]);

        $this->view->render('home/confirm', [
            'vaga' => $vaga,
            'cid' => $cid,
            'protocolo' => Candidatura::formatProtocol($cid, $createdAt),
            'primeiroNome' => self::firstNameOf($nomeCandidatura),
            'dataHoraCandidatura' => DateHelper::formatBrazilianDateTime($createdAt),
            'emailSent' => true,
            'noIndex' => true,
            'modoConfidencial' => $confidencial,
        ]);
    }

    private static function firstNameOf(string $nome): string
    {
        $nome = trim((string)preg_replace('/\s+/', ' ', $nome));
        $primeiro = $nome !== '' ? explode(' ', $nome)[0] : '';
        return $primeiro !== '' ? $primeiro : 'Candidato';
    }
}

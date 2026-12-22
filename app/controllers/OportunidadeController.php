<?php
/**
 * VC-01 — acesso EXTERNO às vagas confidenciais pelo link exclusivo (`/oportunidade/{token}`), sem login do candidato.
 * Reutiliza a página/formulário público existente (home/vaga) e o fluxo único de candidatura (HomeController::processarCandidatura).
 * Qualquer link inválido/suspenso/revogado/vaga encerrada => a MESMA página genérica (404), sem nenhum dado da vaga.
 */
class OportunidadeController extends Controller
{
    private static function cabecalhos(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }
        header('Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0');
        header('Pragma: no-cache');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
    }

    private function indisponivel(): void
    {
        self::cabecalhos();
        http_response_code(404);
        $this->view->render('home/oportunidade-indisponivel', ['modoConfidencial' => true, 'isFullBleed' => false]);
    }

    private function resolver(string $token): ?array
    {
        return VagaLinkConfidencialService::resolver($token);
    }

    public function ver(string $token): void
    {
        $vaga = $this->resolver($token);
        if ($vaga === null) {
            $this->indisponivel();
            return;
        }
        self::cabecalhos();
        $beneficios = [];
        try {
            $beneficios = Vaga::beneficiosPublicos((int)$vaga['id']);
        } catch (\Throwable $e) {
            $beneficios = [];
        }
        // Projeção mínima: só o que a página pública mostra. Nada da solicitação de origem, gestor ou observações internas chega à view.
        $publica = [
            'id' => (int)$vaga['id'],
            'titulo' => (string)$vaga['titulo'],
            'descricao' => (string)$vaga['descricao'],
            'requisitos' => (string)$vaga['requisitos'],
            'area' => (string)($vaga['area'] ?? ''),
            'local' => (string)($vaga['local'] ?? ''),
            'empresa_nome' => $vaga['empresa_nome'] ?? null,
        ];
        $this->view->render('home/vaga', [
            'vaga' => $publica,
            'csrf' => Security::csrfToken(),
            'beneficios' => $beneficios,
            'isFullBleed' => true,
            'modoConfidencial' => true,
            'acaoCandidatura' => '/oportunidade/' . $token . '/candidatar',
            'urlCheckCpf' => '/oportunidade/' . $token . '/check-cpf',
        ]);
    }

    public function candidatar(string $token): void
    {
        self::cabecalhos();
        if (!Security::csrfCheck($_POST['csrf'] ?? '')) {
            http_response_code(400);
            echo 'Falha na verificação de segurança (CSRF).';
            return;
        }
        $vaga = $this->resolver($token); // revalida link E vaga no momento do envio
        if ($vaga === null) {
            $this->indisponivel();
            return;
        }
        (new HomeController())->processarCandidatura($vaga, true);
    }

    public function checkCpf(string $token): void
    {
        self::cabecalhos();
        header('Content-Type: application/json');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            return;
        }
        $vaga = $this->resolver($token);
        if ($vaga === null) {
            http_response_code(404);
            echo json_encode(['error' => 'Link indisponível']);
            return;
        }
        $input = json_decode(ApiController::$corpoParaTeste ?? (string)file_get_contents('php://input'), true);
        $input = is_array($input) ? $input : [];
        $cpf = $input['cpf'] ?? '';
        if (is_int($cpf)) {
            $cpf = str_pad((string)$cpf, 11, '0', STR_PAD_LEFT);
        }
        $cpf = preg_replace('/\D/', '', is_string($cpf) ? $cpf : '');
        if (!Security::isValidCpf($cpf)) {
            http_response_code(400);
            echo json_encode(['error' => 'CPF inválido']);
            return;
        }
        echo json_encode(['exists' => Candidatura::existeParaVaga($cpf, (int)$vaga['id'])]);
    }
}

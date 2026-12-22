<?php
class ApiController
{
    /** Só para teste: corpo JSON no lugar de php://input. */
    public static ?string $corpoParaTeste = null;

    public function checkCpf(): void
    {
        header('Content-Type: application/json');
        
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            return;
        }

        $input = json_decode(self::$corpoParaTeste ?? (string)file_get_contents('php://input'), true);
        $input = is_array($input) ? $input : [];
        $cpf = $input['cpf'] ?? '';
        if (is_int($cpf)) { // número JSON perde zeros à esquerda: restaura (o cliente oficial envia texto)
            $cpf = str_pad((string)$cpf, 11, '0', STR_PAD_LEFT);
        }
        $cpf = is_string($cpf) ? $cpf : '';

        // Remove formatação do CPF
        $cpf = preg_replace('/\D/', '', $cpf);

        if (!Security::isValidCpf($cpf)) {
            http_response_code(400);
            echo json_encode(['error' => 'CPF inválido']);
            return;
        }

        // Com vaga_id: duplicidade por CPF + vaga (a mesma pessoa pode concorrer a vagas diferentes). Sem vaga_id (clientes antigos): comportamento anterior.
        $vagaId = (int)($input['vaga_id'] ?? 0);
        // Sem vaga_id (cliente antigo/em cache): NÃO há mais checagem global — a pessoa pode concorrer a várias vagas; a barreira real é por vaga no envio.
        // VC-01: vaga confidencial nunca é consultável por id (resposta neutra, idêntica à de "sem candidatura").
        $exists = $vagaId > 0 && !VagaVisibilidadeService::vagaIdEhConfidencial($vagaId) ? Candidatura::existeParaVaga($cpf, $vagaId) : false;
        echo json_encode(['exists' => $exists]);
    }
}
<?php

/**
 * GET /api/public/vagas — vagas abertas em JSON, somente leitura e sem login, para o site
 * institucional (madeplant.com.br/trabalhe-conosco). Ver VagasPublicasApiService.
 *
 * Superfície mínima: só GET (o Router devolve 404 para qualquer outro método), nenhum parâmetro
 * de entrada (sem filtros, sem ORDER BY dinâmico) e nenhum campo interno no retorno.
 */
class PublicVagasApiController
{
    /**
     * Cache HTTP: o navegador/CDN reaproveita a resposta por até 30s — RH publica/encerra e o site reflete em segundos. VC-01: SEM
     * `stale-while-revalidate` (uma resposta antiga nunca é servida além do max-age), de modo que uma vaga que virou confidencial
     * deixa de constar na lista em no máximo ~30s mesmo em cache externo. A aplicação não mantém cache próprio da lista (consulta o banco a cada
     * requisição), logo a invalidação do lado do Portal é imediata.
     */
    private const CACHE_SEGUNDOS = 30;

    public function index(): void
    {
        // O bootstrap abre sessão para o Portal inteiro; esta rota pública não usa sessão: libera o
        // lock e remove o cookie/cabeçalhos "nocache" para a resposta poder ser cacheada.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        header_remove('Set-Cookie');
        header_remove('Pragma');
        header_remove('Expires');

        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Vary: Origin');
        $origem = VagasPublicasApiService::origemCorsPermitida($_SERVER['HTTP_ORIGIN'] ?? null);
        if ($origem !== null) {
            header('Access-Control-Allow-Origin: ' . $origem);
        }

        try {
            $baseUrl = (string)(Config::get()['app']['base_url'] ?? '');
            $payload = VagasPublicasApiService::montarPayload(Vaga::allActive(), $baseUrl);
            header('Cache-Control: public, max-age=' . self::CACHE_SEGUNDOS . ', must-revalidate');
            echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\Throwable $e) {
            error_log('[api/public/vagas] ' . $e->getMessage());
            http_response_code(500);
            header('Cache-Control: no-store');
            echo json_encode(['ok' => false, 'error' => 'indisponivel'], JSON_UNESCAPED_UNICODE);
        }
    }
}

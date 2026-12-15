<?php

/**
 * Integração — API pública de vagas (GET /api/public/vagas), consumida pelo site institucional.
 *
 * Prova que:
 *   - a API usa a MESMA fonte de /vagas (Vaga::allActive()): vaga ativa entra, vaga inativa/encerrada não;
 *   - o contrato é o mínimo (id, titulo, area, empresa, local, resumo, url) — nenhum campo interno vaza
 *     (requisitos, ativo, empresa_id, created_at, ...), nem mesmo se a linha de origem os tiver;
 *   - `total` bate com a lista, a ordem é a de /vagas (mais recentes primeiro) e a URL aponta para /vaga/{id};
 *   - o resumo segue o card de /vagas (descrição; requisitos se vazia), sem HTML, com teto de tamanho;
 *   - CORS só ecoa origens permitidas; a rota está registrada só para GET e o controller não usa sessão/cookie;
 *   - o arquivo de rotas não expõe escrita para este caminho.
 * Dados de teste são criados com prefixo único e removidos no `finally`.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

$pdo = Database::conn();
$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};

$mk = 'ZZAPIV_' . substr(md5(uniqid('', true)), 0, 8);
$criadas = [];
$mkVaga = static function (string $titulo, int $ativo, string $descricao = 'Descrição de teste', string $requisitos = 'Requisitos de teste') use (&$criadas): int {
    $id = Vaga::create([
        'titulo' => $titulo,
        'descricao' => $descricao,
        'requisitos' => $requisitos,
        'area' => 'ÁREA TESTE',
        'local' => 'LOCAL TESTE',
        'empresa_id' => null,
        'ativo' => $ativo,
    ]);
    $criadas[] = $id;
    return $id;
};

try {
    $idAberta = $mkVaga("{$mk} aberta", 1, "<p>Texto   com\n  <b>HTML</b> &amp; espaços</p>");
    $idFechada = $mkVaga("{$mk} fechada", 0);
    $idSemDescricao = $mkVaga("{$mk} sem descricao", 1, '   ', 'Só requisitos');
    $idLonga = $mkVaga("{$mk} longa", 1, str_repeat('palavra ', 200));

    $base = 'https://portal.exemplo.test';
    $linhas = Vaga::allActive();
    $payload = VagasPublicasApiService::montarPayload($linhas, $base);
    $porId = [];
    foreach ($payload['vagas'] as $v) {
        $porId[$v['id']] = $v;
    }
    $idsAtivosEmVagas = array_map(static fn(array $r): int => (int)$r['id'], $linhas);

    $check($payload['ok'] === true && $payload['total'] === count($payload['vagas']), '1. ok=true e total == quantidade de itens');
    $check($payload['total'] === count($idsAtivosEmVagas) && array_keys($porId) === $idsAtivosEmVagas, '2. mesmos ids, na mesma ordem, que Vaga::allActive() (a consulta de /vagas)');
    $check(isset($porId[$idAberta]) && isset($porId[$idSemDescricao]), '3. vagas ativas aparecem');
    $check(!isset($porId[$idFechada]), '4. vaga inativa/encerrada NÃO aparece');
    $check($porId[$idAberta]['url'] === "{$base}/vaga/{$idAberta}", '5. url canônica aponta para /vaga/{id} do Portal RH');
    $check($porId[$idAberta]['area'] === 'ÁREA TESTE' && $porId[$idAberta]['local'] === 'LOCAL TESTE' && $porId[$idAberta]['empresa'] === null, '6. area/local reais; empresa nula quando a vaga não tem empresa (sem inventar)');
    $check($porId[$idAberta]['resumo'] === 'Texto com HTML & espaços', '7. resumo sem HTML, entidades decodificadas e espaços normalizados');
    $check($porId[$idSemDescricao]['resumo'] === 'Só requisitos', '8. sem descrição, o resumo usa os requisitos (mesmo critério do card de /vagas)');
    $check(mb_strlen($porId[$idLonga]['resumo']) <= 601 && str_ends_with($porId[$idLonga]['resumo'], '…'), '9. resumo longo é limitado (teto no payload) e termina com reticências');

    $camposPermitidos = ['id', 'titulo', 'area', 'empresa', 'local', 'resumo', 'url'];
    $vazou = false;
    foreach ($payload['vagas'] as $v) {
        if (array_keys($v) !== $camposPermitidos) {
            $vazou = true;
        }
    }
    $check(!$vazou, '10. cada vaga expõe SOMENTE id/titulo/area/empresa/local/resumo/url');
    $check(array_keys($payload) === ['ok', 'total', 'generated_at', 'vagas'], '11. envelope: ok, total, generated_at, vagas');
    $check(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $payload['generated_at']) === 1, '12. generated_at em ISO-8601 UTC');

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $check(!preg_match('/"(requisitos|ativo|empresa_id|created_at|descricao|email|salario|usuario_id)"/', (string)$json), '13. nenhum nome de campo interno no JSON final');

    $comLixo = VagasPublicasApiService::montarPayload([[
        'id' => 7, 'titulo' => 'X', 'area' => '', 'local' => '', 'empresa_nome' => '', 'descricao' => '', 'requisitos' => '',
        'ativo' => 1, 'empresa_id' => 9, 'created_at' => '2026-01-01', 'observacoes_internas' => 'segredo', 'responsavel_email' => 'rh@interno',
    ]], $base);
    $check(array_keys($comLixo['vagas'][0]) === $camposPermitidos && !str_contains((string)json_encode($comLixo), 'segredo') && !str_contains((string)json_encode($comLixo), 'rh@interno'), '14. mesmo que a linha de origem tenha colunas internas, elas não saem na API');
    $check($comLixo['vagas'][0]['area'] === null && $comLixo['vagas'][0]['resumo'] === null, '15. campos vazios viram null (nunca string vazia inventada)');
    $check(VagasPublicasApiService::montarPayload([], $base)['total'] === 0, '16. sem vagas: total 0 e lista vazia');

    $check(VagasPublicasApiService::origemCorsPermitida('https://madeplant.com.br') === 'https://madeplant.com.br', '17. CORS: site institucional permitido');
    $check(VagasPublicasApiService::origemCorsPermitida('http://localhost:5180') === 'http://localhost:5180', '18. CORS: dev local permitido');
    $check(VagasPublicasApiService::origemCorsPermitida('https://evil.example') === null && VagasPublicasApiService::origemCorsPermitida('https://madeplant.com.br.evil.example') === null && VagasPublicasApiService::origemCorsPermitida(null) === null, '19. CORS: outras origens (inclusive sufixo malicioso) não recebem cabeçalho');

    $index = (string)file_get_contents(__DIR__ . '/../../index.php');
    $check(str_contains($index, "\$router->get('/api/public/vagas', [PublicVagasApiController::class, 'index'])"), '20. rota registrada como GET');
    $check(!preg_match("#\\\$router->(post|put|patch|delete)\\('/api/public/vagas#", $index), '21. nenhuma rota de escrita para /api/public/vagas');
    $ctrl = (string)file_get_contents(__DIR__ . '/../../app/controllers/PublicVagasApiController.php');
    $check(str_contains($ctrl, 'session_write_close') && str_contains($ctrl, "header_remove('Set-Cookie')") && str_contains($ctrl, 'Cache-Control: public'), '22. controller não usa sessão/cookie e define cache HTTP público');
    $check(!str_contains($ctrl, '$_GET') && !str_contains($ctrl, '$_POST') && !str_contains($ctrl, '$_REQUEST'), '23. controller não lê nenhum parâmetro de entrada (sem filtros/ORDER BY dinâmico)');
    $check(str_contains($ctrl, "'error' => 'indisponivel'") && !str_contains($ctrl, 'getTraceAsString') && !str_contains($ctrl, '$e->getMessage()]') , '24. erro interno devolve 500 com mensagem genérica, sem stack trace');
} finally {
    foreach ($criadas as $vagaId) {
        $pdo->prepare('DELETE FROM vagas WHERE id = ?')->execute([$vagaId]);
    }
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " falha(s).\n");
    exit(1);
}

echo "\nAPI_VAGAS_PUBLICAS_OK\n";

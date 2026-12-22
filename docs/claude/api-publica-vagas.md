# API pública de vagas — `GET /api/public/vagas`

Somente leitura, sem login, consumida pelo site institucional (madeplant.com.br/trabalhe-conosco).
**Fonte única:** `Vaga::allActive()` — a mesma consulta da vitrine `/vagas`. Nenhuma regra paralela.

- Código: `PublicVagasApiController`, `VagasPublicasApiService` (montagem do payload, CORS), rota em `index.php`.
- Resposta: `{ ok, total, generated_at, vagas: [{ id, titulo, area, empresa, local, resumo, url }] }`. Nunca expõe a linha inteira.
- `resumo`: descrição (ou requisitos, se vazia), sem HTML, até 600 caracteres.
- `url`: `{base_url}/vaga/{id}` (a candidatura continua só no Portal).
- CORS: `https://madeplant.com.br`, `https://www.madeplant.com.br` e `http://localhost|127.0.0.1:5173/5180/4173`.
- Cache HTTP: `public, max-age=30, must-revalidate` (VC-01: sem stale-while-revalidate; uma vaga que virou confidencial some do site em até ~30s mesmo com cache externo); sem sessão/cookie na resposta.
- Só GET (outros métodos → 404 do Router). Sem parâmetros de entrada. Erro interno → 500 `{ok:false,error:"indisponivel"}`.
- Testes: `php tests/php/integration_api_vagas_publicas.php`.
- Produção: configurar `app.base_url` (config/local.php ou build.php) com `https://portalrh.appmadeplant.com` para as URLs saírem canônicas.

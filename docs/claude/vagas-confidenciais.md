# Vagas confidenciais (VC-01)

**Visibilidade** (`vagas.visibilidade`: `publica` | `confidencial`, padrão `publica`) é independente de rascunho/publicação/encerramento.

## Estados (proteção estrutural — nunca `ativo = 1` numa confidencial)
| Estado | `ativo` | `visibilidade` | `recebimento_confidencial` |
|---|---|---|---|
| Pública aberta | 1 | publica | 0 |
| Pública encerrada | 0 | publica | 0 |
| Confidencial aberta | **0** | confidencial | **1** |
| Confidencial suspensa/encerrada | 0 | confidencial | 0 |
Rascunho = nunca publicada (`publicada_em` nulo), como antes. O CHECK `chk_vagas_confidencial_inativa` (MySQL 8.0.16+/MariaDB 10.2.1+) faz o BANCO recusar `confidencial + ativo = 1` e `publica + recebimento_confidencial = 1` — inclusive UPDATE/INSERT de código legado (que só conhece `ativo`: então não publica nem aceita candidatura pelo site, e a edição que marcaria "ativo" falha com erro). Critério único de "aberta": `VagaVisibilidadeService::sqlAberta()/estaAberta()/colunaAberta()` (coluna `aberta` em `Vaga::find/all`); `Vaga::create/update` traduzem o "ativo" do formulário (= aberta) para a gravação correta; `SolicitacaoVagaPublicacaoService::publicar` abre confidencial por `recebimento_confidencial`. A vitrine pública, a API e o Gestor continuam lendo só `ativo = 1` + `visibilidade = 'publica'` (regras das vagas públicas inalteradas).

## Política (única fonte: `VagaVisibilidadeService`)
- Externo: confidencial nunca aparece em `/vagas`, `/vaga/{id}` (404 até para RH), `/api/public/vagas`, `/candidatar/{id}` (404) e `/api/check-cpf` com `vaga_id` (resposta neutra). Só pelo link `/oportunidade/{token}`.
- Interno: só `Auth::role()` ∈ admin/rh (supervisor/Gestor/Viewer nunca). `Vaga::find/all`, `Candidatura::find/all/listarEscopo`, indicações, indicadores, Banco de Talentos (seletores) e a vaga vinculada na solicitação filtram por `sqlVisivelAoUsuario()`; `Vaga::allActive/listarSetorial` só públicas. Fluxos internos que já validaram acesso usam o parâmetro `$ignorarVisibilidade`.
- Schema ausente (migration pendente) = tudo público e UI sem a opção.

## Link (`VagaLinkConfidencialService`)
Token 32 bytes `random_bytes` (base64url, 43 chars); banco guarda SHA-256 + token cifrado AES-256-GCM (chave `security.vagas_confidenciais_chave` ≥ 32 chars em `local.php`, sem fallback). URL só de `app.base_url`. Estados ativo/suspenso/revogado; 1 link vigente por vaga; regenerar revoga o anterior; reabrir vaga não reativa revogado; voltar a pública revoga tudo. Auditoria (`vaga_visibilidade_auditoria`) nunca recebe token/URL.

## Webhooks
`RecruitmentEventDispatcher` registra o evento como `disabled` e `RecruitmentWebhookDeliveryService::processEvent` bloqueia qualquer entrega/reenvio de candidatura de vaga confidencial. Automações n8n precisam de homologação antes de receber esses eventos.

## Banco
`database/migrations/2026-12-22-vagas-confidenciais[-rollback].sql` (rollback recusa se houver vaga confidencial, link ou auditoria). Ordem: migration → deploy → só então criar vagas confidenciais. Dependência externa: o site institucional consome `/api/public/vagas`.

## Transições e origem em solicitação
- Confidencial → pública: SEMPRE exige confirmação ("será divulgada publicamente"); revoga todos os links; voltar a confidencial gera token novo (tokens antigos nunca voltam). Pública → confidencial publicada: exige confirmação. Vaga com `solicitacao_vaga_id` que vira confidencial: aviso destacado + confirmação ("A solicitação de origem permanece visível aos usuários autorizados no fluxo de aprovação. Para processos totalmente sigilosos, crie uma vaga diretamente pelo RH.").
- Eventos de webhook pendentes são barrados na ENTREGA (`processEvent` consulta a visibilidade atual). Cache da API pública: a aplicação NÃO guarda cache da lista (consulta o banco a cada requisição) — a invalidação do lado do Portal é imediata; `Cache-Control: public, max-age=30, must-revalidate` (sem `stale-while-revalidate`): navegador/CDN/site institucional podem reutilizar a resposta antiga por até 30 s. Cache FORA do controle do Portal (CDN, proxy, cache do site institucional): invalidar/purgar `/api/public/vagas` no provedor ao tornar confidencial uma vaga já divulgada. A abertura da vaga (`/vaga/{id}`, link) e o envio de candidatura revalidam no backend a cada requisição.

## Reversão do código
Com a migration aplicada, o código anterior (c45fd97) NÃO publica vaga confidencial (ativo = 0), não a aceita por `/candidatar/{id}` (404) e a edição/publicação que tentar `ativo = 1` é recusada pelo banco (validado em teste real, ver RESULTADO-DOS-TESTES.md). EXPOSIÇÃO INTERNA que o código antigo AINDA permite: não filtra visibilidade nas telas internas — o Gestor do setor vê as candidaturas da vaga confidencial em `/admin/candidaturas` assim que a vaga tem `publicada_em` (regra antiga só esconde rascunho nunca publicado); outras telas sem filtro de vaga (indicadores, contadores) idem. Por isso a proteção estrutural NÃO substitui o bloqueio de acesso: reversão incompatível exige manutenção que bloqueie Gestor/Viewer (ver ORDEM-DE-PUBLICACAO.md). `5-INVENTARIO-ANTES-DE-REVERTER-O-CODIGO.sql` (somente SELECT) lista as vagas e candidaturas em risco.

## Logs
`Logger::sanitizeUrl/scrub` mascaram segmentos de 20+ caracteres (token vira `{token}`); auditoria nunca grava token/URL. Fora do controle da aplicação: logs de acesso do servidor/CDN da hospedagem registram a URL completa (com token).

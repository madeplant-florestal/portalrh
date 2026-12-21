# Banco de Talentos (BT-01) — cadastro espontâneo e gestão pelo RH

> Consultar ao alterar o cadastro espontâneo, o consentimento/validade, a gestão do RH, a coluna do Kanban ou ao implementar BT-02 (matching) / BT-03 (convites).
> Estado efetivo: **BT-01 implementado e testado localmente, preparado para homologação** (commits `5ba323b`, `d50a04d`, `ef585f1`, `c6dc1a9` + fechamento). **Migration NÃO aplicada em produção; sem push/deploy.**
> Sem matching, pontuação, convites, aceite ou vagas confidenciais (BT-02/BT-03).

## Decisões de arquitetura

- **Identidade própria por CPF.** Não existe tabela de "pessoas" e `candidaturas.cpf` é `UNIQUE` (uma candidatura por CPF, por vaga), então não serve de identidade do banco.
  `banco_talentos_cadastros.cpf` (CHAR(11), `UNIQUE`) é a identidade; máscara/formatação são normalizadas. Candidaturas **não são alteradas nem fundidas** (nenhuma consulta a `candidaturas`
  no fluxo do banco). **Atenção BT-03:** o aceite de convite criará uma candidatura independente; como `candidaturas.cpf` é UNIQUE, quem já tem candidatura com o mesmo CPF
  não poderá ter outra — decisão de negócio/modelo a tomar no BT-03 (não alterada aqui).
- **Cargos de interesse** = `banco_talentos_cargos_interesse (cadastro_id, cargo_id)` com FK para `cargos.id` (catálogo oficial METADADOS via `CatalogoMetadadosRepository('cargos')->listarOficiais()`;
  `cargos.codigo_cargo` preservado no JOIN). Sem texto livre como identificação. Índice `(cargo_id, cadastro_id)` e `(status, disponibilidade)` já prontos para o BT-02.
- **Etapa do Kanban "Banco de Talentos" já existia** (id 9, slug `banco-de-talentos`) para candidaturas de vaga "estacionadas". Ela **não foi alterada**. A coluna nova dos cadastros espontâneos chama-se
  **"Talentos disponíveis"** para não confundir as duas coisas.
- Sem tabelas/colunas alteradas: só novas (`database/migrations/2026-12-03-banco-talentos.sql` + `-rollback.sql`).
  Se o código subir antes da migration, tudo degrada (`BancoTalentosRepository::disponivel()`): coluna do Kanban e página pública ficam omitidas/indisponíveis, sem erro.

## Tabelas

| Tabela | Papel |
|---|---|
| `banco_talentos_cadastros` | identidade (CPF único), contato, experiência, disponibilidade (`disponivel`/`indisponivel`), `status` (`pendente`→`ativo`→`inativo`/`retirado`), `expira_em`, currículo |
| `banco_talentos_cargos_interesse` | N:N cadastro × cargo oficial |
| `banco_talentos_consentimentos` | histórico: `concedido`/`renovado`/`retirado` + versão do termo, finalidade, origem, data/hora, validade |
| `banco_talentos_historico` | eventos (criação, confirmação, disponibilidade, atualização, renovação, vencimento, inativação/nota do RH, tentativas) com o autor |
| `banco_talentos_verificacoes` | tokens de e-mail: **só o SHA-256**, propósito (`confirmar`/`acesso`), expiração, uso único |
| `banco_talentos_avisos` | avisos de vencimento por ciclo (`d30`, `d7`, ...); só vira `enviado` quando o Mailer aceitou |

Permissões novas (catálogo): `banco_talentos.visualizar` (lista, detalhe, currículo, coluna do Kanban) e `banco_talentos.gerenciar` (disponibilidade, inativar, anotação). **Nenhuma é concedida
automaticamente**; Admin/RH usam o bypass central; Viewer e Gestor são **incompatíveis** na política (`PermissaoPerfilPolicy`, dado nominal sem escopo setorial). Rotas administrativas exigem papel admin/RH **e** a permissão.

## Fluxos públicos (`BancoTalentosPublicController`)

- `GET /banco-de-talentos` formulário (sem vaga, sem candidatura). `POST` valida **no backend**, exige consentimento (caixa **desmarcada** por padrão), currículo PDF e 1–10 cargos oficiais.
- Inscrição cria cadastro **pendente**; o e-mail de confirmação leva a `/banco-de-talentos/verificar/{token}`. O **GET só mostra um botão** (leitores de e-mail não consomem o token); o **POST** consome (uso único,
  48 h) e ativa com validade de **12 meses** (configurável).
- **CPF já existente:** nada é revelado nem alterado; o link vai **só para o e-mail já cadastrado**; a resposta é **idêntica** (mesmo redirect/corpo). O currículo é validado antes de consultar o CPF (sem diferença de erro).
- `/banco-de-talentos/acesso`: pede o CPF; resposta idêntica para CPF conhecido/desconhecido/inválido. O link de acesso (30 min) abre uma **sessão curta** (30 min deslizantes, id regenerado); o token não fica na URL da área do candidato.
- `/banco-de-talentos/minha-area`: consultar (CPF mascarado), atualizar dados/currículo, disponibilidade, renovar/reativar (exige marcar o consentimento) e **retirar o consentimento** (não toca candidaturas, não apaga registro nem arquivo).
- Sem canal de e-mail (`mail.enabled = false`) o formulário **recusa** a inscrição (503) em vez de fingir envio.
- Segurança: layout `publico-seguro` (sem terceiros), CSP, `Referrer-Policy: no-referrer`, `no-store`, `noindex` (exceto a página inicial), CSRF em todo POST, honeypot, rate limit por IP e por CPF (hash), controle de token inválido, nenhum CPF/e-mail/token em log ou URL.
- Site institucional → só um **link** (ver abaixo); o site não coleta nem guarda dado algum e a API de vagas **não** expõe dados do banco.

## Segurança dos e-mails e dos estados do cadastro (migration `2026-12-09-banco-talentos-seguranca.sql`)

Correções do diagnóstico de homologação dos e-mails (commits 2–4 da série). Regras permanentes:

- **Logs:** o tratador global (`bootstrap.php`) respeita `error_reporting()` (`@` não gera registro) e o `Logger` usa **lista permitida**: de `$_POST/$_GET` só os NOMES dos campos; cabeçalhos só de uma lista (sem cookie/autorização); URL só pelo caminho com segmentos de token mascarados; mensagens passam por `Logger::scrub()` (e-mail → `***@domínio`, CPF/11 dígitos, hex ≥ 32). Vale para todos os formulários (candidatura, login, BT). `tests/php/unit_logger_sem_dados_pessoais.php`.
- **URL dos links:** apenas `app.base_url` configurada (`Config::baseUrlParaLinks()`; https obrigatório, http só localhost/dev); nunca Host/X-Forwarded-*. Ausente/inválida = falha segura (não envia, registra sem dados). Em CLI, `RH_TEST_BASE_URL` substitui (testes). Vale também para recuperação de senha e `MovimentacaoPessoal`.
- **IP do cliente:** `REMOTE_ADDR`; `X-Forwarded-For` só quando o REMOTE_ADDR está em `security.trusted_proxies` (cadeia lida da direita, primeiro endereço não confiável). `Client-IP` nunca.
- **Limite por destinatário:** `bt_email_destino` = 4 e-mails/hora por endereço (digitado na inscrição e o cadastrado em CPF existente; também em "Já me inscrevi" e na troca de e-mail), checado ANTES de emitir token. Resposta pública continua genérica (sem enumeração).
- **Troca de e-mail:** a área do candidato NÃO grava mais o e-mail digitado. Cria token `email` (2 h, uso único, vinculado ao NOVO endereço) enviado ao novo endereço + aviso (endereço novo mascarado, sem link) ao atual; o atual vale até a confirmação; ao confirmar, o antigo é notificado e os demais tokens abertos são invalidados; sem sessão aberta. Limite 3 trocas/dia por cadastro. Sem a migration a troca fica indisponível (nunca troca sem confirmar). Histórico: `troca_email_solicitada`, `email_alterado` (endereços mascarados).
- **Estados:** `bloqueio_rh = 1` = inativado manualmente pelo RH (status segue `inativo`, filtros do RH intactos). `renovar()` recusa qualquer status com bloqueio; só o RH reativa (`POST /admin/banco-de-talentos/{id}/reativar`, `banco_talentos.gerenciar`, motivo obrigatório, auditado, histórico `reativado_rh`; volta a `ativo` só se a validade não venceu). Vencimento comum (`inativo` sem bloqueio) segue renovável pelo candidato. Situação exibida: "Inativado pelo RH" × "Inativo (vencido)".
- **CPF não prova identidade:** unicidade preservada; quem só conhece o CPF nunca altera dados de cadastro `ativo`/`inativo`/`retirado` nem de `pendente` recente; `pendente` não confirmado há mais de **7 dias** é substituído pela nova inscrição (o CPF não fica preso). **Limitação assumida:** não há como provar automaticamente a titularidade do CPF; o RH deve validar manualmente (documento/contato) antes de confiar em dados do BT. Se o titular perder o acesso ao e-mail cadastrado, a correção do e-mail é feita pelo RH (ação futura "corrigir e-mail após validação humana" — não implementada).
- **E-mail:** `emailDisponivel()` exige `Mailer::pronto()` (SMTP completo, não só `enabled`) e URL-base válida; senão a inscrição é recusada (503, mensagem genérica sem detalhes de infraestrutura). O histórico do cadastro registra `email_aceito_smtp` (aceito pelo SMTP — **não** é entrega confirmada) ou `email_falhou` (etapa). A página "Verifique seu e-mail" orienta o reenvio por "Já me inscrevi" (cadastro pendente preservado).

## Vencimento e avisos

`scripts/banco-talentos-vencimentos.php [--simular]` (idempotente): inativa cadastros vencidos (convites bloqueados; registro mantido na fila do RH) e emite avisos nos intervalos configurados (padrão **30 e 7 dias**; só o da menor janela; os maiores ficam
"dispensados"). **Só registra "enviado" se o `Mailer` aceitou**; com o e-mail desativado nada é registrado como enviado (reexecuta quando houver canal). Não está agendado em cron (decisão de infraestrutura, não tomada aqui).
Configuração opcional em `app/config/local.php` (fora do Git): `'banco_talentos' => ['validade_meses' => 12, 'avisos_dias' => [30, 7]]`; valores inválidos voltam aos padrões.

## Gestão pelo RH (`AdminBancoTalentosController`, módulo Recrutamento → aba "Banco de Talentos")

Lista com busca (nome, e-mail ou **CPF completo**), cargo de interesse, disponibilidade e situação (ativos, vencendo ≤ 30 dias, inativos, retirados, pendentes) e atalhos com contagem; **CPF por perfil** (`CpfApresentacao`: Admin/RH veem `000.000.000-00` completo; Gestor/Viewer, só mascarado e só onde já têm acesso; os demais, nada; ausente/inválido = "Não informado"; sempre via `Security::e`, nunca em log/JSON/atributo — o botão "Copiar" copia o texto visível e só existe para Admin/RH). A busca aceita CPF com ou sem pontuação.
Detalhe: dados, cargos com código oficial, consentimento, avisos, histórico e currículo (download **só pela rota autorizada**, validado dentro da pasta, **auditado** em `auditoria_usuarios`).
Intervenções: disponibilidade, anotação, inativar (só o candidato reativa, com consentimento). Nenhuma exclusão física.

### Gestão do processo seletivo (migration `2026-12-21-banco-talentos-processo-seletivo.sql`)
Bloco "Gestão do processo seletivo" no detalhe (antes de "Intervenções do RH") e o mesmo fluxo no Kanban (`BancoTalentosProcessoService::aplicar`, endpoints `POST /admin/banco-de-talentos/{id}/processo` e `/processo-json`; papel admin/rh + `banco_talentos.gerenciar` + CSRF; **sem permissão nova**).
- **Autonomia do RH:** sem convite, aceite, justificativa ou comunicação externa pela classificação. Convites continuam futuros e opcionais.
- **Cargo atribuído** (`banco_talentos_cadastros.cargo_atribuido_id`): classificação interna, independente das funções/cargos de interesse (intactos). Sem vaga ⇒ só classifica; **não** cria candidatura nem dispara evento.
- **Vagas elegíveis** (`BancoTalentosProcessoService::classificarVaga`, fonte única — seletor e backend revalidam sob lock): vaga direta `ativo=1`; vaga publicada de solicitação não encerrada; **rascunho** (`ativo=0`, `publicada_em` nulo) só quando vinculado a solicitação `aprovada` ainda aberta (não fechada/cancelada). Recusadas: rascunho direto, solicitação pendente/reprovada/cancelada/fechada/concluída, vaga encerrada. O seletor marca " — NÃO PUBLICADA (rascunho)". Vincular candidato **nunca** publica nem altera a vaga/solicitação. A consulta é uma leitura operacional de UMA vaga/lista (exceção documentada em `integration_exclusao_analitica_cobertura`, restrita a `consultarVagas`).
- **Vaga + etapa em UMA transação** (`aplicar` → `transacaoVaga`): lock do cadastro (elegibilidade final) e da vaga, `SELECT … FOR UPDATE` da candidatura por CPF+vaga, criação/reuso (`Candidatura::criarDoBancoDeTalentos`), `RecruitmentPipelineService::moverEmTransacaoExterna` (sem commit próprio; metadados, movimento, histórico e evento persistido em `webhook_events`), cargo atribuído e histórico do talento; qualquer falha ⇒ rollback total. Retry até 3x em 23000/40001/1205. A cópia do currículo é feita antes, fora da transação, e removida se não for referenciada (`removerCopiaSeNaoUsada`; nunca toca o original). O webhook só é entregue DEPOIS do commit (`entregarEventoEnfileirado`). Não dispara agradecimento/`candidatura.criada` nem e-mail; o evento `etapa_alterada` é o mesmo de qualquer movimentação do Kanban. Hook de teste: `BancoTalentosProcessoService::$falhaParaTeste`.
- Todas as etapas são permitidas (com as exigências existentes), exceto a circular "Banco de Talentos".
- **Elegibilidade:** só cadastro `ativo` + `disponivel` + `expira_em` futura (respeita retirada de consentimento, indisponibilidade, inativação e vencimento). Cada decisão vai para `banco_talentos_historico` (`cargo_atribuido` / `processo_seletivo`: usuário, data/hora, cargo, vaga, etapa anterior→destino, origem).
- **Candidatura por CPF + vaga:** o UNIQUE global de `candidaturas.cpf` foi trocado por UNIQUE(`vaga_id`,`cpf`) (+ índice em `cpf`). Mesma pessoa em vagas diferentes; duplicidade na mesma vaga barrada (existente é movida). `Candidatura::existeParaVaga`/`idPorCpfVaga` (CPF ≠ 11 dígitos ⇒ não casa); `/api/check-cpf` com `vaga_id` checa só aquela vaga e **sem `vaga_id` não há checagem global** (`Candidatura::cpfExists` foi removido; a barreira real é UNIQUE(vaga,cpf) tratada no `HomeController` com 23000). `ensureCpfColumn` cria UNIQUE(vaga,cpf)+índice `cpf`, nunca mais UNIQUE global. CPF é sempre texto de 11 dígitos (zeros à esquerda preservados); legados vazios/inválidos não são alterados.
- Sem a migration o bloco some (`BancoTalentosProcessoService::disponivel()`) e o resto do módulo segue igual.

## Kanban

Coluna **"Talentos disponíveis"** (ativos, disponíveis **e dentro da validade**) para quem tem `banco_talentos.visualizar`; com filtro por vaga, omite quem já tem candidatura nela (e só ele: o talento segue disponível para outras vagas). **Paginada no servidor** (`GET /admin/pipeline/talentos`, 50 por página; admin/rh + `banco_talentos.visualizar`): busca por nome, cargo/função de interesse, cargo atribuído e — só para quem pode ver o CPF completo (Admin/RH) — CPF exato (com/sem pontuação; parcial não vale); contador exibidos/total, botão "Carregar mais", rolagem preservada, sem currículo nem CPF no HTML (`_talento_card.php`). Quem tem `banco_talentos.gerenciar` (admin/rh) **arrasta o cartão** para uma etapa ou usa **"Movimentar"** (`assets/kanban-talentos.js`): o modal pede só vaga, etapa e os campos que a etapa exige; cancelar não grava; o cartão só sai após o servidor confirmar. Fora das colunas de etapa de propósito (sem `data-kanban-column/-card`: o arraste das candidaturas não a enxerga). A candidatura só nasce quando o RH movimenta o talento. Indisponíveis, inativos, retirados e pendentes não aparecem (o RH os vê na lista).

## Currículos

`storage/banco_talentos_curriculos/` (fora de `public/`; o `.htaccess` bloqueia `/storage`), nome **aleatório** `.pdf`, validado por conteúdo (`finfo` + assinatura `%PDF-`), extensão `.pdf`, limite `security.max_upload_bytes` (5 MB).
O arquivo substituído é removido; nenhum outro arquivo é apagado.

## Site institucional (madeplant.com.br/trabalhe-conosco)

Repositório local `c:\laragon\www\sitemadeplant` (React/Vite; vagas via `GET /api/public/vagas`, cliente `src/vacancies/vacanciesClient.ts`, página `src/components/careers/WorkWithUsPage.tsx`).
Alterações (**no working tree, NÃO commitadas, NÃO publicadas**): `TalentBankBand.tsx` (nova seção "Não encontrou uma vaga para você?" → botão "Cadastrar no Banco de Talentos" → `${PORTAL_RH_URL}/banco-de-talentos`, sempre visível, independe da API),
`vacanciesClient.ts` (`PORTAL_RH_TALENT_BANK_URL`), `WorkWithUsPage.tsx` (renderiza a seção), testes (`TalentBankBand.test.tsx` e ajuste da contagem de seções em `WorkWithUsPage.test.tsx`). O texto está fixo no componente (não passa pelo CMS). No repositório do site as pastas
`src/components/careers/` e `src/vacancies/` estavam **não rastreadas** (a feature de vagas também não foi commitada lá): a publicação do site depende de quem mantém esse repositório.

## Candidaturas × CPF único — análise e proposta para o BT-03

**Regra aprovada:** uma pessoa pode ter candidaturas em várias vagas; não pode ter duas na MESMA vaga sem autorização do RH; o Banco de Talentos é independente e o aceite de convite cria uma candidatura própria, mantendo o cadastro.

**Situação atual (evidência local):** `candidaturas` tem um único índice UNIQUE além da PK: `cpf` (criado inline no `schema.sql`; o nome real em produção deve ser confirmado antes de qualquer `DROP INDEX`). 178 candidaturas, 178 CPFs distintos.

**Dependências do UNIQUE (levantadas por código e banco):**

| Onde | Dependência | Impacto de permitir CPF repetido |
|---|---|---|
| Banco | índice `cpf` UNIQUE | é a única barreira de duplicidade hoje |
| `Candidatura::cpfExists()` | `SELECT … WHERE cpf = ?` **global** | passa a ser por vaga (`existeParaVaga(cpf, vaga_id)`) |
| `HomeController::candidatar` | recusa qualquer CPF já existente ("já possui uma candidatura ativa") | trocar pela checagem por vaga; mensagem por vaga |
| `ApiController::checkCpf` + `assets/public.js` | consulta ao vivo `POST /api/check-cpf` → `{exists}` | enviar também a vaga (`vaga_id`) e checar só ela; formato da resposta mantido |
| `Candidatura::ensureCpfColumn()` | só recria o UNIQUE se a COLUNA não existir | **não** recria o índice removido (verificado no código) |
| Telas (`admin/candidaturas/show.php`) | só exibem o CPF | nenhum |
| Filhos de `candidaturas` (11 FKs: documentos, propostas, stage_metadata, cartas, comunicações, exames, histórico, pagamentos de indicação, movimentos, notas, pesquisas de experiência) | todos por `candidatura_id`, **nenhum por CPF** | nenhum — o modelo já suporta várias candidaturas por pessoa (`Comunicacao.php` já documenta isso) |
| Kanban / listagens | uma linha por candidatura | a pessoa aparece uma vez por vaga (esperado) |
| Currículo (`pdf_path`) | arquivo por candidatura (nome com data/hora) | BT-03 deve COPIAR o PDF do cadastro, não mover |
| Testes | nenhum teste referencia `cpfExists`/`check-cpf` | — |

**Prova em clone (local, descartável, tabela real intocada):** com o UNIQUE atual, inserir o mesmo CPF em outra vaga falha (erro 1062); após trocar o índice por um não-único `(cpf, vaga_id)` a mesma pessoa em outra vaga é aceita e nada mais quebra.

**Proposta (3 passos; NADA executado):**

1. **Código primeiro (compatível com o banco atual):** `existeParaVaga`, `checkCpf` com `vaga_id`, `HomeController` por vaga. Enquanto o UNIQUE existir o comportamento observável quase não muda (o banco ainda barra). Pode ir a produção sozinho.
2. **Migration (depois, em uma única `ALTER` atômica):**
   `ALTER TABLE candidaturas ADD COLUMN dup_seq SMALLINT UNSIGNED NOT NULL DEFAULT 0, ADD UNIQUE KEY uk_cand_vaga_cpf (vaga_id, cpf, dup_seq), ADD KEY idx_cand_cpf (cpf), DROP INDEX <nome real do índice de cpf>;`
   Garante unicidade por (vaga, CPF) **sem janela sem proteção**, mantém índice de busca por CPF e permite a **duplicidade autorizada pelo RH** (a candidatura autorizada recebe `dup_seq = max+1`; portátil, sem colunas geradas). Rollback só é possível se não houver CPF repetido (consulta de checagem antes). Tabela pequena: ALTER instantâneo. Backup antes (ver checklist).
3. **BT-03:** o aceite chama `Candidatura::create` com os dados do cadastro (nome, e-mail, telefone, CPF, currículo COPIADO), `vaga_id` do convite, etapa "Nova Inscrição"; opcional `candidaturas.banco_talentos_id` (FK `ON DELETE SET NULL`) para rastrear a origem. O cadastro do banco permanece. Tela da vaga: a checagem por vaga impede o segundo envio na mesma vaga.

**Ordem segura:** (1) → (2) → BT-03. Se a migration (2) fosse antes do código (1), o código antigo continuaria bloqueando globalmente (comportamento atual) — também seguro.
> **Atualização (2026-12-21):** a proposta acima foi implementada em versão mais simples: UNIQUE(`vaga_id`,`cpf`) sem `dup_seq`. A migration valida duplicidade antes de alterar, cria o novo UNIQUE ANTES de remover o antigo e o rollback aborta, sem nada alterar, se houver o mesmo CPF em mais de uma vaga, `candidaturas.banco_talentos_id` preenchido ou `cargo_atribuido_id` preenchido (testados os três cenários). Comparações coluna×coluna de CPF entre `banco_talentos_cadastros` (collation distinta em produção) e `candidaturas` usam `CONVERT(... USING utf8mb4) COLLATE utf8mb4_general_ci` nos dois lados (erro 1267); as collations das tabelas não são alteradas.

## Preparação para BT-02 / BT-03 (não implementados)

BT-02: consulta "cadastros ativos+disponíveis por `cargo_id`" já suportada pelos índices. BT-03: convite/aceite criará uma candidatura **independente**, sem remover o cadastro; ver a restrição de `candidaturas.cpf` UNIQUE acima.
Fora do escopo: matching/IA, pontuação, vagas confidenciais.

## Testes

`tests/php/integration_banco_talentos_processo.php` e `integration_banco_talentos_transacao.php` (falhas injetadas em cada ponto com rollback total, concorrência real com 4 processos, elegibilidade de vagas, CPF/zeros/pontuação/três vagas, paginação e busca da coluna), `tests/banco-talentos-processo.spec.js` (E2E), `tests/php/integration_banco_talentos.php` (fluxos, segurança, permissões por perfil, Kanban, preservação de candidaturas), `integration_banco_talentos_emails.php` (e-mails reais contra SMTP simulado, Host malicioso, XFF, limites por destinatário, troca de e-mail, estados, apropriação por CPF), `unit_logger_sem_dados_pessoais.php`, `tests/banco-talentos.spec.js` (Playwright, desktop e mobile), site: `src/components/careers/TalentBankBand.test.tsx`.

## Produção — dependências e checklist de homologação

**Ordem de publicação:** (1) backup → (2) pré-checagem (`database/diagnosticos/2026-12-03-banco-talentos-precheck.sql`) → (3) publicar o código (push; deploy automático) → (4) aplicar a migration `2026-12-03-banco-talentos.sql` (só com autorização) → (5) conceder `banco_talentos.visualizar/gerenciar` a quem couber (Admin/RH já têm pelo bypass) → (6) homologar → (7) publicar o link no site → (8) agendar a rotina de vencimento.
O código pode subir **antes** da migration: sem as tabelas a página pública mostra "indisponível" e Kanban/aba ficam omitidos.

**Migration (revisada):** só `CREATE TABLE IF NOT EXISTS` (6 tabelas, InnoDB, utf8mb4) e `INSERT IGNORE` de 2 permissões; nenhuma `ALTER`/`DROP`/`DELETE` em tabela existente; FKs para `cargos(id)` e `usuarios(id)` (INT, conferidos pela pré-checagem), `ON DELETE CASCADE` só entre as tabelas novas, `RESTRICT` para `cargos`, `SET NULL` para `usuarios`; `UNIQUE(cpf)`, `UNIQUE(token_hash)`, `UNIQUE(cadastro_id, tipo, validade_ref)`; índices de status/disponibilidade/validade/cargo. Idempotente (testada duas vezes) e com rollback testado. Sintaxe comum a MySQL e MariaDB (sem recursos exclusivos); **foi validada no MySQL 8.4 local — a produção é MariaDB**: conferir na aplicação (rodar em transação não é possível com DDL; por isso o backup).
Compatibilidade com candidaturas atuais: nenhuma tabela de candidaturas é tocada.

**Checklist operacional:**
- [ ] `mail.enabled = true` e SMTP válido em `app/config/local.php` de produção (já usado pela recuperação de senha). Testar em homologação com e-mail REAL (caixa própria): inscrição → e-mail de confirmação → confirmar → área do candidato; e "Já me inscrevi" com CPF novo/existente (mesma resposta; link só no e-mail cadastrado).
- [ ] **`app.base_url` = `https://portalrh.appmadeplant.com` em `local.php` de produção (OBRIGATÓRIO):** os links dos e-mails usam SÓ `Config::baseUrlParaLinks()`; sem isso (ou inválida) o formulário recusa a inscrição (503) e os e-mails de recuperação/avisos NÃO saem.
- [ ] **`security.trusted_proxies` em `local.php` de produção:** IPs/CIDRs do CDN/proxy (a hospedagem responde com `Server: hcdn`). Sem isso `Security::clientIp()` devolve o IP do proxy para todos (limites por IP viram limite global, inclusive no login). Confirmar a topologia com a hospedagem.
- [ ] Pasta `storage/banco_talentos_curriculos/` (criada no 1º upload, `0775`): o usuário do PHP precisa poder escrever em `storage/`. O deploy copia `storage/.` do repositório e preserva o `storage` existente; a pasta está no `.gitignore` (nenhum currículo entra no Git).
- [ ] `.htaccess` da raiz bloqueia `/storage` (`RewriteRule ^(app|…|storage|…)(/|$) - [F]`) e `storage/.htaccess` nega tudo. Conferir em produção: `GET /storage/banco_talentos_curriculos/qualquer.pdf` deve dar 403/404. (Se o servidor ignorar `.htaccess`, o `.htaccess` não protege: validar antes de liberar.)
- [ ] Backup do banco antes da migration (dump completo ou das tabelas `permissoes` e `usuario_permissoes`); a migration só cria tabelas, o risco é baixo, mas o rollback apaga o banco de talentos.
- [ ] Rotina de vencimento: `php scripts/banco-talentos-vencimentos.php` (agendador da hospedagem, 1×/dia). É **idempotente** (testado: duas execuções não duplicam aviso); sem e-mail ativo não registra "enviado". `--simular` só conta. Ver log/saída JSON.
- [ ] Conceder permissões apenas a Admin/RH (Viewer/Gestor são incompatíveis na política).
- [ ] Não acessar dados pessoais de produção na homologação além dos de teste criados para isso; apagar os cadastros de teste depois (decisão do RH; o sistema não faz exclusão física).

## Site institucional — integração isolada (link do Banco de Talentos)

**A versão publicada do site NÃO corresponde a nenhum commit.** O `HEAD` do repositório do site (`782b1ff`, "Stop tracking Supabase CLI cache", igual ao `origin/main` conhecido; o remoto `madeplant-florestal/sitemadeplant` não é acessível daqui) é anterior ao que está no ar. O deploy é um **upload manual do `dist/`** (Vercel/hospedagem estática; `dist/` é ignorado pelo Git). Prova: o bundle de produção `index-riVtsyVD.js` (SHA-1 `47a68c10…`) é **idêntico** ao `dist/assets/index-riVtsyVD.js` local, cujo sourcemap traz o código-fonte exato: 73 arquivos `src/` (+2 imagens), **todos idênticos ao working tree atual do site** (0 divergências) e 26 deles diferentes do `HEAD` (redesign, parceiros, `WorkWithUsPage`, `VacanciesBand`, cliente de vagas). Ou seja, os "51 arquivos" **já estão publicados**, só não estão versionados; publicar o link **não publica nenhuma outra funcionalidade**.

**Como isolar:** a base é a fonte publicada (working tree menos as edições do Banco de Talentos), reconstituída em um diretório descartável fora dos dois repositórios, com repositório Git próprio só para o diff. O working tree original do site **não foi alterado nesta etapa** (nada de reset/clean/stash/checkout; `git status` com as mesmas 117 entradas). Não foi criado commit/branch no site: um commit sobre o `HEAD` não aplicaria (os arquivos de vagas não existem lá) e um build do `HEAD` **regrediria a produção**; um commit "baseline" com código de terceiros foi descartado.

**Entrega:** o patch `docs/claude/anexos/site-banco-de-talentos-link.patch` (CRLF preservado; `git apply` sobre a base publicada). **7 arquivos, 143 inserções, 1 linha alterada**:
- novo `src/components/careers/TalentBankBand.tsx` (variantes `wwu` e `legacy`) e `TalentBankBand.test.tsx`;
- `src/vacancies/vacanciesClient.ts` (+2: `PORTAL_RH_TALENT_BANK_URL = ${PORTAL_RH_URL}/banco-de-talentos`);
- `src/components/careers/WorkWithUsPage.tsx` (+3) e `src/pages/CareersPage.tsx` (+3): renderizam a seção nos DOIS layouts (template oficial do RH e layout anterior, porque `CareersPage` escolhe pelo conteúdo do CMS);
- testes: `WorkWithUsPage.test.tsx` (contagem de seções 2→3) e `CareersPage.test.tsx` (+1 teste).
Sem dependências novas, sem migration, sem CMS, sem API de vagas, sem parceiros.

**Validação (na base publicada + patch):** `tsc` limpo; ESLint limpo nos arquivos da mudança; 54 arquivos / 433 testes verdes; `npm run build` OK; bundle novo com `https://portalrh.appmadeplant.com/banco-de-talentos` e o cliente de vagas intactos. Navegador (desktop 1440 e celular 390, API de vagas simulada): layout anterior com 0 vagas, template oficial com 2 vagas, com 0 vagas e com o Portal fora do ar — a seção aparece sempre, o link é HTTPS para o Portal, **nenhum formulário/campo** no site, nenhuma requisição não-GET a terceiros e sem rolagem horizontal; a lista de vagas continua funcionando.

**Para publicar (decisão do mantenedor do site, não executada):** aplicar o patch **no working tree atual do site** (que é a fonte publicada), `npm run build` e subir o novo `dist/` pelo mesmo meio de sempre. Cuidado: `VITE_PORTAL_RH_URL` não deve estar definido no build de produção (o padrão já é `https://portalrh.appmadeplant.com`). Recomenda-se, em paralelo, versionar o estado publicado do site (hoje só existe em `dist/` e no working tree) — fora do escopo desta tarefa.
## Funções de interesse (migration `2026-12-04-banco-talentos-funcoes.sql`)

O candidato escolhe **funções** simples ("Analista de Logística"); o RH mantém os **cargos oficiais** do METADADOS, que não são alterados.

| Tabela | Papel |
|---|---|
| `banco_talentos_funcoes` | função pública (nome, chave normalizada, descrição, ativa, ordem). Nunca é excluída. |
| `banco_talentos_funcao_cargos` | cargo oficial (`cargos.id`) → no máximo uma função |
| `banco_talentos_interesses` | cadastro → função (`origem`: `candidato` ou `migracao`) |
| `banco_talentos_funcoes_historico` | auditoria das alterações do RH |

- **Catálogo em preparação:** sem as tabelas ou sem ativação, o formulário continua por cargo oficial. Criar funções e vínculos não muda nada para o candidato.
- **Ativação** (`/admin/banco-de-talentos/funcoes`, `banco_talentos.gerenciar`): ação explícita e transacional. Exige que todo cargo oficial ativo esteja vinculado a uma função ou marcado como **não ofertado** (resíduo "ZZ " não conta), ao menos uma função ativa e que o conjunto não tenha mudado desde que a tela foi aberta. Auditada em `auditoria_usuarios` e em `banco_talentos_funcoes_historico` (`funcao_id` nulo).
- **Depois de ativo:** edições valem função por função; função nova ativa aparece de imediato; a última função ativa não pode ser inativada; cargos novos do METADADOS ficam pendentes sem desativar o catálogo.
- **Voltar ao catálogo anterior:** só enquanto nenhum interesse tiver `origem = candidato`. Remove apenas interesses derivados (recriados na próxima ativação).
- Tabelas adicionais: `banco_talentos_catalogo` (estado, linha única) e `banco_talentos_cargos_nao_ofertados`.
- **Publicação das sugestões:** seguras vêm marcadas; trainee, direção/sociedade e grafias duvidosas exigem decisão.
- **Agrupamento** (`BancoTalentosFuncaoService`): só chaves idênticas após remover acento/pontuação/preposições, sufixo de nível no fim e uma lista fechada de abreviações. Nunca por semelhança.
- **Dados antigos:** `banco_talentos_cargos_interesse` é preservada. A ativação (e vínculos feitos depois dela) deriva interesses (`origem = migracao`) para quem ainda não escolheu funções.
- **Inativação/desvinculação:** não apaga interesses já registrados.
- **BT-02:** usa estes vínculos (ver "Talentos compatíveis com vagas"). A função é critério inicial, não aprovação profissional.
- **Rollback da migration:** só é seguro sem interesses `origem = candidato`. Migration testada em MySQL 8.4 e MariaDB 11.8.9 (estrutura de teste).

### Experiência de uso (sem mudança de estrutura nem de regra)

- **Candidato:** busca com seleção múltipla (`banco_talentos/_interesses.php` + `assets/banco-talentos.js`), igual nos dois estados do catálogo: mínimo de 3 letras, até 8 resultados, sem diferenciar acento/caixa, teclado e ARIA (combobox/listbox), etiquetas removíveis, limite de 10. Usa só as opções já presentes na página; sem JavaScript, a lista de caixas continua funcionando. As páginas públicas têm CSP `style-src 'self'`: nada de atributo `style=` no HTML.
- **RH:** quatro etapas (`?etapa=1..4`): preparar funções, revisar pendências (cargos pendentes ou sugestões), prévia e ativação. Listas com pesquisa e seleção em massa que age só sobre os itens visíveis (`assets/banco-talentos-admin.js`).
- **Confirmação no servidor:** "não oferecer ao público" e a criação que inclua sugestões "revisar" só executam quando a confirmação corresponde exatamente ao conjunto mostrado.

## Talentos compatíveis com vagas (BT-02)

`GET /admin/vagas/{id}/talentos` (`AdminVagasController::talentos`, `BancoTalentosCompatibilidadeService`). Somente leitura: não cria candidatura, não convida, não altera cadastro. Admin/RH **e** `banco_talentos.visualizar`.

- **Cargo da vaga** (`VagaCargoService`): vaga de solicitação usa `solicitacoes_vaga.cargo_id`; vaga manual usa `vagas.cargo_id` (opcional; migration `2026-12-05-vagas-cargo.sql`). Sem cargo não há correspondência; o título nunca é interpretado.
- **Correspondência:** cargo → função (`funcao_cargos`, vale mesmo com o catálogo público em preparação) → `interesses`; para quem ainda **não** escolheu funções por conta própria, também o cargo marcado antes (o próprio ou outro da mesma função). Cargo sem função: só o cargo exato.
- **Elegíveis:** `status = ativo`, `disponibilidade = disponivel`, `expira_em` futura (conferida pela data, independentemente da rotina de vencimento). Indisponíveis aparecem só como contagem; retirados, vencidos, inativos e pendentes não aparecem.
- **Sem pontuação, IA ou semelhança de texto.** Ordem alfabética. Nível (Jr/Pl/Sr) não é declarado pelo candidato nem filtra. Os requisitos da vaga são exibidos como não comprovados.
- **BT-03 (não implementado):** convite, token, aceite e criação de candidatura.
- Testes: `tests/php/integration_banco_talentos_compatibilidade.php`, `tests/banco-talentos-vagas.spec.js` (`BT2_E2E=1`).
- Produção: aplicar `2026-12-05-vagas-cargo.sql` (com autorização). Sem a coluna, só vagas de solicitação têm cargo.

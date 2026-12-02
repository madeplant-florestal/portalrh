# Banco de Talentos (BT-01) — cadastro espontâneo e gestão pelo RH

> Consultar ao alterar o cadastro espontâneo, o consentimento/validade, a gestão do RH, a coluna do Kanban ou ao implementar BT-02 (matching) / BT-03 (convites).
> Estado: **BT-01 concluído localmente** (migration NÃO aplicada em produção; sem push/deploy). Sem matching, pontuação, convites, aceite ou vagas confidenciais.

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

## Vencimento e avisos

`scripts/banco-talentos-vencimentos.php [--simular]` (idempotente): inativa cadastros vencidos (convites bloqueados; registro mantido na fila do RH) e emite avisos nos intervalos configurados (padrão **30 e 7 dias**; só o da menor janela; os maiores ficam
"dispensados"). **Só registra "enviado" se o `Mailer` aceitou**; com o e-mail desativado nada é registrado como enviado (reexecuta quando houver canal). Não está agendado em cron (decisão de infraestrutura, não tomada aqui).
Configuração opcional em `app/config/local.php` (fora do Git): `'banco_talentos' => ['validade_meses' => 12, 'avisos_dias' => [30, 7]]`; valores inválidos voltam aos padrões.

## Gestão pelo RH (`AdminBancoTalentosController`, módulo Recrutamento → aba "Banco de Talentos")

Lista com busca (nome, e-mail ou **CPF completo**), cargo de interesse, disponibilidade e situação (ativos, vencendo ≤ 30 dias, inativos, retirados, pendentes) e atalhos com contagem; **CPF sempre mascarado**.
Detalhe: dados, cargos com código oficial, consentimento, avisos, histórico e currículo (download **só pela rota autorizada**, validado dentro da pasta, **auditado** em `auditoria_usuarios`).
Intervenções: disponibilidade, anotação, inativar (só o candidato reativa, com consentimento). Nenhuma exclusão física.

## Kanban

Coluna **"Talentos disponíveis"** (ativos **e** disponíveis) na visão geral, **só sem filtro por vaga** e só para quem tem `banco_talentos.visualizar`. Fora das colunas de etapa de propósito (sem `data-kanban-column/-card`): não aceita nem origina arrastes
e não cria candidatura. Indisponíveis, inativos, retirados e pendentes não aparecem (o RH os vê na lista).

## Currículos

`storage/banco_talentos_curriculos/` (fora de `public/`; o `.htaccess` bloqueia `/storage`), nome **aleatório** `.pdf`, validado por conteúdo (`finfo` + assinatura `%PDF-`), extensão `.pdf`, limite `security.max_upload_bytes` (5 MB).
O arquivo substituído é removido; nenhum outro arquivo é apagado.

## Site institucional (madeplant.com.br/trabalhe-conosco)

Repositório local `c:\laragon\www\sitemadeplant` (React/Vite; vagas via `GET /api/public/vagas`, cliente `src/vacancies/vacanciesClient.ts`, página `src/components/careers/WorkWithUsPage.tsx`).
Alterações (**no working tree, NÃO commitadas, NÃO publicadas**): `TalentBankBand.tsx` (nova seção "Não encontrou uma vaga para você?" → botão "Cadastrar no Banco de Talentos" → `${PORTAL_RH_URL}/banco-de-talentos`, sempre visível, independe da API),
`vacanciesClient.ts` (`PORTAL_RH_TALENT_BANK_URL`), `WorkWithUsPage.tsx` (renderiza a seção), testes (`TalentBankBand.test.tsx` e ajuste da contagem de seções em `WorkWithUsPage.test.tsx`). O texto está fixo no componente (não passa pelo CMS). No repositório do site as pastas
`src/components/careers/` e `src/vacancies/` estavam **não rastreadas** (a feature de vagas também não foi commitada lá): a publicação do site depende de quem mantém esse repositório.

## Preparação para BT-02 / BT-03 (não implementados)

BT-02: consulta "cadastros ativos+disponíveis por `cargo_id`" já suportada pelos índices. BT-03: convite/aceite criará uma candidatura **independente**, sem remover o cadastro; ver a restrição de `candidaturas.cpf` UNIQUE acima.
Fora do escopo: matching/IA, pontuação, vagas confidenciais.

## Testes

`tests/php/integration_banco_talentos.php` (fluxos, segurança, permissões por perfil, Kanban, preservação de candidaturas), `tests/banco-talentos.spec.js` (Playwright, desktop e mobile), site: `src/components/careers/TalentBankBand.test.tsx`.

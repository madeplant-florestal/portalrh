# Auditoria de permissões do Gestor (Etapa 3.1 — 2026-11)

> Decisão funcional: **o perfil estabelece os limites de segurança; as permissões individuais estabelecem o que o usuário pode fazer;
> o escopo (`usuario_setores_gerenciados`) estabelece quais registros ele alcança.** Modelo recomendado ≠ permissões concedíveis ≠
> atribuídas ≠ efetivas. Fonte única das regras: `PermissaoPerfilPolicy`. Nada aqui é decidido por ID/nome de usuário.

## 1. Os quatro conjuntos (Gestor)

| Conjunto | Onde vive | Conteúdo hoje |
|---|---|---|
| **Recomendado** (sugestão inicial) | `modeloRecomendado('gestor')` | 15 permissões operacionais setoriais |
| **Concedível** (o que o administrador pode atribuir) | `concediveis('gestor')` = `GESTOR_PERMITIDAS` | 17 (= recomendado + `solicitacao_vaga.aprovar_lider` + `dashboard_integracao_agregado.visualizar`) |
| **Atribuído** | `usuario_permissoes` | o que o administrador gravou (pode conter legado incompatível, sem efeito) |
| **Efetivo** | `Authorization::usuarioTemPermissao` → política + role + escopo | atribuído ∩ concedível, **e** o registro dentro dos setores gerenciados |

## 2. Metodologia

Para cada permissão do catálogo (77 códigos ativos): (a) classificação na política; (b) controller/método que a consome
(`grep` em `app/controllers`, rotas em `index.php`); (c) guarda de role do endpoint (`Auth::requireRole`) — **prova empírica**: um Gestor
com **todas** as permissões do catálogo gravadas e um setor gerenciado recebe **403** em todos os endpoints não escopados abaixo
(`integration_gestor_permissoes_individuais.php`, seção 4); (d) uso de `EscopoSetorial` (somente Colaboradores, Experiência,
Desempenho, Feedback, PDI, Solicitação de Vaga/Kanban e Dashboard de Integração agregado o usam).

## 3. Matriz (por módulo)

Legenda de classificação proposta: **liberável** (já concedível), **bloqueada** (sem consumidor/administrativa/global — não liberar),
**requer correção** (pode vir a ser liberada, mas exige mudança de backend ainda não feita).

| Módulo / ações (códigos reais) | Classif. na política (Gestor) | Endpoint → verificação | Escopo setorial no backend | Sem setores | ID de outro setor | Listagem/relatório/export | Proposta |
|---|---|---|---|---|---|---|---|
| `colaboradores.visualizar` | concedível | `AdminColaboradoresController::index/show` → `requireRole(admin,rh,gestor,viewer)` + permissão + `EscopoSetorial` | **sim** (`usuario_setores_gerenciados`) | escopo restrito e vazio (nada) | negado | listagem filtrada; export `/admin/dashboard/colaboradores/exportar` = **403** ao Gestor | **liberável** |
| `colaboradores.editar` | bloqueada (`sem_consumidor`) | edição (`editRh`) é por role Admin/RH; nenhuma ação consome a permissão | n/a | n/a | n/a | n/a | **bloqueada** (conceder não teria efeito) |
| `avaliacao_experiencia.visualizar/.avaliar` | concedível | `AdminAvaliacoesExperienciaController` (+ serviço) → `requirePermissao` + `EscopoSetorial` | **sim** | vazio | negado (testes 2C.2B) | sem export de gestor | **liberável** |
| `avaliacao_desempenho.visualizar/.avaliar` | concedível | `AdminAvaliacoesDesempenhoController` → permissão + `EscopoSetorial` no repositório | **sim** (setor ATUAL do contrato) | vazio | negado (2C.2A) | idem | **liberável**; reabrir segue Admin/RH |
| `feedback.visualizar/.avaliar` | concedível | `AdminFeedbacksController` → idem | **sim** | vazio | negado | idem | **liberável** |
| `pdi.visualizar/.gerenciar/.acompanhar` | concedível | `AdminPdisController` → idem | **sim** | vazio | negado | idem | **liberável** |
| `solicitacao_vaga.visualizar/.criar` | concedível | `AdminSolicitacoesVagaController` → `exigirPermissaoDoGestor` + escopo no model | **sim** (setor da solicitação) | vazio | negado (2C.2B) | idem | **liberável** |
| `solicitacao_vaga.aprovar_lider` | concedível (fora do modelo) | `approveLeader` → `requirePermissao` + designação formal + setor + etapa (backend) | **sim** | vazio | negado (2C.2C) | — | **liberável** (só se também for o aprovador designado) |
| `solicitacao_vaga.editar/.cancelar` | bloqueada (`sem_consumidor`) | nenhuma operação do Gestor consome | n/a | n/a | n/a | n/a | **bloqueada** |
| `kanban_vagas.visualizar/.detalhes/.movimentar` | concedível | `AdminSolicitacoesVagaKanbanController` → permissão + escopo do model | **sim** | vazio | negado (2C.2B) | idem | **liberável** |
| `kanban_vagas.editar` | bloqueada (`sem_consumidor`) | nenhuma operação consome (anotar/mover usam `.movimentar`) | n/a | n/a | n/a | n/a | **bloqueada** |
| `dashboard_integracao_agregado.visualizar` | concedível (fora do modelo) | `AdminDashboardIntegracaoAgregadoController` → permissão + `EscopoSetorial` + k>=5 | **sim** | vazio | negado | só agregado, sem comentários/respostas individuais | **liberável** |
| `candidaturas.visualizar` (**Etapa 3.2C.1: concedível**, fora do modelo) | concedível | `AdminCandidaturasController::index` → `requireRoleOuPermissao` + `RecrutamentoLeituraSetorialService` + `Candidatura::listarEscopo/contarEscopo` (escopo no SQL por `vagas.setor_id`); projeção sem dados pessoais; detalhe/download/documentos seguem Admin/RH | **sim** | lista vazia | sem efeito (filtros AND com o escopo) | paginação/contador no escopo | **liberável (só a listagem)** |
| `candidaturas.editar` | bloqueada (`requer_escopo`) | `AdminCandidaturasController` → `requireRole(admin,rh)`; downloads de CV/documentos também (**403**) | **não** — a candidatura só chega ao setor por vaga → `solicitacao_vaga_id` (**opcional**) → `setor_id`; dados pessoais (CPF, e-mail, currículo) | n/a | **sem proteção** | listagem/relatórios globais | **requer correção** (ver §5) |
| `pipeline.visualizar/.movimentar` | bloqueada (`requer_escopo`) | `AdminPipelineController` → `requireRole(admin,rh)` | **não** | n/a | **sem proteção** (mover candidato de qualquer vaga) | global | **requer correção** |
| `vagas.visualizar` (**Etapa 3.2C.1: concedível**, fora do modelo) | concedível | `AdminVagasController::index` → `requireRoleOuPermissao(['admin','rh'], …)` + serviço de decisão + `Vaga::listarSetorial($escopo)` (projeção explícita, só vagas publicadas); somente leitura (sem ações); Viewer 403 | **sim** (`vagas.setor_id`) | lista vazia | n/a (não há leitura por ID; `Vaga::find($id,$escopo)` pronta) | lista no escopo | **liberável** |
| `vagas.criar/.editar/.excluir/.publicar` | bloqueada (`requer_escopo`) | `AdminVagasController` → `requireRole(admin,rh[,viewer])`; publicar/excluir são Admin/RH | **não** — `vagas.area` é texto livre; `solicitacao_vaga_id` é opcional | n/a | **sem proteção** | `Vaga::all()` global | **requer correção** |
| `dashboard_recrutamento.visualizar` | bloqueada (`requer_escopo`) | `AdminDashboardRecrutamentoController` → `requireRole(admin,rh,viewer)` + permissão | **não** (consultas globais) | n/a | n/a | agregados globais | **requer correção** |
| `dashboard`, `indicadores_rh`, `dashboard_turnover`, `dashboard_entrevista_desligamento` `.visualizar` | bloqueada (`global_nominal`) | `requireRole(admin,rh,viewer)` + permissão | **não**; reidentificação (ver `AUDITORIA_DASHBOARDS`) | n/a | n/a | sem amostra mínima | **bloqueada** |
| `entrevista_desligamento.*`, `integracao_colaborador.*` | bloqueada (`global_nominal`) | `requireRole(admin,rh,viewer)` + permissão | **não** (respostas/comentários globais) | n/a | n/a | global | **bloqueada** |
| `pesquisa_reacao_integracao.*`, `recruitment_webhooks.*`, `mensagens.*`, `beneficios.*`, `avaliacoes.*`, `empresas.*`, `setores.*`, `cargos.*`, `manual.visualizar` | bloqueada (`administrativa`) | `requireRole(admin,rh[,viewer])` | n/a (configuração/dado mestre corporativo) | n/a | n/a | exports de setores/indicações = **403** | **bloqueada** |
| `movimentacao_pessoal.visualizar/.criar/.editar/.assinar` | concedível **(P0-INT-A, fora do modelo recomendado)** | `AdminMovimentacoesPessoalController` → `requireRole(admin,rh,gestor)` + permissão (Gestor) + escopo oficial | **sim** (Setores Gerenciados, contrato ATIVO revalidado na gravação) | vazio | negado | só as próprias solicitações | **liberável por concessão explícita** — Gestor **nunca** vê salário atual/%/impacto; Viewer incompatível; aprovação de RH só Admin/RH. Ver [movimentacao-pessoal-fonte-oficial.md](movimentacao-pessoal-fonte-oficial.md) |
| `indicacoes.*` | bloqueada (`global_nominal`) | `requireRole(admin,rh)` | **não** (pagamento de comissão) | n/a | n/a | export = **403** | **bloqueada** |
| `comunicacoes.visualizar`, `pesquisa_experiencia.visualizar` | bloqueada (`requer_escopo`) | lidas só dentro de `AdminCandidaturasController` (Admin/RH) | **não** | n/a | n/a | n/a | depende de Candidaturas |

> **Etapa 3.2C.1 (2026-11):** `vagas.visualizar` e `candidaturas.visualizar` (somente a listagem) passaram a concedíveis (19 no total; modelo recomendado continua 15). Detalhes, bloqueio de implantação e plano de homologação em `vagas-setor-responsavel.md` §10.

## 4. Resultado

* **Permissões que passaram a ser concedíveis ao Gestor nesta etapa: nenhuma nova.** O conjunto concedível já era o das 17 com
  escopo setorial comprovado (2C.1–2C.2C). A flexibilização desta etapa é **estrutural**: o modelo recomendado (15) é subconjunto
  estrito das concedíveis (17); o administrador combina livremente dentro delas, e a matriz deixa isso explícito (grupo/linha/todas
  marcam todas as concedíveis, "Restaurar modelo" volta ao conservador).
* **Evidência de que o restante não pode ser "só marcado":** conceder qualquer permissão bloqueada a um Gestor **não abre nada** (o endpoint
  exige role Admin/RH) — liberar de verdade exige **mudar o controller e filtrar por setor**, o que não é um ajuste pontual.
* **Viewer:** novas permissões operacionais de transição deixaram de poder ser concedidas (`podeReceberPermissao`); as já gravadas
  continuam **efetivas** (nada foi apagado/reclassificado). O caminho para acesso operacional novo é o perfil Gestor.

## 5. Pendências (decisão/trabalho necessários antes de liberar — NÃO liberadas)

1. **Vaga ↔ setor** (**base estrutural entregue na Etapa 3.2A**: `vagas.setor_id`, ver `vagas-setor-responsavel.md`; ainda NÃO libera permissões). `vagas.area` é texto livre e `vagas.solicitacao_vaga_id` é opcional; candidaturas só herdam setor por essa cadeia. Decisão
   necessária: (a) tornar o vínculo obrigatório para vagas novas (migration + backfill das existentes, a executar manualmente) **ou**
   (b) restringir o Gestor às vagas **com** solicitação e tratar as sem vínculo como "sem setor" (invisíveis ao Gestor).
2. **Candidaturas/Pipeline/Kanban de candidatos:** reaproveitar `EscopoSetorial` em consultas, detalhes por ID, movimentação, anexos (CV e
   documentos), comunicações e pesquisa; abrir `requireRole` ao `gestor` somente nesses métodos. É reescrita de módulo — fora do escopo.
3. **Dashboard de Recrutamento por setor:** consultas agregadas por setor da solicitação com amostra mínima.
4. **Movimentação de Pessoal:** resolvido na P0-INT-A (escopo oficial por Setores Gerenciados, sem salário para o Gestor, Viewer fora) — ver [movimentacao-pessoal-fonte-oficial.md](movimentacao-pessoal-fonte-oficial.md).
5. Dashboards globais (`dashboard`, Turnover, Indicadores, Entrevista de Desligamento): risco de reidentificação sem amostra mínima.

## 6. Testes

`integration_gestor_permissoes_individuais.php` (permissão a permissão, endpoints diretos, combinações, bloqueadas forjadas, Viewer,
setores, hierarquia), `integration_matriz_permissoes.php`, `unit_permissao_perfil_cobertura.php` (todo código do catálogo tem decisão),
`tests/matriz-permissoes*.spec.js` (Playwright).

## 7. Etapa E (2026-12) — listagem de Colaboradores, escopo e auditoria

**Decisões aprovadas pelo Fabio (escopo da Etapa E, não proibições permanentes):**

- **D1** — a aba Colaboradores do People Analytics (`/admin/dashboard`) e o CSV nominal continuam **só Admin/RH**
  (`podeVerListaNominal`). O Gestor consulta seus colaboradores em `/admin/colaboradores` (`colaboradores.visualizar` +
  `usuario_setores_gerenciados`). Motivo: a listagem e o CSV usam `paginateExecutivo`/`listarExecutivo`, que não recebem
  conjunto de setores, e os indicadores da mesma tela não têm escopo setorial.
- **D2** — toda alteração de `usuario_setores_gerenciados` é auditada em `auditoria_usuarios`, **só** em
  `UsuarioSetoresGerenciadosService::definirSetoresGerenciados()` (o controller não registra de novo):
  `setores_gerenciados_update` (dentro da transação — rollback/falha nunca deixa registro de sucesso),
  `setores_gerenciados_update_falha` (após o rollback) e `blocked_setores_gerenciados_update` (seleção recusada).
  Detalhes = setores antes/depois (códigos oficiais); ator, alvo, IP e `created_at`. CSRF inválido não chega ao service.
- **D3** — aviso administrativo na tela do usuário (Admin e RH) quando um **Gestor** tem permissões operacionais setoriais
  e nenhum Setor gerenciado (`UsuarioSetoresGerenciadosService::permissoesSemEscopo()`). Só diagnóstico: nada é revogado.
- **D4** — o CSV mantém as 12 colunas, filtros, permissões e endpoint, independentemente do seletor visual de colunas.
- **D5** — `VIEWER_LEGADO_TRANSITORIO` continua `true`; mudar exige antes auditar os usuários reais de produção.
- **D6** — diagnóstico somente leitura de produção:
  `database/diagnosticos/2026-12-01-permissoes-gestor-escopo-diagnostico.sql`.

**Correção de um achado da auditoria E1:** Gestor com `colaboradores.visualizar` e **sem** Setor gerenciado não recebe 403
em `/admin/colaboradores` — o perfil Gestor resolve escopo `SETORES` vazio e a tela abre com **lista vazia** (o 403 de
`semAutorizacao()` vale para quem não tem escopo nenhum). Comportamento seguro e preservado; o aviso D3 explica ao Admin.

**Diretriz administrativa registrada para a revisão futura (NÃO implementada na Etapa E):** o perfil deixa de ser um teto
definitivo. Perfil = configuração funcional e modelo recomendado; Permissão = operação autorizada pelo Admin; Escopo =
dados/registros acessíveis; Autoridade = quem administra usuários e concede acessos; Auditoria = rastreabilidade de
concessões e mudanças de escopo. Uma permissão concedida pelo Admin deve ter efeito real, dentro da abrangência autorizada.
A revisão de `PermissaoPerfilPolicy`, da matriz e dos endpoints (`requireRole` que barram permissões concedidas) é uma
etapa própria, com plano e aprovação. Independências que continuam valendo: `colaboradores.visualizar` não libera
dashboards; `dashboard.visualizar` não libera dados nominais.

Testes: `tests/php/integration_etapa_e_escopo_gestor.php` (autorização/escopo/auditoria) e
`tests/people-analytics-colunas.spec.js` (interface de colunas) — separados de propósito.

## 8. P0 (2026-12-11) — Cadastro de Gestor completo e permissões em três estados

**Causa comprovada (reprodução local):** Gestor cadastrado pela tela (a) não conseguia entrar (conta nascia sem `email_verified_at`); (b) não recebia `vagas.visualizar` (estava fora do modelo); (c) a Solicitação de Vaga usava o *setor de atuação* (`usuario_setores`) e o flag legado `pode_solicitar_vaga`, ignorando os **Setores gerenciados**; (d) os Setores gerenciados só podiam ser definidos depois do cadastro; (e) as permissões só tinham "conceder" — sem herdar/negar.

**Regras novas (infraestrutura reaproveitada: `PermissaoPerfilPolicy` + `Authorization` + `usuario_setores_gerenciados`):**
- Cadastro do Gestor já leva Setores gerenciados, aprovador e "Liberar o acesso imediatamente"; checklist de prontidão no detalhe (`GestorProntidaoService`).
- Modelo do Gestor passa a **16** permissões (`vagas.visualizar` entra; `candidaturas.visualizar` segue fora).
- Solicitação de Vaga do Gestor: setores = **Setores gerenciados**; autorização = permissão `solicitacao_vaga.criar` (não depende mais de `pode_solicitar_vaga`). Sem setores → "Configuração pendente" (nunca acesso global). Aprovador continua obrigatório; Gestor não aprova a própria solicitação.
- Três estados por permissão (Herdar / Permitir / Negar) — tabela `usuario_permissoes_negadas` + `usuarios.permissoes_herdadas`. Negar vence. Permissão acima do teto do perfil é recusada no backend; nenhuma permissão amplia o escopo de setores. Sem autoedição; só Admin; auditoria `permissoes_update` com o que foi adicionado/retirado.
- Usuários existentes **não mudam** com a migration (`permissoes_herdadas = 0`, acesso efetivo idêntico); "Restaurar padrão do perfil" os converte ao modelo herdado.
- Admin/RH têm acesso global por perfil: não há negação individual para eles.

**Migration:** `2026-12-11-permissoes-heranca-excecoes.sql` (+ rollback), aditiva. Sem ela, as correções de Vagas/cadastro funcionam, mas a tela de três estados e a herança ficam indisponíveis (código tolerante).

**Testes:** `integration_gestor_cadastro_completo.php` (ponta a ponta pelos controllers) e `tests/matriz-permissoes-real.spec.js` (três estados, cadastro de Gestor).

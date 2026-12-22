# Situação contratual derivada e elegibilidade operacional (P0.1/P0.2 — 2026-12-16)

> Implementado localmente, **sem commit**. Código: `app/services/ContratoSituacaoService.php`. Testes:
> `tests/php/unit_contrato_situacao.php` e `tests/php/integration_contrato_situacao_operacional.php` (banco isolado).

## Problema (produção, 2026-12)
Uma transferência interempresa gera NOVA chave (`empresa+unidade+contrato`) no METADADOS. A chave antiga fica
`ausente_na_origem = 1`, **`ativo = 1`** e sem demissão (66 pares em produção; caso real `0005-0005-274` → `0002-0011-274`,
destino desligado em 29/10/2026). Os seletores de Avaliação de Desempenho, Feedback, PDI e o QR de Integração decidiam por
`demissao`/`ativo` e ofereciam o contrato ÓRFÃO (e nenhuma validação no servidor impedia gravar nele).

## Conceitos (não se confundem)
| # | Conceito | Onde vive |
|---|---|---|
| 1 | Situação contratual derivada | `ContratoSituacaoService::situacao()` |
| 2 | Presença no METADADOS (`ausente_na_origem`) | estado da sincronização; nunca reescreve `ativo`/`demissao` |
| 3 | Elegibilidade OPERACIONAL (nova operação que exige contrato vigente) | `clausulaSqlOperacional()` / `validarParaNovaOperacao()` |
| 4 | Elegibilidade ANALÍTICA (exclusão analítica, população dos indicadores) | `ColaboradorMetadadosElegibilidadeService` (inalterado) |
| 5 | Permissão e escopo do usuário | `Authorization` / `EscopoSetorial` (aplicados ANTES; fora do escopo = inexistente) |

## Situações e precedência
`INCONCLUSIVO` (sem admissão válida, ou demissão < admissão) → `ATIVO` (presente na origem, admissão ≤ data, demissão nula ou ≥ data)
→ `TRANSFERIDO` (origem de transferência **contínua** reconhecida por `MetadadosMovimentacaoService` — Cenário A, sem rescisão oficial na origem — mesmo com `ativo=1`)
→ `DESLIGADO` (demissão efetiva) → `AUSENTE_NA_ORIGEM` → `ADMISSAO_FUTURA`.
- **Situação cadastral × classificação analítica (decisão 2026-12-16).** Cenário A (transferência contínua, sem rescisão): origem = TRANSFERIDO, destino = situação oficial vigente. Cenário B (rescisão oficial na origem + nova admissão em outra empresa, mesmo no mesmo dia, ≤10 ou >10 dias): origem = **DESLIGADO** (a demissão é fato oficial do METADADOS), destino segue a própria situação. A heurística de até 10 dias (`recontratacoes`) continua existindo SÓ para os indicadores (exclusões de admissão/desligamento, turnover) e NÃO altera a situação cadastral. `origensTransferencia()` usa apenas `continuas`.
- Ausente **sem correspondente comprovado** nunca é TRANSFERIDO. O destino segue a PRÓPRIA situação (pode ser DESLIGADO depois).
- Contratos simultâneos legítimos (mesmo CPF) são independentes; a classificação exige órfão ausente + sucessor de MESMA admissão em OUTRA empresa.
- Ausente com demissão efetiva é DESLIGADO (fato oficial). Demissão futura mantém o contrato ATIVO até a data.
- **Conflito de datas** (demissão anterior à admissão, admissão nula/`0000-00-00`) = `INCONCLUSIVO`: nunca elegível; mensagem "procure o RH".

## Dia do desligamento (convenção preservada)
Padrão do Portal (2026-11-13, indicadores): a data da demissão é o ÚLTIMO dia de vigência (`ultimoDiaVigente = true`). Os fluxos de
**nova operação** (Avaliação de Desempenho, Feedback, PDI, Pesquisa de Integração) sempre recusaram o contrato no próprio dia da
demissão; isso é mantido explicitamente com `ultimoDiaVigente = false`. Única ampliação consciente: no QR, demissão **futura** deixou de
bloquear (antes `ativo = 1` barrava qualquer demissão preenchida).

## Onde a regra é aplicada
- Seletores: `AvaliacaoDesempenhoRepository/FeedbackRepository/PdiRepository::buscarContratos()` e `PesquisaIntegracaoQr` (`filtroContratoElegivel()`).
- Servidor, no instante da gravação e ao abrir o formulário de criação: `AvaliacaoDesempenhoService::criar/novoParaContrato`, `FeedbackService::criar/contratoParaCriacao`,
  `PdiService::criar/contratoParaCriacao` (cobre `criarDeOrigem`), `PesquisaIntegracaoService::criarParaIntegracao` (individual) e, no QR, `identificar/selecionarContrato/registrarResposta`
  (todos via `contratoAtivoPorId`/`contratosAtivosPorCpfENascimento`).
- A recusa NUNCA redireciona ao sucessor e não revela empresa/setor/contrato destino.
- **Não bloqueados** (histórico/continuidade): consulta e listagem de registros existentes, edição/conclusão de rascunhos, ciência, reabertura, vincular origem a PDI existente.

## Desempenho
SQL: predicado direto nas listas (sem N+1). Servidor: 1 consulta por contrato; a classificação global de transferências (1 consulta,
independe de paginação/filtro) só roda para EXPLICAR uma recusa e fica em memória da requisição (`reiniciarMemoria()` para testes). Sem cache persistente.

## Cadastro e contadores (P0.3, 2026-12-16)
A **situação exibida**, o **filtro**, o **total/paginação**, a **exportação** e o **resumo** de `/admin/colaboradores` (e a listagem/exportação executiva do People Analytics, que reaproveita os mesmos filtros) decidem pela MESMA expressão SQL `ContratoSituacaoService::expressaoSqlSituacao()` (CASE com a precedência de `situacao()`), nunca por classificação em PHP página a página. As origens de transferência vêm da classificação global (`origensTransferencia()`, 1 consulta memorizada por requisição), então uma origem aparece como Transferido mesmo sem o sucessor na página/filtro/escopo. A flag `ativo` do espelho não decide mais o rótulo, o filtro nem os contadores.
- **Cores** (`ui_badge`, sempre com texto; `ContratoSituacaoService::TONS`): Ativo, Desligado, Ausente sem correspondência e Inconclusivo usam variantes LOCALIZADAS (`ds-badge-sit-ativo`/`-desligado`/`-ausente`/`-inconclusivo`, `ds-badge-lilas` para Admissão futura) com texto ≥ 4,5:1 — Ativo 5,60:1 (#256B4E/#EAF2EF), Ausente 6,35:1 (#6E5230/#F3F0EC), Inconclusivo 5,56:1 (#5B5F4E/#EFECE1), Admissão futura 8,85:1; Desligado 6,13:1 (#A02F2F/#F7EBEB, fundo OPACO: o `bg-danger/10` translúcido caía a 4,3:1 no hover da linha); Transferido usa o tom global `info` (5,05:1, mínimo medido inclusive em hover). As classes ficam em `assets/tailwind-input.css` (`@layer components`) e no CSS compilado (`assets/` e `public/assets/`, idênticos); os tokens globais e os demais módulos não mudam. Situação METADADOS (Sincronizado / Ausente na origem) continua uma coluna separada (`situacao_metadados`).
- **Versionamento de assets:** `Config::assetVersion()` usa `filemtime()` do arquivo publicado em `public/assets/` (`?v=<mtime>`); o carimbo de `build.php` não versiona assets. Depois de recompilar o CSS, o deploy precisa alterar o mtime do arquivo publicado.
- **Datas:** cadastro e indicadores usam a convenção "demissão = último dia de vigência" (`ultimoDiaVigente = true`); nova operação segue recusando no dia da demissão (P0.2) — conceitos distintos.
- **Pessoas distintas:** `PessoaIdentidadeService` — CPF normalizado e válido (11 dígitos, dígitos verificadores, sem sequência repetida). `codigo_pessoa` é do contexto da empresa e NÃO identifica pessoa no consolidado. CPF nulo/vazio/inválido/genérico não é fundido: vai em `contratos_sem_cpf_valido` e `pessoas_exato = false` (a tela avisa).
- **Estratégia de contagem por contador** (`PessoaIdentidadeService::sqlChaveContagem`, 3 níveis, nunca NULL, nunca funde sem identificador): (1) `cpf:` CPF válido; (2) `emp:empresa:codigo_pessoa` quando há CPF inválido/ausente mas empresa e código de pessoa preenchidos (mesmo `codigo_pessoa` em empresas diferentes NÃO funde); (3) `ctr:id` — um por contrato. Resumo da listagem: `pessoas_distintas` = só CPF válido (exato); `pessoas_estimadas` = chave de contagem; `contratos_sem_cpf_valido`/`ativos_sem_cpf_valido` à parte; `pessoas_exato` é booleano. Empresa/Setor/Cargo: total pela chave de contagem + contratos sem identidade segura; quando > 0 a UI marca "≈" (`ui_contagem()`) e as exportações de Setores trazem a coluna de contratos sem CPF válido. Contagem estimada nunca é apresentada como exata. Identificadores alternativos incompletos (nome, nascimento) NÃO agrupam.
- **Contadores organizacionais** (`CadastroOrganizacional::colaboradoresAtivosPorEmpresa/Total`, `SetorRepository::paginateAdmin/exportDataset`): vigência cadastral de hoje + exclusão analítica + pessoa por CPF.
- **Contador de Cargos** (`/admin/cargos`): "Cadastros locais vinculados" = uso no hub local `colaboradores.cargo_id` (finalidade original preservada, rótulo explícito); "Colaboradores ativos (METADADOS)" = contratos vigentes hoje cujo `colaboradores_metadados.codigo_cargo` é IGUAL (trim/caixa) a `cargos.codigo_cargo` — única correspondência confiável. Cargo sem `codigo_cargo` = "—" (null); nunca há correspondência por nome parecido. Uma única consulta agrupada (sem N+1).
- **Desempenho (sintético, MySQL 8.4 local):** summary 18/238/537 ms, Empresas 40/186/399 ms, Setores 53/199/389 ms para 1k/5k/10k contratos (linear). A expressão de CPF é cara: as subconsultas usam `LIMIT` máximo para materializar e avaliá-la uma vez por contrato. Sem índices/migrations. Não validado em MariaDB de produção.
- **Resumo:** contratos, ativos, desligados, transferidos, admissões futuras, ausentes sem correspondência, inconclusivos (a soma fecha com o total) + pessoas distintas e contratos sem CPF válido. `summary()['desligados']` agora é a situação DESLIGADO (exclui origens de recontratação, que são Transferido).
- **Consumidores de `ativo` mantidos de propósito:** conta de usuário (`usuarios.ativo`), cadastros (`empresas/setores/cargos.ativo`) e o hub local `colaboradores.ativo` não são situação contratual.

## Limitações conhecidas
- **Cadeia A→B→C** (2+ órfãos por CPF): a classificação existente não reconhece o par; as origens ficam `AUSENTE_NA_ORIGEM` (ainda NÃO elegíveis). Indicadores históricos seguem afetados.
- **Pendência registrada (arquivo da demanda Viewer, não alterado nesta etapa):** `PeopleAnalyticsService::enriquecerListagemColaboradores()` ainda decide "Ativo" pela flag `ativo`. A listagem já traz `situacao_contratual` em `paginateExecutivo/listarExecutivo`; a correção futura é só consumir essa coluna no rótulo.
- Denominador do turnover, headcount histórico e atribuição histórica de admissões por empresa/setor: fora do escopo (inalterados).
- `CadastroOrganizacional::usageCount('cargos')` segue contando o hub local `colaboradores` (por desenho; o número vigente do METADADOS é a coluna nova).
## Concorrência entre validação e gravação (revalidação transacional)
A validação antecipada (`validarParaNovaOperacao`, fora da transação) continua existindo como falha rápida com mensagem. **Avaliação de Desempenho, Feedback e PDI** (`criar`) agora **revalidam dentro da transação**, como primeira instrução e imediatamente antes da primeira gravação: `ContratoSituacaoService::exigirElegivelNaTransacao()` relê o contrato com `LOCK IN SHARE MODE` (estado mais recente confirmado + bloqueio só da linha do contrato, mesma conexão PDO). Se a sincronização tornou o contrato inelegível entre a checagem e a transação, lança `ContratoInelegivelException`, a transação faz rollback (nenhum filho/auditoria é gravado) e o serviço devolve a mensagem de recusa.
- A trava é **compartilhada** e o INSERT filho já toma o mesmo lock pela FK (`fk_pdis_contrato`, `fk_feedbacks_contrato`, `fk_avdes_contrato`): não há classe nova de lock nem deadlock novo. A sincronização (um único lote transacional) espera o fim da operação protegida (milissegundos); uma operação que coincida com um lote em andamento espera até o timeout (`innodb_lock_wait_timeout`) e recusa com `MENSAGEM_CONFLITO` — sem retry e sem detalhe do banco (timeout 1205 e deadlock 1213 são tratados por `ehConflitoDeLock`; o detalhe vai só para o log).
- `validarParaNovaOperacao(..., travar: true)` **recusa (LogicException) fora de transação**: sem transação a trava não teria efeito.
- Cobertura: seção 22 de `integration_contrato_situacao_operacional.php` (banco temporário isolado, conexões independentes, gancho determinístico entre a validação e a transação — sem sleeps).

### Risco residual (P0.2.1 — não implementado)
**Pesquisa de integração individual** (`criarParaIntegracao`) e **QR** (`registrarResposta`) não têm transação nem FK para o espelho: a janela de milissegundos entre a validação e o INSERT permanece. Efeito: um registro novo, válido até o instante da checagem; não corrompe espelho nem indicadores, e o UNIQUE `(metadados_id, integracao_data_relacionada)` impede duplicidade. Solução prevista no complemento P0.2.1: `INSERT … SELECT` condicional pelo predicado operacional.

## Link individual já emitido × geração × QR (decisão de negócio, 2026-12-16)
- **Geração** de pesquisa nova (`criarParaIntegracao`) e **identificação por QR** exigem contrato operacionalmente elegível.
- **Resposta** por token de uma pesquisa individual legitimamente emitida ANTES do desligamento/transferência continua permitida: completa a linha existente (`respondida_em IS NULL`), grava no vínculo ORIGINAL, nunca é remapeada ao sucessor e preserva token, exclusão analítica (404), bloqueio de resposta duplicada e histórico. Não há reavaliação de vigência nesse caminho.
- **Consulta** de respostas existentes nunca exige vigência.

## Turnover histórico × transferência contínua (P0, 2026-12-17)
- **Consolidado** (`PeopleAnalyticsService`: turnover geral/do período/voluntário/involuntário, comparativos, evolução mensal, por sexo) usa `MetadadosMovimentacaoService::contratosParaConsolidado`: com origem e destino ambos no universo filtrado, a origem sai e o destino vira trajetória contínua desde a admissão original (contada uma vez, sem lacuna); com só uma ponta no escopo, vale a vigência analítica efetiva dela (origem até T−1, destino a partir de T) — sem ampliar escopo.
- Antes da correção a origem era removida DEPOIS de a admissão do destino ser empurrada para a data da transferência: nas competências anteriores a T a trajetória sumia dos dois lados (denominador subestimado, turnover superestimado). Numerador, admissões e headcount (regra do último dia de vigência) não mudam.
- Blocos por Empresa/Setor/dimensão continuam na vigência analítica (cada empresa vê só o seu vínculo). Não somar bases empresariais para obter o consolidado.
- **Limitações/pendências:** cadeia A→B→C (2 órfãos por CPF) não é reconhecida como transferência contínua; setor histórico da origem fica "Setor não informado" (não inferir do destino) — investigar o histórico oficial de lotação no METADADOS; `turnoverAcumuladoAnual` (RhIndicadoresService, tela legada) tem metodologia própria e não foi auditado a fundo.
- Testes: `integration_people_analytics_consolidado_transferencias.php`, `…_consolidado_filtros_exclusao.php`, `…_turnover_historico_transferencia.php`.

## Nomenclatura e referência temporal dos indicadores de turnover (People Analytics, 2026-12-18)
Só apresentação — nenhuma fórmula mudou (campos do serviço, como `turnover.card.rotulo`, continuam com os nomes antigos).
- **Turnover mensal** (antes "Turnover Geral"): desligamentos ÷ colaboradores que estiveram ativos na última competência exibida. O card mostra a competência por extenso e dinâmica ("Agosto de 2026"; mês incompleto: "Dezembro de 2026 — parcial até 18/12" quando termina na data operacional, ou "Setembro de 2026 — parcial de 01/09 a 20/09" quando o intervalo escolhido termina antes do fim do mês) e o comparativo explícito (mês anterior da série, ou "período comparativo dd/mm/aaaa a dd/mm/aaaa" quando o período é de um único mês).
- **Turnover do Período** (nome mantido): desligamentos ÷ colaboradores ativos em algum momento do intervalo completo (datas no card).
- **Média mensal do turnover** (antes "Média do período", legenda do gráfico): média aritmética das taxas mensais exibidas.
- **Turnover anual sobre quadro médio** (antes "Turnover Acumulado no Ano", bloco da aba Turnover): desligamentos acumulados desde janeiro ÷ média dos quadros de fechamento de cada mês. As abreviações "TO acumulado" dos rótulos internos do bloco foram mantidas.
- Também: "Headcount no fechamento" (posição em dd/mm/aaaa), "Colaboradores no período", aba "Colaboradores ativos hoje (N)" / "Admitidos no período" / "Desligados no período".
- **Pendência registrada:** as rescisões técnicas do Cenário B são tratadas de forma diferente entre os indicadores (o Turnover anual sobre quadro médio usa o numerador histórico, que as inclui; o Turnover mensal/do período as exclui do numerador). Decisão de negócio em aberto — não alterada aqui.

## Colaborador substituído na Solicitação de Vaga (2026-12-22)

- **Fonte oficial:** `colaboradores_metadados` via `SolicitacaoVagaSubstituicaoService` (não a tabela local `colaboradores`, que só tem contratos já materializados). Endpoint JSON `GET /admin/solicitacoes-vaga/substituicao/colaboradores?setor_id=&q=` (nunca devolve CPF; mesmo gate de criar solicitação — não amplia acesso de Gestor/Viewer).
- **Vínculo de setor:** `setores.id` (local) ≠ `colaboradores_metadados.codigo_setor` (METADADOS). A correspondência é SEMPRE `setores.codigo_setor` = `cm.codigo_setor` (ex.: MANUTENÇÃO local 8 ↔ código 12); setor sem `codigo_setor` = lista vazia (nunca por nome). Conferência em produção: `database/diagnosticos/2026-12-22-substituicao-setor-conferencia.sql`.
- **Regras (validadas no backend, a cada busca e a cada gravação):** contrato no Setor da vaga; qualquer cargo; situação **ATIVO**, **DESLIGADO** ou **TRANSFERIDO** (`ContratoSituacaoService`). Transferido = origem de transferência contínua reconhecida; o vínculo histórico é o próprio `codigo_setor` do contrato de origem (o destino pertence ao setor de destino). Transferência NÃO é desligamento: sem demissão oficial, a data de saída é informada. Ausente sem correspondente, inconclusivo e admissão futura ficam de fora. Exclusão analítica respeitada. Gestor limitado aos Setores Gerenciados (`EscopoSetorial`); Admin/RH/supervisor globais. Pesquisa por nome ou matrícula (`numero_contrato`).
- **Gravação:** a FK `solicitacoes_vaga.colaborador_substituido_id` aponta para `colaboradores(id)`. O contrato é materializado sob demanda na transação do `create()` por `ColaboradorExtensaoLocalService::obterOuCriar()` (idempotente por `metadados_id`) e o **id local** é gravado — nunca o id de `colaboradores_metadados`. O POST novo envia `substituido_metadados_id`. O campo legado `colaborador_substituido_id` (id local) passa pelas MESMAS regras: precisa estar ligado a um contrato elegível do Setor da vaga, no escopo do ator; local sem contrato oficial é recusado.
- **Data e motivo da saída (`SolicitacaoVaga::regrasDeSaida`, criação e retificação):** DESLIGADO = demissão oficial (prevalece sobre o POST) + motivo `desligamento`; TRANSFERIDO = data informada + motivo `transferencia`; ATIVO = data prevista informada + motivo escolhido. O motivo é derivado da situação no backend (um POST divergente é ignorado) e o complemento de "Outros" só vale para ativo. A data de saída nunca é anterior à **admissão** do contrato (inclusive no backend; igual à admissão é aceita) e é sempre anterior ao início previsto. Rótulos: Desligado = "Data de desligamento"; Ativo = "Data prevista de desligamento"; Transferido = "Data de transferência". Datas civis; nada é gravado no METADADOS nem altera situação funcional.
- **Retificação pelo RH:** `POST /admin/solicitacoes-vaga/{id}/substituido` (`corrigirSubstituido`, só Admin/RH por papel — supervisor de outro papel não entra), inclusive em solicitação aprovada. Reaproveita o serviço e o seletor; exige justificativa (10–500); altera SOMENTE `colaborador_substituido_id`, `data_desligamento` e `motivo_saida` (+ complemento), coerentes com a situação do novo contrato, numa transação, com 5 linhas em `solicitacao_vaga_auditoria` (evento `substituido_corrigido_rh`: id local, nome/matrícula, data, motivo, justificativa; usuário e data/hora da linha). Não toca status, aprovações, vaga vinculada, pipeline nem notificações. Solicitação ligada a contrato excluído analiticamente segue bloqueada (`findRaw`).
- **UI:** a seleção nasce sempre vazia; trocar tipo de vaga ou setor limpa a escolha. Transferido aparece como "Transferido" na opção e em nota explicativa.
- Testes: `tests/php/integration_solicitacao_vaga_substituicao.php`, `tests/solicitacao-vaga-substituicao.spec.js`.

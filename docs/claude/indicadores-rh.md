# Dicionário de Indicadores — Camada Analítica de RH (Fase 4)

> Consultar ao alterar `RhIndicadoresService`/`RhIndicadoresRepository`/`AdminRhIndicadoresController`
> ou a view `admin/indicadores-rh.php`, ou ao adicionar um indicador novo à camada analítica.

## Fonte de dados

Todo indicador desta camada é calculado exclusivamente a partir de `colaboradores_metadados` (o
espelho oficial do METADADOS, ver `roadmap-tecnico.md`) — nunca a partir de `colaboradores`
(tabela hub legada do Portal, usada só para cadastro/fluxos internos). A unidade básica de análise
é o **contrato** (uma linha da tabela), nunca a pessoa: uma readmissão gera múltiplos contratos
para o mesmo `codigo_pessoa`/`cpf`, e cada um é contado por sua própria vigência
(`admissao`/`demissao`), nunca deduplicado.

Os 30 colaboradores locais ainda não vinculados a `colaboradores_metadados` (2 `CONFLITO`, 4
`AMBIGUA`, 24 `SEM_CORRESPONDENCIA`, ver Fase 3.4) **não afetam** esta camada — ela não depende do
vínculo `colaboradores.metadados_id`, só da carga do espelho.

O dashboard nunca acessa o SQL Server do METADADOS em tempo real — só o espelho MySQL local, já
sincronizado. Indisponibilidade do METADADOS não derruba a tela.

## Cabeçalho: "Última atualização" e botão "Atualizar dados"

O cabeçalho de `/admin/indicadores-rh` mostra **Última atualização: DD/MM/AAAA às HH:mm**, lida de
`metadados_sync_execucoes` (`MetadadosSyncExecucaoRepository::ultimaSincronizacaoValida()` — última
execução `sucesso`/`sucesso_com_erros`), **nunca** de `updated_at`/`sincronizado_em` de um
colaborador. Resiliente: se a migration `2026-09-01-metadados-sync-execucoes.sql` ainda não rodou,
o cabeçalho só omite a data (log `WARNING`, tela não quebra).

O botão **Atualizar dados** aparece só para `admin`/`rh` (e supervisor). Aciona
`POST /admin/indicadores-rh/sincronizar` (`AdminMetadadosSyncController::solicitar`) — CSRF +
`Auth::requireRole(['admin','rh'])` + rate-limit + trava de execução simultânea
(`existeEmAndamento`). O Portal só cria a linha da solicitação e dispara o webhook da orquestração
interna (n8n) com timeout curto, respondendo **202** na hora — nunca conecta ao SQL Server, nunca
segura a requisição web durante a sincronização. O front faz *polling* de
`GET /admin/indicadores-rh/sincronizar/status` e recarrega a página ao concluir. Estados do botão:
`Atualizar dados` → `Atualizando…` → `Sincronizado` (sucesso, recarrega) / mensagem de erro
sanitizada. Enquanto `metadados_sync.orchestrator_url`/`orchestrator_secret` não estiverem
configurados em `local.php`, o botão fica desabilitado com tooltip explicativo.

## Privacidade

`RhIndicadoresRepository::buscarContratos()` nunca seleciona `cpf`, `nome`, `nascimento` ou
`salario_atual`. A camada analítica trabalha só com datas de vínculo e dimensões organizacionais
(empresa/unidade/cargo/setor/centro de custo/motivo de rescisão). Salário não é exibido nesta
primeira entrega (nem individual, nem agregado, nem ranking) — decisão explícita da Fase 4, não
uma limitação técnica.

## Qualidade dos dados observada (carga validada em 31/08/2026, saneada em 31/08/2026)

- Universo oficial: **727 contratos** (192 ativos / 535 desligados), exclusivamente de
  `RHMADEPLANT`. Um lote de 733 chegou a existir temporariamente entre a Fase 3.3 e o saneamento
  seguinte: 6 contratos de `RHTESTE` (sincronizados nas Fases 1/2/3.1, quando o ambiente de
  desenvolvimento apontava para lá) permaneceram misturados por não terem sido nunca sobrescritos
  pelo upsert real — identificados deterministicamente pela própria semântica do upsert (chave
  técnica nunca tocada pela sincronização de RHMADEPLANT) e removidos. Ver
  `roadmap-tecnico.md` para a missão corretiva completa e a proteção de origem implementada em
  `MetadadosSyncService::originConflict()`/coluna `origem_metadados`.
- Período: admissões de 2010-09-29 a 2026-08-25; demissões de 2020-01-07 a 2026-08-14. Volume
  relevante só a partir de ~2019 (poucas dezenas de contratos/ano antes disso).
- Nenhuma anomalia de data encontrada: 0 demissões antes da admissão, 0 no mesmo dia, 0 datas
  futuras.
- Preenchimento: `empresa`/`unidade`/`cargo` 100%; `centro_custo` 98,4%; `cpf` 99,9%;
  `motivo_rescisao_descricao` 100% dos desligados; **`setor` só 11,6%** — a maioria dos contratos
  não tem setor informado no METADADOS. Todo indicador por setor mostra "Não informado" para o
  resto, nunca descarta o registro.
- `codigo_empresa` já apareceu associado a mais de um nome de `empresa` ao longo do histórico
  (razão social alterada, ou — como no caso dos 6 registros de RHTESTE — reuso do mesmo código
  numérico para uma empresa totalmente diferente em outro ambiente) — agrupamentos por empresa
  usam sempre `codigo_empresa` como chave estável, nunca o nome.

## Exclusão analítica de contratos (chave natural)

Contratos que o RH/Diretoria decidiu que **não representam colaborador válido** para estatística
ficam em `colaboradores_metadados_exclusoes_analiticas` (motivo + quem + quando) e saem da listagem
de Colaboradores, Headcount, Admissões/Desligamentos, Turnover e People Analytics — **sem apagar** o
registro bruto recebido do METADADOS (auditoria preservada; a sincronização nunca limpa a tabela).

- **Identidade = chave natural do vínculo** `(codigo_empresa, codigo_unidade, numero_contrato)`
  (UNIQUE em `colaboradores_metadados`, a mesma do upsert do sincronizador), nunca `metadados_id`
  (AUTO_INCREMENT: difere entre ambientes e muda numa reconstrução da base — foi o que fez as 3
  exclusões feitas em desenvolvimento não valerem em produção). Migration
  `2026-11-11-colaboradores-metadados-exclusoes-chave-natural.sql` (+ rollback); `metadados_id`
  permanece só como referência histórica das exclusões migradas e nunca decide a exclusão.
- Uma exclusão afeta **só aquele vínculo**: não alcança outro contrato da mesma pessoa, outra
  empresa/unidade com o mesmo nº de contrato, nem o novo vínculo de uma transferência interempresa.
  Nunca por CPF ou nome; "sem setor" **não** é critério (a maioria dos contratos não tem setor).
- Único ponto de aplicação: `ColaboradorMetadadosElegibilidadeService::clausulaSqlExclusao('[alias.]id')`.
  `findById()` (telas administrativas de ponto único) deliberadamente **não** filtra.
- **São dados, não deploy**: a tabela é preenchida por `scripts/excluir_colaborador_analitico.php
  excluir <empresa-unidade-contrato> <usuario_id> "<motivo>"` (identificador oficial, ex.
  `0002-0002-347`; `incluir`/`listar` também). Um ambiente novo ou reconstruído recebe a tabela
  vazia — as exclusões precisam ser reaplicadas (ou migradas) conscientemente.
- O serviço **não cria nem altera tabelas em runtime**. `modoSchema()` valida o schema: sem a tabela
  = erro controlado; sem a migration 2026-11-11 = modo legado (filtro de leitura por `metadados_id`,
  com aviso no log; escrita recusada com orientação).
- **A exclusão é GLOBAL e RETROATIVA** (decisão do RH, 2026-11): o contrato excluído é tratado como
  se nunca tivesse existido para fins operacionais, estatísticos e gerenciais — Colaboradores,
  Headcount (atual e histórico), Admissões, Desligamentos, Turnover, People Analytics (inclusive
  Transferências), Avaliação de Experiência/Desempenho, Entrevista de Desligamento (e seu
  dashboard), Feedback, PDI, Pesquisas de Integração/Reação, Setores/Cadastro Organizacional,
  opções de filtro e exportações. Vale para qualquer período: a vigência NUNCA usa o `created_at`
  da exclusão. Registros de módulo (avaliação, entrevista, PDI, feedback, pesquisa) ligados ao
  contrato **não são apagados**, só deixam de contar em lista, contagem, média, percentual e filtro.
- **Duas cláusulas centrais** (única fonte da regra, `ColaboradorMetadadosElegibilidadeService`):
  `clausulaSqlExclusao('[alias.]id')` para consultas sobre `colaboradores_metadados`, e
  `clausulaSqlExclusaoPorMetadadosId('alias.coluna' | 'COALESCE(a.x, b.y)')` para tabelas de módulo
  que guardam `metadados_id` (sempre qualificada: a tabela de exclusões também tem `metadados_id`).
  Linhas sem vínculo (`metadados_id` NULL) não são afetadas. A regra entra na ORIGEM do conjunto
  (WHERE/JOIN), nunca depois de agregar. Consulta nova sobre essas tabelas DEVE usar uma das duas.
- **Guarda automática**: `tests/php/integration_exclusao_analitica_cobertura.php` varre `app/` e
  falha se uma consulta sobre `colaboradores_metadados` ou sobre as tabelas de módulo não aplicar a
  exclusão (direta ou via helper verificado do mesmo arquivo) e não estiver na lista de exceções
  justificadas. `integration_exclusao_analitica_global.php` prova o comportamento módulo a módulo.
- **Acesso INDIVIDUAL (por id/token) a registro de contrato excluído** — barreira única
  `ColaboradorMetadadosElegibilidadeService::acessoIndividual()` / `filtrarRegistroIndividual()`,
  chamada pelos carregadores individuais (Avaliação de Experiência/Desempenho, Feedback, PDI,
  Entrevista de Desligamento — inclusive o fluxo público por token —, Pesquisa de Integração):
  somente **Admin**, e só em **leitura** (GET/HEAD), consulta o registro, com aviso fixo no shell
  ("contrato excluído analiticamente… somente leitura"); RH, Gestor, Viewer, visitante, token público
  e qualquer escrita (inclusive de Admin) recebem **404**. A consulta de auditoria nunca alimenta
  lista, indicador nem exportação (as cláusulas SQL prevalecem até para Admin). Carregador individual
  novo sobre essas tabelas DEVE chamar a barreira (o teste de cobertura exige).
- **Cadastro LOCAL e processos (Fase C)**: o colaborador local (`colaboradores`) ligado por
  `metadados_id` a contrato excluído sai de listas, seletores (Solicitação de Vaga, Movimentação de
  Pessoal, líder imediato, avaliação legada), contagens e do Cadastro Organizacional; não se inicia
  novo processo com ele (qualquer perfil). Processos EXISTENTES que o referenciam (Solicitação de Vaga,
  Movimentação de Pessoal, avaliação legada) **não são apagados nem têm o estado alterado**: saem das
  listas, do Kanban e das estatísticas (`clausulaSqlExclusaoColaboradorLocal()` /
  `clausulaSqlExclusaoProcesso()`), e as ações por id (Kanban, publicação de vaga, carta proposta,
  aprovar/assinar) são negadas; consulta individual só pela barreira (Admin, leitura).
- **Exceções administrativas deliberadas** (continuam sem filtro): sincronizador e reconciliação do
  METADADOS; vínculo de Usuários e contexto organizacional técnico do usuário (por id; não quebram
  login); `ColaboradorExtensaoLocalService`; seeds de desenvolvimento e deduplicação da importação
  XLSX. Cada uma é uma exceção **por função, com motivo**, no teste de cobertura — não existe exceção
  genérica por arquivo, e exceção sem efeito faz o teste falhar. Nada disso autoriza exposição em lista,
  dashboard, relatório ou exportação.
- **Dependentes em produção**: `database/diagnosticos/2026-11-11-dependencias-exclusao-analitica.sql`
  (somente leitura; só referencia tabelas/colunas que existem) conta, por tabela, os registros ligados
  a contratos excluídos — diretos (`metadados_id`) e indiretos (via colaborador local). Executar antes
  de aplicar a regra em ambiente novo.

## Fórmulas

### Turnover (geral e por dimensão)

```
Turnover(%) = desligamentos_do_período ÷ média(headcount_início, headcount_fim) × 100
```

- **Numerador**: contratos com `demissao` dentro do período (inclusive nas duas pontas).
- **Denominador**: média entre o headcount no dia anterior ao início do período e o headcount no
  fim do período (mesma convenção do dashboard legado, ver
  `CollaboratorDashboardDataService::buildTurnoverSeries()` — reaproveitada aqui, generalizada
  para granularidade de contrato sobre a base oficial do METADADOS em vez da tabela `colaboradores`).
- **Tratamento de NULL**: headcount médio 0 nunca gera divisão por zero — resultado 0,0%.
- **Turnover por dimensão** (empresa/unidade/cargo/setor/centro de custo): mesma fórmula aplicada
  separadamente a cada valor do grupo (headcount e desligamentos filtrados àquele valor). Sempre
  mostrado como quantidade absoluta **e** taxa — nunca só volume, para não distorcer comparação
  entre áreas de tamanhos diferentes.
- **Limitação conhecida**: aplicada a uma janela maior que um mês (ex.: 12 meses), o número é
  cumulativo (soma os desligamentos do ano inteiro sobre um único headcount médio), por isso pode
  passar de 100% em bases pequenas com bastante rotatividade — isso é matematicamente correto pela
  fórmula, não um erro, mas não deve ser confundido com uma taxa mensal. A "evolução mensal" (ver
  abaixo) é a série comparável entre meses; o KPI "Turnover no período" é o acumulado da janela
  selecionada.

### Turnover mensal (evolução)

Mesma fórmula aplicada mês a mês dentro do período selecionado — um ponto por mês calendário,
headcount de início/fim daquele mês específico.

### Turnover Acumulado no Ano (2026-11-30)

```
TO acumulado(M) (%) = desligamentos de 01/01 até o fechamento de M
                      ÷ média aritmética dos headcounts de fechamento de jan..M × 100
```

Implementação única: `RhIndicadoresService::turnoverAcumuladoAnual($contratos, $ano, $hoje)` (pura, sem banco),
exposta no painel como `turnover_acumulado_anual` (`montarPainel(..., $anoAcumulado)`), sobre os **mesmos contratos
já carregados** (nenhuma consulta extra, nenhum acesso ao METADADOS).

- **Desligamentos acumulados**: soma de `desligamentosNoPeriodo(1º dia do mês, fechamento)` desde janeiro.
- **Headcount de fechamento**: `headcountEm(fechamento)` — regra oficial (ativo no próprio dia da demissão).
  Fechamento = último dia do mês; **no mês corrente, `DateHelper::hojeOperacional()`** (mês "em andamento"; desligamento
  com data futura nunca conta). Meses futuros não aparecem; ano anterior = jan..dez completos.
- **Média de ativos**: média aritmética simples dos headcounts de fechamento de jan até M (ex.: março = (jan + fev +
  mar) ÷ 3). Nada é arredondado no meio do caminho; só a taxa final (1 casa).
- **Sem base**: média 0 → `taxa = null`, exibido "Sem base" (nunca divisão por zero/NaN/INF). Com base e sem
  desligamentos → 0,0%. Como a soma dos headcounts nunca diminui, "Sem base" só ocorre nos primeiros meses do ano.
- **Não** soma nem tira média de percentuais mensais; a série **pode cair** quando o headcount médio sobe.
- **Ano de referência próprio** (`?ano_acumulado=`, whitelist: ano atual / ano anterior; padrão = ano atual, ou o ano
  anterior quando o filtro geral é "Ano anterior" sem seleção explícita). "Últimos 6/12 meses" nunca fazem o acumulado
  começar no meio do ano. Respeita empresa/unidade/cargo/setor/centro de custo e a exclusão analítica (repository).
- **População**: histórico completo dos contratos filtrados — `ausente_na_origem`/`ativo` (estado de hoje) nunca excluem
  retroativamente; readmissão = contratos distintos.
- **Transferências contínuas (correção D01, 2026-12):** o **headcount de fechamento** (denominador) usa a MESMA população
  consolidada do People Analytics — `MetadadosMovimentacaoService::contratosParaHeadcount()` sobre
  `aplicarVigenciaAnalitica()` (origem até o dia anterior à transferência, destino a partir dela; sem data, a origem sai
  quando as duas pontas estão no escopo). Antes, origem e destino da mesma transferência contavam juntos (conciliação com os
  relatórios do RH: headcount GLOBAL +53…+66 contratos; TO acumulado GLOBAL de out/2026 33,0% em vez de 43,7%). Regra única
  compartilhada — nunca copiar. A classificação é GLOBAL (`RhIndicadoresRepository::buscarContratosParaMovimentacao()`
  reaproveita a consulta do People Analytics) e só é feita quando o acumulado é pedido. Contratos simultâneos legítimos
  (nenhum "ausente na origem") continuam contando em dobro; nunca há deduplicação por CPF/nome. O **numerador** (desligamentos)
  e a fórmula não mudaram — nem os demais blocos desta tela (KPI do período, turnover mensal, distribuições), que seguem
  sobre os contratos brutos. Observação aberta: o numerador desta tela ainda conta a rescisão técnica de uma recontratação
  interempresa (Cenário B), que o People Analytics exclui (1 contrato em jan–out/2026, empresas 0007→0008).

**Exemplo auditável** (testes `unit_rh_indicadores_turnover_acumulado.php`): fechamentos jan 6, fev 4, mar..out 5, nov
(até 15/11) 4; desligados jan 1, fev 1, nov 1. Jan = 1 ÷ 6 = 16,7% · Fev = 2 ÷ 5 = 40,0% · Out = 2 ÷ (50/10) = 40,0% ·
Nov = 3 ÷ (54/11 = 4,909…) = 61,1% (arredondar a média antes daria 61,2%).

**Três leituras de turnover, coexistentes** (nenhuma substitui a outra):

| Indicador | Numerador | Denominador | Uso |
|---|---|---|---|
| Turnover no período (KPI) | desligamentos da janela do filtro geral | média(headcount do dia anterior ao início, headcount no fim) | janela escolhida, um número |
| Turnover mensal (evolução) | desligamentos do mês | média(headcount início, fim do mês) | comparar meses entre si |
| TO acumulado no ano | desligamentos de 01/01 até o mês | média dos headcounts de fechamento de jan..mês | acompanhamento anual do RH |

Diferença conhecida: o turnover mensal (existente, não alterado) usa o mês calendário cheio também no mês corrente
(podendo contar desligamento com data futura já lançado); o acumulado corta em hoje.

### Turnover precoce

```
Precoce(%) = desligamentos com (demissao - admissao) <= 90 dias ÷ total de desligamentos do período × 100
```

- Limite de 90 dias escolhido por alinhar-se ao contrato de experiência da CLT (indicador padrão
  de "atrito precoce"/adaptação) — decisão técnica documentada aqui, não uma convenção já existente
  no Portal. Ajustável em `RhIndicadoresService::LIMITE_TURNOVER_PRECOCE_DIAS` caso o RH defina
  outro corte.
- A distribuição completa por faixa (Até 30 / 31–60 / 61–90 / 91–180 / 181–365 / Acima de 365 dias)
  fica sempre visível ao lado do headline, para granularidade.
- Desligamentos sem `admissao` ou `demissao` válida, ou com `demissao < admissao` (nenhum caso
  observado na carga atual), são ignorados no cálculo de dias — não quebram o indicador, só não
  entram em nenhuma faixa.

### Headcount em uma data D

```
Ativo em D  <=>  admissao <= D  E  (demissao IS NULL OU demissao >= D)
```

No próprio dia do desligamento o contrato ainda conta como ativo (convenção: `demissao` é a última
data trabalhada). Difere levemente do helper legado
`CollaboratorDashboardDataService::isActiveOnDate()` (que usa `demissao > D`, excluindo o próprio
dia) — a diferença nunca alterou nenhum número observado na carga real (zero casos de data de
referência coincidindo exatamente com uma `demissao`), mas fica registrada aqui para não ser
"redescoberta" como divergência no futuro.

### Motivos de rescisão

Ranking simples: contagem e percentual de `motivo_rescisao_descricao` entre os desligamentos do
período, ordenado do mais para o menos frequente. A descrição nunca é renomeada/agrupada — o valor
original do METADADOS é sempre exibido tal como veio.

### Tempo de permanência (colaboradores ativos)

Média **e** mediana dos dias entre `admissao` e a data de referência, calculadas só sobre contratos
ativos na data de referência — a mediana é reportada ao lado da média porque poucos contratos muito
antigos (dezenas de anos) distorceriam a média sozinha. Distribuição por faixa: Até 1 ano / 1 a 3
anos / 3 a 5 anos / 5 a 10 anos / Acima de 10 anos.

## Granularidade e filtros

- Granularidade: contrato individual (linha de `colaboradores_metadados`).
- Filtros disponíveis: período (presets: últimos 12/6 meses, ano atual, ano anterior), empresa
  (por `codigo_empresa`), unidade (por `codigo_unidade`), cargo, setor, centro de custo. Filtros de
  dimensão se combinam por E lógico; não há dependência cascata entre empresa→unidade nesta
  primeira versão (uma combinação sem contratos simplesmente mostra a tela vazia com aviso).
- O parâmetro de dimensão do painel "Quadro atual e turnover por dimensão" é independente dos
  filtros — permite ver a distribuição/turnover agrupados por qualquer uma das 5 dimensões sem
  reaplicar os filtros de recorte.

## Implementação

- `RhIndicadoresRepository` — única camada que toca banco; lê `colaboradores_metadados` filtrada
  por dimensão, nunca por data (o histórico completo é necessário para headcount/turnover/tempo de
  permanência).
- `RhIndicadoresService` — todo o cálculo é `static` sobre arrays já carregados (mesmo padrão de
  `ColaboradorMetadadosReconciliationService::analyze()`), testável sem banco.
- `AdminRhIndicadoresController` (`/admin/indicadores-rh`, papéis `admin`/`rh`/`viewer` — mesmo
  nível de acesso do dashboard gerencial existente em `/admin`) — resolve filtros/período do
  `$_GET`, delega ao service, nunca calcula indicador na view.
- `app/views/admin/partials/chart-helpers.php` — helpers de gráfico SVG puro (extraídos de
  `admin/dashboard.php`, reaproveitados aqui) — nenhuma biblioteca de charting nova.
- `MetadadosSyncExecucaoRepository` + `AdminMetadadosSyncController` — histórico operacional das
  sincronizações e disparo sob demanda (ver seção "Cabeçalho" acima e `roadmap-tecnico.md`). O JS
  do botão é inline em `admin/indicadores-rh.php` (cache-busting de `admin.js` está congelado).

## Limitações conhecidas desta primeira versão

- Sem dependência cascata empresa→unidade nos filtros.
- Sem exportação (CSV/PDF) dos indicadores.
- `setor` tem cobertura baixa (11,6%) na origem — a maior parte de qualquer corte por setor cai em
  "Não informado" até o METADADOS preencher mais contratos.
- Os 30 colaboradores locais sem vínculo continuam pendentes de reconciliação (Fase 3.4) — não
  bloqueiam esta camada, mas também não são "corrigidos" por ela.

## Headcount de uma data (People Analytics) — correção de 2026-11-15

O Headcount é a **fotografia do quadro na data de referência** (fim do período, limitado a hoje pelo controller):
contrato vigente = admissão preenchida e <= data, demissão nula ou >= data (o dia do desligamento é o último dia
de vigência). Unidade = **contrato** (não pessoa). A população vem de
`PeopleAnalyticsService::contratosParaHeadcount()`: vigência analítica das transferências contínuas (origem até o
dia anterior, destino a partir do dia da transferência) e, quando a data da transferência é desconhecida, o contrato
de origem sai (o destino carrega a admissão original). **Bug corrigido:** meses históricos liam os contratos brutos e
contavam origem e destino da mesma transferência (o mês atual escondia o erro com `ausente_na_origem = 0`).
Limitação: `ausente_na_origem`/`ativo`/`codigo_setor` são o estado da última sincronização, não histórico; uma
ausência SEM sucessor continua contando no histórico (não se inventa quando sumiu). O denominador do Turnover
permanece "ativos do período" (definição congelada) e usa a população consolidada, não este Headcount.

## Listagem nominal de Colaboradores — coluna Data de Desligamento (2026-11-26)

Grid do People Analytics (`admin/partials/dashboard/resultado.php`) e CSV (`AdminController::exportarColaboradores`):
colunas `… | Admissão | Data de Desligamento | Situação | Tempo de Empresa | …`. Fonte única:
`colaboradores_metadados.demissao` (RHCONTRATOS.DATARESCISAO) do **próprio contrato** da linha, formatada em
`PeopleAnalyticsService::enriquecerListagemColaboradores()` (`data_desligamento`, DD/MM/AAAA). Sem data = "—" (nunca
inferida pela Situação nem substituída por hoje); readmissão é outro contrato/linha. Grid e CSV usam o mesmo registro
enriquecido. Sem schema novo.

**Divergência conhecida (diagnosticada, não alterada):** no contexto "Colaboradores ativos" a população é a
**vigência** (`clausulaSqlVigente`: demissão nula **ou >= hoje**), mas a Situação exibida vem da flag `ativo`, que a
sincronização grava como `DATARESCISAO IS NULL`. Contrato com rescisão lançada para hoje ou para o futuro (desligamento
programado) é contado como vigente e exibido como "Desligado" — agora com a data visível na nova coluna. Não é erro de
dado; é diferença entre os dois critérios. Decisão de rótulo pendente.

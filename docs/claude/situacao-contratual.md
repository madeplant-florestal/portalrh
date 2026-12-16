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
→ `TRANSFERIDO` (origem reconhecida por `MetadadosMovimentacaoService`: contínua OU recontratação interempresa — mesmo com `ativo=1`)
→ `DESLIGADO` (demissão efetiva) → `AUSENTE_NA_ORIGEM` → `ADMISSAO_FUTURA`.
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

## Limitações conhecidas (P0.3)
- **Cadeia A→B→C** (2+ órfãos por CPF): a classificação existente não reconhece o par; as origens ficam `AUSENTE_NA_ORIGEM` (ainda NÃO elegíveis). Indicadores históricos seguem afetados.
- `PeopleAnalyticsService::enriquecerListagemColaboradores()` ainda decide "Ativo" pela flag `ativo` (latente: a lista já exclui origens). Cadastro de colaboradores e contadores organizacionais seguem usando `ativo`.
- Denominador do turnover, headcount histórico e atribuição histórica de admissões por empresa/setor: fora do escopo (inalterados).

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
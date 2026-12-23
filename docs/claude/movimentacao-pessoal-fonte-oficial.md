# Movimentação de Pessoal — fonte oficial, confidencialidade e salário (P0-INT-A)

> Quando consultar: qualquer mudança em `MovimentacaoPessoal`, `MovimentacaoPessoalColaboradorService`, nas telas
> `/admin/movimentacoes-pessoal*` ou em permissões `movimentacao_pessoal.*`.

## 1. Regras (resumo)

- **Nada sintético.** A antiga rotina `seedReferenceData` (matrícula `MP######`, código `COL######`, salário 2500/piso do cargo, datas
  derivadas do id, avaliações "geradas automaticamente") **foi removida**. Abrir/listar a tela não grava nenhum dado cadastral.
  Dados fictícios só existem em fixtures de teste.
- **Fonte oficial = `colaboradores_metadados`** (contrato). A tabela local `colaboradores` é só extensão (FKs); é **materializada
  sob demanda**, dentro da transação de gravação (`ColaboradorExtensaoLocalService::obterOuCriar`). Setor/cargo locais são traduzidos
  por **código oficial** (`CatalogoMetadadosRepository::findByCodigo`) — nunca por id; sem correspondência = erro explícito.
- **O navegador não é fonte de verdade.** O POST envia só `colaborador_metadados_id`; `colaborador_id`, `setor_id`, `cargo_atual_id`,
  `matricula_snapshot`, `salario_atual_snapshot`, `percentual_aumento`, `aumento_mensal`, `impacto_anual` e tempos são **ignorados** e
  recalculados do contrato. Matrícula = `numero_contrato`; tempo de empresa = `admissao`; tempo no cargo = `data_inicio_cargo`.
- **Validação no servidor, revalidada na gravação** (`MovimentacaoPessoalColaboradorService::validar`, com `LOCK IN SHARE MODE`): escopo
  do ator, exclusão analítica, situação contratual `ATIVO` (convenção de nova operação). Recusa desligado, origem de transferência,
  ausente sem correspondência, inconclusivo e admissão futura — mesmo que a linha local diga `ativo = 1`. Aplica-se a rascunho,
  assinatura do gestor e (se houver vínculo oficial) aprovação do RH. Registros antigos sem `metadados_id` continuam consultáveis e
  aprováveis; snapshots históricos **nunca** são recalculados.
- **Sem carga integral no HTML.** O formulário não carrega colaboradores, salários, avaliações nem faixas salariais. Busca sob demanda:
  `GET /admin/movimentacoes-pessoal/colaboradores?q=` (até 50, sem salário/CPF) e detalhe individual
  `GET /admin/movimentacoes-pessoal/colaboradores/{metadadosId}` (autorizado por contrato). Erros inesperados são logados; a tela recebe
  mensagem genérica (sem SQL).

## 2. Origem dos dados e salário

| Dado | Origem oficial |
|---|---|
| Nome, matrícula, cargo, setor, empresa | `colaboradores_metadados` (`nome`, `numero_contrato`, `codigo_cargo`, `codigo_setor`, `codigo_empresa`) |
| Admissão / início no cargo | `admissao` / `data_inicio_cargo` (RHCONTRATOS.DATAULTALTCARGO) |
| **Salário atual** | `colaboradores_metadados.salario_atual` (RHCONTRATOS.SALARIOCONTRATUAL). **Único** valor aceito. |
| Avaliação | `avaliacoes_desempenho` (nativa, `status = 'concluido'`, por `metadados_id`) |

**Salário desconhecido** (ausente, vazio ou ≤ 0): nunca se usa piso do cargo, salário mínimo, valor local ou zero como substituto.
O snapshot é gravado como `0` (coluna `NOT NULL`; sentinela) e **sempre lido como "Salário não informado"** — a tela mostra o texto, nunca
`R$ 0,00`. Percentual/aumento/impacto ficam `NULL` (nenhum cálculo). **Rascunho é permitido**; a **assinatura do gestor é bloqueada para
`merito` e `promocao`** (dependem do impacto financeiro) com `MENSAGEM_SALARIO_NAO_INFORMADO`. `transferencia` e `alteracao_funcao` sem
novo salário não dependem do salário atual. **Não existe preenchimento salarial manual** (decisão pendente de aprovação do Fabio).
Melhoria opcional (precisa de aprovação + migration): tornar `salario_atual_snapshot` e `tempo_*_meses` nuláveis para trocar a sentinela
`0` por `NULL` e distinguir "0 meses" de "não informado".

## 3. Matriz de acesso

| Perfil | Listar/abrir | Criar/editar rascunho | Assinar (gestor) | Aprovar (RH) | Salário atual, %/aumento/impacto |
|---|---|---|---|---|---|
| Admin / supervisor / RH | tudo | qualquer contrato elegível | sim (solicitante ou supervisor) | **sim** (`signRh`, só role admin/rh) | **vê** (escopo global) |
| Gestor com permissão explícita e Setores Gerenciados | só as **próprias** solicitações **e** de contratos hoje nos seus Setores Gerenciados | só colaboradores dos seus setores (vários setores: união; outro setor recusado) | só se `movimentacao_pessoal.assinar` e for o solicitante | não | **nunca** (omitidos no model e na view; só o `novo_salario` que ele digita) |
| Gestor sem a permissão do módulo | nada (`Authorization::requirePermissao`) | nada | nada | não | — |
| Viewer (inclusive com `usuario_colaboradores.is_gestor = 1`) | **nada** (role fora do controller; `EscopoSetorial` vazio) | nada | nada | não | — |

`movimentacao_pessoal.{visualizar,criar,editar,assinar}` são **concedíveis** ao Gestor (`GESTOR_PERMITIDAS`) mas **fora do modelo
recomendado** (`GESTOR_FORA_DO_MODELO`) — nenhum Gestor novo nasce com acesso. Não há permissão salarial separada: o salário é decidido
pelo escopo global. Criar uma (`movimentacao_pessoal.ver_salario`) exige migration e aprovação.

## 4. Operações que dependem do salário

`merito` e `promocao`: cálculo de % de aumento, aumento mensal e impacto anual; assinatura do gestor. Demais tipos: não dependem.

## 5. Mecanismos sintéticos equivalentes

- `SolicitacaoVaga::seedReferenceData` — **REMOVIDO** (P0-INT-A, ajustes finais), junto com `bestMatchingColaborador`, `inferLeaderColaboradorId`,
  `estimateSalaryRange` e `isLeadershipTitle`. O model não cria mais centros de custo, competências, faixas salariais, vínculos cargo × benefício,
  vínculos `usuario_colaboradores` nem gestores automáticos, e não ativa/promove usuários. Nada existente é apagado ou alterado; benefícios por vaga
  seguem a regra anterior (`availableBenefitsForCargo`). Ausência de configuração vira **aviso a Admin/RH** no formulário ("Configuração pendente").
  Não há procedimento de carga institucional: nenhum dado legítimo dependia da semente (todo catálogo real já vem de cadastro/METADADOS).
  Teste: `integration_solicitacao_vaga_sem_semente.php`.
- `AvaliacaoDesempenho` legado (`colaborador_avaliacoes`): cadastro manual; não semeia (a semente era da Movimentação).

## 6. Identificação de dados sintéticos já gravados (para análise com o RH — nada é apagado)

Consulta de **leitura**: `database/diagnosticos/2026-12-23-movimentacao-dados-sinteticos.sql`. Critério (assinatura, nunca a nota isolada):

- **Avaliação local fictícia**: `colaborador_avaliacoes` com `resumo LIKE 'Registro inicial gerado automaticamente%'` **e**
  `titulo = 'Avaliação de desempenho mais recente'` **e** `periodo_referencia = 'Últimos 12 meses'`; reforço: todas no **mesmo
  `created_at`** (a semente só rodava com a tabela vazia, num único lote). Linhas com o texto parcial mas título/período alterados vão para
  revisão humana (A2). Avaliações sem o texto são manuais e devem ser preservadas (A3).
- **Colaborador local com dado sintético**: `matricula = CONCAT('MP', LPAD(id,6,'0'))`, `codigo` = matrícula ou `COL######`,
  `data_admissao = created_at − (12 + id mod 48) meses`, `data_inicio_cargo = admissao + (2 + id mod 12) meses`, `salario_atual` igual a
  2500,00 ou ao piso do cargo e divergente do oficial. Três assinaturas juntas = alta confiança (B4).
- **Movimentações** com snapshot de matrícula `MP######` ou salário 2500,00 (C1): preservadas; revisão caso a caso.

Os valores locais sintéticos ficaram **inertes** na Movimentação (que agora só lê o contrato oficial), mas continuam nas telas que leem
`colaboradores` diretamente (ex.: Colaboradores usa o espelho oficial quando há vínculo). Saneamento = decisão posterior, sem automação.

## 7. Valores desconhecidos = NULL (migration `2026-12-23-movimentacoes-pessoal-valores-desconhecidos-null`)

`salario_atual_snapshot`, `tempo_empresa_meses` e `tempo_cargo_meses` passam a aceitar NULL (`DEFAULT NULL`, tipos preservados). Desconhecido é gravado como
NULL e **nunca** convertido a 0; a tela mostra "Não informado"; registros históricos com 0 **não** são convertidos (0 mês é um valor legítimo). Salário NULL/0
legado = desconhecido para fins de bloqueio de mérito/promoção. Rollback protegido: **recusa** voltar a NOT NULL se existir qualquer NULL. Scripts de produção com
schema explícito `u172743873_portalrh`; conferências em `database/diagnosticos/2026-12-23-movimentacoes-null-*.sql`; cobertura da fonte oficial (só contagens)
em `2026-12-23-cobertura-salarial-oficial.sql`. Testado só em MySQL 8.4.3 (a migration usa INFORMATION_SCHEMA + PREPARE, compatíveis com MariaDB 12.3.4, não executada).

## 8. Aprovação, histórico e supervisor

- Registro pendente **sem vínculo oficial** continua consultável, mas `signRh` o recusa (e `signManager` exige o vínculo ao revalidar); decisão nova revalida identidade,
  situação contratual e escopo no cadastro oficial. Concluídas/snapshots nunca são recalculados.
- `is_supervisor` **não concede nada isoladamente**: vale apenas com a role `admin` (`MovimentacaoPessoalColaboradorService::supervisorEfetivo`/`escopoDoAtor` ignoram o flag;
  `userCanCreate/userCanEditRh` exigem admin para o flag valer; o controller usa o mesmo critério).
- Gestor pede mérito/promoção informando só o novo salário: o servidor guarda o salário oficial e calcula o %; o Gestor nunca recebe salário atual, %, aumento, impacto
  (detalhe, listagem, trilha, HTML/JSON), nem existe permissão salarial no módulo.
- Cache do `admin.js`: já é por arquivo (`Config::assetVersion` = mtime de `public/assets/admin.js`); nenhum versionamento global foi alterado. Teste: `unit_admin_js_cache_movimentacao.php`.

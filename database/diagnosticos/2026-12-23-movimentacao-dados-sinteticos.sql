-- P0-INT-A — Identificação (SOMENTE LEITURA) de dados SINTÉTICOS gerados pela antiga rotina MovimentacaoPessoal::seedReferenceData (removida).
-- Schema: u172743873_portalrh (MariaDB 12.3.4). Nada aqui altera dados; o saneamento (se houver) é decisão posterior, com o RH.
-- Sem nome, CPF, salário individual: só contagens e ids. Critério: ASSINATURA da rotina, NUNCA o valor isolado da nota.
--
-- Assinaturas da rotina (todas gravadas pelo mesmo UPDATE/INSERT, na primeira abertura do módulo):
--   matricula  = CONCAT('MP', LPAD(id, 6, '0'))            codigo = matricula | CONCAT('COL', LPAD(id, 6, '0'))
--   salario_atual = piso do cargo (cargo_faixas_salariais.salario_min) ou 2500.00
--   data_admissao = created_at − (12 + id MOD 48) meses    data_inicio_cargo = data_admissao + (2 + id MOD 12) meses
--   colaborador_avaliacoes: titulo 'Avaliação de desempenho mais recente', periodo 'Últimos 12 meses',
--                           resumo 'Registro inicial gerado automaticamente para suportar o fluxo de movimentação de pessoal.'

USE `u172743873_portalrh`;

-- A1. Avaliações locais fictícias — critério forte: texto fixo do resumo + título + período (a nota NÃO entra no critério).
SELECT 'A1 avaliacoes_sinteticas_forte' AS item, COUNT(*) AS total, MIN(created_at) AS primeira, MAX(created_at) AS ultima,
       COUNT(DISTINCT created_at) AS instantes_distintos
FROM colaborador_avaliacoes
WHERE resumo LIKE 'Registro inicial gerado automaticamente%'
  AND titulo = 'Avaliação de desempenho mais recente'
  AND periodo_referencia = 'Últimos 12 meses';

-- A2. Avaliações com o texto fixo mas título/período/resumo ALTERADOS depois (revisão humana: podem ter sido editadas pelo RH).
SELECT 'A2 avaliacoes_texto_parcial' AS item, COUNT(*) AS total
FROM colaborador_avaliacoes
WHERE resumo LIKE '%gerado automaticamente%'
  AND NOT (resumo LIKE 'Registro inicial gerado automaticamente%' AND titulo = 'Avaliação de desempenho mais recente' AND periodo_referencia = 'Últimos 12 meses');

-- A3. Avaliações locais que NÃO têm a assinatura (cadastro manual legítimo): devem ser preservadas.
SELECT 'A3 avaliacoes_locais_manuais' AS item, COUNT(*) AS total
FROM colaborador_avaliacoes
WHERE NOT (COALESCE(resumo, '') LIKE '%gerado automaticamente%');

-- A4. Evidência de lote: a semente grava todas as linhas no mesmo instante (mesmo created_at) e só roda com a tabela vazia.
SELECT 'A4 lotes_por_instante' AS item, created_at, COUNT(*) AS linhas
FROM colaborador_avaliacoes
WHERE resumo LIKE 'Registro inicial gerado automaticamente%'
GROUP BY created_at ORDER BY linhas DESC LIMIT 10;

-- B1. Matrícula/código sintéticos em colaboradores (padrão MP###### / COL######).
SELECT 'B1 matricula_MP' AS item, COUNT(*) AS total FROM colaboradores WHERE matricula REGEXP '^MP[0-9]{6}$';
SELECT 'B1 codigo_COL' AS item, COUNT(*) AS total FROM colaboradores WHERE codigo REGEXP '^COL[0-9]{6}$';
SELECT 'B1 matricula_MP_com_id_coerente' AS item, COUNT(*) AS total
FROM colaboradores WHERE matricula = CONCAT('MP', LPAD(id, 6, '0'));

-- B2. Datas com a assinatura da fórmula (admissão e início no cargo derivados do id). Candidatos, não prova: exigir também B1 ou salário 2500.
SELECT 'B2 datas_formula' AS item, COUNT(*) AS total
FROM colaboradores
WHERE data_admissao IS NOT NULL AND data_inicio_cargo IS NOT NULL
  AND data_admissao = DATE_SUB(DATE(created_at), INTERVAL (12 + (id % 48)) MONTH)
  AND data_inicio_cargo = DATE_ADD(data_admissao, INTERVAL (2 + (id % 12)) MONTH);

-- B3. Salário local igual ao substituto da rotina (2500.00 ou piso do cargo) e DIVERGENTE do salário oficial (METADADOS).
SELECT 'B3 salario_2500_local' AS item, COUNT(*) AS total FROM colaboradores WHERE salario_atual = 2500.00;
SELECT 'B3 salario_local_igual_piso_cargo' AS item, COUNT(DISTINCT c.id) AS total
FROM colaboradores c JOIN cargo_faixas_salariais fs ON fs.cargo_id = c.cargo_id AND fs.ativo = 1 AND fs.salario_min = c.salario_atual;
SELECT 'B3 local_divergente_do_oficial' AS item, COUNT(*) AS total
FROM colaboradores c JOIN colaboradores_metadados cm ON cm.id = c.metadados_id
WHERE c.salario_atual IS NOT NULL AND (cm.salario_atual IS NULL OR ABS(c.salario_atual - cm.salario_atual) > 0.005);

-- B4. Colaboradores com AS TRÊS assinaturas (matrícula MP, código derivado e datas da fórmula): alta confiança de dado sintético.
SELECT 'B4 tres_assinaturas' AS item, COUNT(*) AS total
FROM colaboradores
WHERE matricula = CONCAT('MP', LPAD(id, 6, '0'))
  AND (codigo = matricula OR codigo = CONCAT('COL', LPAD(id, 6, '0')))
  AND data_admissao = DATE_SUB(DATE(created_at), INTERVAL (12 + (id % 48)) MONTH);

-- C1. Movimentações pessoais que gravaram snapshot a partir de dado local possivelmente sintético (matrícula MP / salário 2500 / piso).
-- NÃO são recalculadas (snapshot histórico preservado); servem para o RH revisar caso a caso.
SELECT 'C1 movimentacoes_com_snapshot_suspeito' AS item, COUNT(*) AS total
FROM movimentacoes_pessoal mp
WHERE mp.matricula_snapshot REGEXP '^MP[0-9]{6}$' OR mp.salario_atual_snapshot = 2500.00;
SELECT 'C1 movimentacoes_por_status' AS item, status_fluxo, COUNT(*) AS total
FROM movimentacoes_pessoal
WHERE matricula_snapshot REGEXP '^MP[0-9]{6}$' OR salario_atual_snapshot = 2500.00
GROUP BY status_fluxo;

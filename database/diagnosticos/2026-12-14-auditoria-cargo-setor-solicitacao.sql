-- Auditoria SOMENTE LEITURA — matriz Cargo x Setor da Solicitação de Vaga (P0 2026-12-14).
-- Só SELECT. Nenhuma consulta altera dados nem lê dados pessoais (de `colaboradores` sai apenas contagem).
--   cargo_setores_metadados = espelho do METADADOS (libera sempre)
--   cargo_setores           = vínculos do Portal: planilha/rotina antiga + telas do RH. Só libera quando APROVADO.
-- PARTE A roda antes ou depois da migration 2026-12-14-cargo-setores-autorizacao; a PARTE B só depois.

USE u172743873_portalrh;

-- ============================ PARTE A ============================

-- A1) Totais.
SELECT (SELECT COUNT(*) FROM cargo_setores) AS vinculos_portal,
       (SELECT COUNT(*) FROM cargo_setores_metadados) AS vinculos_oficiais;

-- A2) Por setor: de onde vêm os vínculos e quantos exigem decisão do RH.
--     `iguais_a_colaboradores_legado` alto indica origem na rotina automática que copiava a tabela `colaboradores` (desativada agora).
SELECT s.id AS setor_id, s.nome AS setor, s.codigo_setor,
       EXISTS (SELECT 1 FROM usuario_setores_gerenciados g WHERE g.setor_id = s.id) AS tem_gestor,
       COUNT(*) AS vinculos_portal,
       SUM(EXISTS (SELECT 1 FROM cargo_setores_metadados m WHERE m.cargo_id = cs.cargo_id AND m.setor_id = cs.setor_id)) AS tambem_oficiais,
       SUM(EXISTS (SELECT 1 FROM colaboradores k WHERE k.cargo_id = cs.cargo_id AND k.setor_id = cs.setor_id)) AS iguais_a_colaboradores_legado,
       SUM(c.ativo = 1 AND c.codigo_cargo IS NOT NULL AND c.codigo_cargo <> ''
           AND NOT EXISTS (SELECT 1 FROM cargo_setores_metadados m WHERE m.cargo_id = cs.cargo_id AND m.setor_id = cs.setor_id)) AS exigem_decisao
FROM cargo_setores cs
JOIN cargos c ON c.id = cs.cargo_id
JOIN setores s ON s.id = cs.setor_id
GROUP BY s.id, s.nome, s.codigo_setor
ORDER BY tem_gestor DESC, exigem_decisao DESC, s.nome;

-- A3) Lista que o RH precisa revisar, nos setores com Gestor (cargo oficial ativo, sem vínculo oficial).
SELECT s.id AS setor_id, s.nome AS setor, c.id AS cargo_id, c.codigo_cargo, c.nome AS cargo, cs.created_at AS vinculado_em,
       EXISTS (SELECT 1 FROM colaboradores k WHERE k.cargo_id = cs.cargo_id AND k.setor_id = cs.setor_id) AS igual_a_colaborador_legado
FROM cargo_setores cs
JOIN cargos c ON c.id = cs.cargo_id AND c.ativo = 1 AND c.codigo_cargo IS NOT NULL AND c.codigo_cargo <> ''
JOIN setores s ON s.id = cs.setor_id
WHERE EXISTS (SELECT 1 FROM usuario_setores_gerenciados g WHERE g.setor_id = s.id)
  AND NOT EXISTS (SELECT 1 FROM cargo_setores_metadados m WHERE m.cargo_id = cs.cargo_id AND m.setor_id = cs.setor_id)
ORDER BY s.nome, c.nome;

-- A4) Caso MANUTENÇÃO: identidade dos setores (código oficial ou legado?) e origem de cada vínculo do cargo.
SELECT id, codigo_setor, nome, descricao_oficial, ativo, origem_metadados
FROM setores
WHERE nome LIKE '%MANUTEN%' OR descricao_oficial LIKE '%MANUTEN%';

SELECT c.id AS cargo_id, c.codigo_cargo, c.nome AS cargo, c.ativo, s.id AS setor_id, s.nome AS setor,
       MAX(v.origem = 'portal') AS cadastro_portal, MAX(v.origem = 'metadados') AS oficial
FROM (SELECT cargo_id, setor_id, 'portal' AS origem FROM cargo_setores
      UNION ALL SELECT cargo_id, setor_id, 'metadados' FROM cargo_setores_metadados) v
JOIN cargos c ON c.id = v.cargo_id
JOIN setores s ON s.id = v.setor_id
WHERE c.nome LIKE '%SUPERVISOR%MANUTEN%'
GROUP BY c.id, c.codigo_cargo, c.nome, c.ativo, s.id, s.nome
ORDER BY c.nome, s.nome;

-- A5) Vínculos oficiais (METADADOS) por setor com Gestor.
SELECT s.id AS setor_id, s.nome AS setor, COUNT(*) AS cargos_oficiais
FROM cargo_setores_metadados m
JOIN cargos c ON c.id = m.cargo_id AND c.ativo = 1
JOIN setores s ON s.id = m.setor_id
WHERE EXISTS (SELECT 1 FROM usuario_setores_gerenciados g WHERE g.setor_id = s.id)
GROUP BY s.id, s.nome
ORDER BY s.nome;

-- ============================ PARTE B (depois da migration) ============================

-- B1) Situação dos vínculos do Portal por setor. Logo após a migration tudo deve estar pendente/legado.
SELECT s.nome AS setor, cs.status, cs.origem, COUNT(*) AS vinculos
FROM cargo_setores cs
JOIN setores s ON s.id = cs.setor_id
GROUP BY s.nome, cs.status, cs.origem
ORDER BY s.nome, cs.status;

-- B2) O que está liberado por decisão do RH.
SELECT s.nome AS setor, c.codigo_cargo, c.nome AS cargo, cs.origem, cs.decidido_em, cs.decidido_por_usuario_id
FROM cargo_setores cs
JOIN cargos c ON c.id = cs.cargo_id
JOIN setores s ON s.id = cs.setor_id
WHERE cs.status = 'aprovado'
ORDER BY s.nome, c.nome;

-- B3) Histórico das decisões.
SELECT h.criado_em, h.acao, h.status_anterior, h.status_novo, h.usuario_id, s.nome AS setor, c.nome AS cargo, h.justificativa
FROM cargo_setores_historico h
LEFT JOIN cargos c ON c.id = h.cargo_id
LEFT JOIN setores s ON s.id = h.setor_id
ORDER BY h.id DESC
LIMIT 200;

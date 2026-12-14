-- Auditoria SOMENTE LEITURA — cargo vinculado ao Setor não aparece na Solicitação de Vaga (P0 2026-12-14).
-- Executar no phpMyAdmin com o banco do Portal selecionado. Nenhuma consulta altera dados nem lê dados pessoais.
--   cargo_setores_metadados = espelho do METADADOS (era a ÚNICA origem lida pela solicitação)
--   cargo_setores           = vínculos do cadastro de Cargos/Setores (passa a ser lida também, só para cargo oficial)

-- 1) O cargo do caso real: está ativo e é oficial (tem código)?
SELECT id, codigo_cargo, nome, descricao_oficial, ativo, origem_metadados
FROM cargos
WHERE nome LIKE '%SUPERVISOR%MANUTEN%' OR descricao_oficial LIKE '%SUPERVISOR%MANUTEN%';

-- 2) Setores de manutenção (atenção a homônimos: conferir id e código).
SELECT id, codigo_setor, nome, descricao_oficial, ativo, origem_metadados
FROM setores
WHERE nome LIKE '%MANUTEN%' OR descricao_oficial LIKE '%MANUTEN%';

-- 3) PROVA DA CAUSA: em qual das duas origens está cada vínculo do cargo.
--    Esperado antes da correção: MANUTENÇÃO com cadastro_portal = 1 e metadados = 0.
SELECT c.id AS cargo_id, c.nome AS cargo, s.id AS setor_id, s.nome AS setor,
       MAX(v.origem = 'portal') AS cadastro_portal, MAX(v.origem = 'metadados') AS metadados
FROM (SELECT cargo_id, setor_id, 'portal' AS origem FROM cargo_setores
      UNION ALL SELECT cargo_id, setor_id, 'metadados' FROM cargo_setores_metadados) v
JOIN cargos c ON c.id = v.cargo_id
JOIN setores s ON s.id = v.setor_id
WHERE c.nome LIKE '%SUPERVISOR%MANUTEN%'
GROUP BY c.id, c.nome, s.id, s.nome
ORDER BY c.nome, s.nome;

-- 4) REVISAR ANTES DE PUBLICAR: cargos que PASSAM A APARECER (vínculo só no cadastro do Portal, cargo oficial ativo),
--    nos setores que têm Gestor. Se algum vínculo estiver errado, desvincular pela tela de Cargos (decisão do RH).
SELECT s.id AS setor_id, s.nome AS setor, c.id AS cargo_id, c.codigo_cargo, c.nome AS cargo, cs.created_at AS vinculado_em
FROM cargo_setores cs
JOIN cargos c ON c.id = cs.cargo_id AND c.ativo = 1 AND c.codigo_cargo IS NOT NULL AND c.codigo_cargo <> ''
JOIN setores s ON s.id = cs.setor_id
WHERE EXISTS (SELECT 1 FROM usuario_setores_gerenciados g WHERE g.setor_id = s.id)
  AND NOT EXISTS (SELECT 1 FROM cargo_setores_metadados m WHERE m.cargo_id = cs.cargo_id AND m.setor_id = cs.setor_id)
ORDER BY s.nome, c.nome;

-- 5) Vínculos do cadastro que continuam FORA da solicitação (cargo inativo ou sem código oficial).
--    Se um deles deveria aparecer, o cargo precisa existir no catálogo oficial (METADADOS) e ser vinculado a ele.
SELECT s.nome AS setor, c.id AS cargo_id, c.codigo_cargo, c.nome AS cargo, c.ativo
FROM cargo_setores cs
JOIN cargos c ON c.id = cs.cargo_id
JOIN setores s ON s.id = cs.setor_id
WHERE (c.ativo = 0 OR c.codigo_cargo IS NULL OR c.codigo_cargo = '')
  AND EXISTS (SELECT 1 FROM usuario_setores_gerenciados g WHERE g.setor_id = s.id)
ORDER BY s.nome, c.nome;

-- 6) Volume geral por origem (contexto).
SELECT (SELECT COUNT(*) FROM cargo_setores) AS vinculos_portal,
       (SELECT COUNT(*) FROM cargo_setores_metadados) AS vinculos_metadados;

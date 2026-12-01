<?php

/**
 * Limpeza de teste (2026-12): desde a Etapa E, `UsuarioSetoresGerenciadosService::definirSetoresGerenciados()` audita toda
 * alteração em `auditoria_usuarios`. Os testes que definem Setores gerenciados para usuários TEMPORÁRIOS chamam esta função
 * no `finally`, ANTES de excluir esses usuários — senão as linhas sintéticas ficariam órfãs (a FK é ON DELETE SET NULL).
 *
 * Remove SOMENTE as três ações de Setores gerenciados que referenciam os ids informados (como ator OU alvo). Nunca toca em
 * outras ações nem em ids que o teste não criou; a auditoria em si continua ativa durante o teste.
 *
 * @param int[] $usuarioIdsTemporarios ids criados pelo próprio teste
 */
function limparAuditoriaSetoresGerenciadosDeTeste(PDO $pdo, array $usuarioIdsTemporarios): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $usuarioIdsTemporarios), static fn (int $id): bool => $id > 0)));
    if ($ids === []) {
        return;
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $pdo->prepare(
        "DELETE FROM auditoria_usuarios
         WHERE action IN ('setores_gerenciados_update', 'setores_gerenciados_update_falha', 'blocked_setores_gerenciados_update')
           AND (target_usuario_id IN ($ph) OR actor_usuario_id IN ($ph))"
    )->execute(array_merge($ids, $ids));
}

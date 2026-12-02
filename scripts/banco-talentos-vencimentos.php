<?php
require __DIR__ . '/../app/core/bootstrap.php';

/**
 * Banco de Talentos (BT-01) — rotina de vencimento: inativa cadastros vencidos e emite os avisos configurados (padrão 30 e 7 dias antes).
 * Idempotente (pode rodar todo dia). Um aviso só conta como ENVIADO se o Mailer aceitou a mensagem; com `mail.enabled = false` nada é
 * registrado nem apresentado como enviado (o resultado mostra "avisos_nao_enviados"). Não apaga nada.
 * Uso: php scripts/banco-talentos-vencimentos.php [--simular]   (--simular só conta o que seria feito, sem gravar)
 */
if (!BancoTalentosRepository::disponivel()) {
    fwrite(STDERR, "Tabelas do Banco de Talentos ausentes (migration 2026-12-03-banco-talentos.sql não aplicada).\n");
    exit(2);
}
$service = new BancoTalentosService();
if (in_array('--simular', $argv, true)) {
    $repo = $service->repositorio();
    $agora = new DateTimeImmutable('now');
    echo json_encode([
        'modo' => 'simulacao', 'vencidos_a_inativar' => count($repo->ativosVencidos($agora)),
        'a_vencer_na_maior_janela' => count($repo->ativosAVencer($agora, max(BancoTalentosService::configuracao()['avisos_dias']))),
    ], JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}
echo json_encode($service->processarVencimentos(), JSON_UNESCAPED_UNICODE) . "\n";

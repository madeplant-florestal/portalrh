<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/core/bootstrap.php';

/**
 * P0-INT-A — SolicitacaoVaga não semeia mais dados de referência (faixas salariais estimadas, centros de custo inventados, vínculo por similaridade
 * de nome, gestor atribuído automaticamente, ativação de vínculos de usuário, competências/vínculos cargo×benefício). Ausência de configuração vira
 * AVISO ao Admin/RH. Benefícios por vaga continuam como antes.
 */
$falhas = 0;
$check = static function (bool $c, string $m) use (&$falhas): void {
    echo ($c ? '  [ok] ' : '  [FALHOU] ') . $m . "\n";
    if (!$c) {
        $falhas++;
    }
};
$pdo = Database::conn();
$fonte = (string)file_get_contents(__DIR__ . '/../../app/models/SolicitacaoVaga.php');

foreach (['seedReferenceData', 'bestMatchingColaborador', 'inferLeaderColaboradorId', 'estimateSalaryRange', 'isLeadershipTitle'] as $morto) {
    $check(!str_contains($fonte, $morto), "(1) {$morto} não existe mais no model");
}
$check(!preg_match('/INSERT\s+(IGNORE\s+)?INTO\s+(centros_custo|cargo_faixas_salariais|cargo_beneficios|competencias|cargo_setores|usuario_colaboradores|jornadas_trabalho|beneficios)\b/i', $fonte)
    && !preg_match('/UPDATE\s+usuario_colaboradores\b/i', $fonte), '(1) nenhum INSERT/UPDATE automático em tabelas de referência nem em vínculos de usuário');

$tabelas = ['centros_custo', 'cargo_faixas_salariais', 'cargo_beneficios', 'competencias', 'cargo_setores', 'usuario_colaboradores', 'jornadas_trabalho', 'beneficios', 'solicitacoes_vaga'];
$foto = static function () use ($pdo, $tabelas): array {
    $o = [];
    foreach ($tabelas as $t) {
        $o[$t] = [(int)$pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn(), (string)$pdo->query("CHECKSUM TABLE {$t}")->fetch(PDO::FETCH_NUM)[1]];
    }
    return $o;
};
$antes = $foto();
$rhId = (int)$pdo->query("SELECT id FROM usuarios WHERE role IN ('admin','rh') ORDER BY id LIMIT 1")->fetchColumn();
for ($i = 0; $i < 3; $i++) {
    SolicitacaoVaga::ensureSchema();
    SolicitacaoVaga::formDependencies($rhId ?: null);
}
$check($antes === $foto(), '(2) acessos repetidos (ensureSchema + formulário): nenhuma tabela de referência/vínculo ganha ou perde registros');

$av = new ReflectionMethod(SolicitacaoVaga::class, 'avisosDeConfiguracao');
$av->setAccessible(true);
$check($av->invoke(null, $pdo, 'gestor') === [] && $av->invoke(null, $pdo, 'viewer') === [], '(3) avisos de configuração não aparecem para Gestor/Viewer');
$avAdmin = $av->invoke(null, $pdo, 'admin');
$semCentros = (int)$pdo->query('SELECT COUNT(*) FROM centros_custo WHERE ativo = 1')->fetchColumn() === 0;
$semGestor = (int)$pdo->query('SELECT COUNT(*) FROM usuario_colaboradores WHERE ativo = 1 AND is_gestor = 1')->fetchColumn() === 0;
$temAvisoCentro = count(array_filter($avAdmin, static fn($a) => str_contains($a, 'centro de custo'))) > 0;
$temAvisoGestor = count(array_filter($avAdmin, static fn($a) => str_contains($a, 'gestor vinculado'))) > 0;
$check($semCentros === $temAvisoCentro && $semGestor === $temAvisoGestor, '(3) Admin/RH recebem aviso claro exatamente quando falta centro de custo ou gestor vinculado (nada é criado para "resolver")');
$view = (string)file_get_contents(__DIR__ . '/../../app/views/admin/solicitacoes_vaga/form.php');
$check(str_contains($view, 'avisosConfiguracao') && str_contains($view, 'Configuração pendente'), '(3) o formulário exibe o aviso ao Admin/RH');

// benefícios por vaga: sem vínculo cargo×benefício, a regra existente (todos os ativos) continua valendo
$check(str_contains($fonte, 'availableBenefitsForCargo'), '(4) regra de benefícios por vaga (availableBenefitsForCargo) preservada');
if ($falhas > 0) {
    exit(1);
}
echo "\nOK — SolicitacaoVaga sem semente automática (P0-INT-A).\n";

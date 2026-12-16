<?php

/**
 * Unitário (sem banco) — precedência de ContratoSituacaoService::situacao() (P0.1, 2026-12-16).
 * A integração com banco isolado está em integration_contrato_situacao_operacional.php.
 */

require __DIR__ . '/../../app/core/bootstrap.php';

$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};

$hoje = new DateTimeImmutable('2026-12-16');
$origens = ['ORIGEM-1' => true];
$s = static fn(array $c, bool $ultimoDia = true, array $o = []): string => ContratoSituacaoService::situacao($c, $hoje, $o, $ultimoDia);

$check($s(['admissao' => '2025-01-01']) === 'ATIVO', 'Sem demissão: ATIVO');
$check($s(['admissao' => '2025-01-01', 'demissao' => '2026-12-17']) === 'ATIVO', 'Demissão futura: ATIVO');
$check($s(['admissao' => '2025-01-01', 'demissao' => '2026-12-15']) === 'DESLIGADO', 'Demissão passada: DESLIGADO');
$check($s(['admissao' => '2025-01-01', 'demissao' => '2026-12-16']) === 'ATIVO', 'Dia da demissão: ATIVO (último dia de vigência — convenção do Portal)');
$check($s(['admissao' => '2025-01-01', 'demissao' => '2026-12-16'], false) === 'DESLIGADO', 'Dia da demissão em fluxo de nova operação (ultimoDiaVigente=false): DESLIGADO');
$check($s(['admissao' => '2026-12-17']) === 'ADMISSAO_FUTURA', 'Admissão futura: ADMISSAO_FUTURA');
$check($s(['admissao' => '2026-12-16']) === 'ATIVO', 'Admissão hoje: ATIVO');
$check($s(['admissao' => null]) === 'INCONCLUSIVO' && $s(['admissao' => '0000-00-00']) === 'INCONCLUSIVO', 'Sem admissão válida: INCONCLUSIVO');
$check($s(['admissao' => '2026-05-01', 'demissao' => '2026-04-01']) === 'INCONCLUSIVO', 'Demissão anterior à admissão: INCONCLUSIVO');
$check($s(['admissao' => '2025-01-01', 'ausente_na_origem' => 1]) === 'AUSENTE_NA_ORIGEM', 'Ausente sem correspondente reconhecido: AUSENTE_NA_ORIGEM (nunca TRANSFERIDO por suposição)');
$check($s(['identificador' => 'ORIGEM-1', 'admissao' => '2025-01-01', 'ausente_na_origem' => 1, 'ativo' => 1], true, $origens) === 'TRANSFERIDO', 'Origem reconhecida (ausente, ativo=1 preservado): TRANSFERIDO');
$check($s(['identificador' => 'ORIGEM-1', 'admissao' => '2025-01-01', 'demissao' => '2025-06-01'], true, $origens) === 'TRANSFERIDO', 'Origem de recontratação interempresa (demissão real): TRANSFERIDO — mesma rotulagem do People Analytics');
$check($s(['identificador' => 'OUTRO', 'admissao' => '2025-01-01', 'demissao' => '2025-06-01'], true, $origens) === 'DESLIGADO', 'Destino/outro contrato segue a PRÓPRIA situação (DESLIGADO)');
$check($s(['identificador' => 'ORIGEM-1', 'admissao' => '2025-01-01', 'demissao' => '2026-12-20'], true, $origens) === 'ATIVO', 'Origem com demissão FUTURA ainda é vigente hoje: ATIVO (equivale ao predicado SQL)');
$check($s(['admissao' => '2025-01-01', 'ausente_na_origem' => 1, 'demissao' => '2025-02-01']) === 'DESLIGADO', 'Ausente com demissão efetiva: DESLIGADO (fato oficial; a presença é outro conceito)');
$check($s(['admissao' => '2026-12-17', 'ausente_na_origem' => 1]) === 'AUSENTE_NA_ORIGEM', 'Ausente com admissão futura: AUSENTE_NA_ORIGEM');
$check(ContratoSituacaoService::mensagem('TRANSFERIDO') !== ContratoSituacaoService::mensagem('DESLIGADO') && ContratoSituacaoService::mensagem(null) === 'Contrato não encontrado.', 'Mensagens distintas por situação; inexistente = "Contrato não encontrado."');

[$sql, $params] = ContratoSituacaoService::clausulaSqlOperacional('cm', $hoje, false);
$check(substr_count($sql, '?') === count($params) && str_contains($sql, 'cm.ausente_na_origem = 0') && str_contains($sql, 'cm.demissao > ?'), 'Predicado SQL: placeholders conferem e reaproveitam a vigência única (ausente_na_origem = 0)');
try {
    ContratoSituacaoService::clausulaSqlOperacional('cm; DROP', $hoje);
    $check(false, 'Alias inválido deve ser recusado');
} catch (InvalidArgumentException) {
    $check(true, 'Alias SQL inválido é recusado (sem injeção)');
}

if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nCONTRATO_SITUACAO_UNIT_OK\n";

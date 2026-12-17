<?php

/**
 * Lista de vínculos Cargo x Setor das telas de edição de Setor (linhas = cargos) e de Cargo (linhas = setores), com origem, situação,
 * ações do RH/Admin e histórico. A regra de elegibilidade exibida é a mesma de CargoSetorMetadadosRepository::sqlElegivel().
 *
 * @param array  $vinculos  linhas de CargoSetorRepository::listarCargosPorSetor()/listarSetoresPorCargo()
 * @param string $urlBase   '/admin/setores/{id}/cargos' ou '/admin/cargos/{id}/setores' (já com o base path)
 * @param string $campo     'cargo_ids' ou 'setor_ids'
 * @param bool   $cargoAtivo na tela do Cargo: o próprio cargo está ativo? (na tela do Setor usa cada linha). A autorização do RH vale
 *                          com ou sem código oficial; $cargoOficial só diferencia a origem do cadastro ("Cadastro local").
 */
if (!function_exists('ui_vinculos_cargo_setor')) {
    function ui_vinculos_cargo_setor(array $vinculos, string $urlBase, string $campo, string $csrf, ?bool $cargoAtivo = null, ?bool $cargoOficial = null): string
    {
        $porSetor = $cargoAtivo === null;
        $disponivel = CargoSetorRepository::autorizacaoDisponivel();
        $rotulos = [
            'pendente' => ['Pendente de revisão', 'border-warning/30 bg-warning/10 text-warning'],
            'aprovado' => ['Autorizado pelo RH', 'border-success/30 bg-success/10 text-success'],
            'rejeitado' => ['Rejeitado', 'border-danger/30 bg-danger/10 text-danger'],
            'revogado' => ['Revogado', 'border-danger/30 bg-danger/10 text-danger'],
        ];
        $ordem = ['pendente' => 0, 'aprovado' => 1, '' => 1, 'rejeitado' => 2, 'revogado' => 2];
        usort($vinculos, static fn(array $a, array $b): int => [$ordem[(string)$a['status']] ?? 1, $a['nome']] <=> [$ordem[(string)$b['status']] ?? 1, $b['nome']]);

        $selo = static fn(string $texto, string $classe): string =>
            '<span class="rounded-full border px-2 py-0.5 text-xs font-semibold ' . $classe . '">' . Security::e($texto) . '</span>';
        $token = '<input type="hidden" name="csrf" value="' . Security::e($csrf) . '">';
        $loteId = 'aprovar-lote-' . $campo;
        $linhas = '';
        $pendentes = 0;
        $liberados = 0;

        foreach ($vinculos as $v) {
            $id = (int)$v['id'];
            $status = (string)($v['status'] ?? '');
            $noMetadados = (int)$v['no_metadados'] === 1;
            $ativo = $porSetor ? (int)$v['ativo'] === 1 : (bool)$cargoAtivo;
            $oficial = $porSetor ? trim((string)($v['codigo'] ?? '')) !== '' : (bool)$cargoOficial;
            // Tela do Cargo: a linha é um Setor — setor inativo não libera. Tela do Setor: a linha é o Cargo (já em $ativo).
            $linhaAtiva = $porSetor ? true : (int)($v['ativo'] ?? 1) === 1;
            $liberado = $ativo && $linhaAtiva && ($noMetadados || $status === 'aprovado');
            $liberados += (int)$liberado;

            $selos = $noMetadados ? $selo('Oficial (METADADOS)', 'border-border bg-surface-secondary text-text-secondary') : '';
            if (isset($rotulos[$status])) {
                $selos .= $selo($rotulos[$status][0], $rotulos[$status][1]);
            }

            $avisos = [];
            if (!$ativo) {
                $avisos[] = 'Cargo inativo: não aparece na solicitação.';
            } elseif (!$linhaAtiva) {
                $avisos[] = 'Setor inativo: o cargo não aparece na solicitação.';
            } elseif ($status === 'aprovado' && !$noMetadados) {
                $avisos[] = 'Disponível para solicitações de vaga neste setor.';
            }
            if ($porSetor && !$oficial) {
                $avisos[] = 'Cadastro local: este cargo ainda não possui código oficial do METADADOS.';
            }
            if ($status !== '') {
                $avisos[] = ($v['origem'] === 'manual' ? 'Criado pela tela.' : 'Origem legada (importação ou rotina antiga).')
                    . (!empty($v['decidido_em']) ? ' Decisão de ' . ($v['decidido_por'] ?: 'usuário removido') . ' em ' . DateHelper::formatLocal((string)$v['decidido_em']) . '.' : '');
            }

            $acoes = '';
            $marcar = '';
            if ($disponivel && $status !== '') {
                if ($status !== 'aprovado') {
                    $acoes .= '<form method="post" action="' . Security::e($urlBase . '/vincular') . '" data-confirm-message="Autorizar este cargo para o setor na Solicitação de Vaga?">' . $token
                        . '<input type="hidden" name="' . $campo . '[]" value="' . $id . '">'
                        . '<button type="submit" class="' . ui_btn('secundario') . '">Aprovar</button></form>';
                }
                if ($status === 'aprovado' || $status === 'pendente') {
                    $verbo = $status === 'aprovado' ? 'Revogar' : 'Rejeitar';
                    $acoes .= '<form method="post" action="' . Security::e($urlBase . '/' . $id . '/desvincular') . '" class="flex flex-wrap items-center gap-2" data-confirm-message="' . $verbo . ' este vínculo?">' . $token
                        . '<input type="text" name="justificativa" maxlength="255" placeholder="Justificativa (opcional)" aria-label="Justificativa" class="rounded-ds-md border border-border px-3 py-2 text-sm">'
                        . '<button type="submit" class="inline-flex items-center justify-center rounded-ds-md border border-danger/30 bg-surface px-4 py-2 text-sm font-semibold text-danger hover:bg-danger/10">' . $verbo . '</button></form>';
                }
                if ($status === 'pendente') {
                    $pendentes++;
                    $marcar = '<input type="checkbox" name="' . $campo . '[]" value="' . $id . '" form="' . $loteId . '" aria-label="Selecionar ' . Security::e($v['nome']) . '" class="mt-1 h-4 w-4 rounded border-border">';
                }
            }

            $linhas .= '<div class="rounded-ds-md border border-border p-4" data-vinculo="' . $id . '" data-vinculo-status="' . Security::e($status ?: 'oficial') . '">'
                . '<div class="flex items-start gap-3">' . $marcar . '<div class="min-w-0 flex-1">'
                . '<div class="font-semibold text-text-primary">' . Security::e($v['nome']) . '</div>'
                . '<div class="mt-1 flex flex-wrap gap-2">' . $selos . '</div>'
                . ($avisos !== [] ? '<div class="mt-1 text-xs text-text-secondary">' . Security::e(implode(' ', $avisos)) . '</div>' : '')
                . ($acoes !== '' ? '<div class="mt-3 flex flex-wrap items-center gap-2">' . $acoes . '</div>' : '')
                . '</div></div></div>';
        }

        $resumo = $liberados . ' liberado(s) na solicitação' . ($pendentes > 0 ? ' · ' . $pendentes . ' pendente(s)' : '');
        $html = '<p class="mt-3 text-sm font-semibold text-text-primary" data-vinculo-resumo>' . Security::e($resumo) . '</p>';
        if (!$porSetor && !$cargoOficial) {
            $html .= '<p class="mt-1 text-xs text-text-secondary" data-cadastro-local>Cadastro local: este cargo ainda não possui código oficial do METADADOS. As autorizações abaixo valem normalmente para as solicitações de vaga.</p>';
        }
        if (!$disponivel) {
            $html .= '<p class="mt-2 text-sm text-warning">Aplique a migration 2026-12-14-cargo-setores-autorizacao para revisar os vínculos.</p>';
        }
        if ($pendentes > 0) {
            $html .= '<form id="' . $loteId . '" method="post" action="' . Security::e($urlBase . '/vincular') . '" class="mt-3" data-confirm-message="Aprovar todos os vínculos selecionados?">' . $token
                . '<p class="mb-2 text-xs text-text-secondary">Pendentes não aparecem na Solicitação de Vaga até serem aprovados. Marque só os corretos.</p>'
                . '<button type="submit" class="' . ui_btn('primario') . '">Aprovar selecionados</button></form>';
        }
        if ($linhas === '') {
            $linhas = '<div class="rounded-ds-md border border-dashed border-border bg-background px-4 py-5 text-sm text-text-secondary">Nenhum vínculo até o momento.</div>';
        }

        return $html . '<div class="mt-4 space-y-3">' . $linhas . '</div>';
    }

    function ui_historico_cargo_setor(array $historico, string $chaveNome): string
    {
        if ($historico === []) {
            return '';
        }
        $acoes = ['vincular' => 'vinculou', 'aprovar' => 'aprovou', 'rejeitar' => 'rejeitou', 'revogar' => 'revogou'];
        $itens = '';
        foreach ($historico as $h) {
            $itens .= '<li>' . Security::e(
                DateHelper::formatLocal((string)$h['criado_em']) . ' — ' . ($h['usuario_nome'] ?: 'usuário removido') . ' '
                . ($acoes[$h['acao']] ?? $h['acao']) . ' ' . ($h[$chaveNome] ?: 'registro removido')
                . ' (' . ($h['status_anterior'] ?: 'novo') . ' → ' . $h['status_novo'] . ')'
                . (!empty($h['justificativa']) ? ': ' . $h['justificativa'] : '')
            ) . '</li>';
        }

        return '<details class="rounded-ds-lg bg-surface p-6 shadow-sm ring-1 ring-border"><summary class="cursor-pointer text-sm font-semibold text-text-primary">Histórico de decisões</summary>'
            . '<ul class="mt-3 space-y-2 text-sm text-text-secondary">' . $itens . '</ul></details>';
    }
}

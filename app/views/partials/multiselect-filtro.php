<?php

if (!function_exists('ui_multiselect_filtro')) {
    /**
     * Filtro de MÚLTIPLA seleção para formulários GET (hoje: /admin/colaboradores). Markup server-side + `assets/multiselect-filtro.js`
     * (pesquisa sem acento/caixa, marcar/desmarcar visíveis, limpar, contador, teclado). Sem o JS ainda funciona: `<details>` abre/fecha e
     * os checkboxes (`name="campo[]"`) são enviados normalmente. Dentro do campo o backend usa OR; vazio = sem restrição.
     *
     * @param array<int,array{0:string,1:string}> $opcoes pares [valor, rótulo]
     * @param string[]                            $selecionados valores marcados; os que não estão em $opcoes são acrescentados (nunca somem em silêncio)
     */
    function ui_multiselect_filtro(string $campo, string $rotulo, array $opcoes, array $selecionados, string $textoTodos = 'Todos'): string
    {
        $conhecidos = [];
        foreach ($opcoes as $op) {
            $conhecidos[(string)$op[0]] = true;
        }
        foreach ($selecionados as $valor) {
            if (!isset($conhecidos[(string)$valor])) {
                $opcoes[] = [(string)$valor, (string)$valor];
                $conhecidos[(string)$valor] = true;
            }
        }
        $marcados = array_fill_keys(array_map('strval', $selecionados), true);

        $rotulosMarcados = [];
        foreach ($opcoes as $op) {
            if (isset($marcados[(string)$op[0]])) {
                $rotulosMarcados[] = (string)$op[1];
            }
        }
        $qtd = count($rotulosMarcados);
        $resumo = $qtd === 0 ? $textoTodos : ($qtd === 1 ? $rotulosMarcados[0] : $qtd . ' selecionados');

        $id = 'ms-' . preg_replace('/[^a-z0-9_-]/i', '', $campo);
        $e = static fn(string $t): string => Security::e($t);
        $foco = 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus';
        $btn = 'rounded-ds-md border border-border px-2.5 py-1 text-xs font-medium text-primary-700 hover:bg-surface-secondary ' . $foco;

        $h = '<div class="relative" data-ms="1" data-ms-todos="' . $e($textoTodos) . '">'
            . '<span id="' . $id . '-rotulo" class="mb-2 block text-sm font-medium text-text-primary">' . $e($rotulo) . '</span>'
            . '<details class="group" data-ms-details="1">'
            . '<summary id="' . $id . '-resumo-caixa" aria-labelledby="' . $id . '-rotulo ' . $id . '-resumo" title="' . $e(implode(', ', $rotulosMarcados)) . '" '
            . 'class="flex min-h-[46px] cursor-pointer list-none items-center justify-between gap-2 rounded-ds-md border border-border bg-white px-4 py-3 text-sm text-text-primary outline-none transition hover:border-primary-300 focus-visible:border-focus focus-visible:ring-2 focus-visible:ring-primary-100 [&::-webkit-details-marker]:hidden">'
            . '<span id="' . $id . '-resumo" data-ms-resumo="1" class="min-w-0 flex-1 truncate">' . $e($resumo) . '</span>'
            . '<span data-ms-contador="1" class="' . ($qtd > 0 ? '' : 'hidden ') . 'inline-flex h-6 min-w-[1.5rem] items-center justify-center rounded-full bg-primary-700 px-2 text-xs font-semibold text-white">' . $qtd . '</span>'
            . '<svg class="h-4 w-4 shrink-0 text-text-secondary" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8l5 5 5-5"/></svg>'
            . '</summary>'
            . '<div class="absolute left-0 z-30 mt-1 w-full min-w-[16rem] rounded-ds-md border border-border bg-white shadow-lg" role="group" aria-labelledby="' . $id . '-rotulo">'
            . '<div class="border-b border-border p-2">'
            . '<input type="search" data-ms-busca="1" autocomplete="off" placeholder="Pesquisar…" aria-label="Pesquisar em ' . $e($rotulo) . '" '
            . 'class="w-full rounded-ds-md border border-border px-3 py-2 text-sm outline-none transition focus:border-focus focus:ring-2 focus:ring-primary-100">'
            . '</div>'
            . '<div class="flex flex-wrap gap-1 border-b border-border px-2 py-2">'
            . '<button type="button" data-ms-acao="marcar" class="' . $btn . '">Marcar visíveis</button>'
            . '<button type="button" data-ms-acao="desmarcar" class="' . $btn . '">Desmarcar visíveis</button>'
            . '<button type="button" data-ms-acao="limpar" class="' . $btn . '">Limpar</button>'
            . '</div>'
            . '<p data-ms-status="1" role="status" aria-live="polite" class="px-3 pt-2 text-xs text-text-secondary">' . $qtd . ' de ' . count($opcoes) . ' selecionados</p>'
            . '<ul data-ms-lista="1" class="max-h-[min(15rem,40vh)] overflow-y-auto py-1">';
        foreach ($opcoes as $op) {
            $valor = (string)$op[0];
            $h .= '<li data-ms-item="1"><label class="flex cursor-pointer items-start gap-2 px-3 py-2 text-sm text-text-primary hover:bg-surface-secondary">'
                . '<input type="checkbox" name="' . $e($campo) . '[]" value="' . $e($valor) . '" class="mt-0.5 h-4 w-4 shrink-0 rounded border-border text-primary-700 ' . $foco . '"'
                . (isset($marcados[$valor]) ? ' checked' : '') . '>'
                . '<span class="min-w-0 break-words" data-ms-texto="1">' . $e((string)$op[1]) . '</span></label></li>';
        }
        $h .= '</ul>'
            . '<p data-ms-vazio="1" class="hidden px-3 py-3 text-sm text-text-secondary">Nenhum resultado para a pesquisa.</p>'
            . '</div></details></div>';
        return $h;
    }
}

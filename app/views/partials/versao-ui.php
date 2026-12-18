<?php

/**
 * Helpers de apresentação da versão do Portal (rodapé, "Sobre o sistema", notas). Só RENDERIZAM dados já autorizados pelo controller.
 * Estado = texto + ícone + cor (nunca só cor). Ícones SVG inline, decorativos (aria-hidden): o texto é quem informa.
 */

if (!function_exists('ui_icone_estado')) {
    function ui_icone_estado(string $icone): string
    {
        $c = 'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false" viewBox="0 0 24 24"';
        $caminhos = [
            'check' => '<circle cx="12" cy="12" r="9"/><path d="m8 12.5 2.8 2.8L16.5 9.5"/>',
            'relogio' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'seta' => '<circle cx="12" cy="12" r="9"/><path d="M12 16V8m-3.5 3.5L12 8l3.5 3.5"/>',
            'alerta' => '<path d="M12 3.5 2.8 19.5h18.4L12 3.5Z"/><path d="M12 10v4.5M12 17.2v.1"/>',
            'divergente' => '<circle cx="6" cy="6" r="2.2"/><circle cx="6" cy="18" r="2.2"/><circle cx="18" cy="9" r="2.2"/><path d="M6 8.2v7.6M18 11.2c0 3-4 3-10.8 5"/>',
            'indisponivel' => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.6 2.6 0 1 1 3.6 2.4c-.7.4-1.1.9-1.1 1.7M12 17v.1"/>',
        ];
        return '<svg ' . $c . '>' . ($caminhos[$icone] ?? $caminhos['indisponivel']) . '</svg>';
    }
}

if (!function_exists('ui_estado_atualizacao')) {
    /** @param array{chave:string,rotulo:string,icone:string} $estado */
    function ui_estado_atualizacao(array $estado, bool $grande = false, string $extraAttrs = ''): string
    {
        $chave = preg_match('/^[a-z]+$/', (string)($estado['chave'] ?? '')) === 1 ? $estado['chave'] : 'cinza';
        return '<span class="app-estado app-estado--' . $chave . ($grande ? ' app-estado--grande' : '') . '" data-estado="' . $chave . '"' . ($extraAttrs !== '' ? ' ' . $extraAttrs : '') . '>'
            . ui_icone_estado((string)($estado['icone'] ?? '')) . '<span>' . Security::e((string)($estado['rotulo'] ?? '')) . '</span></span>';
    }
}

if (!function_exists('ui_data_hora')) {
    /** ISO-8601 → "DD/MM/AAAA às HH:MM" em America/Campo_Grande; "Não disponível" se vazio/inválido. */
    function ui_data_hora(?string $iso): string
    {
        if ($iso === null || trim($iso) === '') {
            return 'Não disponível';
        }
        try {
            return DateHelper::formatLocal(new DateTimeImmutable($iso), 'd/m/Y \à\s H:i'); // ISO com offset explícito: só convertido
        } catch (\Throwable) {
            return 'Não disponível';
        }
    }
}

if (!function_exists('ui_idade')) {
    /** Idade de uma informação em segundos → "há 3 min", "há 2 h", "há 1 d"; "Não disponível" se desconhecida. */
    function ui_idade(?int $segundos): string
    {
        if ($segundos === null || $segundos < 0) {
            return 'Não disponível';
        }
        if ($segundos < 60) {
            return 'há menos de 1 min';
        }
        if ($segundos < 3600) {
            return 'há ' . intdiv($segundos, 60) . ' min';
        }
        return $segundos < 86400 ? 'há ' . intdiv($segundos, 3600) . ' h' : 'há ' . intdiv($segundos, 86400) . ' d';
    }
}

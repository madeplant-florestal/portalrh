<?php

/**
 * Integração — People Analytics, readequação de UI, Etapa A (2026-11): abas + preservação do filtro Gestor.
 *   A. abas: 6 para admin/RH, 5 para viewer (sem "Colaboradores"); ?aba= com whitelist (inválida/array/"colaboradores"
 *      para viewer = visão geral); exatamente um painel visível; cada bloco no painel certo; links das abas carregam
 *      todos os filtros + aba (funcionam sem JavaScript);
 *   B. AJAX (dadosDashboard): devolve o mesmo partial com a aba pedida ativa e o estado no container;
 *   C. Gestor (bug corrigido): estado no container, no formulário "por página" e nos links de paginação; o CSV continua
 *      com os mesmos parâmetros de antes;
 *   D. formulários do topo levam a aba; JS (cópia idêntica em public/assets) lê aba/gestor e usa pushState/popstate.
 * Usuários fictícios (ZZ…@teste.local), removidos no final. Nenhum cálculo é verificado aqui (os valores não mudam —
 * só a posição dos blocos); os demais testes do People Analytics cobrem os números.
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require_once APP_PATH . '/views/partials/modulo-topo.php';

// Mensagens acumuladas e impressas só no fim: o endpoint AJAX envia cabeçalho JSON, que falharia com saída anterior.
$falhas = [];
$relatorio = [];
$check = static function (bool $cond, string $msg) use (&$falhas, &$relatorio): void {
    if (!$cond) {
        $falhas[] = $msg;
    }
    $relatorio[] = ($cond ? '  [ok] ' : '  [FALHOU] ') . $msg;
};
$pdo = Database::conn();
$suf = substr((string)time(), -6) . random_int(10, 99);
$criados = [];
$sessaoOriginal = $_SESSION;
$getOriginal = $_GET;
$perm = (int)$pdo->query("SELECT id FROM permissoes WHERE codigo = 'dashboard.visualizar'")->fetchColumn();
$novo = static function (string $role) use (&$criados, $suf, $perm): array {
    $id = User::create('ZZPAABA ' . $role, "zzpaaba.{$role}.{$suf}@teste.local", password_hash('x', PASSWORD_BCRYPT), $role);
    User::setActiveStatus($id, true);
    $criados[] = $id;
    Authorization::sincronizar($id, [$perm]);
    return ['id' => $id, 'role' => $role];
};
$render = static function (array $u, array $get, bool $ajax = false): string {
    $_SESSION = ['user' => true, 'user_id' => $u['id'], 'user_role' => $u['role'], 'user_name' => 'ZZPAABA', 'user_is_supervisor' => 0];
    $_GET = $get;
    ui_titulo_pagina(null, true);
    ui_script_pagina(null, true);
    ob_start();
    try {
        $ajax ? (new AdminController())->dadosDashboard() : (new AdminController())->index();
    } finally {
        $out = (string)ob_get_clean();
    }
    return $ajax ? (string)(json_decode($out, true)['html'] ?? '') : $out;
};
$abasDe = static fn(string $html): array => preg_match_all('#data-pa-aba-link="([a-z-]+)"#', $html, $m) ? $m[1] : [];
$selecionada = static fn(string $html): ?string => preg_match('#aria-selected="true" tabindex="0"\s+class="pa-aba" data-pa-aba-link="([a-z-]+)"#', $html, $m) ? $m[1] : null;
/** @return array<string,array{html:string,oculto:bool}> */
$paineis = static function (string $html): array {
    $out = [];
    $partes = preg_split('#(?=<div role="tabpanel" id="pa-painel-)#', $html);
    foreach ($partes as $p) {
        if (preg_match('#^<div role="tabpanel" id="pa-painel-([a-z-]+)"[^>]*?(\shidden)?>#', $p, $m)) {
            $out[$m[1]] = ['html' => $p, 'oculto' => ($m[2] ?? '') !== ''];
        }
    }
    return $out;
};

try {
    $admin = $novo('admin');
    $rh = $novo('rh');
    $viewer = $novo('viewer');
    $todas = ['visao-geral', 'turnover', 'recrutamento', 'desenvolvimento', 'integracao', 'colaboradores'];

    // ---- A. abas e painéis ---------------------------------------------------------------------------------------------
    $html = $render($admin, []);
    $check(!preg_match('/Warning:|Notice:|Deprecated:|Fatal error/', $html), '(A) render sem Warning/Notice');
    $check($abasDe($html) === $todas && str_contains($html, 'role="tablist"'), '(A) admin: 6 abas na ordem, com role=tablist');
    $check($abasDe($render($rh, [])) === $todas, '(A) RH: 6 abas (lista nominal permitida)');
    $p = $paineis($html);
    $check(array_keys($p) === $todas, '(A) 6 painéis role=tabpanel, um por aba');
    $check($selecionada($html) === 'visao-geral' && array_keys(array_filter($p, static fn($x) => !$x['oculto'])) === ['visao-geral'], '(A) padrão: só a Visão geral visível');
    $onde = [
        'visao-geral' => ['Headcount no fechamento', 'Evolução Mensal do Turnover', 'Admissões × Desligamentos', 'Composição dos Desligamentos'],
        // Etapa C: Headcount/Turnover/Desligamentos por Empresa viraram a tabela "Turnover por Empresa"; Turnover por Setor +
        // Colaboradores por Setor, a tabela "Turnover por Setor" (ver integration_people_analytics_tabelas.php).
        'turnover' => ['Turnover por Empresa', 'Headcount no fechamento', 'Turnover por Setor', 'Comparativo', 'Turnover por Sexo', 'Desligamentos por Motivo', 'Entrevistas Geradas', 'Motivo apontado na entrevista', 'Desligamentos por Faixa Etária'],
        'recrutamento' => ['Recrutamento e Seleção'],
        'desenvolvimento' => ['Avaliação de Experiência (45/90 dias)', 'Avaliação de Desempenho', 'Feedback', 'PDI — Plano de Desenvolvimento Individual', 'Cobertura de Desenvolvimento'],
        'integracao' => ['Integração / Onboarding'],
        'colaboradores' => ['Exportar CSV', 'Por página'],
    ];
    foreach ($onde as $aba => $textos) {
        $ok = true;
        foreach ($textos as $t) {
            $ok = $ok && str_contains($p[$aba]['html'] ?? '', $t);
        }
        $check($ok, "(A) aba {$aba}: contém " . implode(', ', $textos));
    }
    $check(!str_contains(implode('', array_map(static fn($x) => $x['html'], array_diff_key($p, ['colaboradores' => 1]))), 'Exportar CSV'), '(A) lista nominal só dentro da aba Colaboradores');
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);
    $rodapeNasAbas = $xp->query('//div[@role="tabpanel"]//p[contains(., "Dados ainda não integrados")]')->length;
    $rodapeTotal = $xp->query('//div[@id="pa-resultado"]//p[contains(., "Dados ainda não integrados")]')->length;
    $check($rodapeTotal === 1 && $rodapeNasAbas === 0, '(A) rodapé "Dados ainda não integrados" fora das abas (sempre visível)');
    $check($xp->query('//div[@role="tabpanel"]//div[@role="tabpanel"]')->length === 0 && $xp->query('//div[@role="tablist"]/a[@role="tab"]')->length === 6, '(A) DOM: painéis não aninhados; tablist com 6 links role=tab');

    $t = $render($admin, ['aba' => 'turnover']);
    $check($selecionada($t) === 'turnover' && !$paineis($t)['turnover']['oculto'] && $paineis($t)['visao-geral']['oculto'], '(A) ?aba=turnover: abre a aba Turnover');
    foreach (['inexistente' => 'xyz', 'array' => ['turnover']] as $nome => $valor) {
        $check($selecionada($render($admin, ['aba' => $valor])) === 'visao-geral', "(A) ?aba {$nome}: cai na Visão geral");
    }

    $v = $render($viewer, ['aba' => 'colaboradores']);
    $check($abasDe($v) === array_slice($todas, 0, 5) && !isset($paineis($v)['colaboradores']), '(A) viewer: 5 abas, sem aba/painel Colaboradores');
    $check($selecionada($v) === 'visao-geral' && !str_contains($v, 'Exportar CSV') && !str_contains($v, 'pa-aba-contagem'), '(A) viewer com ?aba=colaboradores: Visão geral, nenhum dado nominal nem contagem da lista');

    $filtrado = $render($admin, ['periodo' => 'ano_anterior', 'comparativo' => 'anterior', 'sexo' => 'F', 'motivo' => 'Voluntário', 'contexto_lista' => 'desligados', 'por_pagina' => '50', 'gestor' => '7']);
    preg_match('#<a href="\?([^"]+)"\s+role="tab" id="pa-aba-recrutamento"#', $filtrado, $m);
    parse_str(html_entity_decode($m[1] ?? ''), $q);
    $check(($q['aba'] ?? '') === 'recrutamento' && ($q['periodo'] ?? '') === 'ano_anterior' && ($q['comparativo'] ?? '') === 'anterior' && ($q['sexo'] ?? '') === 'F'
        && ($q['motivo'] ?? '') === 'Voluntário' && ($q['contexto_lista'] ?? '') === 'desligados' && ($q['por_pagina'] ?? '') === '50' && ($q['gestor'] ?? '') === '7', '(A) link da aba (sem JS) preserva período, comparativo, filtros interativos, por página e Gestor');
    $check(preg_match('#pa-aba-contagem">[\d.]+<#', $filtrado) === 1, '(A) aba Colaboradores mostra a contagem da lista filtrada');

    // ---- B. AJAX ------------------------------------------------------------------------------------------------------
    $aj = $render($admin, ['aba' => 'desenvolvimento', 'empresa' => ''], true);
    $check(str_starts_with(ltrim($aj), '<div id="pa-resultado"') && str_contains($aj, 'data-pa-aba="desenvolvimento"') && $selecionada($aj) === 'desenvolvimento', '(B) AJAX devolve o bloco com a aba pedida ativa e data-pa-aba');
    $check($selecionada($render($viewer, ['aba' => 'colaboradores'], true)) === 'visao-geral', '(B) AJAX do viewer com aba=colaboradores: Visão geral');

    // ---- C. Gestor ----------------------------------------------------------------------------------------------------
    $gestores = (new PeopleAnalyticsService())->opcoesFiltro()['gestores'] ?? [];
    $g = (string)($gestores[0]['id'] ?? '999999');
    $ag = $render($admin, ['gestor' => $g, 'aba' => 'colaboradores'], true);
    $check(str_contains($ag, 'data-pa-gestor="' . $g . '"'), '(C) Gestor no estado do container (o JS o reenvia em cliques/paginação/por página)');
    $check(preg_match('#data-pa-form-por-pagina="1">.*?name="gestor" value="' . preg_quote($g, '#') . '"#s', $ag) === 1 && preg_match('#data-pa-form-por-pagina="1">.*?name="aba" value="colaboradores"#s', $ag) === 1, '(C) formulário "por página" (sem JS) preserva Gestor e aba');
    if (preg_match_all('#<a href="\?([^"]+)" data-pa-pagina="#', $ag, $links) > 0) {
        $okLinks = true;
        foreach ($links[1] as $l) {
            parse_str(html_entity_decode($l), $ql);
            $okLinks = $okLinks && ($ql['gestor'] ?? '') === $g && ($ql['aba'] ?? '') === 'colaboradores';
        }
        $check($okLinks, '(C) links de paginação preservam Gestor e aba (' . count($links[1]) . ' links)');
    } else {
        $relatorio[] = '  [info] lista com uma página só neste banco — links de paginação não renderizados';
    }
    preg_match('#href="/admin/dashboard/colaboradores/exportar\?([^"]*)"#', $ag, $mx);
    parse_str(html_entity_decode($mx[1] ?? ''), $qx);
    $check(isset($mx[1]) && !isset($qx['gestor']) && !isset($qx['aba']), '(C) CSV: mesmos parâmetros de antes (Gestor não afeta a lista nominal)');

    // ---- D. topo e JavaScript -----------------------------------------------------------------------------------------
    $topo = $render($admin, ['aba' => 'integracao']);
    // Etapa B: os 4 formulários do topo viraram uma barra única (ver integration_people_analytics_filtros.php).
    $check(substr_count($topo, 'name="aba" value="integracao" data-pa-campo-aba="1"') === 1 && preg_match('#data-pa-form-filtros.*?name="aba" value="integracao" data-pa-campo-aba="1"#s', $topo) === 1, '(D) a barra global de filtros leva a aba atual');
    $js = (string)file_get_contents(BASE_PATH . '/assets/people-analytics-interativo.js');
    $check($js === (string)file_get_contents(BASE_PATH . '/public/assets/people-analytics-interativo.js'), '(D) JS: cópia idêntica em public/assets');
    $check(str_contains($js, "gestor: d.paGestor || ''") && str_contains($js, "aba: d.paAba || 'visao-geral'"), '(D) JS: estado inclui Gestor e aba (vão em toda atualização AJAX)');
    // Bug de 2026-11: o próprio #pa-resultado carrega data-pa-pagina; um closest('[data-pa-pagina]') genérico capturava
    // qualquer clique no resultado (inclusive "Exportar CSV", que deixava de baixar). Só links dentro da paginação.
    $check(str_contains($js, "closest('[data-pa-paginacao] a[data-pa-pagina]')") && !str_contains($js, "closest('[data-pa-pagina]')")
        && str_contains($ag, 'data-pa-paginacao="1"'), '(D) JS: paginação só por links dentro de [data-pa-paginacao] (cliques fora dela não viram AJAX)');
    $check(str_contains($js, 'history.pushState') && str_contains($js, "addEventListener('popstate'") && preg_match('/localStorage\s*[.\[]|sessionStorage\s*[.\[]/', $js) === 0, '(D) JS: pushState na troca de aba, popstate para Voltar/Avançar, sem localStorage/sessionStorage');
} finally {
    $_SESSION = $sessaoOriginal;
    $_GET = $getOriginal;
    foreach ($criados as $id) {
        $pdo->prepare('DELETE FROM usuario_permissoes WHERE usuario_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
    }
}

echo implode("\n", $relatorio) . "\n";
if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nPEOPLE_ANALYTICS_ABAS_OK\n";

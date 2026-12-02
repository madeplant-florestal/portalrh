<?php

/**
 * Integração — People Analytics, readequação de UI, Etapa B (2026-11): barra GLOBAL única de filtros.
 *   A. estrutura: um formulário (Período, campos extras, Comparar com, Empresa, Setor, Aplicar, Gestor/aba ocultos);
 *      os 4 formulários antigos e o <details> sumiram; ordem: título → sincronização → barra → intervalo → abas;
 *   B. período: TODAS as modalidades do controller; campos extras só da modalidade ativa; valores preservados;
 *      intervalo exibido = definição de negócio de cada modalidade (escrita aqui à mão, não copiada do controller),
 *      inclusive entradas inválidas (fallbacks) e comparativo;
 *   C. Gestor: fora da barra global, dentro da aba Integração; preservado na barra (oculto), nos links das abas, no
 *      formulário próprio (sem JS) e no AJAX; viewer continua sem lista nominal;
 *   D. sem JavaScript: nada vem `disabled` do servidor e o Aplicar está presente; JS/CSS da barra (estático).
 * Fixtures ZZPAF (usuários, setor e gestor com setor gerenciado) removidas no `finally`.
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require_once __DIR__ . '/support/limpeza_auditoria_setores_gerenciados.php';
require_once APP_PATH . '/views/partials/modulo-topo.php';

// Mensagens acumuladas e impressas no fim: o endpoint AJAX envia cabeçalho JSON (falharia com saída anterior).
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
$criados = ['usuarios' => [], 'setores' => []];
$sessaoOriginal = $_SESSION;
$getOriginal = $_GET;
$perm = (int)$pdo->query("SELECT id FROM permissoes WHERE codigo = 'dashboard.visualizar'")->fetchColumn();
$novo = static function (string $role) use (&$criados, $suf, $perm): array {
    $id = User::create('ZZPAF ' . $role, "zzpaf.{$role}.{$suf}@teste.local", password_hash('x', PASSWORD_BCRYPT), $role);
    User::setActiveStatus($id, true);
    $criados['usuarios'][] = $id;
    Authorization::sincronizar($id, [$perm]);
    return ['id' => $id, 'role' => $role];
};
$render = static function (array $u, array $get, bool $ajax = false): string {
    $_SESSION = ['user' => true, 'user_id' => $u['id'], 'user_role' => $u['role'], 'user_name' => 'ZZPAF', 'user_is_supervisor' => 0];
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
$xpath = static function (string $html): DOMXPath {
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    return new DOMXPath($dom);
};
$intervalo = static fn(string $html): ?string => preg_match('#<strong class="text-text-primary">(\d{2}/\d{2}/\d{4}) a (\d{2}/\d{2}/\d{4})</strong>#', $html, $m) ? "{$m[1]} a {$m[2]}" : null;
$f = static fn(DateTimeImmutable $d): string => $d->format('d/m/Y');

try {
    $admin = $novo('admin');
    $viewer = $novo('viewer');
    // Gestor fictício com um setor gerenciado (mesmo mecanismo do Bloco 7) — só para o seletor ter opção real.
    $pdo->prepare("INSERT INTO setores (codigo_setor, nome, descricao_oficial, slug, ativo, situacao_metadados, origem_metadados) VALUES (?, ?, ?, ?, 1, 'A', 'zzpaf-teste')")
        ->execute(["ZF" . substr($suf, -6), "ZZPAF Setor", "ZZPAF Setor", "zzpaf-" . $suf]);
    $criados['setores'][] = $setorId = (int)$pdo->lastInsertId();
    $gestorId = User::create('ZZPAF Gestor', "zzpaf.gestor.{$suf}@teste.local", password_hash('x', PASSWORD_BCRYPT), 'viewer');
    User::setActiveStatus($gestorId, true);
    $criados['usuarios'][] = $gestorId;
    (new UsuarioSetoresGerenciadosService($pdo))->definirSetoresGerenciados($gestorId, [$setorId]);
    $g = (string)$gestorId;

    // ---- A. estrutura -------------------------------------------------------------------------------------------------
    $html = $render($admin, []);
    $x = $xpath($html);
    $check(!preg_match('/Warning:|Notice:|Deprecated:|Fatal error/', $html), '(A) render sem Warning/Notice');
    $check($x->query('//form[@data-pa-form-filtros]')->length === 1 && !str_contains($html, 'Período específico ou personalizado') && !str_contains($html, 'Aplicar mês') && !str_contains($html, 'Aplicar intervalo'), '(A) uma única barra de filtros (os 3 formulários de período e o <details> sumiram)');
    $form = '//form[@data-pa-form-filtros]';
    $nomes = [];
    foreach ($x->query("{$form}//select|{$form}//input") as $el) {
        $nomes[] = $el->getAttribute('name');
    }
    $check($nomes === ['periodo', 'mes', 'ano', 'data_inicio', 'data_fim', 'comparativo', 'empresa', 'setor', 'gestor', 'ano_acumulado', 'dimensao_quadro', 'unidade', 'cargo', 'centro_custo', 'aba'], '(A) campos da barra na ordem: período (+ mês/ano/datas), comparar, empresa, setor, gestor, ano do acumulado e dimensão do quadro (contexto da aba Turnover, ocultos) e aba oculta');
    $check($x->query("{$form}//select[@name='periodo'][@data-autosubmit]")->length === 0 && $x->query("{$form}//select[@data-autosubmit='1']")->length === 3, '(A) período sem autosubmit genérico (tratado pelo JS); comparar/empresa/setor continuam enviando na hora');
    $check($x->query("{$form}//select[@name='gestor']")->length === 0 && $x->query("{$form}//input[@type='hidden'][@name='gestor'][@data-pa-campo-gestor]")->length === 1, '(A) Gestor fora da barra global (só oculto, preservado)');
    $rotulos = array_map(static fn($n) => trim($n->textContent), iterator_to_array($x->query("{$form}//span[@class='pa-campo-rotulo']")));
    $check($rotulos === ['Período', 'Mês', 'Ano', 'De', 'Até', 'Comparar com', 'Empresa', 'Setor'], '(A) todo controle tem rótulo visível associado (label)');
    $periodosController = array_keys((new ReflectionClassConstant(AdminController::class, 'PERIODOS'))->getValue());
    $opcoesPeriodo = array_map(static fn($o) => $o->getAttribute('value'), iterator_to_array($x->query("{$form}//select[@name='periodo']/option")));
    $check($opcoesPeriodo === $periodosController && count($opcoesPeriodo) === 9, '(A) todas as 9 modalidades de período do controller estão no seletor');
    $pos = static fn(string $agulha) => strpos($html, $agulha);
    $check($pos('<h1') < $pos('data-pa-sync') && $pos('data-pa-sync') < $pos('data-pa-form-filtros') && $pos('data-pa-form-filtros') < $pos('comparando com')
        && $pos('comparando com') < $pos('role="tablist"') && $pos('role="tablist"') < $pos('id="pa-painel-visao-geral"'), '(A) ordem: título → sincronização do METADADOS → barra → intervalo/comparativo → abas → indicadores');
    $check(str_contains($html, 'Turnover = desligados ÷ colaboradores no período × 100'), '(A) nota de fórmula/nomenclatura preservada');

    // ---- B. modalidades e intervalos -------------------------------------------------------------------------------
    $hoje = DateHelper::hojeOperacional();
    $ini12 = $hoje->modify('first day of this month')->modify('-11 months');
    $casos = [
        '12m' => [[], [$ini12, $hoje], []],
        '6m' => [['periodo' => '6m'], [$hoje->modify('first day of this month')->modify('-5 months'), $hoje], []],
        'mes_atual' => [['periodo' => 'mes_atual'], [$hoje->modify('first day of this month'), $hoje], []],
        'ano_atual' => [['periodo' => 'ano_atual'], [new DateTimeImmutable($hoje->format('Y') . '-01-01'), $hoje], []],
        'ano_anterior' => [['periodo' => 'ano_anterior'], [new DateTimeImmutable(((int)$hoje->format('Y') - 1) . '-01-01'), new DateTimeImmutable(((int)$hoje->format('Y') - 1) . '-12-31')], []],
        '12m_anteriores' => [['periodo' => '12m_anteriores'], [$ini12->modify('-12 months'), $ini12->modify('-1 day')], []],
        'mes' => [['periodo' => 'mes', 'mes' => '3', 'ano' => '2025'], [new DateTimeImmutable('2025-03-01'), new DateTimeImmutable('2025-03-31')], ['mes', 'mes ano_especifico']],
        'mes (inválido → mês atual)' => [['periodo' => 'mes', 'mes' => '13', 'ano' => '1990'], [$hoje->modify('first day of this month'), $hoje], ['mes', 'mes ano_especifico']],
        'ano_especifico' => [['periodo' => 'ano_especifico', 'ano' => '2025'], [new DateTimeImmutable('2025-01-01'), new DateTimeImmutable('2025-12-31')], ['mes ano_especifico']],
        'personalizado' => [['periodo' => 'personalizado', 'data_inicio' => '2025-02-01', 'data_fim' => '2025-05-15'], [new DateTimeImmutable('2025-02-01'), new DateTimeImmutable('2025-05-15')], ['personalizado']],
        'personalizado (invertido → 12 meses)' => [['periodo' => 'personalizado', 'data_inicio' => '2025-05-15', 'data_fim' => '2025-02-01'], [$ini12, $hoje], ['personalizado']],
    ];
    foreach ($casos as $nome => [$get, [$ini, $fim], $gruposVisiveis]) {
        $h = $render($admin, $get);
        $xx = $xpath($h);
        $visiveis = [];
        foreach ($xx->query("{$form}//*[@data-pa-periodo-extra]") as $grupo) {
            if (!$grupo->hasAttribute('hidden')) {
                $visiveis[] = $grupo->getAttribute('data-pa-periodo-extra');
            }
        }
        $selecionado = $xx->query("{$form}//select[@name='periodo']/option[@selected]")->item(0)?->getAttribute('value');
        $check($intervalo($h) === $f($ini) . ' a ' . $f($fim) && $visiveis === $gruposVisiveis && $selecionado === ($get['periodo'] ?? '12m'),
            "(B) {$nome}: intervalo " . $f($ini) . ' a ' . $f($fim) . '; campos visíveis [' . implode('|', $gruposVisiveis) . ']; modalidade mantida no seletor');
    }
    $hm = $xpath($render($admin, ['periodo' => 'mes', 'mes' => '3', 'ano' => '2025']));
    $check($hm->query("{$form}//select[@name='mes']/option[@selected]")->item(0)?->getAttribute('value') === '3' && $hm->query("{$form}//input[@name='ano']")->item(0)?->getAttribute('value') === '2025', '(B) mês específico: mês e ano escolhidos voltam preenchidos');
    $hp = $xpath($render($admin, ['periodo' => 'personalizado', 'data_inicio' => '2025-02-01', 'data_fim' => '2025-05-15']));
    $check($hp->query("{$form}//input[@name='data_inicio']")->item(0)?->getAttribute('value') === '2025-02-01' && $hp->query("{$form}//input[@name='data_fim']")->item(0)?->getAttribute('value') === '2025-05-15', '(B) intervalo personalizado: datas voltam preenchidas');
    $hc = $render($admin, ['periodo' => 'mes', 'mes' => '8', 'ano' => '2025', 'comparativo' => 'anterior']);
    $check(str_contains($hc, 'comparando com <strong class="text-text-primary">Período imediatamente anterior</strong> (01/07/2025 a 31/07/2025)')
        && $xpath($hc)->query("{$form}//select[@name='comparativo']/option[@selected]")->item(0)?->getAttribute('value') === 'anterior', '(B) comparativo "imediatamente anterior": jul/2025 para ago/2025, selecionado na barra');

    // ---- C. Gestor ----------------------------------------------------------------------------------------------------
    $hg = $render($admin, ['gestor' => $g, 'periodo' => '6m', 'empresa' => 'X1']);
    $xg = $xpath($hg);
    $check($xg->query("//div[@id='pa-painel-integracao']//select[@name='gestor'][@data-pa-gestor-select]")->length === 1
        && $xg->query("//div[@id='pa-painel-integracao']//select[@name='gestor']/option[@selected]")->item(0)?->getAttribute('value') === $g, '(C) seletor de Gestor na aba Integração, com o gestor atual selecionado');
    $check($xg->query("{$form}//input[@name='gestor']")->item(0)?->getAttribute('value') === $g, '(C) barra global preserva o Gestor (oculto) ao trocar período/filtros');
    $ocultos = [];
    foreach ($xg->query("//form[@data-pa-form-gestor]//input[@type='hidden']") as $in) {
        $ocultos[$in->getAttribute('name')] = $in->getAttribute('value');
    }
    $check(($ocultos['periodo'] ?? '') === '6m' && ($ocultos['empresa'] ?? '') === 'X1' && ($ocultos['aba'] ?? '') === 'integracao' && !isset($ocultos['gestor']), '(C) formulário do Gestor (sem JS) leva todos os filtros + aba Integração, sem duplicar o gestor');
    preg_match('#<a href="\?([^"]+)"\s+role="tab" id="pa-aba-turnover"#', $hg, $mt);
    parse_str(html_entity_decode($mt[1] ?? ''), $qt);
    $check(($qt['gestor'] ?? '') === $g, '(C) troca de aba (link) preserva o Gestor mesmo fora da aba Integração');
    $agg = $render($admin, ['gestor' => $g, 'aba' => 'turnover'], true);
    $check(str_contains($agg, 'data-pa-gestor="' . $g . '"') && str_contains($agg, 'data-pa-gestor-select="1"'), '(C) AJAX: estado e seletor do Gestor no bloco devolvido');
    $hv = $render($viewer, ['gestor' => $g]);
    $check(str_contains($hv, 'data-pa-gestor-select="1"') && !str_contains($hv, 'Exportar CSV') && !str_contains($hv, 'id="pa-aba-colaboradores"'), '(C) viewer: Gestor disponível na Integração (agregado), sem lista nominal');

    // ---- D. sem JavaScript e assets ----------------------------------------------------------------------------------
    $check($x->query("{$form}//*[@disabled]")->length === 0 && $x->query("{$form}//button[@type='submit'][@data-pa-aplicar][not(@hidden)]")->length === 1, '(D) sem JS: nenhum campo desabilitado pelo servidor e botão Aplicar presente (o formulário funciona sozinho)');
    $js = (string)file_get_contents(BASE_PATH . '/assets/people-analytics-interativo.js');
    $check($js === (string)file_get_contents(BASE_PATH . '/public/assets/people-analytics-interativo.js'), '(D) JS idêntico em public/assets');
    $check(str_contains($js, 'campo.disabled = !ativo') && str_contains($js, "data-pa-periodo-select") && str_contains($js, 'form.submit()'), '(D) JS: modalidades com campos desabilitam os inativos; simples enviam na hora');
    $check(str_contains($js, "atualizar({ gestor: evento.target.value }, { historico: 'replace' })") && str_contains($js, 'history.replaceState') && str_contains($js, '--pa-topo-cabecalho'), '(D) JS: Gestor na URL sem nova entrada de histórico; topo da barra fixa medido do cabeçalho real');
    $css = (string)file_get_contents(BASE_PATH . '/assets/tailwind-input.css');
    $check(preg_match('#@media \(min-width: 1024px\) \{(?:(?!\}).)*?\.pa-filtros \{ position: sticky; top: calc\(var\(--pa-topo-cabecalho#s', $css) === 1, '(D) CSS: barra fixa só a partir de 1024px, abaixo do cabeçalho medido');
    $check(str_contains($css, 'body:has([data-pa-filtros]) { overflow-x: clip; }') && preg_match('#^\s*body\s*\{[^}]*overflow-x:\s*clip#m', $css) === 0, '(D) CSS: overflow-x:clip (para o sticky funcionar) restrito à página que tem a barra — base global intocada');
} finally {
    $_SESSION = $sessaoOriginal;
    limparAuditoriaSetoresGerenciadosDeTeste($pdo, $criados['usuarios']); // antes de excluir os usuários temporários
    $_GET = $getOriginal;
    foreach ($criados['usuarios'] as $id) {
        $pdo->prepare('DELETE FROM usuario_setores_gerenciados WHERE usuario_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM usuario_permissoes WHERE usuario_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
    }
    foreach ($criados['setores'] as $id) {
        $pdo->prepare('DELETE FROM setores WHERE id = ?')->execute([$id]);
    }
}

echo implode("\n", $relatorio) . "\n";
if ($falhas !== []) {
    fwrite(STDERR, "\n" . count($falhas) . " verificação(ões) falharam.\n");
    exit(1);
}
echo "\nPEOPLE_ANALYTICS_FILTROS_OK\n";

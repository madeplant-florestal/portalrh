<?php

/**
 * Integração — filtros de MÚLTIPLA seleção da tela /admin/colaboradores (empresa, setor, cargo, situação, sexo, situação METADADOS).
 *
 * Prova, contra o banco local com contratos FICTÍCIOS (ZZMF, removidos no `finally`):
 *   - uma seleção, várias seleções (OR no campo), campos combinados (AND entre campos), lista vazia = sem restrição;
 *   - compatibilidade com o escalar dos links antigos (`?cargo=X`);
 *   - "Não informado" (sexo) é uma SELEÇÃO real, distinta de "sem filtro", e combina com M/F por OR;
 *   - valores inválidos/malformados: ignorados ou sem resultado, nunca erro de SQL; tentativas de injeção não retornam nada nem
 *     alteram a tabela;
 *   - paginação e total corretos com seleção múltipla, sem linha duplicada (LEFT JOIN 0..1);
 *   - escopo setorial (Gestor) é incondicional: filtrar por setor/cargo de fora do escopo nunca devolve dados de fora, e as
 *     opções do filtro também são escopadas; summary() não depende dos filtros (universo permitido);
 *   - normalização do controller (array/escalar/aninhado/tags) e escape do componente de UI.
 */
require __DIR__ . '/../../app/core/bootstrap.php';
require_once APP_PATH . '/views/partials/multiselect-filtro.php';

$pdo = Database::conn();
$falhas = [];
$check = static function (bool $cond, string $msg) use (&$falhas): void {
    if (!$cond) {
        $falhas[] = $msg;
        fwrite(STDERR, "  [FALHOU] {$msg}\n");
    } else {
        echo "  [ok] {$msg}\n";
    }
};
$origem = 'zzmf-teste';

$ins = $pdo->prepare(
    'INSERT INTO colaboradores_metadados (identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, nome, empresa,
        codigo_setor, setor, cargo, codigo_cargo, sexo, admissao, demissao, ativo, ausente_na_origem, origem_metadados)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$n = 0;
$mk = static function (string $emp, string $setorCod, string $setor, string $cargo, ?string $sexo, bool $desligado, bool $ausente) use ($ins, &$n, $origem): void {
    $n++;
    $ins->execute([
        "ZZMF-{$n}", $emp, 'UNI', "ZZMFC{$n}", "ZZMFP{$n}", sprintf('ZZMF Pessoa %03d', $n), "ZZMF Empresa {$emp}",
        $setorCod, $setor, $cargo, 'ZZMFCG', $sexo, date('Y-m-d', strtotime('-400 days')),
        $desligado ? date('Y-m-d', strtotime('-30 days')) : null, $desligado ? 0 : 1, $ausente ? 1 : 0, $origem,
    ]);
};

try {
    //            empresa  cód.setor  setor          cargo              sexo  deslig. ausente
    $mk('ZZMF1', 'ZZMFA', 'ZZMF Setor A', 'ZZMF Cargo X', 'M', false, false); // 1
    $mk('ZZMF1', 'ZZMFA', 'ZZMF Setor A', 'ZZMF Cargo Y', 'F', false, false); // 2
    $mk('ZZMF1', 'ZZMFB', 'ZZMF Setor B', 'ZZMF Cargo X', null, false, false); // 3 sexo não informado
    $mk('ZZMF2', 'ZZMFB', 'ZZMF Setor B', 'ZZMF Cargo Z', 'F', true, false);  // 4 desligado
    $mk('ZZMF2', 'ZZMFC', 'ZZMF Setor C', 'ZZMF Cargo Y', 'M', false, true);  // 5 ausente na origem
    $mk('ZZMF2', 'ZZMFC', 'ZZMF Setor C', 'ZZMF Cargo Z', ' ', false, false); // 6 sexo em branco = não informado
    $totalBase = $n; // 6

    $repo = new ColaboradorMetadadosConsultaRepository();
    $nomes = static fn(array $r): array => array_map(static fn(array $i): string => (string)$i['nome'], $r['items']);
    $busca = static fn(array $extra, ?array $escopo = null, int $page = 1, int $perPage = 100): array => $repo->paginate(['q' => 'ZZMF Pessoa'] + $extra, $page, $perPage, $escopo);
    $total = static fn(array $extra, ?array $escopo = null): int => $busca($extra, $escopo)['total'];

    echo "== uma seleção / várias seleções (OR no campo)\n";
    $check($total([]) === 6, 'sem filtro: 6 contratos fictícios');
    $check($total(['cargo' => ['ZZMF Cargo X']]) === 2, 'cargo = X → 2');
    $check($total(['cargo' => ['ZZMF Cargo X', 'ZZMF Cargo Y']]) === 4, 'cargo = X OU Y → 4');
    $check($total(['setor' => ['ZZMF Setor A', 'ZZMF Setor C']]) === 4, 'setor = A OU C → 4');
    $check($total(['empresa' => ['ZZMF1', 'ZZMF2']]) === 6, 'empresa = 1 OU 2 → 6');
    $check($total(['empresa' => ['ZZMF2']]) === 3, 'empresa = 2 → 3');

    echo "== campos combinados (AND entre campos)\n";
    $check($total(['empresa' => ['ZZMF1'], 'cargo' => ['ZZMF Cargo X', 'ZZMF Cargo Y']]) === 3, 'empresa 1 E cargo X|Y → 3');
    $check($total(['empresa' => ['ZZMF1'], 'setor' => ['ZZMF Setor B'], 'cargo' => ['ZZMF Cargo X']]) === 1, 'empresa 1 E setor B E cargo X → 1');
    $check($total(['empresa' => ['ZZMF2'], 'setor' => ['ZZMF Setor A']]) === 0, 'combinação sem interseção → 0 (sem erro)');

    echo "== lista vazia / escalar legado\n";
    $check($total(['cargo' => []]) === 6 && $total(['cargo' => ['']]) === 6 && $total(['cargo' => '']) === 6, 'vazio/[""]/"" = sem restrição');
    $check($total(['cargo' => 'ZZMF Cargo X']) === 2, 'escalar legado (?cargo=X) continua valendo');
    $check($total(['sexo' => 'M']) === 2 && $total(['situacao' => 'desligados']) === 1, 'escalares legados de sexo/situação continuam valendo');

    echo "== sexo: \"Não informado\" é seleção, não ausência de filtro\n";
    $check($total(['sexo' => ['nao_informado']]) === 2, 'só Não informado → 2 (NULL e em branco)');
    $check($total(['sexo' => ['M']]) === 2 && $total(['sexo' => ['F']]) === 2, 'M → 2; F → 2');
    $check($total(['sexo' => ['M', 'F']]) === 4, 'M OU F → 4 (exclui não informado)');
    $check($total(['sexo' => ['M', 'nao_informado']]) === 4, 'M OU Não informado → 4');
    $check($total(['sexo' => ['M', 'F', 'nao_informado']]) === 6, 'os três → 6');

    echo "== situação e situação METADADOS\n";
    $check($total(['situacao' => ['desligados']]) === 1, 'desligados → 1');
    $check($total(['situacao' => ['ativos']]) === 4, 'ativos → 4 (o contrato ausente na origem não é vigente — regra central)');
    $check($total(['situacao' => ['ativos', 'desligados']]) === 5, 'ativos OU desligados → 5 (união sem duplicar; fica de fora só o ausente na origem)');
    $check($total(['situacao' => ['invalida']]) === 6, 'situação inválida é ignorada (sem restrição, como antes)');
    $check($total(['situacao_metadados' => ['ausente']]) === 1 && $total(['situacao_metadados' => ['sincronizado']]) === 5, 'METADADOS: ausente → 1; sincronizado → 5');
    $check($total(['situacao_metadados' => ['ausente', 'sincronizado']]) === 6, 'METADADOS: as duas → 6');
    $check($total(['situacao' => ['ativos'], 'situacao_metadados' => ['ausente']]) === 0 && $total(['situacao_metadados' => ['ausente'], 'sexo' => ['M']]) === 1, 'ativo E ausente → 0 (regra de vigência); ausente E M → 1 (contrato 5)');

    echo "== valores inválidos e injeção de SQL\n";
    $check($total(['cargo' => ["' OR 1=1 --"]]) === 0, 'injeção clássica em cargo → 0 resultados');
    $check($total(['setor' => ["ZZMF Setor A') OR ('1'='1"], 'empresa' => ['x" OR "1"="1']]) === 0, 'injeção em setor/empresa → 0 resultados');
    $check($total(['cargo' => [['aninhado'], ['x' => 'y'], null, 3.5, true]]) >= 0, 'itens não textuais/aninhados não causam erro');
    $check($total(['cargo' => array_fill(0, 2000, 'ZZMF Cargo X')]) === 2, 'lista enorme de repetidos é deduplicada');
    $check(count(ColaboradorMetadadosConsultaRepository::lista(array_map('strval', range(1, 5000)))) === ColaboradorMetadadosConsultaRepository::MAX_ITENS_FILTRO, 'lista tem teto de itens');
    $check((int)$pdo->query("SELECT COUNT(*) FROM colaboradores_metadados WHERE origem_metadados = '{$origem}'")->fetchColumn() === $totalBase, 'tabela intacta após tentativas de injeção');
    $check($total(['cargo' => ['ZZMF Cargo Inexistente']]) === 0 && $busca(['cargo' => ['ZZMF Cargo Inexistente']])['items'] === [], 'consulta sem resultados → total 0 e lista vazia');

    echo "== paginação com seleção múltipla, sem duplicar\n";
    for ($i = 0; $i < 25; $i++) {
        $mk('ZZMF1', 'ZZMFA', 'ZZMF Setor A', 'ZZMF Cargo Paginar', 'F', false, false);
    }
    $filtroPag = ['cargo' => ['ZZMF Cargo Paginar', 'ZZMF Cargo X'], 'empresa' => ['ZZMF1']]; // 25 + contratos 1 e 3 = 27
    $p1 = $busca($filtroPag, null, 1, 20);
    $p2 = $busca($filtroPag, null, 2, 20);
    $check($p1['total'] === 27 && $p2['total'] === 27, 'total = 27 nas duas páginas');
    $check($p1['pages'] === 2 && count($p1['items']) === 20 && count($p2['items']) === 7, 'página 1 = 20 itens; página 2 = 7');
    $ids = array_merge(array_column($p1['items'], 'id'), array_column($p2['items'], 'id'));
    $check(count($ids) === count(array_unique($ids)) && count($ids) === 27, 'nenhum contrato repetido entre as páginas');
    $check($busca($filtroPag, null, 99, 20)['page'] === 2, 'página além do fim é limitada à última');
    $check($busca(['cargo' => ['ZZMF Cargo X']], null, 1, 7)['per_page'] === 20, 'per_page fora da lista permitida cai no padrão');

    echo "== escopo setorial (Gestor) é incondicional\n";
    $escopoA = ['ZZMFA'];
    $r = $busca(['setor' => ['ZZMF Setor B', 'ZZMF Setor C'], 'cargo' => ['ZZMF Cargo Z']], $escopoA);
    $check($r['total'] === 0 && $r['items'] === [], 'filtrar só por setores/cargos de fora do escopo → 0');
    $r = $busca(['setor' => ['ZZMF Setor A', 'ZZMF Setor B', 'ZZMF Setor C']], $escopoA);
    $check($r['total'] === 27 && count(array_unique(array_column($r['items'], 'setor'))) === 1, 'filtro com setores dentro e fora → só o setor permitido');
    $check($busca(['empresa' => ['ZZMF2']], $escopoA)['total'] === 0, 'empresa que só existe fora do escopo → 0');
    $check($busca(['setor' => ['ZZMF Setor A']], [])['total'] === 0, 'escopo vazio ([]) nunca vira "tudo"');
    $check(!array_key_exists('salario_atual', $busca([], $escopoA)['items'][0] ?? ['salario_atual' => 1]), 'com escopo restrito a coluna de salário nem é selecionada');
    $opcoes = $repo->opcoesFiltro($escopoA);
    $check(!in_array('ZZMF Setor B', $opcoes['setores'], true) && !in_array('ZZMF Cargo Z', $opcoes['cargos'], true)
        && !in_array('ZZMF2', array_column($opcoes['empresas'], 'codigo_empresa'), true), 'opções de filtro do Gestor não vazam setor/cargo/empresa de fora do escopo');
    $global = $repo->opcoesFiltro(null);
    $check(in_array('ZZMF Setor B', $global['setores'], true) && in_array('ZZMF Cargo Z', $global['cargos'], true), 'escopo global vê todas as opções');

    echo "== indicadores (summary) não dependem dos filtros\n";
    $s1 = $repo->summary($escopoA);
    $check($s1['contratos'] === 27, 'summary escopado = todos os 27 contratos do setor permitido, independentemente de qualquer filtro');
    $check($repo->summary($escopoA) === $s1, 'summary é estável (assinatura sem filtros: universo permitido, não a lista filtrada)');

    echo "== controller: normalização de entrada\n";
    $ref = new ReflectionMethod(AdminColaboradoresController::class, 'filtroLista');
    $ref->setAccessible(true);
    $_GET = ['cargo' => ['A', 'A', ' B ', '', ['x'], '<b>C</b>'], 'setor' => 'Solo', 'empresa' => 'x'];
    $check($ref->invoke(null, 'cargo') === ['A', 'B', 'C'], 'array: deduplica, apara, remove vazios/aninhados e tags');
    $check($ref->invoke(null, 'setor') === ['Solo'] && $ref->invoke(null, 'inexistente') === [], 'escalar vira lista de 1; ausente vira lista vazia');
    $_GET = [];

    echo "== componente de UI\n";
    $html = ui_multiselect_filtro('cargo', 'Cargo', [['a"><script>x</script>', 'Rótulo <i>1</i>'], ['b', 'Dois']], ['b', 'fantasma']);
    $check(!str_contains($html, '<script>') && !str_contains($html, '<i>'), 'valores e rótulos são escapados');
    $check(substr_count($html, 'name="cargo[]"') === 3, 'checkbox por opção (inclui o selecionado que sumiu das opções)');
    $check(preg_match('/value="b"[^>]*checked/', $html) === 1 && str_contains($html, '2 selecionados'), 'selecionados marcados e resumo "2 selecionados"');
    $vazio = ui_multiselect_filtro('empresa', 'Empresa', [['1', 'Um']], [], 'Todas');
    $check(str_contains($vazio, '>Todas<') && !str_contains($vazio, ' checked'), 'sem seleção: resumo "Todas" e nenhum marcado');
} finally {
    $pdo->prepare('DELETE FROM colaboradores_metadados WHERE origem_metadados = ?')->execute([$origem]);
}

if ($falhas !== []) {
    fwrite(STDERR, "\nFALHAS (" . count($falhas) . "):\n - " . implode("\n - ", $falhas) . "\n");
    exit(1);
}
echo "\nintegration_colaboradores_filtros_multiplos OK\n";

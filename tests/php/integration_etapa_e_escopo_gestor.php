<?php

/**
 * Integração — Etapa E (2026-12): permissões do Gestor, escopo setorial e auditoria dos Setores gerenciados.
 *
 * NÃO altera política: prova o comportamento atual (que a Etapa E decidiu preservar) e as duas correções autorizadas:
 *   (D2) toda alteração de `usuario_setores_gerenciados` é auditada UMA vez, no service, dentro da transação — rejeição,
 *        CSRF inválido ou rollback nunca deixam registro de sucesso;
 *   (D3) Gestor com permissões setoriais e nenhum Setor gerenciado recebe aviso administrativo — nada é revogado.
 *
 * Cada requisição de controller roda num PROCESSO próprio (fixture_requisicao_http.php), porque os gates terminam com
 * exit/403. Fixtures ZZETE-* com limpeza em `finally` (inclusive as linhas de auditoria dos usuários de teste).
 */

require __DIR__ . '/../../app/core/bootstrap.php';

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

$requisitar = static function (int $userId, string $role, string $controller, string $metodo, array $get = [], array $args = [], ?array $post = null): array {
    $cmd = [PHP_BINARY, __DIR__ . '/fixture_requisicao_http.php', (string)$userId, $role, '0', $controller, $metodo, json_encode($get), json_encode($args)];
    if ($post !== null) {
        $cmd[] = json_encode($post);
    }
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $saida = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    $status = 0;
    if (preg_match('/@@STATUS=(\d+)@@\s*$/', $saida, $m)) {
        $status = (int)$m[1];
        $saida = substr($saida, 0, -strlen($m[0]));
    }
    return [$status, $saida];
};

$suffix = substr((string)time(), -4) . (string)random_int(10, 99);
$criados = ['usuarios' => [], 'setores' => [], 'metadados' => []];
$senha = password_hash('irrelevante', PASSWORD_BCRYPT);

$mkSetor = static function (string $codigo, string $nome) use ($pdo, &$criados): int {
    $pdo->prepare(
        "INSERT INTO setores (codigo_setor, nome, descricao_oficial, slug, ativo, situacao_metadados, origem_metadados)
         VALUES (?, ?, ?, ?, 1, 'A', 'zzete-teste')"
    )->execute([$codigo, $nome, $nome, 'zzete-' . strtolower($codigo) . '-' . uniqid()]);
    $id = (int)$pdo->lastInsertId();
    $criados['setores'][] = $id;
    return $id;
};
$mkUsuario = static function (string $nome, string $role) use (&$criados, $senha, $suffix): int {
    static $i = 0;
    $i++;
    $id = User::create("ZZETE {$nome}", "zzete.{$suffix}.{$i}@teste.local", $senha, $role);
    User::setActiveStatus($id, true);
    $criados['usuarios'][] = $id;
    return $id;
};
$conceder = static function (int $usuarioId, string $codigo) use ($pdo): void {
    $permId = (int)$pdo->query('SELECT id FROM permissoes WHERE codigo = ' . $pdo->quote($codigo))->fetchColumn();
    if ($permId <= 0) {
        throw new RuntimeException("Permissão '{$codigo}' não existe no catálogo.");
    }
    $pdo->prepare('INSERT INTO usuario_permissoes (usuario_id, permissao_id) VALUES (?, ?)')->execute([$usuarioId, $permId]);
};
$mkColaborador = static function (string $codigoSetor, string $setorNome, string $nome) use ($pdo, &$criados, $suffix): int {
    static $i = 0;
    $i++;
    $pdo->prepare(
        'INSERT INTO colaboradores_metadados (
            identificador, codigo_empresa, codigo_unidade, numero_contrato, codigo_pessoa, nome, empresa,
            codigo_setor, setor, cargo, codigo_cargo, admissao, ativo, origem_metadados
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)'
    )->execute([
        "ZZETE{$suffix}-{$i}", 'ZZETEEMP', 'UNI', "ZZETEC{$suffix}{$i}", "ZZETEP{$suffix}{$i}", $nome, 'ZZETE Empresa',
        $codigoSetor, $setorNome, 'ZZETE Cargo', 'ZZETECG', date('Y-m-d', strtotime('-200 days')), 'zzete-teste',
    ]);
    $id = (int)$pdo->lastInsertId();
    $criados['metadados'][] = $id;
    return $id;
};
$auditorias = static function (int $alvo, string $acao) use ($pdo): array {
    $stmt = $pdo->prepare('SELECT actor_usuario_id, details, ip FROM auditoria_usuarios WHERE target_usuario_id = ? AND action = ? ORDER BY id');
    $stmt->execute([$alvo, $acao]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
};
$codigosGerenciados = static fn(int $usuarioId): array => (new UsuarioSetoresGerenciadosService())->codigosSetorGerenciadosPor($usuarioId);

try {
    $check(PermissaoPerfilPolicy::gestorAtivo(), '(pré-condição) Perfil Gestor ativo no banco local (ENUM com gestor)');
    $adminId = $mkUsuario('Admin', 'admin');
    $rhId = $mkUsuario('RH', 'rh');

    // ---- fixtures: 3 setores, 1 colaborador em cada --------------------------------------------------------------
    $s1 = $mkSetor("Z1{$suffix}", 'ZZETE Setor Um');
    $s2 = $mkSetor("Z2{$suffix}", 'ZZETE Setor Dois');
    $s3 = $mkSetor("Z3{$suffix}", 'ZZETE Setor Tres');
    $colab1 = $mkColaborador("Z1{$suffix}", 'ZZETE Setor Um', 'ZZETE Pessoa Um');
    $mkColaborador("Z2{$suffix}", 'ZZETE Setor Dois', 'ZZETE Pessoa Dois');
    $colab3 = $mkColaborador("Z3{$suffix}", 'ZZETE Setor Tres', 'ZZETE Pessoa Tres');
    $filtroNome = ['q' => 'ZZETE Pessoa'];

    $gestorUm = $mkUsuario('Gestor Um Setor', 'gestor');
    $gestorMulti = $mkUsuario('Gestor Multi Setores', 'gestor');
    $gestorSemSetor = $mkUsuario('Gestor Sem Setor', 'gestor');
    $gestorSemPermissao = $mkUsuario('Gestor Sem Permissao', 'gestor');
    $viewerDashboard = $mkUsuario('Viewer Dashboard', 'viewer');
    foreach ([$gestorUm, $gestorMulti, $gestorSemSetor] as $g) {
        $conceder($g, 'colaboradores.visualizar');
        $conceder($g, 'avaliacao_experiencia.visualizar');
    }
    $conceder($viewerDashboard, 'dashboard.visualizar');
    $servico = new UsuarioSetoresGerenciadosService();
    $servico->definirSetoresGerenciados($gestorUm, [$s1], $adminId, '127.0.0.1');
    $servico->definirSetoresGerenciados($gestorMulti, [$s1, $s2], $adminId, '127.0.0.1');
    $servico->definirSetoresGerenciados($gestorSemPermissao, [$s1], $adminId, '127.0.0.1');

    // ---- 1) Admin e RH: listagem de colaboradores com escopo total --------------------------------------------------
    foreach (['admin' => $adminId, 'rh' => $rhId] as $role => $uid) {
        [$st, $html] = $requisitar($uid, $role, AdminColaboradoresController::class, 'index', $filtroNome);
        $check($st === 200 && str_contains($html, 'ZZETE Pessoa Um') && str_contains($html, 'ZZETE Pessoa Tres'), "(1) {$role}: /admin/colaboradores mostra colaboradores de todos os setores (status {$st})");
    }

    // ---- 2) Gestor com UM setor: só o próprio setor -------------------------------------------------------------------
    [$st, $html] = $requisitar($gestorUm, 'gestor', AdminColaboradoresController::class, 'index', $filtroNome);
    $check($st === 200 && str_contains($html, 'ZZETE Pessoa Um'), "(2) Gestor com 1 setor vê o colaborador do setor que gerencia (status {$st})");
    $check(!str_contains($html, 'ZZETE Pessoa Dois') && !str_contains($html, 'ZZETE Pessoa Tres'), '(2) Gestor com 1 setor NUNCA vê colaborador de outro setor (nem no HTML)');
    [, $htmlForcado] = $requisitar($gestorUm, 'gestor', AdminColaboradoresController::class, 'index', $filtroNome + ['setor' => 'ZZETE Setor Tres']);
    $check(!str_contains($htmlForcado, 'ZZETE Pessoa Tres'), '(2) Filtrar por um setor que não gerencia não fura o escopo');

    // ---- 3) Gestor com MÚLTIPLOS setores -----------------------------------------------------------------------------
    [$st, $html] = $requisitar($gestorMulti, 'gestor', AdminColaboradoresController::class, 'index', $filtroNome);
    $check($st === 200 && str_contains($html, 'ZZETE Pessoa Um') && str_contains($html, 'ZZETE Pessoa Dois'), "(3) Gestor com 2 setores vê os colaboradores dos dois (status {$st})");
    $check(!str_contains($html, 'ZZETE Pessoa Tres'), '(3) Gestor com 2 setores NUNCA vê o colaborador do terceiro setor');

    // ---- 4) Gestor SEM setores: lista VAZIA (escopo vazio nunca é global) ----------------------------------------------
    // Comportamento atual preservado: o perfil Gestor resolve escopo SETORES (vazio) e a tela abre sem nenhum colaborador.
    [$st, $html] = $requisitar($gestorSemSetor, 'gestor', AdminColaboradoresController::class, 'index', $filtroNome);
    $check(in_array($st, [200, 403], true) && !preg_match('/ZZETE Pessoa (Um|Dois|Tres)/', $html), "(4) Gestor com a permissão e SEM setor gerenciado não vê nenhum colaborador (status {$st})");

    // ---- 5) Colaborador de outro setor: resolvedor central -----------------------------------------------------------
    $escopoUm = EscopoSetorial::resolver($gestorUm);
    $check($escopoUm->permiteColaborador($colab1) && !$escopoUm->permiteColaborador($colab3), '(5) EscopoSetorial do Gestor permite o colaborador do próprio setor e nega o de outro setor');

    // ---- 6) Avaliação de Experiência: com e sem permissão --------------------------------------------------------------
    [$st] = $requisitar($gestorUm, 'gestor', AdminAvaliacoesExperienciaController::class, 'index');
    $check($st === 200, "(6) Gestor COM avaliacao_experiencia.visualizar e setor gerenciado acessa Avaliação de Experiência (status {$st})");
    [$st] = $requisitar($gestorSemPermissao, 'gestor', AdminAvaliacoesExperienciaController::class, 'index');
    $check($st === 403, "(6) Gestor SEM avaliacao_experiencia.visualizar (mesmo com setor gerenciado) recebe 403 (status {$st})");
    $check(AvaliacaoExperienciaService::escopoSetores(['id' => $gestorUm, 'role' => 'gestor']) === ["Z1{$suffix}"], '(6) Escopo da Avaliação de Experiência do Gestor = exatamente os setores gerenciados');

    // ---- 7) People Analytics: lista nominal e CSV continuam só Admin/RH (D1, D4) ---------------------------------------
    [$st, $html] = $requisitar($viewerDashboard, 'viewer', AdminController::class, 'index', ['aba' => 'colaboradores']);
    $check($st === 200 && !str_contains($html, 'data-pa-tabela-colaboradores') && !str_contains($html, 'data-pa-colunas'), "(7) Viewer com dashboard.visualizar abre o People Analytics SEM a listagem nominal nem o seletor de colunas (status {$st})");
    [$st] = $requisitar($viewerDashboard, 'viewer', AdminController::class, 'exportarColaboradores');
    $check($st === 403, "(7) Viewer com dashboard.visualizar recebe 403 no CSV nominal (status {$st})");
    [$st] = $requisitar($gestorUm, 'gestor', AdminController::class, 'index');
    $check($st === 403, "(7) Gestor (colaboradores.visualizar + setor) recebe 403 no People Analytics — colaboradores.visualizar não libera dashboard (status {$st})");
    [$st] = $requisitar($gestorUm, 'gestor', AdminController::class, 'exportarColaboradores');
    $check($st === 403, "(7) Gestor recebe 403 no CSV do People Analytics (status {$st})");
    [$st, $html] = $requisitar($adminId, 'admin', AdminController::class, 'index', ['aba' => 'colaboradores']);
    $check($st === 200 && str_contains($html, 'data-pa-tabela-colaboradores'), "(7) Admin mantém a listagem nominal no People Analytics (status {$st})");
    [$st, $csv] = $requisitar($adminId, 'admin', AdminController::class, 'exportarColaboradores');
    $cabecalho = str_getcsv(trim((string)strtok(preg_replace('/^\xEF\xBB\xBF/', '', $csv), "\n")), ';');
    $check($st === 200 && count($cabecalho) === 12 && in_array('Tempo de Empresa', $cabecalho, true), '(7) CSV do Admin continua com as 12 colunas (' . count($cabecalho) . '), independente do seletor visual');

    // ---- 8) Alteração e revogação de setores pelo endpoint real + auditoria (D2) ------------------------------------
    $antesSucesso = count($auditorias($gestorSemSetor, 'setores_gerenciados_update'));
    [$st] = $requisitar($adminId, 'admin', AdminUsuariosController::class, 'updateSetoresGerenciados', [], [(string)$gestorSemSetor], ['setores_gerenciados' => [$s1, $s3]]);
    $codigos = $codigosGerenciados($gestorSemSetor);
    sort($codigos);
    $check(in_array($st, [200, 302], true) && $codigos === ["Z1{$suffix}", "Z3{$suffix}"], '(8) Admin define 2 setores gerenciados pelo endpoint real — ' . json_encode($codigos));
    $regs = $auditorias($gestorSemSetor, 'setores_gerenciados_update');
    $ultimo = end($regs) ?: [];
    $check(count($regs) === $antesSucesso + 1, '(8) Exatamente 1 registro de auditoria por alteração (sem duplicar controller/service)');
    $check((int)($ultimo['actor_usuario_id'] ?? 0) === $adminId, '(8) Auditoria registra o usuário responsável');
    $check(str_contains((string)($ultimo['details'] ?? ''), 'antes: (nenhum)') && str_contains((string)($ultimo['details'] ?? ''), "depois: Z1{$suffix}, Z3{$suffix}"), '(8) Auditoria registra setores anteriores e posteriores — ' . ($ultimo['details'] ?? ''));
    $check(($ultimo['ip'] ?? '') !== '', '(8) Auditoria registra a origem (IP)');

    [$st, $html] = $requisitar($gestorSemSetor, 'gestor', AdminColaboradoresController::class, 'index', $filtroNome);
    $check($st === 200 && str_contains($html, 'ZZETE Pessoa Tres') && !str_contains($html, 'ZZETE Pessoa Dois'), '(8) Após a alteração, o escopo do Gestor reflete os novos setores imediatamente');

    [$st] = $requisitar($adminId, 'admin', AdminUsuariosController::class, 'updateSetoresGerenciados', [], [(string)$gestorSemSetor], ['setores_gerenciados' => []]);
    $check($codigosGerenciados($gestorSemSetor) === [], '(8) Revogação (lista vazia) remove todos os setores gerenciados');
    $regs = $auditorias($gestorSemSetor, 'setores_gerenciados_update');
    $check(str_contains((string)(end($regs)['details'] ?? ''), 'depois: (nenhum)'), '(8) Revogação também é auditada (depois: nenhum)');
    [$st, $html] = $requisitar($gestorSemSetor, 'gestor', AdminColaboradoresController::class, 'index', $filtroNome);
    $check(!preg_match('/ZZETE Pessoa (Um|Dois|Tres)/', $html), "(8) Após a revogação, o Gestor deixa de ver qualquer colaborador (status {$st})");

    // ---- 9) CSRF inválido: nada muda e nada é auditado ------------------------------------------------------------------
    $totalAntes = count($auditorias($gestorUm, 'setores_gerenciados_update'));
    [$st] = $requisitar($adminId, 'admin', AdminUsuariosController::class, 'updateSetoresGerenciados', [], [(string)$gestorUm], ['setores_gerenciados' => [$s2, $s3], 'csrf' => 'token-invalido']);
    $check($st === 400, "(9) CSRF inválido é recusado (status {$st})");
    $check($codigosGerenciados($gestorUm) === ["Z1{$suffix}"], '(9) CSRF inválido não altera os setores gerenciados');
    $check(count($auditorias($gestorUm, 'setores_gerenciados_update')) === $totalAntes, '(9) CSRF inválido não gera registro de alteração');

    // ---- 10) Seleção inválida e rollback: nenhum registro de sucesso ----------------------------------------------------
    $totalAntes = count($auditorias($gestorUm, 'setores_gerenciados_update'));
    $r = $servico->definirSetoresGerenciados($gestorUm, [$s2, 999999999], $adminId, '127.0.0.1');
    $check(($r['ok'] ?? true) === false && $codigosGerenciados($gestorUm) === ["Z1{$suffix}"], '(10) Setor fora do catálogo: operação recusada, nada alterado');
    $check(count($auditorias($gestorUm, 'setores_gerenciados_update')) === $totalAntes && count($auditorias($gestorUm, 'blocked_setores_gerenciados_update')) === 1, '(10) Recusa auditada como blocked_*, nunca como sucesso');

    $pdo->beginTransaction();
    $servico->definirSetoresGerenciados($gestorUm, [$s2], $adminId, '127.0.0.1');
    $pdo->rollBack();
    $check($codigosGerenciados($gestorUm) === ["Z1{$suffix}"] && count($auditorias($gestorUm, 'setores_gerenciados_update')) === $totalAntes, '(10) Transação desfeita: setores intactos e NENHUM registro de sucesso sobrevive (auditoria dentro da transação)');

    // ---- 11) Aviso de configuração incompleta (D3): só diagnóstico, nada revogado ----------------------------------------
    $codigosSemSetor = Authorization::codigosGravados($gestorSemSetor);
    $afetadas = UsuarioSetoresGerenciadosService::permissoesSemEscopo('gestor', $codigosSemSetor, 0);
    $check($afetadas === ['avaliacao_experiencia.visualizar', 'colaboradores.visualizar'], '(11) Gestor sem setores: permissões setoriais sem efeito identificadas — ' . json_encode($afetadas));
    $check(UsuarioSetoresGerenciadosService::permissoesSemEscopo('gestor', $codigosSemSetor, 1) === [], '(11) Com ao menos 1 setor, não há aviso');
    $check(UsuarioSetoresGerenciadosService::permissoesSemEscopo('viewer', $codigosSemSetor, 0) === [] && UsuarioSetoresGerenciadosService::permissoesSemEscopo('rh', $codigosSemSetor, 0) === [], '(11) Aviso é só para o perfil Gestor');
    $check(UsuarioSetoresGerenciadosService::permissoesSemEscopo('gestor', ['dashboard.visualizar', 'colaboradores.editar'], 0) === [], '(11) Permissões não setoriais ou bloqueadas pela política não entram no aviso');
    [$st, $html] = $requisitar($adminId, 'admin', AdminUsuariosController::class, 'show', [], [(string)$gestorSemSetor]);
    $check($st === 200 && str_contains($html, 'data-escopo-incompleto') && str_contains($html, 'colaboradores.visualizar'), "(11) Tela do usuário (Admin) mostra o aviso com as permissões afetadas (status {$st})");
    [$st, $html] = $requisitar($rhId, 'rh', AdminUsuariosController::class, 'show', [], [(string)$gestorSemSetor]);
    $check($st === 200 && str_contains($html, 'data-escopo-incompleto'), "(11) RH também vê o aviso (é quem configura os setores) (status {$st})");
    [, $html] = $requisitar($adminId, 'admin', AdminUsuariosController::class, 'show', [], [(string)$gestorUm]);
    $check(!str_contains($html, 'data-escopo-incompleto'), '(11) Gestor com setor configurado: sem aviso');
    $check(Authorization::codigosGravados($gestorSemSetor) === $codigosSemSetor, '(11) Exibir o aviso não revoga nem altera nenhuma permissão');

    if ($falhas !== []) {
        throw new RuntimeException(count($falhas) . ' verificação(ões) falharam.');
    }
    echo "\nETAPA_E_ESCOPO_GESTOR_OK\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (!empty($criados['metadados'])) {
        $ph = implode(',', array_fill(0, count($criados['metadados']), '?'));
        $pdo->prepare("DELETE FROM colaboradores_metadados WHERE id IN ($ph)")->execute($criados['metadados']);
    }
    if (!empty($criados['usuarios'])) {
        $ph = implode(',', array_fill(0, count($criados['usuarios']), '?'));
        $pdo->prepare("DELETE FROM auditoria_usuarios WHERE target_usuario_id IN ($ph) OR actor_usuario_id IN ($ph)")->execute(array_merge($criados['usuarios'], $criados['usuarios']));
        $pdo->prepare("DELETE FROM usuario_setores_gerenciados WHERE usuario_id IN ($ph)")->execute($criados['usuarios']);
        $pdo->prepare("DELETE FROM usuario_permissoes WHERE usuario_id IN ($ph)")->execute($criados['usuarios']);
        $pdo->prepare("DELETE FROM usuarios WHERE id IN ($ph)")->execute($criados['usuarios']);
    }
    if (!empty($criados['setores'])) {
        $ph = implode(',', array_fill(0, count($criados['setores']), '?'));
        $pdo->prepare("DELETE FROM setores WHERE id IN ($ph)")->execute($criados['setores']);
    }
}

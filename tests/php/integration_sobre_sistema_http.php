<?php

/**
 * Integração HTTP — "Sobre o sistema", notas de versão, rodapé e endpoint de verificação, por perfil (Admin/RH/Gestor/Viewer),
 * acesso direto às rotas, CSRF, limite de frequência e ausência de informação técnica para quem não é Admin.
 * Roda cada ação em processo próprio (fixture_requisicao_http.php). Não faz chamada de rede (sem token configurado nos testes).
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
$raiz = dirname(__DIR__, 2);

$req = static function (int $uid, string $role, string $controller, string $metodo, array $get = [], ?array $post = null): array {
    $args = [PHP_BINARY, __DIR__ . '/fixture_requisicao_http.php', (string)$uid, $role, '0', $controller, $metodo, json_encode($get ?: new stdClass()), '[]'];
    if ($post !== null) {
        $args[] = json_encode($post ?: new stdClass());
    }
    $p = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($p);
    preg_match('/@@STATUS=(\d+)@@/', $out, $m);
    return ['status' => (int)($m[1] ?? 0), 'corpo' => preg_replace('/\n@@STATUS=\d+@@$/', '', $out)];
};

$uid = User::create('ZZSOBRE Admin', 'zzsobre.' . bin2hex(random_bytes(3)) . '@teste.local', password_hash('irrelevante', PASSWORD_BCRYPT), 'admin');
User::setActiveStatus($uid, true);
VersaoPublicadaService::limparMemo();
$hashLocal = (string)(VersaoPublicadaService::atual()['hash'] ?? '');
$versaoFuncional = (string)(ReleaseNotesService::atual()['versao'] ?? '');
$cfg = Config::get();
$segredos = array_filter([(string)($cfg['database']['pass'] ?? ''), (string)($cfg['database']['dsn'] ?? ''), (string)($cfg['metadados_sync']['shared_secret'] ?? '')], static fn($v) => strlen($v) >= 6);
$vazaSegredo = static function (string $t) use ($segredos): bool {
    foreach ($segredos as $s) {
        if (str_contains($t, $s)) {
            return true;
        }
    }
    return (bool)preg_match('/ghp_|github_pat_|Bearer |Authorization/i', $t);
};

try {
    $check($versaoFuncional !== '', 'pré-condição: manifesto local fornece a versão funcional instalada (' . $versaoFuncional . ')');

    // ---- Admin ----
    $a = $req($uid, 'admin', 'AdminSobreController', 'index');
    $check($a['status'] === 200 && str_contains($a['corpo'], 'Sobre o sistema') && str_contains($a['corpo'], 'Portal RH Madeplant') && str_contains($a['corpo'], 'Sistema de Gestão de Recursos Humanos'), '(Admin) visão geral renderiza identidade do Portal');
    $check(str_contains($a['corpo'], 'Consulte a versão instalada, acompanhe as atualizações e conheça as novidades do Portal RH.'), '(Admin) descrição prevista da página');
    $check(preg_match('/data-campo="versao-instalada">' . preg_quote($versaoFuncional, '/') . '</', $a['corpo']) === 1 && str_contains($a['corpo'], 'Verificar atualizações') && str_contains($a['corpo'], 'data-hash-completo') && str_contains($a['corpo'], 'data-campo="origem"'), '(Admin) versão instalada, botão Verificar, hash completo expansível e origem da identificação');
    $check(preg_match('/data-estado="cinza"/', $a['corpo']) === 1 && str_contains($a['corpo'], 'Verificação indisponível'), '(Admin) sem token configurado: estado cinza "Verificação indisponível"');
    $check(str_contains($a['corpo'], 'data-app-rodape') && str_contains($a['corpo'], 'data-rodape-estado') && str_contains($a['corpo'], 'v' . $versaoFuncional), '(Admin) rodapé com versão e indicador de atualização');
    $check(!$vazaSegredo($a['corpo']), '(Admin) visão geral sem segredo/token/DSN');
    $n = $req($uid, 'admin', 'AdminSobreController', 'index', ['aba' => 'notas']);
    $check($n['status'] === 200 && str_contains($n['corpo'], 'data-notas-versao') && str_contains($n['corpo'], 'data-release-instalada="1"'), '(Admin) aba Notas de versão com a versão instalada em destaque');
    $pos = [];
    foreach (ReleaseNotesService::carregar()['releases'] as $r) {
        $pos[] = strpos($n['corpo'], 'data-release="' . $r['versao'] . '"');
    }
    $sorted = $pos;
    sort($sorted);
    $check(!in_array(false, $pos, true) && $pos === $sorted, '(Admin) notas listadas em ordem decrescente de versão');
    $t = $req($uid, 'admin', 'AdminSobreController', 'index', ['aba' => 'tecnico']);
    $check($t['status'] === 200 && str_contains($t['corpo'], 'Copiar informações técnicas') && str_contains($t['corpo'], 'data-texto-copia') && str_contains($t['corpo'], 'Commit instalado'), '(Admin) informações técnicas e botão de cópia');
    $check(!$vazaSegredo($t['corpo']) && !preg_match('/mysql:host|[A-Za-z]:\\\\Users|\/home\//i', $t['corpo']), '(Admin) informações técnicas sem senha/DSN/token/caminho absoluto');
    $check(str_contains($t['corpo'], 'Fuso horário de apresentação') && str_contains($t['corpo'], 'America/Campo_Grande (UTC−04:00)') && str_contains($t['corpo'], 'Fuso horário interno do PHP') && str_contains($t['corpo'], 'Fuso horário da sessão do banco') && str_contains($t['corpo'], 'Data/hora local da aplicação') && str_contains($t['corpo'], 'Data/hora UTC do banco') && str_contains($t['corpo'], 'Diferença entre os relógios'), '(Admin) diagnóstico de relógios: fusos, horas locais/UTC e diferença entre aplicação e banco');
    $check(!str_contains($t['corpo'], 'Data/hora da aplicação') && !str_contains($t['corpo'], 'Fuso horário da aplicação'), '(Admin) rótulos ambíguos antigos (UTC apresentado como horário da aplicação) não existem mais');
    $x = $req($uid, 'admin', 'AdminSobreController', 'index', ['aba' => '../../etc/passwd<script>']);
    $check($x['status'] === 200 && str_contains($x['corpo'], 'data-visao-geral') && !str_contains($x['corpo'], '<script>alert'), '(Admin) aba inválida cai na visão geral');

    // ---- demais perfis: rota técnica barrada; notas liberadas sem dado técnico ----
    foreach (['rh', 'gestor', 'viewer'] as $perfil) {
        $s = $req($uid, $perfil, 'AdminSobreController', 'index');
        $check($s['status'] === 403 && !str_contains($s['corpo'], 'Visão geral') && !str_contains($s['corpo'], $hashLocal === '' ? 'zz-sem-hash' : substr($hashLocal, 0, 7)), "({$perfil}) /admin/configuracoes/sobre → 403, sem conteúdo");
        $st = $req($uid, $perfil, 'AdminSobreController', 'index', ['aba' => 'tecnico']);
        $check($st['status'] === 403 && !str_contains($st['corpo'], 'Commit instalado'), "({$perfil}) aba técnica por acesso direto → 403");
        $v = $req($uid, $perfil, 'AdminSobreController', 'verificar', [], ['forcar' => '1']);
        $check($v['status'] === 403 && !str_contains($v['corpo'], '"ok":true'), "({$perfil}) POST de verificação → 403");
        $nv = $req($uid, $perfil, 'AdminSobreController', 'novidades');
        $c = $nv['corpo'];
        $check($nv['status'] === 200 && str_contains($c, 'Novidades do Portal') && str_contains($c, 'data-notas-versao') && str_contains($c, 'v' . $versaoFuncional), "({$perfil}) /admin/novidades libera versão funcional e notas");
        $tecnico = ['Fuso horário', 'Data/hora UTC', 'Diferença entre os relógios', 'Commit instalado', 'Commit remoto', 'Verificar atualizações', 'data-url-verificar', 'data-rodape-estado', 'Versão detectada em', 'Origem da', 'Branch de deploy', 'api.github.com', 'Fontes divergentes'];
        $vazou = array_values(array_filter($tecnico, static fn($k) => str_contains($c, $k)));
        $check($vazou === [] && ($hashLocal === '' || !str_contains($c, substr($hashLocal, 0, 7))) && !$vazaSegredo($c), "({$perfil}) HTML sem nenhuma informação técnica restrita (hash, commit, estado de deploy, GitHub)" . ($vazou ? ' — vazou: ' . implode(',', $vazou) : ''));
        $check(str_contains($c, 'data-app-rodape') && preg_match('/data-rodape-versao="1"[^>]*>v' . preg_quote($versaoFuncional, '/') . '</', $c) === 1 && str_contains($c, '/admin/novidades'), "({$perfil}) rodapé com versão funcional apontando para as novidades");
    }

    // ---- endpoint de verificação (Admin) ----
    $ruim = $req($uid, 'admin', 'AdminSobreController', 'verificar', [], ['csrf' => 'invalido', 'forcar' => '1']);
    $check($ruim['status'] === 403 && str_contains($ruim['corpo'], 'Sessão expirada') && !str_contains($ruim['corpo'], '"estado"'), '(CSRF) token inválido → 403 sem estado');
    $ok = $req($uid, 'admin', 'AdminSobreController', 'verificar', [], ['forcar' => '0']);
    $j = json_decode($ok['corpo'], true);
    $check($ok['status'] === 200 && is_array($j) && ($j['ok'] ?? false) === true && ($j['estado']['chave'] ?? '') === 'cinza' && isset($j['estado_html'], $j['instalada']['hash']), '(Admin) POST de verificação devolve JSON do estado');
    $check(!$vazaSegredo($ok['corpo']) && !isset($j['config']) && !isset($j['token']) && !str_contains($ok['corpo'], 'token'), '(Admin) JSON sem token nem configuração interna');
    $limitado = false;
    for ($i = 0; $i < 8 && !$limitado; $i++) {
        $r = $req($uid, 'admin', 'AdminSobreController', 'verificar', [], ['forcar' => '1']);
        $limitado = $r['status'] === 429;
    }
    $check($limitado, '(limite de frequência) verificações manuais em excesso → 429');
    $ruidoGet = $req($uid, 'admin', 'AdminSobreController', 'index', ['repo' => 'outro/repo', 'branch' => 'x', 'token' => 'abc']);
    $check($ruidoGet['status'] === 200 && !str_contains($ruidoGet['corpo'], 'outro/repo'), '(entrada) parâmetros de repo/branch/token na URL são ignorados');

    // ---- Manual por perfil: dados técnicos só no servidor do Admin ----
    $mAdmin = $req($uid, 'admin', 'AdminManualController', 'index')['corpo'];
    $check(str_contains($mAdmin, 'data-manual-versao>') && ($hashLocal === '' || str_contains($mAdmin, 'git-' . substr($hashLocal, 0, 7))) && str_contains($mAdmin, 'Data do commit') && str_contains($mAdmin, 'data-manual-link-sobre'), '(Manual/Admin) versão funcional, hash abreviado, data do commit e link para Sobre o sistema');
    foreach (['rh', 'viewer'] as $perfil) {
        $mp = $req($uid, $perfil, 'AdminManualController', 'index');
        $c = $mp['corpo'];
        $vazou = array_values(array_filter(['data-manual-versao>', 'data-manual-atualizacao', 'Data do commit', 'Versão publicada', 'git-', 'Detalhes técnicos', '/admin/configuracoes/sobre', 'GitHub', 'branch'], static fn($k) => str_contains($c, $k)));
        $check($mp['status'] === 200 && $vazou === [] && ($hashLocal === '' || !str_contains($c, substr($hashLocal, 0, 7))) && str_contains($c, 'data-manual-versao-funcional>' . $versaoFuncional) && str_contains($c, 'data-manual-link-notas') && str_contains($c, '/admin/novidades'), "(Manual/{$perfil}) só versão funcional + link para as notas; nada técnico no HTML" . ($vazou ? ' — vazou: ' . implode(',', $vazou) : ''));
    }
    $mg = $req($uid, 'gestor', 'AdminManualController', 'index');
    $check($mg['status'] === 403, '(Manual/gestor) comportamento anterior preservado (403)');

    // ---- marcar notas como lidas (por usuário) ----
    $marca = static fn(string $perfil, array $post, int $quem) => $req($quem, $perfil, 'AdminSobreController', 'marcarLida', [], $post);
    $dash = $req($uid, 'viewer', 'AdminCentralController', 'index');
    $check($dash['status'] === 200 && !str_contains($dash['corpo'], 'data-marcar-lida') && str_contains($dash['corpo'], 'data-rodape-novidade'), '(marcador) abrir o dashboard NÃO marca como lido; o marcador segue no rodapé');
    $n1 = $req($uid, 'viewer', 'AdminSobreController', 'novidades');
    $check(str_contains($n1['corpo'], 'data-marcar-lida="' . $versaoFuncional . '"') && str_contains($n1['corpo'], 'data-url-marcar='), '(marcador) página de notas declara a versão a marcar (a gravação é um POST com CSRF)');
    $r = $marca('viewer', ['csrf' => 'invalido', 'versao' => $versaoFuncional], $uid);
    $check($r['status'] === 403, '(CSRF) marcar-lida sem token válido → 403');
    $r = $marca('viewer', ['versao' => '2099.01.01.1'], $uid);
    $check($r['status'] === 422, '(versão futura/inexistente) → 422');
    $r = $marca('viewer', ['versao' => "x'; DROP TABLE usuarios;--"], $uid);
    $check($r['status'] === 422 && Database::conn()->query('SELECT COUNT(*) FROM usuarios')->fetchColumn() >= 1, '(versão maliciosa) → 422 e nada executado');
    $r = $marca('viewer', ['versao' => $versaoFuncional], $uid);
    $j = json_decode($r['corpo'], true);
    $check($r['status'] === 200 && ($j['resultado'] ?? '') === 'cookie' && !str_contains($r['corpo'], $versaoFuncional . '"') , '(antes da migration) sem a coluna: fallback por navegador, resposta 200 e sem erro SQL');
    $semCol = $req($uid, 'viewer', 'AdminSobreController', 'novidades');
    $check($semCol['status'] === 200 && str_contains($semCol['corpo'], 'data-notas-versao'), '(antes da migration) notas e rodapé continuam acessíveis');

    // com a coluna (banco de TESTE isolado): migration aplicada pelo próprio teste e desfeita no fim
    $nomeBanco = (string)Database::conn()->query('SELECT DATABASE()')->fetchColumn();
    if (preg_match('/^(rhm_p0|zz|test)/i', $nomeBanco) === 1) {
        $sqlMig = static function (string $arq): void {
            $sql = preg_replace('/^\s*--.*$/m', '', (string)file_get_contents($arq));
            foreach (array_filter(array_map('trim', explode(';', (string)$sql))) as $st) {
                Database::conn()->exec($st);
            }
            NotasVersaoVistaService::limparMemo();
            @unlink((defined('STORAGE_PATH') ? STORAGE_PATH : dirname(__DIR__, 2) . '/storage') . '/versao/coluna-notas.json');
        };
        $sqlMig($raiz . '/database/migrations/2026-12-18-usuarios-notas-versao-vista.sql');
        try {
            $outro = User::create('ZZSOBRE Outro', 'zzsobre.o.' . bin2hex(random_bytes(3)) . '@teste.local', password_hash('irrelevante', PASSWORD_BCRYPT), 'viewer');
            User::setActiveStatus($outro, true);
            $valor = static function (int $id): ?string {
                $v = Database::conn()->query('SELECT notas_versao_vista FROM usuarios WHERE id = ' . $id)->fetchColumn();
                return $v === false || $v === null ? null : (string)$v;
            };
            $antes = $req($uid, 'viewer', 'AdminSobreController', 'novidades');
            $check(str_contains($antes['corpo'], 'data-rodape-novidade') && str_contains($antes['corpo'], 'data-marcar-lida'), '(com a coluna) antes da leitura: marcador no rodapé e gravação pendente');
            // tentativa de alterar a preferência de OUTRO usuário: o servidor usa sempre o usuário da sessão e ignora id informado
            $r = $marca('viewer', ['versao' => $versaoFuncional, 'usuario_id' => (string)$outro, 'user_id' => (string)$outro, 'id' => (string)$outro], $uid);
            $j = json_decode($r['corpo'], true);
            $check($r['status'] === 200 && ($j['resultado'] ?? '') === 'gravado' && $valor($uid) === $versaoFuncional && $valor($outro) === null, '(outro usuário) leitura gravada só para o usuário da sessão; o id informado no POST é ignorado');
            $r = $marca('viewer', ['versao' => $versaoFuncional], $uid);
            $check((json_decode($r['corpo'], true)['resultado'] ?? '') === 'ja_lido', '(sem regravação) segunda marcação da mesma versão não grava de novo');
            $depois = $req($uid, 'viewer', 'AdminSobreController', 'novidades');
            $check(!str_contains($depois['corpo'], 'data-rodape-novidade') && !str_contains($depois['corpo'], 'data-marcar-lida'), '(depois da leitura) marcador some em qualquer dispositivo (vem do banco) e a página não pede nova gravação');
            $dOutro = $req($outro, 'viewer', 'AdminCentralController', 'index');
            $check(str_contains($dOutro['corpo'], 'data-rodape-novidade'), '(usuários diferentes) o outro usuário ainda vê o marcador');
            Database::conn()->prepare('UPDATE usuarios SET notas_versao_vista = ? WHERE id = ?')->execute(['2099.01.01.1', $uid]);
            $r = $marca('viewer', ['versao' => $versaoFuncional], $uid);
            $check((json_decode($r['corpo'], true)['resultado'] ?? '') === 'ja_lido' && $valor($uid) === '2099.01.01.1', '(rollback de versão) leitura nunca regride para uma versão menor');
            $check(!str_contains($req($uid, 'viewer', 'AdminCentralController', 'index')['corpo'], 'data-rodape-novidade'), '(rollback de versão) sem marcador quando já viu versão igual ou superior');
        } finally {
            if (isset($outro)) {
                Database::conn()->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$outro]);
            }
            $sqlMig($raiz . '/database/migrations/2026-12-18-usuarios-notas-versao-vista-rollback.sql');
        }
    } else {
        echo "  [info] banco '{$nomeBanco}' não é de teste: bloco com a coluna não executado\n";
    }

    // ---- resiliência: manifesto inválido / serviço de versões quebrado nunca derrubam o Portal ----
    $manifesto = $raiz . '/app/resources/releases.json';
    $dirVersao = (defined('STORAGE_PATH') ? STORAGE_PATH : $raiz . '/storage') . '/versao';
    $original = (string)file_get_contents($manifesto);
    $guardados = [];
    try {
        file_put_contents($manifesto, '{ isto não é json');
        foreach (['admin', 'rh', 'viewer'] as $perfil) {
            $p = $req($uid, $perfil, 'AdminCentralController', 'index');
            $check($p['status'] === 200 && str_contains($p['corpo'], 'data-app-rodape') && str_contains($p['corpo'], 'Versão não disponível') && !str_contains($p['corpo'], 'Fatal') && !str_contains($p['corpo'], 'Warning'), "(manifesto inválido/{$perfil}) Portal responde 200; rodapé mostra \"Versão não disponível\"");
        }
        $nv = $req($uid, 'viewer', 'AdminSobreController', 'novidades');
        $check($nv['status'] === 200 && str_contains($nv['corpo'], 'data-notas-vazio'), '(manifesto inválido) página de novidades mostra estado vazio, sem erro');
        $ad = $req($uid, 'admin', 'AdminSobreController', 'index');
        $check($ad['status'] === 200 && str_contains($ad['corpo'], 'Não disponível'), '(manifesto inválido) Sobre mostra "Não disponível" em vez de inventar versão');
        unlink($manifesto);
        $p = $req($uid, 'viewer', 'AdminCentralController', 'index');
        $check($p['status'] === 200 && str_contains($p['corpo'], 'Versão não disponível'), '(manifesto ausente) Portal segue funcionando');
    } finally {
        file_put_contents($manifesto, $original);
    }
    foreach (['deteccao.json', 'github-cache.json', 'coluna-notas.json'] as $arq) {
        $guardados[$arq] = is_file($dirVersao . '/' . $arq) ? (string)file_get_contents($dirVersao . '/' . $arq) : null;
        file_put_contents($dirVersao . '/' . $arq, "\x00\x01{lixo");
    }
    try {
        foreach (['admin', 'viewer'] as $perfil) {
            $p = $req($uid, $perfil, 'AdminCentralController', 'index');
            $check($p['status'] === 200 && str_contains($p['corpo'], 'data-app-rodape') && !str_contains($p['corpo'], 'Fatal error') && !str_contains($p['corpo'], 'Warning:'), "(arquivos de versão corrompidos/{$perfil}) Portal responde 200 com rodapé");
        }
        $ad = $req($uid, 'admin', 'AdminSobreController', 'index');
        $check($ad['status'] === 200 && str_contains($ad['corpo'], 'Verificação indisponível'), '(cache corrompido) Sobre responde 200 em estado "Verificação indisponível"');
    } finally {
        foreach ($guardados as $arq => $conteudo) {
            if ($conteudo === null) {
                @unlink($dirVersao . '/' . $arq);
            } else {
                file_put_contents($dirVersao . '/' . $arq, $conteudo);
            }
        }
    }

    // ---- rodapé: só no AppShell; nenhuma página pública o inclui ----
    $usos = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz . '/app/views', FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile() && str_ends_with($f->getFilename(), '.php') && str_contains((string)file_get_contents($f->getPathname()), 'rodape-app.php')) {
            $usos[] = str_replace('\\', '/', substr($f->getPathname(), strlen($raiz) + 1));
        }
    }
    sort($usos);
    $check($usos === ['app/views/layouts/app-shell.php'], '(rodapé) incluído apenas pelo layout administrativo (público, login, candidatura, PDFs ficam de fora): ' . implode(',', $usos));
    $semFooter = true;
    foreach (['layouts/main.php', 'layouts/publico-seguro.php'] as $l) {
        $semFooter = $semFooter && !str_contains((string)file_get_contents($raiz . '/app/views/' . $l), 'app-rodape');
    }
    $check($semFooter, '(rodapé) layouts públicos não têm o rodapé administrativo');
    $css = (string)file_get_contents($raiz . '/assets/tailwind-input.css');
    $check(str_contains($css, 'env(safe-area-inset-bottom') && str_contains($css, '--rodape-app-h') && str_contains($css, '@media print'), '(rodapé) safe-area, variável de altura compartilhada e exclusão na impressão');

    // ---- Manual preservado ----
    $m = $req($uid, 'admin', 'AdminManualController', 'index');
    $check($m['status'] === 200 && str_contains($m['corpo'], 'data-manual-versao>') && str_contains($m['corpo'], 'data-manual-atualizacao>') && str_contains($m['corpo'], 'https://wa.me/5567993256260') && str_contains($m['corpo'], 'data-manual-versao-funcional>' . $versaoFuncional), '(Manual) preservado: versão publicada, data, WhatsApp e agora a versão do Portal pela fonte única');
} finally {
    Database::conn()->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$uid]);
}

if ($falhas !== []) {
    fwrite(STDERR, "\nFALHAS (" . count($falhas) . ")\n");
    exit(1);
}
echo "\nOK\n";

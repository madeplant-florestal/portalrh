<?php

/**
 * Unitário — versão funcional (CalVer), manifesto de notas, estados da atualização, registro de primeira detecção e sanitização das
 * informações técnicas. Sem rede, sem banco (exceto a leitura do estado de conexão na whitelist, com PDO falso).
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
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zzsv_' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$apagar = static function (string $d) use (&$apagar): void {
    if (!is_dir($d)) {
        return;
    }
    foreach (scandir($d) as $f) {
        if ($f !== '.' && $f !== '..') {
            is_dir("$d/$f") ? $apagar("$d/$f") : @unlink("$d/$f");
        }
    }
    @rmdir($d);
};
$rel = static fn(string $v, string $d, array $extra = []): array => $extra + ['versao' => $v, 'data' => $d, 'titulo' => 'T ' . $v, 'resumo' => 'r', 'alteracoes' => [['modulo' => 'M', 'tipo' => 'novidade', 'descricao' => 'd']]];
$man = static fn(array $r): string => json_encode(['releases' => $r], JSON_UNESCAPED_UNICODE);

try {
    // ---- CalVer ----
    $check(ReleaseNotesService::versaoValida('2026.12.18.1') && ReleaseNotesService::versaoValida('2026.12.18.10') && ReleaseNotesService::versaoValida('2026.12.18.123'), '(CalVer) formatos válidos, inclusive N > 9');
    $check(!ReleaseNotesService::versaoValida('2026.12.18.0') && !ReleaseNotesService::versaoValida('2026.12.18') && !ReleaseNotesService::versaoValida('2026.13.01.1') && !ReleaseNotesService::versaoValida('2026.12.32.1') && !ReleaseNotesService::versaoValida('git-abc1234') && !ReleaseNotesService::versaoValida('2026.1.8.1'), '(CalVer) rejeita N=0, sem N, mês/dia inválidos, hash e zeros ausentes');
    $check(ReleaseNotesService::versaoValida('2028.02.29.1') && !ReleaseNotesService::versaoValida('2026.02.29.1') && !ReleaseNotesService::versaoValida('2100.02.29.1'), '(bissexto) 29/02 só em ano bissexto (2028 sim; 2026 e 2100 não)');
    $check(ReleaseNotesService::comparar('2026.12.18.10', '2026.12.18.9') > 0 && ReleaseNotesService::comparar('2027.01.01.1', '2026.12.31.99') > 0 && ReleaseNotesService::comparar('2026.12.18.2', '2026.12.18.2') === 0, '(ordem) comparação numérica: .10 > .9; virada de ano; igualdade');
    $check(ReleaseNotesService::proximaVersao('2026-12-18', []) === '2026.12.18.1' && ReleaseNotesService::proximaVersao('2026-12-18', ['2026.12.18.1', '2026.12.18.9', '2026.12.17.50']) === '2026.12.18.10' && ReleaseNotesService::proximaVersao('2028-02-29', ['2028.02.28.3']) === '2028.02.29.1', '(sequência) N sequencial por dia, >9 por dia e 29/02 bissexto');
    $erroData = false;
    try {
        ReleaseNotesService::proximaVersao('2026-02-29', []);
    } catch (InvalidArgumentException) {
        $erroData = true;
    }
    $check($erroData, '(bissexto) 29/02/2026 é rejeitada ao gerar a próxima versão');

    // ---- manifesto ----
    $m = ReleaseNotesService::deJson($man([$rel('2026.12.18.9', '2026-12-18'), $rel('2026.12.18.10', '2026-12-18'), $rel('2026.12.17.2', '2026-12-17'), $rel('2028.02.29.1', '2028-02-29')]));
    $check(array_column($m['releases'], 'versao') === ['2028.02.29.1', '2026.12.18.10', '2026.12.18.9', '2026.12.17.2'] && $m['erro'] === null, '(manifesto) notas em ordem decrescente numérica (.10 antes de .9)');
    $m = ReleaseNotesService::deJson($man([$rel('2026.12.18.1', '2026-12-18'), $rel('2026.12.18.1', '2026-12-18'), $rel('2026.12.18.2', '2026-12-17'), $rel('lixo', '2026-12-18'), $rel('2026.12.18.3', '2026-12-18', ['alteracoes' => [['modulo' => 'M', 'tipo' => 'inexistente', 'descricao' => 'd']]]), 'texto']));
    $check(count($m['releases']) === 1 && $m['descartadas'] === 5 && $m['erro'] === null, '(manifesto) descarta duplicada, data ≠ versão, versão inválida, tipo inválido e entrada não-objeto; mantém a válida');
    foreach (['', '{', '[]', '{"releases":"x"}', '{"releases":[]}', '{"releases":[{"versao":"x"}]}'] as $ruim) {
        $r = ReleaseNotesService::deJson($ruim);
        if ($r['erro'] !== 'manifesto_invalido' || $r['releases'] !== []) {
            $check(false, '(manifesto inválido) deveria falhar: ' . var_export($ruim, true));
        }
    }
    $check(true, '(manifesto inválido) JSON quebrado/vazio/sem releases/sem nenhuma entrada válida → erro, sem exceção');
    $check(ReleaseNotesService::carregar($tmp . '/nao-existe.json')['erro'] === 'manifesto_ausente' && ReleaseNotesService::atual($tmp . '/nao-existe.json') === null, '(manifesto ausente) sem arquivo: erro neutro e versão nula (telas mostram "Não disponível")');
    file_put_contents($tmp . '/grande.json', str_repeat(' ', 300000));
    $check(ReleaseNotesService::carregar($tmp . '/grande.json')['erro'] === 'manifesto_invalido', '(manifesto) arquivo acima do limite é recusado');
    $real = ReleaseNotesService::carregar(ReleaseNotesService::caminhoPadrao());
    $check($real['erro'] === null && $real['descartadas'] === 0 && count($real['releases']) >= 8, '(manifesto real) válido, sem entradas descartadas, com o histórico inicial');
    $json = (string)file_get_contents(ReleaseNotesService::caminhoPadrao());
    $check(!preg_match('/\b[0-9a-f]{7,40}\b/', preg_replace('/\d{4}\.\d{2}\.\d{2}\.\d+|\d{4}-\d{2}-\d{2}/', '', $json)), '(manifesto real) não armazena hash de commit');
    $proibidas = '/\b(sql|migration|migrations|token|senha|password|collation|stack ?trace|commit|hash|php|pdo|csrf|xss|injection|injeção|cpf|salário)\b/iu';
    $textos = '';
    foreach ($real['releases'] as $r) {
        $textos .= ' ' . $r['titulo'] . ' ' . $r['resumo'] . ' ' . implode(' ', array_column($r['alteracoes'], 'descricao'));
    }
    $check(preg_match($proibidas, $textos) !== 1, '(notas) linguagem de usuário: sem hash/SQL/migration/token/CPF/termos técnicos nas notas reais');
    $check(count($real['releases']) === count(array_unique(array_column($real['releases'], 'versao'))) && $real['releases'][0]['versao'] === ReleaseNotesService::atual()['versao'], '(manifesto real) versões únicas; a mais recente é a instalada');

    // ---- estados ----
    $agora = new DateTimeImmutable('2026-12-18T15:00:00+00:00');
    $H = str_repeat('a', 40);
    $R = str_repeat('b', 40);
    $snap = static fn(array $x = []): array => $x + ['ok' => true, 'motivo' => null, 'hash_remoto' => $R, 'relacao' => 'ahead', 'verificado_em' => $agora->format(DATE_ATOM), 'idade_s' => 0];
    $est = static fn(?string $h, ?array $s, ?string $pd): string => SistemaVersaoService::estado($h, $s, $pd, $agora, 15)['chave'];
    $check($est($H, $snap(['hash_remoto' => $H, 'relacao' => 'identical']), null) === 'verde', '(estado) hash instalado == remoto → verde "Sistema atualizado"');
    $check($est(substr($H, 0, 7), $snap(['hash_remoto' => $H, 'relacao' => 'ahead']), null) === 'verde', '(estado) hash curto do build casa com o remoto completo → verde');
    $check($est($H, $snap(), '2026-12-18T14:55:00+00:00') === 'azul', '(estado) remoto à frente detectado há 5 min → azul "Aguardando atualização"');
    $check($est($H, $snap(), '2026-12-18T14:45:00+00:00') === 'vermelho' && $est($H, $snap(), '2026-12-18T14:00:00+00:00') === 'vermelho', '(estado) remoto à frente após 15 min (limite inclusivo) → vermelho "Atualização pendente"');
    $check($est($H, $snap(), '2026-12-18T14:45:01+00:00') === 'azul', '(estado) 14 min 59 s ainda é azul (fronteira do prazo)');
    $check($est($H, $snap(), null) === 'amarelo' && $est($H, $snap(), 'data-invalida') === 'amarelo', '(estado) remoto à frente sem horário confiável de detecção → amarelo "Atualização disponível"');
    $check($est($H, $snap(['relacao' => 'behind']), null) === 'laranja' && SistemaVersaoService::estado($H, $snap(['relacao' => 'behind']), null, $agora)['subtipo'] === 'instalacao_a_frente', '(estado) instalação à frente do remoto → laranja (subtipo próprio)');
    $check($est($H, $snap(['relacao' => 'diverged']), null) === 'laranja' && SistemaVersaoService::estado($H, $snap(['relacao' => 'diverged']), null, $agora)['subtipo'] === 'historicos_divergentes', '(estado) históricos divergentes → laranja');
    $check($est($H, $snap(['relacao' => null]), null) === 'cinza', '(estado) ancestralidade indeterminável → cinza (nunca compara hash/data como texto)');
    $check($est(null, $snap(), null) === 'cinza' && $est('', $snap(), null) === 'cinza', '(estado) versão instalada não identificada → cinza');
    $check($est($H, null, null) === 'cinza', '(estado) ainda não verificado → cinza');
    foreach (['sem_token', 'auth', 'rate_limit', 'timeout', 'rede', 'resposta_invalida', 'nao_encontrado', 'desabilitado'] as $motivo) {
        $e = SistemaVersaoService::estado($H, ['ok' => false, 'motivo' => $motivo], '2026-12-18T10:00:00+00:00', $agora);
        if ($e['chave'] !== 'cinza' || $e['descricao'] === '') {
            $check(false, "(estado) falha '{$motivo}' deveria ser cinza com explicação");
        }
    }
    $check(true, '(estado) token ausente/recusado, rate limit, timeout, rede, resposta inválida, 404 → cinza com mensagem, mesmo com remoto "pendente" antigo');
    $check($est($H, $snap(['hash_remoto' => $H, 'relacao' => 'identical', 'idade_s' => 901]), null) === 'verde' && SistemaVersaoService::estado($H, $snap(['hash_remoto' => $H, 'relacao' => 'identical', 'idade_s' => 901]), null, $agora, 15, 900)['chave'] === 'cinza' && SistemaVersaoService::estado($H, $snap(['hash_remoto' => $H, 'relacao' => 'identical', 'idade_s' => 901]), null, $agora, 15, 900)['subtipo'] === 'informacao_desatualizada', '(cache vencido) verde baseado em informação velha demais vira cinza "desatualizada" — nunca verde indefinido');
    $v = SistemaVersaoService::estado($H, $snap(), '2026-12-18T14:00:00+00:00', $agora);
    $check($v['descricao'] === 'A versão instalada ainda não corresponde à última publicação. Verifique o deploy da hospedagem.' && !stripos($v['descricao'], 'falh'), '(estado) vermelho usa a mensagem prevista e não afirma falha de deploy');
    $todos = [];
    foreach ([['verde', $snap(['hash_remoto' => $H, 'relacao' => 'identical']), null], ['azul', $snap(), '2026-12-18T14:59:00+00:00'], ['amarelo', $snap(), null], ['vermelho', $snap(), '2026-12-18T10:00:00+00:00'], ['laranja', $snap(['relacao' => 'diverged']), null], ['cinza', null, null]] as [$c, $s, $p]) {
        $e = SistemaVersaoService::estado($H, $s, $p, $agora);
        $todos[] = $e['chave'] === $c && $e['rotulo'] !== '' && $e['icone'] !== '' && $e['tom'] !== '';
    }
    $check(!in_array(false, $todos, true), '(estado) os seis estados têm rótulo, ícone e tom (texto + ícone + cor)');

    // ---- registro de primeira detecção ----
    $reg = new VersaoDeteccaoRegistro($tmp . '/reg');
    $t0 = new DateTimeImmutable('2026-12-18T10:00:00+00:00');
    $iso = static fn(DateTimeImmutable $d): string => $d->format(DATE_ATOM);
    $d1 = $reg->registrarInstalada($H, '2026.12.18.1', $t0);
    $d2 = $reg->registrarInstalada($H, '2026.12.18.1', $t0->modify('+3 hours'));
    $check($d1 === ['desde' => $iso($t0), 'primeira_vez' => $iso($t0)] && $d2 === $d1, '(1ª identificação / 2º acesso) 1ª vez registra; novas requisições com o mesmo hash não reiniciam nada');
    $d3 = $reg->registrarInstalada($R, '2026.12.18.2', $t0->modify('+4 hours'));
    $check($d3['desde'] === $iso($t0->modify('+4 hours')) && $d3['primeira_vez'] === $d3['desde'], '(mudança de versão) novo hash: instalação atual e primeira observação = agora');
    $dA = $reg->registrarInstalada($H, '2026.12.18.1', $t0->modify('+5 hours'));
    $check($dA['desde'] === $iso($t0->modify('+5 hours')) && $dA['primeira_vez'] === $iso($t0), '(rollback) volta a hash antigo: a instalação atual começa AGORA e a 1ª observação histórica fica preservada e separada');
    $dB = $reg->registrarInstalada($R, '2026.12.18.2', $t0->modify('+6 hours'));
    $check($dB['desde'] === $iso($t0->modify('+6 hours')) && $dB['primeira_vez'] === $iso($t0->modify('+4 hours')) && count($reg->ler()['historico']) === 4 && $reg->ler()['historico'][0]['revisitada'] === true, '(reinstalação de versão posterior) nova ocorrência, 1ª observação anterior preservada, histórico marcado como revisitada');
    $check($reg->registrarInstalada('zz', null, $t0) === null && $reg->registrarInstalada('abc', null, $t0) === null, '(detecção) hash inválido/curto demais não é registrado');
    $dCurto = $reg->registrarInstalada(substr($R, 0, 7), null, $t0->modify('+7 hours'));
    $check($dCurto['desde'] === $iso($t0->modify('+6 hours')), '(build) hash curto casa com o completo já instalado: não reinicia a instalação');

    $c1 = 'madeplant-florestal/portalrh@main#production';
    $p1 = $reg->registrarRemoto($c1, $R, $H, $t0);
    $p2 = $reg->registrarRemoto($c1, $R, $H, $t0->modify('+10 minutes'));
    $check($p1 === $iso($t0) && $p2 === $p1, '(pendência) o relógio conta da 1ª detecção e não reinicia a cada acesso/renovação do cache');
    $R2 = str_repeat('c', 40);
    $p3 = $reg->registrarRemoto($c1, $R2, $H, $t0->modify('+20 minutes'));
    $r2 = $reg->ler()['remotas'][$c1];
    $check($p3 === $iso($t0) && $r2['hash'] === $R2 && $r2['publicacoes'] === 2 && $r2['hash_detectado_em'] === $iso($t0->modify('+20 minutes')), '(publicações sucessivas) nova publicação NÃO reinicia o prazo: a pendência é contínua e conta quantas chegaram');
    $verm = SistemaVersaoService::estado($H, $snap(['hash_remoto' => $R2]), $p3, $t0->modify('+21 minutes'), 15);
    $check($verm['chave'] === 'vermelho', '(publicações sucessivas) publicações a cada poucos minutos não impedem o alerta vermelho após 15 min da 1ª detecção');
    $reg->registrarInstalada($H, null, $t0->modify('+25 minutes'));
    $check(isset($reg->ler()['remotas'][$c1]), '(pendência) sobrevive a troca de instalação que ainda não alcançou o remoto');
    $p4 = $reg->registrarRemoto('madeplant-florestal/portalrh@outra#production', $R2, $H, $t0->modify('+30 minutes'));
    $p5 = $reg->registrarRemoto('madeplant-florestal/portalrh@main#staging', $R2, $H, $t0->modify('+31 minutes'));
    $check($p4 === $iso($t0->modify('+30 minutes')) && $p5 === $iso($t0->modify('+31 minutes')) && $reg->ler()['remotas'][$c1]['pendente_desde'] === $iso($t0), '(branch/ambiente) outra branch ou outro ambiente têm pendência própria e não afetam a da chave principal');
    $reg->registrarRemoto($c1, $R2, $R2, $t0->modify('+40 minutes'));
    $check(!isset($reg->ler()['remotas'][$c1]), '(pendência encerrada) remoto == instalado encerra a pendência');
    $p6 = $reg->registrarRemoto($c1, $str = str_repeat('d', 40), $H, $t0->modify('+50 minutes'));
    $check($p6 === $iso($t0->modify('+50 minutes')), '(nova pendência) depois de encerrada, nova publicação abre pendência nova com relógio novo');
    $reg->encerrarRemoto($c1);
    $check(!isset($reg->ler()['remotas'][$c1]), '(instalação à frente/divergente) pendência é encerrada explicitamente');

    // diretório de persistência indisponível
    $arqRuim = $tmp . '/arquivo-no-lugar-de-dir';
    file_put_contents($arqRuim, 'x');
    $regRuim = new VersaoDeteccaoRegistro($arqRuim . '/sub');
    $check($regRuim->registrarInstalada($H, null, $t0) === null && $regRuim->registrarRemoto($c1, $R, $H, $t0) === null && $regRuim->ler() === [], '(persistência indisponível) devolve null/vazio, sem exceção');
    $e = SistemaVersaoService::estado($H, $snap(), null, $agora, 15);
    $check($e['chave'] === 'amarelo', '(persistência indisponível) sem registro o estado cai para "Atualização disponível", nunca vermelho falso');
    // JSON corrompido
    mkdir($tmp . '/corrompido');
    file_put_contents($tmp . '/corrompido/deteccao.json', '{"instalada":{"hash":"aaa", <<<lixo');
    $regC = new VersaoDeteccaoRegistro($tmp . '/corrompido');
    $check($regC->ler() === [], '(JSON corrompido) leitura devolve vazio sem exceção');
    $rc = $regC->registrarInstalada($H, '2026.12.18.1', $t0);
    $check($rc !== null && is_array(json_decode((string)file_get_contents($tmp . '/corrompido/deteccao.json'), true)), '(JSON corrompido) próximo registro regrava arquivo íntegro');
    // gravação atômica e concorrência real (processos paralelos)
    $dirC = $tmp . '/conc';
    $script = $tmp . '/escritor.php';
    file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 2) . '/app/services/VersaoDeteccaoRegistro.php', true) . '; $r = new VersaoDeteccaoRegistro($argv[1]); for ($i = 0; $i < 25; $i++) { $r->registrarInstalada(str_pad(dechex((int)$argv[2] * 100 + $i), 40, "0", STR_PAD_LEFT), null, new DateTimeImmutable("now")); $r->registrarRemoto("a/b@main#x", str_pad(dechex((int)$argv[2] * 100 + $i), 40, "e", STR_PAD_LEFT), "1111111", new DateTimeImmutable("now")); }');
    $procs = [];
    for ($k = 1; $k <= 4; $k++) {
        $procs[] = proc_open([PHP_BINARY, $script, $dirC, (string)$k], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
    }
    foreach ($procs as $pr) {
        proc_close($pr);
    }
    $j = json_decode((string)file_get_contents($dirC . '/deteccao.json'), true);
    $check(is_array($j) && count($j['vistos']) === 100 && ($j['remotas']['a/b@main#x']['publicacoes'] ?? 0) === 100 && glob($dirC . '/*.tmp') === [], '(concorrência) 4 processos × 25 gravações: JSON íntegro, nenhuma gravação perdida, sem temporários sobrando');

    // ---- script de próxima versão: só lê o manifesto, nunca incrementa sozinho ----
    $rodar = static function (array $args): array {
        $p = proc_open(array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/scripts/proxima_versao.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
        $o = trim((string)stream_get_contents($pp[1]));
        stream_get_contents($pp[2]);
        return [$o, proc_close($p)];
    };
    $manifestoPath = ReleaseNotesService::caminhoPadrao();
    $hashAntes = md5_file($manifestoPath);
    [$o1] = $rodar(['2026-12-18']);
    [$o2] = $rodar(['2026-12-18']);
    [$o3] = $rodar(['2026-12-19']);
    [, $cod] = $rodar(['2026-02-29']);
    $existentes = array_column(ReleaseNotesService::carregar()['releases'], 'versao');
    $check($o1 === $o2 && $o1 === ReleaseNotesService::proximaVersao('2026-12-18', $existentes) && !in_array($o1, $existentes, true), '(próxima versão) execuções repetidas devolvem a MESMA versão e ela não duplica nenhuma entrada registrada');
    $check($o3 === '2026.12.19.1' && $cod === 1 && md5_file($manifestoPath) === $hashAntes, '(próxima versão) dia sem entradas começa em .1; data inválida falha; o manifesto nunca é alterado pelo script');

    // ---- novidades não consultadas ----
    $check(SistemaVersaoService::temNovidade('2026.12.18.2', null) && SistemaVersaoService::temNovidade('2026.12.18.10', '2026.12.18.9') && !SistemaVersaoService::temNovidade('2026.12.18.2', '2026.12.18.2') && !SistemaVersaoService::temNovidade('2026.12.18.2', '2026.12.19.1') && !SistemaVersaoService::temNovidade(null, null), '(novidades) marcador compara versões funcionais (nunca hash) e some depois de consultar');

    // ---- fontes divergentes ----
    $repo = $tmp . '/repo';
    mkdir($repo);
    $g = static function (array $a) use ($repo): string {
        $p = proc_open(array_merge(['git', '-C', $repo], $a), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['GIT_AUTHOR_NAME' => 't', 'GIT_AUTHOR_EMAIL' => 't@t', 'GIT_COMMITTER_NAME' => 't', 'GIT_COMMITTER_EMAIL' => 't@t']));
        $o = (string)stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($p);
        return trim($o);
    };
    $g(['init', '-q']);
    file_put_contents($repo . '/a.txt', '1');
    $g(['add', '.']);
    $g(['-c', 'commit.gpgsign=false', 'commit', '-q', '-m', 'um']);
    $hGit = $g(['rev-parse', 'HEAD']);
    $dv = SistemaVersaoService::divergencias($repo, ['version' => 'git-' . str_repeat('e', 7), 'release_date_iso' => '2026-01-01T00:00:00+00:00']);
    $check(count($dv) === 1 && !str_contains($dv[0], $hGit), '(fontes divergentes) Git local × build diferentes → diagnóstico (só abreviado, nunca hash completo)');
    $check(SistemaVersaoService::divergencias($repo, ['version' => 'git-' . substr($hGit, 0, 7)]) === [] && SistemaVersaoService::divergencias($repo, ['version' => '1.0.0']) === [] && SistemaVersaoService::divergencias($tmp . '/sem-git', ['version' => 'git-' . str_repeat('e', 7)]) === [], '(fontes divergentes) sem divergência quando coincidem, quando não há build ou quando não há .git');
    $inst = SistemaVersaoService::instalada($repo, $tmp . '/nao-existe.json');
    $check($inst['hash'] === $hGit && $inst['fonte'] === 'git' && $inst['versao_funcional'] === null, '(instalada) Git local identificado; manifesto ausente → versão funcional nula, sem inventar');
    $g(['checkout', '-q', '--detach', 'HEAD']);
    VersaoPublicadaService::limparMemo();
    $check(SistemaVersaoService::instalada($repo)['hash'] === $hGit, '(instalada) HEAD destacado resolve o commit');
    $inst2 = SistemaVersaoService::instalada($tmp . '/sem-git');
    $check($inst2['fonte'] !== 'git' && $inst2['hash'] === null, '(instalada) sem .git e sem build: indisponível (nunca usa HEAD remoto nem filemtime)');

    // ---- informações técnicas: whitelist e sanitização ----
    $painel = [
        'instalada' => ['versao_funcional' => '2026.12.18.2', 'hash' => $H, 'data_commit' => $t0, 'fonte' => 'git'],
        'snapshot' => ['hash_remoto' => $R, 'data_commit_remoto' => $t0->format(DATE_ATOM), 'verificado_em' => $t0->format(DATE_ATOM), 'versao_remota' => null],
        'config' => ['branch' => 'main', 'repositorio' => 'org/repo', 'token_configurado' => true, 'ativo' => true],
        'estado' => ['chave' => 'amarelo', 'rotulo' => 'Atualização disponível'],
        'detectada_em' => $t0->format(DATE_ATOM),
    ];
    $linhas = SistemaVersaoService::informacoesTecnicas($painel, Database::conn());
    $texto = SistemaVersaoService::textoCopiavel($linhas);
    $rotulos = array_column($linhas, 'rotulo');
    $check(in_array('Commit instalado', $rotulos, true) && in_array('PHP', $rotulos, true) && in_array('Banco de dados', $rotulos, true) && in_array('Fuso horário de apresentação', $rotulos, true) && in_array('Diferença entre os relógios (banco − aplicação)', $rotulos, true), '(técnicas) campos previstos presentes');
    $cfg = Config::get();
    $segredos = array_filter([(string)($cfg['database']['pass'] ?? ''), (string)($cfg['database']['dsn'] ?? ''), (string)($cfg['database']['user'] ?? ''), (string)($cfg['metadados_sync']['shared_secret'] ?? ''), (string)($cfg['metadados']['pass'] ?? '')], static fn($v) => strlen($v) >= 6);
    $vaza = false;
    foreach ($segredos as $sgr) {
        $vaza = $vaza || str_contains($texto, $sgr);
    }
    $check(!$vaza && !preg_match('#[A-Za-z]:[\\\\/]|/var/|/home/|/www/|\b\d{1,3}(\.\d{1,3}){3}\b|token|senha|password|dsn|mysql:|Authorization|Bearer|ghp_|github_pat_#i', $texto), '(cópia) texto sanitizado: sem senha/DSN/token/caminho absoluto/IP');
    $check(substr_count($texto, "\n") === count($linhas) + 1, '(cópia) uma linha por campo da whitelist (valores multilinha achatados)');
    $semBanco = SistemaVersaoService::informacoesTecnicas($painel, new class extends PDO {
        public function __construct() {}
        public function getAttribute(int $a): mixed
        {
            throw new PDOException('segredo-no-erro');
        }
    });
    $t2 = SistemaVersaoService::textoCopiavel($semBanco);
    $check(str_contains($t2, 'Conexão com o banco: Indisponível') && !str_contains($t2, 'segredo-no-erro'), '(técnicas) banco indisponível: "Indisponível" sem vazar a mensagem do erro');
} finally {
    $apagar($tmp);
}

if ($falhas !== []) {
    fwrite(STDERR, "\nFALHAS (" . count($falhas) . ")\n");
    exit(1);
}
echo "\nOK\n";

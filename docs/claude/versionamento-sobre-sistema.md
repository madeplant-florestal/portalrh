# Versionamento, "Sobre o sistema" e monitoramento de deploy (2026-12)

> Implementado localmente, **sem commit/deploy**. Código: `ReleaseNotesService`, `SistemaVersaoService`, `GitHubVersaoService`,
> `VersaoDeteccaoRegistro`, `AdminSobreController`, `app/resources/releases.json`. Testes: `tests/php/unit_sistema_versao.php`,
> `integration_github_versao.php`, `integration_sobre_sistema_http.php`, `tests/sobre-sistema.spec.js`.
> A funcionalidade é **exclusivamente informativa**: não executa comandos, não faz deploy, não altera código nem configuração.

## Três versões que não se confundem
| Conceito | O que é | De onde vem |
|---|---|---|
| **Instalada** | commit em execução + versão funcional do manifesto que acompanha esse código | `.git` local → `app/config/build.php` → indisponível (`VersaoPublicadaService`); nunca o HEAD remoto, nunca `filemtime` |
| **Publicada** | último commit da branch de deploy no GitHub | `GitHubVersaoService` (API oficial, leitura) |
| **Homologada** | o que foi validado em clone/ambiente de teste antes de publicar | conceito de **processo**; o Portal não a detecta |

A data exibida é a do **commit**, nunca do deploy. "Versão detectada em" = primeira vez que o Portal viu a versão (não é o horário do deploy).
**Fonte única:** rodapé, Sobre, Manual e diagnóstico leem `SistemaVersaoService::instalada()`.

## Versão funcional (CalVer `AAAA.MM.DD.N`)
Fuso America/Campo_Grande; `N` sequencial no dia, de 1 a **9999** (4 dígitos: `2026.12.18.10 > .9`, `.100 > .99`, `.1000 > .999`; comparação numérica; `.10000` é rejeitada pelo validador). O `str_pad(…, 4)` da `chaveOrdem` e o `LPAD(…, 4)` do SQL monotônico têm o mesmo limite do validador — se um dia o limite mudar, mude os três juntos (há teste de coerência). 29/02 só em ano bissexto.
Independe do hash. Fonte: `app/resources/releases.json` (sem hash de commit): `versao`, `data`, `titulo`, `resumo`, `retroativa?`,
`alteracoes[{modulo, tipo(novidade|melhoria|correcao|seguranca|desempenho), descricao}]`. Entradas inválidas/duplicadas são descartadas;
manifesto ausente/inválido nunca derruba o Portal ("Não disponível").
`php scripts/proxima_versao.php [AAAA-MM-DD]` imprime a próxima versão do dia (só leitura).

### Regra de publicação (permanente, também no CLAUDE.md)
Toda entrega funcional destinada à publicação **acrescenta uma entrada nova no topo** de `app/resources/releases.json` — pt-BR, para o usuário
do RH (sem hash, SQL, migration, teste, credencial, dado pessoal ou detalhe de falha de segurança) — **antes** do commit de publicação.
Alterações só de testes/documentação não geram versão, salvo se acompanharem entrega ao usuário. A data/versão da entrada deve ser a do dia
real da publicação (ajuste se publicar em outro dia). Versões anteriores à adoção do CalVer têm `"retroativa": true` (numeração atribuída
depois, com a data do commit da entrega).

## Estados da atualização (texto + ícone + cor)
Precedência: **cinza > verde > espera de deploy (azul/vermelho/amarelo) > laranja**.
| Estado | Condição |
|---|---|
| Verde "Sistema atualizado" | relação `identical` (commit instalado == último commit da branch) |
| Azul "Aguardando atualização" | remoto à frente, 1ª detecção há menos que o prazo (padrão 15 min) |
| Vermelho "Atualização pendente" | remoto à frente após o prazo. Mensagem: "A versão instalada ainda não corresponde à última publicação. Verifique o deploy da hospedagem." (não afirma falha) |
| Amarelo "Atualização disponível" | remoto comprovadamente à frente, **sem horário confiável de 1ª detecção** (ex.: registro não gravável) |
| Laranja "Versão divergente" | `diverged` (históricos diferentes) ou `behind` (instalação à frente do remoto) |
| Cinza "Verificação indisponível" | versão não identificada, sem token, token recusado, rate limit, timeout/rede, resposta inválida, 404, ancestralidade indeterminável |
Comparação por histórico Git (`compare/{instalado}...{remoto}`), nunca de hash/data como texto.

## Integração GitHub (somente leitura)
Config em `app/config/local.php` (não versionado; padrão do projeto — não variáveis de ambiente): bloco `'github'` (exemplo em `config.example.php`):
`ativo`, `repositorio` (`madeplant-florestal/portalrh`), `branch` (`main`), `token`, `cache_ttl` (60–3600, padrão 300), `limite_pendente_min` (padrão 15).
**Token:** fine-grained token **exclusivo**, restrito ao repositório, só `Contents: Read-only` (+ Metadata read). Nunca a credencial de push, token pessoal
ou token do `origin`. Fica só no cabeçalho `Authorization` no backend; não entra em cache, log, HTML, JSON, erro nem cópia técnica.
Sem token ⇒ nenhuma chamada e estado "indisponível". Repo/branch só da configuração (regex), jamais da requisição. Só HTTPS, sem redirecionamento, timeout 5 s.
**Rotação:** gerar novo token → trocar em `local.php` → revogar o antigo; o cache é por repo+branch+ambiente+commit instalado, não guarda segredo.

## Cache, desempenho e resiliência
Cache em `storage/versao/github-cache.json` (ignorado no Git), TTL 5 min; falhas têm cache negativo de 60 s (rate limit: até o reset, máx. 15 min);
**tentativa × sucesso:** o snapshot guarda `tentativa_em` (última consulta tentada) e `verificado_em` (última BEM-SUCEDIDA — nunca sobrescrita pelo horário de uma falha).
Após uma falha, o último dado bom fica em `ultimo_ok` (com idade) e é exibido como **"informação desatualizada"**; o estado passa a cinza (falha) e,
mesmo sem falha, informação boa com mais de 3×TTL (15 min) também vira cinza "desatualizada" — verde nunca se sustenta com dado vencido;
renovação única por vez (`flock` não bloqueante — quem perde usa o cache vencido); troca do commit instalado invalida (chave inclui o hash).
**O rodapé nunca chama a rede:** lê só o cache; o Admin renova em segundo plano via `POST /admin/configuracoes/sobre/verificar` (CSRF, Admin, 30/min;
verificação manual 6 por 10 min por usuário). GitHub fora do ar nunca derruba o Portal; não há polling.

## Primeira detecção (arquivo, sem migration)
`storage/versao/deteccao.json` — exclusão mútua por `flock` em `deteccao.lock` e gravação atômica (temporário + rename); JSON corrompido é tratado como vazio e regravado íntegro.
- `instalada{hash, desde}`: início da instalação ATUALMENTE observada (recomeça em troca, rollback e reinstalação).
- `vistos{hash: primeira_vez}`: primeira vez que cada hash foi observado — exibida separada ("Primeira observação deste commit") quando difere de `desde`, para que um rollback não passe a 1ª instalação histórica como a data da reinstalação.
- `remotas[repo@branch#ambiente]{hash, pendente_desde, hash_detectado_em, publicacoes}`: **pendência contínua**. `pendente_desde` é a 1ª detecção de qualquer remoto não instalado e NÃO reinicia com novas publicações (publicações sucessivas não adiam o vermelho); sobrevive à expiração do cache, à renovação manual, a falhas da API e a trocas de instalação que ainda não alcançaram o remoto; encerra quando remoto == instalado (ou instalação à frente/divergente).
- Falha de gravação ⇒ amarelo, nunca vermelho falso. Chave inclui branch e ambiente (cada um tem pendência própria).
**Permanência:** `storage/` é ignorado pelo Git, então um deploy por `git pull/checkout` o preserva; um deploy que apague arquivos ignorados (`git clean -fdx`, reclone ou substituição integral do diretório) apaga o registro e o cache. Consequência (sem perda de dados): as datas de detecção recomeçam e o cache é refeito na próxima verificação. Não foi possível verificar o procedimento real da Hostinger — limitação documentada.

## Permissões
| Rota | Quem |
|---|---|
| `GET /admin/configuracoes/sobre` (3 abas), `POST …/sobre/verificar` | só Admin (supervisor sempre passa, como no resto do Portal) |
| `GET /admin/novidades` | qualquer perfil autenticado (Admin/RH/Gestor/Viewer): versão funcional + notas, **sem dado técnico** |
RH/Gestor/Viewer não ganham acesso ao resto de Configurações. O rodapé de não-Admin mostra só a versão funcional.
**Informações técnicas:** whitelist explícita (`SistemaVersaoService::informacoesTecnicas`); nunca senha, token, DSN, caminho absoluto, IP, env, phpinfo ou dados de usuário.
**Novidades não consultadas:** persistidas por usuário em `usuarios.notas_versao_vista` (migration `2026-12-18-usuarios-notas-versao-vista[-rollback].sql`, idempotente, MySQL/MariaDB;
diagnóstico de produção em `database/diagnosticos/2026-12-18-usuarios-notas-versao-vista-conferencia.sql`). Regras: usuário vem da sessão; versão validada contra o manifesto instalado;
gravação **monotônica** por `UPDATE` condicional com chave numérica (rollback/acessos simultâneos nunca regridem; `.10 > .9`; mesma versão não regrava); só o POST `/admin/novidades/marcar-lida` (CSRF)
grava — abrir o dashboard não marca. **Sem a coluna** (migration pendente) o Portal funciona: o login nunca lê a coluna, não há ALTER automático e o marcador usa cookie por navegador/usuário (`prh_notas_vistas_<hash>`);
a presença da coluna é detectada por sonda em `information_schema`, memorizada 5 min (30 s se ausente), sem erro SQL repetitivo.

## Proteção dos arquivos internos
A hospedagem usa **document root = raiz do repositório** (`.htaccess` raiz) — por isso o manifesto fica em `app/resources/releases.json` (área `app/` já bloqueada pela regra 2 do `.htaccess`, sem alterá-lo) e os arquivos
de runtime em `storage/versao/` (regra 2) — nada novo foi aberto ou exceptuado. Com document root = `public/`, nada disso existe sob `public/`. Testado em `integration_protecao_arquivos_internos.php`
(avalia as regras [F] do `.htaccess` e, com `PROTECAO_BASE_URL`, faz HTTP real contra um Apache com este `.htaccess`: 403 para manifesto, cache, lock, JSON de detecção, `local.php`, `.git`; 200 para assets públicos).

## Rodapé fixo
Só no `layouts/app-shell` (nunca em público, candidatura, login, PDF, impressão). Altura real publicada em `--rodape-app-h` (ResizeObserver); `body` reserva o espaço;
safe-area; z-index 30 (abaixo de modais z-50/100). "© AAAA Madeplant Florestal · Portal RH · vX" — versão clicável (Admin → Sobre; demais → Novidades).

## Procedimento de publicação e homologação
1. Homologar em clone/ambiente isolado. 2. Adicionar a entrada em `app/resources/releases.json` (versão = `scripts/proxima_versao.php`). 3. Commit + push em `main`.
4. A hospedagem faz o deploy; o Portal mostra azul → verde (ou vermelho se passar do prazo). 5. Se vermelho: conferir o deploy da hospedagem (o Portal não afirma falha).
**Indisponibilidade do GitHub:** estado cinza com motivo; nada mais é afetado. `.cpanel.yml` está obsoleto e não é referência.

## Migration da coluna de novidades
`2026-12-18-usuarios-notas-versao-vista.sql` só acrescenta `notas_versao_vista VARCHAR(20) NULL DEFAULT NULL` (idempotente). Se a coluna **já existir com estrutura diferente** (tipo/tamanho, NOT NULL ou default),
a migration **falha de propósito** (erro "Table ERRO_usuarios_notas_versao_vista_com_estrutura_incompativel doesn't exist") e não altera nada — nunca é sucesso silencioso. MariaDB devolve `COLUMN_DEFAULT = 'NULL'`
(string) e MySQL devolve `NULL`: as duas formas são aceitas. O rollback remove só essa coluna (preferência de leitura, não dado de negócio). Conferência prévia: `database/diagnosticos/2026-12-18-usuarios-notas-versao-vista-conferencia.sql`.

## Testes de navegador — filtro de console
`tests/sobre-sistema.spec.js` ignora **somente** (a) mensagens que citam `fonts.googleapis.com`/`fonts.gstatic.com` (Firefox: "downloadable font: download failed … source: https://fonts.gstatic.com/…"),
(b) o texto exato "status of 429 (Too Many Requests)" do limitador da verificação manual e (c) cancelamento por navegação do favicon e do POST `/admin/novidades/marcar-lida`. Todo o resto falha o teste:
erro JS, asset local, resposta ≥ 400 do mesmo host, requisição local abortada, CSP. Há teste com as fontes externas bloqueadas (a aplicação segue utilizável).

## Relógios e fusos nas informações técnicas (2026-12-18.3)
Segue a política temporal da Frente D (`DateHelper`): PHP em UTC, sessão do banco em `+00:00` (`Database::conn()`), apresentação em America/Campo_Grande por conversão explícita.
`SistemaVersaoService::relogios()` (uma única consulta, só na aba técnica — nunca no rodapé) usa `SELECT UTC_TIMESTAMP(6), @@session.time_zone, @@system_time_zone`: o instante do banco é inequívoco
(NÃO se usa `NOW()`, que depende da sessão, e `SYSTEM` nunca é tratado como UTC). Campos: fuso de apresentação (deslocamento calculado pelo `DateTimeZone`, não fixo), fuso interno do PHP, fuso da sessão do
banco (valor real), data/hora local e UTC da aplicação e do banco, e a diferença banco − aplicação (ponto médio da consulta, para absorver a latência), com **atenção acima de 5 s** e "Indisponível" sem banco.
Todas as demais datas do módulo (commit, detecção, tentativas, pendência) são ISO-8601 com offset explícito e passam por `DateHelper::formatLocal` (só convertem, nunca reinterpretam). Datas das notas são civis (sem conversão).

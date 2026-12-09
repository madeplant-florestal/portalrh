# Implantação das correções de segurança do Banco de Talentos (commits 8f6d633 → e20101d)

> Runbook de pré-homologação. Não foi executado em produção. Complementa [`banco-de-talentos.md`](banco-de-talentos.md) (seção "Segurança dos e-mails e dos estados do cadastro")
> e o item 22 de [`riscos-conhecidos.md`](riscos-conhecidos.md). Nenhum segredo, IP ou e-mail real aparece aqui.

## 1. O que muda para quem já usa o Portal (leia antes de publicar)

| Mudança | Efeito em produção se a configuração faltar |
|---|---|
| Links de e-mail só usam `app.base_url` | **Recuperação de senha e e-mails de movimentação de pessoal deixam de ser enviados** (antes usavam o cabeçalho Host). O Banco de Talentos recusa inscrições (503). |
| `emailDisponivel()` exige SMTP completo | Inscrição recusada (503) se `mail.enabled` estiver desligado ou o SMTP incompleto. |
| `Security::clientIp()` só confia em `X-Forwarded-For` de proxy listado em `security.trusted_proxies` | Atrás de CDN sem a lista, **todos os visitantes compartilham o mesmo IP**: 8 inscrições / 15 min no Banco de Talentos para todo mundo, 10 pedidos de acesso / 15 min, 10 recuperações de senha / 15 min, e os limites de Carta Proposta/Entrevista de Desligamento (por IP) passam a ser globais; o do login é por IP+conta, então uma conta alvo de tentativas falhas bloqueia aquela conta para todos. |
| `app.base_url` configurada também vira a URL-base geral da aplicação (`Config::detectBaseUrl`) | Se o Portal responder por mais de um host, todas as páginas passam a apontar (assets, formulários, redirecionamentos) para o host configurado. Confirmar com smoke test (§6). |

## 2. Configuração exigida em `app/config/local.php` de produção (arquivo fora do Git)

```php
return [
    'app' => [
        'base_url' => 'https://portalrh.appmadeplant.com',   // https obrigatório; sem barra final, sem caminho se estiver na raiz
    ],
    'security' => [
        // Só preencher depois de CONFIRMAR os endereços (§3). Vazio = X-Forwarded-For ignorado (seguro contra falsificação).
        'trusted_proxies' => [],
    ],
    'mail' => [
        'enabled'      => true,
        'driver'       => 'smtp',
        'from'         => '<remetente do domínio autenticado (SPF/DKIM)>',
        'from_name'    => 'Portal RH Madeplant',
        'to_hr'        => '<caixa do RH>',
        'smtp_host'    => '<host SMTP>',
        'smtp_port'    => 465,            // 465 + 'ssl'  OU  587 + 'tls' (combinações cruzadas são recusadas)
        'smtp_secure'  => 'ssl',
        'smtp_user'    => '<usuário SMTP>',
        'smtp_pass'    => '<segredo — só neste arquivo>',
        'smtp_timeout' => 10,
    ],
];
```

`Mailer::pronto()` valida: `mail.enabled`, `from` válido, `smtp_host` sem espaço/barra, `smtp_secure` ∈ {ssl, tls}, porta compatível, `smtp_user` e `smtp_pass` preenchidos.
Valide o SMTP real em `/admin/usuarios/supervisor/email` (limite de 3 testes/hora) ANTES de publicar o código.

## 3. Topologia de proxy/CDN — situação: NÃO comprovada

Evidências coletadas (somente leitura, de fora): o domínio resolve para endereços da Hostinger (IPv4 e IPv6) e a resposta HTTP traz `Server: hcdn` e cabeçalhos `x-hcdn-*`, ou seja, há uma camada de CDN/proxy na frente do PHP. Os endereços públicos do DNS são os da borda; **não** são, necessariamente, o `REMOTE_ADDR` que o PHP enxerga. Nenhum IP foi copiado para a configuração.

Como confirmar com segurança (nenhum passo exige confiança irrestrita):
1. **Documentação/suporte da hospedagem:** pedir a lista oficial de IPs/CIDRs de saída do CDN que conecta ao PHP. Fonte oficial vence qualquer inferência.
2. **Evidência no próprio Portal (após publicar com `trusted_proxies` vazio):** a primeira requisição com `X-Forwarded-For` gera, no máximo 1×/hora, o aviso `X-Forwarded-For ignorado: o REMOTE_ADDR não está em security.trusted_proxies` com o campo `remote_addr` (endereço da conexão) no log. Todos os visitantes reais deverão mostrar o mesmo(s) `remote_addr` — esses são os candidatos a proxy. Compare com a lista oficial do item 1; só inclua endereços presentes nas duas fontes.
3. **Prova funcional:** com a lista configurada, duas pessoas em redes diferentes devem aparecer com IPs distintos em `auditoria_usuarios` (login) e a mesma pessoa deve manter o IP real. Se continuarem iguais, a lista está errada: reverter para `[]`.
4. Nunca usar `0.0.0.0/0`, `::/0` ou faixas amplas "para garantir": isso devolve ao cliente o poder de escolher o próprio IP.

**Bloqueio declarado:** não é possível fechar `trusted_proxies` apenas com o repositório e a sonda externa. Até haver a lista confirmada, o comportamento seguro é `[]`, com o custo de disponibilidade da tabela da §1 (limites compartilhados). Mitigação: publicar em janela de baixo tráfego e concluir os passos 1–3 logo em seguida.

## 4. Migration `2026-12-09-banco-talentos-seguranca.sql`

- **Aditiva:** 2 colunas novas em `banco_talentos_cadastros` (`bloqueio_rh` com DEFAULT 0, `bloqueio_rh_em` NULL), 1 coluna nova em `banco_talentos_verificacoes` (`novo_email` NULL) e o ENUM `proposito` ganha `'email'` (valores antigos preservados). Nenhum DROP/TRUNCATE/DELETE; nenhuma linha é reescrita além do backfill de `bloqueio_rh`.
- **Backfill:** marca `bloqueio_rh = 1` apenas em cadastros hoje `inativo` cujo evento `inativado_rh` mais recente no histórico não foi seguido por `reativado`, `renovado`, `cadastro_confirmado` ou `vencido`.
  - Inativação manual do RH → identificada pelo evento `inativado_rh` (gravado só por `inativarPeloRh`).
  - Vencimento automático (evento `vencido`, sem `inativado_rh`) → **não** vira bloqueio.
  - Retirada de consentimento (`status = 'retirado'`, evento `consentimento_retirado`) → fora do backfill (só toca `status = 'inativo'`), a semântica e o status permanecem; o candidato continua podendo voltar por "Conceder consentimento". Para retirados **depois** da migration que já tinham bloqueio, o bloqueio persiste e só o RH remove.
  - Cadastros sem histórico, pendentes e ativos → intactos.
- **Teste em banco descartável (MySQL 8.4 local, partindo do estado pré-migration):** 9 verificações do aplicar, 3 do rollback e 1 do reaplicar passaram, incluindo os casos: RH não reativado (bloqueia), RH + reativado depois (não), RH de novo (bloqueia), vencimento comum (não), retirado com `inativado_rh` anterior (não, status intacto), renovado depois (não), sem histórico (não), pendente (não) e preservação de dados/histórico/tokens.
- **Limite do teste:** a produção é MariaDB 11.8; o local é MySQL 8.4. A sintaxe é padrão para os dois, mas **valide em uma cópia do backup de produção restaurada em MariaDB** (aplicar → conferir → rollback → reaplicar) antes da janela.
- **Pré-visualização somente leitura em produção** (quantos cadastros serão marcados):

```sql
SELECT COUNT(*) AS seriam_bloqueados
  FROM banco_talentos_cadastros c
 WHERE c.status = 'inativo'
   AND EXISTS (SELECT 1 FROM banco_talentos_historico h
                WHERE h.cadastro_id = c.id AND h.evento = 'inativado_rh'
                  AND h.id > COALESCE((SELECT MAX(h2.id) FROM banco_talentos_historico h2
                                        WHERE h2.cadastro_id = c.id AND h2.evento IN ('reativado','renovado','cadastro_confirmado','vencido')), 0));
```
  Confira a lista (ids) contra o que o RH sabe ter inativado manualmente.
- **Rollback:** `2026-12-09-banco-talentos-seguranca-rollback.sql`. Apaga os tokens temporários `'email'`, remove `novo_email`, restaura o ENUM e remove `bloqueio_rh`/`bloqueio_rh_em`. **Perde-se o registro de quais inativações eram do RH** (cadastros voltam a poder ser reativados pelo candidato); cadastros, consentimentos, históricos e currículos não são apagados. O backfill reconstrói o bloqueio ao reaplicar, a partir do histórico.

## 5. Compatibilidade durante a transição (verificada)

| Combinação | Resultado |
|---|---|
| Código novo + schema antigo (código publicado antes da migration) | Funciona e degrada com segurança: `integration_banco_talentos.php` e `integration_banco_talentos_funcoes.php` passam; a troca de e-mail fica indisponível (nunca troca sem confirmar); inativações feitas nessa janela não ganham o bloqueio, mas o backfill da migration as captura depois pelo histórico. Só falham as verificações das funcionalidades novas (17 no teste de e-mails). |
| Código antigo + schema novo (migration antes do código, ou rollback só do código) | Seguro: colunas novas têm DEFAULT/NULL. O código antigo ignora `bloqueio_rh` (candidato volta a poder renovar cadastro inativado pelo RH, como era). **Atenção:** o código antigo trata qualquer token de propósito diferente de `'confirmar'` como acesso e abriria sessão — por isso, antes de reverter o código, execute `DELETE FROM banco_talentos_verificacoes WHERE proposito = 'email'`. |

## 6. Ordem de implantação recomendada

A ordem sugerida na solicitação (backup → configuração → migration → código → smoke) foi mantida, com os ajustes marcados.

0. **Pré-requisitos (leitura):** conferir os valores atuais de `app.base_url`/`mail.*` em produção (se `base_url` já tiver o valor correto, nada muda); estado da migration (colunas existem?); pré-visualização do backfill (§4); lista oficial de IPs do CDN solicitada (§3).
1. **Backup** do banco e cópia do `local.php` atual. Restaurar o backup em MariaDB descartável e ensaiar migration + rollback.
2. **Configuração** (`local.php`): `app.base_url`, `mail.*`; `trusted_proxies` permanece `[]`. *Ajuste:* a configuração vem **antes** do código porque o código novo falha de forma segura sem ela, e "segura" aqui significa parar de enviar recuperação de senha. Validar o SMTP em `/admin/usuarios/supervisor/email`.
3. **Migration** (aditiva, segundos): aplicar com autorização. *Ajuste:* antes do código, porque código antigo + schema novo é compatível e elimina a janela sem bloqueio.
4. **Publicação do código** (deploy automático ao receber o push autorizado): em janela de baixo tráfego, pois nesse ponto os limites por IP ficam compartilhados até a etapa 6.
5. **Smoke tests** (sem dados reais): `/vagas`, `/banco-de-talentos` e `/admin/login` carregam com CSS/JS (confirma o efeito do `base_url`); login administrativo; `/admin/banco-de-talentos` e um detalhe; formulário de recuperação de senha responde sem erro 500.
6. **`trusted_proxies`:** ler o `remote_addr` do aviso no log (§3), cruzar com a lista oficial, configurar e provar (§3, item 3).
7. **Teste SMTP controlado:** com uma caixa própria da equipe, fluxo completo: inscrição → e-mail de confirmação (link começa por `app.base_url`) → "Já me inscrevi" → troca de e-mail (novo endereço confirma, endereço antigo é avisado) → RH inativa (candidato não consegue renovar) → RH reativa → recuperação de senha de um usuário de teste. Inspecionar os logs: sem e-mail completo, CPF, token ou nome.
8. **Limpeza:** remover o cadastro de teste pela rotina do RH/DBA com autorização.

**Riscos de indisponibilidade:** (a) `base_url` ausente/inválida → inscrições recusadas e recuperação de senha sem e-mail (mitigado pela etapa 2 antes da 4); (b) `trusted_proxies` vazio atrás do CDN → limites compartilhados (janela entre 4 e 6); (c) `base_url` diferente do host real de acesso → páginas apontando para outro host (smoke test da etapa 5); (d) SMTP incompleto → inscrição recusada com mensagem genérica.

## 7. Reversão

| Cenário | Procedimento |
|---|---|
| Só configuração (ex.: `trusted_proxies` errado) | Restaurar `trusted_proxies` para `[]` (efeito imediato, sem deploy). |
| Código | `git revert` dos commits (nunca force-push) e push autorizado → deploy automático. **Antes**, `DELETE FROM banco_talentos_verificacoes WHERE proposito = 'email'`. O banco pode permanecer migrado (§5). |
| Banco | Só se necessário: rollback SQL (§4), com o código antigo já no ar (o código novo em schema antigo também funciona, degradado). Depois de reverter, recuperação de senha e e-mails de movimentação voltam a usar o comportamento do código antigo. |
| Dados | Restaurar o backup do passo 1 apenas em último caso (perde os cadastros feitos desde então). |

Para reverter **tudo**: (1) apagar tokens `'email'`; (2) reverter o código; (3) confirmar o site no ar; (4) só então, se preciso, aplicar o rollback SQL.

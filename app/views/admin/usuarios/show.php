<?php
require_once APP_PATH . '/views/partials/modulo-topo.php';
$isActive = !empty($user->email_verified_at);
$podeSolicitarVaga = (int)($user->pode_solicitar_vaga ?? 0) === 1;
$aprovador = $aprovador ?? null;
$aprovadorOptions = $aprovadorOptions ?? [];
$vinculoMetadados = $vinculoMetadados ?? null;
// RH (Sprint Solicitação de Vaga — Etapa 2) só administra o bloco de Contexto Organizacional
// (Cargo/Setores/vínculo METADADOS) desta tela. Acesso operacional (Solicitação de Vagas),
// status da conta e senha continuam exclusivos de Admin/supervisor.
$isAdminAtor = !empty($isAdminAtor);
$podeAlterarPerfil = !empty($podeAlterarPerfil);
?>
<div class="space-y-4">
  <?= ui_modulo_topo($base, 'pessoas', 'usuarios', [
      'titulo' => (string)$user->nome,
      'descricao' => 'Detalhes do usuário · ' . (string)$user->email,
      'badge' => ['texto' => $isActive ? 'Ativo' : 'Inativo', 'tom' => $isActive ? 'success' : 'neutro'],
  ], [['label' => (string)$user->nome, 'href' => null]]) ?>
<div class="responsive-panel">
  <?php if (!empty($flashError)): ?>
    <div class="mt-4 rounded-lg border border-danger/30 bg-danger/10 px-4 py-3 text-sm text-danger"><?= Security::e($flashError) ?></div>
  <?php endif; ?>
  <?php if (!empty($flashSuccess)): ?>
    <div class="mt-4 rounded-lg border border-success/30 bg-success/10 px-4 py-3 text-sm text-success"><?= Security::e($flashSuccess) ?></div>
  <?php endif; ?>
  <?php $prontidao = $prontidao ?? []; $pendencias = array_filter($prontidao, static fn(array $i): bool => !$i['ok']); ?>
  <?php if ($prontidao !== []): ?>
    <section class="mt-4 rounded-lg border px-4 py-3 text-sm <?= $pendencias === [] ? 'border-success/30 bg-success/10' : 'border-warning/30 bg-warning/10' ?>" data-prontidao-gestor="<?= $pendencias === [] ? 'completo' : 'pendente' ?>">
      <h3 class="font-semibold text-text-primary"><?= $pendencias === [] ? 'Acesso do Gestor completo' : 'Configuração do Gestor pendente' ?></h3>
      <ul class="mt-2 space-y-1">
        <?php foreach ($prontidao as $item): ?>
          <li data-prontidao="<?= Security::e($item['chave']) ?>" data-ok="<?= $item['ok'] ? '1' : '0' ?>">
            <span aria-hidden="true" class="<?= $item['ok'] ? 'text-success' : 'text-warning' ?>"><?= $item['ok'] ? '✓' : '✗' ?></span>
            <span class="text-text-primary"><?= Security::e($item['titulo']) ?></span><span class="sr-only"><?= $item['ok'] ? ' (ok)' : ' (pendente)' ?></span>
            <?php if (!$item['ok']): ?><span class="text-text-secondary">— <?= Security::e($item['ajuda']) ?></span><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>
  <?php $permissoesSemEscopo = $permissoesSemEscopo ?? []; ?>
  <?php if ($permissoesSemEscopo !== []): /* Etapa E: diagnóstico só — nenhuma permissão é revogada/alterada automaticamente */ ?>
    <div class="mt-4 rounded-lg border border-warning/30 bg-warning/10 px-4 py-3 text-sm text-text-primary" role="status" data-escopo-incompleto>
      <p class="font-semibold text-warning">Configuração de acesso incompleta</p>
      <p class="mt-1">Este Gestor tem permissões que dependem de escopo setorial, mas nenhum <strong>Setor gerenciado</strong> está configurado. Enquanto isso, essas permissões não liberam nenhum dado (escopo vazio nunca equivale a acesso global).</p>
      <p class="mt-1">Para ativá-las, marque os setores sob responsabilidade deste usuário em <strong>Setores gerenciados</strong>, nesta página.</p>
      <p class="mt-1 text-xs text-text-secondary">Permissões afetadas: <?= Security::e(implode(', ', $permissoesSemEscopo)) ?></p>
    </div>
  <?php endif; ?>

  <!--
    Ajuste "Tela de Usuários + Cobertura Completa de Permissões" (§9-11) + correção de largura:
    reorganização de LAYOUT apenas — nenhum campo, regra de edição/trava ou endpoint mudou.
    `.responsive-panel` (classe do projeto) já é `width:100%; max-width:100%` dentro de `.content`
    (que por sua vez já ocupa 100% do espaço após a sidebar) — um `max-w-6xl` chegou a ser aplicado
    aqui numa rodada anterior e SOBRESCREVIA essa largura fluida, causando a área vazia à direita em
    telas largas. Removido: a página agora usa a mesma largura fluida de qualquer outra tela admin,
    sem limite fixo em pixels. Desktop (lg: 1024px+) usa duas colunas num grid de 9 partes — esquerda
    5/9 (~55%: Detalhes/Solicitação de Vagas/vínculo METADADOS), direita 4/9 (~45%: Contexto
    Organizacional/Permissões de acesso); abaixo de lg, volta a 1 coluna, sem scroll horizontal.
  -->
  <div class="mt-6 grid gap-6 lg:grid-cols-9" data-usuario-detalhe-colunas="1">
    <div class="lg:col-span-5 space-y-6" data-usuario-detalhe-coluna-esquerda="1">
  <section class="rounded-ds-md border border-border bg-surface-secondary p-5">
  <h3 class="text-lg font-semibold text-text-primary">Identidade e status</h3>
  <div class="mt-3 grid gap-4 text-sm md:grid-cols-2">
    <div>
      <div class="text-text-secondary">Nome completo</div>
      <div class="font-medium text-text-primary"><?= Security::e($user->nome) ?></div>
    </div>
    <div>
      <div class="text-text-secondary">E-mail</div>
      <div class="font-medium text-text-primary"><?= Security::e($user->email) ?></div>
    </div>
    <div>
      <div class="text-text-secondary">Perfil</div>
      <?php if ($podeAlterarPerfil): ?>
        <!-- Ajuste pós-Bloco 4 (2026-10, pedido do RH): expõe o endpoint /admin/usuarios/{id}/role,
             que já existia no backend (User::attemptRoleUpdate(), com validação de perfil permitido,
             usuário existente e proteção do supervisor), agora também para RH — não só Admin. O ator
             nunca vê/edita o PRÓPRIO perfil por aqui ($podeAlterarPerfil já exclui esse caso no
             controller), o que também impede autoelevação. -->
        <form action="<?= $base ?>/admin/usuarios/<?= (int)$user->id ?>/role" method="post" class="mt-1 flex items-center gap-2">
          <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
          <input type="hidden" name="voltar" value="detalhe">
          <select name="role" aria-label="Perfil do usuário" class="rounded border border-border px-2 py-1 text-sm">
            <?php foreach (($rolesAtribuiveis ?? ['admin' => 'Admin', 'rh' => 'RH', 'viewer' => 'Viewer']) as $valorPerfil => $rotuloPerfil): ?>
              <option value="<?= $valorPerfil ?>" <?= $user->role === $valorPerfil ? 'selected' : '' ?>><?= $rotuloPerfil ?></option>
            <?php endforeach; ?>
          </select>
          <button class="<?= ui_btn('secundario') ?> h-8 px-3 text-xs">Salvar</button>
        </form>
      <?php else: ?>
        <div class="font-medium text-text-primary"><?= Security::e(strtoupper($user->role)) ?></div>
      <?php endif; ?>
      <?php if (!empty($alvoSupervisorGeral)): ?>
        <div class="mt-1"><?= ui_badge('Supervisor Geral', 'success') ?></div>
      <?php elseif (!empty($alvoInconsistente)): ?>
        <div class="mt-1 text-xs text-warning">Configuração inconsistente: is_supervisor=1 em conta sem perfil Admin. O flag não concede nenhum privilégio; a regularização é uma decisão administrativa.</div>
      <?php endif; ?>
      <?php if (!empty($podeAlterarSupervisorGeral)): ?>
        <form action="<?= $base ?>/admin/usuarios/<?= (int)$user->id ?>/supervisor-geral" method="post" class="mt-2">
          <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
          <input type="hidden" name="acao" value="<?= (int)$user->is_supervisor === 1 ? 'revogar' : 'conceder' ?>">
          <button class="<?= ui_btn('secundario') ?> h-8 px-3 text-xs"><?= (int)$user->is_supervisor === 1 ? 'Remover Supervisor Geral' : 'Conceder Supervisor Geral' ?></button>
        </form>
      <?php endif; ?>
    </div>
    <div>
      <div class="text-text-secondary">Status</div>
      <div class="mt-1"><?= ui_badge($isActive ? 'Ativo' : 'Inativo', $isActive ? 'success' : 'neutro') ?></div>
    </div>
    <div>
      <div class="text-text-secondary">Data de cadastro</div>
      <div class="font-medium text-text-primary"><?= !empty($user->created_at) ? DateHelper::formatLocal((string)$user->created_at) : '-' ?></div>
    </div>
    <div>
      <div class="text-text-secondary">Último reset de senha</div>
      <div class="font-medium text-text-primary"><?= !empty($user->last_password_reset_at) ? DateHelper::formatLocal((string)$user->last_password_reset_at) : '-' ?></div>
    </div>
  </div>
  </section>

  <?php
    // Gestor Imediato (usuarios.gestor_usuario_id): hierarquia própria do Portal, independente do aprovador de vaga.
    $gestor = $gestor ?? null;
    $gestorOptions = $gestorOptions ?? [];
    $gestorAtualId = $gestor !== null ? (int)$gestor['id'] : 0;
    $gestorAtualNaLista = false;
    foreach ($gestorOptions as $optGestor) {
        if ((int)$optGestor['id'] === $gestorAtualId) { $gestorAtualNaLista = true; }
    }
  ?>
  <section class="rounded-ds-md border border-border bg-surface-secondary p-5" id="gestor-imediato">
    <h3 class="text-lg font-semibold text-text-primary">Gestor imediato</h3>
    <p class="mt-1 text-sm text-text-secondary">
      Relação de hierarquia do Portal (outro usuário). É independente do aprovador de Solicitação de Vagas e não usa o cadastro legado de líderes.
    </p>
    <p class="mt-3 text-sm text-text-primary">
      <span class="text-text-secondary">Gestor configurado:</span>
      <?php if ($gestor === null): ?>
        <span class="font-medium">Sem gestor definido</span>
      <?php else: ?>
        <span class="font-medium"><?= Security::e((string)$gestor['nome']) ?></span>
        <span class="text-text-secondary">— <?= Security::e((string)$gestor['email']) ?></span>
        <?php if (empty($gestor['ativo'])): ?><?= ui_badge('Inativo', 'neutro', 'ml-1') ?><?php endif; ?>
      <?php endif; ?>
      <?php if (!empty($liderados)): ?><span class="ml-2 text-xs text-text-secondary">· este usuário lidera <?= (int)$liderados ?> pessoa(s) diretamente</span><?php endif; ?>
    </p>
    <?php if ($gestor !== null && empty($gestor['ativo'])): ?>
      <p class="mt-2 rounded border border-warning/30 bg-warning/10 px-3 py-2 text-sm text-warning">O gestor configurado está inativo. Ele foi mantido — substitua ou remova quando desejar.</p>
    <?php endif; ?>
    <?php if ($isAdminAtor): ?>
    <form action="<?= $base ?>/admin/usuarios/<?= (int)$user->id ?>/gestor" method="post" class="mt-4 space-y-3">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <div>
        <label for="gestor_usuario_id" class="block text-sm font-medium text-text-primary">Alterar gestor imediato</label>
        <select id="gestor_usuario_id" name="gestor_usuario_id" class="mt-1 w-full rounded border px-3 py-2 text-sm">
          <option value="">— Sem gestor definido</option>
          <?php if ($gestor !== null && !$gestorAtualNaLista): ?>
            <option value="<?= $gestorAtualId ?>" selected><?= Security::e((string)$gestor['nome'] . ' — ' . (string)$gestor['email']) ?> (atual<?= empty($gestor['ativo']) ? ', inativo' : '' ?>)</option>
          <?php endif; ?>
          <?php foreach ($gestorOptions as $opt): ?>
            <option value="<?= (int)$opt['id'] ?>" <?= $gestorAtualId === (int)$opt['id'] ? 'selected' : '' ?>><?= Security::e(UsuarioGestorService::rotuloOpcao($opt)) ?></option>
          <?php endforeach; ?>
        </select>
        <p class="mt-1 text-xs text-text-secondary">Só usuários ativos, nunca o próprio usuário nem quem já é liderado dele (evita ciclos).</p>
      </div>
      <button class="<?= ui_btn('primario') ?>">Salvar gestor imediato</button>
    </form>
    <?php else: ?>
    <p class="mt-3 text-sm text-text-secondary">O gestor imediato é gerenciado por um administrador.</p>
    <?php endif; ?>
  </section>

  <section class="rounded-ds-md border border-border bg-surface-secondary p-5">
    <h3 class="text-lg font-semibold text-text-primary">Solicitação de Vagas</h3>
    <p class="mt-1 text-sm text-text-secondary">
      A autorização e a hierarquia de aprovação pertencem ao usuário — não dependem de existir em Colaboradores nem no METADADOS.
      Um gestor PJ/terceiro opera normalmente sem qualquer vínculo.
    </p>

    <?php if ($isAdminAtor): ?>
    <form action="<?= $base ?>/admin/usuarios/<?= (int)$user->id ?>/vaga-acesso" method="post" class="mt-4 space-y-4">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <label class="flex items-center gap-3 text-sm">
        <input type="checkbox" name="pode_solicitar_vaga" value="1" <?= $podeSolicitarVaga ? 'checked' : '' ?> class="h-4 w-4 rounded border-border">
        <span class="font-medium text-text-primary">Pode solicitar vaga</span>
      </label>
      <?php if (strtolower((string)$user->role) === 'gestor'): ?>
        <p class="text-xs text-text-secondary">Para o perfil Gestor vale a permissão <strong>Solicitação de Vagas — Criar</strong>; esta caixa não é necessária. O aprovador abaixo é.</p>
      <?php endif; ?>

      <div>
        <label class="block text-sm font-medium text-text-primary">Aprovador / líder imediato</label>
        <select name="aprovador_usuario_id" class="mt-1 w-full rounded border px-3 py-2 text-sm">
          <option value="">— Sem aprovador configurado</option>
          <?php foreach ($aprovadorOptions as $opt): ?>
            <option value="<?= (int)$opt['id'] ?>" <?= (int)($user->aprovador_usuario_id ?? 0) === (int)$opt['id'] ? 'selected' : '' ?>>
              <?= Security::e($opt['nome'] . ' (' . strtoupper((string)$opt['role']) . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
        <p class="mt-1 text-xs text-text-secondary">
          Usado na 1ª etapa de aprovação (líder imediato). Se vazio: usuários comuns não conseguem concluir o envio;
          RH/Admin seguem direto para a etapa de RH.
        </p>
      </div>

      <button class="<?= ui_btn('primario') ?>">Salvar acesso a vagas</button>
    </form>
    <?php else: ?>
    <p class="mt-4 text-sm text-text-secondary">Acesso operacional a Solicitação de Vagas (autorização e aprovador) é gerenciado por um administrador.</p>
    <?php endif; ?>

    <div class="mt-6 border-t border-border pt-4">
      <div class="text-sm font-medium text-text-primary">Vínculo opcional com o METADADOS</div>
      <?php if ($vinculoMetadados): ?>
        <div class="mt-2 rounded-lg border border-border bg-white p-3 text-sm">
          <div class="font-semibold text-text-primary"><?= Security::e((string)$vinculoMetadados['nome']) ?></div>
          <div class="mt-1 text-text-secondary">
            <?= Security::e(trim(implode(' · ', array_filter([
              (string)($vinculoMetadados['empresa'] ?? ''),
              (string)($vinculoMetadados['unidade'] ?? ''),
              (string)($vinculoMetadados['setor'] ?? ''),
              (string)($vinculoMetadados['cargo'] ?? ''),
              'Contrato ' . (string)($vinculoMetadados['numero_contrato'] ?? ''),
            ])))) ?>
            <?php $situacaoVinculo = (string)($vinculoMetadados['situacao_contratual'] ?? ContratoSituacaoService::ATIVO); ?>
            <?= $situacaoVinculo === ContratoSituacaoService::ATIVO ? '' : Security::e(' — contrato ' . mb_strtolower(ContratoSituacaoService::rotulo($situacaoVinculo))) ?>
          </div>
          <form action="<?= $base ?>/admin/usuarios/<?= (int)$user->id ?>/metadados-vinculo" method="post" class="mt-3"
                data-desvincular-metadados="1"
                data-confirm-message="Desvincular este usuário do METADADOS?&#10;&#10;O vínculo com o contrato oficial será removido. O Cargo e os Setores atuais serão preservados como contexto manual e poderão ser alterados posteriormente.">
            <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
            <input type="hidden" name="acao" value="desvincular">
            <input type="hidden" name="confirmar_desvinculo" value="1">
            <p class="mb-2 text-xs text-text-secondary">
              O vínculo com o contrato oficial será removido. O Cargo e os Setores atuais são
              preservados como contexto manual e passam a ser editáveis.
            </p>
            <button class="text-sm text-danger hover:text-danger">Desvincular do METADADOS</button>
          </form>
        </div>
      <?php else: ?>
        <p class="mt-1 text-xs text-text-secondary">Nenhum vínculo. O usuário funciona normalmente sem vínculo (caso PJ/terceiro).</p>
        <form action="<?= $base ?>/admin/usuarios/<?= (int)$user->id ?>/metadados-vinculo" method="post" class="mt-3 space-y-2" data-metadados-vinculo="1" data-busca-url="<?= $base ?>/admin/usuarios/metadados/buscar">
          <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
          <input type="hidden" name="colaborador_metadados_id" value="" data-metadados-id="1">
          <input type="text" placeholder="Buscar pessoa/contrato ativo (nome, empresa, setor, cargo)" autocomplete="off"
                 class="w-full rounded border px-3 py-2 text-sm" data-metadados-busca="1">
          <div class="hidden rounded-lg border border-border bg-white text-sm" data-metadados-resultados="1"></div>
          <div class="hidden text-xs text-text-secondary" data-metadados-selecionado="1"></div>
          <button class="<?= ui_btn('primario') ?>" data-metadados-submit="1" disabled>Vincular contrato oficial</button>
        </form>
        <?php ui_script_pagina('usuarios.js'); // JS movido para assets/usuarios.js (CSP: sem <script> inline) ?>
      <?php endif; ?>
    </div>
  </section>
    </div>

    <div class="lg:col-span-4 space-y-6" data-usuario-detalhe-coluna-direita="1">
  <?php
    $ctx = $contexto ?? [];
    $cargosOficiais = $cargosOficiais ?? [];
    $setoresOficiais = $setoresOficiais ?? [];
    $cargoTravado = !empty($ctx['cargo_travado']);
    $setorPrincipalTravado = !empty($ctx['setor_principal_travado']);
    $vinculado = !empty($ctx['vinculado']);
    $principalId = $ctx['setor_principal']['setor_id'] ?? null;
    $adicionaisIds = array_map(static fn ($s) => (int)$s['setor_id'], $ctx['setores_adicionais'] ?? []);
    $rotuloCatalogo = static fn (array $r): string => trim((string)($r['descricao_oficial'] ?? '')) !== ''
        ? (string)$r['descricao_oficial'] : (string)$r['nome'];
  ?>
  <section class="rounded-ds-md border border-border bg-surface-secondary p-5">
    <h3 class="flex items-center gap-2 text-lg font-semibold text-text-primary">
      <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="9" y="3" width="6" height="6" rx="1"/><rect x="3" y="15" width="6" height="6" rx="1"/><rect x="15" y="15" width="6" height="6" rx="1"/><path d="M12 9v3M6 15v-1a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v1"/></svg>
      Contexto organizacional
    </h3>
    <p class="mt-1 text-sm text-text-secondary">
      Cargo e Setores usam exclusivamente os catálogos oficiais do METADADOS. Com vínculo a um
      contrato oficial, o Cargo principal e — quando o contrato informa — o Setor principal são
      herdados e ficam somente leitura.
    </p>

    <form action="<?= $base ?>/admin/usuarios/<?= (int)$user->id ?>/contexto-organizacional" method="post" class="mt-4 space-y-5">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">

      <div>
        <span class="block text-sm font-medium text-text-primary">Cargo principal</span>
        <?php if ($cargoTravado): ?>
          <div class="mt-1 flex flex-wrap items-center gap-2">
            <span class="font-medium text-text-primary"><?= Security::e((string)($ctx['cargo_rotulo'] ?? '—')) ?></span>
            <?= ui_badge('Herdado do METADADOS', 'primary') ?>
          </div>
          <p class="mt-1 text-xs text-text-secondary">Definido pelo contrato oficial vinculado. Não editável enquanto o vínculo existir.</p>
        <?php elseif ($vinculado && !empty($ctx['cargo_aviso'])): ?>
          <div class="mt-1 rounded-lg border border-warning/30 bg-warning/10 px-3 py-2 text-sm text-warning">
            <?= Security::e((string)$ctx['cargo_aviso']) ?>
          </div>
        <?php else: ?>
          <select name="cargo_id" class="mt-1 w-full rounded border px-3 py-2 text-sm">
            <option value="">— Sem cargo definido —</option>
            <?php foreach ($cargosOficiais as $c): ?>
              <option value="<?= (int)$c['id'] ?>" <?= (int)($ctx['cargo_id'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>>
                <?= Security::e($rotuloCatalogo($c)) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <p class="mt-1 text-xs text-text-secondary">Somente cargos oficiais. Cargo não define autorização nesta fase.</p>
        <?php endif; ?>
      </div>

      <div>
        <span class="block text-sm font-medium text-text-primary">Setor principal</span>
        <?php if ($setorPrincipalTravado): ?>
          <div class="mt-1 flex flex-wrap items-center gap-2">
            <span class="font-medium text-text-primary"><?= Security::e((string)($ctx['setor_principal']['rotulo'] ?? '—')) ?></span>
            <?= ui_badge('Herdado do METADADOS', 'primary') ?>
          </div>
          <p class="mt-1 text-xs text-text-secondary">Definido pelo Setor oficial do contrato. Não substituível manualmente.</p>
        <?php else: ?>
          <?php if ($vinculado && !empty($ctx['setor_aviso'])): ?>
            <div class="mt-1 mb-2 rounded-lg border border-warning/30 bg-warning/10 px-3 py-2 text-sm text-warning">
              <?= Security::e((string)$ctx['setor_aviso']) ?> — selecione um Setor principal manualmente.
            </div>
          <?php endif; ?>
          <select name="setor_principal_id" class="mt-1 w-full rounded border px-3 py-2 text-sm">
            <option value="">— Sem setor principal —</option>
            <?php foreach ($setoresOficiais as $s): ?>
              <option value="<?= (int)$s['id'] ?>" <?= (int)($principalId ?? 0) === (int)$s['id'] ? 'selected' : '' ?>>
                <?= Security::e($rotuloCatalogo($s)) ?>
              </option>
            <?php endforeach; ?>
          </select>
        <?php endif; ?>
      </div>

      <div>
        <span class="block text-sm font-medium text-text-primary">Setores adicionais de atuação</span>
        <p class="mt-1 text-xs text-text-secondary">Escopo extra concedido manualmente (origem MANUAL). O Setor principal não aparece aqui.</p>
        <div class="mt-2 grid gap-2 sm:grid-cols-2">
          <?php foreach ($setoresOficiais as $s): ?>
            <?php if ((int)$s['id'] === (int)($principalId ?? 0)) { continue; } ?>
            <label class="flex items-center gap-2 rounded-lg border border-border bg-white px-3 py-2 text-sm">
              <input type="checkbox" name="setores_adicionais[]" value="<?= (int)$s['id'] ?>"
                     class="h-4 w-4 rounded border-border"
                     <?= in_array((int)$s['id'], $adicionaisIds, true) ? 'checked' : '' ?>>
              <span class="text-text-primary"><?= Security::e($rotuloCatalogo($s)) ?></span>
            </label>
          <?php endforeach; ?>
          <?php if ($setoresOficiais === []): ?>
            <p class="text-sm text-text-secondary">Nenhum setor oficial disponível no catálogo.</p>
          <?php endif; ?>
        </div>
      </div>

      <button class="<?= ui_btn('primario') ?>">Salvar contexto organizacional</button>
    </form>
  </section>

  <?php
    // Bloco 7 (2026-10, pedido do RH): "Setores gerenciados" — relação própria, independente de
    // Setor principal/adicionais (acima) e de Gestor Imediato (gestor_usuario_id). Base do filtro
    // por Gestor no Dashboard de Integração/People Analytics.
    $podeAlterarSetoresGerenciados = !empty($podeAlterarSetoresGerenciados);
    $setoresGerenciados = $setoresGerenciados ?? [];
    $setoresGerenciadosIds = array_map(static fn(array $s): int => (int)$s['id'], $setoresGerenciados);
  ?>
  <?php if ($podeAlterarSetoresGerenciados): ?>
  <section class="rounded-ds-md border border-border bg-surface-secondary p-5">
    <h3 class="text-lg font-semibold text-text-primary">Setores gerenciados</h3>
    <p class="mt-1 text-sm text-text-secondary">
      Define os setores pelos quais este usuário possui responsabilidade gerencial. Essa
      configuração também poderá ser utilizada nos filtros gerenciais do Portal.
    </p>

    <form action="<?= $base ?>/admin/usuarios/<?= (int)$user->id ?>/setores-gerenciados" method="post" class="mt-4 space-y-4">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <div class="grid gap-2 sm:grid-cols-2">
        <?php foreach ($setoresOficiais as $s): ?>
          <label class="flex items-center gap-2 rounded-lg border border-border bg-white px-3 py-2 text-sm">
            <input type="checkbox" name="setores_gerenciados[]" value="<?= (int)$s['id'] ?>"
                   class="h-4 w-4 rounded border-border"
                   <?= in_array((int)$s['id'], $setoresGerenciadosIds, true) ? 'checked' : '' ?>>
            <span class="text-text-primary"><?= Security::e($rotuloCatalogo($s)) ?></span>
          </label>
        <?php endforeach; ?>
        <?php if ($setoresOficiais === []): ?>
          <p class="text-sm text-text-secondary">Nenhum setor oficial disponível no catálogo.</p>
        <?php endif; ?>
      </div>
      <button class="<?= ui_btn('primario') ?>">Salvar setores gerenciados</button>
    </form>
  </section>
  <?php endif; ?>

    </div>
  </div>

  <!-- Permissões de acesso: seção independente, FORA do grid de duas colunas, em largura total (a matriz horizontal precisa dela). -->
  <?php if ($isAdminAtor && ($excecoes ?? null) !== null): ?>
  <?php require_once APP_PATH . '/views/partials/permissoes-excecoes.php'; ui_script_pagina('usuarios-permissoes.js'); ?>
  <section class="mt-6 w-full rounded-ds-md border border-border bg-surface-secondary p-5" data-usuario-permissoes-largura-total="1">
    <h3 class="text-lg font-semibold text-text-primary">Permissões de acesso</h3>
    <p class="mt-1 text-sm text-text-secondary">
      O usuário herda o padrão do perfil. Use <em>Permitir</em> ou <em>Negar</em> só para as exceções. Nenhuma permissão amplia os
      setores: o que o usuário alcança segue sempre os <strong>Setores gerenciados</strong>.
    </p>
    <?php if (empty($herdaPerfil)): ?>
      <p class="mt-3 rounded border border-border bg-surface px-3 py-2 text-xs text-text-secondary" data-excecoes-legado="1">
        Usuário cadastrado antes da herança: os estados abaixo reproduzem o acesso atual. "Restaurar padrão do perfil" aplica o padrão completo.
      </p>
    <?php endif; ?>
    <?php if ((int)$user->id === (int)($_SESSION['user_id'] ?? 0)): ?>
      <p class="mt-3 text-sm text-text-secondary">Não é possível alterar as próprias permissões.</p>
    <?php else: ?>
    <form action="<?= $base ?>/admin/usuarios/<?= (int)$user->id ?>/permissoes" method="post" class="mt-4 space-y-4">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <?= ui_permissoes_excecoes($excecoes) ?>
      <button class="<?= ui_btn('primario') ?>">Salvar permissões</button>
    </form>
    <form action="<?= $base ?>/admin/usuarios/<?= (int)$user->id ?>/permissoes" method="post" class="mt-3" data-confirm-message="Descartar todas as exceções e aplicar o padrão do perfil?">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <input type="hidden" name="restaurar" value="1">
      <button class="<?= ui_btn('secundario') ?>">Restaurar padrão do perfil</button>
    </form>
    <?php endif; ?>
  </section>
  <?php elseif ($isAdminAtor): ?>
  <?php
    require_once APP_PATH . '/views/partials/matriz-permissoes.php';
    ui_script_pagina('matriz-permissoes.js');
    $diagnosticoPermissoes = $diagnosticoPermissoes ?? ['incompativeis' => [], 'pendentes' => [], 'transitorias' => []];
    $rolesMatriz = ['admin' => 'Admin', 'rh' => 'RH', 'gestor' => 'Gestor', 'viewer' => 'Leitor'];
    $opcoesPerfilMatriz = !empty($podeAlterarPerfil) ? ($rolesAtribuiveis ?? []) : [];
    if ($opcoesPerfilMatriz !== [] && !isset($opcoesPerfilMatriz[strtolower((string)$user->role)])) {
        $opcoesPerfilMatriz[strtolower((string)$user->role)] = $rolesMatriz[strtolower((string)$user->role)] ?? strtoupper((string)$user->role);
    }
  ?>
  <section class="mt-6 w-full rounded-ds-md border border-border bg-surface-secondary p-5" data-usuario-permissoes-largura-total="1">
    <h3 class="text-lg font-semibold text-text-primary">Permissões de acesso</h3>
    <p class="mt-1 text-sm text-text-secondary">
      Controla o que este usuário pode fazer em cada módulo. Administradores e RH possuem acesso total pelo perfil; para os demais, só o que estiver
      marcado aqui <strong>e</strong> for compatível com o perfil. A matriz mostra o que está realmente gravado — o modelo recomendado só é aplicado
      se você pedir (trocar o perfil ou "Restaurar modelo") e nada é salvo até clicar em <em>Salvar permissões</em>.
    </p>

    <?php if ($diagnosticoPermissoes['pendentes'] !== []): ?>
      <div class="mt-3 rounded border border-border bg-surface px-3 py-2 text-xs text-text-secondary">
        Mantidas por dependência operacional ainda não decidida (novas atribuições são recusadas): <?= Security::e(implode(', ', $diagnosticoPermissoes['pendentes'])) ?>
      </div>
    <?php endif; ?>
    <form action="<?= $base ?>/admin/usuarios/<?= (int)$user->id ?>/permissoes" method="post" class="mt-4 space-y-4">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <?php if ($opcoesPerfilMatriz !== []): ?>
        <div class="max-w-xs">
          <label for="matriz-perfil" class="block text-sm text-text-primary">Perfil</label>
          <select id="matriz-perfil" name="role" class="mt-1 w-full rounded border border-border px-2 py-1.5 text-sm">
            <?php foreach ($opcoesPerfilMatriz as $valorPerfil => $rotuloPerfil): ?>
              <option value="<?= Security::e($valorPerfil) ?>" <?= strtolower((string)$user->role) === $valorPerfil ? 'selected' : '' ?>><?= Security::e($rotuloPerfil) ?></option>
            <?php endforeach; ?>
          </select>
          <p class="mt-1 text-xs text-text-secondary">Trocar o perfil aqui só vale depois de <em>Salvar permissões</em> (perfil e permissões são gravados juntos).</p>
        </div>
      <?php endif; ?>
      <?= ui_matriz_permissoes($matriz, $opcoesPerfilMatriz !== [] ? 'matriz-perfil' : '') ?>
      <button class="<?= ui_btn('primario') ?>">Salvar permissões</button>
    </form>
  </section>
  <?php endif; ?>

  <?php if ($isAdminAtor): ?>
  <div class="responsive-form-actions mt-6">
    <form action="<?= $base ?>/admin/usuarios/<?= (int)$user->id ?>/status" method="post">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <input type="hidden" name="active" value="<?= $isActive ? '0' : '1' ?>">
      <button class="<?= ui_btn('primario') ?>">
        <?= $isActive ? 'Desativar usuário' : 'Ativar usuário' ?>
      </button>
    </form>
    <button type="button" id="open-password-modal" class="<?= ui_btn('secundario') ?>">
      Alterar Senha
    </button>
  </div>
  <?php endif; ?>
</div>
</div>
<?php if ($isAdminAtor): ?>
<div id="password-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/50 p-4">
  <div class="w-full max-w-md rounded bg-white p-6 shadow">
    <div class="responsive-header">
      <h3 class="text-lg font-semibold text-text-primary">Alterar senha do usuário</h3>
      <button type="button" id="close-password-modal" class="<?= ui_btn('secundario') ?>">Fechar</button>
    </div>
    <form id="password-change-form" class="mt-4 space-y-3" data-password-url="<?= $base ?>/api/admin/usuarios/<?= (int)$user->id ?>/password">
      <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
      <div>
        <label class="block text-sm font-medium text-text-primary">Nova senha</label>
        <input type="password" name="new_password" required minlength="12" class="mt-1 w-full border rounded px-3 py-2 text-sm" placeholder="Digite a nova senha">
        <p class="mt-1 text-xs text-text-secondary">Mínimo de 12 caracteres com maiúscula, minúscula, número e símbolo.</p>
      </div>
      <div class="text-sm text-text-secondary">Tem certeza que deseja alterar a senha deste usuário?</div>
      <div class="responsive-form-actions justify-end pt-2">
        <button type="button" id="cancel-password-modal" class="<?= ui_btn('secundario') ?>">Cancelar</button>
        <button type="submit" class="<?= ui_btn('primario') ?>">Confirmar alteração</button>
      </div>
    </form>
  </div>
</div>
<?php ui_script_pagina('usuarios.js'); // JS movido para assets/usuarios.js (CSP: sem <script> inline) ?>
<?php endif; ?>

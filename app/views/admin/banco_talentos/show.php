<?php
require_once APP_PATH . '/views/partials/modulo-topo.php';
/** Banco de Talentos — detalhe do cadastro (RH). Espera $c, $cargos, $consentimentos, $historico, $avisos, $situacao, $csrf, $podeGerenciar, $flash. */
$fmt = static fn(?string $d, string $f = 'd/m/Y H:i'): string => $d ? (new DateTimeImmutable($d))->format($f) : '—';
$rotuloEvento = [
    'cadastro_criado' => 'Cadastro criado', 'cadastro_confirmado' => 'E-mail confirmado', 'dados_atualizados' => 'Dados atualizados', 'disponibilidade' => 'Disponibilidade',
    'renovado' => 'Consentimento renovado', 'reativado' => 'Cadastro reativado', 'consentimento_retirado' => 'Consentimento retirado', 'vencido' => 'Vencimento',
    'inativado_rh' => 'Inativado pelo RH', 'nota_rh' => 'Anotação do RH', 'acesso_solicitado' => 'Link de acesso solicitado', 'nova_tentativa_cpf' => 'Nova inscrição com o mesmo CPF',
    'funcoes_interesse' => 'Funções de interesse', 'reativado_rh' => 'Reativado pelo RH', 'pendente_substituido' => 'Inscrição pendente refeita (dados não confirmados substituídos)',
    'troca_email_solicitada' => 'Troca de e-mail solicitada (aguardando confirmação)', 'email_alterado' => 'E-mail alterado (confirmado no novo endereço)',
    'cargo_atribuido' => 'Cargo atribuído', 'processo_seletivo' => 'Processo seletivo (Kanban)',
    'email_aceito_smtp' => 'E-mail aceito pelo SMTP (entrega não confirmada)', 'email_falhou' => 'E-mail não enviado',
];
$rotuloAcao = ['concedido' => 'Concedido', 'renovado' => 'Renovado', 'retirado' => 'Retirado'];
$card = 'rounded-ds-lg border border-border bg-surface p-5 shadow-resting';
?>
<div class="space-y-4" data-bt-admin-detalhe="1">
  <?= ui_modulo_topo($base, 'recrutamento', 'banco-talentos', ['titulo' => $c['nome'], 'descricao' => 'Cadastro no Banco de Talentos — dados pessoais restritos'], [['label' => $c['nome'], 'href' => null]]) ?>
  <?php if (!empty($flash)): ?><div class="rounded-ds-md border border-primary-200 bg-primary-50 px-4 py-3 text-sm font-medium text-primary-800" role="status"><?= Security::e($flash) ?></div><?php endif; ?>
  <p><a class="text-sm font-medium text-primary-700 underline" href="<?= $base ?>/admin/banco-de-talentos">← Voltar à lista</a></p>

  <div class="grid gap-4 lg:grid-cols-3">
    <section class="<?= $card ?> lg:col-span-2">
      <h2 class="text-ds-h3 font-bold text-text-primary">Dados</h2>
      <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
        <div><dt class="text-text-secondary">CPF</dt><dd class="font-semibold"><span data-bt-cpf="1"><?= Security::e(CpfApresentacao::exibir((string)$c['cpf'])) ?></span>
          <?php if (CpfApresentacao::podeVerCompleto()): ?><button type="button" class="ml-2 rounded-ds-md border border-border px-2 py-0.5 text-xs font-semibold text-primary-700 hover:bg-surface-secondary" data-copiar-texto="[data-bt-cpf]" aria-label="Copiar CPF">Copiar</button><?php endif; ?></dd></div>
        <div><dt class="text-text-secondary">E-mail</dt><dd class="font-semibold"><?= Security::e($c['email']) ?></dd></div>
        <div><dt class="text-text-secondary">Telefone</dt><dd class="font-semibold"><?= Security::e($c['telefone']) ?></dd></div>
        <?php if (!empty($c['cargo_atribuido_nome'])): ?><div><dt class="text-text-secondary">Cargo atribuído pelo RH</dt><dd class="font-semibold" data-bt-cargo-atribuido="1"><?= Security::e($c['cargo_atribuido_nome']) ?></dd></div><?php endif; ?>
        <div><dt class="text-text-secondary">Cadastrado em</dt><dd class="font-semibold"><?= Security::e($fmt($c['created_at'])) ?></dd></div>
        <?php if (!empty($funcoes)): ?><div class="sm:col-span-2" data-bt-funcoes-candidato="1"><dt class="text-text-secondary">Funções de interesse</dt>
          <dd class="mt-1 flex flex-wrap gap-2"><?php foreach ($funcoes as $fn): ?><span class="rounded-full bg-primary-50 px-3 py-1 text-xs font-semibold text-primary-800"><?= Security::e($fn['nome']) ?><span class="font-normal text-text-secondary"><?= $fn['origem'] === 'migracao' ? ' (derivada de cargo)' : '' ?><?= !$fn['ativo'] ? ' (inativa)' : '' ?></span></span><?php endforeach; ?></dd></div><?php endif; ?>
        <?php if ($cargos !== []): ?><div class="sm:col-span-2"><dt class="text-text-secondary">Cargos de interesse (catálogo oficial)</dt>
          <dd class="mt-1 flex flex-wrap gap-2"><?php foreach ($cargos as $cg): ?><span class="rounded-full bg-primary-50 px-3 py-1 text-xs font-semibold text-primary-800"><?= Security::e($cg['nome']) ?><?php if (!empty($cg['codigo_cargo'])): ?> <span class="font-normal text-text-secondary">(cód. <?= Security::e($cg['codigo_cargo']) ?>)</span><?php endif; ?></span><?php endforeach; ?></dd></div><?php endif; ?>
        <div class="sm:col-span-2"><dt class="text-text-secondary">Experiência</dt><dd class="whitespace-pre-line"><?= Security::e($c['experiencia']) ?></dd></div>
        <?php if (!empty($c['qualificacoes'])): ?><div class="sm:col-span-2"><dt class="text-text-secondary">Qualificações</dt><dd class="whitespace-pre-line"><?= Security::e($c['qualificacoes']) ?></dd></div><?php endif; ?>
      </dl>
      <?php if (!empty($c['curriculo_arquivo'])): ?>
        <p class="mt-4"><a class="inline-flex h-10 items-center rounded-ds-md border border-border px-4 text-sm font-semibold text-primary-700 hover:bg-surface-secondary" href="<?= $base ?>/admin/banco-de-talentos/<?= (int)$c['id'] ?>/curriculo" data-bt-curriculo="1">Baixar currículo (PDF)</a>
        <span class="ml-2 text-xs text-text-secondary">atualizado em <?= Security::e($fmt($c['curriculo_atualizado_em'])) ?> · o download é registrado</span></p>
      <?php endif; ?>
    </section>

    <section class="<?= $card ?>" data-bt-situacao="<?= Security::e($situacao['chave']) ?>">
      <h2 class="text-ds-h3 font-bold text-text-primary">Situação</h2>
      <dl class="mt-3 space-y-3 text-sm">
        <div><dt class="text-text-secondary">Cadastro</dt><dd class="font-semibold"><?= Security::e($situacao['rotulo']) ?></dd></div>
        <div><dt class="text-text-secondary">Válido até</dt><dd class="font-semibold"><?= Security::e($fmt($c['expira_em'], 'd/m/Y')) ?></dd></div>
        <div><dt class="text-text-secondary">Disponibilidade</dt><dd class="font-semibold"><?= $c['disponibilidade'] === 'disponivel' ? 'Disponível' : 'Temporariamente indisponível' ?></dd></div>
        <div><dt class="text-text-secondary">Termo aceito</dt><dd class="font-semibold"><?= Security::e($c['termo_versao']) ?></dd></div>
        <div><dt class="text-text-secondary">Convites futuros</dt><dd class="font-semibold"><?= ($c['status'] === 'ativo' && $c['disponibilidade'] === 'disponivel') ? 'Permitidos' : 'Bloqueados' ?></dd></div>
      </dl>
    </section>
  </div>

  <?php if ($podeGerenciar && !empty($processo)) { require __DIR__ . '/_processo.php'; } ?>

  <?php if ($podeGerenciar): ?>
  <section class="<?= $card ?>" data-bt-intervencoes="1">
    <h2 class="text-ds-h3 font-bold text-text-primary">Intervenções do RH</h2>
    <div class="mt-3 grid gap-4 md:grid-cols-3">
      <form method="post" action="<?= $base ?>/admin/banco-de-talentos/<?= (int)$c['id'] ?>/disponibilidade" class="space-y-2">
        <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
        <label for="bt-disp" class="block text-ds-label font-semibold">Disponibilidade</label>
        <select id="bt-disp" name="disponibilidade" class="w-full rounded-ds-md border border-border bg-surface px-3 py-2 text-sm">
          <option value="disponivel" <?= $c['disponibilidade'] === 'disponivel' ? 'selected' : '' ?>>Disponível</option>
          <option value="indisponivel" <?= $c['disponibilidade'] === 'indisponivel' ? 'selected' : '' ?>>Temporariamente indisponível</option></select>
        <button type="submit" class="inline-flex h-10 items-center rounded-ds-md border border-border px-4 text-sm font-semibold text-primary-700 hover:bg-surface-secondary">Salvar</button>
      </form>
      <form method="post" action="<?= $base ?>/admin/banco-de-talentos/<?= (int)$c['id'] ?>/nota" class="space-y-2">
        <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
        <label for="bt-nota" class="block text-ds-label font-semibold">Anotação (uso interno)</label>
        <textarea id="bt-nota" name="nota" rows="2" maxlength="500" required class="w-full rounded-ds-md border border-border bg-surface px-3 py-2 text-sm"></textarea>
        <button type="submit" class="inline-flex h-10 items-center rounded-ds-md border border-border px-4 text-sm font-semibold text-primary-700 hover:bg-surface-secondary">Registrar</button>
      </form>
      <?php if ($c['status'] === 'ativo'): ?>
      <form method="post" action="<?= $base ?>/admin/banco-de-talentos/<?= (int)$c['id'] ?>/inativar" class="space-y-2">
        <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
        <label for="bt-motivo" class="block text-ds-label font-semibold">Inativar cadastro</label>
        <input id="bt-motivo" name="motivo" maxlength="300" placeholder="Motivo (registrado no histórico)" class="w-full rounded-ds-md border border-border bg-surface px-3 py-2 text-sm">
        <button type="submit" class="inline-flex h-10 items-center rounded-ds-md border border-danger px-4 text-sm font-semibold text-danger hover:bg-danger/10">Inativar</button>
        <p class="text-xs text-text-secondary">O candidato não consegue reativar por conta própria: só o RH (botão “Reativar”).</p>
      </form>
      <?php endif; ?>
      <?php if (BancoTalentosService::bloqueadoPeloRh($c)): ?>
      <form method="post" action="<?= $base ?>/admin/banco-de-talentos/<?= (int)$c['id'] ?>/reativar" class="space-y-2" data-bt-reativar="1">
        <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
        <label for="bt-motivo-reativar" class="block text-ds-label font-semibold">Reativar cadastro inativado pelo RH</label>
        <input id="bt-motivo-reativar" name="motivo" maxlength="300" required placeholder="Motivo (registrado no histórico)" class="w-full rounded-ds-md border border-border bg-surface px-3 py-2 text-sm">
        <button type="submit" class="inline-flex h-10 items-center rounded-ds-md border border-border px-4 text-sm font-semibold text-primary-700 hover:bg-surface-secondary">Reativar</button>
        <p class="text-xs text-text-secondary">Volta a ativo se a validade ainda não venceu; se venceu, o candidato renova o consentimento normalmente.</p>
      </form>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <div class="grid gap-4 lg:grid-cols-2">
    <section class="<?= $card ?>" data-bt-consentimentos="1">
      <h2 class="text-ds-h3 font-bold text-text-primary">Consentimento</h2>
      <ul class="mt-3 space-y-2 text-sm text-text-secondary">
        <?php foreach ($consentimentos as $co): ?>
          <li><strong class="text-text-primary"><?= Security::e($rotuloAcao[$co['acao']] ?? $co['acao']) ?></strong> · <?= Security::e($fmt($co['created_at'])) ?> · termo <?= Security::e($co['termo_versao']) ?> · origem <?= Security::e($co['origem']) ?><div class="text-xs"><?= Security::e($co['finalidade']) ?></div></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($avisos !== []): ?>
        <h3 class="mt-4 text-sm font-semibold text-text-primary">Avisos de vencimento</h3>
        <ul class="mt-1 space-y-1 text-xs text-text-secondary"><?php foreach ($avisos as $av): ?><li><?= Security::e($av['tipo']) ?> · <?= Security::e($av['resultado']) ?><?= $av['enviado_em'] ? ' em ' . Security::e($fmt($av['enviado_em'])) : '' ?></li><?php endforeach; ?></ul>
      <?php endif; ?>
    </section>
    <section class="<?= $card ?>" data-bt-historico="1">
      <h2 class="text-ds-h3 font-bold text-text-primary">Histórico</h2>
      <ul class="mt-3 space-y-2 text-sm text-text-secondary">
        <?php foreach ($historico as $h): ?>
          <li><strong class="text-text-primary"><?= Security::e($rotuloEvento[$h['evento']] ?? $h['evento']) ?></strong> · <?= Security::e($fmt($h['created_at'])) ?><?= !empty($h['usuario_nome']) ? ' · ' . Security::e($h['usuario_nome']) : '' ?>
            <?php if (!empty($h['detalhe'])): ?><div class="text-xs"><?= Security::e($h['detalhe']) ?></div><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    </section>
  </div>
</div>
<script src="<?= Security::e($base) ?>/assets/bt-processo.js?v=<?= urlencode(Config::assetVersion('assets/bt-processo.js')) ?>" defer></script>

<?php
require_once APP_PATH . '/views/partials/modulo-topo.php';
$editing = !empty($vaga);
?>
<div class="space-y-4">
  <?= ui_modulo_topo($base, 'recrutamento', 'vagas', [
      'titulo' => $editing ? 'Editar vaga' : 'Nova vaga',
      'descricao' => 'Cadastro manual de vaga (exceção ao fluxo Solicitação de Vaga → aprovação → rascunho → publicar).',
  ], [['label' => $editing ? 'Editar vaga' : 'Nova vaga', 'href' => null]]) ?>
  <div class="responsive-panel max-w-3xl">
  <?php if (!empty($error)): ?>
    <div class="mt-3 bg-danger/10 border border-danger/30 text-danger px-3 py-2 rounded"><?= Security::e($error) ?></div>
  <?php endif; ?>
  <form class="mt-4 space-y-3" action="<?= $editing ? $base . '/admin/vagas/editar/' . (int)$vaga['id'] : $base . '/admin/vagas/novo' ?>" method="post">
    <input type="hidden" name="csrf" value="<?= Security::e($csrf) ?>">
    <div>
      <label class="block text-ds-label text-text-primary">Título</label>
      <input type="text" name="titulo" value="<?= Security::e($vaga['titulo'] ?? '') ?>" required class="mt-1 w-full border rounded px-3 py-2" />
    </div>
    <div>
      <label class="block text-ds-label text-text-primary">Descrição</label>
      <textarea name="descricao" rows="4" class="mt-1 w-full border rounded px-3 py-2" required><?= Security::e($vaga['descricao'] ?? '') ?></textarea>
    </div>
    <div>
      <label class="block text-ds-label text-text-primary">Requisitos</label>
      <textarea name="requisitos" rows="3" class="mt-1 w-full border rounded px-3 py-2" required><?= Security::e($vaga['requisitos'] ?? '') ?></textarea>
    </div>
    <?php if (!empty($setorAtivoNoSchema)):
        $setorOpcoes = $setorOpcoes ?? [];
        $setorSel = $setorSelecionado ?? null;
        $setorDeps = $setorDependencias ?? ['candidaturas' => 0, 'solicitacao' => false, 'beneficios' => 0];
        $daSolicitacao = $setorDaSolicitacao ?? null;
        $atualId = $setorAtualId ?? null;
        $travado = $daSolicitacao !== null; // vaga originada de solicitação: o setor é o da solicitação
        if ($travado) { $setorSel = $daSolicitacao; }
        $historicaSemSetor = $editing && $atualId === null && !$travado;
    ?>
    <div class="rounded-ds-md border border-border bg-surface-secondary p-3">
      <label for="setor_id" class="block text-ds-label text-text-primary">Setor responsável <?= $historicaSemSetor ? '' : '<span class="text-danger" aria-hidden="true">*</span>' ?></label>
      <select id="setor_id" name="setor_id" <?= $historicaSemSetor ? '' : 'required' ?> <?= $travado ? 'disabled' : '' ?> class="mt-1 w-full border rounded px-3 py-2">
        <option value=""><?= $historicaSemSetor ? '— sem setor (vaga histórica): selecione para regularizar —' : 'Selecione o setor responsável' ?></option>
        <?php foreach ($setorOpcoes as $sid => $rotulo): ?>
          <option value="<?= (int)$sid ?>" <?= (int)$setorSel === (int)$sid ? 'selected' : '' ?>><?= Security::e($rotulo) ?></option>
        <?php endforeach; ?>
      </select>
      <?php if ($travado): ?>
        <input type="hidden" name="setor_id" value="<?= (int)$daSolicitacao ?>">
        <p class="mt-1 text-xs text-text-secondary">Esta vaga se originou de uma solicitação: o setor é o da solicitação e não pode ser alterado aqui.</p>
      <?php else: ?>
        <p class="mt-1 text-xs text-text-secondary">Setor oficial do cadastro do Portal. É a base do controle de acesso por setor: <strong>não</strong> é o texto livre do campo Área.</p>
      <?php endif; ?>
      <?php if ($editing && !$travado && $atualId !== null && $setorDeps['candidaturas'] > 0): ?>
        <label class="mt-2 flex items-start gap-2 rounded border border-warning/40 bg-warning/10 px-3 py-2 text-xs text-text-primary">
          <input type="checkbox" name="confirmar_mudanca_setor" value="1" class="mt-0.5" <?= !empty($setorMudancaPendente) ? 'checked' : '' ?>>
          <span>Esta vaga tem <strong><?= (int)$setorDeps['candidaturas'] ?></strong> candidatura(s). Se eu trocar o setor, confirmo que entendo que isso muda quem poderá ver esses candidatos no futuro. A alteração será registrada.</span>
        </label>
      <?php endif; ?>
      <?php if ($historicaSemSetor): ?>
        <p class="mt-1 text-xs text-warning">Vaga histórica sem setor identificado: pode ser salva assim, mas informe o setor assim que confirmá-lo. Após definido, o setor passa a ser obrigatório.</p>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if (!empty($cargoDaSolicitacao)): ?>
    <div class="rounded-ds-md border border-border bg-surface-secondary p-3" data-vaga-cargo="solicitacao">
      <p class="text-ds-label text-text-primary">Cargo oficial: <strong><?= Security::e($cargoDaSolicitacao) ?></strong></p>
      <p class="mt-1 text-xs text-text-secondary">Definido pela solicitação que originou a vaga.</p>
    </div>
    <?php elseif (isset($cargoOpcoes)): ?>
    <div>
      <?php
        // Cargos de cadastro LOCAL autorizados pelo RH entram só para o setor selecionado (o JS atualiza ao trocar o setor).
        $locaisPorSetor = $cargoLocaisPorSetor ?? [];
        $setorParaCargo = (int)($setorSel ?? 0);
        $locaisDoSetor = $setorParaCargo > 0 ? ($locaisPorSetor[$setorParaCargo] ?? []) : [];
        $jaListados = array_map('intval', array_keys($cargoOpcoes));
      ?>
      <label for="cargo_id" class="block text-ds-label text-text-primary">Cargo <span class="text-text-muted font-normal">(opcional)</span></label>
      <select id="cargo_id" name="cargo_id" class="mt-1 w-full border rounded px-3 py-2" data-vaga-cargo-select="1" data-cargos-locais="<?= Security::e((string)json_encode($locaisPorSetor, JSON_UNESCAPED_UNICODE)) ?>">
        <option value="">Sem cargo informado</option>
        <?php foreach ($cargoOpcoes as $cid => $rotulo): ?>
          <option value="<?= (int)$cid ?>" <?= (int)($cargoSelecionado ?? 0) === (int)$cid ? 'selected' : '' ?>><?= Security::e($rotulo) ?></option>
        <?php endforeach; ?>
        <?php foreach ($locaisDoSetor as $local): if (in_array((int)$local['id'], $jaListados, true)) { continue; } ?>
          <option value="<?= (int)$local['id'] ?>" data-cargo-local="1" <?= (int)($cargoSelecionado ?? 0) === (int)$local['id'] ? 'selected' : '' ?>><?= Security::e($local['nome']) ?></option>
        <?php endforeach; ?>
      </select>
      <p class="mt-1 text-xs text-text-secondary">Não aparece no site. É usado para encontrar talentos compatíveis no Banco de Talentos. Cargos de cadastro local só aparecem depois de escolher um setor para o qual o RH os autorizou.</p>
    </div>
    <?php endif; ?>
    <div class="grid gap-3 md:grid-cols-2">
      <div>
        <label class="block text-ds-label text-text-primary">Área <span class="text-text-muted font-normal">(texto exibido no site)</span></label>
        <input type="text" name="area" value="<?= Security::e($vaga['area'] ?? '') ?>" class="mt-1 w-full border rounded px-3 py-2" />
      </div>
      <div>
        <label class="block text-ds-label text-text-primary">Local</label>
        <input type="text" name="local" value="<?= Security::e($vaga['local'] ?? '') ?>" class="mt-1 w-full border rounded px-3 py-2" />
      </div>
    </div>
    <div>
      <label class="block text-ds-label text-text-primary">Empresa / Tenant</label>
      <select name="empresa_id" class="mt-1 w-full border rounded px-3 py-2">
        <option value="">Usar tenant padrão do recrutamento</option>
        <?php foreach (($empresas ?? []) as $empresa): ?>
          <option value="<?= (int)$empresa['id'] ?>" <?= (int)($vaga['empresa_id'] ?? 0) === (int)$empresa['id'] ? 'selected' : '' ?>>
            <?= Security::e($empresa['nome']) ?><?= (int)($empresa['ativo'] ?? 1) === 1 ? '' : ' (inativa)' ?>
          </option>
        <?php endforeach; ?>
      </select>
      <p class="mt-1 text-xs text-text-secondary">Quando a vaga estiver vinculada a uma empresa, o webhook utiliza esse tenant; caso contrário, utiliza a configuração padrão.</p>
    </div>
    <div>
      <label class="block text-ds-label text-text-primary">Benefícios oferecidos nesta vaga</label>
      <p class="mt-1 text-xs text-text-secondary">Selecione somente os benefícios aplicáveis a esta vaga. Apenas os itens marcados serão exibidos para os candidatos na página pública.</p>
      <?php $beneficiosCatalogo = $beneficiosCatalogo ?? []; $beneficioIdsSelecionados = $beneficioIdsSelecionados ?? []; ?>
      <?php if ($beneficiosCatalogo === []): ?>
        <p class="mt-2 text-sm text-text-secondary">Nenhum benefício ativo cadastrado no catálogo.</p>
      <?php else: ?>
        <div class="mt-2 grid gap-3 md:grid-cols-2">
          <?php foreach ($beneficiosCatalogo as $beneficio): ?>
            <label class="flex items-start gap-2 rounded border px-3 py-2 text-sm">
              <input type="checkbox" name="beneficio_ids[]" value="<?= (int)$beneficio['id'] ?>" <?= in_array((int)$beneficio['id'], $beneficioIdsSelecionados, true) ? 'checked' : '' ?> class="mt-0.5" />
              <span>
                <span class="font-medium text-text-primary"><?= Security::e($beneficio['nome']) ?></span>
                <?php if (!empty($beneficio['parceiro'])): ?>
                  <span class="text-text-muted"> • <?= Security::e($beneficio['parceiro']) ?></span>
                <?php endif; ?>
              </span>
            </label>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php if (!empty($visibilidadeSuportada)): ?>
    <fieldset class="rounded-ds-md border border-border p-4" data-vaga-visibilidade="1">
      <legend class="px-1 text-sm font-semibold text-text-primary">Visibilidade da vaga</legend>
      <select name="visibilidade" class="mt-1 h-11 w-full rounded-ds-md border border-border bg-surface px-3 text-[14px] sm:w-72" data-visibilidade-select="1" data-visibilidade-original="<?= Security::e((string)$visibilidadeAtual) ?>">
        <option value="publica" <?= $visibilidadeAtual !== 'confidencial' ? 'selected' : '' ?>>Pública — aparece no site</option>
        <option value="confidencial" <?= $visibilidadeAtual === 'confidencial' ? 'selected' : '' ?>>Confidencial — só por link exclusivo</option>
      </select>
      <p class="mt-2 text-xs text-text-secondary">Vaga confidencial não aparece no site, em buscas nem na API pública. Só quem recebe o link exclusivo consegue se candidatar, e só Admin e RH enxergam a vaga e as candidaturas dentro do Portal.</p>
      <?php if (empty($visibilidadeProntoLinks['ok'])): ?>
        <p class="mt-2 rounded border border-warning/30 bg-warning/10 px-3 py-2 text-xs text-text-primary"><?= Security::e((string)$visibilidadeProntoLinks['erro']) ?> Enquanto isso, não é possível tornar vagas confidenciais.</p>
      <?php endif; ?>
      <div data-visibilidade-aviso="1" class="mt-2 hidden text-xs text-text-secondary">
        <?php if (!empty($visibilidadeComSolicitacao)): ?>
          <strong>Atenção:</strong> esta vaga nasceu de uma Solicitação de Vaga. A solicitação continua visível para o solicitante, os aprovadores e os Gestores do setor; a vaga e as candidaturas não.
        <?php else: ?>
          O link exclusivo é criado automaticamente ao salvar e fica disponível na listagem de vagas.
        <?php endif; ?>
      </div>
      <?php if (!empty($visibilidadeComSolicitacao)): ?>
      <div class="mt-3 hidden rounded border border-warning/40 bg-warning/10 px-3 py-2 text-sm font-semibold text-text-primary" role="alert" data-visibilidade-origem="1">
        A solicitação de origem permanece visível aos usuários autorizados no fluxo de aprovação. Para processos totalmente sigilosos, crie uma vaga diretamente pelo RH.
      </div>
      <label class="mt-2 hidden items-start gap-2 text-sm" data-visibilidade-confirmar-origem="1">
        <input type="checkbox" name="confirmar_origem_solicitacao" value="1" class="mt-1" />
        <span>Li o aviso e confirmo que a solicitação de origem continuará visível no fluxo de aprovação.</span>
      </label>
      <?php endif; ?>
      <label class="mt-3 hidden items-start gap-2 text-sm" data-visibilidade-confirmar="1">
        <input type="checkbox" name="confirmar_visibilidade" value="1" class="mt-1" />
        <span data-confirmar-texto="1" data-texto-publica="Confirmo que esta vaga será divulgada publicamente no site e que o link exclusivo deixará de funcionar." data-texto-confidencial="Confirmo a mudança para confidencial<?= !empty($visibilidadeVagaPublicada) ? ' (a vaga está publicada: ela sai do site)' : '' ?>.">Confirmo a mudança de visibilidade.</span>
      </label>
      <?php if (!empty($visibilidadeHistorico)): ?>
        <details class="mt-3 text-xs text-text-secondary"><summary class="cursor-pointer font-semibold">Histórico de visibilidade e link</summary>
          <ul class="mt-2 space-y-1">
            <?php foreach ($visibilidadeHistorico as $h): ?>
              <li><?= Security::e((string)$h['criado_em']) ?> — <?= Security::e((string)$h['evento']) ?><?= !empty($h['detalhe']) ? ' (' . Security::e((string)$h['detalhe']) . ')' : '' ?></li>
            <?php endforeach; ?>
          </ul>
        </details>
      <?php endif; ?>
    </fieldset>
    <?php endif; ?>
    <label class="inline-flex items-center space-x-2">
      <input type="checkbox" name="ativo" <?= VagaVisibilidadeService::estaAberta($vaga) ? 'checked' : '' ?> />
      <span class="text-sm">Ativo</span>
    </label>
    <div class="responsive-form-actions pt-2">
      <button class="<?= ui_btn('primario') ?>">Salvar</button>
      <a href="<?= $base ?>/admin/vagas" class="<?= ui_btn('ghost') ?>">Cancelar</a>
    </div>
  </form>
  </div>
  <?php if ($editing && !empty($talentos)): $tc = $talentos['contexto']; ?>
  <section class="responsive-panel max-w-3xl" data-vaga-talentos="1" aria-labelledby="vaga-talentos-titulo">
    <h2 id="vaga-talentos-titulo" class="text-base font-semibold text-text-primary">Talentos compatíveis</h2>
    <?php if ($tc['cargo']['id'] === null): ?>
      <p class="mt-1 text-sm text-text-secondary">Informe e salve o cargo oficial da vaga para consultar o Banco de Talentos.</p>
    <?php else: ?>
      <p class="mt-1 text-sm text-text-secondary"><strong><?= (int)$talentos['total'] ?></strong> disponível(is) para o cargo salvo (<?= Security::e($tc['cargo']['nome']) ?>)<?= $talentos['indisponiveis'] > 0 ? ' · ' . (int)$talentos['indisponiveis'] . ' indisponível(is) no momento' : '' ?>.</p>
    <?php endif; ?>
    <a class="mt-2 inline-block text-sm font-semibold text-primary-700 underline" href="<?= $base ?>/admin/vagas/<?= (int)$vaga['id'] ?>/talentos">Consultar talentos compatíveis</a>
  </section>
  <?php endif; ?>
</div>
<?php if (!empty($visibilidadeSuportada)): ?>
<script src="<?= Security::e($base) ?>/assets/vagas-confidenciais.js?v=<?= urlencode(Config::assetVersion('assets/vagas-confidenciais.js')) ?>" defer></script>
<?php endif; ?>

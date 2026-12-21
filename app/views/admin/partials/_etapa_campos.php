<?php
/**
 * Campos de metadados por etapa do Kanban de candidatos — UMA definição para o modal do Kanban (modo "modal": data-stage-modal-*) e para
 * o formulário do Banco de Talentos (modo "form": name= + data-etapa-grupo/campo). As exigências em si são validadas no servidor
 * (RecruitmentStageMetadataValidator); isto só coleta. Espera $modo ('modal'|'form').
 */
$modo = ($modo ?? 'modal') === 'form' ? 'form' : 'modal';
$f = static fn(string $n): string => $modo === 'modal'
    ? 'data-stage-modal-field="' . $n . '"'
    : 'name="' . $n . '" data-etapa-campo="' . $n . '"' . ($n === 'confirm' ? ' value="1"' : '');
$g = static fn(string $n): string => ($modo === 'modal' ? 'data-stage-modal-group="' : 'data-etapa-grupo="') . $n . '"';
?>
        <div class="hidden grid gap-4 sm:grid-cols-2" <?= $g('entrevista') ?>>
          <div>
            <label class="block text-sm font-medium text-text-primary">Data da entrevista *</label>
            <input type="text" <?= $f('interview_date') ?> placeholder="DD/MM/AAAA" data-mask-date="1" class="mt-1 w-full rounded border px-3 py-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-text-primary">Horário da entrevista *</label>
            <input type="time" <?= $f('interview_time') ?> class="mt-1 w-full rounded border px-3 py-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-text-primary">Local da entrevista</label>
            <input type="text" <?= $f('interview_location') ?> placeholder="Sala, endereço ou observação" class="mt-1 w-full rounded border px-3 py-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-text-primary">Link da entrevista</label>
            <input type="url" <?= $f('interview_link') ?> placeholder="https://..." class="mt-1 w-full rounded border px-3 py-2 text-sm">
          </div>
          <p class="sm:col-span-2 text-xs text-text-secondary">Preencha local ou link da entrevista (pelo menos um é obrigatório).</p>
        </div>

        <div class="hidden grid gap-4 sm:grid-cols-2" <?= $g('testes') ?>>
          <div>
            <label class="block text-sm font-medium text-text-primary">Nome do teste *</label>
            <input type="text" <?= $f('test_name') ?> placeholder="Ex.: Teste comportamental" class="mt-1 w-full rounded border px-3 py-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-text-primary">Prazo do teste *</label>
            <input type="text" <?= $f('deadline') ?> placeholder="DD/MM/AAAA" data-mask-date="1" class="mt-1 w-full rounded border px-3 py-2 text-sm">
          </div>
        </div>

        <div class="hidden space-y-4" <?= $g('admissao') ?>>
          <div>
            <label class="block text-sm font-medium text-text-primary">Data de admissão *</label>
            <input type="text" <?= $f('admission_date') ?> placeholder="DD/MM/AAAA" data-mask-date="1" class="mt-1 w-full rounded border px-3 py-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-text-primary">Observações da admissão *</label>
            <textarea <?= $f('admission_notes') ?> rows="3" placeholder="Documentos, pendências ou orientações da admissão" class="mt-1 w-full rounded border px-3 py-2 text-sm"></textarea>
          </div>
        </div>

        <div class="hidden space-y-4" <?= $g('reprovado') ?>>
          <div>
            <label class="block text-sm font-medium text-text-primary">Motivo da reprovação (uso interno) *</label>
            <textarea <?= $f('observacoes') ?> rows="3" placeholder="Este texto nunca é enviado ao candidato" class="mt-1 w-full rounded border px-3 py-2 text-sm"></textarea>
          </div>
          <label class="flex items-center gap-2 text-sm text-text-primary">
            <input type="checkbox" <?= $f('confirm') ?> class="rounded border-border text-primary-700 focus:ring-primary-100">
            Confirmo que desejo reprovar este candidato.
          </label>
        </div>
<?php if ($modo === 'modal'): ?>

        <div class="hidden space-y-4" <?= $g('banco-de-talentos') ?>>
          <div>
            <label class="block text-sm font-medium text-text-primary">Observação (opcional)</label>
            <textarea <?= $f('observacoes') ?> rows="3" class="mt-1 w-full rounded border px-3 py-2 text-sm"></textarea>
          </div>
          <label class="flex items-center gap-2 text-sm text-text-primary">
            <input type="checkbox" <?= $f('confirm') ?> class="rounded border-border text-primary-700 focus:ring-primary-100">
            Confirmo que desejo mover este candidato para o Banco de Talentos.
          </label>
        </div>
<?php endif; ?>

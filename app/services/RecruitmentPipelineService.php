<?php
class RecruitmentPipelineService
{
    private RecruitmentEventDispatcher $dispatcher;

    public function __construct(?RecruitmentEventDispatcher $dispatcher = null)
    {
        RecruitmentWebhookSchemaService::ensureSchema();
        $this->dispatcher = $dispatcher ?? new RecruitmentEventDispatcher();
    }

    /**
     * @param array $metadata Campos adicionais da etapa de destino (ver RecruitmentStageMetadataValidator).
     *                        Chave 'observacoes' é tratada como o motivo/nota da transição (ex.: motivo de
     *                        reprovação); chave 'confirm' sinaliza a confirmação explícita exigida por
     *                        algumas etapas (reprovado, banco-de-talentos).
     * @param bool $checkConcurrency Se true, rejeita a movimentação quando a etapa atual da candidatura não
     *                                for exatamente $expectedCurrentStageId (proteção contra corrida entre
     *                                usuários movendo o mesmo candidato ao mesmo tempo).
     * @return array{ok: bool, error?: string, message?: string, missing_fields?: string[]}
     */
    public function moveCandidateToStage(
        int $candidateId,
        int $newStageId,
        ?int $userId,
        array $metadata = [],
        bool $checkConcurrency = false,
        ?int $expectedCurrentStageId = null,
        ?callable $guardaSobLock = null
    ): array {
        PipelineStage::ensureRecruitmentLifecycle();
        $candidate = Candidatura::find($candidateId);
        if (!$candidate) {
            return ['ok' => false, 'error' => 'not_found', 'message' => 'Candidatura não encontrada.'];
        }

        $oldStageId = (int)($candidate['stage_id'] ?? 0);

        if ($checkConcurrency && ($expectedCurrentStageId ?? 0) !== $oldStageId) {
            return [
                'ok' => false,
                'error' => 'conflict',
                'message' => 'O candidato já foi movimentado para outra etapa por outro usuário. Recarregue a página.',
            ];
        }

        if ($oldStageId === $newStageId) {
            return ['ok' => true];
        }

        $stmt = Database::conn()->prepare('SELECT id, nome, slug FROM pipeline_stages WHERE id = ?');
        $stmt->execute([$newStageId]);
        $newStageRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$newStageRow) {
            return ['ok' => false, 'error' => 'not_found', 'message' => 'Etapa de destino não encontrada.'];
        }
        $newStageSlug = (string)($newStageRow['slug'] ?? '');
        $newStageName = (string)($newStageRow['nome'] ?? 'Desconhecido');

        $observacoes = $metadata['observacoes'] ?? null;
        $missingFields = RecruitmentStageMetadataValidator::missingFields($newStageSlug, $metadata, $observacoes);
        if ($missingFields !== []) {
            return [
                'ok' => false,
                'error' => 'validation',
                'missing_fields' => $missingFields,
                'message' => RecruitmentStageMetadataValidator::buildMessage($missingFields),
            ];
        }

        $pdo = Database::conn();
        $queuedEventId = null;

        try {
            $pdo->beginTransaction();

            // Trava a linha e reconfirma a etapa de origem sob lock: fecha a janela de corrida entre a
            // checagem de concorrência acima (fora da transação) e a escrita efetiva abaixo.
            $lockStmt = $pdo->prepare('SELECT stage_id FROM candidaturas WHERE id = ? FOR UPDATE');
            $lockStmt->execute([$candidateId]);
            $lockedRow = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if ($lockedRow === false) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'not_found', 'message' => 'Candidatura não encontrada.'];
            }
            $lockedStageId = $lockedRow['stage_id'] !== null ? (int)$lockedRow['stage_id'] : 0;
            if ($lockedStageId !== $oldStageId) {
                $pdo->rollBack();
                return [
                    'ok' => false,
                    'error' => 'conflict',
                    'message' => 'O candidato já foi movimentado para outra etapa por outro usuário. Recarregue a página.',
                ];
            }

            // Etapa 3.2B.3: guarda de AUTORIZAÇÃO reavaliada DENTRO da transação, depois do lock da candidatura e antes de qualquer
            // escrita (usada pela movimentação setorial: revalida perfil/permissão/escopo e trava a vaga). Retorna null = autorizado;
            // array de erro = nada foi gravado (rollback). `null` (padrão) mantém exatamente o fluxo anterior de Admin/RH.
            if ($guardaSobLock !== null) {
                $negado = $guardaSobLock($pdo, isset($candidate['stage_slug']) ? (string)$candidate['stage_slug'] : null, $newStageSlug);
                if ($negado !== null) {
                    $pdo->rollBack();
                    return $negado;
                }
            }

            $queuedEventId = $this->aplicarMovimentacao($pdo, $candidateId, $candidate, $oldStageId, $newStageId, $newStageSlug, $newStageName, $metadata, $userId);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::error('Falha ao mover candidatura no pipeline', [
                'candidate_id' => $candidateId,
                'new_stage_id' => $newStageId,
                'error' => $e->getMessage(),
            ]);
            return ['ok' => false, 'error' => 'exception', 'message' => 'Falha ao mover candidato.'];
        }

        if (($queuedEventId ?? 0) > 0) {
            try {
                $this->dispatcher->deliverQueuedEvent((int)$queuedEventId);
            } catch (Throwable $e) {
                Logger::warning('Evento de recrutamento enfileirado, mas a entrega imediata falhou.', [
                    'webhook_event_id' => $queuedEventId,
                    'candidate_id' => $candidateId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['ok' => true];
    }

    /**
     * Escritas da movimentação (metadados, etapa, movimento, histórico, evento persistido) — SEM transação própria: roda dentro da transação
     * de quem chama (moveCandidateToStage ou moverEmTransacaoExterna). Nenhum efeito externo aqui: o evento só é ENFILEIRADO (linha em
     * webhook_events); a entrega fica para depois do commit.
     * @return int|null id do evento enfileirado
     */
    private function aplicarMovimentacao(PDO $pdo, int $candidateId, array $candidate, int $oldStageId, int $newStageId, string $newStageSlug, string $newStageName, array $metadata, ?int $userId): ?int
    {
        $observacoes = $metadata['observacoes'] ?? null;
        if ($metadata !== []) {
            Candidatura::upsertStageMetadata($candidateId, $metadata, $pdo);
        }

        $stmt = $pdo->prepare('UPDATE candidaturas SET stage_id = ? WHERE id = ?');
        $stmt->execute([$newStageId, $candidateId]);

        $stmt = $pdo->prepare(
            'INSERT INTO pipeline_movements (candidatura_id, stage_anterior_id, stage_novo_id, usuario_id)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$candidateId, $oldStageId > 0 ? $oldStageId : null, $newStageId, $userId]);
        $movementId = (int)$pdo->lastInsertId();

        $oldStageName = (string)($candidate['stage_nome'] ?? 'Desconhecido');
        $oldStageSlug = $candidate['stage_slug'] ?? null;

        if ($this->isAdmissionStageName($newStageName) && (int)($candidate['indicacao_colaborador'] ?? 0) === 1) {
            $stmt = $pdo->prepare(
                'UPDATE candidaturas
                 SET indicacao_data_contratacao = COALESCE(indicacao_data_contratacao, NOW()),
                     indicacao_data_fim_experiencia = COALESCE(indicacao_data_fim_experiencia, DATE_ADD(?, INTERVAL 90 DAY))
                 WHERE id = ?'
            );
            $stmt->execute([DateHelper::hojeOperacionalSql(), $candidateId]);
        }

        $observacoesTrimmed = trim((string)$observacoes);
        $historicoNota = $observacoesTrimmed !== '' ? $observacoesTrimmed : 'Mudança de etapa via Pipeline';
        if ($newStageSlug === 'reprovado' && $observacoesTrimmed !== '') {
            // 'observacoes' é reaproveitado como motivo interno da reprovação nesta transição
            // específica — nunca sai no payload do webhook (ver RecruitmentEventDispatcher).
            $historicoNota = 'Motivo da reprovação: ' . $observacoesTrimmed;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO candidatura_historico (candidatura_id, status_anterior, status_novo, observacoes, usuario_id)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$candidateId, $oldStageName, $newStageName, $historicoNota, $userId]);

        if ($observacoesTrimmed !== '') {
            // Atualiza o "retrato atual" de observações da candidatura (mesma convenção já usada em
            // updateStatusNotes()). O texto anterior não se perde: cada transição fica preservada
            // integralmente em candidatura_historico.observacoes, consultável via getHistorico().
            $stmt = $pdo->prepare('UPDATE candidaturas SET observacoes = ? WHERE id = ?');
            $stmt->execute([$observacoesTrimmed, $candidateId]);
        }

        $updatedCandidate = Candidatura::find($candidateId) ?? $candidate;
        $actor = $userId ? User::findById((int)$userId) : null;
        $queuedEventId = $this->dispatcher->dispatchCandidateStageChanged([
            'candidate' => $updatedCandidate,
            'movement_id' => $movementId,
            'stage_from' => $oldStageId > 0 ? [
                'id' => $oldStageId,
                'slug' => $oldStageSlug,
                'name' => $oldStageName,
            ] : null,
            'stage_to' => [
                'id' => $newStageId,
                'slug' => $newStageSlug,
                'name' => $newStageName,
            ],
            'actor' => [
                'id' => $userId,
                'name' => $actor?->nome ?? 'Sistema',
            ],
            'occurred_at' => (new DateTimeImmutable())->format(DATE_ATOM),
        ], $pdo, false);

        return $queuedEventId;
    }

    /**
     * Movimenta (ou posiciona pela primeira vez, etapa anterior nula) DENTRO de uma transação já aberta por quem chama: sem begin/commit/rollback
     * aqui e sem entrega de evento. Quem chama faz o commit e, SÓ DEPOIS, chama entregarEventoEnfileirado().
     * Pré-condição: os ensure* (DDL) já rodaram antes do begin (Candidatura::find / construtor).
     * @return array{ok:bool,error?:string,message?:string,missing_fields?:string[],queued_event_id?:?int,noop?:bool}
     */
    public function moverEmTransacaoExterna(PDO $pdo, int $candidateId, int $newStageId, ?int $userId, array $metadata): array
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('moverEmTransacaoExterna exige transação aberta.');
        }
        $lock = $pdo->prepare('SELECT stage_id FROM candidaturas WHERE id = ? FOR UPDATE');
        $lock->execute([$candidateId]);
        $row = $lock->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return ['ok' => false, 'error' => 'not_found', 'message' => 'Candidatura não encontrada.'];
        }
        $oldStageId = $row['stage_id'] !== null ? (int)$row['stage_id'] : 0;
        $stmt = $pdo->prepare('SELECT id, nome, slug FROM pipeline_stages WHERE id = ?');
        $stmt->execute([$newStageId]);
        $stage = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$stage) {
            return ['ok' => false, 'error' => 'not_found', 'message' => 'Etapa de destino não encontrada.'];
        }
        if ($oldStageId === $newStageId) {
            return ['ok' => true, 'noop' => true, 'queued_event_id' => null];
        }
        $faltam = RecruitmentStageMetadataValidator::missingFields((string)$stage['slug'], $metadata, $metadata['observacoes'] ?? null);
        if ($faltam !== []) {
            return ['ok' => false, 'error' => 'validation', 'missing_fields' => $faltam, 'message' => RecruitmentStageMetadataValidator::buildMessage($faltam)];
        }
        $candidate = Candidatura::find($candidateId); // mesma conexão: enxerga a candidatura criada nesta transação
        if (!$candidate) {
            return ['ok' => false, 'error' => 'not_found', 'message' => 'Candidatura não encontrada.'];
        }
        $evento = $this->aplicarMovimentacao($pdo, $candidateId, $candidate, $oldStageId, $newStageId, (string)$stage['slug'], (string)$stage['nome'], $metadata, $userId);
        return ['ok' => true, 'queued_event_id' => $evento];
    }

    /** Entrega o evento enfileirado. Chamar SOMENTE após o commit; falha de entrega não desfaz nada (fica registrada/reprocessável). */
    public function entregarEventoEnfileirado(?int $eventId, int $candidateId): void
    {
        if (($eventId ?? 0) <= 0) {
            return;
        }
        try {
            $this->dispatcher->deliverQueuedEvent((int)$eventId);
        } catch (Throwable $e) {
            Logger::warning('Evento de recrutamento enfileirado, mas a entrega imediata falhou.', [
                'webhook_event_id' => $eventId,
                'candidate_id' => $candidateId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function isAdmissionStageName(string $value): bool
    {
        $normalized = PipelineStage::normalizeName($value);
        return in_array($normalized, ['contratado', 'admissao'], true);
    }
}

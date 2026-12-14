<?php
class CargoSetorService
{
    private CargoSetorRepository $repository;

    public function __construct(?CargoSetorRepository $repository = null)
    {
        $this->repository = $repository ?? new CargoSetorRepository();
    }

    /** Vincular é uma decisão administrativa explícita: cria o par já aprovado, ou aprova o que estava pendente/rejeitado/revogado. */
    public function vincularCargoSetor(int $cargoId, int $setorId, ?int $usuarioId = null, ?string $ip = null): void
    {
        $this->emTransacao(function () use ($cargoId, $setorId, $usuarioId, $ip): void {
            if (!$this->autorizar($cargoId, $setorId, $usuarioId, $ip)) {
                throw new RuntimeException('Este cargo já está vinculado ao setor selecionado.');
            }
        });
    }

    /** Retira a autorização sem apagar o par: aprovado vira `revogado`; pendente vira `rejeitado`. */
    public function desvincularCargoSetor(int $cargoId, int $setorId, ?int $usuarioId = null, ?string $justificativa = null, ?string $ip = null): bool
    {
        $this->assertPositiveId($cargoId, 'Cargo inválido para o vínculo.');
        $this->assertPositiveId($setorId, 'Setor inválido para o vínculo.');
        $this->assertDisponivel();

        if (!$this->repository->cargoExists($cargoId)) {
            throw new InvalidArgumentException('Cargo não encontrado para o vínculo informado.');
        }
        if (!$this->repository->setorExists($setorId)) {
            throw new InvalidArgumentException('Setor não encontrado para o vínculo informado.');
        }
        $justificativa = trim((string)$justificativa) === '' ? null : mb_substr(trim((string)$justificativa), 0, 255);

        return $this->emTransacao(function () use ($cargoId, $setorId, $usuarioId, $justificativa, $ip): bool {
            $atual = $this->repository->statusDoVinculo($cargoId, $setorId);
            $novo = [
                CargoSetorRepository::APROVADO => CargoSetorRepository::REVOGADO,
                CargoSetorRepository::PENDENTE => CargoSetorRepository::REJEITADO,
            ][$atual ?? ''] ?? null;
            if ($novo === null) {
                throw new RuntimeException('O relacionamento informado não existe ou já não está ativo.');
            }
            $this->repository->alterarStatus($cargoId, $setorId, $novo, $usuarioId);
            $acao = $novo === CargoSetorRepository::REVOGADO ? 'revogar' : 'rejeitar';
            $this->repository->registrarHistorico($cargoId, $setorId, $acao, $atual, $novo, $usuarioId, $justificativa, $ip);
            return true;
        });
    }

    public function listarSetoresPorCargo(int $cargoId): array
    {
        $this->assertPositiveId($cargoId, 'Cargo inválido para consulta.');
        if (!$this->repository->cargoExists($cargoId)) {
            throw new InvalidArgumentException('Cargo não encontrado.');
        }

        return $this->repository->listarSetoresPorCargo($cargoId);
    }

    public function listarCargosPorSetor(int $setorId): array
    {
        $this->assertPositiveId($setorId, 'Setor inválido para consulta.');
        if (!$this->repository->setorExists($setorId)) {
            throw new InvalidArgumentException('Setor não encontrado.');
        }

        return $this->repository->listarCargosPorSetor($setorId);
    }

    public function vincularSetoresAoCargo(int $cargoId, array $setorIds, ?int $usuarioId = null, ?string $ip = null): int
    {
        $this->assertPositiveId($cargoId, 'Cargo inválido para vinculação.');
        if (!$this->repository->cargoExists($cargoId)) {
            throw new InvalidArgumentException('Cargo não encontrado para vinculação.');
        }

        $setorIds = $this->normalizeIds($setorIds);
        if ($setorIds === []) {
            throw new InvalidArgumentException('Selecione ao menos um setor para vincular.');
        }

        return $this->emTransacao(function () use ($cargoId, $setorIds, $usuarioId, $ip): int {
            $alterados = 0;
            foreach ($setorIds as $setorId) {
                $alterados += (int)$this->autorizar($cargoId, $setorId, $usuarioId, $ip);
            }
            if ($alterados === 0) {
                throw new RuntimeException('Todos os setores selecionados já estavam vinculados a este cargo.');
            }
            return $alterados;
        });
    }

    public function vincularCargosAoSetor(int $setorId, array $cargoIds, ?int $usuarioId = null, ?string $ip = null): int
    {
        $this->assertPositiveId($setorId, 'Setor inválido para vinculação.');
        if (!$this->repository->setorExists($setorId)) {
            throw new InvalidArgumentException('Setor não encontrado para vinculação.');
        }

        $cargoIds = $this->normalizeIds($cargoIds);
        if ($cargoIds === []) {
            throw new InvalidArgumentException('Selecione ao menos um cargo para vincular.');
        }

        return $this->emTransacao(function () use ($setorId, $cargoIds, $usuarioId, $ip): int {
            $alterados = 0;
            foreach ($cargoIds as $cargoId) {
                $alterados += (int)$this->autorizar($cargoId, $setorId, $usuarioId, $ip);
            }
            if ($alterados === 0) {
                throw new RuntimeException('Todos os cargos selecionados já estavam vinculados a este setor.');
            }
            return $alterados;
        });
    }

    public function dadosTelaCargo(int $cargoId): array
    {
        $this->assertPositiveId($cargoId, 'Cargo inválido.');

        $cargo = $this->repository->buscarCargo($cargoId);
        if (!$cargo) {
            throw new InvalidArgumentException('Cargo não encontrado.');
        }

        return [
            'cargo' => $cargo,
            'linkedSetores' => $this->repository->listarSetoresPorCargo($cargoId),
            'availableSetores' => $this->repository->listarSetoresDisponiveisParaCargo($cargoId),
            'historicoVinculos' => $this->repository->listarHistorico($cargoId, null),
        ];
    }

    public function dadosTelaSetor(int $setorId): array
    {
        $this->assertPositiveId($setorId, 'Setor inválido.');

        $setor = $this->repository->buscarSetor($setorId);
        if (!$setor) {
            throw new InvalidArgumentException('Setor não encontrado.');
        }

        return [
            'setor' => $setor,
            'linkedCargos' => $this->repository->listarCargosPorSetor($setorId),
            'availableCargos' => $this->repository->listarCargosDisponiveisParaSetor($setorId),
            'historicoVinculos' => $this->repository->listarHistorico(null, $setorId),
        ];
    }

    /** @return bool false quando o par já estava aprovado (nada a fazer). */
    private function autorizar(int $cargoId, int $setorId, ?int $usuarioId, ?string $ip): bool
    {
        $this->assertPositiveId($cargoId, 'Cargo inválido para o vínculo.');
        $this->assertPositiveId($setorId, 'Setor inválido para o vínculo.');
        $this->assertDisponivel();

        if (!$this->repository->cargoExists($cargoId)) {
            throw new InvalidArgumentException('Cargo não encontrado para o vínculo informado.');
        }
        if (!$this->repository->setorExists($setorId)) {
            throw new InvalidArgumentException('Setor não encontrado para o vínculo informado.');
        }

        $atual = $this->repository->statusDoVinculo($cargoId, $setorId);
        if ($atual === CargoSetorRepository::APROVADO) {
            return false;
        }
        if ($atual === null) {
            $this->repository->inserirAprovado($cargoId, $setorId, $usuarioId);
        } else {
            $this->repository->alterarStatus($cargoId, $setorId, CargoSetorRepository::APROVADO, $usuarioId);
        }
        $this->repository->registrarHistorico($cargoId, $setorId, $atual === null ? 'vincular' : 'aprovar', $atual, CargoSetorRepository::APROVADO, $usuarioId, null, $ip);

        return true;
    }

    private function emTransacao(callable $acao): mixed
    {
        $pdo = $this->repository->connection();
        $pdo->beginTransaction();

        try {
            $resultado = $acao();
            $pdo->commit();
            return $resultado;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function assertDisponivel(): void
    {
        if (!CargoSetorRepository::autorizacaoDisponivel($this->repository->connection())) {
            throw new RuntimeException('Aplique a migration 2026-12-14-cargo-setores-autorizacao antes de alterar vínculos.');
        }
    }

    private function normalizeIds(array $ids): array
    {
        $normalized = [];
        foreach ($ids as $id) {
            $value = (int)$id;
            if ($value > 0) {
                $normalized[$value] = $value;
            }
        }

        return array_values($normalized);
    }

    private function assertPositiveId(int $id, string $message): void
    {
        if ($id <= 0) {
            throw new InvalidArgumentException($message);
        }
    }
}

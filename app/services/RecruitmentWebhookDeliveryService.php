<?php
class RecruitmentWebhookDeliveryService
{
    private WebhookEventRepository $eventRepository;
    private RecruitmentWebhookHttpClient $httpClient;
    private RecruitmentWebhookSettingRepository $settingRepository;

    public function __construct(
        ?WebhookEventRepository $eventRepository = null,
        ?RecruitmentWebhookHttpClient $httpClient = null,
        ?RecruitmentWebhookSettingRepository $settingRepository = null
    ) {
        $this->eventRepository = $eventRepository ?? new WebhookEventRepository();
        $this->httpClient = $httpClient ?? new RecruitmentWebhookHttpClient();
        $this->settingRepository = $settingRepository ?? new RecruitmentWebhookSettingRepository();
    }

    public function processEvent(int $eventId): array
    {
        $event = $this->eventRepository->find($eventId);
        if (!$event) {
            throw new InvalidArgumentException('Evento de webhook não encontrado.');
        }

        $status = (string)($event['status'] ?? '');
        if ($status === 'disabled') {
            return ['ok' => false, 'status' => $status];
        }

        // VC-01: último portão — mesmo um reenvio manual/fila antiga não entrega evento de candidatura de vaga confidencial.
        $payloadEvento = json_decode((string)($event['payload_json'] ?? ''), true);
        $candidaturaId = is_array($payloadEvento) ? (int)($payloadEvento['candidato']['id'] ?? 0) : 0;
        if ($candidaturaId > 0 && VagaVisibilidadeService::candidaturaEhConfidencial($candidaturaId)) {
            $this->eventRepository->markSkipped($eventId, 'disabled', 'Vaga confidencial: envio a integração externa bloqueado (automação não homologada para vagas confidenciais).');
            return ['ok' => false, 'status' => 'disabled'];
        }

        $url = trim((string)($event['webhook_url'] ?? ''));
        if ($url === '') {
            $retryCount = (int)($event['retry_count'] ?? 0) + 1;
            $this->eventRepository->markFailed($eventId, $retryCount, null, null, 'Webhook sem URL configurada.');
            return ['ok' => false, 'status' => 'failed'];
        }

        $this->eventRepository->markProcessing($eventId);

        try {
            RecruitmentWebhookUrlGuard::assertSafe($url);

            $payload = json_decode((string)$event['payload_json'], true, 512, JSON_THROW_ON_ERROR);
            $canonicalJson = json_encode(is_array($payload) ? $payload : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers = $this->buildSignatureHeaders($event, (string)$canonicalJson);

            $response = $this->httpClient->postJson($url, is_array($payload) ? $payload : [], $headers);
            $statusCode = (int)($response['status_code'] ?? 0);
            $body = (string)($response['body'] ?? '');

            if ($statusCode >= 200 && $statusCode < 300) {
                $this->eventRepository->markProcessed($eventId, $statusCode, $body);
                return ['ok' => true, 'status' => 'processed', 'status_code' => $statusCode];
            }

            $retryCount = (int)($event['retry_count'] ?? 0) + 1;
            $this->eventRepository->markFailed($eventId, $retryCount, $statusCode, $body, 'Webhook retornou status HTTP não esperado.');
            return ['ok' => false, 'status' => 'failed', 'status_code' => $statusCode];
        } catch (Throwable $e) {
            $retryCount = (int)($event['retry_count'] ?? 0) + 1;
            $this->eventRepository->markFailed($eventId, $retryCount, null, null, $e->getMessage());
            Logger::warning('Falha ao entregar webhook de recrutamento', [
                'event_id' => $eventId,
                'error' => $e->getMessage(),
            ]);
            return ['ok' => false, 'status' => 'failed', 'error' => $e->getMessage()];
        }
    }

    public function processPending(int $limit = 25): array
    {
        $processed = 0;
        $failed = 0;

        foreach ($this->eventRepository->pending($limit) as $event) {
            $result = $this->processEvent((int)$event['id']);
            if ($result['ok'] ?? false) {
                $processed++;
            } else {
                $failed++;
            }
        }

        return [
            'processed' => $processed,
            'failed' => $failed,
        ];
    }

    private function buildSignatureHeaders(array $event, string $canonicalJson): array
    {
        $eventType = (string)($event['event_type'] ?? '');
        $eventId = (string)($event['event_id'] ?? '');
        $timestamp = (string)time();

        $headers = [
            'X-Webhook-Event: ' . $eventType,
            'X-Webhook-Id: ' . $eventId,
            'X-Webhook-Timestamp: ' . $timestamp,
        ];

        $secret = $this->settingRepository->getSecret();

        if ($secret === null || $secret === '') {
            Logger::warning('Enviando webhook sem assinatura HMAC: nenhum segredo global configurado.', [
                'event_id' => $eventId,
            ]);
            return $headers;
        }

        $signature = hash_hmac('sha256', $timestamp . '.' . $canonicalJson, $secret);
        $headers[] = 'X-Webhook-Signature: sha256=' . $signature;

        return $headers;
    }
}

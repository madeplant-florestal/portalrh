<?php
return [
    'app' => [
        'name' => 'RH Madeplant',
        'version' => '1.0.0',
        'release_date' => '',
        'base_url' => '',
        'public_jobs_url' => '',
        'env' => 'auto'
    ],
    'database' => [
        'dsn' => '',
        'user' => '',
        'pass' => ''
    ],
    // Monitoramento de versão (Sobre o sistema / rodapé do Admin) — SOMENTE LEITURA. Configure em app/config/local.php (não versionado).
    // `token`: fine-grained token EXCLUSIVO, só do repositório abaixo, permissão apenas "Contents: Read-only" (Metadata: Read). NUNCA use a
    // credencial de push, token pessoal nem o token do remoto Git. Sem token, o Portal funciona e mostra "Verificação indisponível".
    // `cache_ttl` em segundos (60–3600; padrão 300). `limite_pendente_min`: minutos de espera antes de "Atualização pendente" (padrão 15).
    'github' => [
        'ativo' => true,
        'repositorio' => 'madeplant-florestal/portalrh',
        'branch' => 'main',
        'token' => '',
        'cache_ttl' => 300,
        'limite_pendente_min' => 15
    ],
    // METADADOS (SQL Server) — sistema oficial de RH/DP, fonte de verdade de colaboradores.
    // Ex.: 'dsn' => 'sqlsrv:Server=servidor,1433;Database=METADADOS'. Exige a extensão
    // pdo_sqlsrv instalada. Usado só por scripts/sync_metadados_colaboradores.php.
    'metadados' => [
        'dsn' => '',
        'user' => '',
        'pass' => ''
    ],
    // Sincronização segura RHMADEPLANT -> Portal RH em produção (Fase 4): segredo HMAC
    // compartilhado entre scripts/sync_metadados_producao.php (sender, roda na rede Madeplant) e
    // os endpoints receptores /internal/metadados/{colaboradores|empresas|unidades}/sync. Gere
    // com algo como bin2hex(random_bytes(32)) e configure o MESMO valor nos dois lados, só em
    // local.php. Os endpoints de empresas/unidades (Fase 5.1A) são derivados de `endpoint_url`
    // trocando o segmento da dimensão; use `endpoints` só se precisar sobrescrever algum.
    'metadados_sync' => [
        'shared_secret' => '',
        'endpoint_url' => 'https://portalrh.appmadeplant.com/internal/metadados/colaboradores/sync',
        // 'endpoints' => [
        //     'empresas' => 'https://portalrh.appmadeplant.com/internal/metadados/empresas/sync',
        //     'unidades' => 'https://portalrh.appmadeplant.com/internal/metadados/unidades/sync',
        //     'colaboradores' => 'https://portalrh.appmadeplant.com/internal/metadados/colaboradores/sync',
        // ],
        'max_batch_size' => 2000,
        'replay_window_seconds' => 300
    ],
    'security' => [
        'csrf_key' => 'csrf_token',
        'vagas_confidenciais_chave' => '', // VC-01: chave (>= 32 caracteres aleatórios) que protege os links das vagas confidenciais; defina SÓ em app/config/local.php; vazio = links confidenciais desativados
        'session_name' => 'RHMADEPLANTSESSID',
        // Duração da sessão (SessionPolicy): ociosidade (segundos sem requisição autenticada) e teto absoluto desde o login. Padrões: 8 h e 24 h.
        'session_idle_timeout_seconds' => 28800,
        'session_absolute_lifetime_seconds' => 86400,
        // IPs/CIDRs dos proxies/CDN que ficam NA FRENTE do Portal (ex.: ['203.0.113.10', '198.51.100.0/24']). Só conexões vindas deles têm o X-Forwarded-For
        // considerado para descobrir o IP real do cliente (limites de tentativas, auditoria). Vazio = X-Forwarded-For é ignorado e vale o REMOTE_ADDR.
        // Atrás de CDN/proxy, deixar vazio faz TODOS os visitantes parecerem o mesmo IP: configure em local.php de produção.
        'trusted_proxies' => [],
        'supervisor_email' => 'admin@seu-dominio.com.br',
        'supervisor_password' => '', // defina SOMENTE em app/config/local.php (não versionado); vazio = "garantir Supervisor" recusado
        'allowed_upload_mime' => ['application/pdf'],
        'max_upload_bytes' => 5 * 1024 * 1024,
        'allowed_image_mime' => ['image/png', 'image/jpeg', 'image/webp'],
        'max_image_bytes' => 2 * 1024 * 1024,
        // Documentos de contratação anexados à candidatura (correção de 2026-11) — separado de
        // allowed_upload_mime (currículo, só PDF): RG/CPF/comprovantes tipicamente chegam como
        // foto/imagem, não só PDF.
        'allowed_document_mime' => ['application/pdf', 'image/png', 'image/jpeg'],
        'max_document_bytes' => 5 * 1024 * 1024,
        // Mantenha "false" em produção. Só ative como "true" em ambiente local para testar
        // webhooks contra um n8n rodando na própria máquina/rede interna — com "false" (padrão),
        // URLs de webhook que resolvem para IP privado/loopback/reservado são bloqueadas (SSRF).
        'webhook_allow_private_targets' => false
    ],
    // E-mail (Mailer + PHPMailer/SMTP autenticado). Envio DESLIGADO por padrão: ligue `enabled` em app/config/local.php (fora do Git) junto das credenciais.
    // Hostinger: smtp.hostinger.com, porta 465 + 'ssl' (TLS implícito) ou 587 + 'tls' (STARTTLS). A senha vai SOMENTE no local.php.
    // Banco de Talentos (BT-01) — opcional; valores inválidos voltam aos padrões (12 meses; avisos 30 e 7 dias antes do vencimento).
    // 'banco_talentos' => ['validade_meses' => 12, 'avisos_dias' => [30, 7]],
    'mail' => [
        'enabled' => false,
        'driver' => 'smtp',
        'from' => 'no-reply@appmadeplant.com',
        'from_name' => 'Portal RH Madeplant',
        'reply_to' => '',
        'to_hr' => 'rh@seu-dominio.com.br',
        'smtp_host' => 'smtp.hostinger.com',
        'smtp_port' => 465,
        'smtp_secure' => 'ssl',
        'smtp_user' => 'no-reply@appmadeplant.com',
        'smtp_pass' => '', // NUNCA versionar: definir apenas no local.php do servidor
        'smtp_timeout' => 10,
        'smtp_cafile' => '',
        'subject_new_application' => 'Nova candidatura recebida',
        'subject_password_recovery' => 'Recuperação de senha',
        'subject_password_changed' => 'Senha redefinida',
        'subject_supervisor_created' => 'Usuário Supervisor criado'
    ],
    'logging' => [
        'level' => 'INFO',
        'alert_email' => '',
        'viewer_key' => ''
    ]
];

<?php
class Upload
{
    public static function savePdf(array $file, string $candidateName = '', string $jobTitle = ''): string
    {
        $config = Config::app();
        $max = (int)$config['security']['max_upload_bytes'];
        $allowed = $config['security']['allowed_upload_mime'];

        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('Falha no upload do arquivo.');
        }
        if (($file['size'] ?? 0) > $max) {
            throw new \RuntimeException('Arquivo excede o tamanho máximo permitido.');
        }
        // Validar mimetype real usando finfo
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!in_array($mime, $allowed, true)) {
            throw new \RuntimeException('Tipo de arquivo não permitido. Somente PDF.');
        }
        // Validar extensão
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($ext !== 'pdf') {
            throw new \RuntimeException('Extensão inválida. Envie apenas PDF.');
        }
        
        // Criar nome descritivo se fornecidos nome e vaga
        if (!empty($candidateName) && !empty($jobTitle)) {
            // Limpar caracteres especiais para nome de arquivo
            $cleanName = preg_replace('/[^a-zA-Z0-9\s]/', '', $candidateName);
            $cleanJob = preg_replace('/[^a-zA-Z0-9\s]/', '', $jobTitle);
            $cleanName = preg_replace('/\s+/', '_', trim($cleanName));
            $cleanJob = preg_replace('/\s+/', '_', trim($cleanJob));
            
            $name = $cleanName . '_' . $cleanJob . '_' . date('Y-m-d_H-i-s') . '.pdf';
        } else {
            // Nome criptografado como fallback
            $name = bin2hex(random_bytes(16)) . '.pdf';
        }
        
        $destDir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'resumes';
        $destPath = $destDir . DIRECTORY_SEPARATOR . $name;
        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            throw new \RuntimeException('Não foi possível salvar o arquivo.');
        }
        return $name; // armazenamos apenas o nome para posterior recuperação
    }

    /**
     * Documento de contratação anexado a uma candidatura (correção de 2026-11) — múltiplos
     * arquivos por candidatura, nome gerado (nunca o nome original no disco, path traversal).
     *
     * @return array{nome_armazenado:string,mime:string,tamanho:int}
     */
    public static function saveDocumento(array $file): array
    {
        $config = Config::app();
        $max = (int)($config['security']['max_document_bytes'] ?? (5 * 1024 * 1024));
        $allowed = $config['security']['allowed_document_mime'] ?? ['application/pdf', 'image/png', 'image/jpeg'];

        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('Falha no upload do documento.');
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $max) {
            throw new \RuntimeException('Documento excede o tamanho máximo permitido.');
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!in_array($mime, $allowed, true)) {
            throw new \RuntimeException('Tipo de arquivo não permitido. Envie PDF, JPG ou PNG.');
        }
        $extPorMime = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg'];
        $ext = $extPorMime[$mime] ?? strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

        $destDir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'candidatura_documentos';
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0775, true);
        }
        $nomeArmazenado = bin2hex(random_bytes(16)) . '.' . $ext;
        $destPath = $destDir . DIRECTORY_SEPARATOR . $nomeArmazenado;
        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            throw new \RuntimeException('Não foi possível salvar o documento.');
        }
        return ['nome_armazenado' => $nomeArmazenado, 'mime' => $mime, 'tamanho' => $size];
    }

    /** Pasta (fora de public/) dos currículos do Banco de Talentos. */
    public static function dirCurriculosBancoTalentos(): string
    {
        return STORAGE_PATH . DIRECTORY_SEPARATOR . 'banco_talentos_curriculos';
    }

    /**
     * Currículo do Banco de Talentos (BT-01): só PDF, validado por CONTEÚDO (finfo + assinatura %PDF-), tamanho limitado, nome aleatório
     * (o nome original nunca vai ao disco — sem path traversal nem informação pessoal no nome) e pasta FORA de public/ (nunca servida
     * diretamente; o download é sempre por rota autorizada). Devolve só o nome armazenado.
     */
    public static function saveCurriculoBancoTalentos(array $file): string
    {
        self::validarCurriculoBancoTalentos($file);
        $tmp = (string)$file['tmp_name'];
        $dir = self::dirCurriculosBancoTalentos();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $nome = bin2hex(random_bytes(16)) . '.pdf';
        // CLI só nos testes automatizados (arquivo local não é "upload HTTP"); na web só move_uploaded_file é aceito.
        $ok = PHP_SAPI === 'cli' ? @copy($tmp, $dir . DIRECTORY_SEPARATOR . $nome) : move_uploaded_file($tmp, $dir . DIRECTORY_SEPARATOR . $nome);
        if (!$ok) {
            throw new \RuntimeException('Não foi possível salvar o currículo.');
        }
        return $nome;
    }

    /** Valida (sem gravar) o currículo do Banco de Talentos — usada ANTES de qualquer consulta de CPF para não vazar existência por diferença de erro. */
    public static function validarCurriculoBancoTalentos(array $file): void
    {
        $max = (int)(Config::app()['security']['max_upload_bytes'] ?? (5 * 1024 * 1024));
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('Falha no upload do currículo.');
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $max) {
            throw new \RuntimeException('O currículo excede o tamanho máximo permitido.');
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            throw new \RuntimeException('Falha no upload do currículo.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $inicio = (string)@file_get_contents($tmp, false, null, 0, 5);
        if ($mime !== 'application/pdf' || $inicio !== '%PDF-' || strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION)) !== 'pdf') {
            throw new \RuntimeException('Tipo de arquivo não permitido. Envie o currículo em PDF.');
        }
    }

    public static function saveImage(array $file, string $subdir = 'logos'): string
    {
        $config = Config::app();
        $max = (int)($config['security']['max_image_bytes'] ?? (2 * 1024 * 1024));
        $allowed = $config['security']['allowed_image_mime'] ?? ['image/png','image/jpeg','image/webp'];

        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('Falha no upload da imagem.');
        }
        if (($file['size'] ?? 0) > $max) {
            throw new \RuntimeException('Imagem excede o tamanho máximo permitido.');
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!in_array($mime, $allowed, true)) {
            throw new \RuntimeException('Tipo de imagem não permitido. Use PNG, JPG ou WEBP.');
        }
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['png','jpg','jpeg','webp'], true)) {
            throw new \RuntimeException('Extensão inválida. Use PNG, JPG ou WEBP.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $destDir = PUBLIC_PATH . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . $subdir;
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0775, true);
        }
        $destPath = $destDir . DIRECTORY_SEPARATOR . $name;
        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            throw new \RuntimeException('Não foi possível salvar a imagem.');
        }
        return $name;
    }
}
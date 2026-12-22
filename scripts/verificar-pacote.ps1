<#
.SYNOPSIS
  Limpa e VERIFICA a pasta do pacote de deploy: recusa gerar o pacote se houver configuração local, segredo ou lixo de desenvolvimento.

.DESCRIPTION
  Usado por deploy.ps1 (Windows PowerShell 5.1). Dois passos, nesta ordem:
    1) -Limpar  : remove da pasta do pacote tudo o que é exclusivamente local (app/config/local.php e local.*.php, .env*, chaves/certificados,
                  logs, temporários, backups, diretórios de ferramenta como .git/.serena/.claude/node_modules, o bancos SQLite etc.).
    2) verificação (sempre): FALHA (exit 1 / throw) se, depois da limpeza, ainda existir:
         - arquivo de configuração local, .env, chave privada/certificado, log, temporário de desenvolvimento;
         - conteúdo com cabeçalho de chave privada (fora de vendor/);
         - qualquer VALOR SECRETO conhecido do local.php real (senhas, tokens, chaves) — informado em -ConfigLocal. O valor nunca é impresso;
           só o arquivo onde apareceu.
  Nunca altera o repositório de origem nem o local.php: opera só na pasta do pacote.

.PARAMETER Pasta        Pasta do pacote já montada (ex.: dist/rhmadeplant).
.PARAMETER ConfigLocal  Caminho do app/config/local.php REAL (somente leitura) para extrair os segredos conhecidos. Opcional.
.PARAMETER Limpar       Remove os itens locais antes de verificar.
#>
param(
    [Parameter(Mandatory = $true)][string]$Pasta,
    [string]$ConfigLocal = '',
    [switch]$Limpar
)

$ErrorActionPreference = 'Stop'
$raiz = (Resolve-Path -LiteralPath $Pasta).Path.TrimEnd('\', '/')

# Nomes/caminhos proibidos (relativos à pasta do pacote, com "/"). vendor/ só entra nas regras de caminho de ferramenta, nunca nas de extensão.
$proibidosCaminho = @(
    '(^|/)app/config/local(\.[^/]+)?\.php$',
    '(^|/)\.env(\.[^/]*)?$',
    '(^|/)\.(git|gitignore|serena|claude|vscode|idea)(/|$)',
    '(^|/)(node_modules|dist|test-results|playwright-report)(/|$)'
)
$proibidosExtensao = '\.(pem|key|pfx|p12|crt|cer|log|tmp|bak|swp|orig|rej|sqlite|sqlite3|zip|7z|rar)$'

function Get-RelativoDoPacote([string]$caminhoCompleto) {
    return $caminhoCompleto.Substring($raiz.Length).TrimStart('\', '/').Replace('\', '/')
}

function Get-ItensProibidos {
    $achados = New-Object System.Collections.Generic.List[string]
    foreach ($item in (Get-ChildItem -LiteralPath $raiz -Recurse -Force -ErrorAction SilentlyContinue)) {
        $rel = Get-RelativoDoPacote $item.FullName
        $dentroVendor = $rel -like 'vendor/*'
        $hit = $false
        foreach ($rx in $proibidosCaminho) {
            if ($rel -match $rx) { $hit = $true; break }
        }
        if (-not $hit -and -not $item.PSIsContainer -and -not $dentroVendor -and $rel -match $proibidosExtensao) {
            # .htaccess/.gitkeep de storage não casam acima; só lixo real chega aqui
            $hit = $true
        }
        if ($hit) { $achados.Add($rel) }
    }
    return $achados
}

if ($Limpar) {
    # remove de cima para baixo; um item removido junto com a pasta-pai não é reprocessado
    foreach ($rel in (Get-ItensProibidos | Sort-Object { $_.Length })) {
        $alvo = Join-Path $raiz ($rel.Replace('/', '\'))
        if (Test-Path -LiteralPath $alvo) {
            Remove-Item -LiteralPath $alvo -Recurse -Force
        }
    }
}

$problemas = New-Object System.Collections.Generic.List[string]

foreach ($rel in (Get-ItensProibidos)) {
    $problemas.Add("arquivo local/sensível no pacote: $rel")
}

# Extensões de texto verificadas por conteúdo
$extTexto = @('.php', '.json', '.ini', '.env', '.txt', '.md', '.yml', '.yaml', '.xml', '.sql', '.js', '.htaccess', '.config', '.sh', '.ps1')
$arquivosTexto = Get-ChildItem -LiteralPath $raiz -Recurse -File -Force -ErrorAction SilentlyContinue |
    Where-Object { ($extTexto -contains $_.Extension.ToLower() -or $_.Name -eq '.htaccess') -and $_.Length -lt 5MB }

# 1) cabeçalho de chave privada (fora de vendor/)
foreach ($f in $arquivosTexto) {
    $rel = Get-RelativoDoPacote $f.FullName
    if ($rel -like 'vendor/*') { continue }
    if (Select-String -LiteralPath $f.FullName -Pattern '-----BEGIN ((RSA|EC|DSA|OPENSSH|ENCRYPTED) )?PRIVATE KEY-----' -Quiet) {
        $problemas.Add("chave privada no conteúdo: $rel")
    }
}

# 2) segredos conhecidos do local.php real (valores de chaves com nome sensível; nunca impressos)
if ($ConfigLocal -ne '' -and (Test-Path -LiteralPath $ConfigLocal)) {
    $php = Get-Command php -ErrorAction SilentlyContinue
    if ($null -eq $php) {
        throw 'php não encontrado: não é possível extrair os segredos conhecidos para a verificação.'
    }
    $json = & $php.Source -r 'echo json_encode(include $argv[1]);' -- (Resolve-Path -LiteralPath $ConfigLocal).Path
    $cfg = $null
    if ($json) { $cfg = $json | ConvertFrom-Json }
    $segredos = New-Object System.Collections.Generic.HashSet[string]
    function Add-Segredos($no, [string]$nomeChave) {
        if ($null -eq $no) { return }
        if ($no -is [string]) {
            if (($no.Length -ge 12 -or ($no.Length -ge 8 -and $no -cnotmatch '^[a-z_.\-]+$')) -and $nomeChave -match '(?i)(pass|senha|secret|segredo|token|chave|key|api)' -and $nomeChave -notmatch '(?i)(subject|assunto|titulo|title|label|texto|mensagem)') { [void]$segredos.Add($no) } # textos de e-mail/rótulos e identificadores curtos não são segredo (evita falso positivo)
            return
        }
        if ($no -is [System.Management.Automation.PSCustomObject]) {
            foreach ($p in $no.PSObject.Properties) { Add-Segredos $p.Value $p.Name }
        } elseif ($no -is [System.Collections.IEnumerable]) {
            foreach ($v in $no) { Add-Segredos $v $nomeChave }
        }
    }
    Add-Segredos $cfg ''
    foreach ($segredo in $segredos) {
        foreach ($f in $arquivosTexto) {
            if (Select-String -LiteralPath $f.FullName -Pattern $segredo -SimpleMatch -Quiet) {
                $problemas.Add('valor secreto do local.php presente em: ' + (Get-RelativoDoPacote $f.FullName))
            }
        }
    }
}

if ($problemas.Count -gt 0) {
    Write-Host 'PACOTE RECUSADO — configuração local/segredo detectado:' -ForegroundColor Red
    foreach ($p in ($problemas | Select-Object -Unique)) { Write-Host "  - $p" -ForegroundColor Red }
    throw "Pacote recusado: $($problemas.Count) problema(s) de configuração local/segredo. Nada foi publicado."
}

Write-Host 'Verificação do pacote: nenhum arquivo local, segredo ou temporário encontrado.' -ForegroundColor Green

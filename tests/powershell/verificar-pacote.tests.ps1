# Teste standalone de scripts/verificar-pacote.ps1 (Windows PowerShell 5.1). Uso: powershell -NoProfile -File tests/powershell/verificar-pacote.tests.ps1
# Cria só pastas temporárias com dados FICTÍCIOS; não lê nem altera o local.php real.
$ErrorActionPreference = 'Stop'
$verificador = Join-Path (Split-Path -Parent (Split-Path -Parent $PSScriptRoot)) 'scripts\verificar-pacote.ps1'
$base = Join-Path ([System.IO.Path]::GetTempPath()) ('vp-test-' + [guid]::NewGuid().ToString('N'))
$falhas = 0
function Confere([bool]$ok, [string]$nome) { if ($ok) { Write-Host "  [ok] $nome" } else { Write-Host "  [FALHOU] $nome"; $script:falhas++ } }
function Recusa([scriptblock]$b) { try { & $b *> $null; return $false } catch { return $true } }
function Novo([string]$nome) { $p = Join-Path $base $nome; New-Item -ItemType Directory -Path "$p\app\config", "$p\storage\logs" -Force | Out-Null; return $p }
try {
    $segredo = 'Segredo-Ficticio-Longo-9f3a1c77'
    $cfg = Join-Path $base 'local-fake.php'; New-Item -ItemType Directory -Path $base -Force | Out-Null
    "<?php return ['security' => ['api_token' => '$segredo', 'csrf_key' => 'csrf_token'], 'mail' => ['subject_password_recovery' => 'Recuperacao de senha do Portal']];" | Set-Content $cfg

    $a = Novo 'a'; '<?php return [];' | Set-Content "$a\app\config\config.php"
    '<?php return [];' | Set-Content "$a\app\config\local.php"; 'K=1' | Set-Content "$a\.env"; 'x' | Set-Content "$a\storage\logs\app.log"
    Confere (Recusa { & $verificador -Pasta $a -ConfigLocal $cfg }) 'sem -Limpar: local.php/.env/log presentes => recusa'
    Confere (-not (Recusa { & $verificador -Pasta $a -ConfigLocal $cfg -Limpar })) 'com -Limpar: pacote limpo é aprovado'
    Confere (-not (Test-Path "$a\app\config\local.php") -and -not (Test-Path "$a\.env") -and -not (Test-Path "$a\storage\logs\app.log")) 'local.php, .env e log removidos'
    Confere (Test-Path "$a\app\config\config.php") 'config.php (versionado) preservado'

    $b = Novo 'b'; "<?php `$x = '$segredo';" | Set-Content "$b\app\config\outro.php"
    Confere (Recusa { & $verificador -Pasta $b -ConfigLocal $cfg -Limpar }) 'valor secreto conhecido em outro arquivo => recusa mesmo com -Limpar'

    $c = Novo 'c'; "-----BEGIN RSA PRIVATE KEY-----`nabc" | Set-Content "$c\app\config\k.txt"
    Confere (Recusa { & $verificador -Pasta $c -Limpar }) 'chave privada no conteúdo => recusa'

    $d = Novo 'd'; "<?php `$a = 'csrf_token'; `$b = 'Recuperacao de senha do Portal';" | Set-Content "$d\app\config\ok.php"
    Confere (-not (Recusa { & $verificador -Pasta $d -ConfigLocal $cfg -Limpar })) 'identificador curto e texto de e-mail não são tratados como segredo (sem falso positivo)'
} finally {
    if (Test-Path $base) { Remove-Item $base -Recurse -Force }
}
if ($falhas -gt 0) { Write-Host "FALHARAM $falhas verificações"; exit 1 }
Write-Host 'OK verificar-pacote'

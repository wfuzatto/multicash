[CmdletBinding(SupportsShouldProcess)]
param(
    [switch]$Remove,
    [string]$PhpPath = 'C:\xampp\php\php.exe'
)

$ErrorActionPreference = 'Stop'
$project = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$worker = Join-Path $project 'bin\worker.php'
$sha = [System.Security.Cryptography.SHA256]::Create()
try {
    $bytes = $sha.ComputeHash([System.Text.Encoding]::UTF8.GetBytes($project.ToLowerInvariant()))
    $suffix = ([System.BitConverter]::ToString($bytes)).Replace('-', '').Substring(0, 12)
} finally {
    $sha.Dispose()
}
$taskName = "Multicash Worker $suffix"
$existing = Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue
$legacyName = "Cashplus Worker $suffix"
$legacy = Get-ScheduledTask -TaskName $legacyName -ErrorAction SilentlyContinue
if ($legacy -and ($legacy.Actions.Count -ne 1 -or $legacy.Actions[0].WorkingDirectory -ne $project)) {
    throw 'A tarefa antiga não pertence a esta instalação.'
}
if ($legacy -and $existing) {
    throw 'Há duas tarefas para esta instalação. Verifique o Agendador de Tarefas antes de continuar.'
}
if ($legacy) {
    $taskName = $legacyName
    $existing = $legacy
}
if ($existing -and ($existing.Actions.Count -ne 1 -or $existing.Actions[0].WorkingDirectory -ne $project)) {
    throw 'A tarefa existente não pertence a esta instalação.'
}

if ($Remove) {
    if (!$existing) {
        Write-Output 'Tarefa não encontrada.'
    } elseif ($PSCmdlet.ShouldProcess($taskName, 'Remover tarefa')) {
        Unregister-ScheduledTask -TaskName $taskName -Confirm:$false
        Write-Output 'Tarefa removida.'
    }
    return
}

$php = (Resolve-Path -LiteralPath $PhpPath).Path
if (!(Test-Path -LiteralPath $worker -PathType Leaf)) {
    throw 'Worker não encontrado.'
}
if ($PSCmdlet.ShouldProcess($taskName, 'Registrar tarefa a cada minuto')) {
    $action = New-ScheduledTaskAction -Execute $php -Argument ('"' + $worker + '"') -WorkingDirectory $project
    $trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1)
    $principal = New-ScheduledTaskPrincipal -UserId ([System.Security.Principal.WindowsIdentity]::GetCurrent().Name) -LogonType Interactive -RunLevel Limited
    $settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Hours 1)
    Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null
    Write-Output "Tarefa registrada. Conta atual com sessão iniciada. Nome $taskName"
}

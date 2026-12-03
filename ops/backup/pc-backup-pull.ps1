# PC side: pull server backups to local disk on the 1st of each month (09:00).
# Called by Windows scheduled task "zerolab-backup-pull" (StartWhenAvailable).
$ErrorActionPreference = "Stop"

$Root = "$env:USERPROFILE\Desktop\server-backups"
$Key = "$env:USERPROFILE\.ssh\server_ecs_ed25519"
$HostAddr = "root@47.115.150.227"
$Ssh = "$env:SystemRoot\System32\OpenSSH\ssh.exe"
$Scp = "$env:SystemRoot\System32\OpenSSH\scp.exe"
$SshArgs = @("-i", $Key, "-o", "StrictHostKeyChecking=accept-new", "-o", "BatchMode=yes")

$Stamp = Get-Date -Format "yyyy-MM-dd"
$Dest = "$Root\$Stamp"
$Log = "$Root\pull.log"

function Write-Log([string]$Message) {
    $line = "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $Message"
    Write-Host $line
    Add-Content -Path $Log -Value $line -Encoding UTF8
}

New-Item -ItemType Directory -Force -Path $Dest | Out-Null
$Prev = (Get-Date).AddMonths(-1).ToString("yyyy-MM")
Write-Log "pull start -> $Dest (archive month: $Prev)"

# 1) Previous-month archive created on the server at 04:10 on the 1st.
$archiveDest = "$Dest\archive-$Prev"
$probe = & $Ssh @SshArgs $HostAddr "test -d /root/backup-archive/$Prev && echo OK" 2>&1
if ($probe -match "OK") {
    if (Test-Path $archiveDest) {
        Write-Log "archive-$Prev already exists, skip"
    } else {
        & $Scp @SshArgs -r "$HostAddr`:/root/backup-archive/$Prev" $archiveDest
        Write-Log "archive-$Prev pulled"
    }
} else {
    Write-Log "WARN: /root/backup-archive/$Prev not found, skip monthly archive"
}

# 2) Latest daily backups (full tree).
$latestDest = "$Dest\latest"
if (Test-Path $latestDest) {
    Write-Log "latest already exists, skip"
} else {
    & $Scp @SshArgs -r "$HostAddr`:/opt/1panel/backup" $latestDest
}

# 3) Verify file counts.
$localCount = (Get-ChildItem -Path "$Dest\latest" -Recurse -File -ErrorAction SilentlyContinue | Measure-Object).Count
$remoteCount = & $Ssh @SshArgs $HostAddr "find /opt/1panel/backup -type f | wc -l"
$remoteCount = [int]($remoteCount -replace '\s', '')
Write-Log "files: local=$localCount remote=$remoteCount"
if ($localCount -ne $remoteCount) {
    Write-Log "ERROR: file count mismatch, rerun after checking network"
    exit 1
}
Write-Log "pull done"

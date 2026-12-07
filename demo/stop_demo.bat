@echo off
setlocal EnableExtensions

echo Stopping ProVendor demo processes (PHP built-in server, Flask, cloudflared)...
powershell -NoProfile -Command ^
  "$targets = Get-CimInstance Win32_Process | Where-Object { " ^
  "  ($_.Name -eq 'php.exe' -and $_.CommandLine -like '*demo\router.php*') -or " ^
  "  ($_.Name -eq 'python.exe' -and $_.CommandLine -like '*python\app.py*') -or " ^
  "  ($_.Name -eq 'cloudflared.exe' -and $_.CommandLine -like '*127.0.0.1:8080*') " ^
  "}; " ^
  "if (-not $targets) { Write-Host 'No matching ProVendor demo processes found.'; exit 0 }; " ^
  "foreach ($p in $targets) { " ^
  "  Write-Host ('Stopping ' + $p.Name + ' (PID ' + $p.ProcessId + ')'); " ^
  "  Stop-Process -Id $p.ProcessId -Force -ErrorAction SilentlyContinue " ^
  "}"

echo Done. Close any leftover empty demo console windows if still open.
endlocal

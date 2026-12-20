$ErrorActionPreference = 'SilentlyContinue'
# Lista las direcciones IPv4 de esta PC, la mas probable (la que tiene puerta de enlace y no es virtual) primero.
$all = @()
foreach ($n in [System.Net.NetworkInformation.NetworkInterface]::GetAllNetworkInterfaces()) {
  if ($n.OperationalStatus -ne 'Up') { continue }
  if ($n.NetworkInterfaceType -eq 'Loopback' -or $n.NetworkInterfaceType -eq 'Tunnel') { continue }
  $props = $n.GetIPProperties()
  $gw = @($props.GatewayAddresses | Where-Object { $_.Address.AddressFamily -eq 'InterNetwork' -and $_.Address.ToString() -ne '0.0.0.0' }).Count -gt 0
  $virt = ($n.Description -match 'Virtual|VMware|VirtualBox|Hyper-V|vEthernet|Bluetooth|WSL|TAP|VPN|Loopback')
  foreach ($u in $props.UnicastAddresses) {
    if ($u.Address.AddressFamily -ne 'InterNetwork') { continue }
    $a = $u.Address.ToString()
    if ($a.StartsWith('169.254.')) { continue }
    $score = 0
    if ($gw) { $score += 2 }
    if (-not $virt) { $score += 1 }
    $all += [pscustomobject]@{ Score = $score; IP = $a; Name = $n.Name }
  }
}
$all | Sort-Object -Property Score -Descending | ForEach-Object { $_.IP + '|' + $_.Name }

param([Parameter(Mandatory=$true)][guid]$Uuid, [string]$Token, [switch]$SemToken, [int]$Porta)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
Add-Type -AssemblyName System.Net.Http
[Windows.Forms.Application]::EnableVisualStyles()
$root = if ($env:APP_STORAGE) { $env:APP_STORAGE } else { Join-Path (Split-Path $PSScriptRoot) 'storage' }
$port = if ($Porta) { $Porta } elseif ($env:APP_PORT) { [int]$env:APP_PORT } else { 9501 }
$url = "http://127.0.0.1:$port/sessoes/$Uuid"
$handler = [Net.Http.HttpClientHandler]::new()
$handler.UseProxy = $false
$handler.AllowAutoRedirect = $false
$http = [Net.Http.HttpClient]::new($handler)
$http.Timeout = [TimeSpan]::FromSeconds(3)
if (!$SemToken) {
    if (!$Token) { $Token = [IO.File]::ReadAllText((Join-Path $root 'sessoes\api.token')).Trim() }
    $http.DefaultRequestHeaders.Authorization = [Net.Http.Headers.AuthenticationHeaderValue]::new('Bearer', $Token)
}
$http.DefaultRequestHeaders.Accept.ParseAdd('text/plain')
$form = [Windows.Forms.Form]::new()
$form.Text = 'WhatsApp - Conectando'
$form.StartPosition = 'CenterScreen'
$form.FormBorderStyle = 'FixedDialog'
$form.MaximizeBox = $false
$form.BackColor = [Drawing.Color]::White
$area = [Windows.Forms.Screen]::PrimaryScreen.WorkingArea
$side = [Math]::Min(600, [Math]::Min($area.Width-50,$area.Height-160))
$form.ClientSize = [Drawing.Size]::new($side, ($side+72))
$top = [Windows.Forms.Label]::new()
$top.Dock = 'Top'
$top.Height = 44
$top.TextAlign = 'MiddleCenter'
$top.Font = [Drawing.Font]::new('Segoe UI',13,[Drawing.FontStyle]::Bold)
$top.Text = 'WhatsApp | Conectar um aparelho'
$bottom = [Windows.Forms.Label]::new()
$bottom.Dock = 'Bottom'
$bottom.Height = 28
$bottom.TextAlign = 'MiddleCenter'
$bottom.Text = 'Aparelhos conectados  >  Conectar um aparelho'
$view = [Windows.Forms.PictureBox]::new()
$view.Dock = 'Fill'
$view.SizeMode = 'CenterImage'
$form.Controls.AddRange(@($view,$top,$bottom))
$script:previous = ''
$script:done = $false
function Set-ImagemQr([string]$text) {
    if ($script:previous -ceq $text) { return }
    $script:previous = ''
    $old = $view.Image
    $view.Image = $null
    if ($old) { $old.Dispose() }
    if (!$text) { return }
    $rows = $text.TrimEnd([char]10).Replace([string][char]13,'').Split([char]10)
    $width = $rows[0].Length
    if ($width -lt 29 -or $width -gt 185 -or ($rows.Count*2 -ne $width+1)) { throw 'QR invalido' }
    $scale = [int][Math]::Floor($side / $width)
    $size = $scale*$width
    $bitmap = [Drawing.Bitmap]::new($size,$size)
    $canvas = [Drawing.Graphics]::FromImage($bitmap)
    try {
        $canvas.Clear([Drawing.Color]::White)
        $black = [Drawing.Brushes]::Black
        for ($y=0; $y -lt $rows.Count; $y++) {
            for ($x=0; $x -lt $width; $x++) {
                $c = [int]$rows[$y][$x]
                if ($c -eq 9608 -or $c -eq 9600) { $canvas.FillRectangle($black,($x*$scale),($y*2*$scale),$scale,$scale) }
                if ($c -eq 9608 -or $c -eq 9604) { $canvas.FillRectangle($black,($x*$scale),(($y*2+1)*$scale),$scale,$scale) }
            }
        }
    } finally { $canvas.Dispose() }
    $view.Image = $bitmap
    $script:previous = $text
}
function Get-Local([string]$target) {
    $response = $http.GetAsync($target).GetAwaiter().GetResult()
    try {
        if ([int]$response.StatusCode -ne 200) { return '' }
        return [Text.Encoding]::UTF8.GetString($response.Content.ReadAsByteArrayAsync().GetAwaiter().GetResult())
    } finally { $response.Dispose() }
}
$timer = [Windows.Forms.Timer]::new()
$timer.Interval = 1000
$timer.Add_Tick({
    if ($script:done) { $form.Close(); return }
    try {
        $status = (Get-Local $url | ConvertFrom-Json)
        $state = $status.estado
        if (!$state) { throw 'Sem resposta' }
        $text = if ($status.qr_disponivel) { Get-Local "$url/qrcode" } else { '' }
        Set-ImagemQr $text
        if ($view.Image) {
            $form.Text = 'WhatsApp - QR pronto'
            $top.Text = 'Escaneie o QR pelo WhatsApp'
        } else {
            $form.Text = "WhatsApp - $state"
            $top.Text = "WhatsApp | $state"
        }
        if ($state -eq 'conectada') {
            $bottom.Text = 'A janela vai fechar automaticamente.'
            $script:done = $true
            $timer.Interval = 2800
        }
    } catch {
        Set-ImagemQr ''
        $form.Text = 'WhatsApp - Aguardando API'
        $top.Text = 'Aguardando a API local'
    }
})
$form.Add_Shown({ $form.Activate(); $timer.Start() })
try { [void]$form.ShowDialog() } finally {
    $timer.Dispose()
    Set-ImagemQr ''
    $http.Dispose()
    $form.Dispose()
}

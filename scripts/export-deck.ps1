<#
  Membangun presentasi (.pptx) manual ERP Akreditasi Faskes lewat
  PowerPoint COM automation.

  Prasyarat:
    1. node scripts/build-deck-manifest.mjs  -> docs/manual/.build/deck.json
    2. node scripts/build-diagrams.mjs       -> docs/manual/diagrams/*.png
    3. Microsoft PowerPoint terpasang (Windows)

  Jalankan:
    powershell -File scripts/export-deck.ps1
#>
[CmdletBinding()]
param(
  [string]$Manifest,
  [string]$Out,
  [switch]$SkipDiagrams
)

$ErrorActionPreference = 'Stop'

$Root = Split-Path -Parent $PSScriptRoot
if (-not $Manifest) { $Manifest = Join-Path $Root 'docs\manual\.build\deck.json' }
if (-not $Out) { $Out = Join-Path $Root 'docs\manual\ERP-Akreditasi-Faskes-Presentasi.pptx' }

if (-not (Test-Path $Manifest)) {
  throw "Manifest deck belum ada: $Manifest`nJalankan dulu: node scripts/build-deck-manifest.mjs"
}

$deck = Get-Content $Manifest -Raw -Encoding UTF8 | ConvertFrom-Json
$docsDir = Join-Path $Root 'docs\manual'

# ─── warna (COM memakai urutan BGR) ────────────────────────────────────────
function C([int]$r, [int]$g, [int]$b) { return $r + ($g -shl 8) + ($b -shl 16) }
$BRAND500 = C 76 175 80
$BRAND700 = C 46 125 50
$BRAND900 = C 27 94 32
$BRAND50  = C 232 245 233
$SLATE50  = C 248 250 252
$SLATE100 = C 241 245 249
$SLATE200 = C 226 232 240
$SLATE500 = C 100 116 139
$SLATE600 = C 71 85 105
$SLATE800 = C 30 41 59
$SLATE900 = C 15 23 42
$WHITE    = C 255 255 255

# ─── helper ────────────────────────────────────────────────────────────────
function Add-Box {
  param($Slide, [double]$L, [double]$T, [double]$W, [double]$H, [int]$Fill)
  $s = $Slide.Shapes.AddShape(1, $L, $T, $W, $H)   # msoShapeRectangle
  $s.Fill.Solid()
  $s.Fill.ForeColor.RGB = $Fill
  $s.Line.Visible = 0
  $s.Shadow.Visible = 0
  return $s
}

function Add-Text {
  param(
    $Slide, [double]$L, [double]$T, [double]$W, [double]$H,
    [string]$Text, [double]$Size = 12, [int]$Color = $SLATE900,
    [bool]$Bold = $false, [int]$Align = 1, [double]$SpaceAfter = 4,
    [double]$LineSpacing = 1.15, [int]$Anchor = 1
  )
  $tb = $Slide.Shapes.AddTextbox(1, $L, $T, $W, $H)   # msoTextOrientationHorizontal
  $tf = $tb.TextFrame
  $tf.WordWrap = -1
  $tf.AutoSize = 0
  $tf.MarginLeft = 0
  $tf.MarginRight = 0
  $tf.MarginTop = 0
  $tf.MarginBottom = 0
  $tf.VerticalAnchor = $Anchor
  $tr = $tf.TextRange
  $tr.Text = $Text
  $tr.Font.Name = 'Segoe UI'
  $tr.Font.Size = $Size
  $tr.Font.Color.RGB = $Color
  $tr.Font.Bold = if ($Bold) { -1 } else { 0 }
  $tr.ParagraphFormat.Alignment = $Align
  $tr.ParagraphFormat.SpaceWithin = $LineSpacing
  $tr.ParagraphFormat.SpaceAfter = $SpaceAfter
  return $tb
}

function Add-Picture {
  param($Slide, [string]$Path, [double]$L, [double]$T, [double]$W, [double]$H)
  if (-not (Test-Path $Path)) { return $null }
  $p = $Slide.Shapes.AddPicture($Path, 0, -1, $L, $T, $W, $H)
  return $p
}

function New-Slide($Pres) {
  return $Pres.Slides.Add($Pres.Slides.Count + 1, 12)   # ppLayoutBlank
}

# ─── PowerPoint ────────────────────────────────────────────────────────────
$ppt = New-Object -ComObject PowerPoint.Application
$pres = $null
try {
  $pres = $ppt.Presentations.Add(0)
  $pres.PageSetup.SlideWidth = 960
  $pres.PageSetup.SlideHeight = 540

  # ── slide sampul ──
  $s = New-Slide $pres
  Add-Box $s 0 0 960 540 $WHITE | Out-Null
  Add-Box $s 0 0 960 10 $BRAND500 | Out-Null
  Add-Box $s 0 460 960 80 $BRAND50 | Out-Null
  Add-Box $s 64 150 10 120 $BRAND500 | Out-Null
  Add-Text $s 96 152 720 60 $deck.title 40 $SLATE900 $true 1 0 | Out-Null
  Add-Text $s 96 212 720 32 $deck.subtitle 20 $SLATE600 $false 1 0 | Out-Null
  Add-Text $s 96 252 720 28 $deck.tagline 15 $SLATE500 $false 1 0 | Out-Null
  Add-Text $s 96 300 720 24 'Panduan Penggunaan' 12 $BRAND700 $true 1 0 | Out-Null
  Add-Text $s 64 488 500 30 $deck.version 13 $SLATE600 $false 1 0 | Out-Null
  $totalScreens = ($deck.chapters | ForEach-Object { $_.screens.Count } | Measure-Object -Sum).Sum
  $diagramCount = @($deck.diagrams).Count
  Add-Text $s 640 488 256 30 ("$(@($deck.chapters).Count) bab · $totalScreens layar · $diagramCount diagram alur") 13 $SLATE600 $false 3 0 | Out-Null

  # ── slide agenda ──
  $s = New-Slide $pres
  Add-Box $s 0 0 960 540 $SLATE50 | Out-Null
  Add-Text $s 64 48 700 40 'Isi presentasi' 30 $SLATE900 $true 1 0 | Out-Null
  Add-Box $s 64 100 64 4 $BRAND500 | Out-Null
  $row = 0
  foreach ($ch in $deck.chapters) {
    $col = [math]::Floor($row / 5)
    $x = 64 + $col * 448
    $y = 140 + ($row % 5) * 74
    Add-Box $s $x $y 416 60 $WHITE | Out-Null
    Add-Box $s $x $y 5 60 $BRAND500 | Out-Null
    Add-Text $s ($x + 20) ($y + 12) 300 24 $ch.title 14 $SLATE900 $true 1 0 | Out-Null
    Add-Text $s ($x + 20) ($y + 34) 300 18 ("$($ch.screens.Count) layar") 11 $SLATE500 $false 1 0 | Out-Null
    $row++
  }

  # ── slide diagram alur ──
  if (-not $SkipDiagrams) {
    foreach ($d in $deck.diagrams) {
      $png = Join-Path $docsDir ("diagrams\{0}.png" -f $d.slug)
      if (-not (Test-Path $png)) { Write-Warning "Diagram hilang: $png"; continue }
      $s = New-Slide $pres
      Add-Box $s 0 0 960 540 $WHITE | Out-Null
      Add-Text $s 36 26 700 30 $d.title 22 $SLATE900 $true 1 0 | Out-Null
      Add-Box $s 36 66 60 4 $BRAND500 | Out-Null
      Add-Picture $s $png 30 84 900 506 | Out-Null
    }
  }

  # ── per bab: slide pembuka + slide layar ──
  $slideNo = 0
  foreach ($ch in $deck.chapters) {
    # slide pembuka bab
    $s = New-Slide $pres
    Add-Box $s 0 0 960 540 $BRAND900 | Out-Null
    Add-Box $s 0 0 960 6 $BRAND500 | Out-Null
    Add-Text $s 72 96 200 40 ("BAB " + $ch.no) 16 $BRAND500 $true 1 0 | Out-Null
    Add-Text $s 72 138 816 70 ($ch.title -replace '^Bab\s+\d+\s+—\s+', '') 34 $WHITE $true 1 0 | Out-Null
    Add-Box $s 72 226 70 4 $BRAND500 | Out-Null
    if ($ch.intro) { Add-Text $s 72 254 816 60 $ch.intro 14 $SLATE200 $false 1 8 1.25 | Out-Null }
    $list = ($ch.screens | ForEach-Object { $_.title }) -join "`r"
    Add-Text $s 72 344 816 160 $list 12 $SLATE100 $false 1 2 1.2 | Out-Null

    foreach ($sc in $ch.screens) {
      $slideNo++
      $s = New-Slide $pres
      Add-Box $s 0 0 960 540 $WHITE | Out-Null
      Add-Box $s 0 0 960 4 $BRAND500 | Out-Null

      Add-Text $s 36 24 700 20 $ch.title 11 $BRAND700 $true 1 0 | Out-Null
      Add-Text $s 36 44 800 34 $sc.title 23 $SLATE900 $true 1 0 | Out-Null
      Add-Box $s 36 88 888 2 $SLATE200 | Out-Null

      $imgPath = if ($sc.image) { Join-Path $docsDir ($sc.image -replace '/', '\') } else { '' }
      $hasImage = $imgPath -and (Test-Path $imgPath)

      if ($hasImage) {
        Add-Box $s 34 108 604 380 $SLATE100 | Out-Null
        Add-Picture $s $imgPath 38 112 596 372 | Out-Null
      }

      # Panel kanan: metadata + butir
      $rx = if ($hasImage) { 656 } else { 60 }
      $rw = if ($hasImage) { 268 } else { 840 }

      $meta = @()
      if ($sc.alamat) { $meta += "Alamat:  " + ($sc.alamat -replace '^Alamat:\s*', '') }
      if ($sc.peran) { $meta += "Peran:  " + ($sc.peran -replace '^Peran:\s*', '') }
      if ($sc.akses) { $meta += "Akses:  " + ($sc.akses -replace '^Syarat akses:\s*', '') }
      if ($meta.Count -gt 0) {
        Add-Box $s $rx 108 $rw 96 $SLATE50 | Out-Null
        Add-Text $s ($rx + 12) 118 ($rw - 24) 80 ($meta -join "`r") 10 $SLATE600 $false 1 3 1.15 | Out-Null
      }

      $bullets = @()
      foreach ($b in $sc.bullets) { $bullets += "•  " + $b }
      $by = if ($meta.Count -gt 0) { 220 } else { 120 }
      if ($bullets.Count -gt 0) {
        Add-Text $s $rx $by $rw (500 - $by) ($bullets -join "`r") 12 $SLATE700 $false 1 8 1.2 | Out-Null
      }

      # Footer
      Add-Box $s 36 500 888 1 $SLATE200 | Out-Null
      Add-Text $s 36 508 700 18 'Manual ERP Akreditasi Faskes — LIPA MITRA NUSA' 9 $SLATE500 $false 1 0 | Out-Null
      Add-Text $s 780 508 144 18 ("$($slideNo)") 9 $SLATE500 $false 3 0 | Out-Null
    }
  }

  # ── slide penutup ──
  $s = New-Slide $pres
  Add-Box $s 0 0 960 540 $BRAND900 | Out-Null
  Add-Box $s 0 0 960 6 $BRAND500 | Out-Null
  Add-Text $s 72 180 816 50 'Terima kasih' 36 $WHITE $true 1 0 | Out-Null
  Add-Box $s 72 250 70 4 $BRAND500 | Out-Null
  Add-Text $s 72 280 816 120 ("Manual lengkap, tangkapan layar, dan diagram alur tersedia di folder docs/manual.`r`rManual ERP Akreditasi Faskes · " + $deck.version) 14 $SLATE200 $false 1 10 1.3 | Out-Null

  if (Test-Path $Out) { Remove-Item $Out -Force }
  $pres.SaveAs($Out, 24)   # ppSaveAsOpenXMLPresentation
  Write-Host "PPTX: $Out"
  Write-Host "Slide: $($pres.Slides.Count)"
}
finally {
  if ($pres) { $pres.Close() }
  $ppt.Quit()
  [void][System.Runtime.InteropServices.Marshal]::ReleaseComObject($ppt)
}

if (Test-Path $Out) {
  Write-Host ("{0} -> {1} KB" -f (Split-Path $Out -Leaf), [math]::Round((Get-Item $Out).Length / 1KB))
}

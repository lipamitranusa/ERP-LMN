<#
  Membangun dua dokumen DOCX dari HTML hasil scripts/build-deck-docx.mjs:

    docs/manual/.build/deck-docx.html      -> ERP-Akreditasi-Faskes-Presentasi.docx
    docs/manual/.build/flowchart-docx.html -> ERP-Akreditasi-Faskes-Flowchart.docx

  Html dokumen presentasi memakai halaman 16:9 (33,867 x 19,05 cm) supaya
  setiap slide satu halaman; dokumen flowchart memakai A4 tegak.

  Prasyarat:
    1. node scripts/build-deck-manifest.mjs  -> docs/manual/.build/deck.json
    2. node scripts/build-deck-docx.mjs      -> HTML + manifest gambar
    3. Microsoft Word terpasang (Windows)

  Jalankan:
    powershell -ExecutionPolicy Bypass -File scripts/export-deck-docx.ps1
#>
[CmdletBinding()]
param(
  [string]$Build,
  [string]$Manifest,
  [string]$DeckDocx,
  [string]$FlowDocx,
  [switch]$SkipFlowchart
)

$ErrorActionPreference = 'Stop'

$Root = Split-Path -Parent $PSScriptRoot
if (-not $Build)    { $Build    = Join-Path $Root 'docs\manual\.build' }
if (-not $Manifest) { $Manifest = Join-Path $Build 'deck-docx-manifest.json' }
if (-not $DeckDocx) { $DeckDocx = Join-Path $Root 'docs\manual\ERP-Akreditasi-Faskes-Presentasi.docx' }
if (-not $FlowDocx) { $FlowDocx = Join-Path $Root 'docs\manual\ERP-Akreditasi-Faskes-Flowchart.docx' }

$DeckHtml = Join-Path $Build 'deck-docx.html'
$FlowHtml = Join-Path $Build 'flowchart-docx.html'

if (-not (Test-Path $DeckHtml)) {
  throw "HTML deck belum ada: $DeckHtml`nJalankan dulu: node scripts/build-deck-docx.mjs"
}

$images = Get-Content $Manifest -Raw -Encoding UTF8 | ConvertFrom-Json

function ConvertTo-Docx {
  param(
    [string]$HtmlPath,
    [string]$OutPath,
    [double]$PageWidthCm,
    [double]$PageHeightCm,
    [double]$MarginCm,
    [double]$ImageWidthCm,
    [bool]$Landscape
  )

  Write-Host "Membuka HTML: $HtmlPath"

  $word = New-Object -ComObject Word.Application
  $word.Visible = $false
  $word.DisplayAlerts = 0
  $word.Options.CheckSpellingAsYouType = $false
  $word.Options.CheckGrammarAsYouType = $false
  $word.Options.Pagination = $false
  $word.Options.SaveInterval = 0

  $doc = $null
  try {
    $doc = $word.Documents.Open($HtmlPath, $false, $false, $false)

    # ------------------------------------------------------------- halaman
    $ps = $doc.PageSetup
    $ps.PageWidth  = $word.CentimetersToPoints($PageWidthCm)
    $ps.PageHeight = $word.CentimetersToPoints($PageHeightCm)
    if ($Landscape) { $ps.Orientation = 1 } else { $ps.Orientation = 0 }
    $ps.TopMargin    = $word.CentimetersToPoints($MarginCm)
    $ps.BottomMargin = $word.CentimetersToPoints($MarginCm)
    $ps.LeftMargin   = $word.CentimetersToPoints($MarginCm)
    $ps.RightMargin  = $word.CentimetersToPoints($MarginCm)
    $ps.HeaderDistance = $word.CentimetersToPoints(0.8)
    $ps.FooterDistance = $word.CentimetersToPoints(0.8)

    # ------------------------------------------------- gambar tertanam
    # Impor HTML Word membuat gambar sebagai tautan ke file di disk. Agar
    # DOCX mandiri, tiap penanda [[IMG-nnn]] diganti InlineShape yang
    # benar-benar tertanam (LinkToFile = false).
    $imgWidth = $word.CentimetersToPoints($ImageWidthCm)
    $inserted = 0
    foreach ($prop in $images.PSObject.Properties) {
      $id = $prop.Name
      $file = $prop.Value
      if (-not (Test-Path $file)) { Write-Warning "Gambar hilang: $file"; continue }

      $rng = $doc.Content
      $find = $rng.Find
      $find.ClearFormatting()
      $find.Text = "[[IMG-$id]]"
      $find.Forward = $true
      $find.Wrap = 0
      $find.MatchWildcards = $false
      if (-not $find.Execute()) { Write-Warning "Penanda [[IMG-$id]] tidak ditemukan."; continue }

      $rng.Text = ''
      $rng.ParagraphFormat.Alignment = 1        # wdAlignParagraphCenter
      $shape = $doc.InlineShapes.AddPicture($file, $false, $true, $rng)
      $shape.LockAspectRatio = -1               # msoTrue
      if ($shape.Width -gt $imgWidth) { $shape.Width = $imgWidth }
      $inserted++
    }
    Write-Host "Gambar tertanam: $inserted dari $(@($images.PSObject.Properties).Count)"

    # ------------------------------------------------------- nomor halaman
    foreach ($section in $doc.Sections) {
      $footer = $section.Footers.Item(1)
      $footer.PageNumbers.Add(1, $true) | Out-Null
    }

    $word.Options.Pagination = $true
    $doc.Fields.Update() | Out-Null

    $pages = $doc.ComputeStatistics(2)   # wdStatisticPages
    Write-Host "Halaman: $pages"

    if (Test-Path $OutPath) { Remove-Item $OutPath -Force }
    $doc.SaveAs2($OutPath, 16)            # wdFormatDocumentDefault (.docx)
    Write-Host "DOCX: $OutPath"
  }
  finally {
    if ($doc) { $doc.Close(0) }           # wdDoNotSaveChanges
    $word.Quit()
    [void][System.Runtime.InteropServices.Marshal]::ReleaseComObject($word)
  }

  if (Test-Path $OutPath) {
    Write-Host ("{0} -> {1} KB" -f (Split-Path $OutPath -Leaf), [math]::Round((Get-Item $OutPath).Length / 1KB))
  }
}

# Presentasi: halaman 16:9, margin 0 (isi slide memang digeser manual),
# tangkapan layar dikunci agar tidak meluber dari slide.
ConvertTo-Docx -HtmlPath $DeckHtml -OutPath $DeckDocx `
  -PageWidthCm 33.867 -PageHeightCm 19.05 -MarginCm 0 `
  -ImageWidthCm 17.1 -Landscape $true

if (-not $SkipFlowchart) {
  if (-not (Test-Path $FlowHtml)) {
    Write-Warning "HTML flowchart belum ada: $FlowHtml (dilewati)"
  } else {
    ConvertTo-Docx -HtmlPath $FlowHtml -OutPath $FlowDocx `
      -PageWidthCm 21 -PageHeightCm 29.7 -MarginCm 1.6 `
      -ImageWidthCm 17.8 -Landscape $false
  }
}

<?php

namespace App\Services\Keuangan;

use RuntimeException;
use ZipArchive;

/**
 * Penulis XLSX minimal — laporan keuangan diekspor ke Excel tanpa paket
 * spreadsheet pihak ketiga.
 *
 * XLSX = SpreadsheetML di dalam ZIP. Yang ditulis di sini cukup untuk
 * laporan: beberapa sheet, sel teks/angka, format angka, dan header tebal.
 *
 * Format angka memakai `#,##0.00` — Excel menampilkannya mengikuti locale
 * mesin pengguna, jadi angka di file tetap berupa angka (bukan teks) dan
 * bisa dirumuskan ulang.
 */
final class XlsxWriter
{
    public const GAYA_TEKS = 'teks';

    public const GAYA_TEBAL = 'tebal';

    public const GAYA_UANG = 'uang';

    public const GAYA_UANG_TEBAL = 'uang-tebal';

    /**
     * Indeks gaya di dalam `cellXfs` pada styles.xml.
     */
    private const GAYA_INDEX = [
        self::GAYA_TEKS => 0,
        self::GAYA_TEBAL => 1,
        self::GAYA_UANG => 2,
        self::GAYA_UANG_TEBAL => 3,
    ];

    /**
     * @var array<int, array{nama: string, baris: array<int, array<int, mixed>>, lebar: array<int, float>}>
     */
    private array $sheets = [];

    /**
     * Tambahkan sheet baru.
     *
     * @param  array<int, array<int, mixed>>  $baris  Baris sel; sel boleh skalar
     *                                                atau array ['v' => ..., 'gaya' => ...].
     * @param  array<int, float>  $lebar  Lebar kolom per indeks kolom (1 = kolom A).
     */
    public function tambahSheet(string $nama, array $baris, array $lebar = []): self
    {
        $this->sheets[] = [
            'nama' => $this->bersihkanNamaSheet($nama),
            'baris' => $baris,
            'lebar' => $lebar,
        ];

        return $this;
    }

    /**
     * Sel teks biasa.
     */
    public static function teks(mixed $nilai): array
    {
        return ['v' => $nilai, 'gaya' => self::GAYA_TEKS];
    }

    /**
     * Sel angka dengan format mata uang.
     */
    public static function uang(mixed $nilai): array
    {
        return ['v' => $nilai, 'gaya' => self::GAYA_UANG];
    }

    /**
     * Sel teks tebal.
     */
    public static function tebal(mixed $nilai): array
    {
        return ['v' => $nilai, 'gaya' => self::GAYA_TEBAL];
    }

    /**
     * Sel angka tebal dengan format mata uang.
     */
    public static function uangTebal(mixed $nilai): array
    {
        return ['v' => $nilai, 'gaya' => self::GAYA_UANG_TEBAL];
    }

    /**
     * Rakit file XLSX dan kembalikan isinya sebagai biner.
     */
    public function keString(): string
    {
        if ($this->sheets === []) {
            throw new RuntimeException('XLSX tidak bisa dibuat tanpa sheet.');
        }

        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP zip tidak tersedia, ekspor Excel tidak bisa dibuat.');
        }

        $sementara = tempnam(sys_get_temp_dir(), 'laporan-xlsx-');
        if ($sementara === false) {
            throw new RuntimeException('Tidak bisa membuat berkas sementara untuk ekspor Excel.');
        }

        try {
            $zip = new ZipArchive;
            $zip->open($sementara, ZipArchive::OVERWRITE | ZipArchive::CREATE);

            $zip->addFromString('[Content_Types].xml', $this->contentTypes());
            $zip->addFromString('_rels/.rels', $this->relsAkar());
            $zip->addFromString('xl/workbook.xml', $this->workbook());
            $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels());
            $zip->addFromString('xl/styles.xml', $this->styles());

            foreach ($this->sheets as $index => $sheet) {
                $zip->addFromString('xl/worksheets/sheet'.($index + 1).'.xml', $this->sheet($sheet));
            }

            $zip->close();

            $isi = file_get_contents($sementara);
            if ($isi === false) {
                throw new RuntimeException('Gagal membaca berkas ekspor Excel.');
            }

            return $isi;
        } finally {
            if (is_file($sementara)) {
                @unlink($sementara);
            }
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Bagian XML
    // ═══════════════════════════════════════════════════════════════════════

    private function contentTypes(): string
    {
        $override = '';
        foreach ($this->sheets as $index => $sheet) {
            $override .= '<Override PartName="/xl/worksheets/sheet'.($index + 1).'.xml" '
                .'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .$override
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>';
    }

    private function relsAkar(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbook(): string
    {
        $sheets = '';
        foreach ($this->sheets as $index => $sheet) {
            $sheets .= '<sheet name="'.$this->escaped($sheet['nama']).'" sheetId="'.($index + 1).'" r:id="rId'.($index + 1).'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$sheets.'</sheets>'
            .'</workbook>';
    }

    private function workbookRels(): string
    {
        $rels = '';
        foreach ($this->sheets as $index => $sheet) {
            $rels .= '<Relationship Id="rId'.($index + 1).'" '
                .'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
                .'Target="worksheets/sheet'.($index + 1).'.xml"/>';
        }

        $rels .= '<Relationship Id="rId'.(count($this->sheets) + 1).'" '
            .'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" '
            .'Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$rels
            .'</Relationships>';
    }

    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
            .'<fonts count="2">'
            .'<font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="2">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'</fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="4">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="164" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
            .'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }

    /**
     * @param  array{nama: string, baris: array<int, array<int, mixed>>, lebar: array<int, float>}  $sheet
     */
    private function sheet(array $sheet): string
    {
        $kolom = '';
        foreach ($sheet['lebar'] as $indexKolom => $lebar) {
            // Indeks kolom di lembar kerja mulai dari 1 (kolom A).
            $nomor = $indexKolom + 1;
            $kolom .= '<col min="'.$nomor.'" max="'.$nomor.'" width="'.(float) $lebar.'" customWidth="1"/>';
        }

        $barisXml = '';
        foreach ($sheet['baris'] as $nomorBaris => $sel) {
            $barisXml .= '<row r="'.($nomorBaris + 1).'">';

            foreach (array_values($sel) as $indexKolom => $nilaiSel) {
                $barisXml .= $this->sel($indexKolom, $nomorBaris + 1, $nilaiSel);
            }

            $barisXml .= '</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .($kolom !== '' ? '<cols>'.$kolom.'</cols>' : '')
            .'<sheetData>'.$barisXml.'</sheetData>'
            .'</worksheet>';
    }

    private function sel(int $indexKolom, int $nomorBaris, mixed $sel): string
    {
        $gaya = self::GAYA_TEKS;
        $nilai = $sel;

        if (is_array($sel)) {
            $nilai = $sel['v'] ?? null;
            $gaya = $sel['gaya'] ?? self::GAYA_TEKS;
        }

        $gayaIndex = self::GAYA_INDEX[$gaya] ?? self::GAYA_INDEX[self::GAYA_TEKS];
        $referensi = $this->kolom($indexKolom).$nomorBaris;

        if ($nilai === null || $nilai === '') {
            return '<c r="'.$referensi.'" s="'.$gayaIndex.'"/>';
        }

        if (is_int($nilai) || is_float($nilai)) {
            return '<c r="'.$referensi.'" s="'.$gayaIndex.'"><v>'.((float) $nilai).'</v></c>';
        }

        return '<c r="'.$referensi.'" s="'.$gayaIndex.'" t="inlineStr"><is><t xml:space="preserve">'
            .$this->escaped((string) $nilai)
            .'</t></is></c>';
    }

    private function kolom(int $index): string
    {
        $nama = '';
        $index++; // kolom pertama = A

        while ($index > 0) {
            $index--;
            $nama = chr(65 + ($index % 26)).$nama;
            $index = intdiv($index, 26);
        }

        return $nama;
    }

    private function escaped(string $nilai): string
    {
        // Karakter kontrol XML membuat dokumen tidak valid.
        $nilai = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $nilai) ?? $nilai;

        return htmlspecialchars($nilai, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function bersihkanNamaSheet(string $nama): string
    {
        $nama = preg_replace('/[\\\\\/\?\*\[\]:]/u', ' ', $nama) ?? $nama;
        $nama = trim($nama);

        if ($nama === '') {
            $nama = 'Sheet';
        }

        return mb_substr($nama, 0, 31);
    }
}

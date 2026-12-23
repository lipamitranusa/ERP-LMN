<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $judul }}</title>
    <style>
        @page {
            margin: 28px 22px 34px 22px;
            size: A4;
        }

        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 9.5px;
            color: #1E293B;
            margin: 0;
        }

        table {
            border-collapse: collapse;
            width: 100%;
        }

        .kop td {
            vertical-align: top;
            padding: 0;
        }

        .kop-logo {
            width: 90px;
            padding-right: 12px;
        }

        .kop-nama {
            font-size: 14px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }

        .kop-meta {
            font-size: 8.5px;
            color: #475569;
            line-height: 1.5;
        }

        .garis-atas {
            border-top: 2px solid #4CAF50;
            margin: 8px 0 14px 0;
        }

        h1 {
            font-size: 13px;
            text-align: center;
            margin: 0 0 2px 0;
            text-transform: uppercase;
            letter-spacing: 0.6px;
        }

        .sub-judul {
            text-align: center;
            font-size: 9px;
            color: #475569;
            margin-bottom: 12px;
        }

        .meta {
            margin-bottom: 12px;
            font-size: 9px;
        }

        .meta td {
            padding: 1px 0;
        }

        .meta td.label {
            width: 190px;
            color: #475569;
        }

        .ringkasan {
            margin-bottom: 14px;
        }

        .ringkasan td {
            padding: 2px 0;
            border-bottom: 1px solid #E2E8F0;
        }

        .ringkasan td.label {
            width: 260px;
            color: #334155;
        }

        .ringkasan td.nilai {
            text-align: right;
            font-family: DejaVu Sans Mono, monospace;
        }

        .grup {
            margin-bottom: 14px;
        }

        .grup.duo {
            display: table;
            width: 100%;
            table-layout: fixed;
        }

        .grup.duo > .blok {
            display: table-cell;
            width: 49%;
            vertical-align: top;
            padding-right: 10px;
        }

        .blok-judul {
            font-size: 10px;
            font-weight: bold;
            padding: 4px 0;
            border-bottom: 1px solid #CBD5E1;
            margin-bottom: 3px;
        }

        .laporan th {
            background: #F1F5F9;
            font-size: 8.5px;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            border-bottom: 1px solid #CBD5E1;
            padding: 4px 5px;
            text-align: left;
        }

        .laporan td {
            padding: 3px 5px;
            border-bottom: 1px solid #F1F5F9;
            vertical-align: top;
        }

        .laporan td.kode {
            font-family: DejaVu Sans Mono, monospace;
            font-weight: bold;
            white-space: nowrap;
        }

        .laporan td.uang {
            text-align: right;
            font-family: DejaVu Sans Mono, monospace;
            white-space: nowrap;
        }

        .laporan td.tebal {
            font-weight: bold;
        }

        .laporan tfoot td {
            border-top: 1px solid #CBD5E1;
            border-bottom: none;
            padding-top: 4px;
            font-weight: bold;
        }

        .kosong {
            font-size: 9px;
            color: #64748B;
            font-style: italic;
            padding: 6px 5px;
        }

        .catatan {
            margin-top: 16px;
            border-top: 1px solid #E2E8F0;
            padding-top: 8px;
            font-size: 8.5px;
            color: #334155;
        }

        .catatan-judul {
            font-weight: bold;
            margin-bottom: 2px;
        }

        .catatan ul {
            margin: 0 0 6px 14px;
            padding: 0;
        }

        .catatan li {
            margin-bottom: 2px;
        }

        .footer {
            margin-top: 18px;
            font-size: 8px;
            color: #64748B;
            border-top: 1px solid #E2E8F0;
            padding-top: 6px;
        }
    </style>
</head>
<body>

<table class="kop">
    <tr>
        <td class="kop-logo">
            @if ($lembaga['logo'])
                <img src="{{ $lembaga['logo'] }}" style="max-height:70px; max-width:85px;">
            @endif
        </td>
        <td>
            <div class="kop-nama">{{ $lembaga['nama'] }}</div>
            <div class="kop-meta">
                @if ($lembaga['alamat'])<div>{{ $lembaga['alamat'] }}</div>@endif
                @if ($lembaga['kota'])<div>{{ $lembaga['kota'] }}</div>@endif
                @if ($lembaga['telepon'])<div>Telp. {{ $lembaga['telepon'] }}</div>@endif
                @if ($lembaga['email'])<div>{{ $lembaga['email'] }}</div>@endif
                @if ($lembaga['npwp'])<div>NPWP: {{ $lembaga['npwp'] }}</div>@endif
            </div>
        </td>
    </tr>
</table>

<div class="garis-atas"></div>

<h1>{{ $judul }}</h1>
<div class="sub-judul">
    @foreach ($periode as $p)
        {{ $p['label'] }}: {{ \App\Services\Keuangan\LaporanEksporService::formatSel($p['nilai']) }}
        @if (! $loop->last) &nbsp;|&nbsp; @endif
    @endforeach
</div>

@if ($ringkasan)
    <table class="ringkasan">
        @foreach ($ringkasan as $r)
            <tr>
                <td class="label">{{ $r['label'] }}</td>
                <td class="nilai">{{ \App\Services\Keuangan\LaporanEksporService::formatSel($r['nilai']) }}</td>
            </tr>
        @endforeach
    </table>
@endif

@foreach ($kelompok as $kelompokBaris)
    <div class="grup {{ count($kelompokBaris['blok']) > 1 ? 'duo' : '' }}">
        @foreach ($kelompokBaris['blok'] as $blok)
            <div class="blok">
                @if ($blok['judul'])<div class="blok-judul">{{ $blok['judul'] }}</div>@endif

                <table class="laporan">
                    <thead>
                        <tr>
                            @foreach ($blok['header'] as $kolom)
                                <th>{{ $kolom }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($blok['baris'] as $baris)
                            <tr>
                                @foreach ($baris as $sel)
                                    <td @if (($sel['gabung'] ?? 1) > 1) colspan="{{ $sel['gabung'] }}" @endif
                                        @if (in_array($sel['gaya'] ?? 'teks', ['uang', 'uang-tebal'], true)) class="uang {{ in_array($sel['gaya'], ['uang-tebal', 'tebal']) ? 'tebal' : '' }}"
                                        @elseif (in_array($sel['gaya'] ?? 'teks', ['tebal', 'uang-tebal'], true)) class="tebal"
                                        @elseif ($loop->first && $blok['header'][0] === 'Kode') class="kode"
                                        @endif>
                                        @if (in_array($sel['gaya'] ?? 'teks', ['uang', 'uang-tebal'], true))
                                            {{ \App\Services\Keuangan\LaporanEksporService::formatUang($sel['v']) }}
                                        @else
                                            {{ $sel['v'] }}
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @empty                            <tr><td colspan="{{ count($blok['header']) }}" class="kosong">{{ $blok['kosong'] }}</td></tr>
                        @endforelse
                    </tbody>
                    @if (count($blok['footer']))
                        <tfoot>
                            @foreach ($blok['footer'] as $barisFooter)
                                <tr>
                                    @foreach ($barisFooter as $sel)
                                        <td @if (($sel['gabung'] ?? 1) > 1) colspan="{{ $sel['gabung'] }}" @endif
                                            @if (in_array($sel['gaya'] ?? 'teks', ['uang', 'uang-tebal'], true)) class="uang"
                                            @endif>
                                            @if (in_array($sel['gaya'] ?? 'teks', ['uang', 'uang-tebal'], true))
                                                {{ \App\Services\Keuangan\LaporanEksporService::formatUang($sel['v']) }}
                                            @else
                                                {{ $sel['v'] }}
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tfoot>
                    @endif
                </table>
            </div>
        @endforeach
    </div>
@endforeach

@if ($catatan)
    <div class="catatan">
        @foreach ($catatan as $catatanBlok)
            <div class="catatan-judul">{{ $catatanBlok['judul'] }}</div>
            <ul>
                @foreach ($catatanBlok['butir'] as $butir)
                    <li>{{ $butir }}</li>
                @endforeach
            </ul>
        @endforeach
    </div>
@endif

<div class="footer">
    Dicetak pada {{ now()->locale('id')->format('d F Y H:i') }} WIB &nbsp;|&nbsp;
    Angka pada laporan ini sama dengan yang ditampilkan pada aplikasi.
</div>

</body>
</html>

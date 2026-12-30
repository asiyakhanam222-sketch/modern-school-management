<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 18mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #182b42; }
        h1 { text-transform: uppercase; text-align: center; font-size: 22px; letter-spacing: 1px; }
        .sub { text-align: center; font-size: 11px; }
        table { border-collapse: collapse; width: 100%; }
        .data td { padding: 6px 9px; border-bottom: 1px solid #ddd; vertical-align: top; }
        .data td:first-child { font-weight: bold; width: 40%; }
        .signature td { width: 33%; text-align: center; vertical-align: bottom; padding-top: 20px; }
        .break { page-break-after: always; }
    </style>
</head>
<body>
@foreach($rows as $row)
    @if($images['header_image'])
        <img src="{{ $images['header_image'] }}" style="max-width:100%;max-height:100px" alt="School header">
    @else
        <h2 class="sub">{{ $school?->name ?? 'Smart School' }}</h2>
    @endif
    <h1>Transfer Certificate</h1>
    <div class="sub">Affiliation: {{ $settings->affiliation_no ?? '—' }}</div>
    <table style="margin:12px 0">
        <tr><td><strong>TC No:</strong> {{ $row['number'] }} @if($row['reissue'])(Reissued)@endif</td><td style="text-align:right">{{ today()->format('d-m-Y') }}</td></tr>
        <tr><td><strong>Student:</strong> {{ $row['name'] }}</td><td style="text-align:right">{{ $row['class'] }}</td></tr>
    </table>
    <table class="data">
        @foreach($row['details'] as $detail)
            <tr>
                <td>{{ $detail['label'] }}</td>
                <td>
                    @if($detail['image'])
                        <img src="{{ $detail['image'] }}" style="max-width:65px;max-height:80px" alt="">
                    @else
                        {{ $detail['value'] }}
                    @endif
                </td>
            </tr>
        @endforeach
    </table>
    <p>{!! $footer !!}</p>
    <table class="signature">
        <tr>
            @foreach(['class_teacher_signature'=>'Class teacher','checked_by'=>'Checked by','signature_of_principle'=>'Principal'] as $key=>$label)
                <td>@if($images[$key])<img src="{{ $images[$key] }}" style="max-width:105px;max-height:55px" alt=""><br>@endif{{ $label }}</td>
            @endforeach
        </tr>
    </table>
    @unless($loop->last)<div class="break"></div>@endunless
@endforeach
</body>
</html>

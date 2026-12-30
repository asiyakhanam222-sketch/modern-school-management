<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 15mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #17263a; }
        .certificate { position: relative; height: 660px; text-align: center; }
        .background { position: absolute; top: 0; left: 0; width: 100%; height: 100%; z-index: -1; }
        .line { position: absolute; left: 0; right: 0; width: 100%; }
        .line td { width: 33%; vertical-align: top; }
        .card { border: 1px solid #b2a17a; position: relative; margin: 0 auto 18px; padding: 8px; overflow: hidden; }
        .card-header { color: #fff; padding: 6px; text-align: center; font-weight: bold; }
        .details { width: 100%; margin-top: 5px; border-collapse: collapse; font-size: 8px; }
        .details td { padding: 1px 3px; vertical-align: top; }
        .photo { width: 72px; max-height: 90px; object-fit: contain; }
        .break { page-break-after: always; }
    </style>
</head>
<body>
@foreach($rows as $row)
    @if($kind === 'student-certificate')
        @php
            $width = min(950, max(240, (int)$template->content_width ?: 900));
            $header = min(610, max(0, (int)$template->header_height));
            $body = min(600, max(65, (int)$template->content_height));
            $footer = min(635, max($body + 50, (int)$template->footer_height ?: 550));
        @endphp
        <div class="certificate">
            @if($images['background_image'])
                <img class="background" src="{{ $images['background_image'] }}" alt="">
            @endif
            @if($template->enable_student_image && $row['photo'])
                <img class="photo" style="position:absolute;right:18px;top:{{ min(555,max(0,(int)$template->enable_image_height)) }}px" src="{{ $row['photo'] }}" alt="">
            @endif
            <table class="line" style="top:{{ $header }}px;width:{{ $width }}px;margin-left:auto;margin-right:auto;">
                <tr>
                    <td style="text-align:left">{{ $template->left_header }}</td>
                    <td style="text-align:center">{{ $template->center_header }}</td>
                    <td style="text-align:right">{{ $template->right_header }}</td>
                </tr>
            </table>
            <div class="line" style="top:{{ $body }}px;width:{{ $width }}px;margin-left:auto;margin-right:auto;font-size:17px;line-height:1.6;">
                {!! $row['body'] !!}
            </div>
            <table class="line" style="top:{{ $footer }}px;width:{{ $width }}px;margin-left:auto;margin-right:auto;">
                <tr>
                    <td style="text-align:left">{{ $template->left_footer }}</td>
                    <td style="text-align:center">{{ $template->center_footer }}</td>
                    <td style="text-align:right">{{ $template->right_footer }}</td>
                </tr>
            </table>
        </div>
        @unless($loop->last)<div class="break"></div>@endunless
    @else
        @php
            $vertical = (bool)$template->enable_vertical_card;
            $color = preg_match('/^#[0-9a-fA-F]{6}$/D', (string)$template->header_color) ? $template->header_color : '#263B53';
        @endphp
        <div class="card" style="width:{{ $vertical ? '56mm' : '86mm' }};page-break-inside:avoid;">
            @if($images['background'])<img class="background" src="{{ $images['background'] }}" alt="">@endif
            <div class="card-header" style="background:{{ $color }}">
                @if($images['logo'])<img src="{{ $images['logo'] }}" style="max-width:35px;max-height:35px;float:left" alt="">@endif
                {{ $template->school_name }}<br>
                <span style="font-size:8px;font-weight:normal">{{ $template->school_address }}</span><br>
                {{ $template->title }}
            </div>
            @if($vertical)
                @if($row['photo'])<div style="text-align:center;margin:5px"><img class="photo" src="{{ $row['photo'] }}" alt=""></div>@endif
            @endif
            <table style="width:100%">
                <tr>
                    @if(!$vertical && $row['photo'])<td style="width:75px;vertical-align:top"><img class="photo" src="{{ $row['photo'] }}" alt=""></td>@endif
                    <td style="vertical-align:top">
                        <table class="details">
                            @foreach($row['details'] as [$label,$value])
                                <tr><td><strong>{{ $label }}</strong></td><td>{{ $value }}</td></tr>
                            @endforeach
                        </table>
                    </td>
                </tr>
            </table>
            <table style="width:100%;margin-top:4px">
                <tr>
                    <td>@if($row['code'])<img src="{{ $row['code'] }}" style="max-width:120px;max-height:50px" alt="Code">@endif</td>
                    <td style="text-align:right">@if($images['sign_image'])<img src="{{ $images['sign_image'] }}" style="max-width:65px;max-height:30px" alt="Signature">@endif</td>
                </tr>
            </table>
        </div>
    @endif
@endforeach
</body>
</html>

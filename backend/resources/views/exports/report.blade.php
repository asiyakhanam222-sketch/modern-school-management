<!doctype html><html lang="en"><head><meta charset="UTF-8"><style>
@page {margin:30pt}
body{font:9pt "DejaVu Sans",sans-serif;color:#192e47}
h1{margin-bottom:4pt} p{color:#475569}
table{width:100%;border-collapse:collapse;table-layout:fixed;font-size:8pt}
th,td{padding:5pt 3pt;border-bottom:1px solid #cbd5e1;text-align:left;word-wrap:break-word}
th{background:#183760;color:white}
tr:nth-child(even){background:#f1f5f9}
strong{margin-right:14pt}
</style></head><body>
@if(!empty($branding["header"]))<img src="{{ $branding["header"] }}" alt="School header" style="width:100%;height:auto">@endif
<h1>{{ $title }}</h1><p>{{ $subtitle }}</p>
<p>@foreach($totals as $label=>$value)<strong>{{ $label }} {{ $value }}</strong> @endforeach</p>
<table><thead><tr>@foreach($columns as $label)<th>{{ $label }}</th>@endforeach</tr></thead>
<tbody>@foreach($rows as $row)<tr>@foreach($columns as $label)<td>{{ $row[$label] ?? '' }}</td>@endforeach</tr>@endforeach</tbody></table>
@if(!empty($branding["footer"]))<div style="margin-top:12pt">{!! $branding["footer"] !!}</div>@endif
</body></html>


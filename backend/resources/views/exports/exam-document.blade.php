<!doctype html><html><head><meta charset="utf-8"><style>
@page{margin:22px}body{font-family:DejaVu Sans,sans-serif;color:#263b53;font-size:10px}
.sheet{border:2px solid #c6a46a;padding:18px;page-break-after:always;position:relative;min-height:350px}
.sheet:last-child{page-break-after:auto}.heading{text-align:center;font-size:16px;font-weight:bold}.title{text-align:center;font-size:12px}
.logo{width:65px;max-height:60px;object-fit:contain}.logo-l{float:left}.logo-r{float:right}.header{max-width:100%;max-height:90px}
.photo{width:65px;max-height:90px;float:right}.details{width:100%;border-collapse:collapse;margin:12px 0}.details td,.details th{border:1px solid #cfd6de;padding:5px;text-align:left}.details th{background:#edf2f7} .foot{margin-top:14px;white-space:pre-wrap}.sign{width:100px;max-height:55px}.signatures{width:100%;margin-top:16px;text-align:center}.preview{text-align:center;color:#a44e63;font-weight:bold}
</style></head><body>
@foreach($rows as $row)
@php($student=$row['_student'])
<div class="sheet" @if($images['background_img']??null) style="background-image:url('{{ $images['background_img'] }}');background-size:cover" @endif>
@if($preview)<div class="preview">TEMPLATE PREVIEW — SAMPLE DATA</div>@endif
@if($images['header_image']??null)<div style="text-align:center"><img class="header" src="{{ $images['header_image'] }}" alt=""></div>@endif
@if($images['left_logo']??null)<img class="logo logo-l" src="{{ $images['left_logo'] }}" alt="">@endif
@if($images['right_logo']??null)<img class="logo logo-r" src="{{ $images['right_logo'] }}" alt="">@endif
<div class="heading">{{ $template->heading??$template->school_name??$school }}</div>
<div class="title">{{ $template->school_name??$school }}</div>
<div class="title">{{ $template->title??($kind==='admitcard'?'Admit Card':'Marksheet') }}</div>
<div class="title">{{ $template->exam_name??$row['Exam'] }}</div>
@if($template->exam_center??null)<div class="title">Exam center: {{ $template->exam_center }}</div>@endif
@if(($template->exam_session??false)&&$session)<div class="title">Session: {{ $session }}</div>@endif
@if($template->date??null)<div class="title">Date: {{ $template->date }}</div>@endif
<div style="clear:both"></div>
@if($student['photo']??null)<img class="photo" src="{{ $student['photo'] }}" alt="Student photo">@endif
<table class="details">
@foreach(['name'=>'Student name','father'=>'Father name','mother'=>'Mother name','dob'=>'Date of birth','admission'=>'Admission number','roll'=>'Roll no','class'=>'Class','section'=>'Section','gender'=>'Gender','address'=>'Address'] as $k=>$label)
@php($flag=['father'=>'is_father_name','mother'=>'is_mother_name','admission'=>'is_admission_no','roll'=>'is_roll_no'][$k]??'is_'.$k)
@if($template->$flag??false)<tr><th>{{ $label }}</th><td>{{ $student[$k]??'' }}</td></tr>@endif
@endforeach
@foreach($row['_custom']??[] as $custom)<tr><th>{{ $custom->name }}</th><td>{{ $custom->field_value }}</td></tr>@endforeach
</table>
@if($template->content??null)<p class="foot">{{ $template->content }}</p>@endif
<table class="details"><thead><tr><th>Subject</th>@if($kind==='admitcard')<th>Date</th><th>Time</th><th>Duration</th><th>Room</th>@else<th>Maximum</th><th>Pass mark</th><th>Marks</th><th>Credit hours</th><th>Grade</th><th>Point</th><th>Remark</th>@endif</tr></thead>
<tbody>@foreach($row['_details'] as $detail)<tr><td>{{ $detail['subject'] }}</td>@if($kind==='admitcard')<td>{{ $detail['date'] }}</td><td>{{ $detail['time'] }}</td><td>{{ $detail['duration'] }}</td><td>{{ $detail['room'] }}</td>@else<td>{{ $detail['max_marks'] }}</td><td>{{ $detail['min_marks'] }}</td><td>{{ $detail['marks'] }}</td><td>{{ $detail['credit_hours'] }}</td><td>{{ $detail['grade']??'' }}</td><td>{{ $detail['point']??'' }}</td><td>{{ $detail['note']??'' }}</td>@endif</tr>@endforeach</tbody></table>
@if($kind==='marksheet')
<table class="details"><tr><th>Total marks</th><td>{{ $row['Marks'] }}</td><th>Percentage</th><td>{{ $row['Percentage'] }}%</td></tr>
<tr><th>Grade</th><td>{{ $row['Grade'] }}</td><th>Result</th><td>{{ $row['Result'] }}</td></tr>
@if(isset($row['Linked %']))<tr><th>Linked exam percentage</th><td colspan="3">{{ $row['Linked %'] }}%</td></tr>@endif
@if(isset($row['GPA']))<tr><th>GPA</th><td colspan="3">{{ $row['GPA'] }}</td></tr>@endif
@if($template->is_division??false)<tr><th>Division</th><td colspan="3">{{ $row['Division'] }}</td></tr>@endif
@if($template->is_rank??false)<tr><th>Rank</th><td colspan="3">{{ $row['Rank'] }}</td></tr>@endif
@if($template->is_teacher_remark??false)<tr><th>Teacher remark</th><td colspan="3">{{ $row['_remark'] }}</td></tr>@endif
</table>
@endif
<p class="foot">{{ $template->content_footer??'' }}</p>
<table class="signatures"><tr>@foreach(($kind==='admitcard'?['sign']:['left_sign','middle_sign','right_sign']) as $field)<td>@if($images[$field]??null)<img class="sign" src="{{ $images[$field] }}" alt="Signature">@endif</td>@endforeach</tr></table>
</div>
@endforeach
</body></html>

<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\DB;
class HumanResourceWorkspaceTest extends SchoolTestCase
{
    public function test_secure_hr_workspaces():void
    {
        $this->admin();$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $p='/api/hr/workspace/';
        $post=fn($key,$body)=>$this->postJson($p.$key,$body+['confirmed'=>true]);
        $dept=$post('departments',['department_name'=>'Science'])->assertOk()->json('ref');
        $desig=$post('designations',['designation'=>'Teacher'])->assertOk()->json('ref');
        $role=array_search('Teacher',$this->getJson($p.'staff')->assertOk()->json('roles'),true);
        $staff=['employee_id'=>'EMP-TEST','name'=>'Test','surname'=>'Person','email'=>'test@example.test','contact_no'=>'9000000000','gender'=>'Female','dob'=>'1990-01-01','date_of_joining'=>'2020-01-01','department'=>$dept,'designation'=>$desig,'role_ref'=>$role,'father_name'=>'Parent','basic_salary'=>3000];
        foreach (['contact_no', 'emergency_contact_no'] as $field) {
            foreach (['123456789', '12345678901', '123456789a'] as $invalidValue) {
                $post('staff', array_replace($staff, [$field => $invalidValue]))
                    ->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }
        $post('staff', array_replace($staff, ['name' => '1234']))
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $ref=$post('staff',$staff)->assertOk()->json('ref');
        $this->assertDatabaseHas('staff',['employee_id'=>'EMP-TEST','father_name'=>'Parent','basic_salary'=>3000]);
        $this->getJson($p.'staff?q=EMP-TEST')->assertOk()->assertJsonPath('rows.0.ref',$ref)->assertJsonMissingPath('rows.0.id');
        $this->getJson('/api/academics/workspace/class-teachers/options')->assertOk()->assertJsonPath('teachers.0.label','Test Person (EMP-TEST)');
        $this->getJson($p.'staff?role='.$role)->assertOk()->assertJsonPath('rows.0.role','Teacher');
        $post('staff',$staff)->assertUnprocessable();
        $this->patchJson($p.'staff?ref='.$ref,['confirmed'=>false]+$staff)->assertUnprocessable();
        $this->patchJson($p.'staff?ref='.$ref,['confirmed'=>true,'qualification'=>'MSc']+$staff)->assertOk();
        $this->getJson($p.'staff?q=EMP-TEST')->assertOk()->assertJsonPath('rows.0.values.qualification','MSc');
        $this->patchJson($p.'staff?ref=1',$staff+['confirmed'=>true])->assertNotFound();
        $this->patchJson($p.'staff?ref='.$ref,['confirmed'=>true,'operation'=>'disable','disable_at'=>today()->toDateString()])->assertOk();
        $this->getJson($p.'disabled')->assertOk()->assertJsonPath('rows.0.ref',$ref);
        $this->getJson('/api/academics/workspace/class-teachers/options')->assertOk()->assertJsonCount(0,'teachers');
        $this->patchJson($p.'disabled?ref='.$ref,['confirmed'=>true])->assertOk();
        $this->assertDatabaseHas('staff',['employee_id'=>'EMP-TEST','is_active'=>1]);
        $id=DB::table('staff')->where('employee_id','EMP-TEST')->value('id');
        DB::table('staff_rating')->insert(['staff_id'=>$id,'comment'=>'Test rating','rate'=>4,'user_id'=>0,'role'=>'student','status'=>0]);
        $rating=$this->getJson($p.'ratings')->assertOk()->assertJsonPath('rows.0.values.rate',4)->json('rows.0.ref');
        $this->patchJson($p.'ratings?ref='.$rating,['confirmed'=>true])->assertOk();
        $this->assertDatabaseHas('staff_rating',['staff_id'=>$id,'status'=>1]);
        $this->deleteJson($p.'ratings?ref='.$rating,['confirmed'=>true])->assertOk();
        $pay=['staff_id'=>$ref,'month'=>'February','year'=>2026,'basic'=>3000,'leave_deduction'=>10,'tax'=>40,'status'=>'generated','payment_mode'=>'Cash','payment_date'=>today()->toDateString(),'components'=>[['allowance_type'=>'Bonus','amount'=>100,'cal_type'=>'positive'],['allowance_type'=>'Other','amount'=>20,'cal_type'=>'negative']]];
        $payref=$post('payroll',$pay)->assertOk()->json('ref');
        $this->assertDatabaseHas('staff_payslip',['staff_id'=>$id,'net_salary'=>'3030.00']);
        $this->assertDatabaseCount('payslip_allowance',2);
        $this->patchJson($p.'payroll?ref='.$payref,['confirmed'=>true,'status'=>'paid']+$pay)->assertOk();
        $this->patchJson($p.'payroll?ref='.$payref,['confirmed'=>true]+$pay)->assertUnprocessable();
        $this->assertDatabaseCount('payslip_allowance',2);

        $this->patchJson($p.'payroll?ref='.$payref,['confirmed'=>true,'operation'=>'reverse','reason'=>'Duplicate bank entry corrected'])->assertOk();
        $this->assertDatabaseHas('staff_payslip',['staff_id'=>$id,'status'=>'reversed','net_salary'=>'3030.00']);
        $this->assertDatabaseCount('payslip_allowance',2);
        $this->patchJson($p.'payroll?ref='.$payref,['confirmed'=>true,'operation'=>'reverse','reason'=>'Again'])->assertUnprocessable();
        $date=today()->toDateString();
        $roster=$this->getJson($p.'attendance/roster?date='.$date)->assertOk()->json();
        $present=array_search('Present',$roster['types'],true);
        if(!$present)$present=$post('attendance-types',['type'=>'Present','key_value'=>'P'])->assertOk()->json('ref');
        $this->postJson($p.'attendance/roster',['confirmed'=>true,'date'=>$date,'rows'=>[['ref'=>$ref,'status'=>$present,'in_time'=>'08:00','out_time'=>'15:00','remark'=>'Present']]])->assertOk();
        $this->assertDatabaseHas('staff_attendance',['staff_id'=>$id,'date'=>$date,'remark'=>'Present']);
        $this->postJson($p.'attendance/roster',['confirmed'=>true,'date'=>$date,'rows'=>[['ref'=>$ref,'status'=>$present,'remark'=>'Should rollback'],['ref'=>'bad','status'=>$present]]])->assertNotFound();
        $this->assertDatabaseHas('staff_attendance',['staff_id'=>$id,'remark'=>'Present']);
        $this->postJson($p.'staff/timeline?ref='.$ref,['confirmed'=>true,'title'=>'Training','timeline_date'=>$date,'description'=>'Course','status'=>'yes'])->assertOk();
        $this->getJson($p.'staff/history?ref='.$ref.'&year='.today()->year)->assertOk()->assertJsonPath('timeline.0.title','Training')->assertJsonPath('sections.Attendance.0.remark','Present');
        $type=$post('leave-types',['type'=>'HR test leave'])->assertOk()->json('ref');
        $session=$this->getJson($p.'allowances')->assertOk()->json('session_ref');
        $post('allowances',['staff_id'=>$ref,'leave_type_id'=>$type,'alloted_leave'=>2,'session_ref'=>$session])->assertOk();
        $post('leave',['staff_id'=>$ref,'leave_type_id'=>$type,'leave_from'=>$date,'leave_to'=>$date,'employee_remark'=>'Personal','status'=>'approved','admin_remark'=>'Approved','date'=>$date,'half_day_leave'=>'yes','session_ref'=>$session])->assertOk();
        $this->assertDatabaseHas('staff_leave_request',['staff_id'=>$id,'status'=>'approved','leave_days'=>'0.5']);

        $this->getJson('/api/academics/workspace/class-teachers/options')->assertOk()->assertJsonPath('teachers.0.label','Test Person (EMP-TEST)');
        $this->getJson($p.'payroll?month=February&year=2026')->assertOk()->assertJsonPath('rows.0.values.status','reversed')->assertJsonCount(2,'rows.0.components');
        $this->getJson($p.'attendance?date='.$date)->assertOk()->assertJsonPath('rows.0.values.remark','Present');
        $this->getJson($p.'leave')->assertOk()->assertJsonPath('rows.0.values.status','approved');
        $this->getJson($p.'requests')->assertOk()->assertJsonCount(0,'rows');
        $def=DB::table('custom_fields')->insertGetId(['name'=>'QA Skill','belong_to'=>'staff','type'=>'input','validation'=>0,'field_values'=>'','weight'=>1,'is_active'=>1]);
        $base=(array)DB::table('staff')->where('id',$id)->first();unset($base['id']);
        for($i=1;$i<=25;$i++){ $next=DB::table('staff')->insertGetId(array_replace($base,['employee_id'=>'QA-HR-'.$i,'email'=>'qa-hr-'.$i.'@example.test']));DB::table('staff_roles')->insert(['staff_id'=>$next,'role_id'=>2,'is_active'=>1]);DB::table('custom_field_values')->insert(['belong_table_id'=>$next,'custom_field_id'=>$def,'field_value'=>'Page skill']); }
        DB::enableQueryLog();DB::flushQueryLog();
        $staffPage=$this->getJson($p.'staff?page=1')->assertOk()->assertJsonPath('total',26)->assertJsonCount(25,'rows')->assertJsonMissingPath('rows.0.id')->json();
        $customQueries=collect(DB::getQueryLog())->filter(fn($query)=>str_contains(strtolower($query['query']),'custom_field_values'));$this->assertCount(1,$customQueries);DB::disableQueryLog();
        $this->assertSame('Page skill',array_values($staffPage['rows'][0]['custom'])[0]);
        $this->getJson($p.'staff?page=2')->assertOk()->assertJsonCount(1,'rows')->assertJsonPath('rows.0.ref',$ref);
        $this->get($p.'staff/export/pdf?q=EMP-TEST')->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->get($p.'payroll/export/xlsx?month=February&year=2026')->assertOk()->assertHeader('Content-Type','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        foreach(['staff','attendance','payroll','leave','requests','leave-types','departments','designations','disabled','ratings','roles','attendance-types','allowances'] as $key)$this->getJson($p.$key)->assertOk();
    }
}

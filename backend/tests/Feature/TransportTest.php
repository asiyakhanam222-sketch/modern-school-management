<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class TransportTest extends SchoolTestCase
{
    private function path(string $p,array $q=[]):string{return '/api/transport/'.$p.($q?'?'.http_build_query($q):'');}
    public function test_legacy_transport_workflow():void
    {
        $this->admin();$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $fees=$this->getJson($this->path('fees'))->assertOk()->assertJsonPath('total',12)->json();
        $base=['confirmed'=>true,'session_ref'=>$fees['session_ref']];
        $months=array_map(fn($m)=>['month'=>$m['month'],'due_date'=>'2026-12-31','fine_type'=>'fix','fine_amount'=>10],$fees['rows']);
        $this->postJson($this->path('fees'),$base+['rows'=>$months])->assertOk();
        $saved=$this->getJson($this->path('fees'))->assertOk()->json('rows');
        $this->assertCount(12,$saved);$this->assertNotEmpty($saved[0]['ref']);
        $this->postJson($this->path('fees'),$base+['rows'=>array_slice($months,0,11)])->assertUnprocessable();
        $this->postJson($this->path('fees'),$base+['rows'=>$months])->assertOk();
        $this->assertEquals(12,DB::table('transport_feemaster')->count());
        $route=$this->postJson($this->path('routes'),$base+['name'=>'North Route'])->assertOk()->json('ref');
        $this->postJson($this->path('routes',['ref'=>'1']),$base+['name'=>'Invalid'])->assertNotFound();
        $pickup=$this->postJson($this->path('pickups'),$base+['name'=>'North Gate','latitude'=>25.3,'longitude'=>85.1])->assertOk()->json('ref');
        $other=$this->postJson($this->path('pickups'),$base+['name'=>'East Gate','latitude'=>25.4,'longitude'=>85.2])->assertOk()->json('ref');
        $this->postJson($this->path('pickups'),$base+['name'=>'Invalid','latitude'=>95,'longitude'=>85])->assertUnprocessable();
        $vehicle=$this->postJson($this->path('vehicles'),$base+['vehicle_no'=>'BUS-01','vehicle_model'=>'School Bus','manufacture_year'=>'2025','registration_number'=>'REG1','chasis_number'=>'CH1','max_seating_capacity'=>20,'driver_name'=>'QA Driver','driver_licence'=>'LIC1','driver_contact'=>'9000000000','note'=>'Fleet'])->assertOk()->json('ref');
        $this->getJson($this->path('vehicles'))->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.vehicle_no','BUS-01')->assertJsonMissingPath('rows.0.id');
        $this->postJson($this->path('assign'),$base+['route_ref'=>$route,'vehicle_refs'=>[$vehicle]])->assertOk();
        $this->getJson($this->path('assign'))->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.vehicles.0.name','BUS-01');
        $this->postJson($this->path('assign'),$base+['route_ref'=>$route,'vehicle_refs'=>[$vehicle]])->assertUnprocessable();
        $stops=[['pickup_ref'=>$pickup,'fees'=>300,'distance'=>2.5,'time'=>'07:15'],['pickup_ref'=>$other,'fees'=>400,'distance'=>5,'time'=>'07:30']];
        $this->postJson($this->path('stops'),$base+['route_ref'=>$route,'stops'=>$stops])->assertOk();
        $st=$this->getJson($this->path('stops'))->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.stops.0.name','North Gate')->json('rows.0.stops');
        $this->postJson($this->path('stops',['ref'=>$route]),$base+['stops'=>array_reverse($st)])->assertOk();
        $this->getJson($this->path('stops'))->assertOk()->assertJsonPath('rows.0.stops.0.name','East Gate');
        $target=$this->postJson($this->path('routes'),$base+['name'=>'Temporary Route'])->assertOk()->json('ref');
        $this->postJson($this->path('assign',['ref'=>$route]),$base+['route_ref'=>$target,'vehicle_refs'=>[$vehicle]])->assertOk();
        $this->getJson($this->path('assign'))->assertOk()->assertJsonPath('rows.0.name','Temporary Route');
        $this->postJson($this->path('assign',['ref'=>$target]),$base+['route_ref'=>$route,'vehicle_refs'=>[$vehicle]])->assertOk();
        $this->postJson($this->path('stops',['ref'=>$route]),$base+['route_ref'=>$target,'stops'=>$st])->assertOk();
        $this->getJson($this->path('stops'))->assertOk()->assertJsonPath('rows.0.name','Temporary Route');
        $this->postJson($this->path('stops',['ref'=>$target]),$base+['route_ref'=>$route,'stops'=>$st])->assertOk();
        $this->deleteJson($this->path('routes',['ref'=>$route]),$base)->assertUnprocessable();
        $this->deleteJson($this->path('pickups',['ref'=>$pickup]),$base)->assertUnprocessable();
        $this->deleteJson($this->path('vehicles',['ref'=>$vehicle]),$base)->assertUnprocessable();
        DB::table('classes')->insert(['id'=>1,'class'=>'Five']);DB::table('sections')->insert(['id'=>1,'section'=>'A']);DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
        DB::table('students')->insert(['id'=>1,'firstname'=>'QA','lastname'=>'Student','admission_no'=>'QA1','is_active'=>'yes','father_name'=>'Parent']);
        $vr=DB::table('vehicle_routes')->value('id');$rp=DB::table('route_pickup_point')->where('pickup_point_id',DB::table('pickup_point')->where('name','North Gate')->value('id'))->value('id');
        DB::table('student_session')->insert(['student_id'=>1,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0,'vehroute_id'=>$vr,'route_pickup_point_id'=>$rp]);
        $options=$this->getJson($this->path('students'))->assertOk()->assertJsonPath('total',0)->json('options');
        $student=$this->getJson($this->path('students',['class'=>$options['classes'][0]['ref'],'pair'=>$options['sections'][0]['ref']]))->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.name','QA Student')->json('rows.0.ref');
        $this->getJson($this->path('students/detail',['ref'=>$student]))->assertOk()->assertJsonPath('student.pickup','North Gate')->assertJsonCount(12,'months');
        $this->postJson($this->path('students',['ref'=>$student]),$base+['month_refs'=>[$saved[0]['ref'],$saved[1]['ref']]])->assertOk();
        $this->assertEquals(2,DB::table('student_transport_fees')->count());
        $this->getJson($this->path('students/detail',['ref'=>$student]))->assertOk()->assertJsonPath('months.0.selected',true);
        $this->postJson($this->path('students',['ref'=>$student]),$base+['month_refs'=>[$saved[0]['ref']]])->assertOk();
        $this->assertEquals(1,DB::table('student_transport_fees')->count());
        $charge=DB::table('student_transport_fees')->value('id');
        DB::table('student_fees_deposite')->insert(['student_transport_fee_id'=>$charge]);
        $this->postJson($this->path('students',['ref'=>$student]),$base+['month_refs'=>[]])->assertUnprocessable();
        $this->getJson($this->path('students/detail',['ref'=>$student]))->assertOk()->assertJsonPath('months.0.protected',true);
        $changed=$st;$changed[0]['fees']=500;
        $this->postJson($this->path('stops',['ref'=>$route]),$base+['stops'=>$changed])->assertUnprocessable();
        $this->postJson($this->path('stops',['ref'=>$route]),$base+['route_ref'=>$target,'stops'=>$st])->assertUnprocessable();
        $this->postJson($this->path('assign',['ref'=>$route]),$base+['route_ref'=>$target,'vehicle_refs'=>[$vehicle]])->assertUnprocessable();
        $this->deleteJson($this->path('assign',['ref'=>$route]),$base)->assertUnprocessable();
        $this->deleteJson($this->path('stops',['ref'=>$route]),$base)->assertUnprocessable();
        $this->get($this->path('vehicles/export/pdf'))->assertOk()->assertHeader('Content-Type','application/pdf');
    }
}

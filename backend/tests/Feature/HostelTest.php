<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class HostelTest extends SchoolTestCase
{
    private function path(string $kind,array $params=[]):string{return '/api/hostel/'.$kind.($params?'?'.http_build_query($params):'');}
    public function test_hostel_room_workflow():void
    {
        $this->admin();$this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $hostel=['confirmed'=>true,'name'=>'QA Hostel','type'=>'Combine','address'=>'Campus','intake'=>4,'description'=>'Residence'];
        $type=['confirmed'=>true,'name'=>'Double','description'=>'Two beds'];
        $this->postJson($this->path('hostels'),['name'=>'Invalid'])->assertUnprocessable();
        $h=$this->postJson($this->path('hostels'),$hostel)->assertOk()->json('ref');
        $this->postJson($this->path('hostels'),$hostel)->assertUnprocessable();
        $t=$this->postJson($this->path('types'),$type)->assertOk()->json('ref');
        $this->getJson($this->path('rooms'))->assertOk()->assertJsonPath('options.hostels.0.ref',$h)->assertJsonPath('options.types.0.ref',$t)->assertJsonMissingPath('options.hostels.0.id');
        $room=['confirmed'=>true,'name'=>'A101','hostel_ref'=>$h,'type_ref'=>$t,'beds'=>2,'cost'=>'1250.50','description'=>'Quiet room'];
        $this->postJson($this->path('rooms'),['hostel_ref'=>$t]+$room)->assertNotFound();
        $this->postJson($this->path('rooms'),['beds'=>0]+$room)->assertUnprocessable();
        $r=$this->postJson($this->path('rooms'),$room)->assertOk()->json('ref');
        $this->postJson($this->path('rooms'),$room)->assertUnprocessable();
        $this->getJson($this->path('rooms',['hostel'=>$h,'type'=>$t,'q'=>'A101']))->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.name','A101')->assertJsonPath('rows.0.beds',2)->assertJsonMissingPath('rows.0.id')->assertJsonMissingPath('rows.0.hostel_id');
        $this->getJson($this->path('rooms',['q'=>'xyz']))->assertOk()->assertJsonPath('total',0);
        $this->postJson($this->path('rooms',['ref'=>$r]),['name'=>'A102']+$room)->assertOk();
        $this->postJson($this->path('types',['ref'=>$t]),['name'=>'Twin']+$type)->assertOk();
        $this->postJson($this->path('hostels',['ref'=>$h]),['name'=>'QA Residence']+$hostel)->assertOk();
        $this->getJson($this->path('rooms'))->assertOk()->assertJsonPath('rows.0.name','A102')->assertJsonPath('rows.0.hostel','QA Residence')->assertJsonPath('rows.0.room_type','Twin');
        $this->deleteJson($this->path('hostels',['ref'=>$h]),['confirmed'=>true])->assertUnprocessable();
        $this->deleteJson($this->path('types',['ref'=>$t]),['confirmed'=>true])->assertUnprocessable();
        $roomId=DB::table('hostel_rooms')->value('id');
        DB::table('students')->insert([['id'=>1,'firstname'=>'QA','admission_no'=>'Q1','hostel_room_id'=>$roomId,'is_active'=>'yes'],['id'=>2,'firstname'=>'QA2','admission_no'=>'Q2','hostel_room_id'=>$roomId,'is_active'=>'yes']]);
        DB::table('student_session')->insert([['student_id'=>1,'session_id'=>22,'is_leave'=>0,'hostel_room_id'=>$roomId],['student_id'=>2,'session_id'=>22,'is_leave'=>0,'hostel_room_id'=>$roomId]]);
        $this->postJson($this->path('rooms',['ref'=>$r]),['beds'=>1]+$room)->assertUnprocessable();
        $this->postJson($this->path('hostels',['ref'=>$h]),['intake'=>1]+$hostel)->assertUnprocessable();
        $this->deleteJson($this->path('rooms',['ref'=>$r]),['confirmed'=>true])->assertUnprocessable();
        $this->get($this->path('rooms/export/pdf'))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->get($this->path('rooms/export/xlsx'))->assertOk();
        DB::table('student_session')->delete();DB::table('students')->delete();
        $this->deleteJson($this->path('rooms',['ref'=>$r]),['confirmed'=>true])->assertOk();
        $this->deleteJson($this->path('types',['ref'=>$t]),['confirmed'=>true])->assertOk();
        $this->deleteJson($this->path('hostels',['ref'=>$h]),['confirmed'=>true])->assertOk();
        $this->getJson($this->path('rooms'))->assertOk()->assertJsonPath('total',0);
        $this->carry($this->postJson('/api/logout')->assertOk());
        $this->getJson($this->path('rooms'))->assertUnauthorized();
    }
}

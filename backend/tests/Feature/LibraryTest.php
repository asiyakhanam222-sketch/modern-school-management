<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Hash};

class LibraryTest extends SchoolTestCase
{
    private function path(string $p,array $q=[]):string{return '/api/library/'.$p.($q?'?'.http_build_query($q):'');}
    public function test_catalogue_membership_issue_return_and_portal_scope():void{
        $this->admin();$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id'=>1,'class'=>'Five']);DB::table('sections')->insert(['id'=>1,'section'=>'A']);DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
        DB::table('students')->insert([['id'=>1,'firstname'=>'QA','admission_no'=>'ADM1','is_active'=>'yes','parent_id'=>4],['id'=>2,'firstname'=>'Other','admission_no'=>'ADM2','is_active'=>'yes','parent_id'=>null]]);
        foreach([1,2] as $id)DB::table('student_session')->insert(['student_id'=>$id,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0]);
        $payload=['confirmed'=>true,'book_title'=>'Science','book_no'=>'B1','isbn_no'=>'ISBN1','subject'=>'Science','rack_no'=>'R1','publish'=>'Publisher','author'=>'Author','qty'=>1,'perunitcost'=>12.5,'postdate'=>today()->toDateString(),'description'=>'Book description','available'=>'yes'];
        $book=$this->postJson($this->path('books'),$payload)->assertOk()->json('ref');
        $this->getJson($this->path('books',['q'=>'Science']))->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.stock',1)->assertJsonMissingPath('rows.0.id');
        $this->postJson($this->path('books',['ref'=>'1']),$payload)->assertNotFound();
        $this->postJson($this->path('books',['ref'=>$book]),['book_title'=>'Science revised']+$payload)->assertOk();
        $this->post($this->path('import'),['confirmed'=>1,'file'=>UploadedFile::fake()->createWithContent('books.csv',"book_title,book_no,qty\nImported,B2,3\n")],['Accept'=>'application/json'])->assertOk();
        $this->getJson($this->path('books'))->assertOk()->assertJsonPath('total',2);
        $students=$this->getJson($this->path('students'))->assertOk()->assertJsonPath('total',2)->json();$one=$students['rows'][0]['ref'];$two=$students['rows'][1]['ref'];
        $this->getJson($this->path('students',['class'=>$students['options'][0]['class_ref']]))->assertOk()->assertJsonPath('total',2);
        $m=$this->postJson($this->path('membership/students',['ref'=>$one]),['confirmed'=>true,'card'=>'CARD1'])->assertOk()->json('ref');
        $this->postJson($this->path('membership/students',['ref'=>$two]),['confirmed'=>true,'card'=>'CARD1'])->assertUnprocessable();
        $m2=$this->postJson($this->path('membership/students',['ref'=>$two]),['confirmed'=>true,'card'=>'CARD2'])->assertOk()->json('ref');
        $staff=$this->getJson($this->path('staff'))->assertOk()->json('rows.0.ref');
        $this->postJson($this->path('membership/staff',['ref'=>$staff]),['confirmed'=>true,'card'=>'STAFF1'])->assertOk();
        $this->getJson($this->path('issues'))->assertOk()->assertJsonPath('total',3);
        $this->getJson($this->path('issues/detail',['ref'=>$m]))->assertOk()->assertJsonPath('member.card','CARD1');
        $issue=['confirmed'=>true,'book_ref'=>$book,'due'=>today()->addDay()->toDateString()];
        $loan=$this->postJson($this->path('issues/issue',['ref'=>$m]),$issue)->assertOk()->json('ref');
        $this->postJson($this->path('issues/issue',['ref'=>$m2]),$issue)->assertUnprocessable();
        $this->getJson($this->path('books',['q'=>'Science']))->assertOk()->assertJsonPath('rows.0.stock',0);
        $this->postJson($this->path('books',['ref'=>$book]),['qty'=>0]+$payload)->assertUnprocessable();
        $this->deleteJson($this->path('books',['ref'=>$book]),['confirmed'=>true])->assertUnprocessable();
        $this->deleteJson($this->path('membership/students',['ref'=>$one]),['confirmed'=>true])->assertUnprocessable();
        $this->postJson($this->path('issues/return',['ref'=>$loan]),['confirmed'=>true,'member_ref'=>$m2,'date'=>today()->toDateString()])->assertNotFound();
        $this->postJson($this->path('issues/return',['ref'=>$loan]),['confirmed'=>true,'member_ref'=>$m,'date'=>today()->toDateString()])->assertOk();
        $this->getJson($this->path('issues/detail',['ref'=>$m]))->assertOk()->assertJsonPath('loans.0.status','Returned');
        $this->getJson($this->path('books',['q'=>'Science']))->assertOk()->assertJsonPath('rows.0.stock',1);
        $this->get($this->path('books/export/pdf'))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->deleteJson($this->path('membership/students',['ref'=>$two]),['confirmed'=>true])->assertOk();
        DB::table('permission_student')->where('short_code','library')->update(['student'=>1,'parent'=>1]);DB::table('sch_settings')->update(['student_panel_login'=>1,'parent_panel_login'=>1]);
        foreach(['student'=>3,'parent'=>4]as $role=>$id){DB::table('portal_users')->insert(['id'=>$id,'user_id'=>1,'username'=>$role,'role'=>$role,'is_active'=>'yes']);$u=new User;$u->portal_user_id=$id;$u->email=$role.'@example.test';$u->password=Hash::make($this->secret);$u->name=$role;$u->save();}
        $this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login('student','student')->assertOk());
        $this->getJson($this->path('books'))->assertOk()->assertJsonPath('actions',[]);
        $this->getJson($this->path('my-loans'))->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.status','Returned');
        $this->getJson($this->path('issues/detail',['ref'=>$m2]))->assertForbidden();
        $this->postJson($this->path('books'),$payload)->assertForbidden();
        $this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login('parent','parent')->assertOk());
        $this->getJson($this->path('my-loans'))->assertOk()->assertJsonPath('total',1);
    }
}

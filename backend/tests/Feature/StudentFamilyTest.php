<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

class StudentFamilyTest extends SchoolTestCase
{
    public function test_verified_sibling_family_group_and_portal_login(): void
    {
        Notification::fake();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('sch_settings')->update(['student_panel_login' => 1, 'parent_panel_login' => 1]);
        DB::table('classes')->insert(['id' => 1, 'class' => 'Five']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1]);
        $base = [
            'session_id' => 22, 'class_section_id' => 1, 'guardian_email' => 'family@example.test',
            'guardian_name' => 'Verified guardian', 'guardian_phone' => '1000000100',
        ];
        $create = fn ($name, $extra=[]) => $this->postJson('/api/students', $extra + [
            'firstname' => $name, 'admission_no' => 'A-'.$name,
            'email' => strtolower($name).'@example.test',
        ] + $base)->assertCreated()->json('id');
        $a = $create('Alice');
        $b = $create('Ben');

        $unrelated = $create('Other', ['guardian_email' => 'other.guardian@example.test', 'guardian_phone' => '1000000200']);
        $family = fn ($id) => '/api/students/'.$id.'/family';
        $link = fn ($student, $sibling, $verified = true) => $this->postJson($family($student).'/link', [
            'session_id' => 22, 'sibling_id' => $sibling, 'sibling_verified' => $verified,
        ]);
        $this->getJson('/api/students/sibling-candidates?q=Ali')->assertOk()->assertJsonPath('rows.0.id', $a)->assertJsonMissingPath('rows.0.guardian_email');
        $this->getJson('/api/students/sibling-options')->assertOk()->assertJsonPath('0.id',1);
        $this->getJson('/api/students/sibling-candidates?pair=1')->assertOk()->assertJsonPath('total',3);
        $link($b,$a,false)->assertUnprocessable();
        $link($b,$b)->assertUnprocessable();
        $link($b,$unrelated)->assertUnprocessable();
        $link($b,$a)->assertOk();
        $c = $create('Cara', ['sibling_id'=>$a,'sibling_verified'=>true]);
        $this->postJson('/api/students', ['firstname'=>'Mismatched','admission_no'=>'BAD-SIBLING',
            'sibling_id'=>$a,'sibling_verified'=>true,'guardian_email'=>'different@example.test']+$base)->assertUnprocessable();
        $this->assertDatabaseMissing('students',['admission_no'=>'BAD-SIBLING']);
        DB::table('sch_settings')->update(['online_admission_payment'=>'no']);
        $application = DB::table('online_admissions')->insertGetId([
            'reference_no'=>'QA-D','firstname'=>'Dana','dob'=>'2014-01-02','gender'=>'Female',
            'class_section_id'=>1,'is_enroll'=>0,'form_status'=>1,'paid_status'=>0,
            'guardian_email'=>'family@example.test','guardian_phone'=>'1000000100','guardian_name'=>'Verified guardian',
        ]);
        $d=$this->postJson('/api/student-information/online-admissions/'.$application.'/enroll', [
            'session_id'=>22,'class_section_id'=>1,'admission_no'=>'A-Dana','sibling_id'=>$a,'sibling_verified'=>true,
        ])->assertCreated()->json('id');
        $parent = DB::table('students')->where('id',$a)->value('parent_id');
        $this->assertDatabaseHas('students',['id'=>$d,'parent_id'=>$parent]);
        $this->assertNotEmpty($parent);
        $this->assertDatabaseCount('portal_users',1);
        $this->assertSame(4, DB::table('students')->where('parent_id',$parent)->count());
        $this->getJson($family($b))->assertOk()->assertJsonCount(3,'siblings')->assertJsonPath('parent_linked',true)
            ->assertJsonPath('portals.parent.provisioned',false);
        $password='Private-test-password-123';
        $payload=['session_id'=>22,'email'=>'family@example.test','password'=>$password,'password_confirmation'=>$password,'verified'=>true];
        $this->postJson($family($b).'/portal/parent',['email'=>'not-family@example.test']+$payload)->assertUnprocessable();
        $parentLogin=$this->postJson($family($b).'/portal/parent',$payload)->assertOk()->assertJsonMissingPath('password')->json('username');
        $this->postJson($family($c).'/portal/parent',$payload)->assertUnprocessable();
        $studentLogin=$this->postJson($family($a).'/portal/student',['email'=>'alice@example.test']+$payload)->assertOk()->json('username');
        $this->assertDatabaseCount('portal_users',2);
        $this->assertDatabaseCount('users',3);
        $identity=User::query()->where('portal_user_id',$parent)->firstOrFail();
        $this->assertTrue(Hash::check($password,$identity->password));
        $this->assertNull(DB::table('portal_users')->where('id',$parent)->value('password'));
        $this->getJson($family($a))->assertOk()->assertJsonPath('portals.parent.provisioned',true)->assertJsonPath('portals.student.provisioned',true);
        $this->patchJson('/api/students/'.$a,['session_id'=>22,'admission_no'=>'A-Alice','firstname'=>'Alice','guardian_email'=>'wrong@example.test'])->assertUnprocessable();
        $this->patchJson('/api/students/'.$a,['session_id'=>22,'admission_no'=>'A-Alice','firstname'=>'Alice','email'=>'wrong@example.test'])->assertUnprocessable();
        $this->assertDatabaseHas('students',['id'=>$a,'guardian_email'=>'family@example.test','email'=>'alice@example.test']);
        $link($unrelated,$b)->assertUnprocessable();
        $e = $create('Evan');
        $link($a,$e)->assertOk();
        $this->assertSame(5, DB::table('students')->where('parent_id',$parent)->count());
        $this->assertDatabaseCount('portal_users',2);
        $this->postJson($family($e).'/unlink',['session_id'=>22,'verified'=>true])->assertOk();
        $this->postJson($family($c).'/unlink',['session_id'=>22,'verified'=>true])->assertOk();
        $this->assertSame(3, DB::table('students')->where('parent_id',$parent)->count());
        $this->assertDatabaseCount('portal_users',2);
        $this->carry($this->postJson('/api/logout')->assertOk());
        $this->carry($this->login($parentLogin,'parent',$password)->assertOk()->assertJsonCount(3,'children'));
        $this->postJson('/api/profile/child',['student_id'=>$c])->assertForbidden();
        $this->postJson('/api/profile/child',['student_id'=>$a])->assertOk();
        $this->getJson($family($a))->assertForbidden();
        $this->carry($this->postJson('/api/logout')->assertOk());
        $this->carry($this->login($studentLogin,'student',$password)->assertOk()->assertJsonCount(1,'children')->assertJsonPath('children.0.id',$a));
        Notification::assertNothingSent();
    }
}

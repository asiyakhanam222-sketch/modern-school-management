<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Hash,Storage};
class DownloadCenterTest extends SchoolTestCase{
 public function test_authorized_download_center():void{
  Storage::fake('local');$this->admin();$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();
  DB::table('classes')->insert(['id'=>1,'class'=>'Five']);DB::table('sections')->insert(['id'=>1,'section'=>'A']);DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
  DB::table('students')->insert(['id'=>1,'firstname'=>'QA','admission_no'=>'ADM1','is_active'=>'yes','parent_id'=>4]);DB::table('student_session')->insert(['student_id'=>1,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0]);
  $p='/api/download-center/';foreach(['uploads','shares','types','videos'] as $m)$this->getJson($p.$m)->assertOk();
  $this->postJson($p.'types',['confirmed'=>true,'name'=>'QA notes','description'=>'Notes'])->assertOk();
  $type=collect($this->getJson($p.'types')->assertOk()->json('rows'))->firstWhere('name','QA notes')['ref'];
  $this->post($p.'uploads',['confirmed'=>1,'type_ref'=>$type,'files'=>[UploadedFile::fake()->create('notes.pdf',10,'application/pdf')]],['Accept'=>'application/json'])->assertOk();
  $d=$this->getJson($p.'uploads')->assertOk()->json();$file=$d['rows'][0]['ref'];$pair=$d['pairs'][0]['ref'];
  DB::table('filetypes')->insert([
      'file_extension' => 'pdf,gif', 'file_mime' => 'image/gif', 'file_size' => 20971520,
      'image_extension' => 'gif', 'image_mime' => 'image/gif', 'image_size' => 20971520,
  ]);
  $this->post($p.'uploads', ['confirmed' => 1, 'type_ref' => $type,
      'files' => [UploadedFile::fake()->create('denied.pdf', 10, 'application/pdf')]],
      ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('files.0');
  $this->assertDatabaseMissing('upload_contents', ['real_name' => 'denied.pdf']);
  $this->get($p.'file?ref='.$file)->assertOk();$this->get($p.'file?ref=1')->assertNotFound();
  $this->post($p.'uploads',['confirmed'=>1,'type_ref'=>$type,'files'=>[UploadedFile::fake()->createWithContent('tiny.gif',base64_decode('R0lGODlhAQABAIABAP///wAAACwAAAAAAQABAAACAkQBADs='))]],['Accept'=>'application/json'])->assertOk();
  $image=collect($this->getJson($p.'uploads')->assertOk()->json('rows'))->firstWhere('name','tiny.gif')['ref'];$this->get($p.'preview?ref='.$image)->assertOk()->assertHeader('Content-Type','image/gif');$this->get($p.'preview?ref='.$file)->assertNotFound();
  $this->postJson($p.'shares',['confirmed'=>true,'name'=>'Class notes','date'=>today()->toDateString(),'audience'=>'class','recipients'=>[$pair],'files'=>[$file]])->assertOk();
  $this->getJson($p.'shares')->assertOk()->assertJsonPath('rows.0.name','Class notes')->assertJsonPath('rows.0.files.0.ref',$file);
  $this->deleteJson($p.'uploads?ref='.$file,['confirmed'=>true])->assertUnprocessable();
  $this->postJson($p.'videos',['confirmed'=>true,'name'=>'Video','url'=>'https://www.youtube.com/watch?v=abcdefghijk','pairs'=>[$pair]])->assertOk();
  DB::table('permission_student')->where('short_code','download_center')->update(['student'=>1,'parent'=>1]);
  DB::table('sch_settings')->update(['student_panel_login'=>1,'parent_panel_login'=>1]);
  foreach(['student'=>3,'parent'=>4] as $role=>$id){DB::table('portal_users')->insert(['id'=>$id,'user_id'=>1,'username'=>$role,'role'=>$role,'is_active'=>'yes']);$u=new User;$u->portal_user_id=$id;$u->email=$role.'@example.test';$u->password=Hash::make($this->secret);$u->name=$role;$u->save();}
  foreach(['student','parent'] as $role){$this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login($role,$role)->assertOk());$this->getJson($p.'shares')->assertOk()->assertJsonPath('rows.0.name','Class notes');$this->getJson($p.'videos')->assertOk()->assertJsonPath('rows.0.name','Video');$this->get($p.'file?ref='.$file)->assertOk();$this->get($p.'preview?ref='.$image)->assertNotFound();$this->postJson($p.'types',['confirmed'=>true,'name'=>'No'])->assertForbidden();}
  DB::table('share_contents')->update(['valid_upto'=>today()->subDay()->toDateString()]);
  $this->getJson($p.'shares')->assertOk()->assertJsonCount(0,'rows');$this->get($p.'file?ref='.$file)->assertNotFound();
 }

 public function test_public_link_is_explicit_expiring_and_revocable():void{
  Storage::fake('local');$this->admin();$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();$p='/api/download-center/';
  $this->postJson($p.'types',['confirmed'=>true,'name'=>'Public resources'])->assertOk();$type=collect($this->getJson($p.'types')->assertOk()->json('rows'))->firstWhere('name','Public resources')['ref'];
  $this->post($p.'uploads',['confirmed'=>1,'type_ref'=>$type,'files'=>[UploadedFile::fake()->create('public.pdf',1,'application/pdf'),UploadedFile::fake()->create('private.pdf',1,'application/pdf')]],['Accept'=>'application/json'])->assertOk();
  $d=$this->getJson($p.'uploads')->assertOk()->assertJsonPath('total_documents',2)->json();$file=collect($d['rows'])->firstWhere('name','public.pdf')['ref'];$private=collect($d['rows'])->firstWhere('name','private.pdf')['ref'];
  $body=['confirmed'=>true,'name'=>'Public material','date'=>today()->toDateString(),'until'=>today()->addDay()->toDateString(),'audience'=>'public','files'=>[$file],'recipients'=>[]];
  $this->postJson($p.'shares',$body)->assertUnprocessable();
  $share=$this->postJson($p.'shares',$body+['public_confirmed'=>true])->assertOk()->json();$token=$share['public_ref'];$ref=$share['ref'];
  $this->assertNotSame($token,$ref);$this->getJson($p.'public?ref='.$ref)->assertNotFound();
  $this->getJson($p.'shares')->assertOk()->assertJsonPath('rows.0.public_ref',$token);
  $this->get($p.'shares/export/pdf')->assertOk()->assertHeader('Content-Type','application/pdf');
  $this->deleteJson($p.'uploads/bulk',['confirmed'=>true,'refs'=>[$file,$private]])->assertUnprocessable();$this->assertDatabaseCount('upload_contents',2);
  $this->carry($this->postJson('/api/logout')->assertOk());
  $this->getJson($p.'public?ref='.$token)->assertOk()->assertJsonPath('files.0.name','public.pdf')->assertJsonCount(1,'files')->assertJsonMissingPath('creator')->assertJsonMissingPath('files.0.type_ref');
  $this->get($p.'public/file?'.http_build_query(['ref'=>$token,'file'=>$file]))->assertOk();$this->get($p.'public/file?'.http_build_query(['ref'=>$token,'file'=>$private]))->assertNotFound();
  $this->getJson($p.'file?ref='.$private)->assertUnauthorized();
  $this->carry($this->login()->assertOk());$this->deleteJson($p.'shares?ref='.$ref,['confirmed'=>true])->assertOk();$this->getJson($p.'public?ref='.$token)->assertNotFound();
  $this->deleteJson($p.'uploads/bulk',['confirmed'=>true,'refs'=>[$file,$private]])->assertOk();$this->assertDatabaseCount('upload_contents',0);
 }

}
<?php

namespace Tests\Feature;

use App\Services\FeeCarryForwardService;
use Illuminate\Support\Facades\DB;

class FeeCarryForwardTest extends SchoolTestCase
{
    private const PATH = '/api/finance/carry-forward';
    private const MIGRATION = 'migrations/2026_12_27_000001_create_fee_carry_forwards_table.php';

    private function prepare(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert([['id'=>1,'class'=>'Five'],['id'=>2,'class'=>'Four']]);
        DB::table('sections')->insert(['id'=>1,'section'=>'A']);
        DB::table('class_sections')->insert([['id'=>1,'class_id'=>1,'section_id'=>1],['id'=>2,'class_id'=>2,'section_id'=>1]]);
        DB::table('students')->insert([
            ['id'=>1,'firstname'=>'Eligible','admission_no'=>'CARRY-1','admission_date'=>'2025-04-01','is_active'=>'yes'],
            ['id'=>2,'firstname'=>'New','admission_no'=>'CARRY-2','admission_date'=>null,'is_active'=>'yes'],
            ['id'=>3,'firstname'=>'Ambiguous','admission_no'=>'CARRY-3','admission_date'=>null,'is_active'=>'yes'],
        ]);
        DB::table('student_session')->insert([
            ['id'=>11,'student_id'=>1,'class_id'=>2,'section_id'=>1,'session_id'=>21,'is_leave'=>0],
            ['id'=>12,'student_id'=>1,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0],
            ['id'=>22,'student_id'=>2,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0],
            ['id'=>31,'student_id'=>3,'class_id'=>2,'section_id'=>1,'session_id'=>21,'is_leave'=>0],
            ['id'=>32,'student_id'=>3,'class_id'=>1,'section_id'=>1,'session_id'=>21,'is_leave'=>0],
            ['id'=>33,'student_id'=>3,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0],
        ]);
        DB::table('fee_groups')->insert(['id'=>10,'name'=>'Annual','is_system'=>0,'nature'=>'regular']);
        DB::table('feetype')->insert(['id'=>10,'type'=>'Tuition','code'=>'T','is_system'=>0,'nature'=>'regular']);
        DB::table('fee_session_groups')->insert(['id'=>10,'fee_groups_id'=>10,'session_id'=>21]);
        DB::table('fee_groups_feetype')->insert(['id'=>10,'fee_session_group_id'=>10,'fee_groups_id'=>10,'feetype_id'=>10,'session_id'=>21,'amount'=>'100.55','due_date'=>'2025-06-01']);
        DB::table('student_fees_master')->insert(['id'=>10,'student_session_id'=>11,'fee_session_group_id'=>10,'is_system'=>0,'amount'=>'0.00']);
        DB::table('student_fees_deposite')->insert(['id'=>10,'student_fees_master_id'=>10,'fee_groups_feetype_id'=>10,
            'amount_detail'=>json_encode((object)[1=>['source'=>'office','amount'=>'30.01','amount_discount'=>'10.06','amount_fine'=>'2.20','date'=>'2025-06-01','payment_mode'=>'Cash']])]);
    }

    private function row(int $enrollment): array
    {
        $reply = $this->getJson(self::PATH.'?pair=1')->assertOk();
        return collect($reply->json('rows'))->firstWhere('enrollment_id',$enrollment);
    }

    private function payload(array $row): array
    {
        return ['session_id'=>22,'source_session_id'=>21,'pair'=>1,'due_date'=>'2027-01-15','confirmation'=>'CARRY',
            'rows'=>[['enrollment_id'=>$row['enrollment_id'],'revision'=>$row['revision']]]];
    }

    public function test_preview_migration_gate_post_replay_source_lock_and_reversal(): void
    {
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->prepare();
        $this->getJson(self::PATH.'?pair=1')->assertOk()->assertJsonPath('migration_ready',false)->assertJsonPath('source_session.id',21);
        $before = $this->row(12);
        $this->assertSame('eligible',$before['status']);
        $this->assertSame('2025-04-01',$before['admission_date']);
        $this->assertSame('60.48',$before['balance']);
        $this->assertSame('no_source',$this->row(22)['status']);
        $this->assertSame('blocked',$this->row(33)['status']);
        $this->postJson(self::PATH,$this->payload($before))->assertStatus(503);
        $this->assertDatabaseCount('student_fees_master',1);

        (require database_path(self::MIGRATION))->up();
        $this->getJson(self::PATH.'?pair=1')->assertJsonPath('migration_ready',true)->assertJsonPath('can_write',true);
        $row=$this->row(12);
        $payload=$this->payload($row);
        $this->postJson(self::PATH,['confirmation'=>'NO']+$payload)->assertUnprocessable();
        $this->postJson(self::PATH,['source_session_id'=>20]+$payload)->assertConflict();
        $this->postJson(self::PATH,['pair'=>2]+$payload)->assertNotFound();
        DB::table('student_fees_deposite')->where('id',10)->update(['amount_detail'=>json_encode((object)[1=>['source'=>'office','amount'=>'31.01','amount_discount'=>'10.06','amount_fine'=>'2.20','date'=>'2025-06-01','payment_mode'=>'Cash']])]);
        $this->postJson(self::PATH,$payload)->assertUnprocessable();
        $this->assertDatabaseCount('fee_carry_forwards',0);
        $row=$this->row(12);
        $this->assertSame('59.48',$row['balance']);
        $payload=$this->payload($row);
        $this->postJson(self::PATH,$payload)->assertOk()->assertJsonPath('created',1)->assertJsonPath('amount','59.48');
        $this->postJson(self::PATH,$payload)->assertOk()->assertJsonPath('created',0)->assertJsonPath('already_applied',1);
        $this->assertDatabaseCount('fee_carry_forwards',1);
        $carry=DB::table('fee_carry_forwards')->first();
        $this->assertDatabaseHas('student_fees_master',['id'=>$carry->target_fee_master_id,'student_session_id'=>12,'is_system'=>1,'amount'=>'59.48']);
        $this->assertDatabaseCount('student_fees_deposite',1);
        $this->assertTrue(FeeCarryForwardService::sourceIsForwarded(11));
        $this->getJson('/api/finance/dues')->assertOk()->assertJsonPath('totals.Outstanding','59.48');
        $this->postJson('/api/academics/sessions/21/activate')->assertOk();
        $this->getJson('/api/finance/dues')->assertOk()->assertJsonPath('totals.Outstanding','0.00');
        $this->deleteJson('/api/finance/assignments/10',['_session'=>21])->assertUnprocessable();
        $assignment=$this->getJson('/api/student-information/fee-assignment/1/11?session_id=21')->assertOk();
        $this->patchJson('/api/student-information/fee-assignment/1/11',['session_id'=>21,'revision'=>$assignment->json('revision'),'fee_group_ids'=>[],'fee_discount_ids'=>[]])->assertUnprocessable();
        DB::table('fees_reminder')->insert(['reminder_type'=>'before','day'=>0,'is_active'=>1]);
        $this->getJson('/api/finance/reminders/preview?as_of=2025-06-01')->assertOk()->assertJsonPath('total',0);
        $this->getJson('/api/finance/history')->assertOk()->assertJsonCount(1,'receipts');
        $this->postJson('/api/finance/collect',['master'=>10,'line'=>10,'session'=>21,'revision'=>1,'mode'=>'Cash','amount'=>'1.00'])->assertUnprocessable();
        $this->postJson('/api/finance/receipts/10/1/void',['session'=>21,'reason'=>'Correction'])->assertUnprocessable();
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $assigned=$this->row(12);
        $this->assertSame('assigned',$assigned['status']);
        $this->assertTrue($assigned['can_reverse']);
        $reverse=['session_id'=>22,'pair'=>1,'revision'=>$assigned['reverse_revision'],'reason'=>'Reviewed carry correction','confirmation'=>'REVERSE'];
        $this->postJson(self::PATH.'/'.$carry->id.'/reverse',$reverse)->assertOk();
        $this->assertDatabaseHas('student_fees_master',['id'=>$carry->target_fee_master_id,'amount'=>'0.00']);
        $this->assertDatabaseHas('fee_carry_forwards',['id'=>$carry->id,'active_source_enrollment_id'=>null,'active_target_enrollment_id'=>null,'cancel_reason'=>'Reviewed carry correction']);
        $this->assertFalse(FeeCarryForwardService::sourceIsForwarded(11));
        $this->postJson(self::PATH.'/'.$carry->id.'/reverse',$reverse)->assertOk();
        $this->getJson('/api/finance/dues')->assertJsonPath('totals.Outstanding','0.00');
        $this->postJson('/api/academics/sessions/21/activate')->assertOk();
        $this->getJson('/api/finance/dues')->assertJsonPath('totals.Outstanding','59.48');
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();

        $fresh=$this->row(12);
        $this->assertSame('eligible',$fresh['status']);
        $this->postJson(self::PATH,['due_date'=>'2027-02-01']+$this->payload($fresh))->assertUnprocessable();
        $this->postJson(self::PATH,$this->payload($fresh))->assertOk()->assertJsonPath('created',1);
        $this->assertDatabaseCount('fee_carry_forwards',2);
        $this->assertDatabaseCount('student_fees_master',2);
        $line=DB::table('fee_groups_feetype')->where('fee_session_group_id',DB::table('student_fees_master')->where('id',$carry->target_fee_master_id)->value('fee_session_group_id'))->value('id');
        $this->postJson('/api/finance/collect',['master'=>$carry->target_fee_master_id,'line'=>$line,'session'=>22,'revision'=>0,'mode'=>'Cash','amount'=>'1.00'])->assertCreated();
        $assigned=$this->row(12);
        $this->assertFalse($assigned['can_reverse']);
        $this->postJson(self::PATH.'/'.$assigned['carry_id'].'/reverse',['revision'=>$assigned['reverse_revision']]+$reverse)->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_deposite',2);

        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson(self::PATH)->assertForbidden();
        $this->postJson(self::PATH,$payload)->assertForbidden();
    }

    public function test_pending_and_legacy_assignments_are_not_overwritten(): void
    {
        $this->prepare();
        (require database_path(self::MIGRATION))->up();
        $before=$this->row(12);
        DB::table('offline_fees_payments')->insert(['student_session_id'=>11,'student_fees_master_id'=>10,'fee_groups_feetype_id'=>10,'amount'=>'10.00','is_active'=>'0']);
        $this->assertSame('blocked',$this->row(12)['status']);
        $this->postJson(self::PATH,$this->payload($before))->assertUnprocessable();
        DB::table('offline_fees_payments')->update(['is_active'=>'2']);

        DB::table('fee_groups')->insert(['id'=>20,'name'=>'Balance Master','is_system'=>1,'nature'=>'regular']);
        DB::table('feetype')->insert(['id'=>20,'type'=>'Previous Session Balance','code'=>'Previous Session Balance','is_system'=>1,'nature'=>'regular']);
        DB::table('fee_session_groups')->insert(['id'=>20,'fee_groups_id'=>20,'session_id'=>22]);
        DB::table('fee_groups_feetype')->insert(['id'=>20,'fee_session_group_id'=>20,'fee_groups_id'=>20,'feetype_id'=>20,'session_id'=>22,'amount'=>'0.00','due_date'=>'2027-01-15']);
        DB::table('student_fees_master')->insert(['id'=>20,'student_session_id'=>12,'fee_session_group_id'=>20,'is_system'=>1,'amount'=>'50.00']);
        $row=$this->row(12);
        $this->assertSame('legacy',$row['status']);
        $this->assertFalse($row['can_reverse']);
        $this->assertTrue(FeeCarryForwardService::sourceIsForwarded(11));
        $this->postJson(self::PATH,$this->payload($row))->assertUnprocessable();
        $this->assertDatabaseHas('student_fees_master',['id'=>20,'amount'=>'50.00']);
        $this->assertDatabaseCount('fee_carry_forwards',0);
    }
}

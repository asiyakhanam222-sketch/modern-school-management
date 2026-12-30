<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FrontOfficeOperationsTest extends SchoolTestCase
{
    public function test_all_front_office_records_and_follow_up_workflows(): void
    {
        $base = '/api/front-office/';
        $this->getJson($base.'calls')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        Storage::fake('local');

        DB::table('visitors_purpose')->insert(['visitors_purpose' => 'Meeting', 'description' => '']);
        DB::table('source')->insert(['source' => 'Website', 'description' => '']);
        DB::table('reference')->insert(['reference' => 'Community', 'description' => '']);
        DB::table('complaint_type')->insert(['complaint_type' => 'Transport', 'description' => '']);

        $call = ['name' => 'Sample caller', 'contact' => '1000000000', 'date' => '2026-12-23', 'call_type' => 'Incoming', 'note' => 'Notes'];
        foreach (['abc', '123456789', '12345678901'] as $invalidPhone) {
            $this->postJson($base.'calls', array_replace($call, ['contact' => $invalidPhone]))->assertUnprocessable()->assertJsonValidationErrors('contact');
        }
        $this->postJson($base.'calls', array_replace($call, ['name' => '1234']))->assertUnprocessable()->assertJsonValidationErrors('name');
        $callId = $this->postJson($base.'calls', $call)->assertCreated()->json('id');
        $this->getJson($base.'calls/'.$callId)->assertOk()->assertJsonPath('follow_up_date', null);
        $this->postJson($base.'calls', array_replace($call, ['call_type' => 'Invalid']))->assertUnprocessable();
        $this->patchJson($base.'calls/'.$callId, ['call_type' => 'Outgoing'] + $call)->assertOk();
        $this->getJson($base.'calls?q=Sample')->assertOk()->assertJsonPath('total', 1);
        $this->deleteJson($base.'calls/'.$callId)->assertOk();

        $post = ['to_title' => 'Registrar', 'from_title' => 'Principal', 'reference_no' => 'OUT-1', 'date' => '2026-12-23'];
        $dispatch = $this->post($base.'dispatch', $post + ['attachment' => UploadedFile::fake()->create('memo.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $stored = DB::table('dispatch_receive')->where('id', $dispatch)->value('image');
        Storage::disk('local')->assertExists($stored);
        $this->getJson($base.'dispatch/'.$dispatch)->assertOk()->assertJsonPath('has_attachment', true);
        $this->getJson($base.'dispatch/'.$dispatch.'/attachment')->assertOk();
        $this->getJson($base.'receive/'.$dispatch)->assertNotFound();
        $this->patchJson($base.'receive/'.$dispatch, $post)->assertNotFound();
        $receive = $this->postJson($base.'receive', ['from_title' => 'Registrar', 'to_title' => 'Office', 'reference_no' => 'IN-1'])->assertCreated()->json('id');
        $this->getJson($base.'receive')->assertJsonPath('total', 1);
        $this->getJson($base.'dispatch')->assertJsonPath('total', 1);
        $this->post($base.'dispatch/'.$dispatch, ['_method' => 'PATCH', 'note' => 'Updated'] + $post, ['Accept' => 'application/json'])->assertOk();
        Storage::disk('local')->assertExists($stored);
        $this->deleteJson($base.'dispatch/'.$dispatch)->assertOk();
        Storage::disk('local')->assertMissing($stored);
        $this->deleteJson($base.'receive/'.$receive)->assertOk();

        $complaint = ['complaint_type' => 'Transport', 'source' => 'Website', 'name' => 'Sample parent', 'date' => '2026-12-23', 'description' => 'Late bus'];
        $complaintId = $this->postJson($base.'complaints', $complaint)->assertCreated()->json('id');
        $this->patchJson($base.'complaints/'.$complaintId, ['action_taken' => 'Investigated'] + $complaint)->assertOk();
        $this->getJson($base.'complaints/'.$complaintId)->assertJsonPath('action_taken', 'Investigated');
        $this->deleteJson($base.'complaints/'.$complaintId)->assertOk();

        $visitor = ['purpose' => 'Meeting', 'meeting_with' => 'staff', 'name' => 'Sample visitor', 'date' => '2026-12-23', 'in_time' => '09:30'];
        $this->postJson($base.'visitors', $visitor)->assertUnprocessable();
        $staffId = DB::table('staff')->value('id');
        $visitorId = $this->postJson($base.'visitors', ['staff_id' => $staffId] + $visitor)->assertCreated()->json('id');
        $this->getJson($base.'visitors/'.$visitorId)->assertJsonPath('no_of_people', 1);
        $this->patchJson($base.'visitors/'.$visitorId, ['staff_id' => $staffId, 'out_time' => '10:00'] + $visitor)->assertOk();
        $this->deleteJson($base.'visitors/'.$visitorId)->assertOk();

        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id' => 1, 'class' => 'Five']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1]);
        $this->postJson('/api/students', ['session_id' => 22, 'firstname' => 'Sample student', 'admission_no' => 'FO-01', 'class_section_id' => 1])->assertCreated();
        $enrollment = DB::table('student_session')->value('id');
        $studentVisitId = $this->postJson($base.'visitors', ['meeting_with' => 'student', 'student_session_id' => $enrollment] + $visitor)->assertCreated()->json('id');
        $this->getJson($base.'visitors/'.$studentVisitId)->assertJsonPath('student_session_id', $enrollment);
        $this->getJson($base.'visitors')->assertJsonPath('student_options.0.class', 'Five');

        $enquiry = ['name' => 'Sample family', 'contact' => '1000000001', 'date' => '2026-12-23', 'follow_up_date' => '2026-12-24', 'source' => 'Website', 'reference' => 'Community', 'class_id' => 1, 'assigned' => $staffId];
        $enquiryId = $this->postJson($base.'enquiries', $enquiry)->assertCreated()->json('id');
        $this->getJson($base.'enquiries/contact-match?contact=1000000001')->assertJsonPath('exists', true);
        $this->getJson($base.'enquiries/contact-match?contact=1000000001&except='.$enquiryId)->assertJsonPath('exists', false);
        $this->getJson($base.'enquiries?status=active&source=Website&class_id=1')->assertJsonPath('total', 1);
        $followUp = $this->postJson($base.'enquiries/'.$enquiryId.'/follow-ups', ['date' => '2026-12-24', 'next_date' => '2026-12-31', 'response' => 'Discussed admission'])->assertCreated()->json('id');
        $this->getJson($base.'enquiries/'.$enquiryId.'/follow-ups')->assertJsonPath('0.response', 'Discussed admission');
        $this->getJson($base.'enquiries/'.$enquiryId)->assertJsonPath('effective_follow_up_date', '2026-12-31');
        $this->patchJson($base.'enquiries/'.$enquiryId, ['status' => 'won'] + $enquiry)->assertOk();
        $this->getJson($base.'enquiries?status=won')->assertJsonPath('total', 1);
        $this->deleteJson($base.'enquiries/'.$enquiryId)->assertUnprocessable();
        $this->deleteJson($base.'enquiries/'.$enquiryId.'/follow-ups/'.$followUp)->assertOk();
        $this->deleteJson($base.'enquiries/'.$enquiryId)->assertOk();
    }

    public function test_filtered_exports_and_dynamic_attachment_policy(): void
    {
        $base = '/api/front-office/';
        $this->getJson($base.'calls/export/csv')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        Storage::fake('local');

        $call = ['name' => 'Export caller', 'contact' => '1000000000', 'date' => '2026-12-23', 'call_type' => 'Incoming'];
        $this->postJson($base.'calls', $call)->assertCreated();
        $this->postJson($base.'calls', array_replace($call, ['name' => 'Excluded caller']))->assertCreated();
        for ($index = 0; $index < 25; $index++) {
            $this->postJson($base.'calls', $call)->assertCreated();
        }
        $this->getJson($base.'calls?q=Export')->assertJsonPath('total', 26)->assertJsonCount(25, 'rows');
        $csv = $this->get($base.'calls/export/csv?q=Export')->assertOk()->streamedContent();
        $this->assertSame(26, substr_count($csv, 'Export caller'));
        $this->assertStringNotContainsString('Excluded caller', $csv);
        $this->get($base.'calls/export/csv?q=missing')->assertUnprocessable();
        $this->get($base.'calls/export/pdf?q=Excluded')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($base.'calls/export/xlsx?q=Excluded')->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $settings = [
            'file_extension' => 'pdf', 'file_mime' => 'application/pdf', 'file_size' => 10240,
            'image_extension' => 'jpeg', 'image_mime' => 'image/jpeg', 'image_size' => 10240,
            'confirmed' => true,
        ];
        $this->patchJson('/api/system-settings/file-types', $settings)->assertOk();
        $this->getJson($base.'dispatch')->assertOk()
            ->assertJsonPath('attachment_limits.extensions', ['pdf'])
            ->assertJsonPath('attachment_limits.max_bytes', 10240);
        $post = ['to_title' => 'Registrar', 'from_title' => 'Principal', 'reference_no' => 'POLICY-1', 'date' => '2026-12-23'];
        $headers = ['Accept' => 'application/json'];
        $this->post($base.'dispatch', $post + ['attachment' => UploadedFile::fake()->create('memo.txt', 1, 'text/plain')], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('attachment');
        $this->post($base.'dispatch', $post + ['attachment' => UploadedFile::fake()->create('oversize.pdf', 11, 'application/pdf')], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('attachment');
        $id = $this->post($base.'dispatch', $post + ['attachment' => UploadedFile::fake()->create('memo.pdf', 5, 'application/pdf')], $headers)
            ->assertCreated()->json('id');
        $stored = DB::table('dispatch_receive')->where('id', $id)->value('image');
        $this->patchJson('/api/system-settings/file-types', array_replace($settings, ['file_extension' => 'txt', 'file_mime' => 'text/plain']))->assertOk();
        $this->post($base.'dispatch/'.$id, $post + ['_method' => 'PATCH', 'attachment' => UploadedFile::fake()->create('new.pdf', 1, 'application/pdf')], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('attachment');
        $this->assertDatabaseHas('dispatch_receive', ['id' => $id, 'image' => $stored]);
        Storage::disk('local')->assertExists($stored);
        $this->get($base.'dispatch/'.$id.'/attachment')->assertOk();
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class FrontOfficeTest extends SchoolTestCase
{
    public function test_front_office_setup_crud_and_history_protection(): void
    {
        $this->getJson('/api/front-office/purpose')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());

        $resources = [
            'purpose' => ['visitors_purpose', 'Meeting'],
            'complaint-types' => ['complaint_type', 'Transport'],
            'sources' => ['source', 'School website'],
            'references' => ['reference', 'Community'],
        ];

        foreach ($resources as $key => [$column, $label]) {
            $url = '/api/front-office/'.$key;
            $data = [$column => $label];

            $id = $this->postJson($url, $data)->assertCreated()->json('id');
            $this->getJson($url)->assertOk()
                ->assertJsonPath('rows.0.'.$column, $label)
                ->assertJsonPath('rows.0.description', '');
            $csv = $this->get($url.'/export/csv?q='.urlencode($label))->assertOk()->streamedContent();
            $this->assertStringContainsString($label, $csv);
            $this->postJson($url, $data)->assertUnprocessable();
            $this->patchJson($url.'/'.$id, ['description' => 'Updated'] + $data)->assertOk();
            $this->getJson($url)->assertJsonPath('rows.0.description', 'Updated');
            $this->deleteJson($url.'/'.$id)->assertOk();
            $this->getJson($url)->assertJsonCount(0, 'rows');
        }

        $id = $this->postJson('/api/front-office/purpose', ['visitors_purpose' => 'Office meeting'])
            ->assertCreated()->json('id');
        DB::table('visitors_book')->insert(['purpose' => 'Office meeting']);
        $this->patchJson('/api/front-office/purpose/'.$id, ['visitors_purpose' => 'Renamed'])
            ->assertUnprocessable();
        $this->deleteJson('/api/front-office/purpose/'.$id)->assertUnprocessable();
        $this->patchJson('/api/front-office/purpose/'.$id, [
            'visitors_purpose' => 'Office meeting',
            'description' => 'Updated description',
        ])->assertOk();
        $this->assertDatabaseHas('visitors_purpose', [
            'id' => $id,
            'visitors_purpose' => 'Office meeting',
            'description' => 'Updated description',
        ]);
    }
}

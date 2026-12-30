<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\FeeReminderDeliveryProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class SmsSettingController extends Controller
{
    private const SECRET_FIELDS = ['password', 'authkey', 'api_id'];

    private const EGYPT_URLS = ['https://smssmartegypt.com/sms/api/?', 'https://smssmartegypt.com/sms/api/InterAPI?'];

    // Order and labels follow the original Smart School settings.
    private const PROVIDERS = [
        'clickatell' => ['Clickatell', ['username' => 'Username', 'password' => 'Password', 'api_id' => 'API key']],
        'twilio' => ['Twilio', ['api_id' => 'Account SID', 'password' => 'Authentication token', 'contact' => 'Registered phone number']],
        'msg_nineone' => ['MSG91', ['authkey' => 'Auth key', 'senderid' => 'Sender ID']],
        'text_local' => ['Textlocal', ['username' => 'Username', 'password' => 'Password', 'senderid' => 'Sender ID']],
        'smscountry' => ['SMS Country', ['username' => 'Username', 'authkey' => 'Auth key', 'api_id' => 'Authentication token', 'senderid' => 'Sender ID', 'password' => 'Password']],
        'bulk_sms' => ['Bulk SMS', ['username' => 'Username', 'password' => 'Password']],
        'mobireach' => ['MobiReach', ['authkey' => 'Auth key', 'senderid' => 'Sender ID', 'api_id' => 'Route ID']],
        'nexmo' => ['Nexmo / Vonage', ['api_id' => 'API key', 'authkey' => 'API secret', 'senderid' => 'Registered from number']],
        'africastalking' => ["Africa's Talking", ['username' => 'Username', 'api_id' => 'API key', 'senderid' => 'Short code']],
        'smseg' => ['SMS Egypt', ['username' => 'Username', 'password' => 'Password', 'senderid' => 'Sender ID', 'url' => 'Type']],
        'smsgatewayhub' => ['SMS Gateway Hub', ['authkey' => 'Auth key', 'senderid' => 'Sender ID', 'api_id' => 'Entity ID']],
        'custom' => ['Custom SMS Gateway', ['name' => 'Gateway name']],
    ];

    public function __construct(
        private AcademicContext $context,
        private FeeReminderDeliveryProvider $delivery,
    ) {}

    private function can(string $action): bool
    {
        return $this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has('sms_setting.'.$action);
    }

    private function authorizeEdit(): void
    {
        abort_unless($this->can('view') && $this->can('edit'), 403);
    }

    private function secretFields(string $type): array
    {
        // Route IDs and entity IDs are non-secret; account identifiers and tokens are protected.
        return array_values(array_filter(self::SECRET_FIELDS, fn ($field) => ! ($field === 'api_id' && in_array($type, ['mobireach', 'smsgatewayhub'], true))));
    }

    private function values(?object $row, string $type): array
    {
        $values = [];
        foreach (self::PROVIDERS[$type][1] as $field => $label) {
            $values[$field] = (string) ($row?->{$field} ?? '');
        }
        if (! empty($row?->encrypted_credentials)) {
            $decrypted = json_decode(Crypt::decryptString($row->encrypted_credentials), true, 512, JSON_THROW_ON_ERROR);
            foreach ($this->secretFields($type) as $field) {
                if (array_key_exists($field, $values) && array_key_exists($field, $decrypted)) {
                    $values[$field] = (string) $decrypted[$field];
                }
            }
        }

        return $values;
    }

    private function revision(?object $row): string
    {
        return hash_hmac('sha256', json_encode($row, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function simulation(): bool
    {
        return app()->environment(['local', 'testing']) && filter_var(config('communicate.simulation'), FILTER_VALIDATE_BOOLEAN);
    }

    public function index(): JsonResponse
    {
        abort_unless($this->can('view'), 403);
        $secureStorage = Schema::hasColumn('sms_config', 'encrypted_credentials');
        $stored = DB::table('sms_config')->orderBy('id')->get()->groupBy('type');
        $providers = [];
        foreach (self::PROVIDERS as $type => [$label, $fields]) {
            $matches = $stored->get($type, collect());
            $row = $matches->first();
            $values = $this->values($row, $type);
            $secrets = $this->secretFields($type);
            $fieldList = [];
            foreach ($fields as $name => $title) {
                $secret = in_array($name, $secrets, true);
                $fieldList[] = [
                    'name' => $name,
                    'label' => $title,
                    'secret' => $secret,
                    'required' => ! ($type === 'africastalking' && $name === 'senderid'),
                    'configured' => trim($values[$name]) !== '',
                    'value' => $secret ? '' : $values[$name],
                    'options' => $name === 'url' ? [
                        ['value' => self::EGYPT_URLS[0], 'label' => 'Local SMS'],
                        ['value' => self::EGYPT_URLS[1], 'label' => 'International SMS'],
                    ] : [],
                ];
            }
            $providers[] = [
                'type' => $type, 'label' => $label,
                'configured' => $row !== null,
                'active' => $row?->is_active === 'enabled',
                'revision' => $this->revision($row),
                'duplicate' => $matches->count() > 1,
                'fields' => $fieldList,
            ];
        }
        $gateway = $this->delivery->channels()['sms'];
        $liveReady = ! $this->simulation() && (bool) config('communicate.enabled') && $gateway['ready'];

        return response()->json([
            'providers' => $providers,
            'can_edit' => $this->can('edit') && $secureStorage,
            'secure_storage_ready' => $secureStorage,
            'simulation' => $this->simulation(),
            'live_ready' => $liveReady,
            'gateway_reason' => $gateway['reason'],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        abort_unless(Schema::hasColumn('sms_config', 'encrypted_credentials'), 503, 'Secure SMS storage migration is required.');
        $data = $request->validate([
            'confirmed' => 'accepted',
            'type' => 'required|string|in:'.implode(',', array_keys(self::PROVIDERS)),
            'revision' => 'required|string|size:64',
            'status' => 'required|in:enabled,disabled',
            'values' => 'required|array',
            'values.*' => 'nullable|string|max:150',
        ]);
        $type = $data['type'];
        $fields = self::PROVIDERS[$type][1];
        if (array_diff(array_keys($data['values']), array_keys($fields))) {
            throw ValidationException::withMessages(['values' => 'Unknown fields for this SMS gateway.']);
        }
        DB::transaction(function () use ($data, $type, $fields) {
            $this->context->lock();
            $matches = DB::table('sms_config')->where('type', $type)->lockForUpdate()->get();
            abort_if($matches->count() > 1, 409, 'Duplicate legacy settings require administrator review.');
            $row = $matches->first();
            abort_unless(hash_equals($this->revision($row), $data['revision']), 409, 'SMS settings changed. Reload before saving.');
            $values = $this->values($row, $type);
            $secrets = $this->secretFields($type);
            $encrypted = [];
            $updates = ['type' => $type, 'is_active' => $data['status'], 'updated_at' => now()];
            foreach ($fields as $field => $label) {
                $incoming = $data['values'][$field] ?? null;
                $secret = in_array($field, $secrets, true);
                if (array_key_exists($field, $data['values']) && (! $secret || trim((string) $incoming) !== '')) {
                    $values[$field] = trim((string) $incoming);
                }
                $optional = $type === 'africastalking' && $field === 'senderid';
                if (! $optional && $values[$field] === '') {
                    throw ValidationException::withMessages(['values.'.$field => $label.' is required.']);
                }
                if ($field === 'url' && ! in_array($values[$field], self::EGYPT_URLS, true)) {
                    throw ValidationException::withMessages(['values.url' => 'Select a supported SMS Egypt type.']);
                }
                if ($type === 'twilio' && $field === 'contact' && ! preg_match('/^\+[1-9]\d{7,14}$/D', $values[$field])) {
                    throw ValidationException::withMessages(['values.contact' => 'Enter an international phone number (E.164).']);
                }
                if ($secret) {
                    $encrypted[$field] = $values[$field];
                    $updates[$field] = ''; // No new plaintext credentials in legacy columns.
                } else {
                    $length = in_array($field, ['username', 'url'], true) ? 150 : 100;
                    if (mb_strlen($values[$field]) > $length) {
                        throw ValidationException::withMessages(['values.'.$field => $label.' is too long.']);
                    }
                    $updates[$field] = $values[$field];
                }
            }
            $updates['encrypted_credentials'] = Crypt::encryptString(json_encode($encrypted, JSON_THROW_ON_ERROR));
            if ($row) {
                DB::table('sms_config')->where('id', $row->id)->update($updates);
                $id = $row->id;
            } else {
                $id = DB::table('sms_config')->insertGetId($updates + [
                    'name' => '', 'api_id' => '', 'authkey' => '', 'senderid' => '', 'created_at' => now(),
                ]);
            }
            if ($data['status'] === 'enabled') {
                DB::table('sms_config')->where('id', '!=', $id)->where('is_active', 'enabled')
                    ->update(['is_active' => 'disabled', 'updated_at' => now()]);
            }
            DB::table('logs')->insert([
                'action' => $row ? 'update' : 'create',
                'message' => 'System Settings / SMS Setting',
                'record_id' => (string) $id,
                'user_id' => request()->user()->staff_id,
                'ip_address' => request()->ip(),
                'created_at' => today(),
            ]);
        });

        return response()->json(['message' => 'SMS gateway preferences saved securely. No SMS sent.']);
    }

    public function test(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate([
            'confirmed' => 'accepted',
            'mobile' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/D'],
        ]);
        if ($this->simulation()) {
            return response()->json(['message' => 'Local SMS test passed. No real message sent.', 'status' => 'simulated']);
        }
        abort_unless((bool) config('communicate.enabled') && $this->delivery->channels()['sms']['ready'], 503, 'Live school SMS gateway is not configured or dispatch is disabled.');
        $result = $this->delivery->deliver('sms', $data['mobile'], 'Smart School', 'SMS test message.');
        abort_unless($result['status'] === 'accepted', 502, 'Provider did not confirm acceptance. Check the provider before retrying.');

        return response()->json(['message' => 'School SMS gateway accepted the test. Mobile delivery is not confirmed.', 'status' => 'accepted']);
    }
}

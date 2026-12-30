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

class EmailSettingController extends Controller
{
    private const ENGINES = [
        'sendmail' => 'SendMail',
        'smtp' => 'SMTP',
        'aws_ses' => 'AWS SES',
    ];

    private const SECRETS = ['smtp_password', 'api_key', 'api_secret'];

    private const FIELDS = [
        'smtp' => ['smtp_email', 'smtp_username', 'smtp_password', 'smtp_server', 'smtp_port', 'ssl_tls', 'smtp_auth'],
        'aws_ses' => ['smtp_username', 'api_key', 'api_secret', 'region'],
        'sendmail' => [],
    ];

    public function __construct(
        private AcademicContext $context,
        private FeeReminderDeliveryProvider $delivery,
    ) {}

    private function can(string $action): bool
    {
        return $this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has('email_setting.'.$action);
    }

    private function authorizeEdit(): void
    {
        abort_unless($this->can('view') && $this->can('edit'), 403);
    }

    private function revision(?object $row): string
    {
        return hash_hmac('sha256', json_encode($row, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function credentials(?object $row): array
    {
        if (! empty($row?->encrypted_credentials)) {
            return json_decode(Crypt::decryptString($row->encrypted_credentials), true, 512, JSON_THROW_ON_ERROR);
        }

        return collect(self::SECRETS)->mapWithKeys(fn ($key) => [$key => (string) ($row?->{$key} ?? '')])->all();
    }

    private function simulation(): bool
    {
        return app()->environment(['local', 'testing']) && filter_var(config('communicate.simulation'), FILTER_VALIDATE_BOOLEAN);
    }

    public function index(): JsonResponse
    {
        abort_unless($this->can('view'), 403);
        $rows = DB::table('email_config')->orderBy('id')->limit(2)->get();
        $row = $rows->first();
        $engine = array_key_exists($row?->email_type ?? '', self::ENGINES) ? $row->email_type : 'sendmail';
        $storage = Schema::hasColumn('email_config', 'encrypted_credentials');
        $values = [];
        foreach (self::FIELDS[$engine] as $field) {
            $values[$field] = in_array($field, self::SECRETS, true) ? '' : (string) ($row?->{$field} ?? '');
        }
        $credentials = $this->credentials($row);
        $configured = collect(self::SECRETS)->mapWithKeys(fn ($key) => [$key => ! empty($credentials[$key])])->all();
        $channel = $this->delivery->channels()['email'];

        return response()->json([
            'engines' => self::ENGINES,
            'engine' => $engine,
            'configured' => $row !== null,
            'values' => $values,
            'secrets_configured' => $configured,
            'revision' => $this->revision($row),
            'can_edit' => $this->can('edit') && $storage && $rows->count() < 2,
            'secure_storage_ready' => $storage,
            'duplicate' => $rows->count() > 1,
            'simulation' => $this->simulation(),
            'live_ready' => ! $this->simulation() && (bool) config('communicate.enabled') && $channel['ready'],
            'gateway_reason' => $channel['reason'],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        abort_unless(Schema::hasColumn('email_config', 'encrypted_credentials'), 503, 'Secure email storage migration is required.');
        $data = $request->validate([
            'confirmed' => 'accepted',
            'engine' => 'required|in:sendmail,smtp,aws_ses',
            'revision' => 'required|string|size:64',
            'values' => 'present|array',
            'values.*' => 'nullable|string|max:255',
        ]);
        $engine = $data['engine'];
        if (array_diff(array_keys($data['values']), self::FIELDS[$engine])) {
            throw ValidationException::withMessages(['values' => 'Unknown fields for this email engine.']);
        }
        DB::transaction(function () use ($data, $engine) {
            $this->context->lock();
            $rows = DB::table('email_config')->lockForUpdate()->get();
            abort_if($rows->count() > 1, 409, 'Duplicate legacy settings require administrator review.');
            $row = $rows->first();
            abort_unless(hash_equals($this->revision($row), $data['revision']), 409, 'Email settings changed. Reload before saving.');
            $same = $row?->email_type === $engine;
            $storedSecrets = $same ? $this->credentials($row) : [];
            $values = [];
            foreach (self::FIELDS[$engine] as $field) {
                $incoming = trim((string) ($data['values'][$field] ?? ''));
                $values[$field] = in_array($field, self::SECRETS, true) && $incoming === ''
                    ? (string) ($storedSecrets[$field] ?? '') : $incoming;
            }

            $rules = match ($engine) {
                'smtp' => [
                    'smtp_email' => 'required|email:rfc|max:255',
                    'smtp_username' => 'required_if:smtp_auth,true|nullable|string|max:100',
                    'smtp_password' => 'required_if:smtp_auth,true|nullable|string|max:255',
                    'smtp_server' => ['required', 'string', 'max:100', 'regex:/^[a-zA-Z0-9.-]+$/D'],
                    'smtp_port' => 'required|integer|min:1|max:65535',
                    'ssl_tls' => 'nullable|in:ssl,tls',
                    'smtp_auth' => 'required|in:true,false',
                ],
                'aws_ses' => [
                    'smtp_username' => 'required|email:rfc|max:100',
                    'api_key' => 'required|string|max:255',
                    'api_secret' => 'required|string|max:255',
                    'region' => ['required', 'string', 'max:100', 'regex:/^[a-z]{2}(-[a-z0-9]+)+-\d+$/D'],
                ],
                default => [],
            };
            validator($values, $rules)->validate();
            $updates = array_fill_keys(array_unique(array_merge(...array_values(self::FIELDS))), null);
            $updates['smtp_auth'] = 'false';
            $secrets = [];
            foreach ($values as $field => $value) {
                if (in_array($field, self::SECRETS, true)) {
                    $secrets[$field] = $value;
                } else {
                    $updates[$field] = $value;
                }
            }
            $updates['email_type'] = $engine;
            $updates['is_active'] = 'yes';
            $updates['encrypted_credentials'] = Crypt::encryptString(json_encode($secrets, JSON_THROW_ON_ERROR));
            $updates['updated_at'] = now();
            if ($row) {
                DB::table('email_config')->where('id', $row->id)->update($updates);
                $id = $row->id;
            } else {
                $id = DB::table('email_config')->insertGetId($updates + ['created_at' => now()]);
            }
            DB::table('logs')->insert([
                'action' => $row ? 'update' : 'create',
                'message' => 'System Settings / Email Setting',
                'record_id' => (string) $id,
                'user_id' => request()->user()->staff_id,
                'ip_address' => request()->ip(),
                'created_at' => today(),
            ]);
        });

        return response()->json(['message' => 'Email preferences saved securely. No email sent.']);
    }

    public function test(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate(['confirmed' => 'accepted', 'email' => 'required|email:rfc|max:255']);
        if ($this->simulation()) {
            return response()->json(['message' => 'Local email test passed. No real email sent.', 'status' => 'simulated']);
        }
        abort_unless((bool) config('communicate.enabled') && $this->delivery->channels()['email']['ready'], 503, 'Live school email is not configured or dispatch is disabled.');
        $result = $this->delivery->deliver('email', $data['email'], 'Smart School email test', 'Test message from Smart School.');
        abort_unless($result['status'] === 'accepted', 502, 'Provider did not confirm acceptance. Check the provider before retrying.');

        return response()->json(['message' => 'School SMTP accepted the test. Inbox delivery is not confirmed.', 'status' => 'accepted']);
    }
}

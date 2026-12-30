<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PaymentMethodController extends Controller
{
    // Each field maps to the original payment_settings column.
    private const GATEWAYS = [
        'paypal' => ['PayPal', ['api_username' => 'Username', 'api_password' => 'Password', 'api_signature' => 'Signature']],
        'stripe' => ['Stripe', ['api_secret_key' => 'Secret key', 'api_publishable_key' => 'Publishable key']],
        'payu' => ['PayU', ['api_secret_key' => 'Key', 'salt' => 'Salt']],
        'ccavenue' => ['CCAvenue', ['api_secret_key' => 'Merchant ID', 'salt' => 'Working key', 'api_publishable_key' => 'Access code']],
        'instamojo' => ['Instamojo', ['api_secret_key' => 'Private API key', 'api_publishable_key' => 'Private auth token', 'salt' => 'Private salt']],
        'paystack' => ['Paystack', ['api_secret_key' => 'Secret key']],
        'razorpay' => ['Razorpay', ['api_publishable_key' => 'Key ID', 'api_secret_key' => 'Secret key']],
        'paytm' => ['Paytm', ['api_publishable_key' => 'Merchant ID', 'api_secret_key' => 'Merchant key', 'paytm_website' => 'Website', 'paytm_industrytype' => 'Industry type']],
        'midtrans' => ['Midtrans', ['api_secret_key' => 'Server key']],
        'pesapal' => ['Pesapal', ['api_publishable_key' => 'Consumer key', 'api_secret_key' => 'Consumer secret']],
        'flutterwave' => ['Flutterwave', ['api_publishable_key' => 'Public key', 'api_secret_key' => 'Secret key']],
        'ipayafrica' => ['iPay Africa', ['api_publishable_key' => 'Vendor ID', 'api_secret_key' => 'Hash key']],
        'jazzcash' => ['JazzCash', ['api_secret_key' => 'Merchant ID', 'api_password' => 'Password']],
        'billplz' => ['Billplz', ['api_secret_key' => 'API key', 'api_email' => 'Customer service email']],
        'sslcommerz' => ['SSLCommerz', ['api_publishable_key' => 'Store ID', 'api_password' => 'Store password']],
        'walkingm' => ['Walking M', ['api_publishable_key' => 'Client ID', 'api_secret_key' => 'Client secret']],
        'mollie' => ['Mollie', ['api_publishable_key' => 'API key']],
        'cashfree' => ['Cashfree', ['api_publishable_key' => 'App ID', 'api_secret_key' => 'Secret key']],
        'payfast' => ['PayFast', ['api_publishable_key' => 'Merchant ID', 'api_secret_key' => 'Merchant key', 'salt' => 'Security passphrase']],
        'toyyibpay' => ['ToyyibPay', ['api_secret_key' => 'Secret key', 'api_signature' => 'Category code']],
        'twocheckout' => ['2Checkout', ['api_publishable_key' => 'Merchant code', 'api_secret_key' => 'Secret key']],
        'skrill' => ['Skrill', ['api_email' => 'Merchant account email', 'salt' => 'Merchant secret salt']],
        'payhere' => ['PayHere', ['api_publishable_key' => 'Merchant ID', 'api_secret_key' => 'Merchant secret']],
        'onepay' => ['OnePay', ['api_publishable_key' => 'Merchant ID', 'salt' => 'Access code', 'api_signature' => 'Hash key']],
        'dpopay' => ['DPO Pay', ['api_secret_key' => 'Company token']],
        'momopay' => ['MoMo Pay', ['api_secret_key' => 'Subscription key', 'api_publishable_key' => 'API key', 'api_username' => 'User ID']],
        'kowri' => ['Kowri', ['api_publishable_key' => 'App ID', 'api_username' => 'App reference', 'api_secret_key' => 'Secret']],
    ];

    private const SECRETS = ['api_username', 'api_password', 'api_signature', 'api_secret_key', 'api_publishable_key', 'salt', 'api_email'];

    public function __construct(private AcademicContext $context) {}

    private function can(string $action): bool
    {
        return $this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has('payment_methods.'.$action);
    }

    private function authorizeEdit(): void
    {
        abort_unless($this->can('view') && $this->can('edit'), 403);
        abort_unless(Schema::hasColumn('payment_settings', 'encrypted_credentials'), 503, 'Secure payment storage migration is required.');
    }

    private function revision(mixed $value): string
    {
        return hash_hmac('sha256', json_encode($value, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function values(?object $row, string $type): array
    {
        $encrypted = ! empty($row?->encrypted_credentials)
            ? json_decode(Crypt::decryptString($row->encrypted_credentials), true, 512, JSON_THROW_ON_ERROR)
            : [];
        $values = [];
        foreach (self::GATEWAYS[$type][1] as $field => $label) {
            $values[$field] = (string) ($encrypted[$field] ?? $row?->{$field} ?? '');
        }

        return $values;
    }

    public function index(): JsonResponse
    {
        abort_unless($this->can('view'), 403);
        $rows = DB::table('payment_settings')->orderBy('id')->get();
        $grouped = $rows->groupBy('payment_type');
        $providers = [];
        foreach (self::GATEWAYS as $type => [$label, $fields]) {
            $matches = $grouped->get($type, collect());
            $row = $matches->first();
            $values = $this->values($row, $type);
            $fieldList = [];
            foreach ($fields as $field => $title) {
                $secret = in_array($field, self::SECRETS, true);
                $fieldList[] = [
                    'name' => $field,
                    'label' => $title,
                    'secret' => $secret,
                    'required' => true,
                    'configured' => $values[$field] !== '',
                    'value' => $secret ? '' : $values[$field],
                    'options' => [],
                ];
            }
            $providers[] = [
                'type' => $type,
                'label' => $label,
                'configured' => $row !== null,
                'complete' => $row !== null && ! in_array('', $values, true),
                'active' => $row?->is_active === 'yes',
                'revision' => $this->revision($row),
                'duplicate' => $matches->count() > 1,
                'charge_type' => in_array($row?->charge_type, ['percentage', 'fix'], true) ? $row->charge_type : 'none',
                'charge_value' => (string) ($row?->charge_value ?? ''),
                'fields' => $fieldList,
            ];
        }
        $storage = Schema::hasColumn('payment_settings', 'encrypted_credentials');

        return response()->json([
            'providers' => $providers,
            'revision' => $this->revision($rows->all()),
            'can_edit' => $this->can('edit') && $storage,
            'secure_storage_ready' => $storage,
            'active_conflict' => $rows->where('is_active', 'yes')->count() > 1
                || $rows->where('is_active', 'yes')->contains(fn ($row) => ! array_key_exists($row->payment_type, self::GATEWAYS)),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate([
            'confirmed' => 'accepted',
            'type' => 'required|in:'.implode(',', array_keys(self::GATEWAYS)),
            'revision' => 'required|string|size:64',
            'values' => 'required|array',
            'values.*' => 'nullable|string|max:255',
            'charge_type' => 'required|in:none,percentage,fix',
            'charge_value' => ['nullable', 'required_unless:charge_type,none', 'regex:/^\d{1,9}(\.\d{1,2})?$/D'],
        ]);
        if ($data['charge_type'] === 'percentage' && (float) ($data['charge_value'] ?? 0) > 100) {
            throw ValidationException::withMessages(['charge_value' => 'Percentage must not exceed 100.']);
        }
        $type = $data['type'];
        $fields = self::GATEWAYS[$type][1];
        if (array_diff(array_keys($data['values']), array_keys($fields))) {
            throw ValidationException::withMessages(['values' => 'Unknown fields for this payment gateway.']);
        }

        DB::transaction(function () use ($data, $type, $fields) {
            $this->context->lock();
            $matches = DB::table('payment_settings')->where('payment_type', $type)->lockForUpdate()->get();
            abort_if($matches->count() > 1, 409, 'Duplicate legacy records require administrator review.');
            $row = $matches->first();
            abort_unless(hash_equals($this->revision($row), $data['revision']), 409, 'Payment settings changed. Reload before saving.');
            $values = $this->values($row, $type);
            $encrypted = [];
            $updates = [
                'payment_type' => $type,
                'charge_type' => $data['charge_type'],
                'charge_value' => $data['charge_type'] === 'none' ? null : $data['charge_value'],
                'updated_at' => now(),
            ];
            foreach ($fields as $field => $label) {
                $secret = in_array($field, self::SECRETS, true);
                $incoming = trim((string) ($data['values'][$field] ?? ''));
                if (array_key_exists($field, $data['values']) && (! $secret || $incoming !== '')) {
                    $values[$field] = $incoming;
                }
                if ($values[$field] === '') {
                    throw ValidationException::withMessages(['values.'.$field => $label.' is required.']);
                }
                if ($field === 'api_email' && ! filter_var($values[$field], FILTER_VALIDATE_EMAIL)) {
                    throw ValidationException::withMessages(['values.'.$field => 'Enter a valid email address.']);
                }
                if ($secret) {
                    $encrypted[$field] = $values[$field];
                    $updates[$field] = '';
                } else {
                    $updates[$field] = $values[$field];
                }
            }
            $updates['encrypted_credentials'] = Crypt::encryptString(json_encode($encrypted, JSON_THROW_ON_ERROR));
            if ($row) {
                DB::table('payment_settings')->where('id', $row->id)->update($updates);
                $id = $row->id;
            } else {
                $id = DB::table('payment_settings')->insertGetId($updates + [
                    'api_secret_key' => '', 'salt' => '', 'api_publishable_key' => '', 'paypal_demo' => 'TRUE',
                    'account_no' => '', 'gateway_mode' => 0, 'paytm_website' => '', 'paytm_industrytype' => '',
                    'is_active' => 'no', 'created_at' => now(),
                ]);
            }
            $this->audit($row ? 'update' : 'create', $id);
        });

        return response()->json(['message' => 'Payment gateway preferences saved securely. No payment initiated.']);
    }

    public function select(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate([
            'confirmed' => 'accepted',
            'type' => 'required|in:none,'.implode(',', array_keys(self::GATEWAYS)),
            'revision' => 'required|string|size:64',
        ]);
        DB::transaction(function () use ($data) {
            $this->context->lock();
            $rows = DB::table('payment_settings')->orderBy('id')->lockForUpdate()->get();
            abort_unless(hash_equals($this->revision($rows->all()), $data['revision']), 409, 'Payment settings changed. Reload before selecting.');
            abort_if($rows->where('is_active', 'yes')->contains(fn ($row) => ! array_key_exists($row->payment_type, self::GATEWAYS)), 409, 'Unknown active legacy gateway requires administrator review.');
            $type = $data['type'];
            $selected = null;
            if ($type !== 'none') {
                $matches = $rows->where('payment_type', $type);
                $selected = $matches->first();
                abort_if($matches->count() > 1, 409, 'Duplicate legacy records require administrator review.');
                if (! $selected || in_array('', $this->values($selected, $type), true)) {
                    throw ValidationException::withMessages(['type' => 'Save complete gateway details first.']);
                }
            }
            DB::table('payment_settings')->whereIn('payment_type', array_keys(self::GATEWAYS))->where('is_active', 'yes')
                ->update(['is_active' => 'no', 'updated_at' => now()]);
            if ($selected) {
                DB::table('payment_settings')->where('id', $selected->id)->update(['is_active' => 'yes', 'updated_at' => now()]);
            }
            $this->audit('update', $selected?->id ?? 0);
        });

        return response()->json(['message' => 'Legacy payment preference updated. Live checkout remains disabled until integration is verified.']);
    }

    private function audit(string $action, int $id): void
    {
        DB::table('logs')->insert([
            'action' => $action,
            'message' => 'System Settings / Payment Methods',
            'record_id' => (string) $id,
            'user_id' => request()->user()->staff_id,
            'ip_address' => request()->ip(),
            'created_at' => today(),
        ]);
    }
}

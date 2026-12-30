<?php

namespace App\Console\Commands;

use App\Http\Controllers\PasswordController;
use App\Models\User;
use App\Services\SchoolAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class FirstAdmin extends Command
{
    protected $signature = 'school:create-admin';

    protected $aliases = ['school:first-admin'];

    protected $description = 'Provision the first linked Super Admin interactively';

    private function available(bool $lock = false): bool
    {
        $role = DB::table('roles')->where('id', SchoolAccess::SUPER_ADMIN_ID)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! SchoolAccess::isSuperAdminRole($role)) {
            $this->error('Role 7 must be the original Super Admin system role. No changes made.');

            return false;
        }
        if (DB::table('staff_roles')->where('role_id', $role->id)->exists()) {
            $this->error('A Super Admin assignment already exists. No account was changed.');

            return false;
        }

        return true;
    }

    public function handle(SchoolAccess $access): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Run this command in an interactive terminal.');

            return self::FAILURE;
        }
        $db = DB::connection();
        $isolated = app()->environment('testing') && $db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:';
        if (! $isolated && ($db->getDriverName() !== 'mysql' || $db->getDatabaseName() !== 'smart_school_modern'
            || $db->selectOne('SELECT DATABASE() AS db_name')->db_name !== 'smart_school_modern')) {
            $this->error('Expected the smart_school_modern MySQL database. No changes made.');

            return self::FAILURE;
        }
        if (! $this->available()) {
            return self::FAILURE;
        }

        $this->info('Creating the first Super Admin in '.$db->getDatabaseName());
        $fields = [
            'name' => trim((string) $this->ask('Name')),
            'email' => strtolower(trim((string) $this->ask('Email'))),
            'dob' => $this->ask('Date of birth (YYYY-MM-DD, required by staff schema)'),
            'password' => $this->secret('Password (12–72 bytes)', false),
            'password_confirmation' => $this->secret('Confirm password', false),
        ];
        $check = Validator::make($fields, ['name' => 'required|string|max:100', 'email' => 'required|email|max:200|unique:users,email|unique:staff,email', 'dob' => 'required|date_format:Y-m-d|before:today', 'password' => PasswordController::RULE]);
        if ($check->fails()) {
            foreach ($check->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }
        $hash = Hash::make($fields['password']);
        unset($fields['password'], $fields['password_confirmation']);
        $created = DB::transaction(function () use ($fields, $hash, $access): bool {
            // Serialize first-admin attempts and recheck after interactive input.
            if (! $this->available(true)) {
                return false;
            }
            foreach (['users', 'staff'] as $table) {
                if (DB::table($table)->whereRaw('LOWER(email) = ?', [$fields['email']])->exists()) {
                    $this->error('This email is already in use. No account was changed.');

                    return false;
                }
            }
            DB::table('roles')->where('id', SchoolAccess::SUPER_ADMIN_ID)->update(['is_active' => 1]);
            // Legacy staff.password is required but is not a login credential.
            $empty = array_fill_keys(explode(' ', 'qualification work_exp surname father_name mother_name contact_no emergency_contact_no marital_status local_address permanent_address note image password gender account_title bank_account_no bank_name ifsc_code bank_branch payscale epf_no contract_type shift location facebook twitter linkedin instagram resume joining_letter resignation_letter other_document_name other_document_file verification_code'), '');
            $id = DB::table('staff')->insertGetId($empty + ['name' => $fields['name'], 'email' => $fields['email'], 'employee_id' => 'ADM-'.bin2hex(random_bytes(6)), 'lang_id' => 4, 'dob' => $fields['dob'], 'user_id' => 0, 'is_active' => 1]);
            DB::table('staff_roles')->insert(['staff_id' => $id, 'role_id' => SchoolAccess::SUPER_ADMIN_ID, 'is_active' => 1]);
            $user = new User;
            $user->staff_id = $id;
            $user->name = $fields['name'];
            $user->email = $fields['email'];
            $user->password = $hash;
            $user->saveOrFail();

            $context = $access->context($user->fresh());
            if (($context['permissions'] ?? []) !== ['*'] || $context['portal'] !== 'staff') {
                throw new \RuntimeException('Super Admin access verification failed. Creation rolled back.');
            }

            return true;
        });
        if (! $created) {
            return self::FAILURE;
        }
        $this->info('Super Admin created. Sign in using Staff, teacher or administrator and your email address.');

        return self::SUCCESS;
    }
}

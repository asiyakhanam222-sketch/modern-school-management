<?php

namespace App\Console\Commands;

use App\Http\Controllers\PasswordController;
use App\Models\User;
use App\Services\SchoolAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class LinkAccount extends Command
{
    protected $signature = 'school:link-account {portal : staff, student or parent} {id : staff.id or portal_users.id}';

    protected $description = 'Provision a new Laravel identity for an existing active school record';

    public function handle(SchoolAccess $access): int
    {
        $portal = $this->argument('portal');
        $id = $this->argument('id');
        if (! $this->input->isInteractive() || ! ctype_digit((string) $id) || ! in_array($portal, ['staff', 'student', 'parent'], true) || (! app()->environment('testing') && DB::connection()->getDatabaseName() !== 'smart_school_modern')) {
            return self::FAILURE;
        }
        $staff = $portal === 'staff';
        $key = $staff ? 'staff_id' : 'portal_user_id';
        $user = new User;
        $user->$key = (int) $id;
        $info = $access->context($user);
        if (! $info || $info['portal'] !== $portal || in_array('*', $info['permissions'], true) || User::where($key, $id)->exists()) {
            $this->error('Requires an unlinked, active, non-super account with matching portal and role.');

            return self::FAILURE;
        }
        $source = $staff ? DB::table('staff')->find($id) : null;
        $fields = ['name' => trim((string) ($source?->name ?? $this->ask('Display name'))), 'email' => strtolower(trim((string) ($source?->email ?? $this->ask('Verified recovery email')))), 'password' => $this->secret('New password', false), 'password_confirmation' => $this->secret('Confirm password', false)];
        $check = Validator::make($fields, ['name' => 'required|string|max:100', 'email' => 'required|email|max:200|unique:users,email', 'password' => PasswordController::RULE]);
        if ($check->fails()) {
            foreach ($check->errors()->all() as $error) {
                $this->error($error);
            }

return self::FAILURE;
        }
        if (! $this->confirm("Link this verified $portal account #$id?")) {
            return self::FAILURE;
        }
        $user->name = $fields['name'];
        $user->email = $fields['email'];
        $user->password = Hash::make($fields['password']);
        $user->save();
        $this->info('Account linked.');

        return self::SUCCESS;
    }
}

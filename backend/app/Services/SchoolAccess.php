<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class SchoolAccess
{
    public const SUPER_ADMIN_ID = 7;

    public static function isSuperAdminRole(?object $role): bool
    {
        return $role !== null
            && (int) $role->id === self::SUPER_ADMIN_ID
            && $role->name === 'Super Admin'
            && (int) $role->is_superadmin === 1
            && (int) $role->is_system === 1;
    }

    public function resolve(string $login, string $portal): ?User
    {
        if ($portal === 'staff') {
            return User::whereNotNull('staff_id')->where('email', strtolower($login))->first();
        }
        $settings = DB::table('sch_settings')->first();
        $allowed = json_decode($settings?->{$portal.'_login'} ?? '[]', true);
        $fields = $portal === 'parent' ? ['email' => 'guardian_email', 'mobile_number' => 'guardian_phone'] : ['email' => 'email', 'mobile_number' => 'mobileno', 'admission_no' => 'admission_no'];
        $ids = DB::table('portal_users as p')->join('students as s', $portal === 'parent' ? 's.parent_id' : 's.id', '=', $portal === 'parent' ? 'p.id' : 'p.user_id')
            ->where('p.role', $portal)->where('s.is_active', 'yes')->where(function ($q) use ($fields, $allowed, $login) {
                $q->where('p.username', $login);
                foreach ($fields as $key => $field) {
                    if (in_array($key, (array) $allowed, true)) {
                        $q->orWhere('s.'.$field, $login);
                    }
                }
            })->distinct()->limit(2)->pluck('p.id');

        return $ids->count() === 1 ? User::where('portal_user_id', $ids->first())->first() : null;
    }

    public function context(User $user): ?array
    {
        if ((bool) $user->staff_id === (bool) $user->portal_user_id) {
            return null;
        }
        $super = false;
        $children = [];
        $permissions = [];
        if ($user->staff_id) {
            $role = DB::table('staff')
                ->join('staff_roles as sr', 'sr.staff_id', '=', 'staff.id')
                ->join('roles as r', 'sr.role_id', '=', 'r.id')
                ->where('staff.id', $user->staff_id)->where('staff.is_active', 1)
                ->orderBy('sr.id')
                ->first(['r.id', 'r.name', 'r.is_superadmin', 'r.is_system', 'r.is_active', 'sr.is_active as assigned']);
            if (! $role) {
                return null;
            }
            $portal = 'staff';
            $name = $role->name;
            // The installer sets is_active to zero on ordinary roles. Only the
            // privileged role is explicitly activated by school:create-admin.
            if ((int) $role->id === self::SUPER_ADMIN_ID) {
                if (! self::isSuperAdminRole($role) || ! $role->is_active || ! $role->assigned) {
                    return null;
                }
                $super = true;
            }
            $grants = DB::table('roles_permissions as rp')->join('permission_category as c', 'c.id', '=', 'rp.perm_cat_id')->join('permission_group as g', 'g.id', '=', 'c.perm_group_id')->where('g.is_active', 1)->where('rp.role_id', $role->id)->orderBy('rp.id')->get(['rp.*', 'c.short_code'])->unique('short_code');
            foreach ($grants as $grant) {
                foreach (['view', 'add', 'edit', 'delete'] as $action) {
                    if ($grant->{'can_'.$action} == 1) {
                        $permissions[] = trim($grant->short_code).'.'.$action;
                    }
                }
            }
        } else {
            $account = DB::table('portal_users')->where('id', $user->portal_user_id)->where('is_active', 'yes')->first();
            if (! $account || ! in_array($account->role, ['student', 'parent'], true)) {
                return null;
            }
            $portal = $account->role;
            $name = ucfirst($portal);
            $settings = DB::table('sch_settings')->first();
            if ($settings && ! $settings->{$portal.'_panel_login'}) {
                return null;
            }
            $students = DB::table('students')->where('is_active', 'yes');
            if ($portal === 'parent') {
                $students->where('parent_id', $account->id);
            } else {
                $students->where('id', $account->user_id);
            }
            $children = $students->orderBy('id')->get(['id', 'firstname', 'lastname'])->all();
            if (! $children) {
                return null;
            }
            $permissions = DB::table('permission_student as p')->leftJoin('permission_group as g', 'p.group_id', '=', 'g.id')->where('p.'.$portal, 1)->where(fn ($q) => $q->whereNull('p.group_id')->orWhere('g.is_active', 1))->pluck('p.short_code')->map(fn ($code) => $code.'.view')->all();
        }

        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'portal' => $portal, 'role' => $name, 'permissions' => $super ? ['*'] : $permissions, 'children' => $children];
    }

    public function stamp(User $user): string
    {
        return hash_hmac('sha256', implode('|', [$user->id, $user->staff_id, $user->portal_user_id, $user->password]), config('app.key'));
    }
}

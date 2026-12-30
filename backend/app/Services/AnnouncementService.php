<?php

namespace App\Services;

use App\Models\AnnouncementRecord;
use Illuminate\Support\Facades\DB;

class AnnouncementService extends RecordService
{
    protected const MODEL = AnnouncementRecord::class;

    public function options(string $key): array
    {
        return ['no' => 'No', 'yes' => 'Yes'];
    }

    public function guard(string $key, object $old, bool $delete): void
    {
        $this->unused(['read_notification' => 'notification_id'], $old->id);
        if (strtolower($old->visible_staff) === 'yes') {
            $roles = DB::table('notification_roles')->where('send_notification_id', $old->id)->distinct()->count('role_id');
            $this->ensure($roles === DB::table('roles')->count(), 'Preserve the audience of this role-targeted announcement.');
        }
    }

    public function prepare(string $key, array $data, ?object $old): array
    {
        $this->ensure(in_array('yes', [$data['visible_student'], $data['visible_parent'], $data['visible_staff']], true), 'Select at least one audience.');
        if (! $old) {
            $data += ['created_by' => mb_substr(request()->user()->name, 0, 60), 'created_id' => request()->user()->staff_id, 'date' => today(), 'is_active' => 'yes'];
        }

        return $data;
    }

    protected function saved(string $key, int $id, array $values): void
    {
        DB::table('notification_roles')->where('send_notification_id', $id)->delete();
        if ($values['visible_staff'] === 'yes') {
            foreach (DB::table('roles')->pluck('id') as $role) {
                DB::table('notification_roles')->insert(['role_id' => $role, 'send_notification_id' => $id, 'is_active' => 1]);
            }
        }
    }
}

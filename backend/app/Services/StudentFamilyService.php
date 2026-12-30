<?php

namespace App\Services;

use App\Http\Controllers\PasswordController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StudentFamilyService
{
    public function __construct(private StudentRegister $register, private SchoolAccess $access) {}

    private function requireWrite(bool $admission = false): void
    {
        $this->register->authorize($admission ? 'student.add' : 'student.edit');
        abort_if($this->register->context->restricted(), 403, 'Family and portal changes require school-wide access.');
    }

    private function student(int $id): object
    {
        return $this->register->enrolled()->where('s.id', $id)->firstOrFail([
            's.id', 's.firstname', 's.middlename', 's.lastname', 's.parent_id',
            's.admission_no', 's.email', 's.guardian_name', 's.guardian_email', 's.guardian_phone',
        ]);
    }

    private function error(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }

    public function canManage(): bool
    {
        return ! $this->register->context->restricted() && $this->register->context->policy->has('student.edit');
    }

    public function canProvision(): bool
    {
        return $this->canManage() && $this->register->context->policy->has('superadmin.view');
    }

    public function candidateOptions(): array
    {
        $this->register->authorize('student.view');
        return $this->register->pairs()->orderBy('c.class')->orderBy('sec.section')
            ->get(['cs.id','cs.class_id','cs.section_id','c.class','sec.section'])->all();
    }

    public function candidates(Request $request): array
    {
        $this->register->authorize('student.view');
        $data = $request->validate(['q' => 'nullable|string|min:2|max:100', 'pair' => 'nullable|integer|min:1',
            'exclude' => 'nullable|integer|min:1', 'page' => 'nullable|integer|min:1|max:10000']);
        if (empty($data['q']) && empty($data['pair'])) $this->error('q', 'Select a class and section or enter a name/admission number.');
        $query = $this->register->enrolled()
            ->when(isset($data['exclude']), fn ($q) => $q->where('s.id', '!=', $data['exclude']));
        if (!empty($data['pair'])) {
            $pair = $this->register->context->pair((int)$data['pair']);
            $query->where('e.class_id',$pair->class_id)->where('e.section_id',$pair->section_id);
        }
        if (!empty($data['q'])) {
            $search = '%'.$data['q'].'%';
            $query->where(fn ($q) => $q->where('s.firstname', 'like', $search)->orWhere('s.lastname', 'like', $search)->orWhere('s.admission_no', 'like', $search));
        }
        $columns = ['s.id','s.admission_no','s.firstname','s.lastname','p.class','p.section'];
        $page = $query->groupBy($columns)->orderBy('s.firstname')->orderBy('s.id')->paginate(20,$columns);
        return ['rows'=>$page->items(), 'page'=>$page->currentPage(), 'last_page'=>$page->lastPage(), 'total'=>$page->total()];
    }

    private function portalAccount(object $student, string $portal): ?object
    {
        $query = DB::table('portal_users')->where('role', $portal);
        if ($portal === 'parent') {
            if (! $student->parent_id) return null;
            $query->where('id', $student->parent_id);
        } else {
            $query->where('user_id', $student->id);
        }
        $rows = $query->limit(2)->get();
        if ($rows->count() > 1) $this->error('portal', 'Duplicate legacy portal records require administrator review.');
        return $rows->first();
    }

    public function status(int $id): array
    {
        $this->register->authorize('student.view');
        $student = $this->student($id);
        $siblings = $student->parent_id ? $this->register->enrolled()->where('s.parent_id', $student->parent_id)
            ->where('s.id', '!=', $id)->get(['s.id','s.admission_no','s.firstname','s.lastname','p.class','p.section'])->unique('id')->values() : [];
        $portals = [];
        $settings = DB::table('sch_settings')->first();
        foreach (['student', 'parent'] as $portal) {
            $account = $this->portalAccount($student, $portal);
            $portals[$portal] = ['username' => $account?->username, 'exists' => (bool) $account,
                'active' => $account?->is_active === 'yes', 'panel_enabled' => (bool) ($settings?->{$portal.'_panel_login'} ?? true),
                'provisioned' => $account && User::query()->where('portal_user_id', $account->id)->exists()];
        }
        return ['session_id' => $this->register->context->required(), 'siblings' => $siblings,
            'parent_linked' => (bool) $student->parent_id, 'portals' => $portals, 'can_manage' => $this->canManage(),
            'can_provision' => $this->canProvision(), 'student_email' => $this->canProvision() ? $student->email : null,
            'guardian_email' => $this->canProvision() ? $student->guardian_email : null];
    }

    private function validateSession(array $data): void
    {
        abort_if((int) $data['session_id'] !== $this->register->context->required(), 409, 'Academic session changed. Reload first.');
    }

    private function newPortal(int $studentId, string $portal): object
    {
        $base = $portal.'_'.$studentId;
        $username = $base;
        while (DB::table('portal_users')->where('username', $username)->exists()) {
            $username = $base.'_'.Str::lower(Str::random(8));
        }
        $id = DB::table('portal_users')->insertGetId([
            'role' => $portal, 'user_id' => $portal === 'student' ? $studentId : 0,
            'username' => $username, 'password' => null, 'childs' => '', 'lang_id' => 0,
            'verification_code' => '', 'login_token' => '', 'is_active' => 'yes',
        ]);
        return DB::table('portal_users')->find($id);
    }

    private function ensureGuardianMatch(object $student, object $sibling, ?object $parent): void
    {
        $email = fn ($v) => mb_strtolower(trim((string) $v));
        $phone = fn ($v) => preg_replace('/\D/', '', (string) $v);
        $a = $email($student->guardian_email); $b = $email($sibling->guardian_email);
        $ap = $phone($student->guardian_phone); $bp = $phone($sibling->guardian_phone);
        $emailMatch = $a !== '' && $b !== '' && $a === $b;
        $phoneMatch = strlen($ap) >= 7 && strlen($bp) >= 7 && $ap === $bp;
        if (($a !== '' && $b !== '' && !$emailMatch) || (!$emailMatch && !$phoneMatch)) {
            $this->error('sibling_id', 'Guardian contact details must match before sharing a family account.');
        }
        if ($parent) {
            $identity = User::query()->where('portal_user_id', $parent->id)->first(['id', 'email']);
            if ($identity && (!$emailMatch || $a !== $email($identity->email))) {
                $this->error('sibling_id', 'Both guardian emails must match the existing parent recovery email before sharing that portal.');
            }
        }
    }

    private function assign(int $id, int $siblingId): void
    {
        if ($id === $siblingId) $this->error('sibling_id', 'A student cannot be their own sibling.');
        $student = $this->student($id);
        $sibling = $this->student($siblingId);
        $studentParent = $this->portalAccount($student, 'parent');
        $siblingParent = $this->portalAccount($sibling, 'parent');
        if (($student->parent_id && !$studentParent) || ($sibling->parent_id && !$siblingParent)) {
            $this->error('sibling_id', 'A selected student has an invalid legacy parent record.');
        }
        if ($studentParent && $siblingParent && (int)$studentParent->id !== (int)$siblingParent->id) {
            $this->error('sibling_id', 'These students belong to separate families. Unlink explicitly before changing families.');
        }
        $parent = $studentParent ?: $siblingParent;
        $this->ensureGuardianMatch($student, $sibling, $parent);
        if (!$parent) {
            $parent = $this->newPortal($siblingId, 'parent');
        }
        foreach ([$student, $sibling] as $member) {
            if ((int)$member->parent_id !== (int)$parent->id) {
                DB::table('students')->where('id', $member->id)->update(['parent_id' => $parent->id]);
                $this->register->context->audit('link sibling', 'students', $member->id);
            }
        }
    }

    /** Invoke after the student is saved, inside the enclosing admission transaction. */
    public function assignDuringAdmission(int $id, Request $request): void
    {
        if (!$request->filled('sibling_id')) return;
        $this->requireWrite(true);
        $this->register->authorize('student.view');
        $data = $request->validate(['sibling_id' => 'required|integer|min:1', 'sibling_verified' => 'accepted']);
        $this->register->context->lock();
        $this->assign($id, (int) $data['sibling_id']);
    }

    public function link(int $id, Request $request): array
    {
        $this->requireWrite();
        $this->register->authorize('student.view');
        $data = $request->validate(['session_id' => 'required|integer', 'sibling_id' => 'required|integer|min:1', 'sibling_verified' => 'accepted']);
        return DB::transaction(function () use ($id, $data) {
            $this->register->context->lock();
            $this->validateSession($data);
            $this->assign($id, (int) $data['sibling_id']);
            return ['message' => 'Sibling linked to the verified guardian family.'];
        });
    }

    public function unlink(int $id, Request $request): array
    {
        $this->requireWrite();
        $this->register->authorize('student.view');
        $data = $request->validate(['session_id' => 'required|integer', 'verified' => 'accepted']);
        return DB::transaction(function () use ($id, $data) {
            $this->register->context->lock();
            $this->validateSession($data);
            $student = $this->student($id);
            if (! $student->parent_id) $this->error('verified', 'No family is linked.');
            DB::table('students')->where('id', $id)->update(['parent_id' => 0]);
            $this->register->context->audit('unlink family', 'students', $id);
            return ['message' => 'Student removed from the shared family. Other children and accounts were preserved.'];
        });
    }

    /**
     * Call during student profile edits before the profile write. Portal recovery
     * addresses do not silently follow staff edits; a shared family must be
     * explicitly detached before changing guardian access.
     */
    public function guardContactChanges(int $id, array $fields): void
    {
        if (! array_key_exists('guardian_email', $fields) && !array_key_exists('email', $fields)) return;
        $student = $this->student($id);
        $normalize = fn ($value) => mb_strtolower(trim((string)$value));
        foreach (['parent' => 'guardian_email', 'student' => 'email'] as $portal => $field) {
            if (!array_key_exists($field, $fields) || $normalize($student->$field) === $normalize($fields[$field])) continue;
            $account = $this->portalAccount($student, $portal);
            $identity = $account ? User::query()->where('portal_user_id', $account->id)->first(['id','email']) : null;
            if ($identity && $normalize($identity->email) !== $normalize($fields[$field])) {
                $this->error($field, $portal === 'parent'
                    ? 'The guardian has an existing portal account. Unlink the verified family before changing this email.'
                    : 'This student already has a portal recovery email. Review the existing account before changing the address.');
            }
        }
    }

    public function provision(int $id, string $portal, Request $request): array
    {
        $this->requireWrite();
        $this->register->authorize('student.view');
        $this->register->authorize('superadmin.view');
        abort_unless(in_array($portal, ['student','parent'], true), 404);
        $data = $request->validate([
            'session_id' => 'required|integer', 'email' => 'required|email|max:200',
            'password' => PasswordController::RULE, 'verified' => 'accepted',
        ]);
        return DB::transaction(function () use ($id, $portal, $data) {
            $this->register->context->lock();
            $this->validateSession($data);
            $student = $this->student($id);
            $settings = DB::table('sch_settings')->first();
            if ($settings && !$settings->{$portal.'_panel_login'}) $this->error('portal', 'This portal is disabled in school settings.');
            $email = mb_strtolower(trim($data['email']));
            $recordEmail = mb_strtolower(trim((string) ($portal === 'parent' ? $student->guardian_email : $student->email)));
            if ($recordEmail !== $email) $this->error('email', 'The verified recovery email must match the saved student or guardian email.');
            if (User::query()->where('email', $email)->exists()) $this->error('email', 'This recovery email already belongs to an identity. Use a separate verified email.');
            $account = $this->portalAccount($student, $portal);
            if (!$account) {
                if ($portal === 'parent' && $student->parent_id) $this->error('portal', 'Invalid existing family. Review first.');
                $account = $this->newPortal($id, $portal);
                if ($portal === 'parent') DB::table('students')->where('id', $id)->update(['parent_id' => $account->id]);
            }
            if ($account->is_active !== 'yes') $this->error('portal', 'Inactive legacy account. Review its status before provisioning.');
            if (User::query()->where('portal_user_id', $account->id)->exists()) $this->error('portal', 'A portal identity already exists. Use the existing login and password recovery.');
            if ($portal === 'parent') {
                $family = DB::table('students')->where('parent_id', $account->id)->where('is_active', 'yes')->pluck('guardian_email');
                if ($family->contains(fn ($value) => mb_strtolower(trim((string) $value)) !== $email)) {
                    $this->error('email', 'Every active child in the shared family must have the same verified guardian email before granting parent access.');
                }
            }
            if (!$account->username) {
                $username = $portal.'_'.$id.'_'.Str::lower(Str::random(8));
                DB::table('portal_users')->where('id', $account->id)->update(['username' => $username]);
            } else {
                $username = $account->username;
                if (DB::table('portal_users')->where('role', $portal)->where('username', $username)->where('id', '!=', $account->id)->exists()) {
                    $this->error('portal', 'Legacy username is ambiguous. Resolve duplicate accounts first.');
                }
            }
            $user = new User;
            $user->name = mb_substr(trim((string) ($portal === 'parent' ? $student->guardian_name : trim($student->firstname.' '.$student->lastname))) ?: ucfirst($portal), 0, 100);
            $user->email = $email;
            $user->portal_user_id = $account->id;
            $user->password = Hash::make($data['password']);
            $user->save();
            abort_unless($this->access->context($user), 422, 'The linked school record does not permit this portal.');
            $this->register->context->audit('provision '.$portal.' portal', 'students', $id);
            return ['message' => 'Portal provisioned. No password or recovery email was sent.', 'username' => $username];
        });
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class FeeReminderDispatch
{
    private const TOKENS=['fee_type','fee_code','due_date','student_name','school_name','fee_amount','due_amount','deposit_amount'];

    public function __construct(private FeeReminderService $reminders, private FeeReminderDeliveryProvider $provider) {}

    public static function ready(): bool
    {
        return Schema::hasTable('fee_reminder_dispatch_settings') && Schema::hasTable('fee_reminder_deliveries');
    }

    private function schoolSession(): ?int
    {
        $session=DB::table('sch_settings')->orderBy('id')->value('session_id');
        if(!$session) $session=DB::table('academic_sessions')->where('is_active','yes')->orderByDesc('id')->value('id');
        return $session && DB::table('academic_sessions')->where('id',$session)->where('is_active','yes')->exists() ? (int)$session : null;
    }

    private function approvingAdminActive(?int $staffId): bool
    {
        if(!$staffId || !DB::table('users')->where('staff_id',$staffId)->whereNull('portal_user_id')->exists())return false;
        $role=DB::table('staff')->join('staff_roles as sr','sr.staff_id','=','staff.id')
            ->join('roles as r','r.id','=','sr.role_id')->where('staff.id',$staffId)->where('staff.is_active',1)
            ->orderBy('sr.id')->first(['r.id','r.name','r.is_superadmin','r.is_system','r.is_active','sr.is_active as assigned']);
        return SchoolAccess::isSuperAdminRole($role) && (bool)$role->is_active && (bool)$role->assigned;
    }

    private function mute(): void
    {
        // Use the same serialization row as the rest of the fee ledger.
        DB::table('roles')->where('id',7)->lockForUpdate()->firstOrFail();
    }

    private function safeTemplate(array $template): bool
    {
        if (!$template['configured'] || DB::table('notification_setting')->where('type','fees_reminder')->count()!==1
            || trim($template['subject'])==='' || trim($template['message'])===''
            || mb_strlen($template['subject'])>150 || mb_strlen($template['message'])>8000
            || preg_match('/[\r\n]/',$template['subject'])) return false;
        foreach ([$template['subject'],$template['message']] as $value) {
            $rest=str_replace(array_map(fn($token)=>'{{'.$token.'}}',self::TOKENS),'',$value);
            if(str_contains($rest,'{{') || str_contains($rest,'}}')) return false;
        }
        return true;
    }

    public function state(): array
    {
        $schema=self::ready();
        $operational=filter_var(config('fee-reminders.enabled'),FILTER_VALIDATE_BOOLEAN);
        $config=$schema ? DB::table('fee_reminder_dispatch_settings')->where('id',1)->first() : null;
        $rules=$this->reminders->rules();
        $template=$this->reminders->template();
        $school=$this->reminders->school();
        $session=$this->schoolSession();
        $channels=$this->provider->channels();
        $active=array_filter($rules,fn($r)=>$r['is_active']);
        $validRules=$active && !array_filter($active,fn($r)=>!in_array($r['reminder_type'],['before','after'],true)||$r['day']===null||$r['day']<0||$r['day']>3650);
        $selected=[];
        foreach($channels as $channel=>$status){
            $channels[$channel]['selected']=(bool)($template['channels'][$channel]??false);
            if($channels[$channel]['selected'] && $status['ready']) $selected[]=$channel;
        }
        $revision=hash_hmac('sha256',json_encode([$session,$school,$rules,$template,$this->provider->fingerprint(),$operational],JSON_THROW_ON_ERROR),(string)config('app.key'));
        $blocked=[];
        if(!$schema)$blocked[]='Apply the reminder dispatch migration first.';
        if(!$operational)$blocked[]='Delivery is disabled in server configuration (FEE_REMINDER_DISPATCH_ENABLED).';
        if(!$session)$blocked[]='Set a valid active school academic session first.';
        if(!in_array($school->timezone??null,timezone_identifiers_list(),true))$blocked[]='Configure a valid school timezone before scheduling delivery.';
        if(!$validRules)$blocked[]='Save at least one valid active reminder rule.';
        if(!$this->safeTemplate($template))$blocked[]='Configure one valid Fees Reminder subject and template without unknown placeholders.';
        if(!in_array(true,$template['recipients'],true))$blocked[]='Select student and/or guardian recipients in notification settings.';
        if(!$selected)$blocked[]='Select at least one configured email or SMS delivery channel.';
        $enabled=(bool)($config->enabled??false);
        $approverActive=$enabled && $this->approvingAdminActive($config->approved_by===null?null:(int)$config->approved_by);
        $approved=$approverActive && is_string($config->approved_revision) && hash_equals($revision,$config->approved_revision);
        return [
            'schema_ready'=>$schema,'operational'=>$operational,'enabled'=>$enabled,
            'effective'=>$approved && !$blocked,'approval_current'=>$approved,'approver_active'=>$approverActive,
            'revision'=>$revision,'session'=>$session,'session_name'=>$session?DB::table('academic_sessions')->where('id',$session)->value('session'):null,'as_of'=>$this->reminders->today(),
            'channels'=>$channels,'blocked'=>$blocked,'approved_at'=>$config->approved_at??null,
        ];
    }

    private function roles(array $template): array
    {
        return array_keys(array_filter($template['recipients']));
    }

    private function normalize(string $channel, ?string $value): ?string
    {
        $value=trim((string)$value);
        if($channel==='email') return filter_var($value,FILTER_VALIDATE_EMAIL)?strtolower($value):null;
        if($channel==='sms') {
            return \App\Support\SmsPhoneNumber::normalize($value);
        }
        return null;
    }

    private function targets(array $candidate,array $state,array $template): array
    {
        $student=DB::table('students')->where('id',$candidate['student_id'])->where('is_active','yes')
            ->first(['email','mobileno','guardian_email','guardian_phone']);
        if(!$student)return [];
        $targets=[];
        foreach($state['channels'] as $channel=>$channelState) {
            if(!$channelState['selected'])continue;
            foreach($this->roles($template) as $role) {
                $field=$role==='student' ? ($channel==='email'?'email':'mobileno') : ($channel==='email'?'guardian_email':'guardian_phone');
                $target=$this->normalize($channel,$student->$field??null);
                // Both student and guardian can share one address; one message per
                // charge/day/channel/actual destination. Missing/unsupported targets
                // use stable role markers so repeated runs never duplicate skips.
                $roleMarker=$channelState['ready']?'invalid:'.$role:'unavailable:'.$role;
                $hash=hash_hmac('sha256',$target??$roleMarker,(string)config('app.key'));
                $dedupe=hash('sha256',implode('|',[$state['session'],$candidate['enrollment'],$candidate['key'],$state['as_of'],$channel,$hash]));
                $targets[$dedupe]=['dedupe_key'=>$dedupe,'channel'=>$channel,'role'=>$role,'hash'=>$hash,'target'=>$target,
                    'skip_code'=>!$channelState['ready']?'provider_unavailable':($target===null?'invalid_recipient':null)];
            }
        }
        return array_values($targets);
    }

    private function payload(array $candidate,string $channel): ?array
    {
        $subject=trim($candidate['subject']);
        // Legacy notification templates can include HTML. Deliver only their
        // visible text, never executable markup.
        $body=trim(html_entity_decode(strip_tags($candidate['message']),ENT_QUOTES|ENT_HTML5,'UTF-8'));
        if($subject===''||$body===''||mb_strlen($subject)>150||mb_strlen($body)>8000
            ||preg_match('/[\r\n]/',$subject)||preg_match('/\{\{|\}\}/',$subject.$body)
            ||($channel==='sms' && mb_strlen($subject."\n".$body)>1000)) return null;
        return ['subject'=>$subject,'body'=>$body];
    }

    private function finish(int $id,string $status,string $code): string
    {
        DB::table('fee_reminder_deliveries')->where('id',$id)->where('status','processing')
            ->update(['status'=>$status,'result_code'=>$code,'finished_at'=>now()]);
        return $status;
    }

    private function one(array $snapshot,array $candidate,array $target): string
    {
        // Claims are durable before any network operation.
        $id=DB::transaction(function()use($snapshot,$candidate,$target){
            $this->mute();
            $current=$this->state();
            if(!$current['effective']||$current['revision']!==$snapshot['revision']||$current['as_of']!==$snapshot['as_of']) return null;
            if(DB::table('fee_reminder_deliveries')->where('dedupe_key',$target['dedupe_key'])->exists())return 0;
            return DB::table('fee_reminder_deliveries')->insertGetId([
                'dedupe_key'=>$target['dedupe_key'],'session_id'=>$snapshot['session'],'enrollment_id'=>$candidate['enrollment'],
                'charge_key'=>$candidate['key'],'due_date'=>$candidate['due_date'],'scheduled_for'=>$snapshot['as_of'],
                'channel'=>$target['channel'],'recipient_role'=>$target['role'],'recipient_hash'=>$target['hash'],
                'status'=>'processing','claimed_at'=>now()
            ]);
        });
        if($id===null)return 'stopped';
        if($id===0)return 'duplicate';

        // Recheck immediately under the shared finance lock. Payment, fee
        // carry-forward and rule updates cannot race the confirmed dispatch.
        // If the process dies or the DB update fails after provider acceptance,
        // the already committed processing claim remains. Never auto-retry it.
        return DB::transaction(function()use($id,$snapshot,$candidate,$target){
            $this->mute();
            $current=$this->state();
            if(!$current['effective']||$current['revision']!==$snapshot['revision']||$current['as_of']!==$snapshot['as_of'])return $this->finish($id,'skipped','configuration_changed');
            $fresh=$this->reminders->dispatchCandidates($current['as_of'],$current['session'],$candidate['key'])['rows'];
            $row=collect($fresh)->firstWhere('key',$candidate['key']);
            if(!$row||$row['enrollment']!==$candidate['enrollment']||$row['due_date']!==$candidate['due_date'])return $this->finish($id,'skipped','charge_changed_or_paid');
            if($row['payment_hold'])return $this->finish($id,'skipped',$row['payment_hold']);
            $freshTarget=collect($this->targets($row,$current,$this->reminders->template()))->firstWhere('dedupe_key',$target['dedupe_key']);
            if(!$freshTarget)return $this->finish($id,'skipped','recipient_changed');
            if($freshTarget['skip_code'])return $this->finish($id,'skipped',$freshTarget['skip_code']);
            $payload=$this->payload($row,$freshTarget['channel']);
            if(!$payload)return $this->finish($id,'skipped','invalid_rendered_template');
            $result=$this->provider->deliver($freshTarget['channel'],$freshTarget['target'],$payload['subject'],$payload['body']);
            return $this->finish($id,$result['status'],$result['code']);
        },1);
    }

    public function run(bool $dispatch=false): array
    {
        $state=$this->state();
        $output=['mode'=>$dispatch?'dispatch':'preview','state'=>$state,'matched'=>0,'skipped_charges'=>0,'accepted'=>0,
            'unconfirmed'=>0,'skipped'=>0,'duplicate'=>0,'stopped'=>0,'limited'=>false];
        if(!$state['session']||($dispatch&&!$state['effective']))return $output;
        $candidates=$this->reminders->dispatchCandidates($state['as_of'],$state['session']);
        $output['matched']=$candidates['total'];
        $output['skipped_charges']=$candidates['skipped_charges'];
        if(!$dispatch)return $output;
        $template=$this->reminders->template();
        $limit=max(1,min(1000,(int)config('fee-reminders.max_claims_per_run',100)));
        $attempts=0;
        foreach($candidates['rows'] as $candidate) {
            foreach($this->targets($candidate,$state,$template) as $target) {
                if($attempts >= $limit) {$output['limited']=true;return $output;}
                $result=$this->one($state,$candidate,$target);
                $output[$result]++;
                if($result==='stopped')return $output;
                if($result!=='duplicate')$attempts++;
            }
        }
        return $output;
    }

    public function settings(StudentRegister $register): array
    {
        $register->authorize('fees_reminder.view');
        $state=$this->state();
        $manage=in_array('*',$register->context->policy->user()['permissions'],true)&&!$register->context->restricted()
            && $register->context->policy->has('fees_reminder.edit');
        $state['can_manage']=$manage;
        $state['history']=[];
        $state['counts']=[];
        if($manage&&$state['schema_ready']){
            // No contact addresses, actual message, provider error, or credential.
            $state['history']=DB::table('fee_reminder_deliveries')->orderByDesc('id')->limit(50)
                ->get(['id','session_id','enrollment_id','charge_key','scheduled_for','due_date','channel','recipient_role','status','result_code','claimed_at','finished_at']);
            $state['counts']=DB::table('fee_reminder_deliveries')->where('scheduled_for',$state['as_of'])->select('channel','status')
                ->selectRaw('count(*) as total')->groupBy('channel','status')->get();
        }
        return $state;
    }

    public function configure(StudentRegister $register,array $input): array
    {
        $register->authorize('fees_reminder.view');
        $register->authorize('fees_reminder.edit');
        abort_unless(in_array('*',$register->context->policy->user()['permissions'],true)&&!$register->context->restricted(),403);
        abort_unless(self::ready(),503,'Reminder dispatch migration is required.');
        return DB::transaction(function()use($register,$input){
            $register->context->lock();
            $state=$this->state();
            abort_unless(hash_equals($state['revision'],$input['revision']),409,'Configuration changed. Reload before approving.');
            if($input['enabled']&&$state['blocked'])throw ValidationException::withMessages(['enabled'=>implode(' ',$state['blocked'])]);
            $existing=DB::table('fee_reminder_dispatch_settings')->where('id',1)->first();
            $data=['enabled'=>(bool)$input['enabled'],'approved_revision'=>$input['enabled']?$state['revision']:null,
                'approved_by'=>$input['enabled']?request()->user()->staff_id:null,'approved_at'=>$input['enabled']?now():null,'updated_at'=>now()];
            if($existing)DB::table('fee_reminder_dispatch_settings')->where('id',1)->update($data);
            else DB::table('fee_reminder_dispatch_settings')->insert($data+['id'=>1,'created_at'=>now()]);
            $register->context->audit($input['enabled']?'enable confirmed reminder dispatch':'disable reminder dispatch','fee_reminder_dispatch_settings',1);
            return $this->settings($register);
        });
    }
}

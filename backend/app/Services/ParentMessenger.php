<?php

namespace App\Services;

use App\Http\Requests\RecordRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class ParentMessenger
{
    public function __construct(private StudentRegister $register) {}

    public function form(string $channel): array
    {
        return $this->audience($channel)[0];
    }

    private function audience(string $channel): array
    {
        $this->register->authorize($channel.'.view');
        $contact = $channel === 'email' ? 'guardian_email' : 'guardian_phone';
        $recipients = $this->register->enrolled()->where('s.'.$contact, '!=', '')->get(['e.id', 's.admission_no', 's.firstname', 's.lastname', 's.guardian_name', 's.'.$contact]);
        $choices = $recipients->mapWithKeys(fn ($s) => [$s->id => trim("$s->admission_no · $s->firstname $s->lastname · $s->guardian_name · ".$s->$contact)])->all();

        $form = ['session' => $this->register->context->required(), 'choices' => ['parents' => $choices], 'actions' => ['add'], 'rows' => [], 'fields' => [
            'recipient' => ['Guardian', 'required|integer', 'parents'], 'title' => ['Subject', 'required|string|max:150'], 'message' => ['Message', 'required|string|max:'.($channel === 'sms' ? 1000 : 8000)]]];

        return [$form, $recipients->pluck($contact, 'id')];
    }

    public function send(string $channel, array $data): array
    {
        abort_if(app()->environment(['local','testing'])&&filter_var(config('communicate.simulation'),FILTER_VALIDATE_BOOLEAN),503,'Local simulation: use the modern Communicate workspace. No external messages are sent.');
        [$form, $addresses] = $this->audience($channel);
        $values = RecordRules::validate($form['fields'], $form['choices'], $data);
        abort_unless((int) ($data['_session'] ?? 0) === $form['session'], 409, 'Session changed.');
        abort_unless(($data['confirmed'] ?? null) === $form['choices']['parents'][$values['recipient']], 409, 'Guardian details changed. Reload before sending.');
        $mail = $channel === 'email';
        $value = $addresses[$values['recipient']];
        if (! $mail) {
            $value = \App\Support\SmsPhoneNumber::normalize($value);
        }
        if (! ($mail ? filter_var($value, FILTER_VALIDATE_EMAIL) : $value !== null)) {
            throw ValidationException::withMessages(['recipient' => 'Check the guardian email or international phone number.']);
        }
        $sms = config('services.school_sms');
        if ($mail) {
            abort_unless(in_array(config('mail.default'), ['smtp', 'sendmail', 'ses', 'postmark', 'resend', 'mailgun'], true), 503, 'Configure a delivery mailer first.');
        } else {
            abort_unless(str_starts_with((string) $sms['endpoint'], 'https://') && $sms['token'], 503, 'Configure the school SMS gateway first.');
        }
        $id = DB::table('messages')->insertGetId(['title' => $values['title'], 'message' => $values['message'], 'send_through' => $channel,
            'send_mail' => $mail ? '1' : '0', 'send_sms' => $mail ? '0' : '1', 'is_individual' => '1', 'is_schedule' => 0, 'sent' => null, 'send_to' => $value,
            'user_list' => json_encode(['student_session_id' => $values['recipient'], 'staff_id' => request()->user()->staff_id]), 'created_at' => now()]);
        try {
            if ($mail) {
                $result = Mail::raw($values['message'], fn ($m) => $m->to($value)->subject($values['title']));
                if (! $result) {
                    throw new \RuntimeException('Mail rejected');
                }
            } else {
                $response = Http::asJson()->acceptJson()->withToken($sms['token'])->withoutRedirecting()->timeout(10)->post($sms['endpoint'], ['to' => $value, 'message' => $values['title']."\n".$values['message']]);
                if (! $response->successful() || $response->json('accepted') !== true) {
                    throw new \RuntimeException('Gateway did not confirm acceptance');
                }
            }
        } catch (\Throwable $e) {
            DB::table('messages')->where('id', $id)->update(['sent' => 0]);
            abort(502, 'Delivery not confirmed. Check provider history before resending.');
        }
        DB::table('messages')->where('id', $id)->update(['sent' => 1]);

        return ['id' => $id];
    }

    public function history(): array
    {
        $this->register->authorize('email_sms_log.view');
        $rows = DB::table('messages')->orderByDesc('id')->get()->map(fn ($r) => ['ID' => $r->id, 'Created' => $r->created_at, 'Channel' => $r->send_through, 'Recipient' => $r->send_to, 'Subject' => $r->title, 'Message' => $r->message, 'Status' => is_null($r->sent) ? 'Unconfirmed' : ($r->sent ? 'Accepted' : 'Not confirmed')]);

        return ['rows' => $rows];
    }
}

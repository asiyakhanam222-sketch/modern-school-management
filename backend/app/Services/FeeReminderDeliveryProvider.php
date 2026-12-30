<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class FeeReminderDeliveryProvider
{
    public function channels(): array
    {
        // Only directly configured SMTP, not the log, array, or fallback
        // mail transports, can count as an externally accepted email.
        $smtp = config('mail.mailers.smtp',[]);
        $email = config('mail.default') === 'smtp' && ($smtp['transport']??null) === 'smtp'
            && trim((string)($smtp['host']??'')) !== '' && filter_var(config('mail.from.address'),FILTER_VALIDATE_EMAIL)
            && (!empty($smtp['url']) || (int)($smtp['port']??0)>0);
        $sms = config('services.school_sms',[]);
        $endpoint = trim((string)($sms['endpoint']??''));
        $parts = parse_url($endpoint);
        $smsReady = filter_var($endpoint,FILTER_VALIDATE_URL) && ($parts['scheme']??null)==='https'
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']) && !empty($sms['token']);
        return [
            'email'=>['ready'=>(bool)$email,'reason'=>$email?'SMTP configured; live delivery remains unverified.':'Configure a direct SMTP mailer and sender address.'],
            'sms'=>['ready'=>(bool)$smsReady,'reason'=>$smsReady?'HTTPS school SMS gateway configured; live delivery remains unverified.':'Configure the HTTPS school SMS endpoint and token.'],
            'whatsapp'=>['ready'=>false,'reason'=>'No supported WhatsApp delivery provider in this application.'],
            'portal'=>['ready'=>false,'reason'=>'Existing notices target whole audiences, not individual private fee balances.'],
        ];
    }

    public function fingerprint(): string
    {
        // The configuration revision changes when provider credentials/routes
        // change, without exposing any credential to an API client.
        $smtp=config('mail.mailers.smtp',[]);
        unset($smtp['timeout']); // Transport timeout is bounded at runtime, not a provider identity change.
        return hash_hmac('sha256',json_encode([
            config('mail.default'),$smtp,config('mail.from'),config('services.school_sms')
        ],JSON_THROW_ON_ERROR),(string)config('app.key'));
    }

    public function deliver(string $channel,string $to,string $subject,string $body): array
    {
        if (!($this->channels()[$channel]['ready']??false)) return ['status'=>'skipped','code'=>'provider_unavailable'];
        try {
            if ($channel==='email') {
                // Scheduler operates in a dedicated process. Bound the transport
                // timeout so fee ledger updates are not locked indefinitely.
                config(['mail.mailers.smtp.timeout'=>10]);
                $result = Mail::raw($body,fn($mail)=>$mail->to($to)->subject($subject));
                return $result ? ['status'=>'accepted','code'=>'provider_accepted'] : ['status'=>'unconfirmed','code'=>'provider_unconfirmed'];
            }
            if ($channel==='sms') {
                $sms=config('services.school_sms');
                $response=Http::asJson()->acceptJson()->withToken($sms['token'])->withoutRedirecting()
                    ->connectTimeout(4)->timeout(10)->post($sms['endpoint'],['to'=>$to,'message'=>$subject."\n".$body]);
                if($response->successful() && $response->json('accepted')===true) return ['status'=>'accepted','code'=>'provider_accepted'];
                // No retries: even a timeout/HTTP failure can leave an accepted message.
                return ['status'=>'unconfirmed','code'=>'provider_unconfirmed'];
            }
        } catch (\Throwable) {
            // Provider errors can contain addresses/tokens/payloads. Do not store
            // their exception text or automatically retry an ambiguous result.
            return ['status'=>'unconfirmed','code'=>'provider_exception'];
        }
        return ['status'=>'skipped','code'=>'unsupported_channel'];
    }
}

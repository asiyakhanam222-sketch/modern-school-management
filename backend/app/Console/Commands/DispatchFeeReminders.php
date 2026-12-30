<?php

namespace App\Console\Commands;

use App\Services\FeeReminderDispatch;
use Illuminate\Console\Command;

class DispatchFeeReminders extends Command
{
    protected $signature='school:fee-reminders {--dispatch : Deliver only with both server and administrator opt-in}';
    protected $description='Preview or safely dispatch due fee reminders for the current school-local day';

    public function handle(FeeReminderDispatch $service): int
    {
        $result=$service->run((bool)$this->option('dispatch'));
        if($this->option('dispatch')&&!$result['state']['effective']){
            $this->info('Fee reminder dispatch inactive or awaiting approval; no messages sent.');
            return self::SUCCESS;
        }
        $this->info(sprintf('%s: %d matched charges, %d ledger skips, %d accepted, %d unconfirmed, %d skipped, %d prior claims%s.',
            $result['mode'],$result['matched'],$result['skipped_charges'],$result['accepted'],$result['unconfirmed'],$result['skipped'],$result['duplicate'],$result['limited']?', batch limit reached':''));
        return $result['unconfirmed'] ? self::FAILURE : self::SUCCESS;
    }
}

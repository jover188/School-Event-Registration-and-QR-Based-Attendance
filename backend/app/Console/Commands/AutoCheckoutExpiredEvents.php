<?php

namespace App\Console\Commands;

use App\Services\AttendanceTimeoutService;
use Illuminate\Console\Command;

class AutoCheckoutExpiredEvents extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'attendance:auto-checkout';

    /**
     * The console command description.
     */
    protected $description = 'Close expired events and automatically check out attendees who did not scan out before event end_time';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $processed = AttendanceTimeoutService::processExpiredEvents();
        $this->info("Processed {$processed} expired event(s) for auto-checkout.");

        return self::SUCCESS;
    }
}

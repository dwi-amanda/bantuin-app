<?php

use App\Jobs\ExpireUnclaimedTasksJob;
use App\Jobs\ReleaseUnpaidClaimsJob;
use Illuminate\Support\Facades\Schedule;

// FR-17: cek tugas unclaimed tiap 10 menit
Schedule::job(new ReleaseUnpaidClaimsJob)->everyMinute();
Schedule::job(new ExpireUnclaimedTasksJob)->everyFiveMinutes();

// FR-26: retrain/update trust score harian
$trustScoreJob = 'App\\Jobs\\RecalculateTrustScoreJob';
if (class_exists($trustScoreJob)) {
	Schedule::job(app($trustScoreJob))->daily();
}

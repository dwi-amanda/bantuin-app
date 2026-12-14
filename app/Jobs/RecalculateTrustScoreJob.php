<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\TrustScoreService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * FR-26: retrain/update skor kepercayaan secara berkala untuk seluruh user
 * aktif, bukan hanya saat ada review baru -- menangkap faktor seperti
 * account_age yang berubah seiring waktu.
 */
class RecalculateTrustScoreJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(TrustScoreService $trustScoreService): void
    {
        User::query()->chunk(100, function ($users) use ($trustScoreService) {
            foreach ($users as $user) {
                $trustScoreService->recalculate($user);
            }
        });
    }
}

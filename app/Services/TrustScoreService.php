<?php

namespace App\Services;

use App\Models\TrustScoreLog;
use App\Models\User;

/**
 * FR-25 & FR-26: skor kepercayaan dimulai dari formula rule-based (cold-start,
 * saat belum ada cukup data transaksi), lalu bertahap digantikan oleh model ML
 * begitu MLClientService berhasil mengembalikan prediksi (artinya ML Service
 * sudah punya cukup data untuk dilatih).
 *
 * Setiap hasil perhitungan dicatat ke trust_score_logs -- baik untuk audit
 * maupun sebagai sumber dataset pelatihan ML Service di kemudian hari.
 */
class TrustScoreService
{
    private const WEIGHT_COMPLETION_RATE = 40;
    private const WEIGHT_VERIFICATION = 20;
    private const WEIGHT_ACCOUNT_AGE = 15;
    private const WEIGHT_AVERAGE_RATING = 25;

    public function __construct(private MLClientService $mlClient) {}

    public function recalculate(User $user): float
    {
        $features = $this->extractFeatures($user);

        $mlScore = $this->mlClient->predictTrustScore($features);

        if ($mlScore !== null) {
            $this->logScore($user, $mlScore, 'ml_model', $features);
            return $mlScore;
        }

        $score = $this->calculateRuleBasedScore($features);
        $this->logScore($user, $score, 'rule_based', $features);

        return $score;
    }

    private function extractFeatures(User $user): array
    {
        $totalTasks = $user->completed_tasks_count + $user->cancelled_tasks_count;
        $completionRate = $totalTasks > 0 ? $user->completed_tasks_count / $totalTasks : 1.0;

        return [
            'completion_rate' => $completionRate,
            'campus_verified' => $user->campus_verified,
            'account_age_days' => $user->created_at->diffInDays(now()),
            'completed_tasks_count' => $user->completed_tasks_count,
            'cancelled_tasks_count' => $user->cancelled_tasks_count,
            'average_rating' => (float) ($user->receivedReviews()->avg('rating') ?? 3.0),
        ];
    }

    private function calculateRuleBasedScore(array $features): float
    {
        $score = 0;
        $score += $features['completion_rate'] * self::WEIGHT_COMPLETION_RATE;
        $score += ($features['campus_verified'] ? 1 : 0) * self::WEIGHT_VERIFICATION;
        $score += min($features['account_age_days'] / 90, 1) * self::WEIGHT_ACCOUNT_AGE;
        $score += ($features['average_rating'] / 5) * self::WEIGHT_AVERAGE_RATING;

        return round(min(max($score, 0), 100), 2);
    }

    private function logScore(User $user, float $score, string $method, array $features): void
    {
        TrustScoreLog::create([
            'user_id' => $user->id,
            'score' => $score,
            'method' => $method,
            'features_snapshot' => $features,
        ]);

        $user->update(['trust_score' => $score]);
    }
}

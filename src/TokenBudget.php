<?php

namespace Alareqi\FilamentAiAssistant;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Laravel\Ai\Responses\AgentResponse;

/**
 * @phpstan-type Limits array{daily_budget: ?int, monthly_budget: ?int, warn_at_percentage: int}
 */
final class TokenBudget
{
    private const TABLE = 'filament_ai_assistant_token_usage';

    /** @param Closure(?Closure(int): void): AgentResponse $prompt */
    public function run(string $scope, Closure $prompt): AgentResponse|string
    {
        $limits = FilamentAiAssistantPlugin::current()->getTokenBudget();
        if (! $this->hasLimit($limits)) {
            return $prompt(null);
        }

        $lock = Cache::lock('filament-ai-assistant:token-budget:'.$scope, 180);
        if (! $lock->get()) {
            return __('filament-ai-assistant::assistant.budget.busy');
        }

        try {
            $notice = $this->noticeFor($scope, $limits, showWarning: false);
            if ($notice !== null) {
                return $notice;
            }

            $recorded = 0;
            $record = function (int $tokens) use ($scope, &$recorded): void {
                if ($tokens > 0) {
                    $this->record($scope, $tokens);
                    $recorded += $tokens;
                }
            };

            $response = $prompt($record);
            $record($response->usage->totalTokens() - $recorded);

            return $response;
        } finally {
            $lock->release();
        }
    }

    public function notice(string $scope): ?string
    {
        $limits = FilamentAiAssistantPlugin::current()->getTokenBudget();

        return $this->hasLimit($limits) ? $this->noticeFor($scope, $limits, showWarning: true) : null;
    }

    /** @param Limits $limits */
    private function hasLimit(array $limits): bool
    {
        return $limits['daily_budget'] !== null || $limits['monthly_budget'] !== null;
    }

    /** @param Limits $limits */
    private function noticeFor(string $scope, array $limits, bool $showWarning): ?string
    {
        $today = today();
        $day = $today->toDateString();
        $from = $limits['monthly_budget'] === null ? $day : $today->copy()->startOfMonth()->toDateString();
        $usage = DB::table(self::TABLE)->where('scope', $scope)
            ->whereBetween('usage_date', [$from, $day])
            ->pluck('tokens', 'usage_date');

        $periods = [
            'monthly' => ['used' => (int) $usage->sum(), 'limit' => $limits['monthly_budget'], 'reset' => $today->copy()->addMonthNoOverflow()->startOfMonth()],
            'daily' => ['used' => (int) $usage->get($day, 0), 'limit' => $limits['daily_budget'], 'reset' => $today->copy()->addDay()],
        ];

        $warning = null;
        foreach ($periods as $period => $budget) {
            $limit = $budget['limit'];
            if ($limit === null) {
                continue;
            }

            $used = $budget['used'];
            if ($used >= $limit) {
                return $this->message($period, 'reached', $used, $limit, $budget['reset']);
            }

            if ($showWarning && $used / $limit >= $limits['warn_at_percentage'] / 100) {
                $warning = $this->message($period, 'near', $used, $limit, $budget['reset']);
            }
        }

        return $warning;
    }

    private function message(string $period, string $state, int $used, int $limit, Carbon $reset): string
    {
        $locale = app()->getLocale();

        return __('filament-ai-assistant::assistant.budget.'.$period.'_'.$state, [
            'used' => Number::format($used, locale: $locale),
            'limit' => Number::format($limit, locale: $locale),
            'reset' => $reset->locale($locale)->isoFormat('LLL').' ('.$reset->timezoneName.')',
        ]);
    }

    private function record(string $scope, int $tokens): void
    {
        $bucket = ['scope' => $scope, 'usage_date' => today()->toDateString()];

        DB::transaction(function () use ($bucket, $tokens): void {
            DB::table(self::TABLE)->insertOrIgnore($bucket);
            DB::table(self::TABLE)->where($bucket)->increment('tokens', $tokens);
        });
    }
}

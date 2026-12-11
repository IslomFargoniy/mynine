<?php

namespace App\Console\Commands;

use App\Models\User\User;
use App\Services\ClaudeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Hourly: warns the SuperAdmin by email when something that silently breaks the platform comes back —
 *  - the Claude account ran out of credit (imports and Writing evaluation stop);
 *  - FastPanel reset the PHP tuning (fewer PHP workers / a smaller OPcache make every page slow again).
 * Each problem is mailed at most once every 12 hours.
 */
class HealthCheck extends Command
{
    protected $signature = 'health:check {--dry : Print the problems without sending mail}';

    protected $description = 'Warn the platform owner when the AI credit runs out or the server PHP tuning was reset';

    public function handle(): int
    {
        $problems = [...$this->aiProblems(), ...$this->serverProblems()];

        if ($problems === []) {
            $this->info('OK');

            return self::SUCCESS;
        }

        foreach ($problems as $key => $text) {
            $this->warn($text);
            if ($this->option('dry') || ! Cache::add("health:mailed:{$key}", true, now()->addHours(12))) {
                continue;
            }
            $this->mail($text);
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, string>
     */
    private function aiProblems(): array
    {
        $error = Cache::get(ClaudeService::BILLING_ERROR_KEY);

        return $error ? ['claude-billing' => 'Claude (Anthropic) refused a request because of the account balance: imports and Writing evaluation stop. '
            .'Top up at console.anthropic.com → Billing (or turn on auto-reload). Error: '.$error] : [];
    }

    /**
     * @return array<string, string>
     */
    private function serverProblems(): array
    {
        $problems = [];

        $pool = (string) config('services.health.fpm_pool_file');
        if ($pool !== '' && is_readable($pool) && preg_match('/^pm\.max_children\s*=\s*(\d+)/m', (string) file_get_contents($pool), $m)) {
            $min = (int) config('services.health.min_fpm_children', 6);
            if ((int) $m[1] < $min) {
                $problems['fpm-children'] = "PHP workers of mynine.uz were reset to {$m[1]} (should be {$min}): pages queue and load slowly. "
                    ."Probably a FastPanel save of the site's PHP settings; set pm.max_children = {$min} in {$pool} and restart fp2-php83-fpm.";
            }
        }

        $opcache = (string) config('services.health.opcache_ini');
        if ($opcache !== '' && is_file($opcache)) {
            $mb = preg_match('/^opcache\.memory_consumption\s*=\s*(\d+)/m', (string) @file_get_contents($opcache), $m) ? (int) $m[1] : 128;
            $min = (int) config('services.health.min_opcache_mb', 256);
            if ($mb < $min) {
                $problems['opcache'] = "PHP OPcache of php 8.3 is {$mb} MB again (should be {$min}): it fills up and every page gets slower. "
                    ."Probably a PHP update by FastPanel; add opcache.memory_consumption={$min} to {$opcache} and restart fp2-php83-fpm.";
            }
        }

        return $problems;
    }

    private function mail(string $text): void
    {
        $emails = User::role('SuperAdmin')->whereNotNull('email')->pluck('email')->filter()->unique()->all();
        if ($emails === []) {
            Log::warning('health:check found a problem but no SuperAdmin email', ['problem' => $text]);

            return;
        }

        try {
            Mail::raw($text."\n\n— mynine.uz health check", fn ($message) => $message->to($emails)->subject('Mynine: needs attention'));
        } catch (\Throwable $e) {
            Log::warning('health:check mail failed', ['error' => $e->getMessage(), 'problem' => $text]);
        }
    }
}

<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

use GpsLab\WorkspaceAssistant\Coder\Ci\CiController;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Publication\LifecycleController;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationController;
use GpsLab\WorkspaceAssistant\Coder\Publication\PublicationRefused;
use GpsLab\WorkspaceAssistant\Env;
use GpsLab\WorkspaceAssistant\Log;

/**
 * Bounded standalone controller pass, driven by the Bot loop.
 *
 * The publication, lifecycle, CI and trusted-review controllers are composed once at startup and this
 * driver walks every controller-owned job (an `awaiting_action` job holding a publication request, a
 * `waiting_ci_review` job, and an `awaiting_action` job after escalation) towards its terminal state.
 * Each pass is capped by a job-count and a wall-clock budget because the loop is single-threaded and
 * GitHub calls block it; leftover work resumes on the next pass through the existing idempotency keys.
 *
 * Before every gated write the driver reclaims or extends the controller lease through
 * {@see Store::renewControllerLease()}, so a controller-owned job cannot hold the single worker slot
 * past `CODER_LEASE_SECONDS`. One job's failure is isolated and logged; a deterministic publication
 * refusal terminates the job immediately, and any other failure is retried only up to the configured
 * ceiling.
 */
final class ControllerDriver
{
    private float $lastPollAt = 0.0;
    /** @var \Closure():int */
    private readonly \Closure $clock;

    /** @param \Closure():int|null $clock */
    public function __construct(
        private readonly Store $store,
        private readonly ControllerConfig $config,
        private readonly IdentityRouter $clients,
        private readonly PublicationController $publication,
        private readonly LifecycleController $lifecycle,
        private readonly CiController $ci,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    /**
     * Compose the controllers once and return a driver, or null when coder routing is empty or a
     * configuration/startup-validation failure disables the pass. A failure is logged as an
     * operator-visible warning and never stops the rest of the Bot.
     */
    public static function fromEnv(Env $env, string $repository, string $stateDirectory, string $worktreeDirectory): ?self
    {
        $routing = Routing::fromEnv($env);
        if ($routing->coderRepositories() === []) {
            return null;
        }
        $store = new Store($stateDirectory);
        try {
            $controllers = Publication\ControllerFactory::fromEnv(
                $env, $store, $repository, $stateDirectory, $worktreeDirectory,
            );
        } catch (\Throwable $e) {
            $store->disconnect();
            Log::line('warning: coder controller pass disabled: '.$e->getMessage());

            return null;
        }

        return new self(
            $store,
            ControllerConfig::fromEnv($env),
            $controllers['clients'],
            $controllers['publication'],
            $controllers['lifecycle'],
            $controllers['ci'],
        );
    }

    /** Unix time of the next scheduled pass, or null when the explicit coder allowlist is empty. */
    public function pollDueAt(): ?int
    {
        if ($this->config->routing->coderRepositories() === []) {
            return null;
        }

        return (int) $this->lastPollAt + $this->config->pollSeconds;
    }

    /**
     * Drive at most the configured number of controller-owned jobs within the wall-clock budget.
     * Returns the number of jobs processed in this pass.
     */
    public function poll(): int
    {
        $now = ($this->clock)();
        if ($this->config->routing->coderRepositories() === [] || $now < $this->lastPollAt + $this->config->pollSeconds) {
            return 0;
        }
        $this->lastPollAt = $now;
        $deadline = $now + $this->config->tickBudgetSeconds;
        $processed = 0;
        foreach ($this->controllerJobs() as $job) {
            if ($processed >= $this->config->maxJobs || ($this->clock)() >= $deadline) {
                break;
            }
            ++$processed;
            try {
                $this->process($job, $deadline);
            } catch (\Throwable $e) {
                // One job never blocks another job or the Telegram loop. A transient failure is
                // retried on a later pass; the retry ceiling below turns exhaustion into a terminal state.
                Log::line("warning: coder controller job {$job['id']} failed: ".$e->getMessage());
                $this->retryOrTerminate($job, $e);
            }
        }

        return $processed;
    }

    /** @param array<string, mixed> $job */
    private function process(array $job, int $deadline): void
    {
        $request = $this->publicationRequest($job);
        // Renew the controller lease before every gated write and on every pass for polled jobs. This
        // also reclaims a lease that expired while the job waited, so the single worker slot cannot be
        // held past CODER_LEASE_SECONDS and an unrenewed lease still fails closed.
        $this->renew($job);

        if ($job['state'] === Store::AWAITING_ACTION) {
            if ($job['pull_request_number'] === null && ($job['diagnostics']['local_result']['kind'] ?? null) === 'publication_request') {
                $this->publish($request, $job, $deadline);

                return;
            }
            // An escalated `awaiting_action` keeps its publication request but has a PR; poll lifecycle
            // so a merged or closed PR still reaches its terminal state and releases the slot.
            $this->lifecycle->poll($request);

            return;
        }

        if ($job['state'] === Store::WAITING_CI_REVIEW) {
            if ($this->lifecycle->poll($request) !== null) {
                return;
            }
            $this->ci->poll($request);

            return;
        }
    }

    /** @param array<string, mixed> $job */
    private function publish(PublicationRequest $request, array $job, int $deadline): void
    {
        $repository = (string) $job['repository'];
        $number = $job['issue_number'];
        if (!is_int($number)) {
            throw new \RuntimeException('A standalone controller publication requires an issue.');
        }
        // The PR title comes from the current issue title; the body closes the issue.
        $issue = $this->clients->polling()->issue($repository, $number);
        $title = (string) ($issue['title'] ?? "Implement {$repository}#{$number}");
        $body = "Implements {$repository}#{$number}.\n\nCloses #{$number}";
        try {
            $this->publication->publish($request, $title, $body);
        } catch (PublicationRefused $e) {
            $this->refuse($request, $e->getMessage());

            return;
        }
    }

    /** @param array<string, mixed> $job */
    private function retryOrTerminate(array $job, \Throwable $e): void
    {
        $request = $this->publicationRequest($job);
        $this->store->recordRetry($job['id'], 'controller pass: '.$e->getMessage(), ['at' => ($this->clock)()]);
        $current = $this->store->job($job['id']);
        if ($current !== null && ($current['retry_count'] ?? 0) >= $this->config->maxAttempts) {
            $this->refuse($request, 'the controller publication retry ceiling was exhausted: '.$e->getMessage());
        }
    }

    /** A deterministic refusal ends in a terminal state: a safe comment, cancellation and cleanup. */
    private function refuse(PublicationRequest $request, string $reason): void
    {
        $this->renewFor($request);
        $this->publication->respond($request, 'The standalone coder publication was refused and the job was cancelled: '.$reason, true);
        $this->lifecycle->cancel($request, $reason);
    }

    /** @param array<string, mixed> $job */
    private function renew(array $job): void
    {
        $this->store->renewControllerLease(
            $job['id'], (int) $job['controller_worker_id'], $this->controllerToken($job), $this->config->leaseSeconds, ($this->clock)(),
        );
    }

    private function renewFor(PublicationRequest $request): void
    {
        $this->store->renewControllerLease(
            $request->jobId, $request->workerId, $this->controllerTokenFor($request), $this->config->leaseSeconds, ($this->clock)(),
        );
    }

    /** @param array<string, mixed> $job */
    private function controllerToken(array $job): string
    {
        return $this->store->controllerLease($job['id'], (int) $job['controller_worker_id'])['token']
            ?? throw new \RuntimeException('The coder job is not owned by the controller.');
    }

    private function controllerTokenFor(PublicationRequest $request): string
    {
        return $this->store->controllerLease($request->jobId, $request->workerId)['token']
            ?? throw new \RuntimeException('The coder job is not owned by the controller.');
    }

    /** @param array<string, mixed> $job */
    private function publicationRequest(array $job): PublicationRequest
    {
        $local = $job['diagnostics']['local_result'] ?? [];

        return new PublicationRequest(
            $job['id'],
            (string) ($local['run_id'] ?? ''),
            (string) $job['branch'],
            (string) $job['worktree'],
            (string) $job['current_head'],
            (string) $job['session_id'],
            (int) $job['worker_id'],
            '', // The worker lease token is never handed to the controller; it uses its own token.
            (int) ($local['lease_generation'] ?? 0),
        );
    }

    /** @return list<array<string, mixed>> controller-owned jobs, oldest first */
    private function controllerJobs(): array
    {
        $jobs = [];
        foreach ([Store::AWAITING_ACTION, Store::WAITING_CI_REVIEW] as $state) {
            foreach ($this->store->jobs($state) as $job) {
                if ($job['controller_worker_id'] !== null) {
                    $jobs[] = $job;
                }
            }
        }
        usort($jobs, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $jobs;
    }
}

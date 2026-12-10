<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Ci\CheckClassifier;
use GpsLab\WorkspaceAssistant\Coder\Ci\CiController;
use GpsLab\WorkspaceAssistant\Coder\Ci\Config as CiConfig;
use GpsLab\WorkspaceAssistant\Coder\Github\CredentialProviders;
use GpsLab\WorkspaceAssistant\Coder\Github\GhCliTransport;
use GpsLab\WorkspaceAssistant\Coder\Github\GithubClient;
use GpsLab\WorkspaceAssistant\Coder\Github\GithubTransport;
use GpsLab\WorkspaceAssistant\Coder\Github\IdentityRouter;
use GpsLab\WorkspaceAssistant\Coder\Github\NamedGithubClient;
use GpsLab\WorkspaceAssistant\Coder\Github\StartupValidation;
use GpsLab\WorkspaceAssistant\Coder\Review\Config as ReviewConfig;
use GpsLab\WorkspaceAssistant\Coder\Review\MentionReactor;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewController;
use GpsLab\WorkspaceAssistant\Coder\Review\ReviewTrust;
use GpsLab\WorkspaceAssistant\Coder\Routing;
use GpsLab\WorkspaceAssistant\Coder\Store;
use GpsLab\WorkspaceAssistant\Env;
use GpsLab\WorkspaceAssistant\Log;

/** Explicit controller composition. It starts no worker and configures no production OS user. */
final readonly class ControllerFactory
{
    /**
     * @param GithubTransport|null $transport test seam; defaults to the real `gh` transport
     *
     * @return array{publication:PublicationController, lifecycle:LifecycleController, ci:CiController, review:ReviewController, mentions:MentionReactor, labels:LabelReconciler, clients:IdentityRouter}
     */
    public static function fromEnv(Env $env, Store $store, string $repository, string $stateDirectory, string $worktreeDirectory, ?GithubTransport $transport = null): array
    {
        $config = Config::fromEnv($env);
        $transport ??= new GhCliTransport($repository);
        $clients = new IdentityRouter(
            new NamedGithubClient(
                $transport, CredentialProviders::fromEnv($env, $stateDirectory)['reviewer'], $config->requestTimeoutSeconds,
            ),
            CredentialProviders::coderClient($env, $stateDirectory, $transport, $config->requestTimeoutSeconds),
        );
        // Fail fast on actor aliasing and available read access. This is not a future-write proof.
        (new StartupValidation($clients))->validate(
            $env->require('CODER_INTAKE_AUTHOR'), Routing::fromEnv($env)->coderRepositories(),
        );
        // A non-fatal probe of the coder token's rerun capability, outside the fail-fast validation: a
        // failure is only a warning and never disables the lane.
        $rerunCapability = self::probeRerunCapability($clients->coder);
        $publication = new PublicationController($store, $clients, new DiffGuard($config->protectedPaths), $config);
        $reviewConfig = ReviewConfig::fromEnv($env);
        $trust = new ReviewTrust(
            $env->require('CODER_INTAKE_AUTHOR'),
            $clients->reviewer->selfLogin(),
            $clients->coder->selfLogin(),
            $reviewConfig->trustedHumans,
            ReviewTrust::COLD_REVIEWER,
        );
        $review = new ReviewController(
            $store,
            $clients,
            $publication,
            $trust,
            $reviewConfig,
        );

        return [
            'publication' => $publication,
            'lifecycle' => new LifecycleController(
                $store, $clients, $publication, new CleanupScheduler($store, $repository, $worktreeDirectory),
            ),
            'ci' => new CiController(
                $store, $clients, $publication, new CheckClassifier(), CiConfig::fromEnv($env), rerunCapability: $rerunCapability,
            ),
            'review' => $review,
            'mentions' => new MentionReactor($store, $clients, $trust),
            'labels' => new LabelReconciler($store, $clients, Routing::fromEnv($env)),
            'clients' => $clients,
        ];
    }

    /**
     * A non-fatal network probe: a failure yields `unknown` plus a warning, never disables the lane.
     * The capability is read once, at startup, so a change to the coder token's scopes is picked up
     * only after the bot is restarted.
     */
    private static function probeRerunCapability(GithubClient $coder): string
    {
        try {
            return CiController::resolveRerunCapability($coder->selfScopes());
        } catch (\Throwable $e) {
            Log::line('Coder rerun capability probe failed; treating rerun capability as unknown: '.$e->getMessage());

            return CiController::RERUN_UNKNOWN;
        }
    }
}

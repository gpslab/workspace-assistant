<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder\Publication;

use GpsLab\WorkspaceAssistant\Coder\Ci\CheckClassifier;
use GpsLab\WorkspaceAssistant\Coder\Ci\CiController;
use GpsLab\WorkspaceAssistant\Coder\Ci\Config as CiConfig;
use GpsLab\WorkspaceAssistant\Coder\Github\CredentialProviders;
use GpsLab\WorkspaceAssistant\Coder\Github\GhCliTransport;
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

/** Explicit controller composition. It starts no worker and configures no production OS user. */
final readonly class ControllerFactory
{
    /**
     * @param GithubTransport|null $transport test seam; defaults to the real `gh` transport
     *
     * @return array{publication:PublicationController, lifecycle:LifecycleController, ci:CiController, review:ReviewController, mentions:MentionReactor, labels:LabelReconciler, clients:IdentityRouter, validation:StartupValidation}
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
        // The trusted human is a configuration fact checkable without network, so an empty value still
        // fails fast (disabling the pass). The actor-alias, trusted-human and read-access checks are
        // deferred to the lazy {@see StartupValidation} so a transient outage never disables the pass
        // permanently. Composition makes no network call: the coder token's rerun capability is also
        // resolved lazily by {@see CiController::rerunCapability()}.
        $humanLogin = trim($env->require('CODER_INTAKE_AUTHOR'));
        if ($humanLogin === '') {
            throw new \RuntimeException('The trusted human GitHub login is required.');
        }
        $publication = new PublicationController($store, $clients, new DiffGuard($config->protectedPaths), $config);
        $reviewConfig = ReviewConfig::fromEnv($env);
        $trust = new ReviewTrust(
            $humanLogin,
            $clients,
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
                $store, $clients, $publication, new CheckClassifier(), CiConfig::fromEnv($env),
            ),
            'review' => $review,
            'mentions' => new MentionReactor($store, $clients, $trust),
            'labels' => new LabelReconciler($store, $clients, Routing::fromEnv($env)),
            'clients' => $clients,
            'validation' => new StartupValidation($clients, $humanLogin, Routing::fromEnv($env)->coderRepositories(), $reviewConfig->trustedHumans),
        ];
    }
}

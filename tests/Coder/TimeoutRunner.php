<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\AgentRunner;
use GpsLab\WorkspaceAssistant\RunAnswer;
use GpsLab\WorkspaceAssistant\RunnerState;
use GpsLab\WorkspaceAssistant\TurnRecord;

/** A minimal engine that reports a timeout, for the supervisor's timeout-branch tests. */
final class TimeoutRunner implements AgentRunner
{
    public function start(string $prompt, ?string $sessionId): void
    {
    }

    public function poll(): RunnerState
    {
        return RunnerState::Timeout;
    }

    public function result(): RunAnswer
    {
        throw new \RuntimeException('A timeout run has no result.');
    }

    public function kill(): void
    {
    }

    public function sessionId(): ?string
    {
        return null;
    }

    public function pid(): int
    {
        return (int) getmypid();
    }

    public function getProgressLines(): array
    {
        return [];
    }

    public function promptHash(): ?string
    {
        return null;
    }

    public function promptWarnings(): array
    {
        return [];
    }

    public function timeoutReason(): string
    {
        return 'The coder run timed out.';
    }

    public function diagnosticsPath(): ?string
    {
        return null;
    }

    public function actualModel(): ?string
    {
        return null;
    }

    public function turnRecord(): ?TurnRecord
    {
        return null;
    }
}

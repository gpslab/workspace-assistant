<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\AgentRunner;
use GpsLab\WorkspaceAssistant\RunAnswer;
use GpsLab\WorkspaceAssistant\RunnerState;
use GpsLab\WorkspaceAssistant\TurnRecord;

/** A minimal engine that finishes immediately with a fixed answer, for supervisor status tests. */
final class ErrorAnswerRunner implements AgentRunner
{
    public function __construct(private readonly RunAnswer $answer)
    {
    }

    public function start(string $prompt, ?string $sessionId): void
    {
    }

    public function poll(): RunnerState
    {
        return RunnerState::Done;
    }

    public function result(): RunAnswer
    {
        return $this->answer;
    }

    public function kill(): void
    {
    }

    public function sessionId(): ?string
    {
        return $this->answer->sessionId;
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
        return '';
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

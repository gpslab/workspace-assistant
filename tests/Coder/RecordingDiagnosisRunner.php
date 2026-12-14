<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Tests\Coder;

use GpsLab\WorkspaceAssistant\AgentRunner;
use GpsLab\WorkspaceAssistant\RunAnswer;
use GpsLab\WorkspaceAssistant\RunnerState;
use GpsLab\WorkspaceAssistant\TurnRecord;

/**
 * A local fake engine for the single-shot failure diagnosis. It records the diagnosis prompt (so a test
 * can prove the diagnosis pass actually ran) and returns a fixed {@see RunAnswer}.
 */
final class RecordingDiagnosisRunner implements AgentRunner
{
    public function __construct(
        private readonly string $logDir,
        private readonly RunAnswer $answer,
    ) {
    }

    public function start(string $prompt, ?string $sessionId): void
    {
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0700, true);
        }
        file_put_contents($this->logDir.'/diagnosis-prompts.log', json_encode([
            'prompt' => $prompt, 'session_id' => $sessionId,
        ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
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

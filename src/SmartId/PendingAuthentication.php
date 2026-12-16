<?php

namespace App\SmartId;

use Sk\SmartId\Enum\FlowType;
use Sk\SmartId\Session\SessionStatus;

final class PendingAuthentication
{
    public const SESSION_KEY = 'smart_id.pending_authentication';

    public function __construct(
        public readonly AuthenticationFlow $flow,
        public readonly string $sessionId,
        public readonly string $rpChallenge,
        public readonly string $interactionsBase64,
        public readonly float $startedAt,
        public readonly ?string $verificationCode = null,
        public readonly ?string $sessionToken = null,
        public readonly ?string $sessionSecret = null,
        public readonly ?string $deviceLinkBase = null,
        public readonly ?string $callbackUrl = null,
        public readonly ?string $callbackToken = null,
        private ?SessionStatus $completedStatus = null,
    ) {
    }

    public function elapsedSeconds(): int
    {
        return max(0, (int) floor(microtime(true) - $this->startedAt));
    }

    public function complete(SessionStatus $status): void
    {
        $this->completedStatus = $status;
    }

    public function isCompleted(): bool
    {
        return null !== $this->completedStatus;
    }

    public function getCompletedStatus(): ?SessionStatus
    {
        return $this->completedStatus;
    }

    public function wasConfirmedOnThisDevice(): bool
    {
        $flowType = FlowType::fromString((string) $this->completedStatus?->getSignature()?->getFlowType());

        return FlowType::WEB2APP === $flowType || FlowType::APP2APP === $flowType;
    }
}

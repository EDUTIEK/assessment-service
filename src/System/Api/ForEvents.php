<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\System\Api;

use Edutiek\AssessmentService\System\EventHandling\ObserverFactory;
use Edutiek\AssessmentService\System\EventHandling\Observer;

readonly class ForEvents implements ObserverFactory
{
    public function __construct(
        private Internal $internal
    ) {
    }

    public function assessmentObserver(int $ass_id, int $user_id): ?Observer
    {
        return null;
    }

    public function systemObserver(int $user_id): ?Observer
    {
        return $this->internal->systemObserver();
    }
}

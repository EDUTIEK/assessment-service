<?php

namespace Edutiek\AssessmentService\Assessment\EventHandling;

use Edutiek\AssessmentService\Assessment\WritingTask\FullService as WritingTaskService;
use Edutiek\AssessmentService\System\EventHandling\Handler;
use Edutiek\AssessmentService\System\EventHandling\Event;
use Edutiek\AssessmentService\System\EventHandling\Events\CorrectionStatusChanged;
use Edutiek\AssessmentService\Assessment\Data\CorrectionStatus;

class OnCorrectionStatusChanged implements Handler
{
    public function __construct(
        private WritingTaskService $writing_task_service
    ) {}

    public static function events(): array
    {
        return [CorrectionStatusChanged::class];
    }

    /**
     * @param CorrectionStatusChanged $event
     * @return void
     */
    public function handle(Event $event): void
    {
        if($event->getNewCorrectionStatus() !== CorrectionStatus::FINALIZED &&
            $event->getOldCorrectionStatus() === CorrectionStatus::FINALIZED) {
            $this->writing_task_service->removeCorrectionFilesByWriterId($event->getWriterId());
        }
    }
}
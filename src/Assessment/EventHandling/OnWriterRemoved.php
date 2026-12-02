<?php

namespace Edutiek\AssessmentService\Assessment\EventHandling;

use Edutiek\AssessmentService\Assessment\Data\Repositories;
use Edutiek\AssessmentService\System\EventHandling\Event;
use Edutiek\AssessmentService\System\EventHandling\Events\WriterRemoved;
use Edutiek\AssessmentService\System\EventHandling\Handler;
use Edutiek\AssessmentService\Assessment\WritingTask\FullService as WritingTaskService;

/**
 * Handle the removal of a writer from an assessment
 * - delete the alerts sent the writer
 */
readonly class OnWriterRemoved implements Handler
{
    public static function events(): array
    {
        return [WriterRemoved::class];
    }

    public function __construct(
        private Repositories $repos,
        private WritingTaskService $writing_task_service,
    ) {
    }

    /**
     * @param WriterRemoved $event
     */
    public function handle(Event $event): void
    {
        foreach ($this->repos->alert()->allByAssIdAndWriterId(
            $event->getAssId(),
            $event->getWriterId()
        ) as $alert
        ) {
            $this->repos->alert()->delete($alert->getId());
        }
        $this->writing_task_service->removeWritingTasksByWriterId($event->getWriterId());
        $this->repos->writerClient()->deleteByWriterId($event->getWriterId());
    }
}

<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\Assessment\WritingTask;

use Edutiek\AssessmentService\Assessment\Data\WritingTask;
use Edutiek\AssessmentService\Assessment\Writer\ReadService as WriterService;
use Edutiek\AssessmentService\Assessment\TaskInterfaces\TaskManager;
use Edutiek\AssessmentService\Assessment\Data\Repositories;

class Service implements FullService
{
    private ?array $task_ids = null;
    private ?array $writer_ids = null;

    public function __construct(
        private readonly int $ass_id,
        private readonly TaskManager $tasks,
        private readonly WriterService $writers,
        private Repositories $repos
    ) {
    }

    public function getAll(): array
    {
        return $this->getByWriterIds($this->writerIds());
    }

    public function getByWriterIds(array|int $writer_ids): array
    {
        if(!is_array($writer_ids)) {
            $writer_ids = [$writer_ids];
        }

        $allowed_writer_ids = $this->writerIds();

        $writer_ids = array_intersect($writer_ids, $allowed_writer_ids);

        $writing_tasks = $this->repos->writingTask()->allByWriterIdsAndAssId($writer_ids, $this->ass_id);
        $existing = [];
        foreach ($writing_tasks as $wt) {
            $existing[$wt->getWriterId() . ':' . $wt->getTaskId()] = true;
        }

        foreach ($writer_ids as $writer_id) {
            foreach ($this->taskIds() as $task_id) {
                if (!isset($existing[$writer_id . ':' . $task_id])) {
                    $writing_task = $this->repos->writingTask()->new()->setWriterId($writer_id)->setTaskId($task_id);
                    $this->repos->writingTask()->save($writing_task);
                    $writing_tasks[] = $writing_task;
                }
            }
        }

        return $writing_tasks;
    }

    private function writerIds(): array
    {
        return $this->writer_ids ?? $this->writers->allIds();
    }

    private function taskIds(): array
    {
        return $this->task_ids ?? $this->tasks->allIds();
    }
}

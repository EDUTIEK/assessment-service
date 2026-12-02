<?php

namespace Edutiek\AssessmentService\Assessment\Data;

readonly class WriterTaskKey
{
    public function __construct(
        private int $writer_id,
        private int $task_id
    ) { }

    public function getWriterId(): int
    {
        return $this->writer_id;
    }

    public function getTaskId(): int
    {
        return $this->task_id;
    }
}
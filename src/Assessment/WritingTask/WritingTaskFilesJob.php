<?php

namespace Edutiek\AssessmentService\Assessment\WritingTask;

use ILIAS\Plugin\LongEssayAssessment\Assessment\Data\Writer;
use Edutiek\AssessmentService\Assessment\Data\WritingTask;

readonly class WritingTaskFilesJob
{
    public function __construct(
        private Writer $writer,
        private WritingTask $writing_task
    ) {
    }

    public function getWriter(): Writer
    {
        return $this->writer;
    }

    public function getWritingTask(): WritingTask
    {
        return $this->writing_task;
    }

    public function needsWritingFile(): bool
    {
        return $this->writer->isAuthorized() && empty($this->writing_task->getWritingFile());
    }
    public function needsCorrectionFile(): bool
    {
        return $this->writer->isCorrectionFinalized() && empty($this->writing_task->getCorrectionFile());
    }
}
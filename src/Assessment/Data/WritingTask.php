<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\Assessment\Data;

/**
 * Representation of a task to be done by a writer
 * Currently all task of an assesment need to be done by all writers
 */
abstract class WritingTask
{
    abstract public function getId(): int;
    abstract public function getWriterId(): int;

    abstract public function getTaskId(): int;

    abstract public function getWritingFile(): ?string;

    abstract public function getCorrectionFile(): ?string;
    abstract public function setWriterId(int $writer_id): self;

    abstract public function setTaskId(int $task_id): self;

    abstract public function setWritingFile(?string $writing_file): void;

    abstract public function setCorrectionFile(?string $correction_file): void;

}

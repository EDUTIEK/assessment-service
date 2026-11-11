<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\Assessment\WritingTask;

use Edutiek\AssessmentService\Assessment\Data\WritingTask;

interface FullService
{
    /**
     * @return WritingTask[]
     */
    public function getAll(): array;

    /**
     * @return WritingTask[]
     */
    public function getByWriterIds(array $writer_ids): array;
}

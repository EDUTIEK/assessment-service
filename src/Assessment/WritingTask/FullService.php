<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\Assessment\WritingTask;

use Edutiek\AssessmentService\Assessment\Data\WritingTask;
use Edutiek\AssessmentService\Assessment\Data\WriterTaskKey;

interface FullService
{
    /**
     * @return WritingTask[]
     */
    public function getAll(): array;

    /**
     * Returns WritingsTasks whos files could be prepared
     * @return WritingTaskFilesJob[]
     */
    public function getReadyForCronJobs(): array;
    /**
     * @var int[] $writer_ids
     * @return WritingTask[]
     */
    public function getByWriterIds(array $writer_ids): array;

    /**
     * @param WriterTaskKey[] $keys
     * @return WritingTask[]
     */
    public function getByKeys(array $keys): array;
    public function removeWritingTasksByWriterId(int $writer_id): void;
    public function removeAllWritingTasks(): void;
    public function removeAllCorrectionFiles(): void;
    public function removeAllWritingFiles(): void;
    public function removeAllFiles(): void;
    /** @var WritingTask[] $writing_tasks */
    public function removeWritingFilesByWriterId(int $writer_id): void;
    /** @var WritingTask[] $writing_tasks */
    public function removeCorrectionFilesByWriterId(int $writer_id): void;
    public function addWritingFile(WritingTask $task, string $file, ?string $pdf_settings_version): void;
    public function addCorrectionFile(WritingTask $task, string $file, ?string $pdf_settings_version): void;

}

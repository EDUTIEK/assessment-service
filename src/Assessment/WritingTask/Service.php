<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\Assessment\WritingTask;

use Edutiek\AssessmentService\Assessment\Data\WritingTask;
use Edutiek\AssessmentService\Assessment\Writer\ReadService as WriterService;
use Edutiek\AssessmentService\Assessment\TaskInterfaces\TaskManager;
use Edutiek\AssessmentService\Assessment\Data\Repositories;
use Edutiek\AssessmentService\System\File\Storage;
use ILIAS\Plugin\LongEssayAssessment\Assessment\Data\Writer;
use Edutiek\AssessmentService\Assessment\Data\WriterTaskKey;

class Service implements FullService
{
    private ?array $task_ids = null;
    private ?array $writer_ids = null;

    public function __construct(
        private readonly int $ass_id,
        private readonly TaskManager $tasks,
        private readonly Storage $storage,
        private Repositories $repos
    ) {
    }

    public function getAll(): array
    {
        return $this->getByWriterIds($this->writerIds());
    }


    public function getByWriterIds(array|int $writer_ids): array
    {
        if (!is_array($writer_ids)) {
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

    /**
     * @ineritDoc
     */
    public function getByKeys(array $keys): array
    {
        $writer_ids = [];
        $writer_task_keys = [];
        foreach ($keys as $key) {
            $writer_id = $key->getWriterId();
            $writer_ids[] = $writer_id;
            $writer_task_keys[$writer_id . ':' . $key->getTaskId()] = true;
        }

        return array_filter(
            $this->getByWriterIds($writer_ids),
            fn (WritingTask $task) => isset($writer_task_keys[$task->getWriterId() . ':' . $task->getTaskId()])
        );
    }

    private function writerIds(): array
    {
        return $this->writer_ids ?? $this->repos->writer()->idsByAssId($this->ass_id);
    }

    private function taskIds(): array
    {
        return $this->task_ids ?? $this->tasks->allIds();
    }

    /** @inheritDoc */
    public function removeWritingTasksByWriterId(int $writer_id): void
    {
        $writing_tasks = $this->repos->writingTask()->allByWriterIdsAndAssId([$writer_id], $this->ass_id);

        $this->removeWritingFiles($writing_tasks);
        $this->removeCorrectionFiles($writing_tasks);

        $this->repos->writingTask()->deleteByWriterId($writer_id);
    }

    /** @inheritDoc */
    public function removeAllWritingTasks(): void
    {
        $writing_tasks = $this->repos->writingTask()->allByWriterIdsAndAssId($this->writerIds(), $this->ass_id);

        $this->removeWritingFiles($writing_tasks);
        $this->removeCorrectionFiles($writing_tasks);

        $this->repos->writingTask()->deleteByAssId($this->ass_id);
    }

    public function removeAllCorrectionFiles(): void
    {
        $writing_tasks = $this->repos->writingTask()->allByWriterIdsAndAssId($this->writerIds(), $this->ass_id);
        $this->removeCorrectionFiles($writing_tasks);
    }

    public function removeAllWritingFiles(): void
    {
        $writing_tasks = $this->repos->writingTask()->allByWriterIdsAndAssId($this->writerIds(), $this->ass_id);
        $this->removeWritingFiles($writing_tasks);
    }

    public function removeWritingFilesByWriterId(int $writer_id): void
    {
        $writing_tasks = $this->repos->writingTask()->allByWriterIdsAndAssId([$writer_id], $this->ass_id);
        $this->removeWritingFiles($writing_tasks);
    }

    public function removeCorrectionFilesByWriterId(int $writer_id): void
    {
        $writing_tasks = $this->repos->writingTask()->allByWriterIdsAndAssId([$writer_id], $this->ass_id);
        $this->removeCorrectionFiles($writing_tasks);
    }

    public function removeAllFiles(): void
    {
        if ($this->ass_id === 0) {
            $writing_files = $this->repos->writingTask()->all();
        } else {
            $writing_tasks = $this->repos->writingTask()->allByWriterIdsAndAssId($this->writerIds(), $this->ass_id);
        }

        $this->removeFiles($writing_files);
    }

    /** @var WritingTask[] $writing_tasks */
    private function removeWritingFiles(array $writing_tasks): void
    {
        foreach ($writing_tasks as $writing_task) {
            if (!empty($writing_task->getWritingFile())) {
                $this->storage->deleteFile($writing_task->getWritingFile());
                $writing_task->setWritingFile(null);
                $this->repos->writingTask()->save($writing_task);
            }
        }
    }

    /** @var WritingTask[] $writing_tasks */
    private function removeCorrectionFiles(array $writing_tasks): void
    {
        foreach ($writing_tasks as $writing_task) {
            if (!empty($writing_task->getCorrectionFile())) {
                $this->storage->deleteFile($writing_task->getCorrectionFile());
                $writing_task->setCorrectionFile(null);
                $this->repos->writingTask()->save($writing_task);
            }
        }
    }

    /** @var WritingTask[] $writing_tasks */
    private function removeFiles(array $writing_tasks): void
    {
        foreach ($writing_tasks as $writing_task) {
            if (!empty($writing_task->getCorrectionFile())) {
                $this->storage->deleteFile($writing_task->getCorrectionFile());
                $writing_task->setCorrectionFile(null);
            }
            if (!empty($writing_task->getWritingFile())) {
                $this->storage->deleteFile($writing_task->getWritingFile());
                $writing_task->setWritingFile(null);
            }
            $this->repos->writingTask()->save($writing_task);
        }
    }

    public function addWritingFile(WritingTask $task, string $file, ?string $pdf_settings_version): void
    {
        if ($file === $task->getWritingFile()) {
            return;
        }

        $recent_pdf_settings_version = $this->repos->pdfSettings()->oneSettingsVersion($this->ass_id);

        //The pdf settings have changed. Do not save obsolete files.
        if ($recent_pdf_settings_version !== $pdf_settings_version) {
            return;
        }

        $persisting_file = $this->persistFile($file);

        $this->removeWritingFiles([$task]);

        $task->setWritingFile($persisting_file);
        $this->repos->writingTask()->save($task);
    }

    public function addCorrectionFile(WritingTask $task, string $file, ?string $pdf_settings_version): void
    {
        if ($file === $task->getCorrectionFile()) {
            return;
        }

        $recent_pdf_settings_version = $this->repos->pdfSettings()->oneSettingsVersion($this->ass_id);

        //The pdf settings have changed. Do not save obsolete files.
        if ($recent_pdf_settings_version !== $pdf_settings_version) {
            return;
        }

        $persisting_file = $this->persistFile($file);

        $this->removeCorrectionFiles([$task]);

        $task->setCorrectionFile($persisting_file);
        $this->repos->writingTask()->save($task);
    }

    private function persistFile(string $file): string
    {
        $stream = $this->storage->getFileStream($file);
        $id = $this->storage->saveFile(
            $stream,
            $info ?? $this->storage->newInfo()
                                   ->setMimeType('application/pdf')
                                   ->setFileName('file.pdf')
        )->getId();

        return $id;
    }

    /**
     * @return WritingTaskFilesJob[]
     */
    public function getReadyForCronJobs(): array
    {
        /** @var Writer[] $writers */
        $writers = [];

        foreach ($this->repos->writer()->allByAssId($this->ass_id) as $writer) {
            if ($writer->isCorrectionFinalized() || $writer->isAuthorized()) {
                $writers[$writer->getId()] = $writer;
            }
        }

        if (empty($writers)) {
            return [];
        }

        $jobs =  array_map(
            fn (WritingTask $writing_task) => new WritingTaskFilesJob($writers[$writing_task->getWriterId()], $writing_task),
            $this->getByWriterIds(array_map(fn (Writer $writer) => $writer->getId(), $writers))
        );

        return array_filter(
            $jobs,
            fn (WritingTaskFilesJob $job) => $job->needsCorrectionFile() || $job->needsWritingFile()
        );
    }
}

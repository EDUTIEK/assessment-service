<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\Assessment\BackgroundTask;

use Edutiek\AssessmentService\Assessment\Data\ExportType;
use Edutiek\AssessmentService\System\BackgroundTask\ComponentManager;
use Edutiek\AssessmentService\System\BackgroundTask\FullService as BackgroundTasks;
use Edutiek\AssessmentService\System\File\Storage as Storage;
use Edutiek\AssessmentService\Assessment\Export\FileNameBuilder;
use Edutiek\AssessmentService\Assessment\Data\WritingTask;
use Edutiek\AssessmentService\Assessment\Api\Internal;
use Edutiek\AssessmentService\System\BackgroundTask\ComponentJob;

readonly class Service implements ComponentManager, FullService
{
    public function __construct(
        private int $ass_id,
        private int $context_id,
        private int $user_id,
        private FileNameBuilder $filenames,
        private BackgroundTasks $manager,
        private Storage $storage,
        private Internal $internal,
    ) {
    }

    public function createDocumentation(): void
    {
        $this->create(
            $this->filenames->build(ExportType::DOCUMENTATION, '.zip'),
            CreateDocumentation::class,
            []
        );
    }

    /**
     * @param WritingTask[] $writings
     */
    public function downloadWritings(array $writings, bool $anonymous, string $filename): void
    {
        $ids = [];
        foreach ($writings as $writing) {
            $ids[] = [$writing->getWriterId(), $writing->getTaskId()];
        }

        $this->create(
            $this->filenames->build(ExportType::WRITINGS, '.zip'),
            DownloadWritings::class,
            [$ids, $anonymous, $filename]
        );
    }

    /**
     * @param WritingTask[] $writings
     */
    public function downloadCorrections(array $writings, bool $anonymous_writer, bool $anonymous_corrector, string $filename): void
    {
        $ids = [];
        foreach ($writings as $writing) {
            $ids[] = [$writing->getWriterId(), $writing->getTaskId()];
        }

        $this->create(
            $this->filenames->build(ExportType::CORRECTIONS, '.zip'),
            DownloadCorrections::class,
            [$ids, $anonymous_writer, $anonymous_corrector, $filename]
        );
    }

    public function create(string $title, string $job, array $args): void
    {
        $this->manager->create($title, 'assessment', $job, [$this->ass_id, $this->user_id], [$this->context_id], $args);
    }

    public function run(string $job, array $args): ?string
    {
        return $this->getJob($job)?->run($args);
    }

    private function getJob(string $job): ?ComponentJob
    {
        switch ($job) {
            case CreateDocumentation::class:
                return new CreateDocumentation(
                    $this->internal->documentationExport($this->ass_id, $this->context_id, $this->user_id)
                );

            case DownloadWritings::class:
                return new DownloadWritings(
                    $this->internal->writingTask($this->ass_id, $this->user_id),
                    $this->internal->pdfCreation($this->ass_id, $this->context_id, $this->user_id),
                    $this->storage
                );

            case DownloadCorrections::class:
                return new DownloadCorrections(
                    $this->internal->writingTask($this->ass_id, $this->user_id),
                    $this->internal->pdfCreation($this->ass_id, $this->context_id, $this->user_id),
                    $this->storage
                );
            default:
                return null;
        }
    }
}

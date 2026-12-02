<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\Assessment\BackgroundTask;

use Edutiek\AssessmentService\System\BackgroundTask\ComponentJob;
use Edutiek\AssessmentService\System\File\Storage as Storage;
use Edutiek\AssessmentService\Assessment\PdfCreation\FullService as PdfCreation;
use Edutiek\AssessmentService\Assessment\Data\WritingTask;
use Edutiek\AssessmentService\Assessment\Data\WriterTaskKey;
use Edutiek\AssessmentService\Assessment\WritingTask\FullService as WritingTaskService;

readonly class DownloadWritings implements ComponentJob
{
    public function __construct(
        private WritingTaskService $writing_task,
        private PdfCreation $pdf_creation,
        private Storage $storage
    ) {
    }

    public static function withDownload(): bool
    {
        return true;
    }

    public static function allowDelete(): bool
    {
        return true;
    }

    public function run($args): ?string
    {
        $ids = (array) $args[0];
        $anonymous_writer = (bool) $args[1];
        $filename = (string) $args[2];

        $keys = [];
        foreach ($ids as $pair) {
            $keys[] = new WriterTaskKey($pair[0], $pair[1]);
        }

        $writings = $this->writing_task->getByKeys($keys);

        $id = $this->pdf_creation->createWritingZip($writings, $anonymous_writer);
        $this->storage->updateFileInfo(
            $this->storage->newInfo()
             ->setId($id)
             ->setFileName($filename)
        );
        return $id;
    }
}

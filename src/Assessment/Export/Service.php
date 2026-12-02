<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\Assessment\Export;

use Edutiek\AssessmentService\Assessment\Data\WritingTask;
use Edutiek\AssessmentService\Assessment\BackgroundTask\FullService as BackgroundTaskService;
use Edutiek\AssessmentService\Assessment\PdfCreation\PdfPurpose;
use Edutiek\AssessmentService\Assessment\PdfCreation\FullService as PdfCreation;
use Edutiek\AssessmentService\Assessment\LogEntry\FullService as LogEntryService;
use Edutiek\AssessmentService\System\File\Disposition;
use Edutiek\AssessmentService\System\File\Storage as FileStorage;
use Edutiek\AssessmentService\System\File\Delivery as FileDelivery;
use Edutiek\AssessmentService\System\Language\FullService as Language;
use Edutiek\AssessmentService\Assessment\Data\Repositories;
use Edutiek\AssessmentService\Assessment\Data\ExportSettings;
use Edutiek\AssessmentService\Assessment\Data\ExportType;
use Edutiek\AssessmentService\Assessment\Data\ExportFile;
use SplFileInfo;
use Edutiek\AssessmentService\System\Data\Result;

class Service implements FullService
{
    private ?array $task_ids = null;
    private ?array $writer_ids = null;

    public function __construct(
        private int $ass_id,
        private Repositories $repos,
        private PdfCreation $pdf,
        private BackgroundTaskService $background_tasks,
        private FileStorage $storage,
        private FileDelivery $delivery,
        private ResultsExport $results,
        private FilenameBuilder $filenames,
        private LogEntryService $log,
        private Language $language
    ) {
    }

    /**
     * @param WritingTask[] $writings
     */
    public function downloadWritings(
        array $writings,
        bool $anonymous,
        Disposition $disposition = Disposition::ATTACHMENT
    ): bool {
        if(empty($writings)) {
            return false;
        }

        $writings_prepared =
            (!$anonymous)
                ? count(array_filter($writings, fn (WritingTask $wt) => $this->storage->hasFile($wt->getWritingFile())))
                : 0 ;
        $writings_to_generate = count($writings) - $writings_prepared;

        if ($writings_to_generate > 1) {
            $this->background_tasks->downloadWritings(
                $writings,
                $anonymous,
                $this->filenames->build(ExportType::WRITINGS, '.zip')
            );
            return true;
        }

        if(count($writings) > 1) {
            $file_id = $this->pdf->createWritingZip($writings, $anonymous);
            $file_info = $this->storage
                ->newInfo()
                ->setId($file_id)
                ->setFileName($this->filenames->build(ExportType::WRITINGS, '.zip', null, null))
                ->setDisposable(true);

        } else {
            $wt = reset($writings);

            $file_id = $this->pdf->createWritingPdf($wt, $anonymous);
            $file_info = $this->storage->newInfo()
                                       ->setId($file_id)
                                       ->setFileName($this->filenames->build(ExportType::WRITING, '.pdf', $wt->getTaskId(), $wt->getWriterId()))
                                       ->setMimeType('application/pdf')
                                       ->setDisposable(true);
        }

        $this->delivery->sendFile($file_id, $disposition, $file_info);
        return false;
    }

    /**
     * @param WritingTask[] $writings
     */
    public function downloadCorrections(
        array $writings,
        bool $anonymous_writer,
        bool $anonymous_corrector,
        Disposition $disposition = Disposition::ATTACHMENT
    ): bool {
        if(empty($writings)) {
            return false;
        }

        $corrections_prepared =
            (!$anonymous_writer && !$anonymous_corrector)
                ? count(array_filter($writings, fn (WritingTask $wt) => $this->storage->hasFile($wt->getCorrectionFile())))
                : 0 ;
        $corrections_to_generate = count($writings) - $corrections_prepared;


        if ($corrections_to_generate > 1) {
            $this->background_tasks->downloadCorrections(
                $writings,
                $anonymous_writer,
                $anonymous_corrector,
                $this->filenames->build(ExportType::CORRECTIONS, '.zip')
            );
            return true;
        }

       if(count($writings) > 1) {
           $file_id = $this->pdf->createCorrectionZip($writings, $anonymous_writer, $anonymous_corrector);
           $file_info = $this->storage
               ->newInfo()
               ->setId($file_id)
               ->setFileName($this->filenames->build(ExportType::CORRECTIONS, '.zip', null, null))
               ->setDisposable(true);

       } else {
           $wt = reset($writings);

           $file_id = $this->pdf->createCorrectionPdf(
               $wt,
               $anonymous_writer,
               $anonymous_corrector
           );
           $file_info = $this->storage->newInfo()
                                      ->setId($file_id)
                                      ->setFileName($this->filenames->build(ExportType::CORRECTION, '.pdf', $wt->getTaskId(), $wt->getWriterId()))
                                      ->setMimeType('application/pdf')
                                      ->setDisposable(true);
       }

        $this->delivery->sendFile($file_id, $disposition, $file_info);
        return false;
    }

    public function downloadReport(): void
    {
        $file_id = $this->pdf->createCorrectionReport();
        $file_info = $this->storage->newInfo()
            ->setId($file_id)
            ->setFileName($this->filenames->build(ExportType::REPORTS, '.pdf'))
            ->setMimeType('application/pdf')
            ->setDisposable(true);

        $this->delivery->sendFile($file_id, Disposition::ATTACHMENT, $file_info);
    }

    public function getSettings(): ExportSettings
    {
        return $this->repos->exportSettings()->one($this->ass_id) ?? $this->repos->exportSettings()->new()->setAssId($this->ass_id);
    }

    public function saveSettings(ExportSettings $settings)
    {
        $this->repos->exportSettings()->save($settings);
    }

    public function createFile(ExportType $type): Result
    {
        $file_id = '';
        switch ($type) {
            case ExportType::DOCUMENTATION:
                $this->background_tasks->createDocumentation();
                return new Result(true, $this->language->txt('export_create_in_background'));

            case ExportType::HASHES:
                return new Result(false, $this->language->txt('export_hash_not_single'));

            case ExportType::RESULTS:
                $file_id = $this->results->create();
                break;

            case ExportType::LOG:
                $file_id = $this->log->export();
                $this->storage->updateFileInfo($this->storage->getFileInfo($file_id)
                    ->setFileName($this->filenames->build(ExportType::LOG, '.csv'))
                    ->setMimeType('text/csv'));
                break;

            case ExportType::REPORTS:
                $file_id = $this->pdf->createCorrectionReport();
                $this->storage->updateFileInfo($this->storage->getFileInfo($file_id)
                    ->setFileName($this->filenames->build(ExportType::REPORTS, '.pdf'))
                    ->setMimeType('application/pdf'));
                break;
        }

        if (!empty($file_id)) {
            $file = $this->repos->exportFile()->new()
                                ->setAssId($this->ass_id)
                                ->setFileId($file_id)
                                ->setType($type);
            $this->repos->exportFile()->save($file);

            return new Result(true);
        }

        return new Result(false);
    }

    public function getFiles(): array
    {
        return $this->repos->exportFile()->allByAssId($this->ass_id);
    }

    public function getFilesByIds(array $file_ids): array
    {
        return $this->repos->exportFile()->allByAssIdAndFileIds($this->ass_id, $file_ids);
    }

    /**
     * @param string[] $file_ids
     * @return \SplFileInfo[]
     */
    public function getFilesInfos(array $file_ids): array
    {
        $infos = [];
        foreach ($this->getFilesByIds($file_ids) as $file) {
            $infos[] = new SplFileInfo($this->storage->getReadablePath($file->getFileId()));
        }
        return $infos;
    }

    public function deleteFile(ExportFile $file): void
    {
        if ($this->repos->exportFile()->hasByAssIdAndFileId($this->ass_id, $file->getFileId())) {
            $this->repos->exportFile()->delete($file->getId());
            $this->storage->deleteFile($file->getFileId());
        }
    }

    public function downloadFile(ExportFile $file): void
    {
        if ($this->repos->exportFile()->hasByAssIdAndFileId($this->ass_id, $file->getFileId())) {
            $this->delivery->sendFile($file->getFileId(), Disposition::ATTACHMENT);
        }
    }
}

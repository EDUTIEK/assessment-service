<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\Assessment\PdfCreation;

use Edutiek\AssessmentService\Assessment\Api\ApiException;
use Edutiek\AssessmentService\Assessment\Api\ComponentApiFactory;
use Edutiek\AssessmentService\Assessment\Data\ExportType;
use Edutiek\AssessmentService\Assessment\Data\PdfConfig;
use Edutiek\AssessmentService\Assessment\Data\PdfFormat;
use Edutiek\AssessmentService\Assessment\Data\PdfSettings;
use Edutiek\AssessmentService\Assessment\Data\Repositories;
use Edutiek\AssessmentService\Assessment\Data\WritingTask;
use Edutiek\AssessmentService\Assessment\Properties\ReadService as PropetiesReadService;
use Edutiek\AssessmentService\Assessment\Writer\ReadService as WriterService;
use Edutiek\AssessmentService\Assessment\TaskInterfaces\TaskReader as TasksReadService;
use Edutiek\AssessmentService\Assessment\Export\FileNameBuilder;
use Edutiek\AssessmentService\System\Config\ReadService as ConfigService;
use Edutiek\AssessmentService\System\File\Storage as FileStorage;
use Edutiek\AssessmentService\System\Language\FullService as Language;
use Edutiek\AssessmentService\System\PdfCreator\Options;
use Edutiek\AssessmentService\System\PdfProcessing\FullService as PdfProcessingService;
use Edutiek\AssessmentService\System\User\ReadService as UserService;
use ZipArchive;
use Edutiek\AssessmentService\Assessment\WritingTask\FullService as WritingTaskService;
use Edutiek\AssessmentService\Assessment\PdfSettings\FullService as PdfSettingsService;

class Service implements FullService
{
    private PdfSettings $pdf_settings;

    public function __construct(
        private int $ass_id,
        private int $context_id,
        private int $user_id,
        private ComponentApiFactory $apis,
        private WriterService $writers,
        private Repositories $repos,
        private PdfSettingsService $pdf_settings_service,
        private PdfProcessingService $processor,
        private ConfigService $config,
        private FileStorage $storage,
        private Language $lang,
        private UserService $users,
        private TasksReadService $tasks,
        private PropetiesReadService $properties,
        private WritingTaskService $writing_task_service,
        private CorrectionReport $correction_report,
        private FileNameBuilder $filenames,
    ) {
        $this->pdf_settings = $this->pdf_settings_service->get();
    }

    public function newConfig(): PdfConfig
    {
        return $this->repos->pdfConfig()->new();
    }

    public function getAllConfig(): array
    {
        return $this->repos->pdfConfig()->allByAssId($this->ass_id);
    }

    public function saveConfig(PdfConfig $config): void
    {
        if ($config->getAssId() !== $this->ass_id) {
            throw new ApiException("wrong ass_id", ApiException::ID_SCOPE);
        }
        $this->repos->pdfConfig()->save($config);
    }

    public function getSortedParts(PdfPurpose $purpose): array
    {
        $configs = [];
        $max = 0;
        foreach ($this->repos->pdfConfig()->allByAssIdAndPurpose($this->ass_id, $purpose->value) as $config) {
            $configs[$config->getComponent()][$config->getKey()] = $config;
            $max = max($max, $config->getPosition());
        }

        $parts = [];
        foreach ($this->apis->components($this->ass_id, $this->user_id) as $component) {
            foreach ($this->getProvider($component, $purpose, false, false)?->getAvailableParts() ?? [] as $part) {
                $config = $configs[$part->getComponent()][$part->getKey()] ?? null;
                /** @var PdfConfig $config */
                if ($config !== null) {
                    $part->setIsActive($config->getIsActive());
                    $part->setPosition($config->getPosition());
                } else {
                    $part->setIsActive(true);
                    $part->setPosition($max++);
                }
                $parts[sprintf('part_%04d_%s_%s', $part->getPosition(), $part->getComponent(), $part->getKey())] = $part;
            }
        }
        sort($parts);
        return array_values($parts);
    }

    /**
     * Save the activation and sorting
     * @param PdfConfigPart[] $parts
     */
    public function saveSortedParts(PdfPurpose $purpose, array $parts): void
    {
        $repo = $this->repos->pdfConfig();
        $this->repos->pdfConfig()->deleteByAssIdAndPurpose($this->ass_id, $purpose->value);

        foreach ($parts as $part) {
            $repo->save($repo->new()
                ->setAssId($this->ass_id)
                ->setPurpose($purpose->value)
                ->setComponent($part->getComponent())
                ->setKey($part->getKey())
                ->setIsActive($part->getIsActive())
                ->setPosition($part->getPosition()));
        }

        $this->pdf_settings->riseSettingsVersion();
        $this->repos->pdfSettings()->save($this->pdf_settings);

        match($purpose){
            PdfPurpose::CORRECTION => $this->writing_task_service->removeAllCorrectionFiles(),
            PdfPurpose::WRITING => $this->writing_task_service->removeAllWritingFiles()
        };
    }

    public function createWritingPdf(WritingTask $writing_task, bool $anonymous = false): string
    {
        if (!$anonymous && $this->storage->hasFile($writing_task->getWritingFile())) {
            $file_id = $writing_task->getWritingFile();
        } else {
            $file_id = $this->createPdfFile(
                PdfPurpose::WRITING,
                $writing_task->getTaskId(),
                $writing_task->getWriterId(),
                $anonymous,
                true
            );

            if (!$anonymous) {
                $this->writing_task_service->addWritingFile($writing_task, $file_id, $this->pdf_settings->getSettingsVersion());
            }
        }

        return $file_id;
    }

    public function createWritingZip(array $writings, bool $anonymous = false): string
    {
        return $this->createZipFile(
            PdfPurpose::WRITING,
            $writings,
            $anonymous,
            true
        );
    }

    public function createCorrectionPdf(WritingTask $writing_task, bool $anonymous_writer, bool $anonymous_corrector): string
    {
        if (!$anonymous_writer && !$anonymous_corrector && $this->storage->hasFile($writing_task->getCorrectionFile())) {
            $file_id = $writing_task->getCorrectionFile();
        } else {
            $file_id = $this->createPdfFile(
                PdfPurpose::CORRECTION,
                $writing_task->getTaskId(),
                $writing_task->getWriterId(),
                $anonymous_writer,
                $anonymous_corrector
            );

            if (!$anonymous_writer && !$anonymous_corrector) {
                $this->writing_task_service->addCorrectionFile($writing_task, $file_id, $this->pdf_settings->getSettingsVersion());
            }
        }

        return $file_id;
    }

    public function createCorrectionZip(array $writings, bool $anonymous_writer, bool $anonymous_corrector): string
    {
        return $this->createZipFile(
            PdfPurpose::CORRECTION,
            $writings,
            $anonymous_writer,
            $anonymous_corrector
        );
    }

    public function createCorrectionReport(): string
    {
        $properties = $this->properties->get();

        switch ($this->pdf_settings->getFormat()) {
            case PdfFormat::BY:
                $title = $properties->getDescription();

                // no break
            case PdfFormat::NRW:
            default:
                $title = $properties->getTitle();
        }

        $options = (new Options())->withTitle($title . ' | ' . $this->lang->txt('correction_reports'));

        return $this->correction_report->render($options);
    }

    private function createPdfFile(PdfPurpose $purpose, int $task_id, int $writer_id, bool $anonymous_writer, bool $anonymous_corrector): string
    {
        $this->processor->resetSavedFiles();

        $options = (new Options())
            ->withTitle($this->buildTitle($task_id, $writer_id, $anonymous_writer));

        $pdf_ids = [];
        foreach ($this->getSortedParts($purpose) as $part) {
            if ($part->getIsActive()) {
                $provider = $this->getProvider($part->getComponent(), $purpose);
                $id = $provider->renderPart(
                    $part->getKey(),
                    $task_id,
                    $writer_id,
                    $anonymous_writer,
                    $anonymous_corrector,
                    $options,
                );
                if ($id !== null) {
                    $pdf_ids[] = $id;
                    $options = $options->withStartPageNumber(
                        $options->getStartPageNumber() + $this->processor->count($id) ?? 0
                    );
                }
            }
        }

        if (count($pdf_ids) == 1) {
            $id = reset($pdf_ids);
        } else {
            $id = $this->processor->join($pdf_ids);
        }

        $this->processor->cleanupSavedFiledExcept([$id]);

        return $id;
    }

    private function buildTitle(int $task_id, int $writer_id, bool $anonymous_writer)
    {
        $writer = $this->writers->oneByWriterId($writer_id);
        $user = $this->users->getUser($writer?->getUserId() ?? 0);
        $properties = $this->properties->get();

        if ($anonymous_writer) {
            $writer_name = $writer->getPseudonym();
        } elseif ($this->pdf_settings->getFormat() == PdfFormat::BY) {
            $writer_name = $user?->getLastname() . ' ' . $user?->getFirstname();
        } else {
            $writer_name = $user?->getFullname(false);
        }

        switch ($this->pdf_settings->getFormat()) {
            case PdfFormat::BY:
                return $writer_name . ' | ' . $properties->getDescription();

            case PdfFormat::NRW:
            default:
                $title = $writer_name . ' | ' . $properties->getTitle();
                if ($this->tasks->count() > 1) {
                    $task = $this->tasks->one($task_id);
                    $title .= ' - ' . $task->getTitle();
                }
                return $title;
        }
    }

    /**
     * @param WritingTask[]      $writings
     */
    private function createZipFile(PdfPurpose $purpose, array $writings, bool $anonymous_writer, bool $anonymous_corrector): string
    {
        $tasks = [];
        foreach ($this->tasks->all() as $task) {
            $tasks[$task->getId()] = $task;
        }
        $multi_tasks = count($tasks) > 1;

        $zipfile = $this->config->getSetup()->getAbsoluteTempPath()
            . uniqid('', true) . '.zip';
        $zip = new ZipArchive();
        $zip->open($zipfile, ZipArchive::CREATE);

        $writer_ids = array_unique(array_map(fn (WritingTask $wt) => $wt->getWriterId(), $writings));

        $temp_files = [];
        foreach ($writings as $writing) {
            $writer_id = $writing->getWriterId();
            $task_id = $writing->getTaskId();
            $writer = $this->writers->oneByWriterId($writer_id);
            $user = $this->users->getUser($writer?->getUserId());
            $writer_dir = $user->getListname(true);
            if ($multi_tasks) {
                $zip->addEmptyDir($writer_dir, ZipArchive::FL_ENC_UTF_8);
            }

            $can_have_prepared_file = !$anonymous_corrector && !$anonymous_writer;
            $prepared_file = match($purpose) {
                PdfPurpose::CORRECTION => $writing->getCorrectionFile(),
                PdfPurpose::WRITING => $writing->getWritingFile(),
            };

            if($can_have_prepared_file && $this->storage->hasFile($prepared_file)) {
                $pdf_id = $prepared_file;
            } else {
                $pdf_id = $this->createPdfFile($purpose, $task_id, $writer_id, $anonymous_writer, $anonymous_corrector);
            }

            if(!$can_have_prepared_file) {
                $temp_files[] = $pdf_id;
            }

            if ($can_have_prepared_file && $pdf_id !== $prepared_file) {
                $pdf_settings_version = $this->pdf_settings->getSettingsVersion();
                switch ($purpose) {
                    case PdfPurpose::WRITING: $this->writing_task_service->addWritingFile($writing, $pdf_id, $pdf_settings_version);
                        break;
                    case PdfPurpose::CORRECTION: $this->writing_task_service->addCorrectionFile($writing, $pdf_id, $pdf_settings_version);
                        break;
                }
            }

            $filename = match($purpose) {
                PdfPurpose::CORRECTION => $this->filenames->build(ExportType::CORRECTION, '.pdf', $task_id, $writer_id),
                PdfPurpose::WRITING => $this->filenames->build(ExportType::WRITING, '.pdf', $task_id, $writer_id),
            };

            $zip->addFile(
                $this->storage->getReadablePath($pdf_id),
                $multi_tasks ? $writer_dir . '/' . $filename : $filename,
                0,
                0,
                ZipArchive::FL_ENC_UTF_8
            );
        }
        $zip->close();
        foreach ($temp_files as $id) {
            $this->storage->deleteFile($id);
        }

        $fp = fopen($zipfile, 'r');
        $info = $this->storage->saveFile($fp, $this->storage->newInfo()
            ->setMimeType('application/zip'));

        unlink($zipfile);
        return $info->getId();
    }


    private function getProvider(string $component, PdfPurpose $purpose): ?PdfPartProvider
    {
        switch ($purpose) {
            case PdfPurpose::WRITING:
                return $this->apis->api($component)?->writingPartProvider($this->ass_id, $this->context_id, $this->user_id);

            case PdfPurpose::CORRECTION:
                return $this->apis->api($component)?->correctionPartProvider($this->ass_id, $this->context_id, $this->user_id);
        }
        return null;
    }
}

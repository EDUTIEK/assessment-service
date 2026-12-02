<?php

namespace Edutiek\AssessmentService\Assessment\WritingTask;

use Edutiek\AssessmentService\Assessment\Api\CronHandler;
use Edutiek\AssessmentService\System\Data\Result;
use Edutiek\AssessmentService\Assessment\Api\Internal;
use Edutiek\AssessmentService\Assessment\Data\Repositories;

class PrepareWritingTaskFilesHandler implements CronHandler
{
    public function __construct(
        private int $user_id,
        private int $max_sub_jobs,
        private Internal $internal,
        private Repositories $repositories
    ) {
    }

    public function run(): Result
    {
        $jobs_count = 0;
        $remaining = 0;
        $text = [];

        foreach($this->repositories->orgaSettings()->all()  as $orga_settings) {
            if($orga_settings->getOnline()) {
                $context = $this->repositories->contextInfo()->getFirst($orga_settings->getAssId(), $this->user_id);
                $writing_task_service = $this->internal->writingTask($orga_settings->getAssId(), $this->user_id);
                $pdf_creation_service = $this->internal->pdfCreation($orga_settings->getAssId(), $context->getContextId(), $this->user_id);
                $jobs = $writing_task_service->getReadyForCronJobs();

                foreach($jobs as $job) {

                    if($jobs_count <= $this->max_sub_jobs && $job->needsWritingFile()) {
                        $pdf_creation_service->createWritingPdf($job->getWritingTask(), false);
                        $jobs_count++;
                    } else {
                        $remaining++;
                    }
                    if($jobs_count <= $this->max_sub_jobs && $job->needsCorrectionFile()) {
                        $pdf_creation_service->createCorrectionPdf($job->getWritingTask(), false, false);
                        $jobs_count++;
                    } else {
                        $remaining++;
                    }
                }
            }
        }
        $result = new Result(true);

        if($jobs_count > 0) {
            $result->addNote("Files Done: " . $jobs_count);
            $result->addNote("Files Remaining: " . $remaining);
        } else {
            $result->addNote("Noting to do.");
        }

        return $result;
    }
}
<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\Assessment\Manager;

use Edutiek\AssessmentService\Assessment\Data\Repositories;
use Edutiek\AssessmentService\Assessment\TaskInterfaces\TaskInfo;
use Edutiek\AssessmentService\Assessment\TaskInterfaces\TaskManager;
use Edutiek\AssessmentService\Assessment\TaskInterfaces\TaskType;
use Edutiek\AssessmentService\System\Language\FullService as LanguageService;
use Edutiek\AssessmentService\System\File\Storage as FileStorage;
use Edutiek\AssessmentService\Assessment\WritingTask\FullService as WritingTaskService;
use Edutiek\AssessmentService\Assessment\Api\Internal;

readonly class Service implements FullService
{
    public function __construct(
        private int $ass_id,
        private int $user_id,
        private Repositories $repos,
        private Internal $internal,
        private LanguageService $language,
        private FileStorage $storage,
        private TaskManager $tasks
    ) {
    }

    /**
     * Create a new assessment with the id given in the constructor of this service
     */
    public function create(bool $multi_tasks): void
    {
        // don't create an assessment twice
        if ($this->repos->orgaSettings()->one($this->ass_id) !== null) {
            return;
        }

        $this->repos->orgaSettings()->save(
            $this->repos->orgaSettings()->new()
            ->setAssId($this->ass_id)
            ->setMultiTasks($multi_tasks)
        );
        $this->repos->correctionSettings()->save(
            $this->repos->correctionSettings()->new()
            ->setAssId($this->ass_id)
        );
        $this->repos->pdfSettings()->save(
            $this->repos->pdfSettings()->new()
            ->setAssId($this->ass_id)
        );

        // create the first task of the assessment
        $this->tasks->create(new TaskInfo(
            $multi_tasks
                ? $this->language->txt('sub_task_x', ['number' => '1'])
                : $this->language->txt('task'),
            TaskType::ESSAY
        ));
    }

    /**
     * Delete all data of an assessment with the id given in the constructor of this service
     */
    public function delete(): void
    {
        foreach ($this->tasks->all() as $task) {
            $this->tasks->delete($task->getId());
        }

        $this->tasks->deleteCommonWriterData($this->repos->writer()->idsByAssId($this->ass_id));
        $this->tasks->deleteCommonCorrectorData($this->repos->corrector()->idsByAssId($this->ass_id));

        $this->repos->orgaSettings()->delete($this->ass_id);
        $this->repos->correctionSettings()->delete($this->ass_id);
        $this->repos->pdfSettings()->delete($this->ass_id);
        $this->repos->exportSettings()->delete($this->ass_id);
        $this->repos->alert()->deleteByAssId($this->ass_id);
        $this->repos->corrector()->deleteByAssId($this->ass_id);
        $this->repos->disabledGroup()->deleteByAssId($this->ass_id);
        $this->repos->gradeLevel()->deleteByAssId($this->ass_id);
        $this->repos->location()->deleteByAssId($this->ass_id);
        $this->repos->logEntry()->deleteByAssId($this->ass_id);
        $this->repos->notificationSettings()->deleteByAssId($this->ass_id);
        $this->repos->notificationUser()->deleteByAssId($this->ass_id);
        $this->repos->notificationQueue()->deleteByAssId($this->ass_id);
        $this->repos->pdfConfig()->deleteByAssId($this->ass_id);
        $this->repos->token()->deleteByAssId($this->ass_id);
        $this->repos->writer()->deleteByAssId($this->ass_id);
        $this->internal->writingTask($this->ass_id, $this->user_id)->removeAllWritingTasks();
        foreach ($this->repos->exportFile()->allByAssId($this->ass_id) as $file) {
            $this->storage->deleteFile($file->getFileId());
        }
        $this->repos->exportFile()->deleteByAssId($this->ass_id);
    }

    /**
     * Clone all settings data of an assessment with the id given in the constructor of this service
     */
    public function clone(int $new_ass_id): void
    {
        $this->repos->orgaSettings()->save(
            ($this->repos->orgaSettings()->one($this->ass_id) ?? $this->repos->orgaSettings()->new())
            ->setAssId($new_ass_id)
        );
        $this->repos->correctionSettings()->save(
            ($this->repos->correctionSettings()->one($this->ass_id) ?? $this->repos->correctionSettings()->new())
                ->setAssId($new_ass_id)
        );
        $this->repos->pdfSettings()->save(
            ($this->repos->pdfSettings()->one($this->ass_id) ?? $this->repos->pdfSettings()->new())
                ->setAssId($new_ass_id)
        );

        $this->repos->exportSettings()->save(
            ($this->repos->exportSettings()->one($this->ass_id) ?? $this->repos->exportSettings()->new())
                ->setAssId($new_ass_id)
        );

        foreach ($this->repos->disabledGroup()->allByAssId($this->ass_id) as $entity) {
            $this->repos->disabledGroup()->save($entity->setAssId($new_ass_id));
        }

        foreach ($this->repos->notificationSettings()->allByAssId($this->ass_id) as $entity) {
            $this->repos->notificationSettings()->save($entity->setId(0)->setAssId($new_ass_id));
        }

        foreach ($this->repos->notificationUser()->allByAssId($this->ass_id) as $entity) {
            $this->repos->notificationUser()->save($entity->setId(0)->setAssId($new_ass_id));
        }

        foreach ($this->repos->gradeLevel()->allByAssId($this->ass_id) as $entity) {
            $this->repos->gradeLevel()->save($entity->setId(0)->setAssId($new_ass_id));
        }
        foreach ($this->repos->location()->allByAssId($this->ass_id) as $entity) {
            $this->repos->location()->save($entity->setId(0)->setAssId($new_ass_id));
        }

        foreach ($this->repos->pdfConfig()->allByAssId($this->ass_id) as $entity) {
            $this->repos->pdfConfig()->save($entity->setId(0)->setAssId($new_ass_id));
        }

        foreach ($this->tasks->all() as $task) {
            $this->tasks->clone($task->getId(), $new_ass_id);
        }
    }
}

<?php

namespace Edutiek\AssessmentService\Task\AppBridges;

use Edutiek\AssessmentService\Assessment\Apps\AppCorrectorBridge;
use Edutiek\AssessmentService\Assessment\Apps\ChangeAction;
use Edutiek\AssessmentService\Assessment\Apps\ChangeRequest;
use Edutiek\AssessmentService\Assessment\Apps\ChangeResponse;
use Edutiek\AssessmentService\Assessment\CorrectionSettings\ReadService as AssessmentSettingsService;
use Edutiek\AssessmentService\Assessment\Corrector\ReadService as CorrectorReadService;
use Edutiek\AssessmentService\Assessment\Data\CorrectionSettings as AssesmentCorrectionSettings;
use Edutiek\AssessmentService\Assessment\Data\Corrector;
use Edutiek\AssessmentService\Assessment\Data\Writer;
use Edutiek\AssessmentService\Assessment\TaskInterfaces\GradingStatus;
use Edutiek\AssessmentService\Assessment\Writer\ReadService as WriterReadService;
use Edutiek\AssessmentService\System\Entity\FullService as EntityFullService;
use Edutiek\AssessmentService\System\File\Storage;
use Edutiek\AssessmentService\System\Language\FullService as Language;
use Edutiek\AssessmentService\System\PdfProcessing\FullService as PdfProcessing;
use Edutiek\AssessmentService\System\User\ReadService as UserReadService;
use Edutiek\AssessmentService\Task\CorrectionProcess\Service as CorrectionProcessService;
use Edutiek\AssessmentService\Task\CorrectionSettings\FullService as CorrectionSettingsService;
use Edutiek\AssessmentService\Task\CorrectorAssignments\FullService as AssignmentService;
use Edutiek\AssessmentService\Task\CorrectionItems\FullService as ItemsService;
use Edutiek\AssessmentService\Task\CorrectorSnippets\FullService as SnippetsService;
use Edutiek\AssessmentService\Task\CorrectorSummary\ReadService as SummaryService;
use Edutiek\AssessmentService\Task\CorrectorTemplate\FullService as TemplateService;
use Edutiek\AssessmentService\Task\Data\CorrectionSettings as TaskCorrectionSettings;
use Edutiek\AssessmentService\Task\Data\CorrectorComment;
use Edutiek\AssessmentService\Task\Data\CorrectorPoints;
use Edutiek\AssessmentService\Task\Data\CorrectorPrefs;
use Edutiek\AssessmentService\Task\Data\CorrectorSnippet;
use Edutiek\AssessmentService\Task\Data\CorrectorSummary;
use Edutiek\AssessmentService\Task\Data\RatingCriterion;
use Edutiek\AssessmentService\Task\RatingCriterion\Factory as RatingCriterionServiceFactory;
use Edutiek\AssessmentService\Task\Data\Repositories as Repositories;
use Edutiek\AssessmentService\Task\Data\Resource;
use Edutiek\AssessmentService\Task\Data\ResourceType;
use Edutiek\AssessmentService\Task\Data\Settings;
use Psr\Http\Message\UploadedFileInterface;
use Edutiek\AssessmentService\System\Data\FileInfo;
use Edutiek\AssessmentService\Task\Data\CorrectorSnippetPurpose;
use Edutiek\AssessmentService\System\Data\Result;
use Edutiek\AssessmentService\Task\Data\CorrectorTemplate;
use Edutiek\AssessmentService\System\Rest\RestException;

class CorrectorBridge implements AppCorrectorBridge
{
    private const string CHANGE_TYPE_COMMENT = 'comment';
    private const string CHANGE_TYPE_POINTS = 'points';
    private const string CHANGE_TYPE_SUMMARY = 'summary';
    private const string CHANGE_TYPE_PREFERENCES = 'preferences';
    private const string CHANGE_TYPE_SNIPPETS = 'snippets';
    private const string CHANGE_TYPE_TEMPLATE = 'template';
    private const string CHANGE_TYPE_BULK_AUTHORIZE = 'bulk_authorize';
    private const string CHANGE_TYPE_REMOVE_OWN_AUTHORIZATION = 'remove_own_authorization';
    private const string CHANGE_TYPE_REMOVE_FIRST_AUTHORIZATION = 'remove_first_authorization';

    private ?Corrector $corrector = null;
    /** @var Settings */
    private array $tasks = [];
    /** @var Resource[] */
    private array $resources = [];
    private AssesmentCorrectionSettings $assessment_settings;
    private TaskCorrectionSettings $correction_settings;
    /** @var RatingCriterion[][][] task_id => corrector_id => criterion_id => criterion */
    private $criteria;
    private bool $is_admin;

    public function __construct(
        private readonly int $ass_id,
        private readonly int $user_id,
        private readonly Repositories $repos,
        private readonly Storage $storage,
        private readonly EntityFullService $entity,
        private readonly UserReadService $user_service,
        private readonly PdfProcessing $pdf_service,
        private readonly CorrectorReadService $corrector_service,
        private readonly WriterReadService $writer_service,
        private readonly AssessmentSettingsService $assesment_settings_service,
        private readonly RatingCriterionServiceFactory $criteria_services,
        private readonly CorrectionSettingsService $correction_settings_service,
        private readonly AssignmentService $assignment_service,
        private readonly ItemsService $items_service,
        private readonly SnippetsService $snippets_service,
        private readonly SummaryService $summary_service,
        private readonly TemplateService $template_service,
        private readonly CorrectionProcessService $process_service,
        private readonly Language $language
    ) {
        $this->corrector = $this->corrector_service->oneByUserId($this->user_id);
        foreach ($this->repos->settings()->allByAssId($this->ass_id) as $task) {
            $this->tasks[$task->getTaskId()] = $task;
            foreach ($this->repos->resource()->allByTaskId($task->getTaskId()) as $resource) {
                $this->resources[$resource->getId()] = $resource;
            }
        }

        $this->assessment_settings = $this->assesment_settings_service->get();
        $this->correction_settings = $this->correction_settings_service->get();
    }

    public function setAdmin(bool $is_admin): static
    {
        $this->is_admin = $is_admin;
        return $this;
    }

    public function getData(bool $for_update): array
    {
        // debug: simulate failures
        // throw new RestException('Test', 500);

        $data = [];

        $data['Settings'] = $this->entity->arrayToPrimitives([
            'pdf_marking' => $this->correction_settings->getPdfMarking(),
            'free_marking' => $this->correction_settings->getFreeMarking(),
            'positive_rating' => $this->correction_settings->getPositiveRating(),
            'negative_rating' => $this->correction_settings->getNegativeRating(),
            'enable_comments' => $this->correction_settings->getEnableComments(),
            'enable_comment_ratings' => $this->correction_settings->getEnableCommentRatings(),
            'enable_partial_points' => $this->correction_settings->getEnablePartialPoints(),
            'enable_summary_pdf' => $this->correction_settings->getEnableSummaryPdf(),
            'summary_pdf_advice' => $this->correction_settings->getSummaryPdfAdvice(),
        ]);

        /** @var Writer[] $writers */
        $writers = [];
        foreach ($this->writer_service->all() as $writer) {
            $writers[$writer->getId()] = $writer;
        }

        $data['Items'] = [];
        if ($this->is_admin) {
            // todo respect filter in correction admin
            // Items are keyed by writer and task (see WritingTask)
            // Currently items without assignment are left out
            // A missing item with access is added by the getItem call
            $assignments = $this->assignment_service->all();
        } elseif ($this->corrector !== null) {
            $assignments = $this->assignment_service->allByCorrectorId($this->corrector->getId(), true);
        } else {
            $assignments = [];
        }

        $task_ids = [];
        $added = [];
        foreach ($assignments as $assignment) {
            $writer = $writers[$assignment->getWriterId()] ?? null;

            if ($assignment->getCorrectorId() === $this->corrector?->getId()) {
                $item = $this->items_service->buildCorrectionItem($assignment);
                $data['Items'][] = $this->entity->arrayToPrimitives(
                    $this->items_service->getCorrectorData($item)
                );
            } elseif (!isset($added[$assignment->getTaskId()][$assignment->getWriterId()])) {
                $data['Items'][] = $this->entity->arrayToPrimitives(
                    $this->items_service->getAdminData($writer, $this->tasks[$assignment->getTaskId()])
                );
            }

            $added[$assignment->getTaskId()][$assignment->getWriterId()] = true;
            $task_ids[] = $assignment->getTaskId();
        }
        $task_ids = array_unique($task_ids);

        $data['Tasks'] = [];
        foreach ($task_ids as $task_id) {
            $task = $this->tasks[$task_id] ?? null;
            $data['Tasks'][] = $this->entity->arrayToPrimitives([
                'task_id' => $task->getTaskId(),
                'position' => $task->getPosition(),
                'type' => $task->getTaskType(),
                'title' => $task->getTitle(),
                'instructions' => $task->getInstructions(),
                'solution' => $task->getSolution(),
            ]);
        }

        $data['Templates'] = [];
        if ($this->corrector !== null) {
            foreach ($task_ids as $task_id) {
                $template = $this->template_service->getByTaskIdAndCorrectorId($task_id, $this->corrector->getId());
                $data['Templates'][] = $this->entity->arrayToPrimitives([
                    'task_id' => $template->getTaskId(),
                    'corrector_id' => $template->getCorrectorId(),
                    'content' => $template->getContent(),
                    'shared' => $template->getShared()
                ]);
            }
        }

        $data['Resources'] = [];
        foreach ($this->resources as $resource) {
            if (in_array($resource->getTaskId(), $task_ids)) {
                $info = $this->storage->getFileInfo($resource->getFileId());
                $title = match ($resource->getType()) {
                    ResourceType::INSTRUCTIONS => $this->language->txt('task_instructions'),
                    ResourceType::SOLUTION => $this->language->txt('task_solution'),
                    default => $resource->getTitle(),
                };

                $data['Resources'][] = $this->entity->arrayToPrimitives([
                    'id' => $resource->getId(),
                    'task_id' => $resource->getTaskId(),
                    'type' => $resource->getType(),
                    'embedded' => $resource->getEmbedded(),
                    'source' => $info?->getFileName() ?? $resource->getUrl(),
                    'mimetype' => $info?->getMimetype(),
                    'size' => $info?->getMimetype(),
                    'title' => $title
                ]);
            }
        }

        $preferences = $this->repos->correctorPrefs()->one($this->corrector?->getId() ?? 0)
            ?? $this->repos->correctorPrefs()->new();

        $data['Preferences'] = $this->entity->arrayToPrimitives([
            'essay_page_zoom' => $preferences->getEssayPageZoom(),
            'essay_text_zoom' => $preferences->getEssayTextZoom(),
            'summary_text_zoom' => $preferences->getSummaryTextZoom(),
            'summary_show_paragraphs' => $preferences->getSummaryShowParagraphs(),
            'default_shape' => $preferences->getDefaultShape(),
            'display_labels' => $preferences->getDisplayLabels(),
            'select_words' => $preferences->getSelectWords(),
            'filter_assigned_position' => $preferences->getFilterAssignedPosition(),
            'filter_grading_status' => $preferences->getFilterGradingStatus(),
            'filter_other_status' => $preferences->getFilterOtherStatus(),
            'filter_correction_status' => $preferences->getFilterCorrectionStatus(),
        ]);

        $data['Snippets'] = $this->snippets_service->json($this->corrector?->getId() ?? 0);

        return $data;
    }

    public function getItem(int $task_id, int $writer_id): ?array
    {
        $data = [
            'Item' => [],
            'Corrections' => [],
            'Criteria' => [],
            'Summaries' => [],
            'Comments' => [],
            'Points' => []
        ];

        $writer = $this->writer_service->oneByWriterId($writer_id);
        if (!$writer?->isAuthorized()) {
            return $data;
        }

        $own_assignment = $this->assignment_service->oneByIds($writer_id, (int) $this->corrector?->getId(), $task_id);
        if ($own_assignment !== null) {
            $item = $this->items_service->buildCorrectionItem($own_assignment);
            $data['Item'] = $this->entity->arrayToPrimitives(
                $this->items_service->getCorrectorData($item)
            );
        } elseif ($this->is_admin) {
            $data['Item'] = $this->entity->arrayToPrimitives(
                $this->items_service->getAdminData($writer, $this->tasks[$task_id])
            );
        } else {
            return $data;
        }

        $assignments = $this->assignment_service->allByTaskIdAndWriterId($task_id, $writer_id);

        foreach ($assignments as $assignment) {

            $is_corrector = $this->corrector?->getId() === $assignment->getCorrectorId();

            if ($this->is_admin || $is_corrector || $this->assessment_settings->getMutualVisibility()) {

                $corrector = $this->corrector_service->oneById($assignment->getCorrectorId());

                if ($corrector) {
                    $user = $this->user_service->getUser($corrector->getUserId());



                    // correctors are loaded per item, so we can add the position here
                    // a corrector with the same corrector id may be sent
                    $data['Corrections'][] = $this->entity->arrayToPrimitives([
                       'task_id' => $assignment->getTaskId(),
                       'writer_id' => $assignment->getWriterId(),
                       'corrector_id' => $assignment->getCorrectorId(),
                       'user_id' => $corrector->getUserId(),
                       'title' => $user?->getListname(false)
                           ?? $this->language->txt($assignment->getPosition()->languageVariable()),
                       'initials' => $this->language->txt($assignment->getPosition()->initialsLanguageVariable()),
                       'position' => $assignment->getPosition()->value,
                       'can_enter_revision_text' => $assignment->getPosition()->canEnterRevisionText(
                           $this->assessment_settings->getProcedure()
                       ),
                    ]);

                    $summary = $this->summary_service->getForAssignment($assignment);
                    // ensure summary is stored to have the id in the app
                    if (!$summary->isStored()) {
                        $this->process_service->checkAndSaveSummary($summary);
                    }

                    // Content of other corrections should only be shown if they are authorized
                    if ($is_corrector || $summary->isAuthorized()) {
                        $add_details = true;
                    } else {
                        $add_details = false;
                        $summary = $this->summary_service->newForAssignment($assignment);
                    }

                    $data['Summaries'][] = $this->entity->arrayToPrimitives([
                        'id' => $summary->getId(),
                        'task_id' => $summary->getTaskId(),
                        'writer_id' => $summary->getWriterId(),
                        'corrector_id' => $summary->getCorrectorId(),
                        'text' => $summary->getSummaryText(),
                        'points' => $summary->getPoints(),
                        'pdf' => $summary->getSummaryPdf(),
                        'status' => $add_details ? $summary->getGradingStatus() : $summary->getGradingStatusLight(),
                        'revision_text' => $summary->getRevisionText(),
                        'revision_points' => $summary->getRevisionPoints(),
                        'require_other_revision' => $summary->getRequireOtherRevision(),
                        'last_change' => $summary->getLastChange(),
                    ]);

                    if ($add_details) {

                        $criteria = $this->getCriteriaForTaskAndCorrector(
                            $assignment->getTaskId(),
                            $assignment->getCorrectorId()
                        );

                        foreach ($criteria as $criterion) {
                            $data['Criteria'][] = $this->entity->arrayToPrimitives([
                                'id' => $criterion->getId(),
                                'task_id' => $criterion->getTaskId(),
                                'corrector_id' => $criterion->getCorrectorId(),
                                'title' => $criterion->getTitle(),
                                'description' => $criterion->getDescription(),
                                'points' => $criterion->getPoints(),
                                'is_general' => $criterion->getGeneral(),
                            ]);
                        }

                        $comments = $this->repos->correctorComment()->allByTaskIdAndWriterIdAndCorrectorId(
                            $assignment->getTaskId(),
                            $assignment->getWriterId(),
                            $assignment->getCorrectorId()
                        );

                        // keys for comments and points are generated in the app
                        // the backend delivers them instead of the integer id
                        // this avoids an update of keys in the app when saving changes

                        $comment_keys = [];
                        if ($this->correction_settings->getEnableComments()) {
                            foreach ($comments as $comment) {
                                $comment_keys[$comment->getId()] = $comment->getKey();
                                $data['Comments'][] = $this->entity->arrayToPrimitives([
                                    'key' => $comment->getKey(),
                                    'task_id' => $assignment->getTaskId(),
                                    'writer_id' => $assignment->getWriterId(),
                                    'corrector_id' => $comment->getCorrectorId(),
                                    'start_position' => $comment->getStartPosition(),
                                    'end_position' => $comment->getEndPosition(),
                                    'parent_number' => $comment->getParentNumber(),
                                    'comment' => $comment->getComment(),
                                    'rating' => $this->correction_settings->getEnableCommentRatings() ? $comment->getRating() : null,
                                    'marks' => $comment->getMarks() ? json_decode($comment->getMarks(), true) : null,
                                ]);
                            }
                        }

                        if ($this->correction_settings->getEnableComments()) {
                            $points = $this->repos->correctorPoints()->allByTaskIdAndWriterIdAndCorrectorId(
                                $assignment->getTaskId(),
                                $assignment->getWriterId(),
                                $assignment->getCorrectorId()
                            );
                            foreach ($points as $point) {
                                $data['Points'][] = $this->entity->arrayToPrimitives([
                                    'key' => $point->getKey(),
                                    'comment_key' => $comment_keys[$point->getCommentId()] ?? '',
                                    'task_id' => $assignment->getTaskId(),
                                    'writer_id' => $assignment->getWriterId(),
                                    'corrector_id' => $point->getCorrectorId(),
                                    'criterion_id' => $point->getCriterionId(),
                                    'points' => $point->getPoints(),
                                ]);
                            }
                        }
                    }
                }
            }
        }

        return $data;
    }

    public function getEntities(string $entity, ?int $entity_id = null, array $data = []): array
    {
        switch ($entity) {
            case 'templates':
                $data = [];
                if ($this->corrector !== null) {
                    foreach (array_keys($this->tasks) as $task_id) {
                        foreach ($this->template_service->getSharedByTaskId($task_id) as $template) {
                            if ($template->getCorrectorId() !== $this->corrector?->getId()) {
                                $corrector = $this->corrector_service->oneById($template->getCorrectorId());
                                $user = $this->user_service->getUser($corrector?->getUserId() ?? 0);
                                $data[] = $this->entity->arrayToPrimitives([
                                    'task_id' => $template->getTaskId(),
                                    'corrector_id' => $template->getCorrectorId(),
                                    'user_name' => $user?->getFullname(false),
                                    'content' => $template->getContent(),
                                    'shared' => $template->getShared()
                                ]);
                            }
                        }
                    }
                }
                return $data;
        }
        return [];
    }

    public function getFileInfo(string $entity, int $entity_id, array $data = []): ?FileInfo
    {
        $id = null;
        switch ($entity) {
            case 'resource':
                $resource = $this->resources[$entity_id] ?? null;
                $id = $resource?->getFileId();
                break;

            case 'summary':
                $summary = $this->repos->correctorSummary()->one($entity_id);
                if (!in_array($summary?->getTaskId(), array_keys($this->tasks))) {
                    return null;
                }
                $assignment = $this->repos->correctorAssignment()->oneByIds(
                    (int) $summary?->getWriterId(),
                    (int) $summary?->getCorrectorId(),
                    (int) $summary?->getTaskId(),
                );
                if ($assignment !== null || $summary->isAuthorized()) {
                    $id = $summary?->getSummaryPdf();
                }
                break;

            case 'snippets_' . CorrectorSnippetPurpose::FOR_COMMENT->value:
            case 'snippets_' . CorrectorSnippetPurpose::FOR_SUMMARY->value:
                if ($this->corrector) {
                    return $this->snippets_service->export(
                        $this->corrector->getId(),
                        CorrectorSnippetPurpose::from(str_replace('snippets_', '', $entity))
                    );
                }
                break;
        }

        if ($id) {
            return $this->storage->getFileInfo($id);
        }
        return null;
    }

    public function applyChanges(string $type, array $changes): array
    {
        // debug: simulate failures
        // throw new RestException('Test', 500);
        // return array_map(fn(ChangeRequest $change) => $change->toResponse(false, 'test'), $changes);

        if ($this->corrector !== null) {
            switch ($type) {
                case self::CHANGE_TYPE_COMMENT:
                    return array_map(fn(ChangeRequest $change) => $this->applyComment($change), $changes);
                case self::CHANGE_TYPE_POINTS:
                    return array_map(fn(ChangeRequest $change) => $this->applyPoints($change), $changes);
                case self::CHANGE_TYPE_SUMMARY:
                    return array_map(fn(ChangeRequest $change) => $this->applySummary($change), $changes);
                case self::CHANGE_TYPE_PREFERENCES:
                    return array_map(fn(ChangeRequest $change) => $this->applyPreferences($change), $changes);
                case self::CHANGE_TYPE_SNIPPETS:
                    return array_map(fn(ChangeRequest $change) => $this->applySnippets($change), $changes);
                case self::CHANGE_TYPE_TEMPLATE:
                    return array_map(fn(ChangeRequest $change) => $this->applyTemplate($change), $changes);
                case self::CHANGE_TYPE_BULK_AUTHORIZE:
                case self::CHANGE_TYPE_REMOVE_OWN_AUTHORIZATION:
                case self::CHANGE_TYPE_REMOVE_FIRST_AUTHORIZATION:
                    return array_map(fn(ChangeRequest $change) => $this->applyAuthorization($change), $changes);
                default:
                    return array_map(fn(ChangeRequest $change) => $change->toResponse(false, 'wrong type'), $changes);
            }
        }
        return array_map(fn(ChangeRequest $change) => $change->toResponse(false, 'corrector not found'), $changes);
    }

    private function applyComment(ChangeRequest $change): ChangeResponse
    {
        $repo = $this->repos->correctorComment();
        $comment = $repo->new();

        $data = $change->getPayload();

        if (!$this->correction_settings->getEnableComments()) {
            return $change->toResponse(true, 'comments are ignored');
        }

        if (!$this->correction_settings->getEnableCommentRatings()) {
            $data['rating'] = null;
        }

        $this->entity->fromPrimitives([
            'key' => $change->getKey(),
            'task_id' => $data['task_id'] ?? null,
            'writer_id' => $data['writer_id'] ?? null,
            'corrector_id' => $data['corrector_id'] ?? null,
            'start_position' => $data['start_position'] ?? null,
            'end_position' => $data['end_position'] ?? null,
            'parent_number' => $data['parent_number'] ?? null,
            'comment' => $data['comment'] ?? null,
            'rating' => $data['rating'] ?? null,
            'marks' => ($data['marks'] ?? null) ? json_encode($data['marks']) : null,
        ], $comment, CorrectorComment::class);

        $this->entity->secure($comment, CorrectorComment::class);

        // check scope
        if ($comment->getCorrectorId() !== $this->corrector?->getId()
            || !$this->repos->correctorAssignment()->hasByIds(
                $comment->getWriterId(),
                $comment->getCorrectorId(),
                $comment->getTaskId()
            )) {
            return $change->toResponse(false, 'wrong scope');
        }

        $found = $repo->oneByTaskIdAndWriterIdAndKey($comment->getTaskId(), $comment->getWriterId(), $comment->getKey());
        switch ($change->getAction()) {
            case ChangeAction::SAVE:
                if ($found) {
                    $comment->setId($found->getId());
                }
                $repo->save($comment);
                return $change->toResponse(true);

            case ChangeAction::DELETE:
                if ($found) {
                    $repo->delete($found->getId());
                }
                return $change->toResponse(true);
        }

        return $change->toResponse(false, 'wrong action');
    }

    private function applyPoints(ChangeRequest $change): ChangeResponse
    {
        $repo = $this->repos->correctorPoints();

        $points = $repo->new();
        $data = $change->getPayload();

        if (!$this->correction_settings->getEnablePartialPoints()) {
            return $change->toResponse(true, 'partial points are ignored');
        }

        $this->entity->fromPrimitives([
            'key' => $change->getKey(),
            'task_id' => $data['task_id'] ?? null,
            'writer_id' => $data['writer_id'] ?? null,
            'corrector_id' => $data['corrector_id'] ?? null,
            'criterion_id' => $data['criterion_id'] ?? null,
            'points' => $data['points'] ?? null,
        ], $points, CorrectorPoints::class);

        $this->entity->secure($points, CorrectorPoints::class);

        // check scope
        if ($points->getCorrectorId() !== $this->corrector?->getId()
            || !$this->repos->correctorAssignment()->hasByIds(
                $points->getWriterId(),
                $points->getCorrectorId(),
                $points->getTaskId()
            )) {
            return $change->toResponse(false, 'wrong scope');
        }

        $found = $repo->oneByTaskIdAndWriterIdAndKey($points->getTaskId(), $points->getWriterId(), $points->getKey());
        switch ($change->getAction()) {

            case ChangeAction::SAVE:
                if ($found) {
                    $points->setId($found->getId());
                }

                // check and assign comment
                $comment = null;
                if (!empty($data['comment_key'])) {
                    $comment = $this->repos->correctorComment()->oneByTaskIdAndWriterIdAndKey(
                        $points->getTaskId(),
                        $points->getWriterId(),
                        $data['comment_key'],
                    );
                    if ($comment === null) {
                        return $change->toResponse(false, 'wrong comment');
                    }
                    $points->setCommentId($comment->getId());
                }

                // check criterion
                $criterion = null;
                if ($points->getCriterionId() !== null) {
                    $criteria = $this->getCriteriaForTaskAndCorrector($points->getTaskId(), $points->getCorrectorId());
                    $criterion = $criteria[$points->getCriterionId()] ?? null;
                    if ($criterion === null) {
                        return $change->toResponse(false, 'wrong criterion');
                    }
                    if ($criterion->getGeneral() && $points->getCommentId() !== null) {
                        return $change->toResponse(false, 'points assigned to comment and general criterion');
                    }
                    if (!$criterion->getGeneral() && $points->getCommentId() === null) {
                        return $change->toResponse(false, 'points assigned to non-general criterion without comment');
                    }
                }

                if ($points->getCommentId() === null && $points->getCriterionId() === null) {
                    return $change->toResponse(false, 'criterion or comment needed for points');
                }

                $repo->save($points);
                return $change->toResponse(true);

            case ChangeAction::DELETE:
                if ($found) {
                    $repo->delete($found->getId());
                }
                return $change->toResponse(true);
        }

        return $change->toResponse(false, 'wrong action');
    }

    private function applyAuthorization(ChangeRequest $change): ChangeResponse
    {
        if ($change->getAction() !== ChangeAction::SAVE) {
            return $change->toResponse(false, 'wrong action');
        }

        $data = $change->getPayload();
        $assignment = $this->repos->correctorAssignment()->oneByIds(
            (int) ($data['writer_id'] ?? 0),
            (int) ($data['corrector_id'] ?? 0),
            (int) ($data['task_id'] ?? 0),
        );
        if ($assignment === null) {
            return $change->toResponse(false, $this->language->txt('assignment_not_found'));
        }

        $result = match($change->getType()) {
            self::CHANGE_TYPE_BULK_AUTHORIZE => $this->process_service->authorizeOwnCorrection($assignment),
            self::CHANGE_TYPE_REMOVE_OWN_AUTHORIZATION => $this->process_service->removeOwnAuthorization($assignment),
            self::CHANGE_TYPE_REMOVE_FIRST_AUTHORIZATION => $this->process_service->removeFirstAuthorization($assignment),
            default => new Result('wrong type')
        };

        if ($result->isFailed()) {
            return $change->toResponse(false, implode("; ", $result->failures()));
        }

        return $change->toResponse(true);
    }

    private function applySummary(ChangeRequest $change): ChangeResponse
    {
        $repo = $this->repos->correctorSummary();
        $data = $change->getPayload();
        $summary = $repo->new();

        $assignment = $this->repos->correctorAssignment()->oneByIds(
            (int) $data['writer_id'] ?? 0,
            (int) $data['corrector_id'] ?? 0,
            (int) $data['task_id'] ?? 0,
        );

        // check scope
        if ($assignment === null || $assignment->getCorrectorId() !== $this->corrector?->getId()) {
            return $change->toResponse(false, 'wrong scope');
        }

        // clone to allow old/new comparison in checkAndSaveSummary
        $summary = clone($this->summary_service->getForAssignment($assignment));

        $this->entity->fromPrimitives([
            'task_id' => $data['task_id'] ?? null,
            'writer_id' => $data['writer_id'] ?? null,
            'corrector_id' => $data['corrector_id'] ?? null,
            'summary_text' => $data['text'] ?? null,
            'summary_pdf' => $data['pdf'] ?? null,
            'points' => $data['points'] ?? null,
            'revision_text' => $data['revision_text'] ?? null,
            'revision_points' => $data['revision_points'] ?? null,
            'require_other_revision' => $data['require_other_revision'] ?? null,
            'last_change' => $data['last_change'] ?? null,
        ], $summary, CorrectorSummary::class);

        // todo: find a better way to secure the summary
        // $this->entity->secure($summary, CorrectorSummary::class);

        if ($status = GradingStatus::tryFrom($data['status'] ?? '')) {
            $summary->setGradingStatus($status, $this->user_id);
        }

        if ($change->getAction() === ChangeAction::SAVE) {

            $result = $this->process_service->checkAndSaveSummary($summary);
            if ($result->isOk()) {
                return $change->toResponse(true);
            } else {
                return $change->toResponse(false, implode("; ", $result->failures()));
            }
        }
        return $change->toResponse(false, 'wrong action');
    }

    private function applyTemplate(ChangeRequest $change): ChangeResponse
    {
        $data = $change->getPayload();

        $task_id = (int) ($data['task_id'] ?? 0);
        $corrector_id = (int) ($data['corrector_id'] ?? 0);

        if (!$this->repos->settings()->has($this->ass_id, $task_id)) {
            return $change->toResponse(false, 'wrong task');
        }
        if ($this->corrector === null || $this->corrector->getId() !== $corrector_id) {
            return $change->toResponse(false, 'wrong corrector');
        }

        $repo = $this->repos->correctorTemplates();
        $template = $repo->oneByTaskIdAndCorrectorId($task_id, $corrector_id)
            ?? $repo->new($task_id, $corrector_id);

        $this->entity->fromPrimitives([
            'task_id' => $task_id,
            'corrector_id' => $corrector_id,
            'content' => $data['content'] ?? null,
            'shared' => (bool) ($data['shared'] ?? null)
        ], $template, CorrectorTemplate::class);

        if ($change->getAction() === ChangeAction::SAVE) {
            $repo->save($template);
            return $change->toResponse(true);
        }
        return $change->toResponse(false, 'wrong action');
    }

    private function applyPreferences(ChangeRequest $change): ChangeResponse
    {
        $repo = $this->repos->correctorPrefs();
        $data = $change->getPayload();
        $prefs = $repo->one($this->corrector->getId())
            ?? $repo->new()->setCorrectorId($this->corrector->getId());

        $this->entity->fromPrimitives([
            'essay_page_zoom' => $data['essay_page_zoom'] ?? null,
            'essay_text_zoom' => $data['essay_text_zoom'] ?? null,
            'summary_text_zoom' => $data['summary_text_zoom'] ?? null,
            'summary_show_paragraphs' => $data['summary_show_paragraphs'] ?? false,
            'default_shape' => $data['default_shape'] ?? null,
            'display_labels' => $data['display_labels'] ?? false,
            'select_words' => $data['select_words'] ?? false,
            'filter_assigned_position' => $data['filter_assigned_position'] ?? null,
            'filter_grading_status' => $data['filter_grading_status'] ?? null,
            'filter_other_status' => $data['filter_other_status'] ?? null,
            'filter_correction_status' => $data['filter_correction_status'] ?? null,

        ], $prefs, CorrectorPrefs::class);
        $this->entity->secure($prefs, CorrectorPrefs::class);

        if ($change->getAction() === ChangeAction::SAVE) {
            $repo->save($prefs);
            return $change->toResponse(true);
        }
        return $change->toResponse(false, 'wrong action');
    }

    private function applySnippets(ChangeRequest $change): ChangeResponse
    {
        $repo = $this->repos->correctorSnippets();

        $snippet = $repo->new();
        $data = $change->getPayload();

        $this->entity->fromPrimitives([
            'key' => $change->getKey(),
            'ass_id' => $this->ass_id,
            'corrector_id' => $this->corrector->getId(),
            'purpose' => $data['purpose'] ?? CorrectorSnippetPurpose::FOR_COMMENT->value,
            'text' => $data['text'] ?? null,
            'shortcut' => $data['shortcut'] ?? null,
        ], $snippet, CorrectorSnippet::class);

        $this->entity->secure($snippet, CorrectorSnippet::class);

        $found = $repo->oneByKey($this->ass_id, $this->corrector->getId(), $snippet->getKey());
        switch ($change->getAction()) {
            case ChangeAction::SAVE:
                if ($found) {
                    $snippet->setId($found->getId());
                }
                $repo->save($snippet);
                return $change->toResponse(true);

            case ChangeAction::DELETE:
                if ($found) {
                    $repo->deleteByKey($this->ass_id, $this->corrector->getId(), $snippet->getKey());
                }
                return $change->toResponse(true);
        }

        return $change->toResponse(false, 'wrong action');
    }

    /**
     * @param int $task_id
     * @param int $corrector_id
     * @return array|RatingCriterion[] - indexed by criterion id
     */
    private function getCriteriaForTaskAndCorrector(int $task_id, int $corrector_id)
    {
        if (!isset($this->criteria[$task_id][$corrector_id])) {
            $criteria = $this->criteria_services->ratingCriterion($task_id, $this->ass_id, $this->user_id)->allForCorrector($corrector_id);
            foreach ($criteria as $criterion) {
                $this->criteria[$task_id][$corrector_id][$criterion->getId()] = $criterion;
            }
        }
        return $this->criteria[$task_id][$corrector_id] ?? [];
    }

    public function processUploadedFile(UploadedFileInterface $file, string $entity, ?int $task_id, ?int $writer_id): ?array
    {
        if ($this->corrector === null) {
            return null;
        }

        switch ($entity) {
            case 'summary':
                return $this->processUploadedSummary($file, $task_id, $writer_id);

            case 'snippets_' . CorrectorSnippetPurpose::FOR_COMMENT->value:
            case 'snippets_' . CorrectorSnippetPurpose::FOR_SUMMARY->value:
                return $this->snippets_service->import(
                    $file,
                    $this->corrector->getId(),
                    CorrectorSnippetPurpose::from(str_replace('snippets_', '', $entity))
                );
        }

        return null;
    }

    public function processUploadedSummary(UploadedFileInterface $file, ?int $task_id, ?int $writer_id): ?array
    {
        if ($task_id === null || $writer_id === null || $this->corrector === null) {
            return null;
        }

        $assignment = $this->assignment_service->oneByIds($writer_id, $this->corrector->getId(), $task_id);
        if (!$assignment || !$this->process_service->canCorrect($assignment)) {
            return null;
        }
        $summary = $this->summary_service->getForAssignment($assignment);
        $info = $this->storage->saveFile($file->getStream(), null);
        if ($info) {
            $result = $this->pdf_service->check($info->getId());
            if ($result->isFailed()) {
                return ['id' => null,  'ok' => false, 'message' => implode(' ', $result->failures())];
            }
            $this->storage->deleteFile($summary->getSummaryPdf());
            $summary->setSummaryPdf(($info->getId()));
            $this->repos->correctorSummary()->save($summary->touch());
            return ['id' => $info->getId(),  'ok' => true, 'message' => implode(' ', $result->notes())];
        }
        return ['id' => null, 'ok' => false, 'message' => $this->language->txt('summary_upload_not_saved')];
    }
}

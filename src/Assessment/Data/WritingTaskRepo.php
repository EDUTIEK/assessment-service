<?php

namespace Edutiek\AssessmentService\Assessment\Data;

interface WritingTaskRepo
{
    public function new(): WritingTask;
    public function one(int $id): ?WritingTask;
    /** @return WritingTask[] */
    public function all(): array;
    /** @return WritingTask[] */
    public function allByWriterIdsAndAssId(array $writer_ids, int $ass_id): array;
    public function save(WritingTask $entity): void;
    public function deleteByWriterId(int $writer_id): void;
    public function deleteByAssId(int $ass_id): void;
    /** @return string[] */
    public function allFileIds(): array;
}
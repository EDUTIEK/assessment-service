<?php

namespace Edutiek\AssessmentService\Assessment\LogEntry;

interface TasksService
{
    /**
     * Check if a log type is active
     * This may be configured in the future
     */
    public function isActive(Type $type): bool;

    /**
     * Add an entry of a certain type to the log
     */
    public function addEntry(Type $type, ?MentionUser $subject_mention, ?MentionUser $object_mention = null, ?string $note = null): void;
}

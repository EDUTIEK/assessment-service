<?php

namespace Edutiek\AssessmentService\System\EventHandling\Events;

use Edutiek\AssessmentService\System\EventHandling\Event;
use Edutiek\AssessmentService\Assessment\Data\CorrectionStatus;

readonly class CorrectionStatusChanged implements Event
{
    public function __construct(
        private int $writer_id,
        private CorrectionStatus $old_correction_status,
        private CorrectionStatus $new_correction_status
    ){}

    public function getWriterId(): int
    {
        return $this->writer_id;
    }

    public function getOldCorrectionStatus(): CorrectionStatus
    {
        return $this->old_correction_status;
    }

    public function getNewCorrectionStatus(): CorrectionStatus
    {
        return $this->new_correction_status;
    }
}
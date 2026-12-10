<?php

namespace Edutiek\AssessmentService\System\EventHandling;

use Edutiek\AssessmentService\System\Api\Internal;
use Edutiek\AssessmentService\System\EventHandling\Event;
use Edutiek\AssessmentService\System\EventHandling\Events\UserRemoved;
use Edutiek\AssessmentService\System\EventHandling\Handler;
use Edutiek\AssessmentService\System\Data\UserAuthRepo;
use Edutiek\AssessmentService\System\Data\TokenRepo;

/**
 * Handle the removal of a user from the hosting system
 * - remove the user from pending notifications
 * - remove the user as writer from all assessments
 * - remove the user as corrector from all assessments
 */
readonly class OnUserRemoved implements Handler
{
    public static function events(): array
    {
        return [UserRemoved::class];
    }

    public function __construct(
        private UserAuthRepo $auth_repo,
        private TokenRepo $token_repo,
    ) {
    }

    /**
     * @param UserRemoved $event
     */
    public function handle(Event $event): void
    {
        $this->auth_repo->delete($event->getUserId());
        $this->token_repo->deleteByUserId($event->getUserId());
    }
}

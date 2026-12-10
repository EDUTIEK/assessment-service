<?php

namespace Edutiek\AssessmentService\System\EventHandling;

use Edutiek\AssessmentService\System\Api\Dependencies;
use Edutiek\AssessmentService\System\EventHandling\AbstractObserver;

class SystemObserver extends AbstractObserver
{
    public function __construct(
        private readonly Dependencies $dependencies,
    ) {
        $this->registerHandler(OnUserRemoved::class, fn() => new OnUserRemoved(
            $this->dependencies->userAuthRepo(),
            $this->dependencies->tokenRepo()
        ));
    }
}

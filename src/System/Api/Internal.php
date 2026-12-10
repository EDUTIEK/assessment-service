<?php

/**
 * This file is part of ILIAS, a powerful learning management system
 * published by ILIAS open source e-Learning e.V.
 *
 * ILIAS is licensed with the GPL-3.0,
 * see https://www.gnu.org/licenses/gpl-3.0.en.html
 * You should have received a copy of said license along with the
 * source code, too.
 *
 * If this is not the case or you just want to try ILIAS, you'll find
 * us at:
 * https://www.ilias.de
 * https://github.com/ILIAS-eLearning
 *
 *********************************************************************/

declare(strict_types=1);

namespace Edutiek\AssessmentService\System\Api;

use DateTimeZone;
use Dompdf\Dompdf;
use Edutiek\AssessmentService\System\Auth\Service as AuthService;
use Edutiek\AssessmentService\System\BackgroundTask\Service as BackgroundTaskService;
use Edutiek\AssessmentService\System\Config\Service as ConfigService;
use Edutiek\AssessmentService\System\Entity\Service as EntityService;
use Edutiek\AssessmentService\System\Format\Service as FormatService;
use Edutiek\AssessmentService\System\Language\Service as LanguageService;
use Edutiek\AssessmentService\System\PdfConverter\FullService as PdfConverterFullService;
use Edutiek\AssessmentService\System\PdfConverter\ServiceByGhostscript;
use Edutiek\AssessmentService\System\PdfConverter\ServiceByImageMagick;
use Edutiek\AssessmentService\System\PdfCreator\Service as PdfCreatorService;
use Edutiek\AssessmentService\System\PdfProcessing\Service as PdfProcessing;
use Edutiek\AssessmentService\System\Session\Service as SessionService;
use Edutiek\AssessmentService\System\Spreadsheet\Service as SpreadsheetService;
use Edutiek\AssessmentService\System\Transform\Service as TransformService;
use Edutiek\AssessmentService\System\User\Service as UserService;
use Edutiek\AssessmentService\System\HtmlProcessing\Service as HtmlProcessingService;
use Edutiek\AssessmentService\System\Rest\Service as RestHelperService;
use Edutiek\AssessmentService\System\EventHandling\SystemObserver;

class Internal
{
    private array $instances = [];

    public function __construct(private readonly Dependencies $dependencies)
    {
    }

    public function auth(): AuthService
    {
        return $this->instances[AuthService::class] ??= new AuthService(
            $this->dependencies->userDataRepo(),
            $this->dependencies->userAuthRepo(),
            $this->dependencies->authHandler(),
            $this->dependencies->mailDelivery(),
            $this->config(),
            $this->language(0, __DIR__ . '/../Languages/')
        );
    }

    public function config(): ConfigService
    {
        return $this->instances[ConfigService::class] ??= new ConfigService(
            $this->dependencies->configRepo(),
            $this->dependencies->setupRepo()
        );
    }

    public function entity(): EntityService
    {
        return $this->instances[EntityService::class] ??= new EntityService(
            $this->htmlProcessing()
        );
    }

    public function format(int $user_id, ?DateTimeZone $timezone = null): FormatService
    {
        $timezone ??= $this->config()->getSetup()->getDefaultTimezone();

        return $this->instances[FormatService::class][$user_id][$timezone->getName()] ??= new FormatService(
            $this->dependencies->formatDate(...),
            $timezone,
            $this->language($user_id, __DIR__ . '/../Languages/')
        );
    }

    public function htmlProcessing(): HtmlProcessingService
    {
        return $this->instances[HtmlProcessingService::class] ?? new HtmlProcessingService();
    }

    public function language(int $user_id, string $dir): LanguageService
    {
        if (!isset($this->instances[LanguageService::class][$user_id][$dir])) {
            $default_code = 'de';
            $system_code = $this->config()->getSetup()->getDefaultLanguage();
            $user_code = $this->user()->getUser($user_id)?->getLanguage() ?? $system_code;

            $service = (new LanguageService());

            $added = [];
            foreach (array_unique([$default_code, $system_code, $user_code]) as $code) {
                $file = rtrim($dir, '/') . '/' . $code . '.php';
                if (file_exists($file)) {
                    $added[$code] = true;
                    $service->addLanguage($code, require($file));
                } else {
                    $added[$code] = false;
                }
            }

            $service->setLanguage($user_code);
            $service->setDefaultLanguage($added[$system_code] ? $system_code : $default_code);

            $this->instances[LanguageService::class][$user_id][$dir] = $service;
        }

        return $this->instances[LanguageService::class][$user_id][$dir];
    }

    public function pdfConverter(): PdfConverterFullService
    {
        return $this->instances[PdfConverterFullService::class] ??= (
            $this->config()->getPathToGhostscript() === null ?
            new ServiceByImageMagick() :
            new ServiceByGhostscript(
                $this->config()->getPathToGhostscript(),
                $this->config()->getSetup()->getAbsoluteTempPath()
            )
        );
    }

    public function pdfCreator(): PdfCreatorService
    {
        return $this->instances[PdfCreatorService::class] ??= new PdfCreatorService(
            fn(array $options = []) => new Dompdf([
                'chroot' => [
                    $this->dependencies->tempStorage()->getReadableRoot(),
                    realpath(__DIR__ . '/../fonts/'),
                ],
                ...$options,
            ]),
            $this->config()->getSetup(),
            $this->config()->getPathToGhostscript(),
        );
    }

    public function backgroundTask(): BackgroundTaskService
    {
        return  $this->instances[BackgroundTaskService::class] ??= new BackgroundTaskService(
            $this->dependencies->backgroundTaskManager()
        );
    }

    public function restHelper(): RestHelperService
    {
        return $this->instances[RestHelperService::class] ??= new RestHelperService(
            $this->dependencies->tokenRepo(),
            $this->config(),
            $this->user(),
            $this->language(0, __DIR__ . '/../Languages/'),
            $this->dependencies->restContext()
        );
    }

    public function pdfProcessing(): PdfProcessing
    {
        return $this->instances[PdfProcessing::class] ??= new PdfProcessing(
            $this->pdfCreator(),
            $this->language(0, __DIR__ . '/../Languages/'),
            $this->dependencies->fileStorage(),
            $this->dependencies->log(),
            $this->config()->getPathToGhostscript(),
            $this->config()->getPathToPdfTk(),
            $this->config()->getSetup()->getAbsoluteTempPath(),
        );
    }

    public function systemObserver(): SystemObserver
    {
        return $this->instances[SystemObserver::class] ??= new SystemObserver(
            $this->dependencies
        );
    }

    public function transform(): TransformService
    {
        return $this->instances[TransformService::class] ??= new TransformService();
    }

    public function user(): UserService
    {
        return $this->instances[UserService::class] ??= new UserService(
            $this->dependencies->userDataRepo(),
            $this->dependencies->userDisplayRepo(),
        );
    }

    public function session(string $section): SessionService
    {
        return $this->instances[SessionService::class][$section] ??= new SessionService(
            $this->dependencies->sessionStorage(),
            $section
        );
    }

    public function spreadsheet(bool $temporary): SpreadsheetService
    {
        return $this->instances[SessionService::class][(string) $temporary] ??= new SpreadsheetService(
            $temporary ? $this->dependencies->tempStorage() : $this->dependencies->fileStorage(),
            $this->config()->getSetup()->getAbsoluteTempPath(),
        );
    }
}

<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\Assessment\Data;

interface Repositories
{
    public function alert(): AlertRepo;
    public function location(): LocationRepo;
    public function logEntry(): LogEntryRepo;
    public function permissions(): PermissionsRepo;
    public function properties(): PropertiesRepo;
    public function correctionSettings(): CorrectionSettingsRepo;
    public function corrector(): CorrectorRepo;
    public function exportSettings(): ExportSettingsRepo;
    public function exportFile(): ExportFileRepo;
    public function gradeLevel(): GradeLevelRepo;
    public function orgaSettings(): OrgaSettingsRepo;
    public function contextInfo(): ContextInfoRepo;
    public function pdfConfig(): PdfConfigRepo;
    public function pdfSettings(): PdfSettingsRepo;
    public function writer(): WriterRepo;
    public function writerClient(): WriterClientRepo;
    public function disabledGroup(): DisabledGroupRepo;
    public function notificationSettings(): NotificationSettingsRepo;
    public function notificationUser(): NotificationUserRepo;
    public function notificationQueue(): NotificationQueueRepo;
    public function writingTask(): WritingTaskRepo;
}

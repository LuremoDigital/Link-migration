<?php

namespace luremo\linkmigrator\models;

use yii\base\Model;

class ContentMigrationResult extends Model
{
    private const DETAIL_LIMIT = 250;

    public array $migrated = [];
    public array $skipped = [];
    public array $warnings = [];
    public array $errors = [];
    public array $backups = [];
    /** Links to an element that no longer exists. They are copied like any other link. */
    public array $deadLinks = [];
    /** Links in revisions that are copied without the custom attributes that Craft cannot hold. */
    public array $revisionLosses = [];
    /** Texts of links without a destination in revisions. Craft cannot hold them, so they are not copied. */
    public array $revisionTexts = [];
    public int $migratedCount = 0;
    public int $skippedCount = 0;
    public int $warningCount = 0;
    public int $errorCount = 0;
    public int $backupCount = 0;
    public int $deadLinkCount = 0;
    public int $revisionLossCount = 0;
    public int $revisionTextCount = 0;

    public function addMigrated(array $item): void
    {
        $this->migratedCount++;
        $this->pushSample($this->migrated, $item);
    }

    public function addSkipped(array $item): void
    {
        $this->skippedCount++;
        $this->pushSample($this->skipped, $item);
    }

    public function addWarning(array $item): void
    {
        $this->warningCount++;
        $this->pushSample($this->warnings, $item);
    }

    public function recordError(array $item): void
    {
        $this->errorCount++;
        $this->pushSample($this->errors, $item);
    }

    public function addBackup(string $path): void
    {
        $this->backupCount++;
        $this->pushSample($this->backups, $path);
    }

    public function addDeadLink(array $item): void
    {
        $this->deadLinkCount++;
        $this->pushSample($this->deadLinks, $item);
    }

    public function addRevisionLoss(array $item): void
    {
        $this->revisionLossCount++;
        $this->pushSample($this->revisionLosses, $item);
    }

    public function addRevisionText(array $item): void
    {
        $this->revisionTextCount++;
        $this->pushSample($this->revisionTexts, $item);
    }

    public function detailLimit(): int
    {
        return self::DETAIL_LIMIT;
    }

    public function hasErrors($attribute = null): bool
    {
        return $this->errorCount > 0;
    }

    public function hasWarnings(): bool
    {
        return $this->warningCount > 0;
    }

    private function pushSample(array &$bucket, mixed $item): void
    {
        if (count($bucket) < self::DETAIL_LIMIT) {
            $bucket[] = $item;
        }
    }
}

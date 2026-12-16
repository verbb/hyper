<?php
namespace verbb\hyper\content;

use yii\db\Connection;

final class ModifyOptions
{
    // Public Methods
    // =========================================================================

    public function __construct(
        public bool $dryRun = false,
        public bool $syncRelations = true,
        public bool $includeNested = true,
        public ?array $elementIds = null,
        public ?string $contentContains = null,
        public ?Connection $db = null,
        // Migrations must persist explicit replacement collections even when legacy
        // raw data normalizes to the same value (for example an empty URL object).
        public bool $persistTransformedValues = false,
        /**
         * Whether ModifyResult::$modifications keeps each modified value. Turning it off stops a long run
         * keeping every modified value and its links in memory until it ends.
         *
         * @internal Used by Hyper's `hyper/content/modify` console command, and may change.
         */
        public bool $recordModifications = true,
    ) {
    }
}

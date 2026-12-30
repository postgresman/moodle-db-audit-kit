<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Contracts;

use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\DTO\AccessInspection;
use MoodleDbAuditKit\DTO\DatabaseSize;
use MoodleDbAuditKit\DTO\IndexInventory;
use MoodleDbAuditKit\DTO\LargestTables;
use MoodleDbAuditKit\DTO\SchemaRecognition;
use MoodleDbAuditKit\DTO\ServerInfo;
use MoodleDbAuditKit\DTO\StatisticsReport;
use MoodleDbAuditKit\DTO\StorageReport;

/**
 * Reads metadata from one database engine and normalizes it.
 *
 * Implementations hold all engine-specific SQL and must only read metadata:
 * no writes, no temporary objects and no scans of Moodle tables.
 */
interface DatabaseAdapterInterface
{
    /**
     * Confirms that the connection answers a trivial query.
     *
     * @throws MetadataUnavailableException
     */
    public function ping(): void;

    /**
     * @throws MetadataUnavailableException
     */
    public function getServerInfo(): ServerInfo;

    /**
     * @throws MetadataUnavailableException
     */
    public function getDatabaseSize(): DatabaseSize;

    /**
     * @param int $limit 1 to AuditConfiguration::MAX_TOP_TABLES
     *
     * @throws MetadataUnavailableException
     */
    public function getLargestTables(int $limit): LargestTables;

    /**
     * @param int $limit number of tables, 1 to AuditConfiguration::MAX_TOP_TABLES
     *
     * @throws MetadataUnavailableException
     */
    public function getTableStorage(int $limit): StorageReport;

    /**
     * Lists the indexes of the largest tables, and all indexes that are not usable.
     *
     * @param int $limit number of tables, 1 to AuditConfiguration::MAX_TOP_TABLES
     *
     * @throws MetadataUnavailableException
     */
    public function getIndexes(int $limit): IndexInventory;

    /**
     * @param int $limit number of tables, 1 to AuditConfiguration::MAX_TOP_TABLES
     *
     * @throws MetadataUnavailableException
     */
    public function getStatistics(int $limit): StatisticsReport;

    /**
     * Looks up table names in metadata. The tables themselves are not queried.
     *
     * @param non-empty-list<string> $tableNames
     *
     * @throws MetadataUnavailableException
     */
    public function recognizeTables(array $tableNames): SchemaRecognition;

    /**
     * Inspects the privileges of the connected account, without exercising them.
     *
     * @throws MetadataUnavailableException
     */
    public function inspectAccess(): AccessInspection;
}

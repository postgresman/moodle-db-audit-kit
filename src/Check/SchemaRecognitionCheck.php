<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Check;

use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Severity;
use MoodleDbAuditKit\DTO\TablePresence;

/**
 * Compares table names only. It neither identifies the Moodle version nor proves
 * that the database is, or is not, a working Moodle database.
 */
final class SchemaRecognitionCheck implements AuditCheckInterface
{
    public const CODE = 'DB-008';

    private const TITLE = 'Moodle schema recognition';

    private const TABLES = [
        'user',
        'course',
        'context',
        'config',
        'course_modules',
        'logstore_standard_log',
        'task_scheduled',
    ];

    public function getName(): string
    {
        return self::CODE;
    }

    public function supports(AuditContext $context): bool
    {
        return true;
    }

    public function run(AuditContext $context): array
    {
        $prefix = $context->tablePrefix;
        $names = array_map(static fn (string $suffix): string => $prefix . $suffix, self::TABLES);

        try {
            $recognition = $context->adapter->recognizeTables($names);
        } catch (MetadataUnavailableException $exception) {
            return [new AuditFinding(self::CODE, Severity::Unknown, self::TITLE, $exception->getMessage())];
        }

        $isPresent = static fn (TablePresence $presence): bool => $presence === TablePresence::Present;
        $present = count(array_filter($recognition->tables, $isPresent));
        $rows = [];

        foreach ($recognition->tables as $name => $presence) {
            $rows[] = [
                'table' => $name,
                'status' => $presence === TablePresence::Unknown ? 'not visible' : $presence->value,
                'other_schemas' => $recognition->otherSchemas[$name] ?? [],
            ];
        }

        $evidence = [
            'prefix' => $prefix,
            'inspected_schemas' => $recognition->inspectedSchemas,
            'matched' => sprintf('%d of %d selected tables', $present, count($names)),
            'tables' => $rows,
        ];

        if ($present === count($names)) {
            return [new AuditFinding(
                self::CODE,
                Severity::Pass,
                self::TITLE,
                'All selected Moodle core table names were found. The schema appears consistent with Moodle. This '
                . 'neither identifies the Moodle version nor proves that the installation is complete or working.',
                $evidence,
            )];
        }

        $isConclusive = !in_array(TablePresence::Unknown, $recognition->tables, true);

        return [new AuditFinding(
            self::CODE,
            $isConclusive ? Severity::Warning : Severity::Unknown,
            self::TITLE,
            ($present === 0
                ? 'None of the selected Moodle core table names were found for the configured prefix. '
                : 'Only some of the selected Moodle core table names were found. ')
            . 'Possible reasons are a different prefix or schema, missing privileges, an incomplete schema or a '
            . 'database that does not belong to Moodle.'
            . ($isConclusive ? '' : ' Tables that are not visible may still exist.'),
            $evidence,
            'Check the configured database, the table prefix, the schema and the privileges of the account.',
        )];
    }
}

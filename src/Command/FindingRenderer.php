<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Command;

use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Severity;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints findings in a readable form for a terminal.
 */
final class FindingRenderer
{
    public function render(AuditFinding $finding, OutputInterface $output): void
    {
        $output->writeln(sprintf(
            '<%s>[%s]</> <options=bold>%s %s</>',
            match ($finding->severity) {
                Severity::Critical => 'fg=red;options=bold',
                Severity::Warning => 'fg=yellow',
                Severity::Info => 'fg=cyan',
                Severity::Pass => 'fg=green',
                Severity::Unknown => 'fg=magenta',
            },
            strtoupper($finding->severity->value),
            $this->escape($finding->code),
            $this->escape($finding->title),
        ));
        $output->writeln('  ' . $this->escape($finding->description));

        foreach ($finding->evidence as $name => $value) {
            $this->renderEvidence((string) $name, $value, $output);
        }

        if ($finding->recommendation !== null) {
            $output->writeln('  <options=bold>Recommendation:</> ' . $this->escape($finding->recommendation));
        }

        $output->writeln('');
    }

    private function renderEvidence(string $name, mixed $value, OutputInterface $output): void
    {
        $label = '  - ' . $this->escape($this->label($name)) . ':';

        if (!is_array($value)) {
            $output->writeln($label . ' ' . $this->format($name, $value));

            return;
        }

        $output->writeln($label);
        $first = $value[0] ?? null;

        if (is_array($first)) {
            $table = new Table($output);
            $table->setHeaders(array_map(
                fn (int|string $column): string => $this->escape($this->label((string) $column)),
                array_keys($first),
            ));

            foreach ($value as $row) {
                if (is_array($row)) {
                    $table->addRow(array_map(
                        fn (int|string $column, mixed $cell): string => $this->format((string) $column, $cell),
                        array_keys($row),
                        $row,
                    ));
                }
            }

            $table->render();

            return;
        }

        foreach ($value as $key => $item) {
            $prefix = is_string($key) ? $this->escape($this->label($key)) . ': ' : '';
            $output->writeln('      * ' . $prefix . $this->format((string) $key, $item));
        }
    }

    private function label(string $name): string
    {
        return str_replace('_', ' ', preg_replace('/_bytes\z/', '_size', $name) ?? $name);
    }

    private function format(string $name, mixed $value): string
    {
        return match (true) {
            $value === null => 'unknown',
            is_bool($value) => $value ? 'yes' : 'no',
            is_int($value) && str_ends_with($name, '_bytes') => $this->formatBytes($value),
            is_int($value) && str_starts_with($name, 'estimated_') => '~' . number_format($value),
            is_scalar($value) => $this->escape((string) $value),
            is_array($value) => $this->escape(implode(', ', array_filter($value, is_string(...)))),
            default => '(not displayable)',
        };
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
        $size = (float) $bytes;
        $unit = 0;

        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            ++$unit;
        }

        return $unit === 0 ? "$bytes B" : sprintf('%.1f %s', $size, $units[$unit]);
    }

    /**
     * Text comes from the server: neutralize console markup, terminal control characters and invalid
     * encoding. Line breaks and tabs inside quoted text stay recognizable.
     */
    private function escape(string $text): string
    {
        if (preg_match('//u', $text) !== 1) {
            $text = preg_replace('/[\x80-\xFF]/', '?', $text) ?? '';
        }

        $text = strtr($text, ["\n" => '\n', "\r" => '\r', "\t" => '\t']);

        return OutputFormatter::escape(preg_replace('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', '?', $text) ?? '');
    }
}
